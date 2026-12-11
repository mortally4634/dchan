#!/usr/bin/env bash
# Makes the server's TLS certificate, signed by a one-off CA that you import into Thunderbird.
# The CA is limited to this server's name and address, and its key is deleted right after signing.
# Re-running makes a new CA, so ca.crt has to be imported again.
set -euo pipefail
cd "$(dirname "$0")"
# A mail/.env wins over nothing, but not over variables already set (the end-to-end test).
env_value() { [ -f .env ] && sed -n "s/^$1=//p" .env | tr -d '\r' | tail -n 1 || true; }
MAIL_DOMAIN=${MAIL_DOMAIN:-$(env_value MAIL_DOMAIN)}
MAIL_LAN_IP=${MAIL_LAN_IP:-$(env_value MAIL_LAN_IP)}
: "${MAIL_DOMAIN:?set MAIL_DOMAIN in .env}"
: "${MAIL_LAN_IP:=127.0.0.1}"
host=mail.$MAIL_DOMAIN
umask 077
mkdir -p secrets
T=$(mktemp -d)
trap 'rm -rf "$T"' EXIT

openssl req -x509 -newkey rsa:3072 -nodes -days 3650 -subj "/CN=$MAIL_DOMAIN mail local CA $(date +%F)" \
	-addext "basicConstraints=critical,CA:TRUE,pathlen:0" -addext "keyUsage=critical,keyCertSign" \
	-addext "nameConstraints=critical,permitted;DNS:$host,permitted;IP:$MAIL_LAN_IP/255.255.255.255" \
	-keyout "$T/ca.key" -out "$T/ca.crt" 2>/dev/null

openssl req -newkey rsa:3072 -nodes -subj "/CN=$host" -keyout "$T/tls.key" -out "$T/tls.csr" 2>/dev/null
printf '%s\n' "subjectAltName=DNS:$host,IP:$MAIL_LAN_IP" "basicConstraints=critical,CA:FALSE" \
	"keyUsage=critical,digitalSignature,keyEncipherment" "extendedKeyUsage=serverAuth" > "$T/ext"
openssl x509 -req -in "$T/tls.csr" -CA "$T/ca.crt" -CAkey "$T/ca.key" -set_serial "0x$(openssl rand -hex 16)" \
	-days 3650 -extfile "$T/ext" -out "$T/tls.crt" 2>/dev/null

openssl verify -CAfile "$T/ca.crt" -purpose sslserver -verify_ip "$MAIL_LAN_IP" "$T/tls.crt" >/dev/null
install -m 600 "$T/tls.crt" "$T/tls.key" secrets/
install -m 644 "$T/ca.crt" ca.crt
openssl x509 -in ca.crt -noout -fingerprint -sha256
