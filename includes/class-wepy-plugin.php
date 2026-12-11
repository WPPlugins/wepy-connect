<?php
/**
 * Shared configuration, public proof route, and frontend integration.
 *
 * @package Wepy
 * @license GPL-2.0-or-later
 */

namespace Wepy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {
	const OPTION = 'wepy_settings';
	const SDK_VERSION = '1.0.2';
	const API_ORIGIN = 'https://api.wepy.ai';
	const WEB_ORIGIN = 'https://www.wepy.ai';

	public static function boot() {
		if ( is_multisite() ) {
			add_action( 'admin_notices', array( __CLASS__, 'multisite_notice' ) );
			return;
		}
		require_once __DIR__ . '/class-wepy-connection.php';
		Connection::boot();
		add_action( 'init', array( __CLASS__, 'serve_verification' ), 0 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_frontend' ) );
		add_action( 'wp_footer', array( __CLASS__, 'floating_launcher' ) );
		add_shortcode( 'wepy_push', array( __CLASS__, 'push_shortcode' ) );
		add_shortcode( 'wepy_form', array( __CLASS__, 'form_shortcode' ) );
		if ( is_admin() ) {
			require_once __DIR__ . '/class-wepy-admin.php';
			Admin::boot();
		}
	}

	public static function activate( $network_wide = false ) {
		if ( $network_wide || is_multisite() ) {
			wp_die( esc_html__( 'Wepy currently supports single-site WordPress only. Multisite installations are not supported.', 'wepy-connect' ) );
		}
		add_option( self::OPTION, self::defaults(), '', false );
	}

	public static function multisite_notice() {
		if ( current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Wepy is inactive on this multisite installation. This release supports single-site WordPress only. Please deactivate the plugin.', 'wepy-connect' ) . '</p></div>';
		}
	}

	public static function deactivate() {
		delete_option( 'wepy_connection_pending' );
		$options = self::settings();
		$options['enabled'] = false;
		$options['verification_token'] = '';
		$options['verification_expires'] = 0;
		self::persist_internal( $options );
	}

	public static function defaults() {
		return array(
			'public_app_id' => '',
			'verification_token' => '',
			'verification_expires' => 0,
			'domain_binding' => '',
			'verified_binding' => '',
			'enabled' => false,
			'floating_launcher' => true,
			'button_label' => __( 'Notification settings', 'wepy-connect' ),
			'form_id' => '',
			'form_title' => __( 'Signup form', 'wepy-connect' ),
			'form_height' => 640,
		);
	}

	public static function settings() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/** Persist trusted lifecycle state without reinterpreting it as a settings form. */
	public static function persist_internal( array $options ) {
		$filter = 'sanitize_option_' . self::OPTION;
		$callback = array( __NAMESPACE__ . '\\Admin', 'sanitize' );
		$priority = has_filter( $filter, $callback );
		if ( false !== $priority ) {
			remove_filter( $filter, $callback, $priority );
		}
		try {
			return update_option( self::OPTION, $options, false );
		} finally {
			if ( false !== $priority ) {
				add_filter( $filter, $callback, $priority );
			}
		}
	}

	public static function valid_id( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $value );
	}

	public static function origin( $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] );
		$host = strtolower( $parts['host'] );
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : null;
		$suffix = $port && ! ( ( 'https' === $scheme && 443 === $port ) || ( 'http' === $scheme && 80 === $port ) ) ? ':' . $port : '';
		return $scheme . '://' . $host . $suffix;
	}

	public static function installation() {
		$home = home_url( '/' );
		$origin = self::origin( $home );
		// Stable across runtime upgrades: an existing subscription owns this scope.
		$worker_url = plugins_url( 'assets/wepy-push-sw.js', WEPY_PLUGIN_FILE );
		$worker_path = wp_parse_url( $worker_url, PHP_URL_PATH );
		$home_path = wp_parse_url( $home, PHP_URL_PATH );
		$error = '';
		$host = wp_parse_url( $home, PHP_URL_HOST );
		$local = 'http' === wp_parse_url( $home, PHP_URL_SCHEME ) && in_array( $host, array( 'localhost', '127.0.0.1' ), true );
		if ( is_multisite() ) {
			$error = __( 'Wepy currently supports single-site WordPress only. Multisite installations are not supported.', 'wepy-connect' );
		} elseif ( 'https' !== wp_parse_url( $home, PHP_URL_SCHEME ) && ! $local ) {
			$error = __( 'Push requires HTTPS. Local development can use localhost or 127.0.0.1.', 'wepy-connect' );
		} elseif ( self::origin( $worker_url ) !== $origin ) {
			$error = __( 'The Wepy worker must be served from this website, not a separate CDN domain. Exclude the Wepy plugin assets from CDN URL rewriting.', 'wepy-connect' );
		} elseif ( ! is_string( $worker_path ) || false !== strpos( $worker_path, '\\' ) || false !== strpos( $worker_path, '%' ) || wp_parse_url( $worker_url, PHP_URL_QUERY ) ) {
			$error = __( 'The plugin asset URL is not a supported service-worker path.', 'wepy-connect' );
		} elseif ( ! is_string( $home_path ) || strlen( $home_path ) > 480 || 1 !== preg_match( '#^/(?:[A-Za-z0-9._~-]+/)*$#D', $home_path ) || in_array( '.', explode( '/', $home_path ), true ) || in_array( '..', explode( '/', $home_path ), true ) ) {
			$error = __( 'The website address needs a standard root or subdirectory path for automatic verification. Encoded or special path characters are not supported.', 'wepy-connect' );
		}
		$worker_path = is_string( $worker_path ) ? $worker_path : '';
		return array(
			'origin' => $origin,
			'worker_path' => $worker_path,
			'worker_scope' => substr( $worker_path, 0, strrpos( $worker_path, '/' ) + 1 ),
			'verification_path' => ( $home_path ? $home_path : '/' ) . '?wepy_push_verification=1',
			'error' => $error,
		);
	}

	/** A code-only override is available to disposable local integration tests. */
	public static function api_origin() {
		return untrailingslashit( apply_filters( 'wepy_api_origin', self::API_ORIGIN ) );
	}

	public static function binding( $options = null ) {
		$options = is_array( $options ) ? $options : self::settings();
		$installation = self::installation();
		return hash( 'sha256', wp_json_encode( array( $options['public_app_id'], self::api_origin(), $installation['origin'], $installation['worker_path'], $installation['worker_scope'] ) ) );
	}

	public static function ready( $options = null ) {
		$options = is_array( $options ) ? $options : self::settings();
		$installation = self::installation();
		return self::valid_id( $options['public_app_id'] ) && ! $installation['error'] && is_string( $options['verified_binding'] ) && hash_equals( self::binding( $options ), $options['verified_binding'] );
	}

	/** Serve only the saved challenge; never reflect a request-supplied token. */
	public static function serve_verification() {
		// This public, read-only proof uses an exact literal check; never normalize a malformed request into a valid one.
		if ( ! isset( $_GET['wepy_push_verification'] ) || ! is_string( $_GET['wepy_push_verification'] ) || '1' !== wp_unslash( $_GET['wepy_push_verification'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public proof; exact literal validation is intentional.
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared against the exact allowed path and query below; sanitizing could change request identity.
		$expected_path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$options = self::settings();
		$token = $options['verification_token'];
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Cache-Control: no-store, max-age=0' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( wp_parse_url( $request_uri, PHP_URL_PATH ) !== ( $expected_path ? $expected_path : '/' ) || 'wepy_push_verification=1' !== wp_parse_url( $request_uri, PHP_URL_QUERY ) ) {
			status_header( 404 );
			exit;
		}
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			status_header( 405 );
			header( 'Allow: GET, HEAD' );
			exit;
		}
		if ( ! is_string( $token ) || 1 !== preg_match( '/^wpv_[A-Za-z0-9_-]{43}$/D', $token ) || (int) $options['verification_expires'] <= time() ) {
			status_header( 404 );
			exit;
		}
		status_header( 200 );
		if ( 'GET' === $method ) {
			echo esc_html( $token );
		}
		exit;
	}

	public static function browser_configuration() {
		$options = self::settings();
		$installation = self::installation();
		return array(
			'apiBaseUrl' => self::api_origin(),
			'publicAppId' => $options['public_app_id'],
			'serviceWorkerPath' => $installation['worker_path'],
			'serviceWorkerScope' => $installation['worker_scope'],
			'sdkVersion' => self::SDK_VERSION,
		);
	}

	public static function enqueue_sdk() {
		wp_enqueue_script( 'wepy-push-sdk', plugins_url( 'assets/push/v' . self::SDK_VERSION . '/wepy-push.js', WEPY_PLUGIN_FILE ), array(), self::SDK_VERSION, true );
	}

	public static function enqueue_frontend() {
		$options = self::settings();
		if ( ! $options['enabled'] || ! self::ready( $options ) ) {
			return;
		}
		self::enqueue_sdk();
		wp_enqueue_style( 'wepy-frontend', plugins_url( 'assets/frontend.css', WEPY_PLUGIN_FILE ), array(), WEPY_VERSION );
		wp_enqueue_script( 'wepy-frontend', plugins_url( 'assets/frontend.js', WEPY_PLUGIN_FILE ), array( 'wepy-push-sdk' ), WEPY_VERSION, true );
		wp_localize_script( 'wepy-frontend', 'wepyFrontend', array(
			'configuration' => self::browser_configuration(),
			'labels' => array(
				'title' => __( 'Notification settings', 'wepy-connect' ),
				'close' => __( 'Close', 'wepy-connect' ),
				'loading' => __( 'Checking this browser…', 'wepy-connect' ),
				'unavailable' => __( 'Notifications are unavailable right now. Please try again later.', 'wepy-connect' ),
				'unsupported' => __( 'This browser cannot receive Push notifications. On iPhone or iPad, add this site to your Home Screen, then open it there.', 'wepy-connect' ),
				'blocked' => __( 'Notifications are blocked. Allow them in your browser’s site settings, then try again.', 'wepy-connect' ),
				'on' => __( 'Notifications are on for this browser.', 'wepy-connect' ),
				'off' => __( 'Notifications are off for this browser.', 'wepy-connect' ),
				'allow' => __( 'Turn on notifications', 'wepy-connect' ),
				'unsubscribe' => __( 'Turn off notifications', 'wepy-connect' ),
				'retry' => __( 'Try again', 'wepy-connect' ),
				'pending' => __( 'Notifications are off in this browser. Your preference will sync when Wepy is reachable.', 'wepy-connect' ),
			),
		) );
	}

	public static function push_shortcode( $attributes = array() ) {
		$options = self::settings();
		if ( ! $options['enabled'] || ! self::ready( $options ) ) {
			return '';
		}
		$attributes = shortcode_atts( array( 'label' => $options['button_label'] ), $attributes, 'wepy_push' );
		$label = is_string( $attributes['label'] ) ? sanitize_text_field( $attributes['label'] ) : '';
		return '<button type="button" class="wepy-push-button" data-wepy-push-open>' . esc_html( $label ? $label : $options['button_label'] ) . '</button>';
	}

	public static function floating_launcher() {
		$options = self::settings();
		if ( $options['floating_launcher'] && $options['enabled'] && self::ready( $options ) ) {
			echo '<div class="wepy-floating-launcher">' . self::push_shortcode() . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode escapes its complete markup.
		}
	}

	public static function form_shortcode( $attributes = array() ) {
		$options = self::settings();
		$attributes = shortcode_atts( array( 'id' => $options['form_id'], 'title' => $options['form_title'], 'height' => $options['form_height'] ), $attributes, 'wepy_form' );
		$id = is_string( $attributes['id'] ) ? trim( $attributes['id'] ) : '';
		if ( ! self::valid_id( $id ) ) {
			return current_user_can( 'manage_options' ) ? '<p>' . esc_html__( 'Wepy: choose a published form in Settings → Wepy, or use a shortcode with a valid form ID.', 'wepy-connect' ) . '</p>' : '';
		}
		$height = is_scalar( $attributes['height'] ) ? max( 320, min( 1600, absint( $attributes['height'] ) ) ) : 640;
		$title = is_string( $attributes['title'] ) ? sanitize_text_field( $attributes['title'] ) : '';
		$title = $title ? $title : __( 'Signup form', 'wepy-connect' );
		$url = self::WEB_ORIGIN . '/forms/' . rawurlencode( strtolower( $id ) );
		return '<div class="wepy-signup-form"><iframe src="' . esc_url( $url ) . '" title="' . esc_attr( $title ) . '" width="100%" height="' . esc_attr( $height ) . '" style="display:block;width:100%;max-width:100%;border:0;border-radius:12px;" loading="lazy" referrerpolicy="no-referrer"></iframe><p><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open signup form in a new tab', 'wepy-connect' ) . '</a></p></div>';
	}
}
