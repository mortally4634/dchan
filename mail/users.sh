#!/usr/bin/env bash
# Rescue tool for when the webmail's Users page is not reachable.
# ./users.sh list | add NAME | reset NAME | unlock NAME
cd "$(dirname "$0")"
exec docker compose exec -T -u www-data webmail php /opt/imgboard/cli.php "$@"
