<?php
/**
 * Plugin Name: AI Context Registry
 * Plugin URI:  https://github.com/malcolmperalty/ai-context-registry
 * Description: A shared context store for AI-enabled WordPress plugins. Stores, normalizes, ranks, and serves context items.
 * Version:     0.1.0
 * Requires at least: 7.0
 * Requires PHP: 8.1
 * Author:      Malcolm Peralty
 * Author URI:  https://malcolmperalty.com
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: ai-context-registry
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Check for minimum PHP version before proceeding.
 */
if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
	add_action( 'admin_notices', static function (): void {
		$message = sprintf(
			/* translators: 1: Required PHP version, 2: Current PHP version */
			__( 'AI Context Registry requires PHP %1$s or higher. You are running PHP %2$s. The plugin has been deactivated.', 'ai-context-registry' ),
			'8.1',
			PHP_VERSION
		);
		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
	} );

	add_action( 'admin_init', static function (): void {
		deactivate_plugins( plugin_basename( __FILE__ ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['activate'] ) ) {
			unset( $_GET['activate'] );
		}
	} );

	return;
}

// Plugin constants.
define( 'AICX_VERSION', '0.1.0' );
define( 'AICX_DB_VERSION', 1 );
define( 'AICX_PLUGIN_FILE', __FILE__ );
define( 'AICX_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'AICX_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Activation and deactivation hooks must be registered at the top level.
require_once AICX_PLUGIN_DIR . 'includes/class-schema.php';
require_once AICX_PLUGIN_DIR . 'includes/class-activator.php';
require_once AICX_PLUGIN_DIR . 'includes/class-deactivator.php';

register_activation_hook( __FILE__, [ AICX\Activator::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ AICX\Deactivator::class, 'deactivate' ] );

// Bootstrap the plugin on plugins_loaded.
add_action( 'plugins_loaded', static function (): void {
	require_once AICX_PLUGIN_DIR . 'includes/class-migrator.php';
	require_once AICX_PLUGIN_DIR . 'includes/class-repository.php';
	require_once AICX_PLUGIN_DIR . 'includes/class-retriever.php';
	require_once AICX_PLUGIN_DIR . 'includes/class-usage-logger.php';
	require_once AICX_PLUGIN_DIR . 'includes/class-review-engine.php';
	require_once AICX_PLUGIN_DIR . 'includes/class-rest-controller.php';
	require_once AICX_PLUGIN_DIR . 'includes/class-admin.php';
	require_once AICX_PLUGIN_DIR . 'includes/class-plugin.php';

	$plugin = new AICX\Plugin();
	$plugin->init();
} );
