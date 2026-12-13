/* Interface controls only; message content and editor documents are not read. */
(function () {
  "use strict";
  if (!document.addEventListener || window.asdigSogoControls) return;
  window.asdigSogoControls = true;
  var saved = {};
  try { saved = JSON.parse(localStorage.getItem("asdig-sogo-panes") || "{}"); } catch (_) {}
  function persist() {
    try { localStorage.setItem("asdig-sogo-panes", JSON.stringify(saved)); } catch (_) {}
  }
  function setWidth(pane, key, width) {
    var root = pane.closest('main[ui-view="mailboxes"]');
    var other = root.querySelector(key === "folders" ? ".view-list" : "md-sidenav.md-sidenav-left");
    var reserve = other ? other.getBoundingClientRect().width : 0;
    var minimum = key === "folders" ? 200 : 280;
    var maximum = Math.max(minimum, Math.min(key === "folders" ? 480 : 900,
      root.getBoundingClientRect().width - reserve - 360));
    width = Math.round(Math.min(maximum, Math.max(minimum, width)));
    ["width", "min-width", "max-width", "flex-basis"].forEach(function (name) {
      pane.style.setProperty(name, width + "px", "important");
    });
    pane.style.setProperty("flex-grow", "0", "important");
    pane.style.setProperty("flex-shrink", "0", "important");
    return width;
  }
  function attach(pane, key) {
    if (!pane) return;
    if (Number.isFinite(saved[key])) setWidth(pane, key, saved[key]);
    if (pane.querySelector(':scope > .asdig-pane-divider')) return;
    pane.classList.add("asdig-resizable-pane");
    var handle = document.createElement("div");
    handle.className = "asdig-pane-divider";
    handle.tabIndex = 0;
    handle.setAttribute("role", "separator");
    handle.setAttribute("aria-orientation", "vertical");
    handle.setAttribute("aria-label", key === "folders" ? "Resize folder sidebar" : "Resize message list");
    pane.appendChild(handle);
    handle.addEventListener("pointerdown", function (event) {
      if (event.button !== 0) return;
      event.preventDefault();
      var startX = event.clientX, startWidth = pane.getBoundingClientRect().width;
      handle.setPointerCapture(event.pointerId);
      handle.classList.add("asdig-dragging");
      function move(current) {
        saved[key] = setWidth(pane, key, startWidth + current.clientX - startX);
        handle.setAttribute("aria-valuenow", saved[key]);
        window.dispatchEvent(new Event("resize"));
      }
      function finish() {
        handle.removeEventListener("pointermove", move);
        handle.removeEventListener("pointerup", finish);
        handle.removeEventListener("pointercancel", finish);
        handle.classList.remove("asdig-dragging");
        persist();
      }
      handle.addEventListener("pointermove", move);
      handle.addEventListener("pointerup", finish);
      handle.addEventListener("pointercancel", finish);
    });
    handle.addEventListener("keydown", function (event) {
      if (event.key !== "ArrowLeft" && event.key !== "ArrowRight") return;
      event.preventDefault();
      saved[key] = setWidth(pane, key, pane.getBoundingClientRect().width + (event.key === "ArrowRight" ? 20 : -20));
      handle.setAttribute("aria-valuenow", saved[key]);
      persist();
      window.dispatchEvent(new Event("resize"));
    });
  }
  var pending = false;
  function refresh() {
    pending = false;
    var root = document.querySelector('main[ui-view="mailboxes"]');
    if (!root) return;
    if (!window.matchMedia("(min-width: 1200px)").matches) {
      root.querySelectorAll(".asdig-resizable-pane").forEach(function (pane) {
        ["width", "min-width", "max-width", "flex-basis", "flex-grow", "flex-shrink"].forEach(function (name) {
          pane.style.removeProperty(name);
        });
      });
      return;
    }
    attach(root.querySelector("md-sidenav.md-sidenav-left"), "folders");
    attach(root.querySelector(".view-list"), "messages");
  }
  function schedule() {
    if (!pending) { pending = true; requestAnimationFrame(refresh); }
  }
  // Use SOGo's existing inline-compose action, rather than a synthetic editor.
  document.addEventListener("click", function (event) {
    var trigger = event.target.closest && event.target.closest('main[ui-view="mailboxes"] md-fab-trigger .md-button');
    if (!trigger) return;
    var dial = trigger.closest("md-fab-speed-dial");
    var inline = dial && dial.querySelector('[ng-click="mailbox.newMessage($event)"]');
    if (!inline) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    inline.click();
  }, true);
  function start() {
    new MutationObserver(schedule).observe(document.body, {childList: true, subtree: true});
    window.addEventListener("resize", schedule);
    schedule();
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start);
  else start();
}());
