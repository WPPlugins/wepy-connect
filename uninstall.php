<?php
/** Remove this site's settings only if the directory edition initialized them. @package Wepy */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! get_option( 'wepy_directory_installed' ) || is_file( WP_PLUGIN_DIR . '/wepy/wepy.php' ) ) {
	return;
}

delete_option( 'wepy_settings' );
delete_option( 'wepy_connection' );
delete_option( 'wepy_connection_pending' );
delete_option( 'wepy_directory_installed' );
