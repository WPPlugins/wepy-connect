<?php
/**
 * Workspace-scoped WordPress connection. Credentials stay on the server.
 *
 * @package Wepy
 * @license GPL-2.0-or-later
 */
namespace Wepy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Connection {
	const OPTION = 'wepy_connection';
	const PENDING_OPTION = 'wepy_connection_pending';

	public static function boot() {
		add_action( 'init', array( __CLASS__, 'serve_proof' ), 0 );
		foreach ( array( 'start', 'poll', 'cancel', 'refresh', 'disconnect' ) as $action ) {
			add_action( 'wp_ajax_wepy_connect_' . $action, array( __CLASS__, 'ajax_' . $action ) );
		}
	}

	public static function record() {
		$value = get_option( self::OPTION, array() );
		return is_array( $value ) ? $value : array();
	}

	private static function site_binding() {
		$site = Plugin::installation();
		return hash( 'sha256', wp_json_encode( array( Plugin::api_origin(), $site['origin'], $site['worker_path'], $site['worker_scope'], $site['verification_path'] ) ) );
	}

	private static function unchanged_connection( $expected ) {
		// A remote request may finish after another PHP request reconnects or disconnects.
		// This option is not autoloaded; evict the request-local cache before rereading it.
		wp_cache_delete( self::OPTION, 'options' );
		$current = self::record();
		foreach ( array( 'credential', 'binding' ) as $key ) {
			if ( ( isset( $expected[ $key ] ) ? $expected[ $key ] : null ) !== ( isset( $current[ $key ] ) ? $current[ $key ] : null ) ) {
				return false;
			}
		}
		return ( isset( $expected['connection']['id'] ) ? $expected['connection']['id'] : null ) === ( isset( $current['connection']['id'] ) ? $current['connection']['id'] : null ) && ( empty( $expected['binding'] ) || hash_equals( self::site_binding(), (string) $expected['binding'] ) );
	}

	private static function encode( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	private static function crypto() {
		if ( ! class_exists( '\ParagonIE_Sodium_Compat' ) ) {
			require_once ABSPATH . WPINC . '/sodium_compat/autoload.php';
		}
	}

	private static function seal( $value ) {
		self::crypto();
		$nonce = random_bytes( 24 );
		$key = hash( 'sha256', wp_salt( 'auth' ) . '|wepy-wordpress-connection-v1', true );
		return 'v1.' . base64_encode( $nonce . \ParagonIE_Sodium_Compat::crypto_secretbox( $value, $nonce, $key ) );
	}

	private static function unseal( $value ) {
		if ( ! is_string( $value ) || 0 !== strpos( $value, 'v1.' ) ) {
			return '';
		}
		try {
			self::crypto();
			$raw = base64_decode( substr( $value, 3 ), true );
			if ( ! is_string( $raw ) || strlen( $raw ) < 41 ) {
				return '';
			}
			$key = hash( 'sha256', wp_salt( 'auth' ) . '|wepy-wordpress-connection-v1', true );
			$result = \ParagonIE_Sodium_Compat::crypto_secretbox_open( substr( $raw, 24 ), substr( $raw, 0, 24 ), $key );
			return is_string( $result ) ? $result : '';
		} catch ( \Throwable $error ) {
			return '';
		}
	}

	private static function credential( $record = null ) {
		$record = is_array( $record ) ? $record : self::record();
		if ( empty( $record['binding'] ) || ! hash_equals( self::site_binding(), (string) $record['binding'] ) || empty( $record['credential'] ) ) {
			return '';
		}
		$value = self::unseal( $record['credential'] );
		return 1 === preg_match( '/^wpcg_[A-Za-z0-9_-]{43}$/D', $value ) ? $value : '';
	}

	public static function connected() {
		$record = self::record();
		return ! empty( $record['connection']['expiresAt'] ) && strtotime( $record['connection']['expiresAt'] ) > time() && '' !== self::credential( $record );
	}

	private static function pending( $fresh = false ) {
		if ( $fresh ) {
			wp_cache_delete( self::PENDING_OPTION, 'options' );
		}
		$value = get_option( self::PENDING_OPTION, array() );
		if ( ! is_array( $value ) || empty( $value['expires'] ) || (int) $value['expires'] <= time() ) {
			return array();
		}
		return $value;
	}

	private static function owns_pending( $pending ) {
		return isset( $pending['user_id'], $pending['session'], $pending['binding'] ) && (int) $pending['user_id'] === get_current_user_id() && hash_equals( (string) $pending['session'], hash( 'sha256', wp_get_session_token() ) ) && hash_equals( (string) $pending['binding'], self::site_binding() );
	}

	public static function view() {
		$record = self::record();
		$pending = self::pending();
		$connected = self::connected();
		return array(
			'connected' => $connected,
			'workspace' => isset( $record['connection']['workspace'] ) ? $record['connection']['workspace'] : null,
			'expiresAt' => isset( $record['connection']['expiresAt'] ) ? $record['connection']['expiresAt'] : null,
			'forms' => $connected && isset( $record['forms'] ) ? $record['forms'] : array(),
			'formsTruncated' => $connected && ! empty( $record['forms_truncated'] ),
			'pending' => self::owns_pending( $pending ) && ! empty( $pending['pairing_id'] ),
			'authorizationUrl' => self::owns_pending( $pending ) && isset( $pending['authorization_url'] ) ? $pending['authorization_url'] : null,
			'pendingExpiresAt' => self::owns_pending( $pending ) ? gmdate( 'c', $pending['expires'] ) : null,
			'pushAvailable' => $connected && ! empty( $record['push'] ),
			'pushPreserved' => ! empty( $record['push_preserved'] ),
		);
	}

	public static function forms() {
		$view = self::view();
		return $view['forms'];
	}

	public static function should_verify_push() {
		$record = self::record();
		return self::connected() && ! empty( $record['auto_verify'] ) && ! Plugin::ready();
	}

	public static function mark_push_attempt() {
		$record = self::record();
		if ( ! empty( $record['auto_verify'] ) ) {
			$record['auto_verify'] = false;
			update_option( self::OPTION, $record, false );
		}
	}

	public static function form_available( $id ) {
		$record = self::record();
		foreach ( self::forms() as $form ) {
			if ( $form['id'] === $id ) {
				return true;
			}
		}
		$response = self::request( 'GET', '/connection?selectedFormId=' . rawurlencode( $id ), null, self::credential( $record ) );
		if ( ! self::unchanged_connection( $record ) || is_wp_error( $response ) || is_wp_error( self::validated_response( $response ) ) ) {
			return false;
		}
		return isset( $response['selectedForm']['id'] ) && $id === $response['selectedForm']['id'];
	}

	public static function verification_path() {
		$site = Plugin::installation();
		return str_replace( '?wepy_push_verification=1', '?wepy_connect_verification=1', $site['verification_path'] );
	}

	public static function proof_token( $secret_hash, $existing_id = '' ) {
		$site = Plugin::installation();
		$value = implode( "\n", array( 'wepy-wordpress-connect:v1', $site['origin'], $site['worker_path'], $site['worker_scope'], self::verification_path(), $secret_hash, $existing_id ) );
		return 'wpc_' . self::encode( hash( 'sha256', $value, true ) );
	}

	public static function serve_proof() {
		// Public, read-only proof. Exact values must not be normalized into an accepted request.
		if ( ! isset( $_GET['wepy_connect_verification'] ) || ! is_string( $_GET['wepy_connect_verification'] ) || '1' !== wp_unslash( $_GET['wepy_connect_verification'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public proof with exact literal validation.
			return;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact path and query identity are checked below.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$pending = self::pending();
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Cache-Control: no-store, max-age=0' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( $uri !== self::verification_path() || empty( $pending['proof'] ) || empty( $pending['binding'] ) || ! hash_equals( self::site_binding(), (string) $pending['binding'] ) || 1 !== preg_match( '/^wpc_[A-Za-z0-9_-]{43}$/D', $pending['proof'] ) ) {
			status_header( 404 );
			exit;
		}
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			status_header( 405 );
			header( 'Allow: GET, HEAD' );
			exit;
		}
		status_header( 200 );
		if ( 'GET' === $method ) {
			echo esc_html( $pending['proof'] );
		}
		exit;
	}

	private static function authorize() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot manage this site’s Wepy connection.', 'wepy-connect' ) ), 403 );
		}
	}

	private static function request( $method, $path, $body = null, $credential = '' ) {
		$site = Plugin::installation();
		$args = array( 'method' => $method, 'timeout' => 15, 'redirection' => 0, 'limit_response_size' => 131072, 'headers' => array( 'Accept' => 'application/json', 'Content-Type' => 'application/json', 'Origin' => $site['origin'] ) );
		if ( $credential ) {
			$args['headers']['Authorization'] = 'Bearer ' . $credential;
		}
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$response = wp_safe_remote_request( Plugin::api_origin() . '/wordpress/connect' . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'wepy_connection_network', __( 'Wepy could not be reached. Your saved setup has been kept. Please try again.', 'wepy-connect' ) );
		}
		$status = wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status >= 300 || ! is_array( $decoded ) ) {
			return new \WP_Error( 'wepy_connection_http', __( 'This connection could not finish. Try again, or reconnect if your access has expired.', 'wepy-connect' ), array( 'status' => $status ) );
		}
		return $decoded;
	}

	private static function fail( $error, $status = 400 ) {
		wp_send_json_error( array( 'message' => $error instanceof \WP_Error ? $error->get_error_message() : $error ), $status );
	}

	public static function ajax_start() {
		self::authorize();
		check_ajax_referer( 'wepy_setup', 'nonce' );
		$site = Plugin::installation();
		if ( $site['error'] ) {
			self::fail( $site['error'] );
		}
		try {
			$secret = self::encode( random_bytes( 32 ) );
			$hash = hash( 'sha256', $secret );
			$options = Plugin::settings();
			$existing = Plugin::valid_id( $options['public_app_id'] ) ? $options['public_app_id'] : '';
			$proof = self::proof_token( $hash, $existing );
			$pending = array( 'proof' => $proof, 'secret' => self::seal( $secret ), 'expires' => time() + 15 * MINUTE_IN_SECONDS, 'user_id' => get_current_user_id(), 'session' => hash( 'sha256', wp_get_session_token() ), 'binding' => self::site_binding() );
			update_option( self::PENDING_OPTION, $pending, false );
		} catch ( \Throwable $error ) {
			self::fail( __( 'A secure connection could not be prepared on this website. Please try again or contact your hosting provider.', 'wepy-connect' ) );
		}
		$body = array( 'siteOrigin' => $site['origin'], 'serviceWorkerPath' => $site['worker_path'], 'serviceWorkerScope' => $site['worker_scope'], 'verificationPath' => self::verification_path(), 'proofToken' => $proof, 'pollSecretHash' => $hash );
		$body['intent'] = isset( $_POST['intent'] ) && is_string( $_POST['intent'] ) && 'PUSH' === sanitize_text_field( wp_unslash( $_POST['intent'] ) ) ? 'PUSH' : 'FORMS';
		if ( $existing ) {
			$body['existingPublicAppId'] = $existing;
		}
		$response = self::request( 'POST', '/pairings', $body, self::connected() ? self::credential() : '' );
		$current = self::pending( true );
		if ( empty( $current['proof'] ) || ! hash_equals( $proof, (string) $current['proof'] ) ) {
			self::fail( __( 'Another connection was started. Use the latest connection tab.', 'wepy-connect' ), 409 );
		}
		if ( is_wp_error( $response ) ) {
			delete_option( self::PENDING_OPTION );
			self::fail( $response );
		}
		$id = isset( $response['pairingId'] ) ? $response['pairingId'] : '';
		$web_origin = untrailingslashit( apply_filters( 'wepy_connect_web_origin', Plugin::WEB_ORIGIN ) );
		$expected_url = $web_origin . '/wordpress/connect?request=' . $id;
		$expires = isset( $response['expiresAt'] ) && is_string( $response['expiresAt'] ) ? strtotime( $response['expiresAt'] ) : false;
		if ( ! Plugin::valid_id( $id ) || empty( $response['authorizationUrl'] ) || $expected_url !== $response['authorizationUrl'] || ! $expires || $expires <= time() ) {
			delete_option( self::PENDING_OPTION );
			self::fail( __( 'Wepy returned an unexpected connection response. Please try again.', 'wepy-connect' ) );
		}
		$current['pairing_id'] = $id;
		$current['authorization_url'] = $expected_url;
		$current['expires'] = min( $current['expires'], $expires );
		update_option( self::PENDING_OPTION, $current, false );
		wp_send_json_success( self::view() );
	}

	private static function validated_response( $response ) {
		$site = Plugin::installation();
		$c = isset( $response['connection'] ) && is_array( $response['connection'] ) ? $response['connection'] : array();
		if ( ! isset( $c['id'], $c['workspace']['id'], $c['workspace']['name'], $c['siteOrigin'], $c['serviceWorkerPath'], $c['serviceWorkerScope'], $c['expiresAt'] ) || ! Plugin::valid_id( $c['id'] ) || ! Plugin::valid_id( $c['workspace']['id'] ) || ! is_string( $c['workspace']['name'] ) || ! is_string( $c['expiresAt'] ) || strtotime( $c['expiresAt'] ) <= time() || $c['siteOrigin'] !== $site['origin'] || $c['serviceWorkerPath'] !== $site['worker_path'] || $c['serviceWorkerScope'] !== $site['worker_scope'] || ! isset( $response['forms'] ) || ! is_array( $response['forms'] ) || count( $response['forms'] ) > 500 ) {
			return new \WP_Error( 'wepy_connection_binding', __( 'The Wepy connection does not match this website. Reconnect from this WordPress site.', 'wepy-connect' ) );
		}
		$forms = array();
		foreach ( $response['forms'] as $form ) {
			if ( ! is_array( $form ) || ! isset( $form['id'], $form['name'], $form['title'] ) || ! Plugin::valid_id( $form['id'] ) || ! is_string( $form['name'] ) || ! is_string( $form['title'] ) ) {
				return new \WP_Error( 'wepy_connection_forms', __( 'The form list could not be read. Please refresh it and try again.', 'wepy-connect' ) );
			}
			$forms[] = array( 'id' => $form['id'], 'name' => wp_html_excerpt( sanitize_text_field( $form['name'] ), 200, '' ), 'title' => wp_html_excerpt( sanitize_text_field( $form['title'] ), 200, '' ) );
		}
		if ( isset( $response['selectedForm'] ) ) {
			$selected = $response['selectedForm'];
			if ( ! is_array( $selected ) || ! isset( $selected['id'], $selected['name'], $selected['title'] ) || ! Plugin::valid_id( $selected['id'] ) || ! is_string( $selected['name'] ) || ! is_string( $selected['title'] ) ) {
				return new \WP_Error( 'wepy_connection_selected_form', __( 'The selected form could not be checked. Please refresh and try again.', 'wepy-connect' ) );
			}
			if ( ! in_array( $selected['id'], array_column( $forms, 'id' ), true ) ) {
				$forms[] = array( 'id' => $selected['id'], 'name' => wp_html_excerpt( sanitize_text_field( $selected['name'] ), 200, '' ), 'title' => wp_html_excerpt( sanitize_text_field( $selected['title'] ), 200, '' ) );
			}
		}
		return array( 'connection' => array( 'id' => $c['id'], 'workspace' => array( 'id' => $c['workspace']['id'], 'name' => wp_html_excerpt( sanitize_text_field( $c['workspace']['name'] ), 200, '' ) ), 'siteOrigin' => $c['siteOrigin'], 'serviceWorkerPath' => $c['serviceWorkerPath'], 'serviceWorkerScope' => $c['serviceWorkerScope'], 'expiresAt' => $c['expiresAt'], 'existingPushCompatible' => isset( $c['existingPushCompatible'] ) && true === $c['existingPushCompatible'] ), 'forms' => $forms, 'forms_truncated' => ! empty( $response['formsTruncated'] ) );
	}

	private static function save_connected( $response, $token = '' ) {
		$validated = self::validated_response( $response );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		$old = self::record();
		$next = $validated;
		$next['credential'] = $token ? self::seal( $token ) : ( isset( $old['credential'] ) ? $old['credential'] : '' );
		$next['binding'] = self::site_binding();
		$next['push'] = ! empty( $response['push'] );
		$next['auto_verify'] = ! $token && ! empty( $old['auto_verify'] );
		wp_cache_delete( Plugin::OPTION, 'options' );
		$options = Plugin::settings();
		$workspace_changed = isset( $old['connection']['workspace']['id'] ) && $old['connection']['workspace']['id'] !== $next['connection']['workspace']['id'];
		if ( $workspace_changed ) {
			$options['form_id'] = '';
		}
		if ( $workspace_changed || ! $next['connection']['existingPushCompatible'] ) {
			$options['enabled'] = false;
			$options['domain_binding'] = '';
			$options['verified_binding'] = '';
			$next['push_preserved'] = (bool) $options['public_app_id'];
		}
		if ( $token && ! empty( $response['push'] ) ) {
			$push = $response['push'];
			if ( ! is_array( $push ) || ! isset( $push['publicAppId'], $push['siteOrigin'], $push['serviceWorkerPath'], $push['serviceWorkerScope'] ) || ! Plugin::valid_id( $push['publicAppId'] ) || $push['siteOrigin'] !== $validated['connection']['siteOrigin'] || $push['serviceWorkerPath'] !== $validated['connection']['serviceWorkerPath'] || $push['serviceWorkerScope'] !== $validated['connection']['serviceWorkerScope'] || ( $options['public_app_id'] && $options['public_app_id'] !== $push['publicAppId'] ) ) {
				return new \WP_Error( 'wepy_connection_push', __( 'Your existing Push installation cannot be replaced by this connection. Keep its current workspace or use a separate website.', 'wepy-connect' ) );
			}
			if ( ! Plugin::ready( $options ) ) {
				if ( empty( $push['verificationToken'] ) || 1 !== preg_match( '/^wpv_[A-Za-z0-9_-]{43}$/D', $push['verificationToken'] ) || empty( $push['verificationExpiresAt'] ) || strtotime( $push['verificationExpiresAt'] ) <= time() ) {
					return new \WP_Error( 'wepy_connection_push_proof', __( 'Push setup needs a fresh verification check. Reconnect and choose Push again.', 'wepy-connect' ) );
				}
				$options['public_app_id'] = $push['publicAppId'];
				$options['verification_token'] = $push['verificationToken'];
				$options['verification_expires'] = min( time() + 15 * MINUTE_IN_SECONDS, strtotime( $push['verificationExpiresAt'] ) );
				$options['domain_binding'] = '';
				$options['verified_binding'] = '';
				$options['enabled'] = false;
				$next['auto_verify'] = true;
			}
		}
		Plugin::persist_internal( $options );
		update_option( self::OPTION, $next, false );
		return true;
	}

	public static function ajax_poll() {
		self::authorize();
		check_ajax_referer( 'wepy_setup', 'nonce' );
		$pending = self::pending();
		if ( ! $pending ) {
			delete_option( self::PENDING_OPTION );
			wp_send_json_success( self::view() );
		}
		if ( ! self::owns_pending( $pending ) || empty( $pending['pairing_id'] ) || ! Plugin::valid_id( $pending['pairing_id'] ) ) {
			self::fail( __( 'Start a new connection from this WordPress session.', 'wepy-connect' ), 403 );
		}
		if ( isset( $pending['polled_at'] ) && time() - $pending['polled_at'] < 3 ) {
			wp_send_json_success( self::view() );
		}
		$pending['polled_at'] = time();
		update_option( self::PENDING_OPTION, $pending, false );
		$secret = self::unseal( $pending['secret'] );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{43}$/D', $secret ) ) {
			delete_option( self::PENDING_OPTION );
			self::fail( __( 'This connection can no longer be completed. Please start again.', 'wepy-connect' ) );
		}
		$response = self::request( 'POST', '/pairings/' . rawurlencode( $pending['pairing_id'] ) . '/claim', array( 'pollSecret' => $secret ) );
		$current = self::pending( true );
		if ( ! self::owns_pending( $current ) || empty( $current['pairing_id'] ) || $pending['pairing_id'] !== $current['pairing_id'] ) {
			self::fail( __( 'A newer connection replaced this request. Use the latest connection tab.', 'wepy-connect' ), 409 );
		}
		if ( is_wp_error( $response ) ) {
			$data = $response->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) && in_array( $data['status'], array( 404, 410 ), true ) ) {
				delete_option( self::PENDING_OPTION );
			}
			self::fail( $response );
		}
		if ( isset( $response['status'] ) && 'PENDING' === $response['status'] ) {
			wp_send_json_success( self::view() );
		}
		if ( ! isset( $response['status'], $response['connectionToken'] ) || 'CONNECTED' !== $response['status'] || ! is_string( $response['connectionToken'] ) || 1 !== preg_match( '/^wpcg_[A-Za-z0-9_-]{43}$/D', $response['connectionToken'] ) ) {
			self::fail( __( 'The connection response could not be accepted. Please start again.', 'wepy-connect' ) );
		}
		try {
			$saved = self::save_connected( $response, $response['connectionToken'] );
		} catch ( \Throwable $error ) {
			self::fail( __( 'The connection could not be saved securely. Please try again.', 'wepy-connect' ) );
		}
		if ( is_wp_error( $saved ) ) {
			self::fail( $saved );
		}
		delete_option( self::PENDING_OPTION );
		wp_send_json_success( array_merge( self::view(), array( 'justConnected' => true ) ) );
	}

	public static function ajax_refresh() {
		self::authorize();
		check_ajax_referer( 'wepy_setup', 'nonce' );
		$record = self::record();
		$token = self::credential( $record );
		if ( ! $token ) {
			wp_send_json_error( array( 'message' => __( 'Reconnect to Wepy to refresh your form list. Your saved form still works.', 'wepy-connect' ), 'connectionRequired' => true ), 401 );
		}
		$search = isset( $_POST['formSearch'] ) && is_string( $_POST['formSearch'] ) ? wp_html_excerpt( sanitize_text_field( wp_unslash( $_POST['formSearch'] ) ), 80, '' ) : '';
		$selected = isset( $_POST['selectedFormId'] ) && is_string( $_POST['selectedFormId'] ) ? sanitize_text_field( wp_unslash( $_POST['selectedFormId'] ) ) : Plugin::settings()['form_id'];
		$query = '?formSearch=' . rawurlencode( $search );
		if ( Plugin::valid_id( $selected ) ) {
			$query .= '&selectedFormId=' . rawurlencode( $selected );
		}
		$response = self::request( 'GET', '/connection' . $query, null, $token );
		if ( ! self::unchanged_connection( $record ) ) {
			self::fail( __( 'Your Wepy connection changed while this request was running. Reload settings to continue.', 'wepy-connect' ), 409 );
		}
		if ( is_wp_error( $response ) ) {
			$data = $response->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) && in_array( $data['status'], array( 401, 403, 410 ), true ) ) {
				$record = self::record();
				unset( $record['credential'], $record['forms'] );
				update_option( self::OPTION, $record, false );
				wp_send_json_error( array( 'message' => __( 'Reconnect to Wepy to refresh your form list. Your saved form still works.', 'wepy-connect' ), 'connectionRequired' => true ), 401 );
			}
			self::fail( $response );
		}
		$saved = self::save_connected( $response );
		if ( is_wp_error( $saved ) ) {
			self::fail( $saved );
		}
		wp_send_json_success( self::view() );
	}

	public static function ajax_cancel() {
		self::authorize();
		check_ajax_referer( 'wepy_setup', 'nonce' );
		$pending = self::pending();
		if ( ! $pending ) {
			delete_option( self::PENDING_OPTION );
			wp_send_json_success( self::view() );
		}
		if ( ! self::owns_pending( $pending ) || empty( $pending['pairing_id'] ) || ! Plugin::valid_id( $pending['pairing_id'] ) ) {
			self::fail( __( 'Cancel this request from the WordPress session that started it.', 'wepy-connect' ), 403 );
		}
		$secret = self::unseal( $pending['secret'] );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{43}$/D', $secret ) ) {
			self::fail( __( 'This request can no longer be read. It will expire automatically; start a new connection to continue.', 'wepy-connect' ) );
		}
		$response = self::request( 'POST', '/pairings/' . rawurlencode( $pending['pairing_id'] ) . '/cancel', array( 'pollSecret' => $secret ) );
		if ( is_wp_error( $response ) ) {
			$data = $response->get_error_data();
			if ( is_array( $data ) && isset( $data['status'] ) && 409 === $data['status'] ) {
				self::fail( __( 'The connection has already completed. Reload settings to review it before disconnecting.', 'wepy-connect' ), 409 );
			}
			if ( ! is_array( $data ) || ! isset( $data['status'] ) || ! in_array( $data['status'], array( 404, 410 ), true ) ) {
				self::fail( __( 'Cancellation could not be confirmed. Please try Cancel connection again.', 'wepy-connect' ) );
			}
		}
		$current = self::pending( true );
		if ( ! empty( $current['pairing_id'] ) && $current['pairing_id'] === $pending['pairing_id'] && self::owns_pending( $current ) ) {
			delete_option( self::PENDING_OPTION );
		}
		wp_send_json_success( self::view() );
	}

	public static function ajax_disconnect() {
		self::authorize();
		check_ajax_referer( 'wepy_setup', 'nonce' );
		$record = self::record();
		$token = self::credential( $record );
		if ( $token ) {
			$response = self::request( 'DELETE', '/connection', null, $token );
			if ( ! self::unchanged_connection( $record ) ) {
				self::fail( __( 'Your Wepy connection changed while this request was running. Reload settings to continue.', 'wepy-connect' ), 409 );
			}
			if ( is_wp_error( $response ) ) {
				$data = $response->get_error_data();
				if ( ! is_array( $data ) || ! isset( $data['status'] ) || ! in_array( $data['status'], array( 401, 403, 410 ), true ) ) {
					self::fail( __( 'Wepy could not confirm disconnection. Your connection was kept so you can try again.', 'wepy-connect' ) );
				}
			}
		}
		$record = self::record();
		unset( $record['credential'], $record['forms'], $record['push'], $record['auto_verify'] );
		update_option( self::OPTION, $record, false );
		delete_option( self::PENDING_OPTION );
		$options = Plugin::settings();
		$options['enabled'] = false;
		Plugin::persist_internal( $options );
		wp_send_json_success( self::view() );
	}
}
