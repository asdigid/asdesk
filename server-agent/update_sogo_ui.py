#!/usr/bin/env python3
"""Load a separate SOGo interface stylesheet through its native JavaScript hook."""
import hashlib
from contextlib import nullcontext
import importlib.util
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import sys
import time
from urllib.parse import urlsplit


def configure(source):
    if not source.rstrip().endswith('}'):
        raise ValueError('Unexpected SOGo configuration format.')
    pattern = r'(?m)^\s*SOGoUIAdditionalJSFiles\s*=\s*\(([^)]*)\)\s*;'
    matches = list(re.finditer(pattern, source))
    definitions = re.findall(r'(?m)^\s*SOGoUIAdditionalJSFiles\s*=', source)
    if len(matches) > 1 or len(definitions) != len(matches):
        raise ValueError('Ambiguous SOGo custom-script settings require review.')
    if matches:
        match = matches[0]
        values = match.group(1).strip()
        if 'js/asdig-interface.js' in values:
            return source
        replacement = '  SOGoUIAdditionalJSFiles = (' + (values + ', ' if values else '') + '"js/asdig-interface.js");'
        return source[:match.start()] + replacement + source[match.end():]
    position = source.rfind('}')
    return source[:position] + '  SOGoUIAdditionalJSFiles = ("js/asdig-interface.js");\n' + source[position:]


def loader(revision):
    if not re.fullmatch(r'[a-f0-9]{12}', revision):
        raise ValueError('Invalid stylesheet revision.')
    return '''(function () {
  "use strict";
  if (document.getElementById("asdig-sogo-ui")) return;
  var script = document.currentScript;
  if (!script || !script.src) return;
  var link = document.createElement("link");
  link.id = "asdig-sogo-ui";
  link.rel = "stylesheet";
  link.href = new URL("../css/asdig-interface.css?v=REVISION", script.src).href;
  document.head.appendChild(link);
}());
'''.replace('REVISION', revision) + '\n' + Path(__file__).with_name('asdesk-sogo.js').read_text()


def verification_curl(host):
    return ['/usr/bin/curl', '--fail', '--silent', '--show-error', '--noproxy', '*',
            '--location', '--max-redirs', '3', '--proto', '=https', '--proto-redir', '=https',
            '--resolve', host + ':443:127.0.0.1', '--max-time', '15',
            '--retry', '3', '--retry-all-errors', '--retry-delay', '1']


def configure_proxy(source, revision):
    if not re.fullmatch(r'[a-f0-9]{12}', revision):
        raise ValueError('Invalid stylesheet revision.')
    start = '        # ASDIG interface login stylesheet begin\n'
    end = '        # ASDIG interface login stylesheet end\n'
    if source.count(start) != source.count(end) or source.count(start) > 1:
        raise ValueError('Ambiguous existing stylesheet proxy configuration.')
    source = re.sub(re.escape(start) + r'.*?' + re.escape(end), '', source, flags=re.S)
    anchor = '    location ^~ /SOGo/ {\n'
    if source.count(anchor) != 1:
        raise ValueError('Custom SOGo proxy configuration requires review.')

    if re.search(r'\bsub_filter\b', source):
        # ASDIG Space proxies already inject a stylesheet alongside title and favicon
        # branding. Update only that link on the existing closing-head filters.
        link = r'<link(?: id="asdig-sogo-ui")? rel="stylesheet" href="/SOGo\.woa/WebServerResources/css/asdig-interface\.css(?:\?v=[a-f0-9]{12})?">'
        pattern = re.compile(r"(?m)^(\s*sub_filter\s+'</head>'\s+')" + link)
        block = source.split(anchor, 1)[1].split('\n    }', 1)[0]
        if len(pattern.findall(block)) != 1:
            raise ValueError('Custom SOGo proxy configuration requires review.')
        replacement = '<link id="asdig-sogo-ui" rel="stylesheet" href="/SOGo.woa/WebServerResources/css/asdig-interface.css?v=' + revision + '">'
        return pattern.sub(lambda match: match[1] + replacement, source)

    hook = (start + '        proxy_set_header Accept-Encoding "";\n'
            '        sub_filter_once on;\n'
            '        sub_filter \'</head>\' \'<link id="asdig-sogo-ui" rel="stylesheet" href="/SOGo.woa/WebServerResources/css/asdig-interface.css?v='
            + revision + '"></head>\';\n' + end)
    return source.replace(anchor, anchor + hook)


def main(*, queue_locked=False):
    if os.geteuid() != 0 or (not queue_locked and sys.argv[1:]):
        raise ValueError('Run as root with no arguments.')
    stage = Path(__file__).absolute().parent
    agent_path = Path('/usr/local/libexec/asdesk-agent/agent.py')
    for path in (Path(__file__).absolute(), agent_path):
        for part in (path, *path.parents):
            info = part.lstat()
            if part.is_symlink() or info.st_uid != 0 or info.st_mode & 0o022:
                raise ValueError('Untrusted updater path.')
    spec = importlib.util.spec_from_file_location('asdig_sogo_ui_agent', agent_path)
    agent = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = agent
    spec.loader.exec_module(agent)
    with (nullcontext(True) if queue_locked else agent.queue_lock('SOGo interface update', foreground=True, timeout=60)) as acquired:
        if not acquired:
            raise ValueError('Another server operation is busy.')
        marker = Path('/etc/asdesk-mail/sogo-ready.json')
        agent.root_owned(marker, True)
        parsed = urlsplit(json.loads(marker.read_text())['url'])
        host = parsed.hostname or ''
        if parsed.scheme != 'https' or parsed.netloc != host or not re.fullmatch(r'[a-z0-9.-]+', host):
            raise ValueError('Unexpected installed SOGo address.')
        config = Path('/etc/sogo/sogo.conf')
        agent.trusted_chain(config)
        stylesheets = [stage / name for name in ('asdesk-sogo.css', 'asdesk-sogo-mailbox.css')]
        for stylesheet in stylesheets:
            agent.trusted_chain(stylesheet)
        stylesheet = '\n'.join(path.read_text().rstrip() for path in stylesheets) + '\n'
        agent.trusted_chain(stage / 'asdesk-sogo.js')
        resources = Path('/usr/lib64/GNUstep/SOGo/WebServerResources')
        css = resources / 'css/asdig-interface.css'
        js = resources / 'js/asdig-interface.js'
        for path in (css.parent, js.parent):
            agent.trusted_chain(path)
        old_config = config.read_text()
        configured = configure(old_config)
        revision = hashlib.sha256(stylesheet.encode()).hexdigest()[:12]
        changes = {css: stylesheet, js: loader(revision), config: configured}
        proxy = Path('/etc/nginx/conf.d/asdesk-sogo.conf')
        agent.trusted_chain(proxy)
        changes[proxy] = configure_proxy(proxy.read_text(), revision)
        before = {}
        backup = agent.STATE / ('sogo-ui-before-' + time.strftime('%Y%m%d-%H%M%S') + '-' + secrets.token_hex(4))
        backup.mkdir(mode=0o700)
        print('Private backup: ' + str(backup), flush=True)
        for path in changes:
            if path.exists():
                agent.trusted_chain(path)
                info = path.stat()
                before[path] = (path.read_text(), info.st_mode & 0o777, info.st_gid)
                agent.create_file(backup / (path.parent.name + '-' + path.name), path.read_text(), 0o600)
            elif path.is_symlink():
                raise ValueError('Unexpected interface asset symlink.')
        def publish(path, content, mode, gid=0):
            temporary = path.with_name('.' + path.name + '-' + secrets.token_hex(8))
            try:
                agent.create_file(temporary, content, mode)
                os.chmod(temporary, mode)
                os.chown(temporary, 0, gid)
                os.replace(temporary, path)
            finally:
                temporary.unlink(missing_ok=True)
        def run(command):
            result = subprocess.run(command, text=True, capture_output=True, timeout=90)
            with (backup / 'commands.log').open('a') as log:
                log.write(result.stdout + result.stderr)
            if result.returncode:
                raise ValueError('Command failed; inspect private commands.log in ' + str(backup))
            return result.stdout.strip()
        try:
            for path, content in changes.items():
                publish(path, content, before[path][1] if path in before else 0o644,
                        before[path][2] if path in before else 0)
            run(['/usr/sbin/nginx', '-t'])
            run(['/usr/bin/systemctl', 'reload', 'nginx'])
            run(['/usr/bin/systemctl', 'restart', 'sogod'])
            curl = verification_curl(host)
            page = run(curl + ['https://' + host + '/SOGo/'])
            if 'sogo' not in page.lower():
                raise ValueError('HTTPS did not return the SOGo login page.')
            if 'id="asdig-sogo-ui"' not in page:
                raise ValueError('Public login response did not include the interface stylesheet.')
            # Domain custom scripts use activeUser.domainDefaults. A public login
            # response cannot prove that the authenticated interface loads them.
            published_js = run(curl + ['https://' + host + '/SOGo.woa/WebServerResources/js/asdig-interface.js'])
            if published_js.strip() != loader(revision).strip():
                raise ValueError('SOGo interface loader asset could not be verified.')
            published = run(curl + ['https://' + host + '/SOGo.woa/WebServerResources/css/asdig-interface.css'])
            if published.strip() != stylesheet.strip():
                raise ValueError('SOGo interface stylesheet could not be verified.')
        except Exception:
            for path in changes:
                if path in before:
                    publish(path, *before[path])
                else:
                    path.unlink(missing_ok=True)
            subprocess.run(['/usr/bin/systemctl', 'restart', 'sogod'], capture_output=True)
            subprocess.run(['/usr/bin/systemctl', 'reload', 'nginx'], capture_output=True)
            raise
        print('SOGo configuration applied; HTTPS loader and stylesheet assets verified. Sign out and back in, then hard-refresh. Authenticated visual loading still requires browser verification.', flush=True)


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        raise SystemExit('STOP: ' + str(error)) from None
