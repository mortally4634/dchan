#!/usr/bin/env bash
# End-to-end check of the real compose file, with throwaway data, random secrets and a fake relay key.
# Uses the same private subnet as production, so run it only while production is stopped
# (docker compose down), or with E2E_SUBNET_FREE=1 once production uses another one.
set -euo pipefail
cd "$(dirname "$0")"
T=$(mktemp -d)
chmod 755 "$T"
export SECRETS="$T/secrets" CA="$T/ca.crt" TUNNEL_NET=e2e_tunnel HOST_GID=$(id -g)
# Exported values beat .env, so a real configuration cannot leak into the test.
export MAIL_DOMAIN=example.com MAIL_ADMIN=root MAIL_LAN_IP=127.0.0.1 RELAY_HOST=smtp.resend.com RELAY_PORT=465 RELAY_SSL=smtps
dc() { docker compose -p mailtest -f compose.yml -f e2e.override.yml "$@"; }
cleanup() {
	dc down -v >/dev/null 2>&1 || true
	docker network rm e2e_tunnel >/dev/null 2>&1 || true
	rm -rf "$T"
}
trap cleanup EXIT

cp make-cert.sh "$T/" && (cd "$T" && ./make-cert.sh >/dev/null)
secret=$(openssl rand -hex 32)
printf 'submission_relay_user = resend\nsubmission_relay_password = re_fake_key\n' > "$SECRETS/relay.conf"
printf '%s' "$secret" > "$SECRETS/ingest_secret"
chmod 640 "$SECRETS/ingest_secret"

docker network create e2e_tunnel >/dev/null
dc up -d --build >/dev/null 2>&1 || { dc up -d --build; exit 1; }
sleep 10
pw=$(dc exec -T -u www-data webmail php /opt/imgboard/cli.php add root | awk '{print $NF}')

docker run --rm -i --network e2e_tunnel -e PW="$pw" -e SECRET="$secret" python:3.13-alpine python3 - < e2e_client.py ||
	{ dc logs --tail 30 webmail dovecot ingest front; exit 1; }

echo "--- no plaintext ports"
docker run --rm -i --network mailtest_egress -v "$CA":/ca.crt:ro -e PW="$pw" python:3.13-alpine python3 - <<'PY'
import imaplib, os, socket, ssl
ctx = ssl.create_default_context(cafile="/ca.crt")
ctx.check_hostname = False
def can_log_in(user, password):
    try:
        imaplib.IMAP4_SSL("e2e_dovecot", 993, ssl_context=ctx).login(user, password)
        return True
    except imaplib.IMAP4.error:
        return False
assert can_log_in("root@example.com", os.environ["PW"]), "FAIL: admin cannot reach the mail server"
print("ok   admin can use a mail program")
assert not can_log_in("bob@example.com", "bob-chosen-passphrase"), "FAIL: user bypassed the webmail"
print("ok   other users can only use the webmail")
for port in (143, 587):
    try:
        socket.create_connection(("e2e_dovecot", port), timeout=3)
        raise SystemExit(f"FAIL: plaintext port {port} open")
    except OSError:
        print(f"ok   port {port} closed")
PY
echo "--- webmail has no internet"
dc exec -T webmail php -r 'echo @fsockopen("1.1.1.1", 443, $e, $s, 3) ? "FAIL: reached the internet\n" : "ok   no route out\n";'
echo "--- relay log (spoofed sender must not appear)"
dc logs dovecot 2>&1 | grep -E "relay" | grep -iE "fail|success" | sed -E 's/<[^>]*>/<>/g' | cut -c1-200 | tail -4
