<?php
/**
 * PHPUnit bootstrap file for multisite-ultimate-fluentaffiliate addon.
 *
 * @package WP_Ultimo_FluentAffiliate
 */

$_tests_dir = getenv('WP_TESTS_DIR');

// Load PHPUnit Polyfills.
if (file_exists(dirname(__DIR__) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php')) {
	require_once dirname(__DIR__) . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
}

if (! $_tests_dir) {
	$_tests_dir = rtrim(sys_get_temp_dir(), '/\\') . '/wordpress-tests-lib';
}

// Forward custom PHPUnit Polyfills configuration to PHPUnit bootstrap file.
$_phpunit_polyfills_path = getenv('WP_TESTS_PHPUNIT_POLYFILLS_PATH');
if (false !== $_phpunit_polyfills_path) {
	define('WP_TESTS_PHPUNIT_POLYFILLS_PATH', $_phpunit_polyfills_path);
}

if (! file_exists("{$_tests_dir}/includes/functions.php")) {
	echo "Could not find {$_tests_dir}/includes/functions.php, have you run bin/install-wp-tests.sh ?" . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit(1);
}

// Give access to tests_add_filter() function.
require_once "{$_tests_dir}/includes/functions.php";

/**
 * Load Ultimate Multisite, then this addon, before plugins_loaded so the
 * addon's own plugins_loaded initialization runs as it does in production.
 *
 * CI (addon-integration-test.yml) symlinks core into WP_PLUGIN_DIR; local
 * checkouts usually keep it next to the addon. WP_ULTIMO_DIR overrides both.
 */
function _manually_load_plugins() {
	$candidates = array_filter(
		[
			getenv('WP_ULTIMO_DIR') ? getenv('WP_ULTIMO_DIR') . '/ultimate-multisite.php' : '',
			WP_PLUGIN_DIR . '/ultimate-multisite/ultimate-multisite.php',
			dirname(__DIR__, 2) . '/ultimate-multisite/ultimate-multisite.php',
		]
	);

	$core = current(array_filter($candidates, 'file_exists'));

	if ( ! $core ) {
		echo 'Ultimate Multisite not found; set WP_ULTIMO_DIR. Tried: ' . implode(', ', $candidates) . PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit(1);
	}

	require $core;

	// The addon's main file is the root PHP file with a plugin header.
	foreach (glob(dirname(__DIR__) . '/*.php') as $file) {
		if (preg_match('/^[ \t\/*#@]*Plugin Name:/mi', (string) file_get_contents($file, false, null, 0, 8192))) {
			require $file;
			return;
		}
	}

	echo 'Addon main plugin file not found.' . PHP_EOL;
	exit(1);
}

tests_add_filter('muplugins_loaded', '_manually_load_plugins');

// Start up the WP testing environment.
require "{$_tests_dir}/includes/bootstrap.php";

// Base test classes are not test cases; load them for the collected tests.
foreach (glob(__DIR__ . '/class-*-base.php') as $base_class_file) {
	require_once $base_class_file;
}
