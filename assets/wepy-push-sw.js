(function installWepyPushServiceWorker(worker) {
  "use strict";

  var PAYLOAD_VERSION = 1;
  var RUNTIME_VERSION = "1.0.1";

  function boundedText(value, maximumLength) {
    return typeof value === "string" ? value.slice(0, maximumLength) : "";
  }

  function safeHttpsUrl(value) {
    if (typeof value !== "string" || !value) return null;
    try {
      var url = new URL(value);
      if (url.protocol !== "https:" || url.username || url.password)
        return null;
      return url.href;
    } catch {
      return null;
    }
  }

  function safeEventUrl(value) {
    var url = safeHttpsUrl(value);
    if (!url) return null;
    try {
      var parsed = new URL(url);
      return /^\/public\/push\/apps\/[0-9a-f-]{36}\/events$/i.test(
        parsed.pathname
      ) &&
        !parsed.search &&
        !parsed.hash
        ? url.replace(/\/$/, "")
        : null;
    } catch {
      return null;
    }
  }

  function safeEventToken(value) {
    return typeof value === "string" &&
      value.length >= 16 &&
      value.length <= 4096 &&
      /^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/.test(value)
      ? value
      : null;
  }

  function safeActions(value) {
    if (!Array.isArray(value) || value.length > 2) return [];
    var seen = Object.create(null);
    var actions = [];
    for (var index = 0; index < value.length; index += 1) {
      var entry = value[index];
      var action = boundedText(entry && entry.action, 32);
      var title = boundedText(entry && entry.title, 32);
      if (!/^[a-z][a-z0-9_-]{0,31}$/.test(action) || !title || seen[action]) {
        return [];
      }
      seen[action] = true;
      actions.push({ action: action, title: title });
    }
    return actions;
  }

  function safeActionDestinations(value, actions) {
    var source =
      value && typeof value === "object" && !Array.isArray(value) ? value : {};
    var destinations = Object.create(null);
    actions.forEach(function addSafeDestination(entry) {
      var destination = safeHttpsUrl(source[entry.action]);
      if (destination) destinations[entry.action] = destination;
    });
    return destinations;
  }

  function parsePushPayload(event) {
    if (!event.data) return null;
    try {
      var payload = event.data.json();
      var notification = payload && payload.notification;
      var options = notification && notification.options;
      var data = options && options.data;
      var title = boundedText(notification && notification.title, 120);
      if (payload.version !== PAYLOAD_VERSION || !title || !options || !data) {
        return null;
      }

      var actions = safeActions(options.actions);

      return {
        options: {
          actions: actions.length > 0 ? actions : undefined,
          body: boundedText(options.body, 240),
          data: {
            actionDestinations: safeActionDestinations(
              data.actionDestinations,
              actions
            ),
            destinationUrl: safeHttpsUrl(data.destinationUrl),
            eventToken: safeEventToken(data.eventToken),
            eventUrl: safeEventUrl(data.eventUrl)
          },
          icon: safeHttpsUrl(options.icon) || undefined,
          image: safeHttpsUrl(options.image) || undefined,
          renotify: options.renotify === true,
          tag: boundedText(options.tag, 120) || undefined
        },
        title: title
      };
    } catch {
      return null;
    }
  }

  function postEvent(eventUrl, eventToken, eventName) {
    if (!eventUrl || !eventToken) return Promise.resolve();
    return fetch(eventUrl + "/" + eventName, {
      body: eventToken,
      credentials: "omit",
      keepalive: true,
      method: "POST",
      mode: "no-cors",
      referrerPolicy: "no-referrer"
    }).then(
      function ignoreResponse() {},
      function ignoreTelemetryFailure() {}
    );
  }

  function callSafeCallback(name, detail) {
    var callbacks = worker.WepyPushCallbacks;
    var callback = callbacks && callbacks[name];
    if (typeof callback !== "function") return Promise.resolve();
    try {
      return Promise.resolve(callback(detail)).catch(
        function ignoreHookFailure() {}
      );
    } catch {
      return Promise.resolve();
    }
  }

  async function focusOrOpenDestination(destinationUrl) {
    if (!destinationUrl) return;
    var destination = new URL(destinationUrl);
    var clientList = await worker.clients.matchAll({
      includeUncontrolled: true,
      type: "window"
    });
    var existingClient = clientList.find(function findSameOrigin(client) {
      try {
        return new URL(client.url).origin === destination.origin;
      } catch {
        return false;
      }
    });

    if (existingClient) {
      if (typeof existingClient.navigate === "function") {
        await existingClient
          .navigate(destinationUrl)
          .catch(function ignoreNavigate() {});
      }
      await existingClient.focus();
      return;
    }
    await worker.clients.openWindow(destinationUrl);
  }

  worker.addEventListener("message", function handleRuntimePing(event) {
    var value = event.data;
    var keys =
      value && typeof value === "object" && !Array.isArray(value)
        ? Object.keys(value).sort()
        : [];
    var responsePort = event.ports && event.ports[0];

    if (
      !responsePort ||
      keys.length !== 2 ||
      keys[0] !== "type" ||
      keys[1] !== "version" ||
      value.type !== "WEPY_PUSH_PING" ||
      value.version !== RUNTIME_VERSION
    ) {
      return;
    }

    responsePort.postMessage({
      type: "WEPY_PUSH_READY",
      version: RUNTIME_VERSION
    });
  });

  worker.addEventListener("push", function handlePush(event) {
    var parsed = parsePushPayload(event);
    if (!parsed) return;

    event.waitUntil(
      worker.registration
        .showNotification(parsed.title, parsed.options)
        .then(function afterDisplay() {
          return Promise.all([
            postEvent(
              parsed.options.data.eventUrl,
              parsed.options.data.eventToken,
              "displayed"
            ),
            callSafeCallback("onDisplayed", {
              destinationUrl: parsed.options.data.destinationUrl,
              title: parsed.title
            })
          ]);
        })
    );
  });

  worker.addEventListener("notificationclick", function handleClick(event) {
    event.notification.close();
    var data = event.notification.data || {};
    var action = boundedText(event.action, 32);
    var actionDestinations =
      data.actionDestinations && typeof data.actionDestinations === "object"
        ? data.actionDestinations
        : {};
    var destinationUrl =
      safeHttpsUrl(actionDestinations[action]) ||
      safeHttpsUrl(data.destinationUrl);
    var eventToken = safeEventToken(data.eventToken);
    var eventUrl = safeEventUrl(data.eventUrl);

    event.waitUntil(
      Promise.all([
        postEvent(eventUrl, eventToken, "clicked"),
        focusOrOpenDestination(destinationUrl),
        callSafeCallback("onClicked", {
          action: action || null,
          destinationUrl: destinationUrl
        })
      ])
    );
  });
})(self);
