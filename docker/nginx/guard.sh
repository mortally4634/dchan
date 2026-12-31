#!/bin/sh
# Flood guard. Watches how busy nginx is and, during a flood, creates flood.flag in the web
# root: vichan.conf then runs the proof-of-work check on everyone and closes the search. The
# flag goes away after ten calm minutes. It needs no PHP, so it works when PHP is swamped.
root=${GUARD_ROOT:-/var/www/html}
flag=$root/flood.flag
off=$root/flood-off.flag   # set by staff on the Proof-of-work page
limit=${VICHAN_FLOOD_RPS:-100}
step=${GUARD_STEP:-5}
calm_needed=${GUARD_CALM:-120}

# Red and yellow log lines for the staff pages (vichan.conf writes them, inc/server-log.php copies
# them to the database). Emptied when big, so a flood cannot fill the disk.
log=$root/inc/server.log
(
	while sleep 30; do
		[ "$(wc -c 2>/dev/null < "$log" || echo 0)" -gt 8388608 ] && : > "$log"
	done
) &

# The check can only send visitors back to hosts listed for Anubis. Without one, stay out of it.
case "${VICHAN_ANUBIS_DOMAINS:-}" in ''|example.com) exit 0 ;; esac
case "$limit" in ''|*[!0-9]*) limit=100 ;; esac
[ "$limit" -gt 0 ] || exit 0

last= hot=0 calm=0
while sleep "$step"; do
	if [ -e "$off" ]; then rm -f "$flag"; last= hot=0; continue; fi
	# Active connections: 1 / server accepts handled requests / 5 5 9 / Reading: 0 Writing: 1 Waiting: 0
	set -- $(wget -q -T 4 -O - http://127.0.0.1:8090/ 2>/dev/null)
	total=${10:-}
	case "$total" in
		''|*[!0-9]*) rate=$limit ;; # no answer: nginx itself is swamped
		*) [ -n "$last" ] && [ "$total" -ge "$last" ] && rate=$(( (total - last) / step )) || rate=0 ;;
	esac
	[ -z "$last" ] && [ -z "$total" ] && continue # nginx has not started yet
	last=${total:-$last}

	if [ "$rate" -ge "$limit" ]; then hot=$((hot + 1)); calm=0; else hot=0; fi
	if [ "$hot" -ge 3 ] && [ ! -e "$flag" ]; then
		echo "guard: flood, $rate requests a second"; : > "$flag"
	fi
	if [ -e "$flag" ]; then
		if [ "$rate" -lt $((limit / 2)) ]; then calm=$((calm + 1)); else calm=0; fi
		if [ "$calm" -ge "$calm_needed" ]; then echo "guard: calm again"; rm -f "$flag"; calm=0; fi
	fi
done
