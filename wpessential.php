<?php
/**
 * Plugin Name: WPEssential
 * Plugin URI: https://wpessential.org/plugins/wpessential
 * Description: Create custom post types and taxonomies without code. Visual builder for labels, permalinks, REST API, archives, block templates and more.
 * Version: 3.3.2
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Author: WPEssential
 * Author URI: https://wpessential.org
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: wpessential
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WPE_VERSION' ) ) {
	define( 'WPE_VERSION', '3.3.2' );
}

if ( ! defined( 'WPE_PLATFORM_API_VERSION' ) ) {
	define( 'WPE_PLATFORM_API_VERSION', '0.1.0' );
}

if ( ! defined( 'WPE_PLATFORM_SCHEMA_GENERATION' ) ) {
	define( 'WPE_PLATFORM_SCHEMA_GENERATION', 1 );
}

if ( ! defined( 'WPE_AJAX_ACTION' ) ) {
	define( 'WPE_AJAX_ACTION', 'wpessential_dispatch' );
}

if ( ! defined( 'WPE_NONCE_ACTION' ) ) {
	define( 'WPE_NONCE_ACTION', 'wpessential_request' );
}

if ( ! defined( 'WPE_DEBUG' ) ) {
	define( 'WPE_DEBUG', false );
}

/**
 * Queues an admin notice that explains why the plugin did not start.
 *
 * The text is looked up when the notice prints, not when this file loads, because
 * translations cannot be loaded this early.
 *
 * @param string $reason One of: php, wordpress, autoload.
 */
$wpessential_compatibility_notice = static function ( string $reason ): void {
	if ( ! function_exists( 'add_action' ) ) {
		return;
	}

	add_action(
		'admin_notices',
		static function () use ( $reason ): void {
			$messages = array(
				'php'       => __( 'WPEssential requires PHP 8.2 or newer.', 'wpessential' ),
				'wordpress' => __( 'WPEssential requires WordPress 6.9 or newer.', 'wpessential' ),
				'autoload'  => __( 'WPEssential could not load its Composer autoloader. Reinstall the plugin package.', 'wpessential' ),
			);
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html( $messages[ $reason ] ?? '' )
			);
		}
	);
};

if ( PHP_VERSION_ID < 80200 ) {
	$wpessential_compatibility_notice( 'php' );
	return;
}

if ( function_exists( 'get_bloginfo' ) ) {
	$wpessential_wordpress_version = (string) get_bloginfo( 'version' );
	if ( $wpessential_wordpress_version !== '' && version_compare( $wpessential_wordpress_version, '6.9', '<' ) ) {
		$wpessential_compatibility_notice( 'wordpress' );
		return;
	}
}

$wpessential_autoload = __DIR__ . '/vendor/autoload.php';
if ( ! is_readable( $wpessential_autoload ) ) {
	$wpessential_compatibility_notice( 'autoload' );
	return;
}

require_once $wpessential_autoload;

if ( ! defined( 'WPE_FREE_BOOTSTRAP_READY' ) ) {
	define( 'WPE_FREE_BOOTSTRAP_READY', true );
}

add_action(
	'plugins_loaded',
	static function (): void {
		\WPEssential\Bootstrap\Plugin::boot();
	},
	-100
);
