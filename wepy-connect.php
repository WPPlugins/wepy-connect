<?php
/**
 * Plugin Name: Wepy Connect
 * Plugin URI: https://www.wepy.ai/docs/wordpress-plugin
 * Description: Add Wepy signup forms and permission-based Push notifications. No service-worker upload to your site root is needed.
 * Version: 1.1.2
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Author: Hostkicker Workplace Private Limited
 * Author URI: https://www.wepy.ai/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wepy-connect
 *
 * @package Wepy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( is_file( WP_PLUGIN_DIR . '/wepy/wepy.php' ) ) {
	// The ZIP edition may already have active subscribers on its own worker URL.
	register_activation_hook(
		__FILE__,
		static function () {
			wp_die( esc_html__( 'This site already has the Wepy ZIP edition. Keep using that edition to preserve your existing setup and Push subscriptions.', 'wepy-connect' ) );
		}
	);
	return;
}

define( 'WEPY_VERSION', '1.1.2' );
define( 'WEPY_PLUGIN_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-wepy-plugin.php';

register_activation_hook(
	__FILE__,
	static function ( $network_wide ) {
		\Wepy\Plugin::activate( $network_wide );
		add_option( 'wepy_directory_installed', true, '', false );
	}
);
register_deactivation_hook( __FILE__, array( '\\Wepy\\Plugin', 'deactivate' ) );
add_action( 'plugins_loaded', array( '\\Wepy\\Plugin', 'boot' ) );
