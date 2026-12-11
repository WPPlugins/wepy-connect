/* Guided Wepy connection; no workspace credential is sent to this script. GPL-2.0-or-later. */
(function () {
  "use strict";
  var settings = window.wepyAdmin;
  if (!settings || !settings.connection) return;
  var state = settings.connection;
  var labels = settings.connectionLabels;
  var status = document.getElementById("wepy-connection-status");
  var form = document.getElementById("wepy-settings-form");
  var fields = document.getElementById("wepy-settings-fields");
  var connectButtons = Array.from(
    document.querySelectorAll("[data-wepy-connect]")
  );
  var approvalLink = document.getElementById("wepy-approval-link");
  var cancelButton = document.getElementById("wepy-connect-cancel");
  var cancelling = false;
  var picker = document.querySelector("select#wepy-form_id");
  var search = document.getElementById("wepy-form-search");
  var formsStatus = document.getElementById("wepy-forms-status");
  var refreshButton = document.getElementById("wepy-refresh-forms");
  var dirty = false;
  var busy = false;
  var polling = false;
  var pollTimer;
  var searchTimer;
  var searchSequence = 0;
  var disconnectDialog = document.getElementById("wepy-disconnect-dialog");
  var disconnectOpener = document.getElementById("wepy-disconnect-open");

  function announce(message) {
    status.textContent = message;
  }
  function setBusy(value) {
    busy = value;
    connectButtons.forEach(function (button) {
      button.disabled = value;
    });
    if (disconnectOpener) disconnectOpener.disabled = value;
  }
  async function request(action, values) {
    var body = new URLSearchParams({
      action: "wepy_connect_" + action,
      nonce: settings.nonce
    });
    Object.keys(values || {}).forEach(function (key) {
      body.set(key, values[key]);
    });
    var controller = new AbortController();
    var timeout = window.setTimeout(function () {
      controller.abort();
    }, 25000);
    try {
      var response = await fetch(settings.ajaxUrl, {
        method: "POST",
        credentials: "same-origin",
        body: body,
        signal: controller.signal
      });
      var result;
      try {
        result = await response.json();
      } catch (_) {
        throw new Error(labels.failed);
      }
      if (!response.ok || !result.success) {
        var error = new Error(
          (result && result.data && result.data.message) || labels.failed
        );
        error.status = response.status;
        error.connectionRequired = Boolean(
          result && result.data && result.data.connectionRequired
        );
        throw error;
      }
      return result.data;
    } finally {
      window.clearTimeout(timeout);
    }
  }
  function validApprovalUrl(value) {
    try {
      var url = new URL(value);
      var approved = new URL(settings.connectWebOrigin);
      return url.origin === approved.origin &&
        url.pathname === "/wordpress/connect" &&
        /^[a-f0-9-]{36}$/i.test(url.searchParams.get("request") || "") &&
        Array.from(url.searchParams.keys()).length === 1 &&
        !url.hash
        ? url.href
        : null;
    } catch (_) {
      return null;
    }
  }
  function schedulePoll() {
    window.clearTimeout(pollTimer);
    pollTimer = window.setTimeout(poll, 3000);
  }
  async function poll() {
    if (polling || cancelling || !state.pending) return;
    polling = true;
    try {
      var next = await request("poll");
      if (cancelling) return;
      state = next;
      if (next.justConnected) {
        announce(labels.connected);
        window.location.reload();
        return;
      }
      if (!next.pending) {
        fields.disabled = false;
        approvalLink.hidden = true;
        cancelButton.hidden = true;
        announce(labels.expired);
        return;
      }
      announce(labels.waiting);
    } catch (error) {
      announce(error.message || labels.failed);
      if (
        error.status === 403 ||
        error.status === 409 ||
        (state.pendingExpiresAt &&
          Date.parse(state.pendingExpiresAt) <= Date.now())
      ) {
        state.pending = false;
        fields.disabled = false;
        approvalLink.hidden = true;
        cancelButton.hidden = true;
      }
    } finally {
      polling = false;
      if (state.pending) schedulePoll();
    }
  }
  async function start(event) {
    if (busy) return;
    if (dirty) return announce(labels.saveFirst);
    var popup = window.open("about:blank", "_blank");
    if (popup) {
      popup.document.title = labels.opening;
      popup.document.body.textContent = labels.opening;
      popup.opener = null;
    }
    setBusy(true);
    fields.disabled = true;
    announce(labels.preparing);
    try {
      state = await request("start", {
        intent: event.currentTarget.dataset.wepyConnect || "FORMS"
      });
      var url = validApprovalUrl(state.authorizationUrl);
      if (!url) throw new Error(labels.failed);
      approvalLink.href = url;
      approvalLink.hidden = false;
      cancelButton.hidden = false;
      if (popup && !popup.closed) popup.location.href = url;
      announce(labels.waiting);
      schedulePoll();
    } catch (error) {
      if (popup && !popup.closed) popup.close();
      fields.disabled = false;
      announce(error.message || labels.failed);
    } finally {
      setBusy(false);
    }
  }
  connectButtons.forEach(function (button) {
    button.addEventListener("click", start);
  });
  cancelButton.addEventListener("click", async function () {
    if (busy) return;
    cancelling = true;
    window.clearTimeout(pollTimer);
    setBusy(true);
    cancelButton.disabled = true;
    try {
      state = await request("cancel");
      fields.disabled = false;
      approvalLink.hidden = true;
      cancelButton.hidden = true;
      announce(labels.cancelled);
    } catch (error) {
      if (error.status === 409) {
        window.location.reload();
        return;
      }
      announce(error.message || labels.failed);
    } finally {
      cancelling = false;
      cancelButton.disabled = false;
      setBusy(false);
    }
  });
  form.addEventListener("input", function (event) {
    if (event.target !== search) dirty = true;
  });
  form.addEventListener("change", function (event) {
    if (event.target !== search) dirty = true;
  });
  document.addEventListener("visibilitychange", function () {
    if (!document.hidden && state.pending) poll();
  });
  if (state.pending) schedulePoll();

  function updateSpecificCode() {
    var input = picker || document.getElementById("wepy-form_id");
    if (!input) return;
    var id = input.value;
    var row = document.getElementById("wepy-specific-form-row");
    var code = document.getElementById("wepy-specific-form-code");
    var button = document.getElementById("wepy-copy-specific-form");
    var valid =
      /^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i.test(
        id
      );
    row.hidden = !valid;
    if (valid) {
      var value = '[wepy_form id="' + id + '"]';
      code.textContent = value;
      button.dataset.wepyCopy = value;
    }
  }
  async function refreshForms() {
    if (!picker || busy) return;
    var sequence = ++searchSequence;
    var selected = picker.value;
    refreshButton.disabled = true;
    formsStatus.textContent = labels.loadingForms;
    try {
      var next = await request("refresh", {
        formSearch: search.value,
        selectedFormId: selected
      });
      if (sequence !== searchSequence) return;
      var currentSelection = picker.value;
      var currentLabel = picker.selectedOptions.length
        ? picker.selectedOptions[0].textContent
        : labels.previousForm;
      var options = [new Option(labels.chooseForm, "")];
      next.forms.forEach(function (item) {
        options.push(
          new Option(item.name || item.title || labels.untitledForm, item.id)
        );
      });
      if (
        currentSelection &&
        !next.forms.some(function (item) {
          return item.id === currentSelection;
        })
      )
        options.push(new Option(currentLabel, currentSelection));
      picker.replaceChildren.apply(picker, options);
      picker.value = currentSelection;
      formsStatus.textContent = next.formsTruncated
        ? labels.refineSearch
        : next.forms.length
          ? labels.formsReady
          : labels.noForms;
      updateSpecificCode();
    } catch (error) {
      if (sequence === searchSequence) {
        formsStatus.textContent = error.message || labels.failed;
        if (error.connectionRequired) {
          state.connected = false;
          var badge = document.querySelector(".wepy-status-badge");
          badge.textContent = labels.reconnectNeeded;
          badge.classList.remove("is-connected");
          announce(error.message || labels.failed);
        }
      }
    } finally {
      if (sequence === searchSequence) refreshButton.disabled = false;
    }
  }
  if (picker) {
    picker.addEventListener("change", updateSpecificCode);
    refreshButton.addEventListener("click", refreshForms);
    search.addEventListener("input", function () {
      window.clearTimeout(searchTimer);
      searchTimer = window.setTimeout(refreshForms, 350);
    });
    refreshForms();
  }
  updateSpecificCode();
  if (disconnectOpener) {
    disconnectOpener.addEventListener("click", function () {
      if (dirty) return announce(labels.saveFirst);
      disconnectDialog.showModal();
    });
    document
      .getElementById("wepy-disconnect-cancel")
      .addEventListener("click", function () {
        disconnectDialog.close();
      });
    disconnectDialog.addEventListener("close", function () {
      disconnectOpener.focus();
    });
    document
      .getElementById("wepy-disconnect-confirm")
      .addEventListener("click", async function () {
        var button = this;
        button.disabled = true;
        try {
          await request("disconnect");
          window.location.reload();
        } catch (error) {
          disconnectDialog.close();
          announce(error.message || labels.failed);
        } finally {
          button.disabled = false;
        }
      });
  }
})();
