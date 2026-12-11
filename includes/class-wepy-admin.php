<?php
/**
 * WordPress settings and administrator-only installation checks.
 *
 * @package Wepy
 * @license GPL-2.0-or-later
 */

namespace Wepy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Admin {
	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_wepy_verify_domain', array( __CLASS__, 'verify_domain' ) );
		add_action( 'wp_ajax_wepy_complete_setup', array( __CLASS__, 'complete_setup' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WEPY_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		add_options_page( __( 'Wepy', 'wepy-connect' ), __( 'Wepy', 'wepy-connect' ), 'manage_options', 'wepy', array( __CLASS__, 'page' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=wepy' ) ) . '">' . esc_html__( 'Settings', 'wepy-connect' ) . '</a>' );
		return $links;
	}

	public static function register_settings() {
		register_setting( 'wepy', Plugin::OPTION, array( 'type' => 'array', 'sanitize_callback' => array( __CLASS__, 'sanitize' ), 'default' => Plugin::defaults(), 'show_in_rest' => false ) );
		add_settings_section( 'wepy_connection', __( 'Connect Push notifications', 'wepy-connect' ), '__return_false', 'wepy-connect' );
		add_settings_field( 'public_app_id', __( 'Public app ID', 'wepy-connect' ), array( __CLASS__, 'text_field' ), 'wepy', 'wepy_connection', array( 'label_for' => 'wepy-public_app_id', 'key' => 'public_app_id', 'description' => __( 'Copy the public app ID from Wepy → Settings → Channels → Push.', 'wepy-connect' ) ) );
		add_settings_field( 'verification_token', __( 'Verification code', 'wepy-connect' ), array( __CLASS__, 'text_field' ), 'wepy', 'wepy_connection', array( 'label_for' => 'wepy-verification_token', 'key' => 'verification_token', 'description' => __( 'Paste a fresh verification code. It expires after 15 minutes and is removed after successful verification. Do not paste private VAPID keys or identity-signing secrets.', 'wepy-connect' ) ) );
		add_settings_field( 'enabled', __( 'Push notifications', 'wepy-connect' ), array( __CLASS__, 'checkbox_field' ), 'wepy', 'wepy_connection', array( 'label_for' => 'wepy-enabled', 'key' => 'enabled', 'label' => __( 'Enable Push', 'wepy-connect' ) ) );
		add_settings_field( 'floating_launcher', __( 'Notification button', 'wepy-connect' ), array( __CLASS__, 'checkbox_field' ), 'wepy', 'wepy_connection', array( 'label_for' => 'wepy-floating_launcher', 'key' => 'floating_launcher', 'label' => __( 'Show a notification settings button in the bottom corner', 'wepy-connect' ) ) );
		add_settings_field( 'button_label', __( 'Button text', 'wepy-connect' ), array( __CLASS__, 'text_field' ), 'wepy', 'wepy_connection', array( 'label_for' => 'wepy-button_label', 'key' => 'button_label', 'description' => __( 'You can also place the button yourself with [wepy_push]. Visitors choose whether to subscribe.', 'wepy-connect' ) ) );
		add_settings_section( 'wepy_forms', __( 'Signup forms', 'wepy-connect' ), '__return_false', 'wepy-connect' );
		add_settings_field( 'form_id', __( 'Default form ID', 'wepy-connect' ), array( __CLASS__, 'text_field' ), 'wepy', 'wepy_forms', array( 'label_for' => 'wepy-form_id', 'key' => 'form_id', 'description' => __( 'Optional. Copy the ID from a published Wepy form. Forms work independently of Push.', 'wepy-connect' ) ) );
		add_settings_field( 'form_title', __( 'Form title', 'wepy-connect' ), array( __CLASS__, 'text_field' ), 'wepy', 'wepy_forms', array( 'label_for' => 'wepy-form_title', 'key' => 'form_title', 'description' => __( 'A descriptive accessible title, such as “Weekly updates signup”.', 'wepy-connect' ) ) );
		add_settings_field( 'form_height', __( 'Form height', 'wepy-connect' ), array( __CLASS__, 'text_field' ), 'wepy', 'wepy_forms', array( 'label_for' => 'wepy-form_height', 'key' => 'form_height', 'description' => __( 'Height in pixels, from 320 to 1600. The form always fits the available width.', 'wepy-connect' ) ) );
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( __( 'Wepy', 'wepy-connect' ), '<p>' . esc_html__( 'When you choose to receive Push notifications, this website shares your browser subscription and notification preference with Wepy to deliver and manage those notifications. A signup form embedded from Wepy sends the details you submit directly to Wepy. Wepy does not receive your WordPress account or store customer list through this plugin.', 'wepy-connect' ) . '</p><p><a href="https://www.wepy.ai/privacy">' . esc_html__( 'Wepy’s privacy policy', 'wepy-connect' ) . '</a></p>' );
		}
	}

	public static function sanitize( $input ) {
		$old = Plugin::settings();
		if ( ! current_user_can( 'manage_options' ) || ! is_array( $input ) ) {
			return $old;
		}
		$result = $old;
		foreach ( array( 'public_app_id', 'form_id' ) as $key ) {
			$value = isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? strtolower( trim( $input[ $key ] ) ) : '';
			if ( '' !== $value && ! Plugin::valid_id( $value ) ) {
				add_settings_error( Plugin::OPTION, 'wepy-invalid-id', __( 'Enter a valid application or form ID. Your previous settings were kept.', 'wepy-connect' ) );
				return $old;
			}
			if ( 'public_app_id' === $key && Connection::connected() ) {
				$value = $old[ $key ];
			}
			if ( 'form_id' === $key && $value && $value !== $old['form_id'] && Connection::connected() && ! Connection::form_available( $value ) ) {
				add_settings_error( Plugin::OPTION, 'wepy-form-unavailable', __( 'Choose a published form from this workspace. Your previous settings were kept.', 'wepy-connect' ) );
				return $old;
			}
			$result[ $key ] = $value;
		}
		$token = isset( $input['verification_token'] ) && is_string( $input['verification_token'] ) ? trim( $input['verification_token'] ) : '';
		if ( '' !== $token && 1 !== preg_match( '/^wpv_[A-Za-z0-9_-]{43}$/D', $token ) ) {
			add_settings_error( Plugin::OPTION, 'wepy-invalid-token', __( 'Enter the short-lived Wepy verification token beginning with wpv_. Your previous settings were kept.', 'wepy-connect' ) );
			return $old;
		}
		$changed = $result['public_app_id'] !== $old['public_app_id'] || ( $token && $token !== $old['verification_token'] );
		if ( $changed ) {
			$result['domain_binding'] = '';
			$result['verified_binding'] = '';
			$result['verification_token'] = '';
			$result['verification_expires'] = 0;
		}
		if ( $token && ( $token !== $old['verification_token'] || $result['public_app_id'] !== $old['public_app_id'] ) ) {
			$result['verification_token'] = $token;
			$result['verification_expires'] = time() + 15 * MINUTE_IN_SECONDS;
		}
		foreach ( array( 'button_label', 'form_title' ) as $key ) {
			$value = isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? sanitize_text_field( $input[ $key ] ) : '';
			$result[ $key ] = $value ? wp_html_excerpt( $value, 100, '' ) : Plugin::defaults()[ $key ];
		}
		$result['form_height'] = isset( $input['form_height'] ) && is_scalar( $input['form_height'] ) ? max( 320, min( 1600, absint( $input['form_height'] ) ) ) : 640;
		$result['floating_launcher'] = isset( $input['floating_launcher'] ) && '1' === $input['floating_launcher'];
		$result['enabled'] = isset( $input['enabled'] ) && '1' === $input['enabled'] && Plugin::ready( $result );
		if ( isset( $input['enabled'] ) && '1' === $input['enabled'] && ! Plugin::ready( $result ) ) {
			add_settings_error( Plugin::OPTION, 'wepy-verify-first', __( 'Settings saved. Verify this installation before enabling Push.', 'wepy-connect' ), 'warning' );
		}
		return $result;
	}

	public static function text_field( $args ) {
		$options = Plugin::settings();
		$key = $args['key'];
		$value = 'verification_token' === $key ? '' : $options[ $key ];
		$type = 'form_height' === $key ? 'number' : ( 'verification_token' === $key ? 'password' : 'text' );
		?>
		<input class="regular-text" id="<?php echo esc_attr( 'wepy-' . $key ); ?>" name="<?php echo esc_attr( Plugin::OPTION . '[' . $key . ']' ); ?>" type="<?php echo esc_attr( $type ); ?>" value="<?php echo esc_attr( $value ); ?>" autocomplete="off" <?php if ( ! empty( $args['readonly'] ) ) { echo 'readonly'; } ?> <?php if ( 'form_height' === $key ) { echo 'min="320" max="1600"'; } ?> aria-describedby="<?php echo esc_attr( 'wepy-' . $key . '-description' ); ?>">
		<p class="description" id="<?php echo esc_attr( 'wepy-' . $key . '-description' ); ?>"><?php echo esc_html( $args['description'] ); ?></p>
		<?php
		if ( 'verification_token' === $key && $options['verification_token'] && (int) $options['verification_expires'] > time() ) {
			echo '<p class="description">' . esc_html__( 'A verification token is saved. Leave this blank to keep it.', 'wepy-connect' ) . '</p>';
		}
	}

	public static function checkbox_field( $args ) {
		$options = Plugin::settings();
		$key = $args['key'];
		$disabled = 'enabled' === $key && ! Plugin::ready( $options );
		?>
		<label><input id="<?php echo esc_attr( 'wepy-' . $key ); ?>" name="<?php echo esc_attr( Plugin::OPTION . '[' . $key . ']' ); ?>" type="checkbox" value="1" <?php checked( (bool) $options[ $key ] ); ?> <?php disabled( $disabled ); ?>> <?php echo esc_html( $args['label'] ); ?></label>
		<?php
		if ( $disabled ) {
				echo '<p class="description">' . esc_html__( 'Finish Push setup before enabling notifications.', 'wepy-connect' ) . '</p>';
		}
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$options = Plugin::settings();
		$installation = Plugin::installation();
		$ready = Plugin::ready( $options );
		$connection = Connection::view();
		$connected = $connection['connected'];
		$has_form = (bool) $options['form_id'];
		$has_push = Plugin::valid_id( $options['public_app_id'] );
		$fresh = ! $connected && ! $has_form && ! $has_push;
		?>
		<div class="wrap wepy-admin">
			<header class="wepy-header">
				<div class="wepy-brand"><img src="<?php echo esc_url( plugins_url( 'assets/wepy-logo.svg', WEPY_PLUGIN_FILE ) ); ?>" alt="" width="58" height="29"><h1><?php esc_html_e( 'Wepy', 'wepy-connect' ); ?></h1></div>
				<p class="wepy-intro"><?php esc_html_e( 'Connect your site to Wepy. You can use signup forms, browser notifications, or both.', 'wepy-connect' ); ?></p>
			</header>
			<?php settings_errors(); ?>
			<?php if ( $installation['error'] ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $installation['error'] ); ?></p></div>
			<?php endif; ?>
			<section class="wepy-card wepy-connection-card" aria-labelledby="wepy-connection-heading">
				<div class="wepy-card-heading"><h2 id="wepy-connection-heading"><?php esc_html_e( 'Your Wepy connection', 'wepy-connect' ); ?></h2><span class="wepy-status-badge <?php echo $connected ? 'is-connected' : ''; ?>"><?php echo esc_html( $connected ? __( 'Connected', 'wepy-connect' ) : __( 'Not connected', 'wepy-connect' ) ); ?></span></div>
				<?php if ( $connected ) : ?>
					<p class="wepy-workspace-name"><?php echo esc_html( $connection['workspace']['name'] ); ?></p>
					<p class="description"><?php esc_html_e( 'Forms and Push setup use this workspace. Create forms and send campaigns in Wepy.', 'wepy-connect' ); ?></p>
					<div class="wepy-actions"><button class="button" type="button" data-wepy-connect><?php esc_html_e( 'Reconnect', 'wepy-connect' ); ?></button><button class="button" type="button" id="wepy-disconnect-open"><?php esc_html_e( 'Disconnect', 'wepy-connect' ); ?></button></div>
				<?php else : ?>
					<p><?php esc_html_e( 'Sign in to Wepy, then choose the workspace for this website.', 'wepy-connect' ); ?></p>
					<?php if ( $connection['workspace'] ) : ?><p class="description"><?php esc_html_e( 'Reconnect to refresh your form list. Existing form embeds keep working.', 'wepy-connect' ); ?></p><?php endif; ?>
					<button class="button button-primary" type="button" data-wepy-connect <?php disabled( (bool) $installation['error'] ); ?>><?php esc_html_e( 'Connect to Wepy', 'wepy-connect' ); ?></button>
				<?php endif; ?>
				<p id="wepy-connection-status" role="status" aria-live="polite"><?php echo esc_html( $connection['pending'] ? __( 'Finish connecting in the Wepy tab, then return here.', 'wepy-connect' ) : '' ); ?></p>
				<a id="wepy-approval-link" class="button" href="<?php echo esc_url( $connection['authorizationUrl'] ? $connection['authorizationUrl'] : Plugin::WEB_ORIGIN . '/wordpress/connect' ); ?>" target="_blank" rel="noopener noreferrer" <?php echo $connection['pending'] ? '' : 'hidden'; ?>><?php esc_html_e( 'Continue in Wepy', 'wepy-connect' ); ?></a>
				<button id="wepy-connect-cancel" class="button" type="button" <?php echo $connection['pending'] ? '' : 'hidden'; ?>><?php esc_html_e( 'Cancel connection', 'wepy-connect' ); ?></button>
			</section>
			<form action="options.php" method="post" id="wepy-settings-form">
				<?php settings_fields( 'wepy' ); ?>
				<fieldset id="wepy-settings-fields" <?php disabled( $connection['pending'] ); ?>>
					<section class="wepy-card" aria-labelledby="wepy-forms-heading">
						<div class="wepy-card-heading"><h2 id="wepy-forms-heading"><?php esc_html_e( 'Signup forms', 'wepy-connect' ); ?></h2><a href="https://www.wepy.ai/dashboard/audience/forms" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Manage forms in Wepy', 'wepy-connect' ); ?></a></div>
						<p><?php esc_html_e( 'Collect email addresses for your newsletter or other details with a Wepy form.', 'wepy-connect' ); ?></p>
						<?php if ( $connected ) : ?>
							<div class="wepy-field"><label for="wepy-form-search"><?php esc_html_e( 'Search forms', 'wepy-connect' ); ?></label><input type="search" id="wepy-form-search" class="regular-text" maxlength="80" placeholder="<?php esc_attr_e( 'Search by name', 'wepy-connect' ); ?>" autocomplete="off"></div>
							<div class="wepy-field"><label for="wepy-form_id"><?php esc_html_e( 'Signup form', 'wepy-connect' ); ?></label><div class="wepy-picker-row"><select id="wepy-form_id" name="wepy_settings[form_id]" aria-describedby="wepy-forms-status"><option value=""><?php esc_html_e( 'Choose a published form', 'wepy-connect' ); ?></option><?php $found = false; foreach ( $connection['forms'] as $form ) : $found = $found || $form['id'] === $options['form_id']; ?><option value="<?php echo esc_attr( $form['id'] ); ?>" <?php selected( $options['form_id'], $form['id'] ); ?>><?php echo esc_html( $form['name'] ); ?></option><?php endforeach; ?><?php if ( $options['form_id'] && ! $found ) : ?><option value="<?php echo esc_attr( $options['form_id'] ); ?>" selected><?php esc_html_e( 'Previously saved form', 'wepy-connect' ); ?></option><?php endif; ?></select><button class="button" type="button" id="wepy-refresh-forms"><?php esc_html_e( 'Refresh forms', 'wepy-connect' ); ?></button></div><p id="wepy-forms-status" class="description" role="status" aria-live="polite"><?php esc_html_e( 'Only published forms from your connected workspace appear here.', 'wepy-connect' ); ?></p></div>
						<?php else : ?>
							<p><?php echo esc_html( $has_form ? __( 'Connect to choose forms by name. Your existing saved form and shortcodes keep working.', 'wepy-connect' ) : __( 'Choose a published form from your Wepy workspace after connecting.', 'wepy-connect' ) ); ?></p>
						<?php endif; ?>
						<details class="wepy-details" <?php echo ! $connected && ! $has_form ? 'hidden' : ''; ?>><summary><?php esc_html_e( 'Form display settings', 'wepy-connect' ); ?></summary><div class="wepy-fields-grid"><div class="wepy-field"><label for="wepy-form_title"><?php esc_html_e( 'Form title', 'wepy-connect' ); ?></label><?php self::text_field( array( 'key' => 'form_title', 'description' => __( 'A short description for screen-reader users, such as “Weekly updates signup”.', 'wepy-connect' ) ) ); ?></div><div class="wepy-field"><label for="wepy-form_height"><?php esc_html_e( 'Form height', 'wepy-connect' ); ?></label><?php self::text_field( array( 'key' => 'form_height', 'description' => __( '320–1600 pixels. Width adjusts to the page.', 'wepy-connect' ) ) ); ?></div></div></details>
						<div class="wepy-shortcode-note" <?php echo ! $connected && ! $has_form ? 'hidden' : ''; ?>><p><?php esc_html_e( 'Save your choice, then add a Shortcode block to your page:', 'wepy-connect' ); ?></p><div class="wepy-copy-row"><code id="wepy-form-code">[wepy_form]</code><button class="button button-small" type="button" data-wepy-copy="[wepy_form]"><?php esc_html_e( 'Copy shortcode', 'wepy-connect' ); ?></button></div><details class="wepy-details"><summary><?php esc_html_e( 'Use a different form on another page', 'wepy-connect' ); ?></summary><p class="description"><?php esc_html_e( 'Select a form above and copy its shortcode here. Your saved default changes only when you save settings.', 'wepy-connect' ); ?></p><div class="wepy-copy-row" id="wepy-specific-form-row" <?php echo $options['form_id'] ? '' : 'hidden'; ?>><code id="wepy-specific-form-code"><?php echo esc_html( '[wepy_form id="' . $options['form_id'] . '"]' ); ?></code><button class="button button-small" type="button" id="wepy-copy-specific-form" data-wepy-copy="<?php echo esc_attr( '[wepy_form id="' . $options['form_id'] . '"]' ); ?>"><?php esc_html_e( 'Copy this form’s shortcode', 'wepy-connect' ); ?></button></div></details></div>
					</section>
					<section class="wepy-card" aria-labelledby="wepy-push-heading">
						<div class="wepy-card-heading"><h2 id="wepy-push-heading"><?php esc_html_e( 'Push notifications', 'wepy-connect' ); ?></h2><span class="wepy-optional"><?php esc_html_e( 'Optional', 'wepy-connect' ); ?></span></div>
						<p><?php esc_html_e( 'Visitors choose Allow in their browser to receive notifications. They can subscribe without an email address.', 'wepy-connect' ); ?></p>
						<?php if ( $connection['pushPreserved'] ) : ?><p class="wepy-inline-notice"><?php esc_html_e( 'Your previous Push installation is preserved but turned off for this workspace. Reconnect to its workspace to continue using it.', 'wepy-connect' ); ?></p><?php endif; ?>
						<?php if ( $connected ) : ?><p><button class="button" type="button" data-wepy-connect="PUSH"><?php esc_html_e( 'Set up Push', 'wepy-connect' ); ?></button></p><?php endif; ?>
						<div id="wepy-push-options" <?php echo $has_push ? '' : 'hidden'; ?>><p id="wepy-setup-status" role="status" aria-live="polite"><?php echo esc_html( $ready ? __( 'Push setup verified. Choose Enable Push below when you are ready.', 'wepy-connect' ) : ( $options['public_app_id'] ? __( 'Finish the website and browser check before enabling Push.', 'wepy-connect' ) : __( 'Connect to Wepy and choose Push notifications to set this up without copying keys or uploading files.', 'wepy-connect' ) ) ); ?></p>
						<div class="wepy-actions"><button type="button" class="button" id="wepy-verify" <?php disabled( ! Plugin::valid_id( $options['public_app_id'] ) || (bool) $installation['error'] ); ?>><?php echo esc_html( $ready ? __( 'Check Push setup', 'wepy-connect' ) : __( 'Finish Push setup', 'wepy-connect' ) ); ?></button></div>
						<div class="wepy-field"><?php self::checkbox_field( array( 'key' => 'enabled', 'label' => __( 'Enable Push', 'wepy-connect' ) ) ); ?></div>
						<div class="wepy-field"><?php self::checkbox_field( array( 'key' => 'floating_launcher', 'label' => __( 'Show a notification settings button in the bottom corner', 'wepy-connect' ) ) ); ?></div>
						<div class="wepy-field"><label for="wepy-button_label"><?php esc_html_e( 'Button text', 'wepy-connect' ); ?></label><?php self::text_field( array( 'key' => 'button_label', 'description' => __( 'Or place the button in your page with [wepy_push]. No permission prompt opens on page load.', 'wepy-connect' ) ) ); ?></div>
						<details class="wepy-details" id="wepy-test-controls" <?php echo $ready ? '' : 'hidden'; ?>><summary><?php esc_html_e( 'Test this browser', 'wepy-connect' ); ?></summary><p><?php esc_html_e( 'Subscribe this browser, create a pairing code, then send a test from Wepy. Only use a browser you control.', 'wepy-connect' ); ?></p><div class="wepy-actions"><button type="button" class="button" id="wepy-subscribe-test" <?php disabled( ! $ready ); ?>><?php esc_html_e( 'Subscribe this browser', 'wepy-connect' ); ?></button><button type="button" class="button" id="wepy-pair-test" <?php disabled( ! $ready ); ?>><?php esc_html_e( 'Create test-device code', 'wepy-connect' ); ?></button><button type="button" class="button" id="wepy-unsubscribe-test" <?php disabled( ! $ready ); ?>><?php esc_html_e( 'Unsubscribe this browser', 'wepy-connect' ); ?></button></div></details></div>
					</section>
					<details class="wepy-card wepy-details" id="wepy-advanced"><summary><?php esc_html_e( 'Advanced manual setup', 'wepy-connect' ); ?></summary><p><?php esc_html_e( 'For existing manual installations or troubleshooting. Connecting above fills Push details automatically; existing shortcode IDs still work.', 'wepy-connect' ); ?></p>
						<div class="wepy-field"><label for="wepy-public_app_id"><?php esc_html_e( 'Public app ID', 'wepy-connect' ); ?></label><?php self::text_field( array( 'key' => 'public_app_id', 'readonly' => $connected, 'description' => __( 'The public website application ID. Reconnect to Wepy to change guided setup.', 'wepy-connect' ) ) ); ?></div>
						<div class="wepy-field"><label for="wepy-verification_token"><?php esc_html_e( 'Verification code', 'wepy-connect' ); ?></label><?php self::text_field( array( 'key' => 'verification_token', 'description' => __( 'A fresh short-lived code for manual setup. Never enter private VAPID keys, identity secrets or account API keys here.', 'wepy-connect' ) ) ); ?></div>
						<?php if ( ! $connected ) : ?><div class="wepy-field"><label for="wepy-form_id"><?php esc_html_e( 'Default form ID', 'wepy-connect' ); ?></label><?php self::text_field( array( 'key' => 'form_id', 'description' => __( 'Optional: retain a form saved by an older plugin installation.', 'wepy-connect' ) ) ); ?></div><?php endif; ?>
						<dl class="wepy-installation"><?php foreach ( array( 'origin' => __( 'Website origin', 'wepy-connect' ), 'worker_path' => __( 'Service-worker path', 'wepy-connect' ), 'worker_scope' => __( 'Service-worker scope', 'wepy-connect' ) ) as $key => $label ) : ?><?php /* translators: %s: installation value label, such as Website origin. */ $copy_label = sprintf( __( 'Copy %s', 'wepy-connect' ), $label ); ?><div><dt><?php echo esc_html( $label ); ?></dt><dd><code><?php echo esc_html( $installation[ $key ] ); ?></code><button type="button" class="button button-small" data-wepy-copy="<?php echo esc_attr( $installation[ $key ] ); ?>" aria-label="<?php echo esc_attr( $copy_label ); ?>"><?php esc_html_e( 'Copy', 'wepy-connect' ); ?></button></dd></div><?php endforeach; ?></dl>
						<p class="description"><?php esc_html_e( 'Keep the plugin folder and worker paths unchanged after visitors subscribe. No root-directory uploads are needed.', 'wepy-connect' ); ?></p><?php if ( $fresh ) { submit_button( __( 'Save manual settings', 'wepy-connect' ) ); } ?>
					</details>
					<?php if ( ! $fresh ) { submit_button( __( 'Save settings', 'wepy-connect' ) ); } ?>
				</fieldset>
			</form>
			<p class="wepy-footer-links"><a href="https://www.wepy.ai/docs/wordpress-plugin" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Setup guide', 'wepy-connect' ); ?></a><a href="https://www.wepy.ai/privacy" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy', 'wepy-connect' ); ?></a><a href="https://www.wepy.ai/terms" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms', 'wepy-connect' ); ?></a></p>
			<dialog id="wepy-disconnect-dialog" aria-labelledby="wepy-disconnect-title"><h2 id="wepy-disconnect-title"><?php esc_html_e( 'Disconnect Wepy?', 'wepy-connect' ); ?></h2><p><?php esc_html_e( 'Your signup forms stay on your pages. Notification controls turn off, while existing subscribers and their history stay in Wepy. Pause the application in Wepy to stop sends.', 'wepy-connect' ); ?></p><p><?php esc_html_e( 'To change workspace, disconnect first. Choosing another workspace clears the saved default form; shortcodes with a form ID keep working.', 'wepy-connect' ); ?></p><div class="wepy-actions"><button class="button button-primary" type="button" id="wepy-disconnect-cancel"><?php esc_html_e( 'Keep connection', 'wepy-connect' ); ?></button><button class="button" type="button" id="wepy-disconnect-confirm"><?php esc_html_e( 'Disconnect', 'wepy-connect' ); ?></button></div></dialog>
		</div>
		<?php
	}

	public static function assets( $hook ) {
		if ( 'settings_page_wepy' !== $hook || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_style( 'wepy-admin', plugins_url( 'assets/admin.css', WEPY_PLUGIN_FILE ), array(), WEPY_VERSION );
		Plugin::enqueue_sdk();
		wp_enqueue_script( 'wepy-admin', plugins_url( 'assets/admin.js', WEPY_PLUGIN_FILE ), array( 'wepy-push-sdk' ), WEPY_VERSION, true );
		wp_enqueue_script( 'wepy-connection', plugins_url( 'assets/connection.js', WEPY_PLUGIN_FILE ), array( 'wepy-admin' ), WEPY_VERSION, true );
		wp_localize_script( 'wepy-admin', 'wepyAdmin', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( 'wepy_setup' ),
			'configuration' => Plugin::browser_configuration(),
			'ready' => Plugin::ready(),
			'connection' => Connection::view(),
			'connectWebOrigin' => untrailingslashit( apply_filters( 'wepy_connect_web_origin', Plugin::WEB_ORIGIN ) ),
			'autoVerify' => Connection::should_verify_push(),
			'connectionLabels' => array(
				'opening' => __( 'Opening Wepy…', 'wepy-connect' ),
				'preparing' => __( 'Preparing a secure connection…', 'wepy-connect' ),
				'waiting' => __( 'Finish connecting in the Wepy tab, then return here. This page will update automatically.', 'wepy-connect' ),
				'connected' => __( 'Connected. Loading your workspace…', 'wepy-connect' ),
				'cancelled' => __( 'Connection request cancelled. Your saved setup has been kept.', 'wepy-connect' ),
				'reconnectNeeded' => __( 'Reconnect needed', 'wepy-connect' ),
				'failed' => __( 'The connection could not finish. Please try again.', 'wepy-connect' ),
				'expired' => __( 'This connection request ended. Select Connect to Wepy to start again.', 'wepy-connect' ),
				'saveFirst' => __( 'Save your settings before changing the connection.', 'wepy-connect' ),
				'loadingForms' => __( 'Loading published forms…', 'wepy-connect' ),
				'chooseForm' => __( 'Choose a published form', 'wepy-connect' ),
				'untitledForm' => __( 'Untitled form', 'wepy-connect' ),
				'previousForm' => __( 'Previously selected form', 'wepy-connect' ),
				'refineSearch' => __( 'Showing the first 200 matches. Refine your search to find another form.', 'wepy-connect' ),
				'formsReady' => __( 'Published forms are up to date. Your current selection has been kept.', 'wepy-connect' ),
				'noForms' => __( 'No published forms found. Publish a form in Wepy or try another search.', 'wepy-connect' ),
			),
			'labels' => array(
				'checking' => __( 'Verifying the website and browser worker…', 'wepy-connect' ),
				'verified' => __( 'Installation verified. Enable Push above and save settings when you are ready.', 'wepy-connect' ),
				'failed' => __( 'Verification could not finish. Check the saved application ID, fresh token, and worker paths, then try again.', 'wepy-connect' ),
				'runtimeFailed' => __( 'Website ownership is verified, but the browser worker check did not finish. Check HTTPS, browser support, asset caching and the service-worker path/scope in Wepy, then try again.', 'wepy-connect' ),
				'subscribed' => __( 'This browser is subscribed. You can create its test-device code.', 'wepy-connect' ),
				'notSubscribed' => __( 'This browser has not subscribed. Choose Allow in the notification prompt to continue.', 'wepy-connect' ),
				'blocked' => __( 'Notifications are blocked in this browser. Allow them in site settings before trying again.', 'wepy-connect' ),
					/* translators: %s: test-device pairing code; %t: local expiration date and time. These placeholders are replaced in JavaScript. */
					'pairing' => __( 'Enter this test-device code in Wepy: %s. It expires at %t.', 'wepy-connect' ),
				'pairingFailed' => __( 'Subscribe this browser first, then create its test-device code.', 'wepy-connect' ),
				'unsubscribed' => __( 'Notifications are off in this browser.', 'wepy-connect' ),
				'pending' => __( 'Notifications are off in this browser. Your preference will sync when Wepy is reachable.', 'wepy-connect' ),
				'operationFailed' => __( 'This browser action could not finish. Please try again.', 'wepy-connect' ),
				'copied' => __( 'Copied', 'wepy-connect' ),
				'copyFailed' => __( 'Select and copy the value beside this button.', 'wepy-connect' ),
				'saveFirst' => __( 'Save your settings before verifying or testing this browser.', 'wepy-connect' ),
			),
		) );
	}

	private static function authorize() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot manage this site’s Wepy settings.', 'wepy-connect' ) ), 403 );
		}
	}

	private static function request_options() {
		$installation = Plugin::installation();
		return array( 'timeout' => 12, 'redirection' => 0, 'limit_response_size' => 16384, 'headers' => array( 'Origin' => $installation['origin'], 'Accept' => 'application/json', 'Content-Type' => 'application/json' ) );
	}

	public static function verify_domain() {
		self::authorize();
		check_ajax_referer( 'wepy_setup', 'nonce' );
		Connection::mark_push_attempt();
		$options = Plugin::settings();
		$installation = Plugin::installation();
		if ( $installation['error'] || ! Plugin::valid_id( $options['public_app_id'] ) ) {
			wp_send_json_error( array( 'message' => $installation['error'] ? $installation['error'] : __( 'Save a valid public application ID first.', 'wepy-connect' ) ), 400 );
		}
		$binding = Plugin::binding( $options );
		if ( ! hash_equals( $binding, (string) $options['domain_binding'] ) ) {
			if ( ! $options['verification_token'] || (int) $options['verification_expires'] <= time() ) {
				wp_send_json_error( array( 'message' => __( 'Save a fresh verification token from Wepy, then try again.', 'wepy-connect' ) ), 400 );
			}
			$args = self::request_options();
			$args['headers']['Idempotency-Key'] = 'wpverify_' . hash( 'sha256', $binding . ':' . $options['verification_token'] . ':' . $installation['verification_path'] );
			$args['body'] = wp_json_encode( array( 'verificationToken' => $options['verification_token'], 'verificationPath' => $installation['verification_path'] ) );
			$response = wp_safe_remote_post( Plugin::api_origin() . '/public/push/apps/' . rawurlencode( $options['public_app_id'] ) . '/verify-installation', $args );
			$body = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_wp_error( $response ) || ! in_array( wp_remote_retrieve_response_code( $response ), array( 200, 201 ), true ) || ! is_array( $body ) || ! isset( $body['installation']['status'] ) || 'VERIFIED' !== $body['installation']['status'] ) {
				wp_send_json_error( array( 'message' => __( 'Wepy could not verify this website. Check the application origin and token. Exclude ?wepy_push_verification=1 from page caching or access restrictions, then try again.', 'wepy-connect' ) ), 400 );
			}
			// Keep proof success separate from the browser runtime check below.
			$current = Plugin::settings();
			if ( ! hash_equals( $binding, Plugin::binding( $current ) ) || $current['verification_token'] !== $options['verification_token'] ) {
				wp_send_json_error( array( 'message' => __( 'Settings changed during verification. Reload this page and try again.', 'wepy-connect' ) ), 409 );
			}
			$current['domain_binding'] = $binding;
			$current['verification_token'] = '';
			$current['verification_expires'] = 0;
			Plugin::persist_internal( $current );
		}
		wp_send_json_success( array( 'binding' => $binding ) );
	}

	public static function complete_setup() {
		self::authorize();
		check_ajax_referer( 'wepy_setup', 'nonce' );
		$binding = isset( $_POST['binding'] ) && is_string( $_POST['binding'] ) ? sanitize_text_field( wp_unslash( $_POST['binding'] ) ) : '';
		$options = Plugin::settings();
		if ( ! $binding || ! hash_equals( Plugin::binding( $options ), $binding ) || ! hash_equals( (string) $options['domain_binding'], $binding ) ) {
			wp_send_json_error( array( 'message' => __( 'Verify the current website configuration first.', 'wepy-connect' ) ), 409 );
		}
		$response = wp_safe_remote_get( Plugin::api_origin() . '/public/push/apps/' . rawurlencode( $options['public_app_id'] ) . '/config', self::request_options() );
		$body = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		$app = is_array( $body ) && isset( $body['application'] ) && is_array( $body['application'] ) ? $body['application'] : array();
		$installation = Plugin::installation();
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) || ! isset( $app['publicAppId'], $app['siteOrigin'], $app['serviceWorkerPath'], $app['serviceWorkerScope'] ) || $app['publicAppId'] !== $options['public_app_id'] || $app['siteOrigin'] !== $installation['origin'] || $app['serviceWorkerPath'] !== $installation['worker_path'] || $app['serviceWorkerScope'] !== $installation['worker_scope'] ) {
			wp_send_json_error( array( 'message' => __( 'The worker path or scope saved in Wepy does not match this plugin. Copy the exact values above into Wepy, then verify again.', 'wepy-connect' ) ), 400 );
		}
		$current = Plugin::settings();
		if ( ! hash_equals( Plugin::binding( $current ), $binding ) || ! hash_equals( (string) $current['domain_binding'], $binding ) ) {
			wp_send_json_error( array( 'message' => __( 'Settings changed during verification. Reload this page and try again.', 'wepy-connect' ) ), 409 );
		}
		$current['verified_binding'] = $binding;
		Plugin::persist_internal( $current );
		wp_send_json_success( array( 'ready' => true ) );
	}
}
