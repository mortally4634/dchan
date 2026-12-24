#!/usr/bin/env bash
# From cron. "backup" keeps 14 days of mail and accounts; "update" rebuilds with security fixes.
set -euo pipefail
cd "$(dirname "$0")"
export HOST_GID=$(id -g)
case "${1:-}" in
backup)
	umask 077
	mkdir -p backups
	docker compose exec -T dovecot tar -C /var -czf - mail/vhosts lib/accounts > backups/.partial
	mv backups/.partial "backups/mail-$(date +%F).tar.gz"
	find backups -name 'mail-*.tar.gz' -mtime +14 -delete
	;;
update)
	docker compose build -q --pull --no-cache
	docker compose pull -q front
	docker compose up -d
	# --no-cache rebuilds leave dangling images + build cache behind; prune so the
	# weekly update can't slowly fill a small disk.
	docker image prune -f >/dev/null 2>&1 || true
	docker builder prune -f >/dev/null 2>&1 || true
	;;
*)
	echo "usage: $0 backup|update" >&2
	exit 1
	;;
esac
