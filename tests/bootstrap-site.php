<?php

/**
 * Runs the tests in a site, against the versions of WordPress, Acorn and the
 * plugins that it has installed. From the site's root, with its own PHPUnit
 * config:
 *
 *   dir=vendor/generoi/sage-cachetags/tests
 *   vendor/bin/phpunit --bootstrap $dir/bootstrap-site.php $dir/Integration
 */
$site = dirname(__DIR__, 4);
$vendor = $site.'/vendor';
$pluginsDir = $site.'/web/app/plugins';

// Bedrock's config reads these: the tests expect the test domain over plain http.
foreach (['WP_HOME' => 'http://example.org', 'WP_SITEURL' => 'http://example.org/wp'] as $name => $url) {
    putenv($name.'='.$url);
    $_ENV[$name] = $_SERVER[$name] = $url;
}

(require $vendor.'/autoload.php')->addPsr4('Genero\\Sage\\CacheTags\\Tests\\', __DIR__);
require_once $vendor.'/wp-phpunit/wp-phpunit/includes/functions.php';

// Only this package and what it needs: not the site's mu-plugins, nor its theme.
define('WPMU_PLUGIN_DIR', __DIR__.'/no-mu-plugins');
tests_add_filter('pre_option_template', fn () => 'none');
tests_add_filter('pre_option_stylesheet', fn () => 'none');

require __DIR__.'/bootstrap.php';

// PHPUnit prints to stdout with a site's config: hold it back, or no test can set a header.
ob_start();
