#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
[[ $EUID == 0 ]] || { echo 'Run as root.'; exit 1; }
mail_hostname=
mail_ip=
mail_email=
apply=0
while [[ $# -gt 0 ]]; do
 case "$1" in
  --apply) apply=1; shift ;;
  --hostname) [[ $# -ge 2 ]] || exit 1; mail_hostname=$2; shift 2 ;;
  --server-ip) [[ $# -ge 2 ]] || exit 1; mail_ip=$2; shift 2 ;;
  --email) [[ $# -ge 2 ]] || exit 1; mail_email=$2; shift 2 ;;
  *) echo 'Usage: bash asdig-mail-foundation.sh --apply --hostname HOST --server-ip IPV4 --email EMAIL'; exit 1 ;;
 esac
done
[[ $apply == 1 && -n $mail_hostname && -n $mail_ip && -n $mail_email ]] || { echo 'Supply --apply --hostname --server-ip --email.'; exit 1; }
stage=$(mktemp -d /root/asdig-mail-foundation-work.XXXXXXXX)
backup=
owned=0
stock_saved=0
success=0
masks=()
paused_timers=()
cleanup() {
 for name in "${masks[@]}"; do systemctl unmask "$name" || true; done
 for timer in "${paused_timers[@]}"; do systemctl start "$timer" || true; done
 rm -rf -- "$stage"
}
trap cleanup EXIT
rollback() {
 trap - ERR
 if [[ $owned == 0 ]]; then echo 'STOP: Preflight stopped before changing mail services.' >&2; return; fi
 if [[ $owned == 1 ]]; then
  systemctl stop postfix dovecot rspamd asdig-mail-redis 2>/dev/null || true
  systemctl disable postfix dovecot rspamd asdig-mail-redis 2>/dev/null || true
  python3 -I "$stage/mail_setup.py" undo-firewall "$stage" || true
  cleaned=0
  if python3 -I "$stage/mail_setup.py" cleanup-sql "$stage"; then cleaned=1; fi
  if [[ -n $backup ]]; then
   [[ ! -f $stage/resources.json ]] || cp -a "$stage/resources.json" "$backup/resources.json"
   [[ ! -f $stage/options.json ]] || cp -a "$stage/options.json" "$backup/options.json"
  fi
  if [[ $stock_saved == 1 ]]; then
   # Remove only named files created by this installer, then restore package configuration.
   rm -f /etc/rspamd/override.d/worker-{proxy,normal,controller}.inc
   rm -f /etc/rspamd/local.d/{redis,actions,spf,dkim,dmarc,dkim_signing}.conf
   tar -xzf "$backup/package-configs.tar.gz" -C /etc
  fi
  rm -f /etc/systemd/system/asdig-mail-redis.service
  rm -f /etc/systemd/system/{postfix,rspamd}.service.d/asdig-mail.conf
  rm -f /etc/tmpfiles.d/asdig-mail.conf /etc/letsencrypt/renewal-hooks/deploy/asdig-mail-reload
  rm -f /usr/local/sbin/asdig-mail-health
  rm -rf /usr/local/libexec/asdig-mail
  if [[ $cleaned == 1 ]]; then
   rm -f /etc/asdig-mail/{credentials.json,foundation.json,postfix-domains.cf,postfix-mailboxes.cf,postfix-aliases.cf,postfix-senders.cf,dovecot-sql.conf.ext,redis.conf}
   rmdir /etc/asdig-mail 2>/dev/null || true
  else echo 'Private mail SQL resources and credentials were retained for administrator review; no mailbox data was deleted.' >&2
  fi
  systemctl daemon-reload || true
  python3 -I "$stage/mail_setup.py" failed "$stage" || true
 fi
 echo "STOP: Mail services were left stopped and previous package configurations restored where available. Packages and any issued TLS certificate are retained. Backup: ${backup:-not created}" >&2
}
trap rollback ERR
base64 -d <<'PAYLOAD' | tar -xzf - -C "$stage" --no-same-owner
H4sIAAAAAAAA/+29bXfbRpIwup/5K9qazAMiAkFKlmSbHMxGkRhHG0nWinRmcmUeLEQ0SYxAAEED
kjh+tL/9nqrqBhogSMnJZjbn3mjOxATQr9XV1dX1ej08Pr0Y2tlj9m+/2V+v1+sd9Xr4b2/938PD
owP1W75/c3Bw+G+s99sNqfzLReal/9b7l/T1O/w7Hp2evWdLLwjZLM4j38uCOGKdTm+v1RpN44S3
OuwsEpkXhoJdxSKbBY8WO43v+TTO2L79mj0E2YKN/vOceXm24FEWTLGN7s95nHndUcDvucWuReIt
fSYy7zbkFvMin3ksSYN7L+PsmvuBYAH0Ek253eqw05gLFsUZmy68aM7ZuZd69zy02OU8iB7ZNI5m
wTxPsSOLnV6OWMqnceoLi138vfz9wG9FkHHB4pTxx0BkQTRnvpd5t57gAjoaXYyv2CIWWeQtOQsE
yxa8LCpWIuPL8jsMe5mLjC29bLpgQSbY2dX9Ab5P8tswmLKr8TW0+1FwwbyobOreCwOfnfPMEGwY
TdNVkrEpT7NgBvDibBrf8xQKZgsvK3q0YOQp/znnIhMsjjjLFmmczxfVcdIiPvDbNI4zdnxyMWRp
nGfcZmcZE1mcCBbMqGV8DxMF6Hr3XhDCisCQL2OWci8kXPDjpRdE0Ds83saPUIVHUNa32VWcZmz/
kGV8mcSplwbhivl8xlMBsA+SgEeZYHmUBSHzphmsMmBVEOGwI/6YsWXs5yG3FSy4r6MP95nIb5eB
EFhNFAvOfRZH7ODosHv49s2AnV0cX43gzbt3r2124UXenCPCAaKtAGAsjOPk1pvewQwVEuZJEgZc
MHhksyDMCPKwiqOr7yx2+sPZBT6dXhxfnzBYmJnEapuNgnkEpaujus0z5j14gBEJTzsSfHd8Jaih
y5FEENUKT7wU1n2UeMtjITwhgqj7IeERdE4/sHPf48s4EsxLOS5ZQHuR+4i9H97HVrFCnr8MokBk
tC1Y4s25kJO54yu9f4t5YQBbwGKzOH3wUl/NXw5cWzTouFg1n9/zME6WPAK88ubcxjEofCoGx25X
LFsEgiXe9A6KtVqSiDBPMMDS1q0nFswTfjDvwAQ6JfWxxYJ1Ol6ShCvW6RSbb8n9IPLsxzsvtR/4
rR34rNMRPL3naSdI2F7vwN47emu/3beP3rFOhyMeY+nAj76Zw6M9jZet1smCT+9Ea7zgxYBTluaR
YGE89UKWwWaz5LJzIgnxbBZMAy8scEhiwR1fWSyHzf7+6n1HVlF0jg3P3ykIQINAAjwgR5GXBYCk
PL0PprxOzqY4PjY+H3VTHnqrruCRz1MolqVxKIh8TlMObXVTvozvgdgUu3El56HwYhan7PxifGUh
tevAPrPk1oGGkE7XkPwyZksuhDdHUiFgubOY6FnG08gLy31usyuifEF0C0sIRGS68G6DMMhWTGRB
GCIFC1I5SJGxWRovmRfF2YKnLOLZQ5ze2a3WFZwH0xWdDtMpF6I1kiBSRBum7QOV8ELaWSmf8iDJ
BO54xKyOPFZsdh3nmUJsCYxO9ZDCcysXQLgWHq6I2pbD8+HJmM1TL0LCy1IusjSYAmm6D/iDAHIT
hCzxhHiAwwb3yej748O9/c7J9U9XY7bwxIILm50HUf7YHY2+714dX9QqIBGeTjkSwJlGbcN4HkQ2
+65CnOicFPH0jmdUX051gDgqUfOB3ypUAcQOBPMDQYS71bqOwxDIoQIsNRPyGZ0TCRHYmReEecot
efz6zZgKTQNY4pT7hJNxFK7k6QvzCVL+4IVhJ4HjwvP9AGpRj4S1vs0u+UO4ksjsM75MshWdQLAy
KRdxnqpRyjrUizfLeMrih4inYhEkRLy8zJO7x2an8BCnLI/uovghklMRbOrlgmstZzG7hefMCyK5
CCmHJbYV38N9bRMrSASIhVmA74J5VBZiKU9iEWRxuuoC3UVsjlYsECLnfuXQp1lRzzYbquMcSJ9C
0CoIIn7PU+b5MSJMnDKfhzzDlf2ee2G2YNN4ucQeET4ix200y0NF6rDVlkZ3F1iv1bqG85tHUy5a
iyxLRL/bfXh4sBNi+ew4nXeBfJy6xycnw9HIvaaLwyJbhhsr/Hh2Pf54fN5Y1o+ntk9sJJbdt193
K+jlLr0o98Juja0UP4fdL28EiZybhPk8iCrVhZ3itoGjoevHD1EYe77YXARIFU9Fl165SRo/rjaX
Ji5HdP27YOnKM6Pb+t/m+fU/wgQ5ZMDc36CPZ+5/vdf7r6v3v729vTd/3P/+JX83OgJMWsBpOXSd
kMdJwfmUPA3wbjxPQ0ehvYbxabLsUMnulEdZLDrvul9BeS+dLlryBuHstebJHCm1s9cCrHO153ky
v+MrZxaEvN/tdnk27SZ3AbY8T+ZdHF3nenR1fHHaCqJpmPs8uZsLh0bx9e9qe/3u/+AMcIlk2snq
t+lj+/7fP3izf1Tb/73DN3t/7P9/xd/Ozs5FTfgD94gQ7hZ4D9CZkds4zuB+mWiXzvKmGKd4z80T
vOTYOzs7rWCJvF+QeL6fciGsf4g4slLewhtA4mWLMLhlstSVly1ap986BpIkF3owWhfHV+7H0fBa
f+suvcRoHX8cf7/+CbgFozX6cPLDcOwY3Xsv7YbBbXe5Ar4B/2sDA220fjwb/m3kfDboxivcMI7v
8sSwDDmz8gXelctHuo2Vz5L/oJ6fWuPjb8+H0DAOR7ZeNsvVb1dewY2nls9nhcSnfe+FOTf7LZDY
4J1aKMEYfbJElpoA65BHsvBf9w9fwxsonnJ7lochCqjaqdH+9/6N1/lnr/NuUv7sTD73rKO9J/XF
/PdPtrkLT5OyxJ51tP9kWHI4qRcIzn6Eh2Gaxmnb+Cg481gYP/B0Chcz6HXFfs69kK7AyMSrWdmG
2QJON08jhi22cNJxgjeCNhSzFIrgxR0AUIAEfpgIEJGl7QKZbJC9HdPvtnxnmq8c+bNhzMds6kVx
FMDtmAR3VJRuMnhH9XGoEvY1YN4cd/4fgo/t7v65M9n9RnvTmex+suXz5PO+dfT6yVBzWR/JWUQC
waoIMMq8acawkg6xz4YChdFHUBkk9nCDxOgrsBlYzejjP08EX611FzZbiVyJc1U+43wBnRI78dJM
mK+cI8An+XjTP5i8ctpG17AMnk0Nywh5JjgJ7uApuOeGSRVQUkOiINY2AHjThRdEdsKXhmXAdfWO
r/DJ3ICxJUhdgKlh4ShA0ABtN8HyRIMhSmen8ZKTjAGZB220XRhr9/L4YtjVAQxolZgEMzFd8KXX
BiDJr4ZhnFwPj8dDdno8Pv72eDRkJcFhJ98fXx+fjIfXbDQcszybvV3eHrCTD+fnUEM+u3kUTGOf
u9Ng0PpYaWDQko0j4WA61WBtBOePx9fQSXv/8LVZ684T0yAoOsMn9zaI2NX12cXx9U/sh+FPFu6j
IJq73nQa51HmBj779uz92eWYfbwcnb2/HJ6yyw9jdvnx/NxSMl42Prv86exy3N4zi4/sdPjd8cfz
MetZ6sLuehkAZTg+uxhqjdAR0PzVZMPL92eXQ+csiuLTbxumj1SStUmApyb/er/3iyYvBZq/AIbl
dFCc5sJeKNo5OvjyZpToRxvM4Ze3sog1lDjc2ze1b3TLvV2BjHHTEheruNd78/rNwd7b/YOXrfre
r1l1i518uByNr49hTCXywzkrV+i7D9fDs/eXsGptemWy6+F3w+vh5clwVNkXuC1M9uGSnQ7Ph+Mh
ux6OxtdnJ+PncUuduqxNYpXfBX75HDYoMVHj4d/HX7gd/6cXhvidf8GygIhvNDz5eH02/glmc3Y5
vGbAl7EqU8aOR0ogiwTxu+sPF1VC+bfvh9dDVtwuX9BDlcvTeljaRHiKTogcLdl/fDi7rPbqw1x9
PJecpS0BRkNZ2sVg2PHlKfPtLxmcznFqQ/NsQlrLs3WUKcGhkNt7ZrBedbDerxpshR9uAOTxSBax
tDcouP1fhbHOtq+P2lrailxbSxtorrW0dfL6Gw7dMAxiRaCCO50Rewy8nHXHV+uc8WCNzYMXDa+h
dsHVzAzD+BNrVP/b7McgzXJPqYGBOcbBk3ie9Lr8Ee6FQQayeLoDghh6Gi8TLwtI++OGoC5kDttv
LVeFHs9hn+H3U2u5itNgHkTMYV+V31vLlY7cDp2+8LUVRDxzgyjj6cwDibjDvDCkt0kaZ/E0DuFl
kNwftJYrqVeCN3v7b+we/K/7toUqtWKNnBasf5wG/+S+izrnzCV9kENqSrHMEt+99SLA18pA2RDk
4a3bYDZjDovilpckPPJdP87c5UouN35IuecvuesHKZ+CWkC9lRo01+dhsAwy7GC3JRVvrgj+yV38
ABA82t87OOj1WopuVb72WkQxll4CAwfNUx9ZX0kQ5OdCidZU5J6WvHYsQ3N4a5aFC71BV8r5papb
2NPZWhNyONvrF3tIb6Eyne315fj12lnqRQJFCg4Ll1nSz6PgsS91ZbINeC8XtyBg8yB6WZ9UA/uU
TXgidLNVAqCVhEX/AruPOawYQZ4t9M/w7BIBINTQvgk+zVPYS/KujAXgErtaxrmodB+Kl5WuFFRb
dOmttM84ItSzOWzF9YpAVFwQzcI+hocn7eMdXxXf7vhK/6Rv0Fej0fn9voX/vLZejc9H93vyH3tP
qwOKLA82zBfW3j5D/HpyLMdZiJezUHRhPqI79Tq3eeSH3J6mahmJaiglsARtwlOgF8UaFtYrFkv5
P/g0c/MIIakRtKI9tflrbcqKURy5s5/9qCyotYkKTa0J2oJagTAQwO8VJaqI/kyP8rBW7ysTq+2V
QOCtvSUVzO59Olu5SgOpY86Ch7GrJCyVL9MQpzCNo4jjkFy6pBaEr1ctqKgjaOmLQnu9WikNvHq5
1/Vy/J6rvlz+CHp4AkrLi+6DkCpnwZLD/R0aOOqJ1hJ18gVKwlv1zuczLw8z15vKswtEqaBMl71S
MQA6UqRumkddXf/SpQIooWzBgtSrfVV5UWlVUi6dexDwejpriyye3gHf8Cd2lXKUHTF8B+rj4J6n
K6XWFgPQXofelJOWHTrolqZYXXgWDNELFO+o284WPCDjlCDK6dAOgwjM6+hfB7uyRRIGGb5om4M7
nmTOzWQg7oLE+c4LBR8IziOn10IFPBQDCRIW77cYyqfgHfQHMiN4uOlN7ECIxJvytln5YoNIPxNg
mNg2/mTAzBmbxmG+jIRDBWAwbZP6B8mX/Gr+dY+Ma+jxZm/iOAYwGEbldW9C8i0AB0iECwDBA4Co
8hKe9g8Nyzg4gv8evn0DoiecFPTfh5nvOns0TZgDvgUQ2cRStGHMUgDKefSXvSZxbMQfE472KdJK
UyKAPZ31WRTLBUd7R7V+xPLpgjDjU2TY/4iDqA3dm7uATIpJLFbdplZqljSBKM0JCXnAopHxwr6v
BIiNiMsArixiHfx/B3HNbzHWiVltL5fkykErw5ZuHLi5kZUI47mL7Lc8uDVU1jtaPy4cOWy9VP2o
doCIad/Xjwhn8wFBxLVavelEeL4J2pJfCAaoU4fAQwrYli5jf21qv9OpF6SO7p7t4sb2c87TlaZD
qYuYvc4M9B6fjw6eDEvV2iamnwPik12qsoQq7ND0/TMz4PIA7I/SWz19igq5n8M+q99PnyK4RxRH
wWfSWD19ivxbdUs6/fbpU4RTgSf88fQpklNW19fprJ0HvjUP/OKGaOGtsFmBAjwqVDALi80MjaQC
/y978AO/z9e+z+H7FvhIzpsuktI0aoWA+dV3U71pZUwHhnTr5AcOs1tcpnAlB4/GAb7dqlwPl16C
1wImwFS4RXSNOezrlhAhMkTEp8Cjuwwi/agnNnMfP8EcmMP+othgEQIDjG+Q+VVcURJ6cGl9lLIG
4n5wNy05WKUFYoncJBQjwz/6CqgEy+fO4nTpQVd/Ps/p0z1Pb2MBoFPWhHQDJWbzNp83fpFmfXDf
9GCc+wKvky7csCXDAs9+kPb/u3tBv6hEHiD25oH/RC/m9GIOL2ZBKjIXEaFSMPQaX2N9ssSCwaFQ
pSXVuo846SDR+EFBTCDMx79lnz+3GPNTYFqYw8TPYYsxL50LxclrlzW5Qzqg8gUDB5s/Zq2npxb0
8D/TkqIFuKzYHuxltzheUfsskjgubo5d/QpIVRiYwsN+7x0d9fBZkhBZBV/N0zhPKu+enuoj6JBp
mhwItaHuolpRxPwvHGxxY14bcu/LhlyUxCYBuPrQYGd2cANQPyjZKQaI+1b2Ly/3PdXqeklRK/ru
3Wt8pC1O51cVhkt0H0CasHkQ+Fk1rbTHpYBpT+/yYO9dr+iloCHlNGob4avKMxRzaW/otctF2Fqb
KBtD4Mt7QDnY8uU3UhIHPWBNaposwh2GN7H+R1gxGon85KY53p2/7qMs1Ck1SUWJe5BPiQLSBDaH
oU3Xf3fxcYBiQ+78d7cw4aRhPz2hGRpy9mhV/qhWAn6qJpUBymnqzbJitUXCwVgNyAhz2KdP9JVW
K89i2On5rZimwS1XuKMaGoGV+4Zm4NuLGhmn4NawoRX8+KJm/iOP7ja1At+2NPL0VPJFikkQP4cl
cyTZhf8d9sgwCpKLIraWJPQgkoxF5ig+iBEb5AAThDTD+VzY+zwVmlSn5Kda6u4Nb1xU4gO4dIv8
lirsKqZKyvwLrQR0pOlpUcZf0RNIPROWd5jx5/PcwPOk3iIqDOi8w3YD36LDEp6AVwOt28nxuG2o
PWRYmnbBhGLaVnvZQECCDPzUttmtN1ViizRphj0q2lB4M4q4/06FDYvKbb2PSkPSj1HwWOUNlXlL
ixlwV0wDn9u+tLDuoGW1HURToz8zboPId8nxgTlsZ6vgBA8nB05T0jI5n2GMT3QgqSvQzuBTRHVA
SpPmfPApQnIHxHzwKcoTkaXcW7IdVD/ssM+fmeDhzBVTLyIaNGBPwI5bjaOPgGULafiGUuI6bIai
jo21SreN7TVxTLbfTcEhBFkSoy9tgkQNPmjjj+VkaQDRTr0hElgVTdH9CkBxOPgUeT4I8DwfYXU0
+BTNU76CExFYyzwM642JZKYaKscvYVwpCFbxLyy59NLpyxtVpvYbawgeoioGgIVwAohIKf1OYTSo
s4B3wbL7FQla7a9UdfuOr6BmLrhbKHx2YFfB2yxduTOP/G20FYSxVe+z2rjgG3lvlRW8MIwfytuA
krpqJWTfnyU+Pn2BCTSyDYJnefKbmf8+Y/972Hv9Zr9u/3tw1PvD/vdf8bezs3MNTnMosau7ges+
Q2zBwwSlf5fohMQf+TQHTbj0zQYxAWgHROkjiFd2zQzYS+eJlwpugfYxDG4t8B+wScxn1WyEY2FJ
82AreQCJjyX4NOWZsMQiz4LQotPAEpmXWSK/TdIYPJ0ssRIWSOw3WxiLlbDhvR1EgqdZuwcWtW00
h3Tx8HNd0wa3q/Cet01pfGiaahKawTz4sk5n89ZofDwekkGl0UA8OoWXqWG2Rv957twY3Vyk3dsg
6i69NPD8W8MyOp0o7kgmRuCzYvodmiq+o5+OsTudzW3ileA1ckigr8ZCt0Ae8FfqPVC1uyDpkPS6
g7y1MaEjP4/acOlFkMV55rzuWUGU5JlzGUecbCBFHmZOCWG7qEMF8b/W1EsyEC3EeQYvx2nOLRB5
yF+ydfkviaKoZZuYADCObDLtlLokkFxwv8+MXVgr6P2mNzF3DdYmXz30f0wLPJYAB2FKV3Gk/4hz
QEpT5zzkEETmxzn8kwZJ2yQr0J/DtpQiqrJ51B7957l11CPx4q4BJw+VXjwqy1olR+890lDptc1x
gm3TXvDHtqksmekj46HgbOfvhrGDjWVpDtq7NuCoJfGQdCRouOtlC0I1+KUhqgQpPFCLZSFSqqD9
IqgtsOGvcQsQcgvUkIjMgSJ2CFuqbZI6At8EwhWrZRhEd2202hUAK5DpvHJ65TOwXf+nF/f29xvZ
QTktXKUqYYGRqKWF/sxygeATMacPaZBxGjrglUVMXnzU61nE2CmErQGoRbOA7a7NYjvDKouVY8oW
MCbUHERz0FsR3BwNhi32sACNMjDL0l4ZwzOIttmXFZU2R1KUshEsrZqBpZrFIXBbAWAo8HTcb8s2
zD59s5d3fpC2JRTeHB6aA/lhuljGfpveETRshJ0LYGvDf8xBLGQxhCc0QnAimY0U/QJA+0Rs7eki
foioNJIag2gNQR7/SxuB6KJLrs9tjX58fqrP7MYg1Tvx44ZFj/Jmoh7lLWPSL5VjuLTUjFmCWKof
4Q5MuJ4toBMRp7CVKnXSeRjfto2vDZMUgxp+APUH5MAx3xRrP3HkgWWLhbd/eIRvbbDqoeta28SN
7QdzLnDnVMgLEVpyU28XGIpnRteQ720484zitoXtF3NT16SnVoU2mAP5Aera6LaqDQxX25TEzLvn
rhoBGAHBKHAANTTq9Szs1Y3vkHCbA9UhljYHtAubxo6ntu3ny0RgF1YQwVXP2ZdjSFI+C4P5Imtj
3AgrTojsBDMWC3vOM54Hftt85fQa9uZ1Hqm4EUi+YYkpYAviUZxkdNwC2sjzV2IQ/ANnLfLU8B7Y
FngJbclKk76aJRqwthjdpBwNrnAc7Mj79H+MPly6H779j+HJuG3A7kS974/D69HZh8u2aaEKyLBO
Pl5fDy/HKLFom+aOSVvMuIAT//RbQ3lJUGc3RUsTYqToJTY1eUX77ZvCEs5o9G2he4Nsn+isvDKX
0vR1T5doFhe7U+ndJSsDOzAWnZSH3BPcMHXMqujz5fY0HENp7XFngS4Kzzhd6W44hrVnDqDfmzu+
mjhYQh6+xo70voHPgBVt4+zUMF85hhcuvRCUP4byGymLSNi7Z6eGZRhmRf3/zjaaqP14oSIOYZAE
CAkTp5lgx+HSQx0Te4dKbOUNBKe/ZNsE8G2AsNEsTqfcmMDwTmWIhaaVGQ2pRS0KBnEtyksqicNg
urJZbVCZl84h0APwNtM8heOBybY6KqSDxJSGYcIoC7chy+jMcKCw7W5Kd6JJw3C/V/aNfjCDkD4U
XKIcFsUgUOEU4FstTBIORjLzYP6BOAgrBe9g1dr1UVj7h5Kft4+/c88uh2P1CCyuOxpfD48vaIaf
EV1uDiZghAE4i8+AdkWPT6+cz9RD6SY1eWqY6YXuokauQ4qDQjYyi2l6FC9IwbriOYZzTbLUqUGe
iNE3ezb+D+D/aFhrg7KMXbGI08yYVPcTkcUakHYNuyAaSZY2zOeqCEGlR6mCKaw7460jS33Ia4tk
HB8fHxvamJ8F6cLDAFlH4BdqsxMVLgltaTDgzIo+q7Ar4Yrd8lmMEYcCiq2lXUwlChLIYQfFuXCK
g7U8POWnvuQFfgXLAU028hsqqEeVswABLBynZhNkiugeOJdqIJWCMhBdAMZTtknsq5wRUbsKj2WY
0jCpwne9clSVm1rxpg1/sT4gFfeFoogABqkGWSojyAzAqAhlxewBYvzccjT4AQ4h45HCserQ8eg3
TMcx4CRZNRHLujMymBWFWLqMLjUAUbZORfNknno+r3dKcdmaRvDKMehK2XySFg3oeEfjefCARGc8
TXOwahroUbeK0DFN/qTamVqKBgyNhd0Ai+bQOwomVBsdtfkWBFMrJCPHFEyUDFljFRrYiN20jXKD
qF+m1TbKfaJ+wVulB1A/TOLV1VLVBQcavUkTcAnt/AwqJhzFxKKLuF7ndPgjeimJzOdp2vDF1AQI
DtgPEvegAvcABrR1qqC4h617auv+lVfpwAtDDSeZsSunsWvU97MiarU95kVNmwbibGR8C9zotJ1m
IRgZLuIHQ63ermHLXwBXMEw8Rg3rCBpEMRCelcZku7TGrMtDyFIRGik9e4OItLeGpTYScF7Pkr0C
zwQ5jfABCzLCTmi6CRzKMeZlAAlER1ZoAssvmrkagGMsPXHXTDLK0E0ValCaFoi7JiIvv6vNGEsB
zf6hdXB0aB2+fWO9e/faAjsCZLEx0qZkjOif9vNcE1yc4DWeZ1m66sODDQq1dtvokVuMYUHfJlql
khk0+zDCqTWSx8KQW3KvMGydTAN5LoQnsuGAZGrqEnXy4ePluP21SfpIYArBxAnMv8n/2h6dfD+8
OB4fS03nt2eX4HJJb11w4HZ2dhePbRCDnn4LXv9Gb+NxUvi9VKkmnmBrYUE30kp14cQ+lXmfBQ+F
ZlpdhGCmRuNMKQIFamIrE/uIUhWYEd5Bt88HnNqUInXrnCoF1bzk2Y7zAnyAIcsyTvLgA0FMHiJv
2TYKIx3DLOUvOiGtEtE88OFkLVS8yQPafcUp01/5QfpKBua4R9UaXcLrxcSChyEUxOtWFKNFztat
Jw0F8VytKpvrWw+nLvH8B74iRAetf/2gXuVLjIklQEVaD5Sln90tVohmXlSzGZxf0LMufHrlkEyl
azxXchv4pJa+DF6n7n8USSGr3E2LTVFhrutrajVpQwph3mbGusLFP3ekYNC/0rVuGytdExsBnOns
8OW/azpz7UBtKi4hLQsVSyVDjUYzVS1bJsgpby6hx6hIeQRxEzuLOL4TXZ8nYbyqjgyEUo2SrY1w
RqpSQlkhG71+RjJ+pvO/JJSoUR2AspSd/RKxYktK9yUWS9+1dbkiygzNQUWc+bkQnPX3LMne940k
hRtlEAEOAlnqN1Aqy5ivf5nTlyo/2N/KLD7hdTSIQBCl4r/OUi4WFZanDLXblTJ9uBRbms8ECaAA
/3MwKPAbwmDCtisCu7jxndw+hcE3vHboXbcWfGWAIdXkJz0OS3FvhsqlEFzxyVBMl4yjxBm1UcXp
AUfgmj03nP1o6l0uNtqnV9cfJIT4psXq4og44ZEQwNM9HvbeAfsaRIZVNGsZnSiOc1R4YuA4lIsi
JCbm4Fe2xSPYXm+PDno9YwJjS/LbuoTn+TaT/PaOr4yi9Yk5kBa1m9tKZA3VFpjFU1NyfAlGioaS
nhB9Gp1SluW3jiN7KM63drmTLcnT1ZaRlI6hoO0HaAT7TJd+N27MijTYHKD1Xl1kNAAhtKMda/VQ
PHSMAFKCnBB1NSjkLyUpKKiCVwXtQuXmzaTFpotY8MiBwNTtdkIsNJB22SBKAgB3sSESk8htk9CO
MS1UGuIOoMaAj0W9F6D1Ao66aM51zf7Dw4Oksd50ybv2Aw/DDvpjduFFp6iEZ3zthNzYjmFaL+rD
MK2ig0JABbtU6v4KfuTLlIQF71I0ji/jOx7J2Gp08MCFBW0wbPzmgjJ77wiwOr7lTlG5i18HoJID
DdB6ndf71ClSD7rVYBM27IO28WjgpSXOsz5cxuhskK3hFYUKqzkcHRyY5OAXRY5mUWJ/Px5fnRSa
j/a69PVtr7BM2OsVbdgy3n7beD8cwym7eZG7xi7OyiLzOOF8Ruk5Rel6AgWdSOJIcAfbnfNMvWib
g9vYXznqGfdS+6D37si0fU62AgOsNA1jKC7XuigP1/FcvHL2e6iBh8ZeORJG21gmyp9QZghgvsq0
QG6h68JiTWwL0e2Lucv6MSlPIAqEzHFQ3D702GZSApLyLF0F0XwgBwLStDLNA91J2CwAk7dVn5YZ
vJmjO6X/LliI9QMDurtF+RT8ArExyjxkVgT4/aA40trug2JQpyN1JY1R6aGUTwcMlKdoa1JITg8T
eO/NU847WSykSU/UQWlhIS3pdO44TzoYQ6PDH5MAuZSJddRDDJQ0DbWTG8ZR3h0UOaNKkgvYJN/V
FsMPJI/tCaGlmgiDGYf9gKQSPJlkKG1YFJinTXGE8Hxz8KDDfuuchgk+aJXvlbBvSon8Qmavzlkp
MxJE0vH5qBpPGwO9Z9MFoJ/KLgI9K76JAu+3NZt2aa/ztbGr6fj32pUHVbww4zFtpeuvKP7tHBwo
pQURhWRC0/viYJWkELkpRwKgZO4QBAO4z0BYSimOMPp4SpNWWRj9z08QPjIp/LuMfiN9tQz0+Hqm
1JNaC21cdUU+CG/+xGQ4HaDVcZ6xs+8wgNTw72ej8YjNcw/i5HMuys3fFLdcl+21SEjyPxhYzzAR
djcl6CZIKl44RxRwQmIL4QBDq8IAKq31wDBv9voTOeyB9JIuK5na/VKaKlqYKIBk6hWZEQ2zsooT
6+bXRiKdmFa7Io2S/VQRgTrSIpZOSGKPtxnfkRuEJmAOUGQn1wiaZMYOXvR2d4xvjNIcgZ2dDi/H
Z9+dDU/Zj2fHJOVyqa2ia/ZxdHb5HlqgvnZ3jB21ZITckxtoe83ahoprm0/bci9cXNIUo2YmovwN
fZza++vjy7FylPhwqaGf/V87u1Bwd+e/2PjDhnnvlFe/E5nBQFGdijSKkAnJU5FhAk58Um4qKbEm
rQu0ux6AchpyL8qTkpKgDVEzBdluRQQ7ooVCE2er3RA0AqXoyltsKRR1pfGDcHRpLsbXQ6msRT/H
P10NN4p2KUKulH9SeZLrViL/7tRV4pSaIcYlhBEg84jb7S6IfCeNH9Re/ZQVARb0eKSwOajv/ws/
MQBwXy5fVU6MkVjBj86LWF7aBca34BYxaEwWYRTmWPJyjN3jyBwDSRt2TXEkNsuHdQQkmcqu8V+G
FAdvHyu8eenY4COFc0dR2PWHj+Ozy+HIsIzx9dn798Nr+Dn8cXg5HklNOBkPO5/Lsn31U66eXrmv
fpbfZGt9+qHeP93gMCYqHsZGwDTgkbGLdXd3JCrt7NIgd3dqiCSF6RUQFLR6FkRzniJoARglzhNN
sj4/oWJ/WZo5VWLcblMG1IBebBs1Q7grWOR4aVXd2V3QQEXzL9MZ1PeLDOoL3ZqvnL36cBZa75L6
Q1EIq1LdRwFFp37l6BQfLttY95VjNJJ7LPIFlPyVo61Efaxz4i+cnQ10+Dm1SwP2wBK5V9dnP56d
D98X5EiCFs+F4ZCgKzs3d3cwVl9RB6ncX/5qfBwdvx9uQLP6TkNTfxlGxoWzAqMix9PiIY1DjpHP
EpJeghtcwOXn4s7/nIJJbQ3jRVqm6ojR3Yj7vz40+pPaLI6j7xIS4Hyux01nFQvEjQaXAMDTW8vA
+RnWGCMs4EY2CIL0Bn5XIILlCYwNMNnZsIsQ3hw8ufTTUobjkdrhLF3huoKZpkZ2MOcgfaSxThTN
kADWCtDi2hhMHXaCQQ5mm2jWJjqFVvwAuONzYJu3MWzHJ4g27PzDyQ876nAl5mMWkLhKx7Gz0437
6Or6A+QDOj8bjWuAxdD82wCrItwX3doBwA8iM9WRkjTXMKIfzs7PwXv2cngyPvtwyYzdsr6uwC5v
wNjXF9OH9XmdnTqVzjQdrQL86fWHq21w39nCWOHosIGG25DmtIIcnGZtn6f814lu68xgu5mvrNV6
Xmc8IPWYFNAi4lY1cG7deGiCq7TR0CPwDQtvCE1mHDVDIF22iw7M2EOTbTnpPVXyLiUboes7irxq
Kb/IJphcHxoGaHTmkWHJfDrmQBec5IFf146DJ37lHTiHS0dscurC3+qV7nDxRXKUFktLU8lB+oUj
quncYJ8B0jobbNoG8LFB+Iyvq6JnmgN86Bpaar/1aVT1fHB3Rtv4foX/qklGGu/ZRhFbhyqX1+W6
yKTx+vykOzbI4VfMSrvoIjydGcgNqhC+a8a09AKEV8UDqH4mpqUk2s1ty5BuqnUV4k9bifWy1Z1b
dFCwwBQwgGz/yoQlaxG3a0G5iSji+f7J+LP4ZKA9oJ7mpBKAQA+YXG0Cv+ttqMwoRQtr0a4rAbKp
FaJVejMySmvZjBZ0uhq0WraA74oWJn0NOQujyI66lSFgcRVk9LFGbCMfQgR5TzOnrCJ+U3whWmA9
gEezNKe+e+s7V3Vd2GxWEUu+Vv9KmwS96+ms/UwfG3F5zYS8aTQFFgJ6qmt6JRQFPZS3MBq/hvHK
9LRbtNO4iTR3fi1wAqxKmrHepwjiIUmHmecCKOiFIUwdBm/6FFGy3uCfcD38FIk8gZMDVPnw6Acy
yFIttAC2+iki50AUCK148TwTq2jKQHq6Enz6KVp6j0u+BEOXvf23y1vtRYe8SIC7hLTDnTDNP0Vh
PMc4tzs7EBmAgC/d9SqgebEZDERwufkYBdmkdcoh7AweO85VYyZvXFs9wrjKZto6BrtyB/mizkzY
ZFTSupFJSSet8SrhjgiWSchbyKDjMFrv8fj7jDN4al2DEmXJT5Xtj1Mf9lqJCzyM3hz2WsNHPh2B
m5BT2iNDFZlQeC0EWIkwrWuO/kVOHHVkQLXWxwtP3Dm9Xu9N6zK+5A8AjiDkcy4cCOzQkuAZLxP1
HGd8mo0Q2g6FPFQvv4+XnEpdc8//GywSoLpwNuJOM7a2bqTdzqT1N7i/+t+unGUeZgE6iyuQG4bR
uFe+3NCJsOJTdC0NsNZWQ9X+FNHqb/7+oiGpPKNfNKYi0JRk6arzUiN7rlTz+LYZec0Mn60FrWGA
iewzPTypQGmss6mDX2IjhpEUXxU4zqN74NwWLcEz1uF5zJIg4RihOJixmxv21efP18PL4d+Gp+75
2eXw+P2w33l6Yo7DPhdREnRyX8RHeGKTCXqKRS22bpkN1zc5pk6cdlLaQqwG6C+oWVv91iyQqPzm
sFcK5a/QDAzSp5xTqhJWhIa3isCSVclbmdkO4y8pHxIib2WueJmEuRDSq1zH0rs1j/y45rMv+XRV
UJPVQ2HNwblJbA+hCp8X2dMlHlzxdM9xcvit3VSK3MxTuH993b6BeBM8XXoRjzK6h0FDN4b+Ulre
gEFS559xxOE6jIXggdTflKMZMz4XXxP0FtMslVrbr3k1e35Ndf5zHmAcDDV6v9miX78Kot18GTvA
uJkYhVL5O9WMcnlXPgmqfQbRtwR74CpHdh4pSwU2VFFOVN5zPYN6zQFooOb9S67nZcILB6yeNC2I
1lDdPzUAcVznHyCi8/3UmJhKeA1Oa1L2gMcveGOtWcZgJ55UtFBhaMYFMYlh3UBr5ahUWIM0frgx
gpnk9IqccmVBEkI3xPjIQ18XBK1YHHGwZgNnxmIpinak45m2QmhGMs/B+ZNMSBA5NyNYFfmNTmfO
M0ToTjzrFP0A/hZjv+lNvth5RO5naBhkfTgox4hi/GX08fklI5NBYTq0y16QndDFvHn/xIAYWwNd
FFCEshSul9x6IcZFfdfUnFSM/cNuNk0orLn8dfj2jfz17t1r/GUqL8yCjmBlsmlAsKF0DiK6OF9G
nsoGG8gS/FPolGp48DUGr0FqwpFtRlIF/7yImEi7o6IVz/crbZgDCUO1Lz4TAezjqWOUa29ptLVf
/HwydcBrAhDZqlmebkMZ1QzvDBCS3WqMto4n2NnF8dVImhgHEZp5FaYaBTVFNBiw0eh7rBNnC57q
JDCRyQN87diLArH4deJHlJAlcdKWZlRKcKdLzqTsx9mzyPBNOpC6UVxmWMXcHpIYOwYGik+576Kl
laslZnLLlLWGpeSvDjkSWVgOrVYb3BmAUXN5NA8Ax5TsUiQzxyh8zjD6nH4S1L/JyHSO8eAFmJVx
FqdqYHBvMyyMdadVE/E8BrIBqY+ks6Fh6YmmXBlItWdh0FhERvAbK1EA3wnnRnqVTTZfjLUkUI2S
RE36NahIFG+k7f1E+fauiQyDGXNRU+O6jmO4Lk7ZNTAZqYoMZh+n8xzsaa7gKW2bg8SG8IOefN02
KFKhYU0XcYBHolFEFjEsIwsx9cLPoaFs+PMUWAdpP9GhLwrhwTkg8uOO9kwIrXs1ishLxCIm8+3a
YGjKFgRNR1noeolOp5B+NH2kM7cTJI1fuRSnInXENKiCQ4EiQkBj4BS6VQ4fQYMLod2qnsjK42uG
NNcmcDqOBsV+GaoFixBHC/tDpevF14XdIBVSzAM9Ut5bdN8M17qCReqDwXnZ/IaSsFx9zZDu2Qrl
mvdL5cjztTTsWAdiT6qOCiMcrT06e/Y3tFvgVb+4Hjw7lipCNlUsHCYae0T07Uu6/DyAFXLjyVbb
0LXIAU4tyMC6TqBxRNLNvta+smfu64RDll1veIsvA1iKc81TVcf+0fjDlfJDxTKmSc5scMJ8QYzM
/y//ZRxCt4Gk4jcL//lM/M/910f7r+vxP/ffHP0R//Nf8SejWtI/YKqDwTUxBCcmrwKDSkh+BXiy
OaYmflDF7CVEYZafE0wQtiF2ZuU9BqFFb3X1mkLEkDWwJ9h962R4PXaaPYm6jcby3appeuuH4U9f
Vr/iKff9h9HYMZbcDyLPfrzzUvuB39qBb7SmIZjSj/kyCUHOy0F2U4ADHk88EgWhrxVsOXmWujLL
WhD9Q6Y/8yIfcrEViepdpW1pQ/zp4j6FqSpIZbc+oE8R8u6GZez1Duy9o7f223376B1KA5ZB9I0+
dlTaYQsvLQ5gsIx+f297gXpbj5+ib1ZYYlL6/cCcbJHfAozwuAJWUJgWvvcEBGi9BrouNNpv9qcF
K4LXMFODqxQMuuDX4gLTjA4DoOhLIGoNsttFQkRKXFQCllDTmRZqW5wJYJ31w/AncwDGK2TO8IiL
8Ij6KqxUsW6Bo+2xEoZsU54kA5kkbbaXcXYWtQ2Z+6jMYmpYaHU00IpCuY15BjeU357t1LBoMk0A
zQUXwISV2ZqEC9koEGGlOhUVrGIRJC8HaW18X5rCsxjxBsC8IHvhc02sp1PcWGNj6tomwMq0fcD0
CBfdvHyEZUB467kkAXOzaeJKMfcvButz+Qk3zuj5PIXa1CgclDOtqm8LM5/1UalA/YaFRW+2pgGY
rNWvRPT/hW3UIuxvaaUWnH+ir6V21VYBCNyaRS8sLXrZqiXEhHyOsTEV3qcIU6TFoe/Eof8p+lMZ
KwJSbPIokyU8ovZUKgmmYNEA6yYbPOqxPUavP6H3mIY71QyRg3U6JHtvxA9ZROt+Ixppo9pY5pmk
f8/U25zDr7Hi8OfcC9uSdGPih800+tlEdIZp7Vd2NsGVPooiYSsC2Q29VZxnJRqUx+CW465cKQN9
NZdZgsGnyz4xxy7oid2pFwH94GLqJdzV+BwXTgRvzquMhAqVe2OABrNL/ufNLJJtb/3sdW9r/Fb9
oN8yw7UAAjJ6c22CqbfkkPrUlRE7i+MpW6ScuzNyXvpyIilx+a/O+Hy0EdNquYabiLqymll4QMVd
EBjGqZtHhWDWBRldwxA1c5t3vZ4F/1cDtWDYTaNNvOXmXVFJZbd5Y8pEWs8VePfu9cYiDWmwNpZd
zxX3rre587UMcnphDeqUKgezRxE7IlMmyUgArpdyt5AH+b8W+jCyTSmyNrMGz6br2lh1PaPWxqKU
HaoJRMC5EY+oGGNghlCmlRb2ZG4WU/agLSBCM2XP+ProwJKgWhvF86mYNk1gp5LRaGfLqfPnh8ZZ
ou12OUcp6ueup2TsceomcZKH+DICQl8mrNfOZmzHmRZuoA0jOLscDa/HhkVFGkvoXrKNBaHU6fC7
44/nY9iDG0qAY+BoePLx+mz8Ezsdfnd2Obxm4L5W1NBAQNaILjo5Qk5ryIDpqnDBpcogIvti8cI5
IwrbKhTeHjrC+OXzxqF7L6ijr18yc1FNgkoQmW3Wd2/zTClOXA8UJ0JXmWjn2Xb+U554pQG6SMBK
CDqEf6BLY9LfyCCCUVbBH6p0Q6U5KBj6oJGDUvHUSq4nJpqsEe219D+GJWusQ3Z7VqDNFZvSEm0u
XaQWKoto61UkflM3lDLvqOJDSLJRkF9khqscCDnv0ooUlq0W0ZhdA7MryeQmX8BPSKNc6YmtLID3
KjyT8sVVewY2BdLI0gtX2x6V7S35R831T3P8WycF2lerGJukotrYGmtqXVRo8G2FBptSBnVCSoqX
iKCkPsNF53zXT+NESD2pVIq60rcUth28qzGtSj5og9wrTr10VRhatlEuT8cvrhnK+B095Ntgo5uJ
lq6i4gBQhkRAy4syIsKTCcFSMFMM2cgwVsvhgnp7VUQp5ukbqfRlGIjCev1TpvvsQmz70scZg9yT
zTyqf4w9o4xjA3vQJkfhtpCqSBH43OWzGZ9m4P9p6iQGLSHawl738saRrZUE+x3suyJeArchw8Td
VBjzq+ma5sY1xxCX5QWFhi1+x8u8Hc60ii6lHDDiPEPAo/ddZT1fvgCasEaGn1ESLqWfquweYCjU
8H8ZFK2miVEM15/Dfg0jAD61keugNzF+gyyL7NAUrQfailZcwb0WpRYvIRcRf5BU3FXhFsExNeV4
ECv6D8p/9MDMUdQmJXZuDiFwS5BIAX8sfgmSlRl+5ES7hbRGGF2QKuUhN7pGcbuPZsagCBgfC5sG
04t7b96YhW+hrds71RIGlva4ZXSioh3Vcn2/0hGBZpqUUUlLkvTmzRvZ5LpQQksqtKkielNtrfh8
fW1llSVQsVpFOE03KVCEblGFCdCvIBIy71GFSsjxFs5heKsolgS+dQ06yw3LoDDWFmZ/aoTD1rk3
1ql3Ym5cM4jTJPfPNYiKvudemC22bCAqC/ZZMHsAuusGUZC5LsLQAsMyK+VJuLKkfsznzv5hT1Ip
fIT/0KCxoIP/pRdlneLXQFbUT0ToFwpQnyQIL3qonott4+L47NxQhYrgEdXurHI4svl0mpBcyyok
5Rt7uD6BS2BZrtrJWvsFqpKpkxTSYYAwUkx4rh8JF4yToAOQIGqSeNKp5WEoFQAaU7fMEgc7gvVp
Hx4eWLfGof3G3qPFZd4UDAeZz6OA0w3i3sawWOtKpGWWWGTy3WqgA/C5gIN1o2BMnmoEDaMAxzc3
e+/27Z69b+9NDLMiacZpLB9xSjBl6YICFyIi8SCQcD1RgiiT8e8qPHeJdKREPDw8wpnv2Xs9dpmH
Ibv4Owzt8LAn3++zj8QmsGKY0iMQyh1guQMsd3o5YtKxTlp0bNT4FcjdoPG75nP+qJt8GEE0jaNp
mAuMHNnfuBLFepazNIulKVFJqyYn5MJyJ+i75Hrhg7cSUj3D73nkwimXeZF/W1PFypcIyNKwddOU
ZWlH/vuiieO80MqZBgggfcH093FR9u09+5B9+MEwLdWnfgeiVy7ZS3qhC9akeIvjwn1Y8GLOoJdq
kqHVtpBCBNhCJyjLx+AhjIThkMNROnmxPCpi3z6/sZTNU/Pd75ejir5ptXsh8i40ZKAf8iq79ARw
157PYYN5cothy8/J89dHCBuZ8eieh3HCpe/pi1ZVJ1IjrKbIk3Z+HB4eNKB8o5oqqmuqQEOOZM+F
dr3wGcrxuieH02PHlYZK6TMSknLUx1WiSjtFTVwbI4yreTebGwazhvEbCVudYEk6+j9Fqqog1db1
pdNrWrPaOtHquB7Zb7nycIF9iiLzjVt0//D5FdNR6XXPHGwc/jJLvvC8m1StC8BptVCVFWYaZLUB
0ykQVSnRiBopjr+28erXpzSPqvfvG2OzNo9tsaZA7WAX9LTdzYpKyIm1drW8t+VRjFMlR63fwVhJ
qVodMF4ov2y81Tv3mtnKtnE+Z+VTH8jvA27UNPiyf+HoNxrAl3ZzXhC1zX+tYapmY/ebWYA+Y/+5
f7C3Zv95tPfmD/vPf8VfJf87qPFl+jAK/cuOmR+IJEbtkUwwqvxjA8EwTQHWxI2JKcvvAzgdOhS8
uSn5O6r47CUXAozZ52mCbiuQ6L3JCBXywDfnf19mWEnlgRehzAWfpfn0fyElfGm+Cj+2ZIundNZe
kIEtYhsBXYQh3++RyM3z0dQQXtvLOIozsAVtm7uynEo2DfS6L0Opy/szcaNojC+N5qWlvAIY8gBD
/AbuzhL2NjiIHdhoJW/pZEwa6tdH8ldHDbIIgEVlRMh50rZfm63r4fnxT+718OTs6mx4OXY2XG9b
Mj+yTispb3RJcxGkdt3HFUw/pKN/ZyGpd6ON5UQlnJeBDVPjxvokwEdSL6YcN81X2w4QvKZvOkGQ
d2xIAHsxvqIZVqYlE+yo/Dq8zGdY6ZG2pswRi7G4JevzArBcvexQQwhBLg6pEYtTmbe3sILDjHco
RjAco3RBLcqDgyvYSUsYvnJe1C1T+VtVvTLBHChkkUMxt8BU3by3ZtO0tdhplc4c6SUoUXDLDVHd
m0GaB1y66yB7i/I0Q4IDPrwCuV1TjDFce+yAYXyU8nLax5VvugwWwfHVnZ8cdItbAo0BhW61rQa5
6om8kqBQpRQw8mzWeYsYnITeFDI6y5CD6O8vVNyWNkkjMWmUdHECekh3E1WlmPRfDnpNc/4YVbCY
rcswLABEmPvogwp7QHH/KmWmWl7KcOpT9jW4uB0c7lFCDxI0oEJOzrivhRhADG1qA6RacEOmNtIG
SV9Ti1+4roWXNbVPtzVjt41YjzmdC2lKMUolhTH06ZOS0TB3DYvyyN9zH+XJ0rUJL6WQHdjUEbnx
ptZfR6A1JHYQiX9/eObATZRWDEOGblj0DYt8WEcUSg1qbFx2WKW1jswtyDDSPK6rt+pGBIH2a+XU
hi/yK7bXV9kslplHfhIHUUYCKNFWSaCUgLF+ecLsII+ZI0RoS59KZaglP0EpEnxorELb0Kz69g8L
VuUtaSXBNl+KGGy+COO2QZxfEKEQQgUQxu9gFMkfM+mG0JguFCeMnNP+oRZ6G9KL+PdgIiogo0AF
bLaeTq/WD+rIwd90Y1+j8fH1GMLDBIJJJS81+ILjQOl2zoEvRljpgDMLdc+cZ67K1wnqEYq8DOEA
JDCLcKcyf6dcnmmZvKayCphTs6gr16wcBDYPyUN/46XS8F2tjc+0II4q6cv4fCQz20LLaknaCh/l
v+bguYE1rO/GwY3PRx2p+1DEsrbZmtd7g3yrEvkCvOjfvXu9lpL1S1ZNrknqPZTiRgkI+yH1EoUv
qfdgSd9q5XDt4EbH2wSyVEV4WwxbSqmPUj69bx/u7Temg6FZY0wkFeHq1osiLaujliRxu+uH8Vyg
PGKJhdT2UrpB0qxqa5p5mT1yz0aQtrYtMqVzxRx05eP/6cW93puGCX1Xi8qkLS0SWaTwAVxgs5jl
EWxkQApMEYrGJTRvcpFZD2sL7vUy2OBWYOgq4zzwTYiOCBPGU6nWesnnrsXANbVMoC/ubx74r5x5
msCI5ykG4i1iTdrzFL5vDn0roVaYtpQ5ociiEHgVMUUM6V7JIGXVPBXsT+wCR8bIL49FfB5ngTz9
gM1Jl0JvB5YIcS+a42tZG3ZsPI1Du7U91/HHy7O/b8p1XG4KuRcEz+Sma781B/Kl3KTPwniQeCsI
ZeLcGh/wHM6nYFwxvWsbr87OzgzryOo97s1mVq9oGrh3igRWKWxYEA1JNmeau+oXROLH7GGOvncP
tAD+9Nl85RyopIztvb84svk8KjuQBW96k784R4eHr4+atr9cdAlxfaFIWVscp/pw9sxXCIHN7am4
yfIg85o6KLKXQRfNl9cUc1+C52on1/LPQ6AdlfAU77irbBFHr+H9GWZtNKwdKXEhtBgwSCj4Zdgz
YEJHlkN88WJEgbKUq21HyhteMsMaXajPk2JSTsMAiouX0FvLwMQBE7iCX324fL9lyUirCYlopgsM
dJ00RvFUtzGwPFRECmgXhuqvxOxvnK/ATGhhlEGGooqX7BbsrHB+/DGJke1j45MrRt54AxI76qOW
CFeeATLOfnGqFXG80dC4wCwVi7agwJUEcAhaeYrV5/eiYHWy10kphCg4NUue+MTPo3SVbFooaHe/
pYSU6DvUYhCtm2K1QQLbyWBePM/xuTkHZ+bNG3Iw7vXMAZlvqBSP2HMHMkfMd42C9xpI7x7HABXF
N8YuVRooQ+1a03kaCm/GIbnYQCYVwcHb+N8ik5pFL5d3wguzNj1cDMfffzh1yU3ESsEHXzh7qBHA
/KLLSiJOPTCT2W0btjb8Uj5FQ1BkU6Yf0Q1nvzr6qpm51ZxVCok31IcTCyTfpfECiWUo/ZN0S6DQ
jwP1UtZ3ZDKDgjS8KA2QHumpmmABmUHIyQltLR7bVGhz7vjTUpJPmbPJtL+aylkPEgQwX0vlbA5i
YU8X8UPUhu+WDBlvFhsEZ0XOMezscvxh42SQHcTLEPp1TMl0KfAtaX1pKfh5mUVxwOCnyX48Pv84
HLH2+tR3Datn7Vkfxyfu+OxiOBofX1y1zfqzaZiD2npRVqwXTgANxFkb9RgWNWDJzeulmVXgOIKH
nLdQxPHyeRmWzC93U8xQbkPQOlbnXL7AHWpoLwjftRcgR4BRmSaGZ3h7+AZ8rw0I5FCDUcObCUgf
NNAprJawW6NqTqOAQt2ZXnxd3XJfHfziCyV9wjgACrLFuslEsHUxr4iXPI74N+jsXLmaVgShesUN
MrOiQnELIFHVaxRXNWzc44ogVUqHS3a9cP0p5Udka0WsnBLRVfRu9hCeLuihbQ7k6xvjuzReQiwm
OB/J67ik+UWhcWxMHAm38u0oR5U81Kag36Qv9DmoFdMVpe1lSKFVJeC3XJm2tm0gTrBATzdfCaqq
iHtVSHWOQio8FEQSx2GRAKEpWkQVx0KFYymfgS7TCRGheOTTmjcAwbqR855Yag6ekOm6yFaCVE3Y
XsNa0hxhzHXAwOrJelIiUQqXQDvXrqjq3NHonLRzKGJSQdI0KVNdttQkXniZ5AKEHUVzzeKIyrbG
0eK2xjCEInRrW7O2DDAxUjQuvY27ckCRHy3XwVKUIQno9Lcf/l5sQ5UW2fjwwwtOQDjTp0X02VtQ
vITaxpGtWYEvVJ9eOl20LzF45+gjZqQyLGPnOWzfNXYaR6j4ksAX2s+b3qQJby7GVx3ZOKaZhNaV
qFptfAxchPpBCvgpxW5NfCtwvZ4Pfo/Sb9mYo209XEoUhkPlev7d8fnIapKnWWt0yZIQqeC6JSOR
QiLogN9D+O3Ir4bcttllzLiKrqxPUcB9lGQ15IMhL6rVA6mvneKnw/PheNjIU9EpXmGoKBGJxlao
Q9esdkSU4IX9fBnvptLtLXmZ8B4ghG+k48RGNrgsSVnXKkxxn+wm7HSZpZwTG0AXDzI76m8JKVm5
oa2FlESzjnRbDE/8sRbeUsZw0uJnWlIh0ZxYaC04qbmx6ZodimHJeISGyOKUu+jJq+JqUgvV4Jq0
LjLXNIVRlKOleLV6jFv9azWyLcTMVGRyLQMQyO2VEUjoLW99r19nmNaqyIs4dFjMkG6M/bXbYxEm
GNOFlqCTpj2Y/BvimF9RnG0VxRylAd5tEIKUcpkLEM8GYQjU8V7RAFTWyrAvTFr6ASZsjvAKFwpp
3bYlmOPLTVReEPYRp11hH0i+9UdAyD/+/vj74++Pvz/+/vj74++Pvz/+/vj74+//p3//Lzvgf3wA
8AAA
PAYLOAD
python3 -I - "$stage" <<'PY'
import sys,unittest
sys.path.insert(0,sys.argv[1]);result=unittest.TextTestRunner(verbosity=1).run(unittest.defaultTestLoader.discover(sys.argv[1],pattern='test_*.py'));raise SystemExit(0 if result.wasSuccessful() else 1)
PY
python3 -I "$stage/mail_setup.py" preflight "$stage" --hostname "$mail_hostname" --server-ip "$mail_ip" --email "$mail_email"
owned=1
for name in asdig-provision-queue asdig-domain-queue asdig-dns-manager asdig-sql-manager; do
 if systemctl is-active --quiet "$name.timer"; then systemctl stop "$name.timer"; paused_timers+=("$name.timer"); fi
done
for name in asdig-provision-queue asdig-domain-queue asdig-dns-manager asdig-sql-manager; do
 for attempt in {1..30}; do
  state=$(systemctl show "$name.service" -p ActiveState --value)
  [[ $state == inactive || $state == failed || -z $state ]] && break
  sleep 1
 done
 [[ $state == inactive || $state == failed || -z $state ]] || { echo 'STOP: A root worker is still busy. Let it finish, then retry.'; false; }
done
exec 9>/var/lib/asdig-agent/agent.lock
flock -n 9 || { echo 'STOP: Another root operation is running.'; false; }
python3 -I "$stage/mail_setup.py" tls "$stage"
backup=$(mktemp -d /root/asdig/mail-foundation-before-XXXXXXXX)
cp -a "$stage/options.json" "$backup/options.json"
# Prevent package presets from starting an unconfigured mail service.
for name in postfix dovecot rspamd; do
 systemctl mask "$name.service"
 masks+=("$name.service")
done
dnf -y install rsync nano curl openssl gnupg2 python3 util-linux tar epel-release
mkdir -m 700 "$stage/gnupg"
curl --fail --location --proto '=https' --proto-redir '=https' --tlsv1.2 --max-time 60 \
    --output "$stage/rspamd.asc" https://rspamd.com/rpm/rspamd.asc
GNUPGHOME="$stage/gnupg" gpg --batch --show-keys --with-colons "$stage/rspamd.asc" > "$stage/signing-key.txt"
python3 -I - "$stage/signing-key.txt" <<'PY'
from pathlib import Path
import sys
fingerprints=[line.split(':')[9] for line in Path(sys.argv[1]).read_text().splitlines() if line.startswith('fpr:')]
if not fingerprints or fingerprints[0]!='3FA347D5E599BE4595CA2576FFA232EDBF21E25E':raise SystemExit('STOP: Rspamd signing key fingerprint changed. No unverified key was imported.')
print('Verified official Rspamd package signing-key fingerprint.')
PY
install -o root -g root -m 644 "$stage/rspamd.asc" /etc/pki/rpm-gpg/ASDIG-RSPAMD
rpm --import /etc/pki/rpm-gpg/ASDIG-RSPAMD
install -o root -g root -m 644 "$stage/asdig-rspamd.repo" /etc/yum.repos.d/asdig-rspamd.repo
dnf -y --enablerepo=crb install postfix postfix-mysql dovecot dovecot-mysql dovecot-pigeonhole redis rspamd
# This release deliberately targets Dovecot 2.3, the AlmaLinux 9 configuration format.
dovecot_version=$(/usr/sbin/dovecot --version)
[[ $dovecot_version == 2.3.* ]] || { echo 'STOP: Unexpected Dovecot major version. This configuration targets 2.3.'; false; }
/usr/sbin/postconf -m | grep -qx mysql
for folder in postfix dovecot rspamd; do [[ -d /etc/$folder ]] || false; done
tar -czf "$backup/package-configs.tar.gz" -C /etc postfix dovecot rspamd
stock_saved=1
python3 -I "$stage/mail_setup.py" snapshot "$stage"
if ! getent passwd asdigmail >/dev/null; then
 /usr/sbin/useradd --system --user-group --no-create-home --home-dir /var/vmail/asdig --shell /sbin/nologin asdigmail
fi
install -d -o root -g root -m 755 /var/vmail
install -d -o asdigmail -g asdigmail -m 700 /var/vmail/asdig
python3 -I - "$stage" <<'PY'
import json,pathlib,pwd,sys
sys.path.insert(0,sys.argv[1]);import mail_setup as s
user=pwd.getpwnam('asdigmail');r=s.receipt();r.update(uid=user.pw_uid,gid=user.pw_gid);s.save_receipt(r)
PY
python3 -I "$stage/mail_setup.py" sql "$stage"
python3 -I "$stage/mail_setup.py" configure "$stage"
rspamd_user=$(python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1]))["rspamd_user"])' "$stage/options.json")
rspamd_group=$(id -gn "$rspamd_user")
/usr/sbin/usermod -aG postfix "$rspamd_user"
install -d -o root -g root -m 755 /var/lib/asdig-mail
install -d -o redis -g "$rspamd_group" -m 750 /var/lib/asdig-mail/redis
install -d -o root -g "$rspamd_group" -m 750 /var/lib/asdig-mail/dkim
systemd-tmpfiles --create /etc/tmpfiles.d/asdig-mail.conf
/usr/bin/newaliases
/usr/sbin/postfix check
/usr/bin/doveconf -n > "$backup/dovecot-validation.txt"
/usr/bin/rspamadm configtest
# Package validation output and credentials remain in the private backup, not the web directory.
cp -a "$stage/resources.json" "$backup/resources.json"
cp -a "$stage/options.json" "$backup/options.json"
install -d -o root -g root -m 750 /usr/local/libexec/asdig-mail
install -o root -g root -m 750 "$stage/mail_setup.py" "$stage/mail_config.py" "$stage/verify_mail.py" /usr/local/libexec/asdig-mail/
cat > "$stage/health-wrapper" <<'WRAPPER'
#!/usr/bin/env bash
set -euo pipefail
[[ $EUID == 0 ]] || { echo 'Run as root.'; exit 1; }
[[ $# == 0 ]] || { echo 'Usage: asdig-mail-health'; exit 1; }
exec /usr/bin/python3 -I /usr/local/libexec/asdig-mail/verify_mail.py
WRAPPER
install -o root -g root -m 750 "$stage/health-wrapper" /usr/local/sbin/asdig-mail-health
for name in "${masks[@]}"; do systemctl unmask "$name"; done
masks=()
systemctl daemon-reload
systemctl start asdig-mail-redis
for attempt in {1..50}; do
 if [[ -S /run/asdig-mail-redis/redis.sock ]] && [[ $(redis-cli -s /run/asdig-mail-redis/redis.sock ping 2>/dev/null) == PONG ]]; then break; fi
 sleep .2
done
[[ $(redis-cli -s /run/asdig-mail-redis/redis.sock ping) == PONG ]] || false
systemctl start rspamd dovecot postfix
python3 -I "$stage/verify_mail.py" --options "$stage/options.json" --provision-probe
python3 -I "$stage/mail_setup.py" firewall "$stage"
systemctl enable asdig-mail-redis rspamd dovecot postfix
python3 -I "$stage/mail_setup.py" finish "$stage"
cp -a "$stage/firewall.json" "$backup/firewall-changes.json"
trap - ERR
success=1
flock -u 9
exec 9>&-
printf 'Mail foundation installed. Backup: %s\n' "$backup"
echo "SMTP hostname: $mail_hostname. Encrypted submission: 465/587. IMAPS: 993."
echo 'Inbound SMTP stays in temporary-deferral standby until the first real mail domain is enabled. No real domain or mailbox was activated. DNS, MX records, websites and panel files were preserved.'
echo 'Rspamd supplies spam filtering and SPF/DKIM/DMARC checks. Outgoing DKIM keys and SOGo will be connected with the mailbox-management module.'
echo 'Next: test public inbound port access, then build Email administration pages. Root health command: asdig-mail-health'
