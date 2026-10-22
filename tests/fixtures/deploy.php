<?php
namespace Deployer;

require 'recipe/magento2.php';

set('repository', 'git@example.com:shop.git');
set('deploy_path', '~/default_path');
set('secret', getenv('NEVER_RUN_THIS'));

host('production')
    ->set('hostname', 'shop.hypernode.io')
    ->set('remote_user', 'app')
    ->set('deploy_path', '~/shop_production')
    ->set('static_content_jobs', '12');

host('staging')
    ->setHostname('shopacc.hypernode.io')
    ->setRemoteUser('app')
    ->setPort(2222);

host('dynamic')
    ->set('hostname', getenv('HOST'))
    ->set('deploy_path', '~/dynamic');

task('deploy:something', function () {
    run('rm -rf /');
});
