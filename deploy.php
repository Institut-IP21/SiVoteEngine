<?php

namespace Deployer;

use Dotenv;

require './vendor/autoload.php';

Dotenv\Dotenv::createImmutable(__DIR__)->load();

require 'recipe/laravel.php';
require 'contrib/php-fpm.php';
require 'contrib/npm.php';

set('application', 'SiVoteEngine');
set('repository', 'git@github.com:Institut-IP21/SiVoteEngine');
set('php_fpm_version', '8.0');

host('staging')
    ->set('labels', ['stage' => 'staging'])
    ->set('hostname', function () {
        return env('DEPLOY_HOSTNAME_STAGING');
    })
    ->set('remote_user', function () {
        return env('DEPLOY_USER_STAGING');
    })
    ->set('deploy_path', function () {
        return env('DEPLOY_DIRECTORY_STAGING');
    })
    ->set('shared_files', ['.env', 'etc/nginx.conf'])
    ->set('shared_dirs', ['storage']);

host('production')
    ->set('labels', ['stage' => 'production'])
    ->set('hostname', function () {
        return env('DEPLOY_HOSTNAME_PRODUCTION');
    })
    ->set('remote_user', function () {
        return env('DEPLOY_USER_PRODUCTION');
    })
    ->set('deploy_path', function () {
        return env('DEPLOY_DIRECTORY_PRODUCTION');
    })
    ->set('shared_files', ['.env', 'etc/nginx.conf'])
    ->set('fpm_user', 'engine') // the PHP-FPM pool user; the only account besides deploy that may read bootstrap/cache
    ->set('shared_dirs', ['storage']);

task('deploy', [
    'deploy:prepare',
    'deploy:vendors',
    'artisan:storage:link',
    'artisan:migrate',
    'artisan:evote:cache',
    'secure:config-cache',
    'deploy:publish',
]);

task('bun:install', function () {
    cd('{{release_or_current_path}}');
    run('bun install');
});

task('bun:production', function () {
    cd('{{release_or_current_path}}');
    run('bun run build');
});

task('artisan:evote:cache', function () {
    cd('{{release_or_current_path}}');
    echo run('umask 027 && php artisan evote:cache'); // 027: cache files never get an "other" bit
});

// Lock the folder, not only the file (files we do not own are covered by the folder lock alone): any later `config:cache` (e.g. after an .env change) rewrites
// config.php from the folder's default ACL, so a file-level chmod does not survive. config.php holds
// every secret from .env (SMTP password, API tokens), so no other account on the host may read it.
const LOCK_CACHE_DIR = 'setfacl -m u:{{fpm_user}}:rx,o::--- %1$s && setfacl -d -m u:{{fpm_user}}:rx,o::--- %1$s'
    . ' && for f in %1$s/*.php; do if [ -f "$f" ] && [ -O "$f" ]; then setfacl -m u:{{fpm_user}}:r,o::--- "$f" || exit 1; fi; done';

task('secure:config-cache', function () {
    if (! has('fpm_user')) {
        warning('fpm_user is not set for this host: bootstrap/cache left readable by other accounts');
        return;
    }
    run(sprintf(LOCK_CACHE_DIR, '{{release_path}}/bootstrap/cache'));
});

// One-off for releases deployed before the lock existed: `dep secure:config-cache:all production`.
task('secure:config-cache:all', function () {
    run('for d in {{deploy_path}}/releases/*/bootstrap/cache; do ' . sprintf(LOCK_CACHE_DIR, '"$d"') . ' && echo "locked $d"; done');
});

// After the atomic symlink flip, php-fpm workers keep resolving `current` to the
// PREVIOUS release (stale realpath/opcache), so Laravel @vite reads the old
// release's build manifest and emits asset URLs that no longer exist in the new
// release (404 -> unstyled site). Restart php-fpm so workers pick up the new
// release. The `deploy` user has a NOPASSWD sudoers entry for exactly this
// command; runs right after deploy:symlink (part of deploy:publish).
task('php-fpm:restart', function () {
    run('sudo -n /usr/bin/systemctl restart php-fpm');
})->desc('Restart php-fpm so the new release\'s assets are served');

after('deploy:symlink', 'php-fpm:restart');

after('deploy:failed', 'deploy:unlock');
