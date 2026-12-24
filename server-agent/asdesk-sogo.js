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

/* Contact lookup reuses SOGo's authenticated address-book search and recipient parser. */
(function () {
  "use strict";
  if (typeof window === "undefined" || window.asdigComposeContacts) return;
  function addContact(editor, contact, target) {
    if (!["to", "cc", "bcc"].includes(target)) throw new Error("Choose To, Cc or Bcc.");
    var recipients = editor.message.editable[target];
    if (!Array.isArray(recipients)) throw new Error("Recipient field is unavailable.");
    var recipient = editor.addRecipient(contact, target);
    if (recipient != null && !recipients.some(function (value) { return String(value) === String(recipient); })) recipients.push(recipient);
    if (target === "cc") editor.hideCc = false;
    if (target === "bcc") editor.hideBcc = false;
  }
  window.asdigComposeContacts = {addContact: addContact};
  if (!document.addEventListener) return;
  function context(dialog) {
    if (!window.angular) return null;
    var element = window.angular.element(dialog), scope = element.scope && element.scope();
    var editor = scope && scope.editor;
    if (!editor && element.controller) editor = element.controller();
    if (!editor || typeof editor.contactFilter !== "function" || typeof editor.addRecipient !== "function") return null;
    var injector = element.injector && element.injector();
    return {editor: editor, apply: function (callback) {
      if (scope && scope.$evalAsync) scope.$evalAsync(callback);
      else if (injector) injector.get("$rootScope").$evalAsync(callback);
    }};
  }
  function showPicker(owner, trigger) {
    var native = context(owner);
    if (!native) return;
    var picker = document.createElement("dialog"), sequence = 0, timer;
    picker.className = "asdig-contact-picker";
    picker.setAttribute("aria-labelledby", "asdig-contact-title");
    picker.innerHTML = '<h2 id="asdig-contact-title">Contacts</h2><p>Search your accessible address books by name or email.</p><label>Add recipient to<select data-contact-target><option value="to">To</option><option value="cc">Cc</option><option value="bcc">Bcc</option></select></label><label>Search contacts<input data-contact-search type="search" maxlength="254" autocomplete="off" placeholder="Type at least 2 characters"></label><p data-contact-status role="status">Type a name or email to search.</p><div data-contact-results></div><button data-contact-close type="button">Done</button>';
    var search = picker.querySelector("[data-contact-search]"), target = picker.querySelector("[data-contact-target]"), status = picker.querySelector("[data-contact-status]"), results = picker.querySelector("[data-contact-results]");
    function close() { picker.close(); }
    picker.querySelector("[data-contact-close]").addEventListener("click", close);
    picker.addEventListener("close", function () { sequence++; clearTimeout(timer); picker.remove(); if (trigger.isConnected) trigger.focus(); });
    search.addEventListener("input", function () {
      clearTimeout(timer);
      var query = search.value.trim(), current = ++sequence;
      results.replaceChildren();
      if (query.length < 2) { status.textContent = "Type at least 2 characters."; return; }
      status.textContent = "Searching contacts…";
      timer = setTimeout(function () {
        if (!picker.isConnected || !owner.isConnected) return;
        Promise.resolve().then(function () { return native.editor.contactFilter(query); }).then(function (cards) {
          if (!picker.isConnected || !picker.open || sequence !== current) return;
          status.textContent = cards.length ? "Select a contact to add it to the message." : "No matching contacts. Add or import contacts in Address Book using the address-book icon at the top of SOGo.";
          cards.slice(0, 100).forEach(function (card) {
            var button = document.createElement("button");
            button.type = "button";
            button.className = "asdig-contact-result";
            button.textContent = card.$shortFormat() + (card.containername ? " · " + card.containername : "");
            button.addEventListener("click", function () {
              native.apply(function () {
                if (!owner.isConnected) { close(); return; }
                try { addContact(native.editor, card, target.value); status.textContent = "Contact added to " + target.options[target.selectedIndex].textContent + "."; }
                catch (_) { status.textContent = "Could not add this contact. Try the To field’s autocomplete."; }
              });
            });
            results.appendChild(button);
          });
        }).catch(function () { if (picker.open && sequence === current) status.textContent = "Contact search failed. Try again or use the To field’s autocomplete."; });
      }, 200);
    });
    owner.appendChild(picker);
    picker.showModal();
    search.focus();
  }
  var pending = false;
  function refresh() {
    pending = false;
    document.querySelectorAll("#mailEditor").forEach(function (dialog) {
      var header = dialog.querySelector(".msg-header-content");
      if (!header || header.querySelector(".asdig-compose-contacts") || !context(dialog)) return;
      var button = document.createElement("button");
      button.type = "button";
      button.className = "asdig-compose-contacts";
      button.textContent = "Contacts";
      button.setAttribute("aria-label", "Choose contacts from address books");
      button.addEventListener("click", function () { showPicker(dialog, button); });
      header.insertBefore(button, header.firstChild);
    });
  }
  function schedule() { if (!pending) { pending = true; requestAnimationFrame(refresh); } }
  function start() {
    new MutationObserver(schedule).observe(document.body, {childList: true, subtree: true});
    schedule();
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start);
  else start();
}());

/* Contact creation uses the installed SOGo Card and AddressBook services. */
(function () {
  "use strict";
  if (typeof window === "undefined" || window.asdigAddToContacts) return;
  function recipient(value) {
    if (typeof value === "string") {
      var match = value.trim().match(/^(.*?)\s*<([^<>]+)>$/);
      value = match ? {name: match[1].trim().replace(/^"|"$/g, ""), email: match[2]} : {name: "", email: value.trim()};
    }
    if (!value || typeof value.email !== "string" || !/^[^\s<>@,;]+@[^\s<>@,;]+\.[^\s<>@,;]+$/.test(value.email)) return null;
    return {name: typeof value.name === "string" ? value.name : "", email: value.email};
  }
  function books(service) {
    return (service.$addressbooks || []).concat((service.$subscriptions || []).filter(function (book) {
      return book.acls && book.acls.objectCreator;
    }));
  }
  function matches(cards, email) {
    return cards.some(function (card) {
      var variants = typeof card.explode === "function" ? card.explode() : [card];
      return variants.some(function (variant) { return String(variant.$$email || "").toLowerCase() === email.toLowerCase(); });
    });
  }
  function save(services, person, bookId) {
    if (!books(services.AddressBook).some(function (book) { return book.id === bookId; })) {
      return Promise.reject(new Error("This address book is no longer writable."));
    }
    return Promise.resolve(services.AddressBook.$filterAll(person.email, [], {priority: "gcs"})).then(function (cards) {
      if (matches(cards, person.email)) return false;
      var card = new services.Card({pid: bookId, c_cn: person.name, emails: [{value: person.email}]});
      return card.$id().then(function () { return card.$save(); }).then(function () { return true; });
    });
  }
  window.asdigAddToContacts = {recipient: recipient, books: books, matches: matches, save: save};
  if (!document.addEventListener) return;
  var contactButtons = new WeakMap();
  document.addEventListener("click", function (event) {
    var button = event.target.closest && event.target.closest(".asdig-add-contact");
    var action = button && contactButtons.get(button);
    if (!action) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    show(action.node, button, action.data);
  }, true);
  document.addEventListener("mousedown", function (event) {
    var button = event.target.closest && event.target.closest(".asdig-add-contact");
    if (button && contactButtons.has(button)) event.stopPropagation();
  }, true);
  function chipValue(node, fallback) {
    var chips = node.closest("md-chips");
    if (chips) {
      var element = window.angular.element(chips);
      var model = element.controller && element.controller("ngModel");
      var rows = chips.querySelectorAll && Array.from(chips.querySelectorAll("md-chip"));
      var index = rows ? rows.indexOf(node) : -1;
      if (model && Array.isArray(model.$viewValue) && index >= 0) return model.$viewValue[index];
    }
    return fallback;
  }
  function details(node) {
    if (!window.angular) return null;
    var chips = node.closest("md-chips");
    var model = chips && chips.getAttribute("ng-model");
    if (!["editor.message.editable.to", "editor.message.editable.cc", "editor.message.editable.bcc"].includes(model)) return null;
    var template = node.querySelector("md-chip-template, .md-chip-content, .sg-tile-content") || node;
    var element = window.angular.element(template);
    var scope = element.scope && element.scope();
    var injector = element.injector && element.injector();
    var person = recipient(chipValue(node, scope && scope.$chip || template.textContent.trim()));
    return person && injector ? {person: person, injector: injector} : null;
  }
  function show(node, trigger, supplied) {
    var data = supplied;
    if (!data) return;
    var services = {AddressBook: data.injector.get("AddressBook"), Card: data.injector.get("Card")};
    var picker = document.createElement("dialog");
    picker.className = "asdig-contact-picker";
    picker.setAttribute("aria-label", "Add to Contacts");
    picker.innerHTML = '<h2>New Contact</h2><p data-person></p><label>Display name<input data-contact-name maxlength="254"></label><label>Email<input data-contact-email type="email" required maxlength="254"></label><label>Address book<select data-contact-book></select></label><p data-status role="status">Checking address books and existing contacts…</p><button data-save type="button" disabled>Save Contact</button> <button data-close type="button">Cancel</button>';
    var name = picker.querySelector("[data-contact-name]"), select = picker.querySelector("[data-contact-book]"), status = picker.querySelector("[data-status]"), saveButton = picker.querySelector("[data-save]"), close = picker.querySelector("[data-close]");
    picker.querySelector("[data-person]").textContent = data.person.email;
    name.value = data.person.name;
    var email = picker.querySelector("[data-contact-email]");
    email.value = data.person.email;
    close.addEventListener("click", function () { picker.close(); });
    picker.addEventListener("close", function () { picker.remove(); if (trigger.isConnected) trigger.focus(); });
    var owner = node && node.closest("md-dialog");
    (owner || document.body).appendChild(picker);
    picker.showModal();
    name.focus();
    function nativeCall(callback) {
      return new Promise(function (resolve, reject) {
        data.injector.get("$rootScope").$evalAsync(function () {
          try { resolve(callback()); } catch (error) { reject(error); }
        });
      });
    }
    nativeCall(function () { return services.AddressBook.$findAll([]); }).then(function () {
      if (!picker.open) return null;
      books(services.AddressBook).forEach(function (book) {
        var option = document.createElement("option");
        option.value = book.id;
        option.textContent = book.name;
        select.appendChild(option);
      });
      return nativeCall(function () { return services.AddressBook.$filterAll(data.person.email, [], {priority: "gcs"}); });
    }).then(function (cards) {
      if (!picker.open || !cards) return;
      if (matches(cards, data.person.email)) {
        function findEditableSavedContact(cards) {
          var service = services.AddressBook;
          var editableBooks = service.$addressbooks.concat(service.$subscriptions.filter(function (book) {
            return book.acls && book.acls.objectEditor;
          }));
          var direct = cards.find(function (card) {
            return card.id && matches([card], data.person.email) && editableBooks.some(function (book) {
              return book.id === card.pid;
            });
          });
          if (direct) return Promise.resolve(direct);
          return Promise.all(editableBooks.map(function (book) {
            return nativeCall(function () {
              return book.$filter(data.person.email, {dry: true});
            }).then(function (results) {
              return Promise.all(results.filter(function (result) {
                return cards.some(function (card) {
                  return card.id === result.id && matches([card], data.person.email);
                });
              }).map(function (result) {
                return nativeCall(function () { return result.$reload(); });
              }));
            }).catch(function () { return []; });
          })).then(function (results) {
            return results.flat().find(function (card) { return matches([card], data.person.email); });
          });
        }
        return findEditableSavedContact(cards).then(function (contact) {
          if (!picker.open) return;
        if (contact) {
          picker.querySelector("h2").textContent = "Edit contact";
          picker.setAttribute("aria-label", "Edit contact");
          select.disabled = true;
          saveButton.textContent = "Edit contact";
          name.readOnly = true;
          email.readOnly = true;
          status.textContent = "Loading contact…";
          return nativeCall(function () { return contact.$reload(); }).then(function () {
            if (!picker.open) return;
            var address = (contact.emails || []).find(function (entry) {
              return String(entry.value || "").toLowerCase() === data.person.email.toLowerCase();
            });
            asdeskEditingContact = {card: contact, address: address, viewing: true};
            name.value = contact.c_cn || data.person.name;
            picker.querySelector("h2").textContent = "Contact details";
            picker.setAttribute("aria-label", "Contact details");
            close.textContent = "Close";
            saveButton.disabled = false;
            status.textContent = "";
          });
        }
        picker.querySelector("h2").textContent = "Contact details";
        picker.setAttribute("aria-label", "Contact details");
        name.readOnly = true;
        email.readOnly = true;
        select.disabled = true;
        saveButton.hidden = true;
        close.textContent = "Close";
        status.textContent = "This email address is already saved in your accessible contacts.";
        return;
        });
      }
      if (!select.options.length) { status.textContent = "No writable address book is available."; return; }
      status.textContent = "Choose an address book, then save this contact.";
      saveButton.disabled = false;
    }).catch(function () { if (picker.open) status.textContent = "Could not check your contacts. Close and try again."; });
    var asdeskEditingContact = null;
    var saving = false;
    picker.addEventListener("cancel", function (event) { if (saving) event.preventDefault(); });
    saveButton.addEventListener("click", function () {
      if (saving || saveButton.disabled) return;
      if (asdeskEditingContact && asdeskEditingContact.viewing) {
        asdeskEditingContact.viewing = false;
        name.readOnly = false;
        email.readOnly = !asdeskEditingContact.address;
        picker.querySelector("h2").textContent = "Edit contact";
        picker.setAttribute("aria-label", "Edit contact");
        saveButton.textContent = "Save changes";
        close.textContent = "Cancel";
        name.focus();
        return;
      }
      if (!email.reportValidity() || !recipient({email: email.value.trim()})) return;
      saving = true;
      saveButton.disabled = true;
      close.disabled = true;
      status.textContent = "Saving contact…";
      var person = {email: email.value.trim(), name: name.value.trim()};
      nativeCall(function () {
        if (!asdeskEditingContact) return save(services, person, select.value);
        var card = asdeskEditingContact.card, address = asdeskEditingContact.address;
        var previousName = card.c_cn, previousEmail = address && address.value;
        card.c_cn = person.name;
        if (address) address.value = person.email;
        return card.$save().then(function () { return true; }, function (error) {
          card.c_cn = previousName;
          if (address) address.value = previousEmail;
          throw error;
        });
      }).then(function (created) {
        if (asdeskEditingContact) lookups.delete(data.person.email.toLowerCase());
        var composer = node && node.closest("#mailEditor");
        if (composer) {
          function updateComposerContactChips(person, cards) {
            var key = person.email.toLowerCase();
            lookups.set(key, Promise.resolve(cards));
            composer.querySelectorAll("md-chip .asdig-add-contact").forEach(function (button) {
              var action = contactButtons.get(button);
              if (action && action.data.person.email.toLowerCase() === key) {
                renderSavedRecipient(action.node, button, action.data, cards);
              }
            });
          }
          picker.addEventListener("close", function () {
            if (created) {
              updateComposerContactChips(person, [{$$email: person.email, $$fullname: person.name}]);
            } else {
              nativeCall(function () {
                return services.AddressBook.$filterAll(person.email, [], {priority: "gcs"});
              }).then(function (cards) {
                if (matches(cards, person.email)) updateComposerContactChips(person, cards);
              }).catch(function () {});
            }
          }, {once: true});
        }
        status.textContent = created ? "Contact saved." : "This email address is already in your accessible contacts.";
        saveButton.hidden = true;
        close.textContent = "Close";
        name.readOnly = true;
        email.readOnly = true;
        select.disabled = true;
        lookups.delete(person.email.toLowerCase());
      }).catch(function () {
        status.textContent = "Could not save the contact. Close and retry to check whether it was saved.";
      }).finally(function () { saving = false; close.disabled = false; close.focus(); });
    });
  }
  var pending = false;
  var lookups = new Map();
  function renderSavedRecipient(node, button, data, cards) {
    var key = data.person.email.toLowerCase(), host = button.parentElement;
    if (!button.isConnected || !matches(cards, data.person.email)) return;
    button.innerHTML = '<svg viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="5" r="2.5" fill="currentColor"/><path d="M3 14v-1a5 5 0 0 1 10 0v1Z" fill="currentColor"/></svg>';
    button.title = "View Contact";
    button.setAttribute("aria-label", "View Contact");
    button.classList.add("asdig-contact-saved");
    if (node.closest("#mailEditor")) {
      var savedContact = cards.map(function (card) {
        return typeof card.explode === "function" ? card.explode() : [card];
      }).flat().find(function (card) {
        return String(card.$$email || "").toLowerCase() === key &&
          typeof card.$$fullname === "string" && card.$$fullname.trim() &&
          card.$$fullname.trim().toLowerCase() !== key;
      });
      var labelHost = host.querySelector(".sg-tile-content") || host;
      var addressText = Array.from(labelHost.childNodes).find(function (child) {
        if (child.nodeType !== 3) return false;
        var text = child.textContent.trim().toLowerCase();
        return text === key || text.endsWith("<" + key + ">");
      });
      var displayName = savedContact ? savedContact.$$fullname.trim() : data.person.name;
      var existingLabel = labelHost.querySelector(".asdesk-saved-recipient-name");
      if (existingLabel && displayName) existingLabel.textContent = displayName;
      if (!existingLabel && displayName && addressText) {
        var label = document.createElement("span");
        label.className = "asdesk-saved-recipient-name";
        label.textContent = displayName;
        label.title = data.person.email;
        var originalLabel = document.createElement("span");
        originalLabel.style.setProperty("display", "none", "important");
        labelHost.insertBefore(originalLabel, addressText);
        originalLabel.appendChild(addressText);
        labelHost.insertBefore(label, originalLabel);
      }
    }
  }
  function refresh() {
    pending = false;
    document.querySelectorAll("#mailEditor md-chips md-chip").forEach(function (node) {
      var host = node.querySelector(".sg-tile-content, md-chip-template, .md-chip-content") || node;
      var info = details(node);
      if (!info || host.querySelector(".asdig-add-contact")) return;
      var button = document.createElement("button");
      button.type = "button";
      button.className = "asdig-add-contact";
      button.textContent = "+";
      button.title = "Add to Contacts";
      button.setAttribute("aria-label", "Add to Contacts");
      contactButtons.set(button, {node: node, data: info});
      host.appendChild(button);
      var data = info, key = data.person.email.toLowerCase();
      if (!lookups.has(key)) {
        var lookup = new Promise(function (resolve, reject) {
          data.injector.get("$rootScope").$evalAsync(function () {
            try { resolve(data.injector.get("AddressBook").$filterAll(data.person.email, [], {priority: "gcs"})); }
            catch (error) { reject(error); }
          });
        });
        lookups.set(key, lookup);
        lookup.catch(function () { lookups.delete(key); });
      }
      lookups.get(key).then(function (cards) {
        renderSavedRecipient(node, button, data, cards);
      }).catch(function () {});
    });
  }
  function schedule() { if (!pending) { pending = true; requestAnimationFrame(refresh); } }
  function start() {
    new MutationObserver(schedule).observe(document.body, {childList: true, subtree: true});
    schedule();
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", start);
  else start();
}());
