#!/bin/sh
# Secrets are owned by the host user, so copy them to where Dovecot's users can read them.
set -eu
for f in relay.conf tls.crt tls.key; do
	[ -s "/secrets/$f" ] || { echo "missing secrets/$f: run ./setup.sh" >&2; exit 1; }
done
install -d -m 755 /run/mail-secrets
install -m 600 /secrets/relay.conf /secrets/tls.crt /secrets/tls.key /run/mail-secrets/
chown vmail:vmail /var/mail/vhosts

# These values are written into the config, so only plain host names and numbers get through.
check() {
	case "$2" in
		''|*[!A-Za-z0-9._-]*) echo "bad $1 in .env: '$2'" >&2; exit 1 ;;
	esac
}
check MAIL_DOMAIN "${MAIL_DOMAIN:-}"
check MAIL_ADMIN "${MAIL_ADMIN:-}"
check RELAY_HOST "${RELAY_HOST:-}"
check RELAY_PORT "${RELAY_PORT:-}"
check RELAY_SSL "${RELAY_SSL:-}"
sed -e "s/@MAIL_DOMAIN@/$MAIL_DOMAIN/g" -e "s/@MAIL_ADMIN@/$MAIL_ADMIN/g" \
	-e "s/@RELAY_HOST@/$RELAY_HOST/g" -e "s/@RELAY_PORT@/$RELAY_PORT/g" -e "s/@RELAY_SSL@/$RELAY_SSL/g" \
	/etc/dovecot/dovecot.conf.in > /etc/dovecot/dovecot.conf
exec dovecot -F
