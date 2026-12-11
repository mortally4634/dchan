#!/usr/bin/env bash
# Run on the server: asks for the relay login and Worker secret, then starts everything.
# Safe to run again (leave a prompt empty to keep the current value).
set -euo pipefail
cd "$(dirname "$0")"
[ -f .env ] || { echo "Copy .env.example to .env and edit it first." >&2; exit 1; }
umask 077
mkdir -p secrets
chmod 700 secrets
export HOST_GID=$(id -g)

[ -s secrets/tls.crt ] || ./make-cert.sh >/dev/null

while true; do
	read -rp "Relay user name (Resend: resend): " user
	read -rsp "Relay password or API key: " key; echo
	[ -z "$user$key" ] && [ -s secrets/relay.conf ] && break
	# '#' starts a comment in Dovecot's config, and spaces at the ends would be dropped.
	[[ "$user" =~ ^[^[:space:]#]+$ && "$key" =~ ^[^[:space:]#]+$ ]] || { echo "Both are needed, without spaces or #."; continue; }
	printf 'submission_relay_user = %s\nsubmission_relay_password = %s\n' "$user" "$key" > secrets/relay.conf
	break
done
unset key

while true; do
	read -rsp "INGEST_SECRET (the same one you gave the Worker): " secret; echo
	[ -z "$secret" ] && [ -s secrets/ingest_secret ] && break
	[ "${#secret}" -ge 32 ] || { echo "It must be at least 32 characters."; continue; }
	printf '%s' "$secret" > secrets/ingest_secret
	break
done
unset secret
chmod 640 secrets/ingest_secret

docker compose up -d --build --force-recreate
sleep 8
docker compose ps
admin=$(sed -n 's/^MAIL_ADMIN=//p' .env | tr -d '\r' | tail -n 1)
admin=${admin:-root}
./users.sh list | grep -q "^$admin@" || ./users.sh add "$admin"
