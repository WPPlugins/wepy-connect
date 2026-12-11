/* Wepy WordPress notification controls. GPL-2.0-or-later. */
(function () {
  "use strict";
  var settings = window.wepyFrontend;
  if (!settings || !window.WepyPush) return;
  var labels = settings.labels;
  var dialog = null;
  var previousFocus = null;
  var configuring = null;

  function configure() {
    if (!configuring)
      configuring = window.WepyPush.configure(settings.configuration).catch(
        function (error) {
          configuring = null;
          throw error;
        }
      );
    return configuring;
  }

  function button(text, action) {
    var element = document.createElement("button");
    element.type = "button";
    element.className = "wepy-push-button";
    element.textContent = text;
    element.addEventListener("click", action);
    return element;
  }

  async function refresh(message) {
    if (!dialog || !dialog.open) return;
    var status = dialog.querySelector('[role="status"]');
    var actions = dialog.querySelector(".wepy-push-actions");
    actions.replaceChildren();
    status.textContent = labels.loading;
    try {
      await configure();
      var state = await window.WepyPush.status();
      if (!dialog || !dialog.open) return;
      if (!state.supported) {
        status.textContent = labels.unsupported;
        return;
      }
      status.textContent =
        message ||
        (state.subscribed
          ? labels.on
          : state.permission === "denied"
            ? labels.blocked
            : labels.off);
      if (
        state.subscribed ||
        state.browserSubscriptionPresent ||
        state.bindingUnknown
      ) {
        actions.append(
          button(labels.unsubscribe, async function () {
            actions.querySelectorAll("button").forEach(function (item) {
              item.disabled = true;
            });
            try {
              var result = await window.WepyPush.unsubscribe();
              await refresh(
                !result.localUnsubscribed
                  ? labels.unavailable
                  : result.serverRecorded === false
                    ? labels.pending
                    : labels.off
              );
            } catch (error) {
              await refresh(labels.unavailable);
            }
          })
        );
      } else if (state.permission !== "denied") {
        actions.append(
          button(labels.allow, async function () {
            // The existing SDK owns its soft prompt, native permission, and consent.
            dialog.close();
            try {
              await window.WepyPush.showPrompt({ force: true });
            } catch (error) {
              await openPanel(labels.unavailable);
            }
          })
        );
      }
    } catch (error) {
      status.textContent = labels.unavailable;
      actions.append(
        button(labels.retry, function () {
          refresh();
        })
      );
    }
  }

  async function openPanel(message) {
    if (dialog && dialog.open) return;
    previousFocus = document.activeElement;
    if (!dialog) {
      dialog = document.createElement("dialog");
      dialog.className = "wepy-push-dialog";
      dialog.setAttribute("aria-labelledby", "wepy-push-dialog-title");
      var heading = document.createElement("h2");
      heading.id = "wepy-push-dialog-title";
      heading.textContent = labels.title;
      var close = button(labels.close, function () {
        dialog.close();
      });
      close.classList.add("wepy-push-close");
      var status = document.createElement("p");
      status.setAttribute("role", "status");
      status.setAttribute("aria-live", "polite");
      var actions = document.createElement("div");
      actions.className = "wepy-push-actions";
      dialog.append(heading, status, actions, close);
      dialog.addEventListener("close", function () {
        if (previousFocus && previousFocus.isConnected) previousFocus.focus();
      });
      dialog.addEventListener("click", function (event) {
        if (event.target !== dialog) return;
        var box = dialog.getBoundingClientRect();
        if (
          event.clientX < box.left ||
          event.clientX > box.right ||
          event.clientY < box.top ||
          event.clientY > box.bottom
        )
          dialog.close();
      });
      document.body.append(dialog);
    }
    dialog.showModal();
    await refresh(message);
  }

  document.addEventListener("click", function (event) {
    var target =
      event.target instanceof Element
        ? event.target.closest("[data-wepy-push-open]")
        : null;
    if (target) openPanel().catch(function () {});
  });
})();
