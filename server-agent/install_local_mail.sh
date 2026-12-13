#!/usr/bin/env bash
set -Eeuo pipefail
[[ $# == 1 && $1 == --apply && $EUID == 0 ]] ||
    { echo "Run as root: bash $0 --apply" >&2; exit 1; }

if ! rpm -q postfix >/dev/null 2>&1; then
    if [[ -e /usr/sbin/sendmail || -L /usr/sbin/sendmail || -e /etc/postfix/main.cf ]]; then
        echo 'An existing mail configuration requires review.' >&2
        exit 1
    fi
    dnf -y install postfix
    postconf -e 'inet_interfaces = loopback-only'
fi

postfix check
systemctl enable --now postfix.service
systemctl is-active --quiet postfix.service
test -x /usr/sbin/sendmail
printf 'Local Postfix is ready. Select Sendmail in ASDesk Outbound Mail, save a sender, and send a test.\n'
