FROM debian:trixie-slim
RUN groupadd -g 5000 vmail && useradd -u 5000 -g vmail -M -d /var/mail/vhosts -s /usr/sbin/nologin vmail \
 && apt-get update && apt-get upgrade -y \
 && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends dovecot-imapd dovecot-submissiond ca-certificates \
 && rm -rf /var/lib/apt/lists/* \
 && install -d -o vmail -g vmail -m 700 /var/mail/vhosts \
 && install -d -o 33 -g 33 -m 755 /var/lib/accounts
COPY dovecot.conf.in /etc/dovecot/dovecot.conf.in
COPY --chmod=755 entrypoint.sh /entrypoint.sh
ENTRYPOINT ["/entrypoint.sh"]
