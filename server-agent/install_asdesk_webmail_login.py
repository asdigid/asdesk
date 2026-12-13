#!/usr/bin/python3
"""Publish ASDesk themes through the installed webmail CSS hooks."""
import base64
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import tempfile

TARGETS = (
    Path('/usr/lib64/GNUstep/SOGo/WebServerResources/css/asdig-interface.css'),
    Path('/opt/asdesk/webmail-lite/modules/AsdeskInterface/asdig-interface.css'),
)
START = '/* BEGIN ASDesk webmail login */'
END = '/* END ASDesk webmail login */'
MAILBOX_START = '/* BEGIN ASDesk SOGo mailbox */'
MAILBOX_END = '/* END ASDesk SOGo mailbox */'
WEBMAIL_MAILBOX_START = '/* BEGIN ASDesk WebMail Lite mailbox */'
WEBMAIL_MAILBOX_END = '/* END ASDesk WebMail Lite mailbox */'
SOGO_COMPOSER = Path('/usr/lib64/GNUstep/SOGo/Templates/MailerUI/UIxMailEditor.wox')
SOGO_INTERFACE_SCRIPT = Path('/usr/lib64/GNUstep/SOGo/WebServerResources/js/asdig-interface.js')


def trusted(path):
    for part in (path, *path.parents):
        info = part.lstat()
        if info.st_uid != 0 or info.st_mode & 0o022 or part.is_symlink():
            raise ValueError(f'Expected a root-controlled path: {part}')
    if not stat.S_ISREG(path.stat().st_mode):
        raise ValueError(f'Expected a regular file: {path}')


def build_theme(stage):
    sources = {
        'background': ('image/webp', 'asdesk-login-background.webp'),
        'logo': ('image/svg+xml', 'asdesk-logo-color.svg'),
    }
    rules = [':root {']
    for name, (mime, filename) in sources.items():
        asset = base64.b64encode((stage / filename).read_bytes()).decode('ascii')
        rules.append(f'    --asdesk-webmail-{name}: url("data:{mime};base64,{asset}");')
    rules.append('}')
    return '\n'.join([START, *rules, (stage / 'asdesk-webmail-login.css').read_text().strip(), END])


def merge_theme(original, theme, start=START, end=END):
    if not original.count(start) == original.count(end) <= 1:
        raise ValueError('Unexpected existing theme stylesheet markers')
    if start in original:
        existing = re.search(re.escape(start) + r'.*?' + re.escape(end), original, re.S)
        if not existing:
            raise ValueError('Login stylesheet markers are out of order')
        return original[:existing.start()] + theme + original[existing.end():]
    return original.rstrip() + '\n\n' + theme + '\n'


def move_composer_actions(template):
    footer = '<div class="msg-header-buttons asdesk-compose-actions">'
    if footer in template:
        return template

    def replace_once(source, old, new):
        if source.count(old) != 1:
            raise ValueError('Unexpected SOGo composer template structure')
        return source.replace(old, new, 1)

    buttons = {}
    for action, label in (('send', 'Send'), ('save', 'Save Draft')):
        command = f'ng-click="editor.{action}()"'
        matches = re.findall(r'(?m)^          <md-button\b[^>]*' + re.escape(command)
                             + r'[^>]*>[^<]*<md-icon>[^<]+</md-icon>\s*</md-button>\n', template)
        if len(matches) != 1:
            raise ValueError(f'Expected one SOGo composer {action} button')
        button = matches[0]
        template = replace_once(template, button, '')
        buttons[action] = button.replace('class="sg-icon-button"', f'type="button" class="asdesk-compose-{action}"')
        buttons[action] = buttons[action].replace('</md-icon>', f'</md-icon>\n            <var:string label:value="{label}"/>')

    template = replace_once(template,
                            'class="sg-mail-editor-attachments"\n                         layout="row" layout-align="space-between start"',
                            'class="sg-mail-editor-attachments" layout="column"')
    template = replace_once(template, '<div class="msg-header-buttons">\n          <label class="md-button md-icon-button" for="fileInput">',
                            footer + '\n' + buttons['send']
                            + '          <label class="md-button asdesk-compose-attach" for="fileInput">')
    template = replace_once(template, '<!-- <span><var:string label:value="Attach"/></span> -->',
                            '<var:string label:value="Attach file"/>')
    return replace_once(template, '          <!-- multiple="multiple" -->\n',
                        '          <!-- multiple="multiple" -->\n' + buttons['save'])


def move_composer_receipt(template):
    checkbox = '<md-checkbox class="asdesk-compose-receipt" ng-model="editor.message.editable.receipt">'
    if checkbox in template:
        return template

    receipt_item = (
        r'(?m)^                <md-menu-item>\s*'
        r'<sg-checkmark ng-model="editor\.message\.editable\.receipt">\s*'
        r'(<var:string label:value="Return Receipt"/>)\s*'
        r'</sg-checkmark>\s*</md-menu-item>\n'
    )
    matches = list(re.finditer(receipt_item, template))
    save_button = '          <md-button type="button" class="asdesk-compose-save"'
    if len(matches) != 1 or template.count(save_button) != 1:
        raise ValueError('Unexpected SOGo composer Return Receipt structure')

    receipt = matches[0]
    template = template[:receipt.start()] + template[receipt.end():]
    control = f'          {checkbox}\n            {receipt[1]}\n          </md-checkbox>\n'
    return template.replace(save_button, control + save_button, 1)


def move_composer_priority(template):
    footer_menu = '<md-menu class="asdesk-compose-priority">'
    if footer_menu in template:
        return template

    priority_items = (
        r'(?m)^                <md-menu-item>\s*'
        r'<md-button class="md-primary" ng-disabled="true">'
        r'(<var:string label:value="Priority"/>)</md-button>\s*</md-menu-item>\n'
        r'((?:                <md-menu-item>\s*'
        r'<md-button ng-click="(?:::)?editor\.message\.editable\.priority = [1-5]">'
        r'(?:(?!</md-button>).)*</md-button>\s*</md-menu-item>\n){5})'
    )
    matches = list(re.finditer(priority_items, template, re.S))
    save_button = '          <md-button type="button" class="asdesk-compose-save"'
    if len(matches) != 1 or template.count(save_button) != 1:
        raise ValueError('Unexpected SOGo composer Priority structure')

    priority = matches[0]
    template = template[:priority.start()] + template[priority.end():]
    security_menu = '            <md-menu>\n              <md-button label:aria-label="More mail options"'
    if template.count(security_menu) != 1:
        raise ValueError('Expected the SOGo composer More mail options menu')
    template = template.replace(security_menu, security_menu.replace(
        '<md-menu>', '<md-menu ng-if="::editor.account.$hasCertificate()">', 1), 1)
    control = (
        f'          {footer_menu}\n'
        '            <md-button type="button" ng-click="$mdMenu.open($event)">\n'
        f'              {priority[1]}\n'
        '              <md-icon>expand_more</md-icon>\n'
        '            </md-button>\n'
        f'            <md-menu-content width="3">\n{priority[2]}'
        '            </md-menu-content>\n'
        '          </md-menu>\n'
    )
    return template.replace(save_button, control + save_button, 1)


def move_composer_recipient_buttons(template):
    controls = '<div class="asdesk-recipient-buttons">'
    if controls in template:
        return template

    buttons = re.search(
        r'(?m)^            <md-button [^>]*ng-click="editor\.hideCc = false"[^>]*>Cc</md-button>\n'
        r'            <md-button [^>]*ng-click="editor\.hideBcc = false"[^>]*>Bcc</md-button>\n',
        template,
    )
    to_row_end = '              </md-chips>\n            </div>\n\n            <!-- cc -->'
    if not buttons or template.count(to_row_end) != 1:
        raise ValueError('Unexpected SOGo composer recipient rows')

    template = template[:buttons.start()] + template[buttons.end():]
    insert = '              ' + controls + '\n' + buttons[0] + '              </div>\n'
    return template.replace(to_row_end, to_row_end.replace(
        '            </div>', insert + '            </div>', 1), 1)


def move_composer_close(template):
    footer_button = 'class="asdesk-compose-close"'
    if footer_button in template:
        return template
    old_button = ('          <md-button class="sg-icon-button" ng-click="editor.cancel()">\n'
                  '            <md-icon>close</md-icon>\n'
                  '          </md-button>\n')
    save_label = '            <var:string label:value="Save Draft"/>\n          </md-button>\n'
    if template.count(old_button) != 1 or template.count(save_label) != 1:
        raise ValueError('Unexpected SOGo composer Close or Save Draft control')
    new_button = ('          <md-button type="button" class="asdesk-compose-close" ng-click="editor.cancel()">\n'
                  '            <var:string label:value="Close"/>\n'
                  '          </md-button>\n')
    return template.replace(old_button, '', 1).replace(save_label, save_label + new_button, 1)


def show_saved_recipient_names(script):
    marker = 'button.classList.add("asdig-contact-saved");'
    if 'label.className = "asdesk-saved-recipient-name";' in script:
        return script
    if script.count(marker) != 1:
        raise ValueError('Expected the SOGo saved contact lookup callback')
    label_update = """
        if (node.closest("#mailEditor")) {
          var savedContact = cards.map(function (card) {
            return typeof card.explode === "function" ? card.explode() : [card];
          }).flat().find(function (card) {
            return String(card.$$email || "").toLowerCase() === key &&
              typeof card.$$fullname === "string" && card.$$fullname.trim() &&
              card.$$fullname.trim().toLowerCase() !== key;
          });
          var addressText = Array.from(host.childNodes).find(function (child) {
            if (child.nodeType !== 3) return false;
            var text = child.textContent.trim().toLowerCase();
            return text === key || text.endsWith("<" + key + ">");
          });
          if (savedContact && addressText) {
            var label = document.createElement("span");
            label.className = "asdesk-saved-recipient-name";
            label.textContent = savedContact.$$fullname.trim();
            label.title = data.person.email;
            var originalLabel = document.createElement("span");
            originalLabel.hidden = true;
            host.insertBefore(originalLabel, addressText);
            originalLabel.appendChild(addressText);
            host.insertBefore(label, originalLabel);
          }
        }"""
    return script.replace(marker, marker + label_update, 1)


def enable_composer_contact_edits(script):
    if 'var asdeskEditingContact = null;' in script:
        return script

    def replace(original, updated):
        nonlocal script
        if script.count(original) != 1:
            raise ValueError('Unexpected SOGo contact dialog script')
        script = script.replace(original, updated, 1)

    replace('if (!host || host.querySelector(".asdig-add-contact") || !info || info.own) return;',
            'if (!host || host.querySelector(".asdig-add-contact") || !info || (info.own && !node.closest("#mailEditor"))) return;')
    replace('    var saving = false;',
            '    var asdeskEditingContact = null;\n    var saving = false;')
    replace('          if (savedContact && addressText) {',
            '          var displayName = savedContact ? savedContact.$$fullname.trim() : data.person.name;\n'
            '          if (displayName && addressText) {')
    replace('            label.textContent = savedContact.$$fullname.trim();',
            '            label.textContent = displayName;')
    replace('            originalLabel.hidden = true;',
            '            originalLabel.style.setProperty("display", "none", "important");')
    replace('        picker.querySelector("h2").textContent = "Contact details";', """
        var contact = cards.find(function (card) {
          return card.id && typeof card.$reload === "function" && matches([card], data.person.email) &&
            services.AddressBook.$addressbooks.concat(services.AddressBook.$subscriptions).some(function (book) {
              return book.id === card.pid && book.acls && book.acls.objectEditor;
            });
        });
        if (contact) {
          picker.querySelector("h2").textContent = "Edit contact";
          picker.setAttribute("aria-label", "Edit contact");
          select.disabled = true;
          saveButton.textContent = "Save changes";
          name.readOnly = true;
          email.readOnly = true;
          status.textContent = "Loading contact…";
          return nativeCall(function () { return contact.$reload(); }).then(function () {
            if (!picker.open) return;
            var address = (contact.emails || []).find(function (entry) {
              return String(entry.value || "").toLowerCase() === data.person.email.toLowerCase();
            });
            asdeskEditingContact = {card: contact, address: address};
            name.value = contact.c_cn || data.person.name;
            name.readOnly = false;
            email.readOnly = !address;
            saveButton.disabled = false;
            status.textContent = "";
          });
        }
        picker.querySelector("h2").textContent = "Contact details";""".lstrip('\n'))
    replace('      nativeCall(function () { return save(services, person, select.value); }).then(function (created) {', """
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
        if (asdeskEditingContact) lookups.delete(data.person.email.toLowerCase());""".lstrip('\n'))
    return script


def fix_saved_contact_rendering(script):
    if 'function renderSavedRecipient(' in script:
        return script
    replacements = (
        (
            'var addressText = Array.from(host.childNodes).find(function (child) {',
            'var labelHost = host.querySelector(".sg-tile-content") || host;\n'
            '          var addressText = Array.from(labelHost.childNodes).find(function (child) {',
        ),
        ('host.insertBefore(originalLabel, addressText);', 'labelHost.insertBefore(originalLabel, addressText);'),
        ('host.insertBefore(label, originalLabel);', 'labelHost.insertBefore(label, originalLabel);'),
        (
            'services.AddressBook.$addressbooks.concat(services.AddressBook.$subscriptions).some(function (book) {\n'
            '              return book.id === card.pid && book.acls && book.acls.objectEditor;\n'
            '            });',
            '(services.AddressBook.$addressbooks.some(function (book) {\n'
            '              return book.id === card.pid;\n'
            '            }) || services.AddressBook.$subscriptions.some(function (book) {\n'
            '              return book.id === card.pid && book.acls && book.acls.objectEditor;\n'
            '            }));',
        ),
    )
    for old, new in replacements:
        if old.startswith('services.AddressBook.$addressbooks.concat') and 'function findEditableSavedContact(cards)' in script:
            continue
        if new in script:
            continue
        if script.count(old) != 1:
            raise ValueError('Unexpected SOGo saved contact script')
        script = script.replace(old, new, 1)
    return script


def resolve_editable_contact(script):
    marker = 'function findEditableSavedContact(cards)'
    if marker in script:
        return script
    start = script.index('        var contact = cards.find(function (card) {')
    end = script.index('        if (contact) {', start)
    lookup = """        function findEditableSavedContact(cards) {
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
"""
    script = script[:start] + lookup + script[end:]
    end_block = '        status.textContent = "This email address is already saved in your accessible contacts.";\n        return;'
    if script.count(end_block) != 1:
        raise ValueError('Unexpected SOGo contact details fallback')
    script = script.replace(end_block, end_block + '\n        });', 1)
    script = script.replace('          saveButton.textContent = "Save changes";',
                            '          saveButton.textContent = "Edit contact";', 1)
    script = script.replace(
        '            asdeskEditingContact = {card: contact, address: address};\n'
        '            name.value = contact.c_cn || data.person.name;\n'
        '            name.readOnly = false;\n'
        '            email.readOnly = !address;',
        '            asdeskEditingContact = {card: contact, address: address, viewing: true};\n'
        '            name.value = contact.c_cn || data.person.name;\n'
        '            picker.querySelector("h2").textContent = "Contact details";\n'
        '            picker.setAttribute("aria-label", "Contact details");\n'
        '            close.textContent = "Close";', 1)
    script = script.replace(
        '      if (saving || saveButton.disabled) return;',
        """      if (saving || saveButton.disabled) return;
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
      }""", 1)
    return script


def refresh_saved_recipient_chip(script):
    if 'function renderSavedRecipient(' in script:
        return script

    callback = '      lookups.get(key).then(function (cards) {\n'
    start = script.index(callback)
    end = script.index('      }).catch(function () {});', start) + len('      }).catch(function () {});')
    body = script[start + len(callback):script.index('      }).catch(function () {});', start)]
    body = body.replace(
        '          if (displayName && addressText) {',
        '          var existingLabel = labelHost.querySelector(".asdesk-saved-recipient-name");\n'
        '          if (existingLabel && displayName) existingLabel.textContent = displayName;\n'
        '          if (!existingLabel && displayName && addressText) {', 1)
    helper = ('  function renderSavedRecipient(node, button, data, cards) {\n'
              '    var key = data.person.email.toLowerCase(), host = button.parentElement;\n'
              + '\n'.join(line[4:] for line in body.splitlines()) + '\n  }\n')
    script = (script[:start] + callback
              + '        renderSavedRecipient(node, button, data, cards);\n'
              + '      }).catch(function () {});' + script[end:])
    anchor = '  var lookups = new Map();\n'
    if script.count(anchor) != 1:
        raise ValueError('Expected the SOGo recipient lookup cache')
    script = script.replace(anchor, anchor + helper, 1)
    saved = '        status.textContent = created ? "Contact saved."'
    if script.count(saved) != 1:
        raise ValueError('Expected the SOGo contact save confirmation')
    return script.replace(saved, """        if (created && node && node.closest("#mailEditor") &&
            trigger.isConnected && person.email.toLowerCase() === data.person.email.toLowerCase()) {
          renderSavedRecipient(node, trigger, data, [{$$email: person.email, $$fullname: person.name}]);
        }
""" + saved, 1)


def refresh_contact_chips_on_close(script):
    marker = 'function updateComposerContactChips(person, cards)'
    if marker in script:
        return script
    old = """        if (created && node && node.closest("#mailEditor") &&
            trigger.isConnected && person.email.toLowerCase() === data.person.email.toLowerCase()) {
          renderSavedRecipient(node, trigger, data, [{$$email: person.email, $$fullname: person.name}]);
        }"""
    if script.count(old) != 1:
        raise ValueError('Expected the SOGo contact save chip refresh')
    return script.replace(old, """        var composer = node && node.closest("#mailEditor");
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
        }""", 1)


def publish(path, contents, metadata_source):
    descriptor, filename = tempfile.mkstemp(prefix='.asdesk-theme-', dir=path.parent)
    temporary = Path(filename)
    try:
        with os.fdopen(descriptor, 'wb') as output:
            output.write(contents)
            output.flush()
            os.fsync(output.fileno())
        subprocess.run(['/usr/bin/cp', '--attributes-only', '--preserve=all', '--',
                        str(metadata_source), str(temporary)], check=True)
        # The previous stylesheet timestamp can cause stale HTTP revalidation.
        os.utime(temporary, None)
        os.replace(temporary, path)
    finally:
        temporary.unlink(missing_ok=True)


def main():
    if os.geteuid() != 0:
        raise ValueError('Run the reviewed copy from a root-controlled directory as root')
    os.umask(0o077)
    script = Path(__file__).absolute()
    stage = script.parent
    modes = {
        ('--mailbox',): ('SOGo', 'asdesk-sogo-mailbox.css', TARGETS[:1], MAILBOX_START, MAILBOX_END),
        ('--webmail-mailbox',): ('WebMail Lite', 'asdesk-webmail-lite-mailbox.css', TARGETS[1:],
                                 WEBMAIL_MAILBOX_START, WEBMAIL_MAILBOX_END),
    }
    arguments = tuple(sys.argv[1:])
    if arguments and arguments not in modes:
        raise ValueError('Usage: install_asdesk_webmail_login.py [--mailbox | --webmail-mailbox]')
    mailbox = modes.get(arguments)
    if mailbox:
        name, filename, targets, start, end = mailbox
        source = stage / filename
        for path in (script, source, *targets):
            trusted(path)
        theme = '\n'.join((start, source.read_text().strip(), end))
    else:
        targets = TARGETS
        for path in (script, stage / 'asdesk-webmail-login.css', stage / 'asdesk-login-background.webp',
                     stage / 'asdesk-logo-color.svg', *targets):
            trusted(path)
        theme = build_theme(stage)
        start, end = START, END

    changes = {}
    for target in targets:
        original = target.read_text()
        updated = merge_theme(original, theme, start, end)
        if updated != original:
            changes[target] = updated.encode()
    if arguments == ('--mailbox',):
        trusted(SOGO_COMPOSER)
        original = SOGO_COMPOSER.read_text()
        updated = move_composer_receipt(move_composer_actions(original))
        updated = move_composer_priority(updated)
        updated = move_composer_recipient_buttons(updated)
        updated = move_composer_close(updated)
        if updated != original:
            changes[SOGO_COMPOSER] = updated.encode()
        trusted(SOGO_INTERFACE_SCRIPT)
        original = SOGO_INTERFACE_SCRIPT.read_text()
        updated = show_saved_recipient_names(original)
        updated = enable_composer_contact_edits(updated)
        updated = fix_saved_contact_rendering(updated)
        updated = resolve_editable_contact(updated)
        updated = refresh_saved_recipient_chip(updated)
        updated = refresh_contact_chips_on_close(updated)
        if updated != original:
            changes[SOGO_INTERFACE_SCRIPT] = updated.encode()
    if not changes:
        print('The requested webmail theme is already installed.')
        return

    backup = Path(tempfile.mkdtemp(prefix='asdesk-webmail-theme-', dir='/root'))
    saved = {}
    for index, target in enumerate(changes):
        copy = backup / f'{index}-{target.name}'
        subprocess.run(['/usr/bin/cp', '--preserve=all', '--', str(target), str(copy)], check=True)
        saved[target] = copy
        print(f'{target} -> {copy}', flush=True)

    published = []
    try:
        for target, updated in changes.items():
            if target.read_bytes() != saved[target].read_bytes():
                raise ValueError(f'Stylesheet changed after backup: {target}')
            publish(target, updated, saved[target])
            published.append(target)
    except Exception:
        for target in reversed(published):
            publish(target, saved[target].read_bytes(), saved[target])
        raise
    if mailbox:
        print(f'{name} mailbox styles installed. Refresh the mailbox.')
    else:
        print('SOGo and WebMail Lite login styles installed. Refresh both sign-in pages.')


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, subprocess.SubprocessError) as error:
        raise SystemExit(f'STOP: {error}') from None
