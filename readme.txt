=== Wepy Connect ===
Contributors: hostkicker
Tags: push notifications, signup forms, marketing automation
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Add Wepy signup forms and opt-in Web Push notifications to your WordPress site.

== Description ==

Wepy Connect links your WordPress site to a Wepy workspace. Add a signup form, offer browser notifications, or use both features together.

= Signup forms =

Find a published form by name in WordPress, then add it to a page using a Shortcode block. Submissions go to your Wepy workspace.

= Web Push =

Set up browser notifications and verify your website with the browser files included in the plugin. Visitors choose whether to subscribe and can manage or cancel their subscriptions. They can opt in without entering an email address. Pair your own browser to send a test from Wepy.

= Getting started =

In WordPress, open **Settings → Wepy** and select **Connect to Wepy**. Sign in and approve the workspace you want to use. The [WordPress setup guide](https://www.wepy.ai/docs/wordpress-plugin) walks through both features.

The plugin supports single-site WordPress installations, including WordPress installed in a subdirectory. WordPress Multisite is not supported in this release.

The plugin uses a separate service-worker scope. It does not replace an existing PWA worker or control the rest of your site. It does not automatically subscribe visitors, sync WordPress users or WooCommerce customers, send WordPress transactional emails, or add analytics tracking.

The installed worker URL stays at `assets/wepy-push-sw.js` across runtime updates. Its reviewed versioned source and SDK are also included in the package; no remote worker code is imported.

A Wepy workspace is required to use Push or publish forms. Request access at https://www.wepy.ai/beta-access. Reviewers can contact Wepy support for a test workspace. Wepy is an external service; account availability and service pricing are described at https://www.wepy.ai/pricing. This plugin does not create a subscription or authorize billing.

== External services and privacy ==

The plugin connects to Wepy, operated by Hostkicker Workplace Private Limited.

* When you select Connect to Wepy, the plugin sends this website’s origin, worker path/scope and a short-lived website proof to https://api.wepy.ai. You sign in and approve one workspace in a Wepy browser tab. The plugin polls for that approval using a server-only secret. The public proof is bound to the poll secret hash and this installation, expires after 15 minutes and is removed after connection.
* WordPress stores a workspace-scoped connection credential encrypted with WordPress salts, without autoloading it. It expires after 90 days and only reads this connection’s published form metadata and prepared Push setup, or disconnects itself. It cannot send campaigns, read contacts, or act as your Wepy login session. The credential is never included in visitor markup or admin JavaScript.
* Opening the connected settings screen or searching/refreshing forms retrieves published form IDs, names and titles from the approved workspace. Search text and the selected form ID are sent to the fixed Wepy API. No WordPress account or customer records are synced.

* During an administrator's connection check, the public app ID, website origin, short-lived verification code and proof path are sent to https://api.wepy.ai. Wepy retrieves the saved code from the website to verify ownership. The code is removed from WordPress after a successful check.
* When Push is enabled and a visitor uses its controls, the locally hosted SDK contacts https://api.wepy.ai to retrieve public setup information and manage the visitor's browser subscription, permission and notification preferences. Browser subscription endpoints and encryption keys are necessary for delivery. The SDK keeps purpose-limited subscription/revocation state in the browser so it can unsubscribe and retry interrupted preference changes.
* A published form iframe loads from https://www.wepy.ai/forms/FORM-ID. Details the visitor chooses to submit go directly to Wepy and follow that form's consent text. The plugin does not store or proxy form submissions in WordPress.
* Notification delivery and signed presentation/click events use Wepy's existing service. Visiting an embedded form or making a service request also exposes ordinary network information to that service.

The browser runtime is bundled locally; no remote script is downloaded by this plugin. No account password, private VAPID key, identity-signing secret, or general-purpose API key is required.

Wepy terms: https://www.wepy.ai/terms
Wepy privacy policy: https://www.wepy.ai/privacy
Support: https://www.wepy.ai/support

== Installation ==

1. In WordPress, open Plugins → Add New Plugin, search for Wepy Connect, then select Install Now and Activate.
2. Open Settings → Wepy and select Connect to Wepy.
3. In the Wepy tab, sign in, choose your workspace and approve the connection. Return to WordPress; the screen updates automatically. Cancel connection ends a pending request without changing your saved setup.
4. Choose a published Signup form by name, then select Save settings. Add [wepy_form] in a Shortcode block on your page. Publish forms and edit their content in Wepy → Audience → Forms.
5. For Push, select Set up Push. Review the optional Push choice in Wepy and approve it. The website and browser-worker check runs when you return; Finish Push setup lets you retry if needed.
6. Select Enable Push and Save settings when you want visitors to see the controls. Each visitor still chooses whether to subscribe.
7. Open Test this browser to subscribe your own browser and create a test-device code. Enter that code in Wepy and send the test from there.

Forms do not require Push setup. Form display settings changes the accessible title and iframe height. You can choose different forms and copy their specific shortcodes without changing the saved default.

Existing manual installations keep their public app ID, worker path and shortcode IDs. Advanced manual setup remains available. A normal reconnect stays in the current workspace. To change workspace, disconnect first; a successful workspace switch clears the saved default form and turns off incompatible Push controls. Explicit form-ID shortcodes stay unchanged. An existing Push app cannot be silently replaced on the same worker scope.

== Screenshots ==

1. Open Settings → Wepy to connect your WordPress site to a Wepy workspace.
2. Find a published signup form by name and copy its shortcode.
3. Set up optional browser Push notifications and enable the visitor controls when you are ready.

== Shortcodes ==

Default form:

`[wepy_form]`

Specific form:

`[wepy_form id="YOUR-FORM-UUID" title="Weekly updates signup" height="640"]`

The iframe width is responsive. Height is limited to 320–1600 pixels. Use a clear title for screen-reader users. Each form includes a link to open it in a separate tab.

Notification settings button:

`[wepy_push label="Notification settings"]`

Turn off the floating launcher in Settings → Wepy if you only want the button inside page content.

== Frequently Asked Questions ==

= Do I need FTP or a root-directory file? =

No. The plugin bundles the worker and SDK and serves a short-lived ownership proof through WordPress. Root and subdirectory installations and plain permalinks are supported. The website must be reachable by Wepy; security tools must allow the verification request.

= Why did verification fail? =

Use HTTPS except for local development, and make this website publicly reachable by Wepy. Exclude `?wepy_connect_verification=1` and `?wepy_push_verification=1` from page caches and access challenges. Reconnect if the connection or pending proof has expired. For an existing manual installation, check the exact application origin and worker paths under Advanced manual setup and save a fresh verification code. Plugin assets must remain on the same origin; exclude them from CDN domain rewriting. The worker must be returned as JavaScript rather than HTML or a login page. The browser must support service workers.

= What if another plugin already has a service worker? =

Wepy registers its bundled worker only at its own plugin-directory scope. Keep that scope when creating the Wepy application. Do not replace your existing PWA worker or change Wepy's scope to the site root.

= Will renaming the plugin folder or moving the site affect subscribers? =

Yes. Keep the installed plugin directory, website origin and worker path stable. Wepy prevents changing installation paths once subscriptions exist. Use a new Wepy application for a new installation identity instead of silently migrating subscribers.

= How do I update or switch editions? =

Install updates from the WordPress Plugins screen. If this site already uses the ZIP from Wepy, keep that edition and its plugin folder. Changing folders can break existing Push subscriptions.

= Does verification enable notifications for visitors? =

No. First the administrator enables the site controls. Each visitor then chooses to subscribe and grants browser permission. No native permission prompt runs on page load.

= Does this work on iPhone and iPad? =

Web Push requires a supported browser and device. On supported iPhone and iPad versions, the visitor must add the website to the Home Screen and open that web app before subscribing. HTTPS and permission are still required.

= What happens when I disconnect or change workspace? =

Disconnect revokes this plugin’s scoped workspace credential and turns off its notification controls. Existing signup embeds keep working, and no Wepy contacts, subscribers or consent history are deleted. Pause the Push application in Wepy to stop existing sends. Disconnect before uninstalling if you want to revoke the remote connection immediately; uninstall removes the locally stored credential and settings only.

Reconnect before the 90-day connection expires to keep refreshing your form list. WordPress salt changes, a moved website or removed Wepy access also require a new connection. Existing published-form embeds remain usable without a connection credential.

= Does disabling or removing the plugin stop all existing notifications? =

Disabling the plugin removes its site controls and stops new enrollments from those controls. Existing browser subscriptions and the application in Wepy remain. Disable the application in Wepy to stop sends. Visitors can also revoke notification permission in browser settings. Uninstall removes this site's plugin settings only; it does not delete contacts or consent history in Wepy.

= Is WordPress Multisite supported? =

No. This release requires a single-site installation and blocks activation on Multisite, including per-site activation. Sites on a subdirectory network can share plugin asset paths and a browser subscription scope; treating those as separate Push applications would be unsafe. A normal single WordPress site installed in a subdirectory is supported.

== Changelog ==

= 1.1.2 =

* First release for the WordPress.org Plugin Directory.

= 1.1.1 =

* Visitors can turn on notifications on their first visit while the browser installs the notification worker. Visitors can retry if their browser's notification service is unavailable.

= 1.1.0 =
* Guided Connect to Wepy with explicit workspace approval and a scoped server-side credential.
* Published-form picker with name search and preserved selections.
* Optional copy-free Push setup while preserving existing installation identity.
* Clear connection status, reconnect/disconnect, and a simpler branded WordPress screen.
* Existing manual setup, shortcode IDs, SDK and worker URL remain compatible.

= 1.0.0 =
* Initial Push and signup-form integration.
* Bundled Wepy browser runtime 1.0.1, with unchanged reviewed bytes.
* WordPress-managed ownership verification and separate service-worker scope.

== Upgrade Notice ==

= 1.1.1 =

Update to fix first-visit notification signup. Your existing Push settings and subscriptions carry over.

= 1.1.0 =
Connect a workspace to choose forms by name and set up Push without copying keys. Existing manual installations and explicit form-ID shortcodes are preserved. Keep the plugin directory and worker paths unchanged.

= 1.0.0 =
Initial release. Keep the plugin directory and worker paths stable after visitors subscribe.
