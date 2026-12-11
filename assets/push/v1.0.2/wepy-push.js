(function installWepyPush(global) {
  "use strict";

  var SDK_VERSION = "1.0.2";
  // This page-only release works with the already-installed 1.0.1 worker.
  var WORKER_VERSION = "1.0.1";
  var STORAGE_PREFIX = "wepy-push:v1:";
  var options = null;
  var publicConfiguration = null;
  var activePrompt = null;
  var activeSoftPromptEvidence = null;
  var lifecycleMutationQueues = {};
  var volatilePublicAppId = null;
  var volatileConsentRequired = false;
  var volatilePendingDetach = null;
  var volatilePendingRequests = {};
  var volatilePendingUnsubscribe = null;
  var volatilePromptState = {};
  var volatileRevocationToken = undefined;
  var volatileSubscriptionId = undefined;

  function assertSupported() {
    if (
      !("serviceWorker" in navigator) ||
      !("PushManager" in global) ||
      !("Notification" in global)
    ) {
      throw new Error("Web Push is not supported by this browser.");
    }
  }

  function assertConfigured() {
    if (!options) {
      throw new Error("Call WepyPush.configure before using Web Push.");
    }
    return options;
  }

  function normalizeApiBaseUrl(value) {
    var url = new URL(value);
    if (url.protocol !== "https:" && url.hostname !== "localhost") {
      throw new Error("apiBaseUrl must use HTTPS.");
    }
    return url.origin;
  }

  function normalizeServiceWorkerPath(value) {
    if (
      typeof value !== "string" ||
      !value.startsWith("/") ||
      value.startsWith("//") ||
      value.includes("?") ||
      value.includes("#") ||
      value.includes("\\")
    ) {
      throw new Error("serviceWorkerPath must be a root-relative path.");
    }
    return value;
  }

  function normalizeServiceWorkerScope(value) {
    if (
      typeof value !== "string" ||
      !value.startsWith("/") ||
      value.startsWith("//") ||
      value.includes("?") ||
      value.includes("#") ||
      value.includes("\\")
    ) {
      throw new Error("serviceWorkerScope must be a root-relative path.");
    }
    return value;
  }

  function configuredWorkerSettings() {
    var configured = assertConfigured();
    return {
      serviceWorkerPath: configured.serviceWorkerPath,
      serviceWorkerScope: configured.serviceWorkerScope
    };
  }

  function getStorageKey() {
    return STORAGE_PREFIX + assertConfigured().publicAppId;
  }

  function normalizedSubscriptionId(value) {
    return typeof value === "string" &&
      /^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(
        value
      )
      ? value
      : undefined;
  }

  function normalizedRevocationToken(value) {
    return typeof value === "string" && /^[A-Za-z0-9_-]{43}$/.test(value)
      ? value
      : undefined;
  }

  function readPendingUnsubscribe(value) {
    if (!value || typeof value !== "object" || Array.isArray(value)) {
      return undefined;
    }
    var subscriptionId = normalizedSubscriptionId(value.subscriptionId);
    var revocationToken = normalizedRevocationToken(value.revocationToken);
    return subscriptionId && revocationToken
      ? { revocationToken: revocationToken, subscriptionId: subscriptionId }
      : undefined;
  }

  function readLocalState() {
    try {
      var value = global.localStorage.getItem(getStorageKey());
      if (!value) {
        return {
          consentRequired: volatileConsentRequired,
          pendingDetach: volatilePendingDetach,
          pendingRequests: volatilePendingRequests,
          pendingUnsubscribe: volatilePendingUnsubscribe,
          prompt: volatilePromptState,
          revocationToken: volatileRevocationToken,
          subscriptionId: volatileSubscriptionId
        };
      }
      var parsed = JSON.parse(value);
      if (!parsed || typeof parsed !== "object") {
        return {
          consentRequired: volatileConsentRequired,
          pendingDetach: volatilePendingDetach,
          pendingRequests: volatilePendingRequests,
          pendingUnsubscribe: volatilePendingUnsubscribe,
          prompt: volatilePromptState,
          revocationToken: volatileRevocationToken,
          subscriptionId: volatileSubscriptionId
        };
      }

      var pendingRequests = {};
      if (
        parsed.pendingRequests &&
        typeof parsed.pendingRequests === "object" &&
        !Array.isArray(parsed.pendingRequests)
      ) {
        Object.keys(parsed.pendingRequests)
          .slice(-16)
          .forEach(function retainValidPendingRequest(requestKey) {
            var idempotencyKey = parsed.pendingRequests[requestKey];
            if (
              /^[a-z-]+:[a-f0-9]{64}$/.test(requestKey) &&
              typeof idempotencyKey === "string" &&
              /^[A-Za-z0-9_-]{16,128}$/.test(idempotencyKey)
            ) {
              pendingRequests[requestKey] = idempotencyKey;
            }
          });
      }

      return {
        consentRequired: parsed.consentRequired === true,
        pendingDetach: readPendingUnsubscribe(parsed.pendingDetach),
        pendingRequests: pendingRequests,
        pendingUnsubscribe: readPendingUnsubscribe(parsed.pendingUnsubscribe),
        prompt: readPromptState(parsed.prompt),
        revocationToken: normalizedRevocationToken(parsed.revocationToken),
        subscriptionId: normalizedSubscriptionId(parsed.subscriptionId)
      };
    } catch {
      return {
        consentRequired: volatileConsentRequired,
        pendingDetach: volatilePendingDetach,
        pendingRequests: volatilePendingRequests,
        pendingUnsubscribe: volatilePendingUnsubscribe,
        prompt: volatilePromptState,
        revocationToken: volatileRevocationToken,
        subscriptionId: volatileSubscriptionId
      };
    }
  }

  function readPromptState(value) {
    if (!value || typeof value !== "object" || Array.isArray(value)) {
      return {};
    }
    var outcomes = [
      "backoff",
      "dismissed",
      "error",
      "permission-denied",
      "subscribed"
    ];
    var dismissedUntil = Number(value.dismissedUntil);
    return {
      dismissedUntil:
        Number.isFinite(dismissedUntil) && dismissedUntil > 0
          ? dismissedUntil
          : undefined,
      lastOutcome: outcomes.includes(value.lastOutcome)
        ? value.lastOutcome
        : undefined
    };
  }

  function writeLocalState(value) {
    var pendingRequests =
      value &&
      value.pendingRequests &&
      typeof value.pendingRequests === "object"
        ? value.pendingRequests
        : {};
    var prompt = readPromptState(value && value.prompt);
    var pendingUnsubscribe = readPendingUnsubscribe(
      value && value.pendingUnsubscribe
    );
    var pendingDetach = readPendingUnsubscribe(value && value.pendingDetach);
    var consentRequired = Boolean(value && value.consentRequired);
    var subscriptionId = normalizedSubscriptionId(
      value && value.subscriptionId
    );
    var revocationToken = normalizedRevocationToken(
      value && value.revocationToken
    );
    volatilePendingRequests = pendingRequests;
    volatileConsentRequired = consentRequired;
    volatilePendingDetach = pendingDetach || null;
    volatilePendingUnsubscribe = pendingUnsubscribe || null;
    volatilePromptState = prompt;
    volatileRevocationToken = subscriptionId ? revocationToken : undefined;
    volatileSubscriptionId = subscriptionId;

    try {
      if (
        consentRequired ||
        pendingDetach ||
        subscriptionId ||
        pendingUnsubscribe ||
        prompt.dismissedUntil ||
        prompt.lastOutcome ||
        Object.keys(pendingRequests).length > 0
      ) {
        global.localStorage.setItem(
          getStorageKey(),
          JSON.stringify({
            consentRequired: consentRequired || undefined,
            pendingDetach: pendingDetach,
            pendingRequests: pendingRequests,
            pendingUnsubscribe: pendingUnsubscribe,
            prompt: prompt,
            revocationToken: subscriptionId ? revocationToken : undefined,
            subscriptionId: subscriptionId
          })
        );
      } else {
        global.localStorage.removeItem(getStorageKey());
      }
    } catch {
      // Storage can be unavailable in private contexts. Push still works.
    }
  }

  function setSubscriptionState(
    subscriptionId,
    revocationToken,
    consentRequired
  ) {
    var state = readLocalState();
    writeLocalState({
      consentRequired: Boolean(consentRequired),
      pendingDetach: state.pendingDetach,
      pendingRequests: state.pendingRequests || {},
      pendingUnsubscribe: state.pendingUnsubscribe,
      prompt: state.prompt,
      revocationToken: subscriptionId ? revocationToken : undefined,
      subscriptionId: subscriptionId || undefined
    });
  }

  function runLifecycleMutation(publicAppId, mutation) {
    var previous = lifecycleMutationQueues[publicAppId] || Promise.resolve();
    var result = previous
      .catch(function ignorePreviousMutationFailure() {
        // A failed mutation must not permanently block later privacy actions.
      })
      .then(async function waitForInProcessTurn() {
        if (!options || options.publicAppId !== publicAppId) {
          throw new Error(
            "The Web Push application changed while a browser action was waiting. Try again."
          );
        }

        if (navigator.locks && typeof navigator.locks.request === "function") {
          return navigator.locks.request(
            "wepy-push:lifecycle:v1:" + publicAppId,
            { mode: "exclusive" },
            async function runWithCrossTabLock() {
              if (!options || options.publicAppId !== publicAppId) {
                throw new Error(
                  "The Web Push application changed while a browser action was waiting. Try again."
                );
              }
              return mutation();
            }
          );
        }

        return mutation();
      });
    var tail = result.then(
      function settleSuccessfulMutation() {},
      function settleFailedMutation() {}
    );
    lifecycleMutationQueues[publicAppId] = tail;

    return result.finally(function releaseInProcessTurn() {
      if (lifecycleMutationQueues[publicAppId] === tail) {
        delete lifecycleMutationQueues[publicAppId];
      }
    });
  }

  function bytesToHex(value) {
    return Array.from(new Uint8Array(value), function toHex(byte) {
      return byte.toString(16).padStart(2, "0");
    }).join("");
  }

  async function requestDigest(body) {
    if (
      !global.crypto ||
      !global.crypto.subtle ||
      typeof global.crypto.randomUUID !== "function"
    ) {
      throw new Error("Secure browser cryptography is required for Web Push.");
    }
    var encoded = new TextEncoder().encode(JSON.stringify(body));
    return bytesToHex(await global.crypto.subtle.digest("SHA-256", encoded));
  }

  async function beginIdempotentRequest(action, body) {
    var digest = await requestDigest(body);
    var requestKey = action + ":" + digest;
    var state = readLocalState();
    var pendingRequests = Object.assign({}, state.pendingRequests || {});
    var idempotencyKey = pendingRequests[requestKey];

    if (!idempotencyKey) {
      idempotencyKey = global.crypto.randomUUID();
      pendingRequests[requestKey] = idempotencyKey;
      var requestKeys = Object.keys(pendingRequests);
      while (requestKeys.length > 16) {
        delete pendingRequests[requestKeys.shift()];
      }
      writeLocalState({
        consentRequired: state.consentRequired,
        pendingDetach: state.pendingDetach,
        pendingRequests: pendingRequests,
        pendingUnsubscribe: state.pendingUnsubscribe,
        prompt: state.prompt,
        revocationToken: state.revocationToken,
        subscriptionId: state.subscriptionId
      });
    }

    return { idempotencyKey: idempotencyKey, requestKey: requestKey };
  }

  function completeIdempotentRequest(requestKey) {
    var state = readLocalState();
    var pendingRequests = Object.assign({}, state.pendingRequests || {});
    delete pendingRequests[requestKey];
    writeLocalState({
      consentRequired: state.consentRequired,
      pendingDetach: state.pendingDetach,
      pendingRequests: pendingRequests,
      pendingUnsubscribe: state.pendingUnsubscribe,
      prompt: state.prompt,
      revocationToken: state.revocationToken,
      subscriptionId: state.subscriptionId
    });
  }

  async function requestJsonIdempotently(action, url, body, init) {
    var pending = await beginIdempotentRequest(action, body);
    var requestInit = Object.assign({}, init, {
      body: JSON.stringify(body),
      headers: Object.assign({}, init.headers || {}, {
        "Idempotency-Key": pending.idempotencyKey
      })
    });
    var result = await requestJson(url, requestInit);
    completeIdempotentRequest(pending.requestKey);
    return result;
  }

  async function requestJson(url, init) {
    var response = await fetch(url, init);
    if (!response.ok) {
      var message = "The Web Push request could not be completed.";
      try {
        var body = await response.json();
        if (body && typeof body.message === "string") message = body.message;
      } catch {
        // Keep the bounded fallback when the response is not JSON.
      }
      throw new Error(message);
    }
    return response.status === 204 ? null : response.json();
  }

  async function retryPendingUnsubscribe() {
    var configured = assertConfigured();
    var state = readLocalState();
    if (!state.pendingUnsubscribe) return true;

    try {
      await requestJsonIdempotently(
        "unsubscribe",
        configured.apiBaseUrl +
          "/public/push/apps/" +
          encodeURIComponent(configured.publicAppId) +
          "/subscriptions",
        {
          revocationToken: state.pendingUnsubscribe.revocationToken,
          subscriptionId: state.pendingUnsubscribe.subscriptionId
        },
        {
          credentials: "omit",
          headers: { "content-type": "application/json" },
          method: "DELETE",
          referrerPolicy: "no-referrer"
        }
      );
      var latestState = readLocalState();
      writeLocalState({
        consentRequired: latestState.consentRequired,
        pendingDetach: latestState.pendingDetach,
        pendingRequests: latestState.pendingRequests || {},
        pendingUnsubscribe: undefined,
        prompt: latestState.prompt,
        revocationToken: latestState.revocationToken,
        subscriptionId: latestState.subscriptionId
      });
      return true;
    } catch {
      return false;
    }
  }

  async function retryPendingDetach() {
    var configured = assertConfigured();
    var state = readLocalState();
    if (!state.pendingDetach) return { ok: true, result: null };

    try {
      var result = await requestJsonIdempotently(
        "identity-detach",
        configured.apiBaseUrl +
          "/public/push/apps/" +
          encodeURIComponent(configured.publicAppId) +
          "/identity/detach",
        {
          revocationToken: state.pendingDetach.revocationToken,
          subscriptionId: state.pendingDetach.subscriptionId
        },
        {
          credentials: "omit",
          headers: { "content-type": "application/json" },
          method: "POST",
          referrerPolicy: "no-referrer"
        }
      );
      var latestState = readLocalState();
      writeLocalState({
        consentRequired: true,
        pendingDetach: undefined,
        pendingRequests: latestState.pendingRequests || {},
        pendingUnsubscribe: latestState.pendingUnsubscribe,
        prompt: latestState.prompt,
        revocationToken: undefined,
        subscriptionId: undefined
      });
      return { ok: true, result: result };
    } catch {
      return { ok: false, result: null };
    }
  }

  async function fallBackPendingDetachToUnsubscribe() {
    var state = readLocalState();
    if (!state.pendingDetach) {
      return {
        localUnsubscribed: true,
        serverRecorded: await retryPendingUnsubscribe()
      };
    }

    writeLocalState({
      consentRequired: true,
      pendingDetach: undefined,
      pendingRequests: state.pendingRequests || {},
      pendingUnsubscribe: state.pendingDetach,
      prompt: state.prompt,
      revocationToken: undefined,
      subscriptionId: undefined
    });

    var localUnsubscribed = await revokeLocalBrowserSubscription();

    return {
      localUnsubscribed: localUnsubscribed,
      serverRecorded: await retryPendingUnsubscribe()
    };
  }

  async function revokeLocalBrowserSubscription() {
    if (!("serviceWorker" in navigator)) return true;
    var configuration = publicConfiguration || configuredWorkerSettings();
    var registration = await getExactServiceWorkerRegistration(configuration);
    var subscription = registration
      ? await registration.pushManager.getSubscription()
      : null;
    if (!subscription) return true;
    try {
      return await subscription.unsubscribe();
    } catch {
      return false;
    }
  }

  async function loadPublicConfiguration() {
    var configured = assertConfigured();
    if (publicConfiguration) return publicConfiguration;

    var result = await requestJson(
      configured.apiBaseUrl +
        "/public/push/apps/" +
        encodeURIComponent(configured.publicAppId) +
        "/config",
      { credentials: "omit", method: "GET", referrerPolicy: "no-referrer" }
    );
    var application = result && result.application;
    if (
      !application ||
      typeof application.vapidPublicKey !== "string" ||
      !Number.isSafeInteger(application.vapidKeyVersion) ||
      application.vapidKeyVersion < 1 ||
      typeof application.vapidPublicKeyFingerprint !== "string" ||
      !/^[A-Za-z0-9_-]{43}$/.test(application.vapidPublicKeyFingerprint)
    ) {
      throw new Error("The Web Push application configuration is incomplete.");
    }
    publicConfiguration = application;
    return application;
  }

  function expectedServiceWorkerScope(configuration) {
    return new URL(configuration.serviceWorkerScope, global.location.origin)
      .href;
  }

  async function getExactServiceWorkerRegistration(configuration) {
    var expectedScope = expectedServiceWorkerScope(configuration);
    var registrations = await navigator.serviceWorker.getRegistrations();
    return (
      registrations.find(function findRegistration(registration) {
        return registration.scope === expectedScope;
      }) || null
    );
  }

  async function ensureServiceWorker(configuration) {
    var existing = await getExactServiceWorkerRegistration(configuration);
    var expectedScriptUrl = new URL(
      configuration.serviceWorkerPath,
      global.location.origin
    ).href;

    if (existing) {
      var installedWorker =
        existing.active || existing.waiting || existing.installing || null;
      if (installedWorker && installedWorker.scriptURL !== expectedScriptUrl) {
        throw new Error(
          "Another service worker owns the configured scope. Add the Wepy import to that worker and save its path in Wepy before continuing."
        );
      }
      await existing.update().catch(function ignoreUpdateFailure() {});
      return existing;
    }

    return navigator.serviceWorker.register(configuration.serviceWorkerPath, {
      scope: configuration.serviceWorkerScope,
      updateViaCache: "none"
    });
  }

  function waitForActiveServiceWorker(registration) {
    if (registration.active) return Promise.resolve(registration.active);

    return new Promise(function waitForActivation(resolve, reject) {
      var finished = false;
      var watchedWorker = null;
      var timeoutId = global.setTimeout(function handleActivationTimeout() {
        finish(
          new Error(
            "The notification worker is still starting. Please try again in a moment."
          )
        );
      }, 5000);

      function cleanup() {
        global.clearTimeout(timeoutId);
        registration.removeEventListener("updatefound", checkRegistration);
        if (watchedWorker) {
          watchedWorker.removeEventListener("statechange", checkRegistration);
        }
      }

      function finish(error, worker) {
        if (finished) return;
        finished = true;
        cleanup();
        if (error) reject(error);
        else resolve(worker);
      }

      function checkRegistration() {
        if (registration.active) {
          finish(null, registration.active);
          return;
        }

        var nextWorker = registration.installing || registration.waiting;
        if (nextWorker && nextWorker !== watchedWorker) {
          if (watchedWorker) {
            watchedWorker.removeEventListener("statechange", checkRegistration);
          }
          watchedWorker = nextWorker;
          watchedWorker.addEventListener("statechange", checkRegistration);
        }
        if (nextWorker && nextWorker.state === "redundant") {
          finish(
            new Error(
              "The configured service worker could not be activated. Check the worker file and scope."
            )
          );
        }
      }

      registration.addEventListener("updatefound", checkRegistration);
      checkRegistration();
    });
  }

  async function requireWepyPushRuntime(registration) {
    var activeWorker = await waitForActiveServiceWorker(registration);

    return new Promise(function verifyRuntime(resolve, reject) {
      var channel = new MessageChannel();
      var finished = false;
      var timeoutId = global.setTimeout(function handleRuntimeTimeout() {
        finish(
          new Error(
            "The active service worker did not respond as Wepy Push 1.0.1. Publish the reviewed Wepy worker runtime and try again."
          )
        );
      }, 3000);

      function finish(error) {
        if (finished) return;
        finished = true;
        global.clearTimeout(timeoutId);
        channel.port1.onmessage = null;
        channel.port1.onmessageerror = null;
        channel.port1.close();
        if (error) reject(error);
        else resolve();
      }

      channel.port1.onmessage = function handleRuntimeReady(event) {
        var value = event.data;
        var keys =
          value && typeof value === "object" && !Array.isArray(value)
            ? Object.keys(value).sort()
            : [];
        if (
          keys.length === 2 &&
          keys[0] === "type" &&
          keys[1] === "version" &&
          value.type === "WEPY_PUSH_READY" &&
          value.version === WORKER_VERSION
        ) {
          finish(null);
          return;
        }
        finish(
          new Error(
            "The active service worker is not the required Wepy Push 1.0.1 runtime. Publish the matching worker file and retry."
          )
        );
      };
      channel.port1.onmessageerror = function handleRuntimeMessageError() {
        finish(new Error("The Wepy Push service-worker check failed."));
      };
      activeWorker.postMessage(
        { type: "WEPY_PUSH_PING", version: WORKER_VERSION },
        [channel.port2]
      );
    });
  }

  function base64UrlToUint8Array(value) {
    var padding = "=".repeat((4 - (value.length % 4)) % 4);
    var base64 = (value + padding).replace(/-/g, "+").replace(/_/g, "/");
    var raw = global.atob(base64);
    return Uint8Array.from(raw, function toCode(character) {
      return character.charCodeAt(0);
    });
  }

  function bytesToBase64Url(value) {
    var binary = "";
    Array.from(value).forEach(function appendByte(byte) {
      binary += String.fromCharCode(byte);
    });
    return global
      .btoa(binary)
      .replace(/=/g, "")
      .replace(/\+/g, "-")
      .replace(/\//g, "_");
  }

  async function getSubscriptionVapidFingerprint(subscription) {
    var applicationServerKey =
      subscription.options && subscription.options.applicationServerKey;
    if (!applicationServerKey) {
      throw new Error(
        "This browser did not expose the VAPID key used by its existing subscription. Disable and re-enable notifications to refresh it safely."
      );
    }
    var bytes =
      applicationServerKey instanceof ArrayBuffer
        ? new Uint8Array(applicationServerKey)
        : new Uint8Array(
            applicationServerKey.buffer,
            applicationServerKey.byteOffset,
            applicationServerKey.byteLength
          );
    var digest = await global.crypto.subtle.digest("SHA-256", bytes);
    return bytesToBase64Url(new Uint8Array(digest));
  }

  async function subscriptionPayload(
    subscription,
    configuration,
    consentProvenance,
    topicIds
  ) {
    var serialized = subscription.toJSON();
    if (
      !serialized ||
      !serialized.endpoint ||
      !serialized.keys ||
      !serialized.keys.auth ||
      !serialized.keys.p256dh
    ) {
      throw new Error("The browser returned an incomplete push subscription.");
    }

    var actualVapidFingerprint =
      await getSubscriptionVapidFingerprint(subscription);
    var payload = {
      capabilityMetadata: capabilityMetadata(),
      consentAccepted: true,
      consentProvenance: consentProvenance,
      expirationTime: serialized.expirationTime || null,
      subscription: {
        auth: serialized.keys.auth,
        endpoint: serialized.endpoint,
        p256dh: serialized.keys.p256dh
      },
      topicIds: normalizeTopicIds(topicIds),
      vapidPublicKeyFingerprint: actualVapidFingerprint
    };
    if (actualVapidFingerprint === configuration.vapidPublicKeyFingerprint) {
      payload.vapidKeyVersion = configuration.vapidKeyVersion;
    }
    return payload;
  }

  function normalizeTopicIds(value) {
    if (value === undefined || value === null) return [];
    if (!Array.isArray(value) || value.length > 12) {
      throw new Error("topicIds must be a list of up to 12 Push topic ids.");
    }
    var ids = value.map(function normalizeTopicId(topicId) {
      if (
        typeof topicId !== "string" ||
        !/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(
          topicId
        )
      ) {
        throw new Error("topicIds contains an invalid Push topic id.");
      }
      return topicId;
    });
    if (new Set(ids).size !== ids.length) {
      throw new Error("topicIds must be unique.");
    }
    return ids;
  }

  function boundedMetadataText(value, fallback) {
    return typeof value === "string" && value.trim()
      ? value.trim().slice(0, 80)
      : fallback;
  }

  function capabilityMetadata() {
    var userAgentData = navigator.userAgentData;
    var brands =
      userAgentData && Array.isArray(userAgentData.brands)
        ? userAgentData.brands
        : [];
    var browser = brands.find(function findBrowserBrand(candidate) {
      return (
        candidate &&
        typeof candidate.brand === "string" &&
        !/not[ _-]?a[ _-]?brand/i.test(candidate.brand)
      );
    });
    return {
      browserFamily: boundedMetadataText(browser && browser.brand, "Unknown"),
      platform: boundedMetadataText(
        userAgentData && userAgentData.platform,
        "Unknown"
      ),
      sdkVersion: SDK_VERSION,
      supportsActions:
        typeof Notification.maxActions === "number" &&
        Notification.maxActions > 0,
      supportsBadge: "setAppBadge" in navigator,
      supportsImage: Notification.prototype && "image" in Notification.prototype
    };
  }

  async function configure(nextOptions) {
    if (!nextOptions || typeof nextOptions !== "object") {
      throw new Error("WepyPush.configure requires an options object.");
    }
    if (
      typeof nextOptions.publicAppId !== "string" ||
      !nextOptions.publicAppId.trim()
    ) {
      throw new Error("publicAppId is required.");
    }
    var nextPublicAppId = nextOptions.publicAppId.trim();
    if (volatilePublicAppId !== nextPublicAppId) {
      volatileConsentRequired = false;
      volatilePendingDetach = null;
      volatilePendingRequests = {};
      volatilePendingUnsubscribe = null;
      volatilePromptState = {};
      volatileRevocationToken = undefined;
      volatileSubscriptionId = undefined;
      volatilePublicAppId = nextPublicAppId;
    }

    options = Object.freeze({
      apiBaseUrl: normalizeApiBaseUrl(nextOptions.apiBaseUrl),
      onPromptOutcome:
        typeof nextOptions.onPromptOutcome === "function"
          ? nextOptions.onPromptOutcome
          : null,
      topicIds: normalizeTopicIds(nextOptions.topicIds),
      publicAppId: nextPublicAppId,
      sdkVersion: SDK_VERSION,
      serviceWorkerPath: normalizeServiceWorkerPath(
        nextOptions.serviceWorkerPath || "/wepy-push-sw.js"
      ),
      serviceWorkerScope: normalizeServiceWorkerScope(
        nextOptions.serviceWorkerScope || "/wepy-push/"
      ),
      verificationToken:
        typeof nextOptions.verificationToken === "string"
          ? nextOptions.verificationToken
          : null
    });
    publicConfiguration = null;
    return status();
  }

  async function status() {
    if (options) {
      if (readLocalState().pendingDetach) {
        await revokeLocalBrowserSubscription();
      }
      var detachAttempt = await retryPendingDetach();
      if (!detachAttempt.ok) await fallBackPendingDetachToUnsubscribe();
      await retryPendingUnsubscribe();
    }

    var supported =
      "serviceWorker" in navigator &&
      "PushManager" in global &&
      "Notification" in global;
    if (!supported) {
      return {
        bindingUnknown: false,
        configured: options !== null,
        consentRequired: options
          ? Boolean(readLocalState().consentRequired)
          : false,
        browserSubscriptionPresent: false,
        permission: "unsupported",
        prompt: {
          available: false,
          dismissedUntil: null,
          lastOutcome: null
        },
        subscribed: false,
        subscriptionId: null,
        supported: false
      };
    }

    if (!options) {
      return {
        bindingUnknown: false,
        configured: false,
        browserSubscriptionPresent: false,
        consentRequired: false,
        permission: Notification.permission,
        prompt: {
          available: false,
          dismissedUntil: null,
          lastOutcome: null
        },
        subscribed: false,
        subscriptionId: null,
        supported: true
      };
    }

    var configuration = publicConfiguration || configuredWorkerSettings();
    var registration = await getExactServiceWorkerRegistration(configuration);
    var subscription = registration
      ? await registration.pushManager.getSubscription()
      : null;
    var localState = readLocalState();
    var dismissedUntil = localState.prompt?.dismissedUntil;
    var hasCompleteBinding = Boolean(
      normalizedSubscriptionId(localState.subscriptionId) &&
      normalizedRevocationToken(localState.revocationToken)
    );
    var bindingUnknown = Boolean(subscription && !hasCompleteBinding);
    var orphanLocallyUnsubscribed = false;

    if (bindingUnknown) {
      try {
        orphanLocallyUnsubscribed = await subscription.unsubscribe();
      } catch {
        orphanLocallyUnsubscribed = false;
      }
      writeLocalState({
        consentRequired: true,
        pendingDetach: localState.pendingDetach,
        pendingRequests: localState.pendingRequests || {},
        pendingUnsubscribe: localState.pendingUnsubscribe,
        prompt: localState.prompt,
        revocationToken: undefined,
        subscriptionId: undefined
      });
      localState = readLocalState();
    }

    var subscribed = Boolean(
      subscription && hasCompleteBinding && !localState.consentRequired
    );

    return {
      bindingUnknown: bindingUnknown,
      configured: true,
      browserSubscriptionPresent:
        Boolean(subscription) && !orphanLocallyUnsubscribed,
      consentRequired: Boolean(localState.consentRequired),
      permission: Notification.permission,
      prompt: {
        available:
          Notification.permission !== "denied" &&
          (!dismissedUntil || dismissedUntil <= Date.now()),
        dismissedUntil: dismissedUntil
          ? new Date(dismissedUntil).toISOString()
          : null,
        lastOutcome: localState.prompt?.lastOutcome || null
      },
      subscribed: subscribed,
      subscriptionId: subscribed ? localState.subscriptionId : null,
      supported: true
    };
  }

  async function subscribe(subscribeOptions) {
    assertSupported();
    var configured = assertConfigured();
    if (
      !navigator.userActivation ||
      navigator.userActivation.isActive !== true
    ) {
      throw new Error(
        "WepyPush.subscribe must run directly from a visitor click or key action."
      );
    }

    var permissionBefore = Notification.permission;
    var softPromptEvidence = activeSoftPromptEvidence;
    var topicIds = normalizeTopicIds(
      subscribeOptions && typeof subscribeOptions === "object"
        ? subscribeOptions.topicIds
        : configured.topicIds
    );
    var initialLocalState = readLocalState();
    if (initialLocalState.consentRequired && !softPromptEvidence) {
      throw new Error(
        "Fresh consent is required after the previous customer identity was detached. Open WepyPush.showPrompt from the notification settings action."
      );
    }

    var permission = permissionBefore;
    if (permission === "default") {
      permission = await Notification.requestPermission();
    }
    if (permission !== "granted") {
      throw new Error("Notification permission was not granted.");
    }

    // The browser permission request must remain in the original click task.
    // Only the stateful lifecycle work waits for the per-application lock.
    return runLifecycleMutation(
      configured.publicAppId,
      function subscribeAfterPermission() {
        return subscribeWithPermission(
          configured,
          permissionBefore,
          permission,
          softPromptEvidence,
          topicIds
        );
      }
    );
  }

  async function subscribeWithPermission(
    configured,
    permissionBefore,
    permission,
    softPromptEvidence,
    topicIds
  ) {
    var localState = readLocalState();
    if (localState.consentRequired && !softPromptEvidence) {
      throw new Error(
        "Fresh consent is required after the previous customer identity was detached. Open WepyPush.showPrompt from the notification settings action."
      );
    }
    if (Notification.permission !== "granted") {
      throw new Error("Notification permission is no longer granted.");
    }

    var configuration = await loadPublicConfiguration();
    var registration = await ensureServiceWorker(configuration);

    var subscription = await registration.pushManager.getSubscription();
    var hasCompleteBinding = Boolean(
      normalizedSubscriptionId(localState.subscriptionId) &&
      normalizedRevocationToken(localState.revocationToken)
    );
    if (subscription && (!hasCompleteBinding || localState.consentRequired)) {
      var previousBindingRemoved = false;
      try {
        previousBindingRemoved = await subscription.unsubscribe();
      } catch {
        previousBindingRemoved = false;
      }
      writeLocalState({
        consentRequired: true,
        pendingDetach: localState.pendingDetach,
        pendingRequests: localState.pendingRequests || {},
        pendingUnsubscribe: localState.pendingUnsubscribe,
        prompt: localState.prompt,
        revocationToken: hasCompleteBinding
          ? localState.revocationToken
          : undefined,
        subscriptionId: hasCompleteBinding
          ? localState.subscriptionId
          : undefined
      });
      if (!previousBindingRemoved) {
        throw new Error(
          "The previous browser notification binding could not be revoked safely. Try again before enabling notifications for another customer."
        );
      }
      subscription = null;
      if (!softPromptEvidence) {
        throw new Error(
          "This browser has an unverified prior binding. Open WepyPush.showPrompt for fresh consent before subscribing again."
        );
      }
    }
    if (!subscription) {
      // register() can resolve while the worker for this scope is still installing.
      await waitForActiveServiceWorker(registration);
      subscription = await registration.pushManager.subscribe({
        applicationServerKey: base64UrlToUint8Array(
          configuration.vapidPublicKey
        ),
        userVisibleOnly: true
      });
    }

    var promptKind = softPromptEvidence
      ? "WEPY_SOFT_PROMPT"
      : permissionBefore === "default"
        ? "BROWSER_NATIVE_PROMPT"
        : "EXISTING_PERMISSION";
    var payload = await subscriptionPayload(
      subscription,
      configuration,
      {
        permissionAfter: "GRANTED",
        permissionBefore:
          permissionBefore === "granted" ? "GRANTED" : "DEFAULT",
        prompt: softPromptEvidence,
        promptKind: promptKind
      },
      topicIds
    );
    var result = await requestJsonIdempotently(
      "subscribe",
      configured.apiBaseUrl +
        "/public/push/apps/" +
        encodeURIComponent(configured.publicAppId) +
        "/subscriptions",
      payload,
      {
        credentials: "omit",
        headers: { "content-type": "application/json" },
        method: "POST",
        referrerPolicy: "no-referrer"
      }
    );
    var subscriptionId =
      result && result.subscription && result.subscription.id;
    var revocationToken =
      result && result.subscription && result.subscription.revocationToken;
    if (
      !normalizedSubscriptionId(subscriptionId) ||
      !normalizedRevocationToken(revocationToken)
    ) {
      throw new Error(
        "The subscription was saved without a usable revocation binding."
      );
    }
    setSubscriptionState(subscriptionId, revocationToken, false);
    return {
      permission: permission,
      subscribed: true,
      subscriptionId: subscriptionId
    };
  }

  function boundedPromptText(value, fallback, maximumLength) {
    return typeof value === "string" && value.trim()
      ? value.trim().slice(0, maximumLength)
      : fallback;
  }

  async function getPromptConfigVersion(title, body) {
    var encoded = new TextEncoder().encode(
      JSON.stringify({ body: body, title: title })
    );
    var digest = await global.crypto.subtle.digest("SHA-256", encoded);
    return "sha256-" + bytesToHex(digest).slice(0, 32);
  }

  function emitPromptOutcome(outcome, detail) {
    var configured = assertConfigured();
    var callbacks = [
      configured.onPromptOutcome,
      global.WepyPushCallbacks && global.WepyPushCallbacks.onPromptOutcome
    ];
    callbacks.forEach(function callPromptOutcome(callback) {
      if (typeof callback !== "function") return;
      try {
        callback({
          detail: detail || null,
          outcome: outcome,
          publicAppId: configured.publicAppId
        });
      } catch {
        // Customer callbacks cannot interrupt consent or subscription state.
      }
    });
  }

  function recordPromptOutcome(outcome, dismissedUntil, detail) {
    var state = readLocalState();
    writeLocalState({
      consentRequired: state.consentRequired,
      pendingDetach: state.pendingDetach,
      pendingRequests: state.pendingRequests || {},
      pendingUnsubscribe: state.pendingUnsubscribe,
      prompt: {
        dismissedUntil: dismissedUntil || undefined,
        lastOutcome: outcome
      },
      revocationToken: state.revocationToken,
      subscriptionId: state.subscriptionId
    });
    emitPromptOutcome(outcome, detail);
  }

  function promptErrorMessage(error) {
    var message =
      error && typeof error.message === "string" ? error.message : "";
    if (
      error &&
      error.name === "AbortError" &&
      /(?:^|: )Registration failed - (?:push service (?:error|not available)|could not connect to push server)\.?$/i.test(
        message
      )
    ) {
      return "Your browser could not finish registering for notifications. Please try again in a few minutes.";
    }
    return (
      message.slice(0, 240) || "Notifications could not be enabled. Try again."
    );
  }

  async function showPrompt(promptOptions) {
    assertSupported();
    var configured = assertConfigured();
    if (activePrompt) return activePrompt;

    var input =
      promptOptions && typeof promptOptions === "object" ? promptOptions : {};
    var localState = readLocalState();
    var dismissedUntil = localState.prompt?.dismissedUntil || 0;
    if (!input.force && dismissedUntil > Date.now()) {
      emitPromptOutcome("backoff", {
        dismissedUntil: new Date(dismissedUntil).toISOString()
      });
      return { outcome: "backoff" };
    }
    if (Notification.permission === "denied") {
      recordPromptOutcome("permission-denied", 0, null);
      return { outcome: "permission-denied" };
    }

    var currentStatus = await status();
    if (currentStatus.subscribed) {
      recordPromptOutcome("subscribed", 0, {
        subscriptionId: currentStatus.subscriptionId
      });
      return {
        outcome: "subscribed",
        subscriptionId: currentStatus.subscriptionId
      };
    }

    var configuration = await loadPublicConfiguration();
    var prompt = configuration.promptConfig || {};
    var title = boundedPromptText(prompt.title, "Turn on notifications", 100);
    var body = boundedPromptText(
      prompt.body,
      "Get timely updates in this browser.",
      240
    );
    var allowLabel = boundedPromptText(prompt.allowLabel, "Allow", 40);
    var laterLabel = boundedPromptText(prompt.laterLabel, "Later", 40);
    var promptEvidence = {
      body: body,
      configVersion: await getPromptConfigVersion(title, body),
      title: title
    };

    activePrompt = new Promise(function renderPrompt(resolve) {
      var promptId = "wepy-push-prompt";
      var dialog = document.createElement("dialog");
      var heading = document.createElement("h2");
      var description = document.createElement("p");
      var feedback = document.createElement("p");
      var actions = document.createElement("div");
      var laterButton = document.createElement("button");
      var allowButton = document.createElement("button");

      dialog.className = "wepy-push-prompt";
      dialog.setAttribute("aria-describedby", promptId + "-description");
      dialog.setAttribute("aria-labelledby", promptId + "-title");
      dialog.setAttribute("data-wepy-push-prompt", "");
      Object.assign(dialog.style, {
        border: "1px solid CanvasText",
        borderRadius: "12px",
        boxShadow: "0 20px 60px rgb(0 0 0 / 0.25)",
        color: "CanvasText",
        colorScheme: "light dark",
        maxWidth: "min(420px, calc(100vw - 32px))",
        padding: "24px",
        width: "100%"
      });

      heading.id = promptId + "-title";
      heading.textContent = title;
      Object.assign(heading.style, {
        font: "600 20px/1.3 system-ui, sans-serif",
        margin: "0 0 8px"
      });
      description.id = promptId + "-description";
      description.textContent = body;
      Object.assign(description.style, {
        font: "400 14px/1.5 system-ui, sans-serif",
        margin: "0"
      });
      feedback.setAttribute("aria-live", "polite");
      Object.assign(feedback.style, {
        font: "400 13px/1.4 system-ui, sans-serif",
        margin: "12px 0 0",
        minHeight: "18px"
      });
      actions.className = "wepy-push-prompt-actions";
      Object.assign(actions.style, {
        display: "flex",
        flexWrap: "wrap",
        gap: "8px",
        justifyContent: "flex-end",
        marginTop: "20px"
      });
      [laterButton, allowButton].forEach(function stylePromptButton(button) {
        Object.assign(button.style, {
          border: "1px solid CanvasText",
          borderRadius: "8px",
          cursor: "pointer",
          font: "600 14px/1 system-ui, sans-serif",
          minHeight: "44px",
          padding: "0 16px"
        });
        button.type = "button";
      });
      laterButton.className = "wepy-push-prompt-later";
      laterButton.textContent = laterLabel;
      allowButton.className = "wepy-push-prompt-allow";
      allowButton.textContent = allowLabel;

      function finish(outcome, detail, backoffUntil) {
        recordPromptOutcome(outcome, backoffUntil || 0, detail);
        if (dialog.open) dialog.close();
        dialog.remove();
        activePrompt = null;
        resolve(Object.assign({ outcome: outcome }, detail || {}));
      }

      function dismissPrompt() {
        finish("dismissed", null, Date.now() + 7 * 24 * 60 * 60 * 1000);
      }

      laterButton.addEventListener("click", dismissPrompt);
      dialog.addEventListener("cancel", function handleCancel(event) {
        event.preventDefault();
        dismissPrompt();
      });
      allowButton.addEventListener("click", function handleAllow() {
        allowButton.disabled = true;
        laterButton.disabled = true;
        feedback.textContent = "Turning on browser notifications…";
        activeSoftPromptEvidence = promptEvidence;
        void subscribe({
          topicIds:
            input.topicIds === undefined ? configured.topicIds : input.topicIds
        })
          .then(function handleSubscribed(result) {
            finish("subscribed", {
              subscriptionId: result.subscriptionId
            });
          })
          .catch(function handleSubscriptionError(error) {
            if (Notification.permission === "denied") {
              finish("permission-denied", null);
              return;
            }
            feedback.textContent = promptErrorMessage(error);
            allowButton.disabled = false;
            laterButton.disabled = false;
            emitPromptOutcome("error", null);
            allowButton.focus();
          })
          .finally(function clearPromptEvidence() {
            activeSoftPromptEvidence = null;
          });
      });

      actions.append(laterButton, allowButton);
      dialog.append(heading, description, feedback, actions);
      document.body.append(dialog);
      dialog.showModal();
      allowButton.focus();
    });

    return activePrompt;
  }

  async function unsubscribe() {
    assertSupported();
    var configured = assertConfigured();
    return runLifecycleMutation(
      configured.publicAppId,
      unsubscribeWithinLifecycleLock
    );
  }

  async function updateTopics(topicIds) {
    var configured = assertConfigured();
    var selectedTopicIds = normalizeTopicIds(topicIds);
    return runLifecycleMutation(
      configured.publicAppId,
      async function updateTopicsWithinLifecycleLock() {
        var state = readLocalState();
        if (
          state.consentRequired ||
          !normalizedSubscriptionId(state.subscriptionId) ||
          !normalizedRevocationToken(state.revocationToken)
        ) {
          throw new Error(
            "A verified active Push subscription is required to update topics."
          );
        }
        return requestJsonIdempotently(
          "preferences",
          configured.apiBaseUrl +
            "/public/push/apps/" +
            encodeURIComponent(configured.publicAppId) +
            "/preferences",
          {
            revocationToken: state.revocationToken,
            subscriptionId: state.subscriptionId,
            topicIds: selectedTopicIds
          },
          {
            credentials: "omit",
            headers: { "content-type": "application/json" },
            method: "POST",
            referrerPolicy: "no-referrer"
          }
        );
      }
    );
  }

  async function trackConversion(name, conversionOptions) {
    var configured = assertConfigured();
    if (
      typeof name !== "string" ||
      !/^[A-Za-z][A-Za-z0-9._-]{0,127}$/.test(name.trim())
    ) {
      throw new Error("Conversion name is invalid.");
    }
    var input =
      conversionOptions && typeof conversionOptions === "object"
        ? conversionOptions
        : {};
    if (
      typeof input.eventId !== "string" ||
      !input.eventId.trim() ||
      input.eventId.trim().length > 128
    ) {
      throw new Error(
        "A stable eventId is required so conversion retries remain idempotent."
      );
    }
    var state = readLocalState();
    if (
      state.consentRequired ||
      !normalizedSubscriptionId(state.subscriptionId) ||
      !normalizedRevocationToken(state.revocationToken)
    ) {
      throw new Error(
        "A verified Push subscription is required to record a conversion."
      );
    }
    var payload = {
      campaignDeliveryId:
        input.campaignDeliveryId === undefined
          ? null
          : input.campaignDeliveryId,
      currency: input.currency === undefined ? null : input.currency,
      eventId: input.eventId.trim(),
      name: name.trim(),
      occurredAt:
        input.occurredAt === undefined
          ? new Date().toISOString()
          : new Date(input.occurredAt).toISOString(),
      revocationToken: state.revocationToken,
      subscriptionId: state.subscriptionId,
      valueMinor: input.valueMinor === undefined ? null : input.valueMinor
    };
    return requestJsonIdempotently(
      "conversion",
      configured.apiBaseUrl +
        "/public/push/apps/" +
        encodeURIComponent(configured.publicAppId) +
        "/conversions",
      payload,
      {
        credentials: "omit",
        headers: { "content-type": "application/json" },
        method: "POST",
        referrerPolicy: "no-referrer"
      }
    );
  }

  async function unsubscribeWithinLifecycleLock() {
    var configuration = publicConfiguration || configuredWorkerSettings();
    var registration = await getExactServiceWorkerRegistration(configuration);
    var subscription = registration
      ? await registration.pushManager.getSubscription()
      : null;
    var state = readLocalState();
    var pendingUnsubscribe =
      state.pendingUnsubscribe ||
      (state.subscriptionId && state.revocationToken
        ? {
            revocationToken: state.revocationToken,
            subscriptionId: state.subscriptionId
          }
        : null);
    var localUnsubscribed = true;
    var localError = null;

    if (pendingUnsubscribe) {
      writeLocalState({
        consentRequired: state.consentRequired,
        pendingDetach: state.pendingDetach,
        pendingRequests: state.pendingRequests || {},
        pendingUnsubscribe: pendingUnsubscribe,
        prompt: state.prompt,
        revocationToken: state.revocationToken,
        subscriptionId: state.subscriptionId
      });
    }

    if (subscription) {
      try {
        localUnsubscribed = await subscription.unsubscribe();
      } catch (error) {
        localUnsubscribed = false;
        localError =
          error && typeof error.message === "string"
            ? error.message.slice(0, 240)
            : "The browser could not remove its local push subscription.";
      }
    }
    setSubscriptionState(null, null);

    if (!pendingUnsubscribe) {
      return {
        error: localError,
        localUnsubscribed: localUnsubscribed,
        retryAvailable: !localUnsubscribed,
        serverRecorded: null
      };
    }

    var serverRecorded = await retryPendingUnsubscribe();
    if (serverRecorded) {
      return {
        error: localError,
        localUnsubscribed: localUnsubscribed,
        retryAvailable: !localUnsubscribed,
        serverRecorded: true
      };
    }

    return {
      error: [
        localError,
        "Wepy could not record the server tombstone yet. It will retry from this browser."
      ]
        .filter(Boolean)
        .join(" "),
      localUnsubscribed: localUnsubscribed,
      retryAvailable: true,
      serverRecorded: false
    };
  }

  async function identify(identityAssertion) {
    var configured = assertConfigured();
    if (typeof identityAssertion !== "string" || !identityAssertion.trim()) {
      throw new Error("A signed identity assertion is required.");
    }
    var normalizedAssertion = identityAssertion.trim();
    return runLifecycleMutation(
      configured.publicAppId,
      function identifyWithLifecycleLock() {
        return identifyWithinLifecycleLock(configured, normalizedAssertion);
      }
    );
  }

  async function identifyWithinLifecycleLock(configured, identityAssertion) {
    var localState = readLocalState();
    if (!localState.subscriptionId) {
      throw new Error("Subscribe this browser before identifying it.");
    }
    if (localState.consentRequired) {
      throw new Error(
        "Fresh notification consent is required before identifying a new customer."
      );
    }

    var payload = {
      assertion: identityAssertion,
      subscriptionId: localState.subscriptionId
    };
    var result = await requestJsonIdempotently(
      "identify",
      configured.apiBaseUrl +
        "/public/push/apps/" +
        encodeURIComponent(configured.publicAppId) +
        "/identify",
      payload,
      {
        credentials: "omit",
        headers: { "content-type": "application/json" },
        method: "POST",
        referrerPolicy: "no-referrer"
      }
    );
    if (
      result &&
      result.identity &&
      result.identity.detached === true &&
      result.identity.consentRequired === true
    ) {
      var latestState = readLocalState();
      writeLocalState({
        consentRequired: true,
        pendingDetach: latestState.pendingDetach,
        pendingRequests: latestState.pendingRequests || {},
        pendingUnsubscribe: latestState.pendingUnsubscribe,
        prompt: latestState.prompt,
        revocationToken: latestState.revocationToken,
        subscriptionId: latestState.subscriptionId
      });
      await revokeLocalBrowserSubscription();
    }
    return result;
  }

  async function createTestDevicePairing() {
    assertSupported();
    var configured = assertConfigured();
    if (
      !navigator.userActivation ||
      navigator.userActivation.isActive !== true
    ) {
      throw new Error(
        "WepyPush.createTestDevicePairing must run directly from a visitor click or key action."
      );
    }

    var state = readLocalState();
    var subscriptionId = normalizedSubscriptionId(state.subscriptionId);
    var revocationToken = normalizedRevocationToken(state.revocationToken);
    var currentStatus = await status();
    if (
      !subscriptionId ||
      !revocationToken ||
      state.consentRequired ||
      !currentStatus.subscribed ||
      currentStatus.subscriptionId !== subscriptionId
    ) {
      throw new Error(
        "Subscribe this browser with a verified Wepy binding before creating a test-device pairing code."
      );
    }

    var result = await requestJsonIdempotently(
      "test-device-pairing",
      configured.apiBaseUrl +
        "/public/push/apps/" +
        encodeURIComponent(configured.publicAppId) +
        "/test-device-pairings",
      {
        revocationToken: revocationToken,
        subscriptionId: subscriptionId
      },
      {
        credentials: "omit",
        headers: { "content-type": "application/json" },
        method: "POST",
        referrerPolicy: "no-referrer"
      }
    );
    var pairing = result && result.pairing;
    if (
      !pairing ||
      typeof pairing.code !== "string" ||
      !/^[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}-[0-9A-HJKMNP-TV-Z]{4}$/.test(
        pairing.code
      ) ||
      typeof pairing.expiresAt !== "string" ||
      !Number.isFinite(Date.parse(pairing.expiresAt)) ||
      Date.parse(pairing.expiresAt) <= Date.now()
    ) {
      throw new Error("Wepy returned an invalid test-device pairing code.");
    }

    return {
      pairing: {
        code: pairing.code,
        expiresAt: pairing.expiresAt
      }
    };
  }

  async function detachIdentity() {
    assertSupported();
    var configured = assertConfigured();
    return runLifecycleMutation(
      configured.publicAppId,
      detachIdentityWithinLifecycleLock
    );
  }

  async function detachIdentityWithinLifecycleLock() {
    var state = readLocalState();
    if (!state.subscriptionId || !state.revocationToken) {
      throw new Error(
        "This browser has no revocation binding to detach. Call unsubscribe if a local browser subscription still exists."
      );
    }

    writeLocalState({
      consentRequired: true,
      pendingDetach: {
        revocationToken: state.revocationToken,
        subscriptionId: state.subscriptionId
      },
      pendingRequests: state.pendingRequests || {},
      pendingUnsubscribe: state.pendingUnsubscribe,
      prompt: state.prompt,
      revocationToken: state.revocationToken,
      subscriptionId: state.subscriptionId
    });

    // Invalidate the browser endpoint before contacting Wepy. This closes the
    // shared-browser race for notifications already queued for the old user,
    // while the persisted revocation binding remains available for a durable
    // server detach or tombstone retry.
    var localUnsubscribed = await revokeLocalBrowserSubscription();
    var detachAttempt = await retryPendingDetach();
    if (detachAttempt.ok) {
      var detachedResult = detachAttempt.result || {
        identity: {
          consentRequired: true,
          detached: true,
          subscriptionId: state.subscriptionId
        }
      };
      detachedResult.outcome = {
        localUnsubscribed: localUnsubscribed,
        serverDetached: true,
        serverRecorded: true
      };
      return detachedResult;
    }

    var fallback = await fallBackPendingDetachToUnsubscribe();
    return {
      fallback: {
        localUnsubscribed: localUnsubscribed || fallback.localUnsubscribed,
        serverRecorded: fallback.serverRecorded
      },
      identity: {
        consentRequired: true,
        detached: false,
        subscriptionId: state.subscriptionId
      },
      outcome: {
        localUnsubscribed: localUnsubscribed || fallback.localUnsubscribed,
        serverDetached: false,
        serverRecorded: fallback.serverRecorded
      }
    };
  }

  async function verifyInstallation() {
    assertSupported();
    var configured = assertConfigured();
    var configuration;
    var alreadyVerified = false;
    try {
      configuration = await loadPublicConfiguration();
      alreadyVerified = true;
    } catch {
      // Config remains origin-gated until the short-lived challenge succeeds.
      configuration = configuredWorkerSettings();
    }

    var registration = await ensureServiceWorker(configuration);
    await requireWepyPushRuntime(registration);

    if (alreadyVerified) {
      return { installation: { status: "VERIFIED" } };
    }
    if (!configured.verificationToken) {
      throw new Error(
        "A verificationToken is required for installation checks."
      );
    }

    var payload = { verificationToken: configured.verificationToken };
    return requestJsonIdempotently(
      "verify-installation",
      configured.apiBaseUrl +
        "/public/push/apps/" +
        encodeURIComponent(configured.publicAppId) +
        "/verify-installation",
      payload,
      {
        credentials: "omit",
        headers: { "content-type": "application/json" },
        method: "POST",
        referrerPolicy: "no-referrer"
      }
    );
  }

  global.WepyPush = Object.freeze({
    configure: configure,
    createTestDevicePairing: createTestDevicePairing,
    detachIdentity: detachIdentity,
    identify: identify,
    showPrompt: showPrompt,
    status: status,
    subscribe: subscribe,
    trackConversion: trackConversion,
    unsubscribe: unsubscribe,
    updateTopics: updateTopics,
    verifyInstallation: verifyInstallation,
    version: SDK_VERSION
  });
})(window);
