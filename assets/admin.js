/* Wepy WordPress administration. GPL-2.0-or-later. */
(function () {
  "use strict";
  var settings = window.wepyAdmin;
  if (!settings) return;
  var labels = settings.labels;
  var status = document.getElementById("wepy-setup-status");
  var verify = document.getElementById("wepy-verify");
  var subscribe = document.getElementById("wepy-subscribe-test");
  var pair = document.getElementById("wepy-pair-test");
  var unsubscribe = document.getElementById("wepy-unsubscribe-test");
  var configured = null;
  var dirty = false;
  var running = false;
  var form = document.querySelector('.wepy-admin form[action="options.php"]');

  function announce(message) {
    if (status) status.textContent = message;
  }

  function configure() {
    if (!configured) {
      configured = Promise.resolve()
        .then(function () {
          if (!window.WepyPush || window.WepyPush.version !== "1.0.2") {
            throw new Error(labels.runtimeFailed);
          }
          return window.WepyPush.configure(settings.configuration);
        })
        .catch(function (error) {
          configured = null;
          throw error;
        });
    }
    return configured;
  }

  function setBusy(busy) {
    running = busy;
    verify.disabled = busy || !settings.configuration.publicAppId;
    [subscribe, pair, unsubscribe].forEach(function (button) {
      button.disabled = busy || !settings.ready;
    });
  }

  async function post(action, values) {
    var body = new URLSearchParams();
    body.set("action", action);
    body.set("nonce", settings.nonce);
    Object.keys(values || {}).forEach(function (key) {
      body.set(key, values[key]);
    });
    var controller = new AbortController();
    var deadline = window.setTimeout(function () {
      controller.abort();
    }, 30000);
    var response;
    try {
      response = await fetch(settings.ajaxUrl, {
        method: "POST",
        credentials: "same-origin",
        headers: { "Content-Type": "application/x-www-form-urlencoded" },
        body: body.toString(),
        cache: "no-store",
        signal: controller.signal
      });
    } finally {
      window.clearTimeout(deadline);
    }
    var result;
    try {
      result = await response.json();
    } catch (error) {
      throw new Error(labels.failed);
    }
    if (!response.ok || !result.success) {
      throw new Error(
        result && result.data && typeof result.data.message === "string"
          ? result.data.message
          : labels.failed
      );
    }
    return result.data;
  }

  // Never register a server-configured worker until it matches this plugin.
  async function validatePublicConfiguration() {
    var expected = settings.configuration;
    for (var attempt = 0; attempt < 3; attempt++) {
      var controller = new AbortController();
      var deadline = window.setTimeout(function () {
        controller.abort();
      }, 10000);
      try {
        var response = await fetch(
          expected.apiBaseUrl +
            "/public/push/apps/" +
            encodeURIComponent(expected.publicAppId) +
            "/config",
          {
            credentials: "omit",
            cache: "no-store",
            referrerPolicy: "no-referrer",
            signal: controller.signal
          }
        );
        if (!response.ok) throw new Error(labels.runtimeFailed);
        var body = await response.json();
        var app = body && body.application;
        if (
          !app ||
          app.publicAppId !== expected.publicAppId ||
          app.siteOrigin !== window.location.origin ||
          app.serviceWorkerPath !== expected.serviceWorkerPath ||
          app.serviceWorkerScope !== expected.serviceWorkerScope
        ) {
          throw new Error(labels.runtimeFailed);
        }
        return;
      } catch (error) {
        if (attempt === 2) throw error;
        // A different API replica may retain a short negative CORS cache.
        await new Promise(function (resolve) {
          window.setTimeout(resolve, 3000);
        });
      } finally {
        window.clearTimeout(deadline);
      }
    }
  }

  if (form) {
    form.addEventListener("input", function (event) {
      if (event.target.id !== "wepy-form-search") dirty = true;
    });
    form.addEventListener("change", function (event) {
      if (event.target.id !== "wepy-form-search") dirty = true;
    });
  }

  verify.addEventListener("click", async function () {
    if (running) return;
    if (dirty) return announce(labels.saveFirst);
    setBusy(true);
    announce(labels.checking);
    var ownershipVerified = false;
    try {
      var proof = await post("wepy_verify_domain");
      ownershipVerified = true;
      await validatePublicConfiguration();
      await configure();
      await window.WepyPush.verifyInstallation();
      await post("wepy_complete_setup", { binding: proof.binding });
      settings.ready = true;
      var testControls = document.getElementById("wepy-test-controls");
      if (testControls) testControls.hidden = false;
      var enabled = document.getElementById("wepy-enabled");
      if (enabled) enabled.disabled = false;
      announce(labels.verified);
    } catch (error) {
      announce(
        ownershipVerified
          ? labels.runtimeFailed
          : error.message || labels.failed
      );
    } finally {
      setBusy(false);
    }
  });

  subscribe.addEventListener("click", async function () {
    if (running || dirty) return announce(labels.saveFirst);
    setBusy(true);
    try {
      await configure();
      var result = await window.WepyPush.showPrompt({ force: true });
      announce(
        result.outcome === "subscribed"
          ? labels.subscribed
          : result.outcome === "permission-denied"
            ? labels.blocked
            : labels.notSubscribed
      );
    } catch (error) {
      announce(labels.operationFailed);
    } finally {
      setBusy(false);
    }
  });

  pair.addEventListener("click", async function () {
    if (running || dirty) return announce(labels.saveFirst);
    // Call directly from this click, before awaiting, to retain user activation.
    var operation;
    try {
      operation = window.WepyPush.createTestDevicePairing();
      setBusy(true);
      var result = await operation;
      announce(
        labels.pairing
          .replace("%s", result.pairing.code)
          .replace(
            "%t",
            new Date(result.pairing.expiresAt).toLocaleTimeString()
          )
      );
    } catch (error) {
      announce(labels.pairingFailed);
    } finally {
      setBusy(false);
    }
  });

  unsubscribe.addEventListener("click", async function () {
    if (running || dirty) return announce(labels.saveFirst);
    setBusy(true);
    try {
      await configure();
      var result = await window.WepyPush.unsubscribe();
      announce(
        !result.localUnsubscribed
          ? labels.operationFailed
          : result.serverRecorded === false
            ? labels.pending
            : labels.unsubscribed
      );
    } catch (error) {
      announce(labels.operationFailed);
    } finally {
      setBusy(false);
    }
  });

  document.querySelectorAll("[data-wepy-copy]").forEach(function (button) {
    button.addEventListener("click", async function () {
      try {
        await navigator.clipboard.writeText(
          button.getAttribute("data-wepy-copy")
        );
        announce(labels.copied);
      } catch (error) {
        announce(labels.copyFailed);
      }
    });
  });

  if (settings.autoVerify && !settings.ready && !verify.disabled)
    verify.click();

  // Configure without registering, fetching config, or asking permission.
  // This makes the later test-device click retain its user activation.
  if (settings.ready)
    configure().catch(function () {
      announce(labels.runtimeFailed);
    });
})();
