<?php

/*
 *  The web server's red and yellow log lines, for staff.
 *
 *  Red: requests that look like an attack. Yellow: errors and refused requests. nginx decides which
 *  is which and writes only those lines to inc/server.log (docker/nginx/vichan.conf); PHP's own
 *  errors arrive there too. They are copied to the database here, where repeats become one row with
 *  a count. guard.sh keeps the file itself small.
 */

use Vichan\Context;

defined('TINYBOARD') or exit;

const IMGBOARD_SERVER_LOG_DAYS = ['red' => 90, 'yellow' => 14];
const IMGBOARD_SERVER_LOG_MAX = 20000; // rows of each colour
const IMGBOARD_SERVER_LOG_PAGE = 50;

function imgboard_server_log_table(): void {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_server_log`` (
		`id` int unsigned NOT NULL AUTO_INCREMENT,
		`sig` char(32) CHARACTER SET ascii NOT NULL,
		`kind` varchar(6) CHARACTER SET ascii NOT NULL,
		`ip` varchar(45) CHARACTER SET ascii NOT NULL DEFAULT '',
		`cookie_id` varchar(32) CHARACTER SET ascii NOT NULL DEFAULT '',
		`device` varchar(32) CHARACTER SET ascii NOT NULL DEFAULT '',
		`why` varchar(100) NOT NULL DEFAULT '',
		`request` varchar(1000) NOT NULL DEFAULT '',
		`status` smallint unsigned NOT NULL DEFAULT 0,
		`agent` varchar(500) NOT NULL DEFAULT '',
		`referer` varchar(500) NOT NULL DEFAULT '',
		`first` int unsigned NOT NULL,
		`last` int unsigned NOT NULL,
		`hits` int unsigned NOT NULL,
		PRIMARY KEY (`id`), UNIQUE KEY `sig` (`sig`), KEY `kind_last` (`kind`, `last`), KEY `ip` (`ip`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
}

// Visitors choose parts of these lines, so control and text-direction characters are spelled out.
function imgboard_server_log_text($text, int $length): string {
	$text = mb_scrub((string)$text, 'UTF-8');
	$text = preg_replace_callback('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', fn($m) => '\u{' . dechex(mb_ord($m[0], 'UTF-8')) . '}', $text);
	return mb_substr($text, 0, $length);
}

// One line of inc/server.log as a table row, or null if it is not worth keeping.
function imgboard_server_log_parse(string $line): ?array {
	if (($line[0] ?? '') === '{') {
		$r = json_decode($line, true, 4, JSON_INVALID_UTF8_SUBSTITUTE);
		if (!is_array($r)) return null;
		$status = (int)($r['s'] ?? 0);
		$why = (string)($r['why'] ?? '');
		$kind = $why !== '' ? 'red' : 'yellow';
		if ($why === '') {
			$why = [401 => 'not logged in', 403 => 'refused', 413 => 'upload too large', 429 => 'too many requests',
				500 => 'the page crashed', 502 => 'PHP did not answer', 503 => 'busy or closed', 504 => 'PHP took too long'][$status] ?? 'server error';
		}
		list($cookie, $device) = imgboard_visitor_ids(['imgboard_uid' => $r['u'] ?? null, 'imgboard_fp' => $r['f'] ?? null]);
		$row = ['time' => (int)($r['t'] ?? 0), 'ip' => $r['ip'] ?? '', 'request' => $r['q'] ?? '', 'agent' => $r['a'] ?? '', 'referer' => $r['r'] ?? ''];
	} else {
		// 2026/12/31 01:04:04 [error] 12#12: *34 message, client: 1.2.3.4, server: ...
		if (!preg_match('!^(\d{4}/\d\d/\d\d \d\d:\d\d:\d\d) \[(\w+)\] \d+#\d+: (?:\*\d+ )?(.*)$!s', $line, $m)) return null;
		// The first four: the request has a line of its own. The others: the visitor left.
		if (preg_match('/^limiting (?:requests|connections)|too large body|Primary script unknown|access forbidden by rule|reset by peer|prematurely closed connection|^signal |buffered to a temporary file/', $m[3])) return null;
		$text = $m[3];
		$ip = preg_match('/, client: ([0-9a-fA-F.:]+)/', $text, $c) ? $c[1] : '';
		$text = preg_replace('/, client: .*$/s', preg_match('/, request: "([^"]*)"/', $text, $q) ? ' (' . addcslashes($q[1], '\\$') . ')' : '', $text);
		$kind = 'yellow';
		$status = 0;
		$cookie = $device = '';
		$why = strpos($text, 'PHP message') !== false ? 'PHP error' : 'web server ' . $m[2];
		$row = ['time' => (int)strtotime($m[1] . ' UTC'), 'ip' => $ip, 'request' => $text, 'agent' => '', 'referer' => ''];
	}
	if ($row['time'] <= 0) return null;
	$row = [
		'kind' => $kind, 'ip' => @inet_pton((string)$row['ip']) !== false ? (string)$row['ip'] : '', 'cookie_id' => $cookie, 'device' => $device,
		'why' => imgboard_server_log_text($why, 100), 'request' => imgboard_server_log_text($row['request'], 1000), 'status' => $status,
		'agent' => imgboard_server_log_text($row['agent'], 500), 'referer' => imgboard_server_log_text($row['referer'], 500), 'time' => $row['time'],
	];
	$row['sig'] = md5(json_encode(array_diff_key($row, ['time' => 1, 'referer' => 1])));
	return $row;
}

function imgboard_server_log_file(): string {
	return dirname(imgboard_ipblock_flag_dir()) . '/inc/server.log';
}

// Copy new lines to the database. $bytes: how much to read at most.
function imgboard_server_log_read(int $bytes = 1048576): void {
	$file = imgboard_server_log_file();
	if (!is_readable($file) || !($f = @fopen($file, 'rb'))) return;
	$lock = prepare('SELECT GET_LOCK(:k, 0)');
	$lock->bindValue(':k', 'server_log_' . md5(__DIR__));
	$lock->execute() or error(db_error($lock));
	if ((int)$lock->fetchColumn() !== 1) { fclose($f); return; }

	try {
		// Where the last read stopped, and how the file began then: it is emptied when it gets big.
		list($at, $began) = array_pad(explode(' ', imgboard_setting_get('server_log_at', '0 '), 2), 2, '');
		$begins = md5((string)fgets($f, 4096));
		$at = $began === $begins && (int)$at <= fstat($f)['size'] ? (int)$at : 0;
		fseek($f, $at);

		$rows = [];
		$end = $at + $bytes;
		$next = fgets($f);
		while ($at < $end && $next !== false && substr($next, -1) === "\n") { // a line still being written waits
			$line = $next;
			// A PHP error can go on for several lines, and only the last one names the visitor.
			while (($next = fgets($f)) !== false && substr($next, -1) === "\n" && strlen($line) < 20000 && !preg_match('!^(?:\{"t"|\d{4}/\d\d/\d\d )!', $next)) $line .= $next;
			$at += strlen($line);
			$row = imgboard_server_log_parse(rtrim($line, "\r\n"));
			if (!$row) continue;
			$old = $rows[$row['sig']] ?? ['first' => $row['time'], 'last' => 0, 'hits' => 0];
			$rows[$row['sig']] = ['first' => min($old['first'], $row['time']), 'last' => max($old['last'], $row['time']), 'hits' => $old['hits'] + 1] + $row;
		}
		imgboard_server_log_table();
		if ($rows) {
			$fields = ['sig', 'kind', 'ip', 'cookie_id', 'device', 'why', 'request', 'status', 'agent', 'referer', 'first', 'last', 'hits'];
			query('START TRANSACTION');
			$q = prepare('INSERT INTO ``imgboard_server_log`` (`' . implode('`, `', $fields) . '`) VALUES (:' . implode(', :', $fields) . ')
				ON DUPLICATE KEY UPDATE `hits` = `hits` + :more, `last` = GREATEST(`last`, :latest)');
			foreach ($rows as $row) {
				foreach ($fields as $name) $q->bindValue(':' . $name, $row[$name]);
				$q->bindValue(':more', $row['hits'], PDO::PARAM_INT);
				$q->bindValue(':latest', $row['last'], PDO::PARAM_INT);
				$q->execute() or error(db_error($q));
			}
			query('COMMIT');
			imgboard_server_log_prune();
		}
		imgboard_setting_set('server_log_at', $at . ' ' . $begins);
	} finally {
		fclose($f);
		$lock = prepare('SELECT RELEASE_LOCK(:k)');
		$lock->bindValue(':k', 'server_log_' . md5(__DIR__));
		$lock->execute();
	}
}

function imgboard_server_log_prune(): void {
	foreach (IMGBOARD_SERVER_LOG_DAYS as $kind => $days) {
		$q = query("SELECT `last` FROM ``imgboard_server_log`` WHERE `kind` = '$kind' ORDER BY `last` DESC LIMIT 1 OFFSET " . IMGBOARD_SERVER_LOG_MAX) or error(db_error());
		$before = max(time() - $days * 86400, (int)$q->fetchColumn());
		query("DELETE FROM ``imgboard_server_log`` WHERE `kind` = '$kind' AND `last` <= $before") or error(db_error());
	}
}

// fp.php calls this on page views, so lines are kept even when no staff member looks for days.
function imgboard_server_log_tick(): void {
	if (time() - (int)imgboard_setting_get('server_log_time', '0') < 60) return;
	imgboard_setting_set('server_log_time', (string)time());
	imgboard_server_log_read();
}

/* ---- Banishing ----------------------------------------------------------- */

// Why an address must not be banished, or ''. $range is the address itself or its network.
function imgboard_banish_refusal(string $ip, string $range): string {
	$bin = @inet_pton($ip);
	if ($bin === false) return 'no address';
	// Tor and I2P visitors have a made-up private address of their own. Any other private address
	// belongs to the server or its network, and blocking it could close the site to everyone.
	if (!preg_match('/^fdd[01]:/', $ip) && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return 'the server\'s own network';
	$staff = array_keys(imgboard_fp_staff_ids()['ips']);
	$staff[] = (string)($_SERVER['REMOTE_ADDR'] ?? '');
	foreach ($staff as $address) {
		$address = (string)$address;
		if (imgboard_client_key($address) === imgboard_client_key($ip) || imgboard_ip_blocked($address, [$range])) return 'used by staff';
	}
	return '';
}

// The network around an address: /24 for IPv4, /48 for IPv6.
function imgboard_ip_network(string $ip): string {
	$bin = (string)inet_pton($ip);
	$keep = strlen($bin) === 4 ? 3 : 6;
	return inet_ntop(str_pad(substr($bin, 0, $keep), strlen($bin), "\0")) . '/' . ($keep * 8);
}

// Put one offender away in every chosen way. $how: block, ban, type, devices, network, length, reason.
// Returns how many device hashes were left alone because many visitors share them.
function imgboard_banish(string $ip, array $rows, array $how): int {
	$shared = 0;
	$range = $how['network'] ? imgboard_ip_network($ip) : imgboard_client_key($ip);

	if ($how['ban']) {
		$ban_id = 0;
		foreach (Bans::find($ip, '', false, null, false) as $b) {
			if (empty($b['board']) && empty($b['expires']) && !$how['network']) { $ban_id = (int)$b['id']; break; }
		}
		// Already banned for good: that ban gets the type and the devices.
		$ban_id = $ban_id ?: (int)Bans::new_ban($range, $how['reason'], $how['length'], false);
		if ($how['type'] !== null) imgboard_ban_set_type($ban_id, $how['type']);
		if ($how['devices']) {
			$staff = imgboard_fp_staff_ids()['cookies'];
			$who = [];
			foreach ($rows as $row) {
				if (isset($staff[$row['cookie_id']]) || $row['cookie_id'] . $row['device'] === '') continue;
				$who[$row['cookie_id'] . ':' . $row['device']] = ['cookie_id' => $row['cookie_id'], 'fp_hash' => $row['device'], 'ip' => $ip];
			}
			foreach (imgboard_fp_keys_at($ip) as $key) $who[':' . $key] = ['fp_hash' => $key, 'ip' => $ip];
			foreach ($who as $identity) imgboard_fp_ban_capture($ban_id, $identity, true);
		}
	}

	if ($how['block']) {
		$list = imgboard_setting_get('ip_blocklist', '');
		$known = imgboard_ip_blocklist();
		$new = array_diff(array_unique([$ip, $range]), $known);
		$note = trim(mb_substr(preg_replace('/[\s#]+/u', ' ', $how['reason']), 0, 100));
		$note = ($note === '' ? '' : $note . ', ') . 'server log';
		if (count($known) + count($new) > 5000) error('The IP blocklist is full. Remove old entries on the Blocks page first.');
		if ($new) {
			imgboard_ipblock_save($list . "\n" . implode("\n", array_map(fn($e) => "$e # $note", $new)));
			modLog('Blocked ' . implode(' and ', array_map(fn($e) => utf8tohtml($e), $new)) . ' from every page (server log)');
		}
		if ($how['devices']) {
			$keys = array_merge(array_column($rows, 'cookie_id'), array_column($rows, 'device'), imgboard_fp_keys_at($ip));
			$keys = array_unique(array_filter(array_map('strval', $keys), 'strlen'));
			$many = array_filter($keys, 'imgboard_fp_is_shared');
			$shared = count($many);
			$added = imgboard_fp_block_add(array_diff($keys, $many), $note, $GLOBALS['mod']['username'] ?? null);
			if ($added) modLog("Blocked $added fingerprint" . ($added === 1 ? '' : 's') . ' seen at ' . utf8tohtml($ip) . ' from every page (server log)');
		}
	}
	return $shared;
}

/* ---- ?/server-red-logs and ?/server-yellow-logs --------------------------- */

function mod_server_log(Context $ctx, string $kind, $page = 1) {
	global $config, $mod;
	if (!hasPermission($config['mod']['server_logs'], '*')) error($config['error']['noaccess']);
	$can = [
		'block' => $kind === 'red' && hasPermission($config['mod']['edit_ipblock'], '*'),
		'ban' => $kind === 'red' && hasPermission($config['mod']['ban'], '*') && hasPermission($config['mod']['show_ip'], '*'),
		'type' => hasPermission($config['mod']['ban_special'], '*'),
	];
	imgboard_server_log_table();
	$here = '?/' . imgboard_mod_ext("server-$kind-logs");

	if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['search'])) {
		$find = is_string($_POST['find'] ?? null) ? trim($_POST['find']) : '';
		header('Location: ' . $here . ($find === '' ? '' : '&find=' . rawurlencode($find)), true, $config['redirect_http']);
		return;
	}
	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		$ids = array_slice(array_filter(array_map('intval', array_filter((array)($_POST['row'] ?? []), 'is_scalar'))), 0, IMGBOARD_SERVER_LOG_PAGE);
		if (!$ids) error('Tick at least one line first.');
		$ids = implode(',', $ids);

		if (isset($_POST['delete'])) {
			$q = query("DELETE FROM ``imgboard_server_log`` WHERE `kind` = '$kind' AND `id` IN ($ids)") or error(db_error());
			modLog('Deleted ' . $q->rowCount() . " line(s) from the server $kind log");
			header('Location: ' . $here, true, $config['redirect_http']);
			return;
		}
		if ($kind !== 'red') error($config['error']['noaccess']);
		$text = fn(string $name) => is_string($_POST[$name] ?? null) ? trim($_POST[$name]) : '';
		$how = [
			'block' => $can['block'] && !empty($_POST['block']), 'ban' => $can['ban'] && !empty($_POST['ban']),
			'type' => $can['type'] ? $text('ban_type') : null, 'devices' => !empty($_POST['devices']), 'network' => !empty($_POST['network']),
			'length' => $text('length'), 'reason' => $text('reason'),
		];
		if (!$how['block'] && !$how['ban']) error('Tick at least one way to banish them.');
		if ($how['ban'] && $how['length'] !== '' && Bans::parse_length($how['length']) === false) {
			error('Write the ban length like 2d, 1w3d or 6 months, or leave it empty for a permanent ban.');
		}
		$q = query("SELECT * FROM ``imgboard_server_log`` WHERE `kind` = 'red' AND `id` IN ($ids)") or error(db_error());
		$by_ip = [];
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $by_ip[$row['ip']][] = $row;
		$done = $shared = 0;
		$skipped = [];
		foreach ($by_ip as $ip => $rows) {
			$ip = (string)$ip;
			$no = imgboard_banish_refusal($ip, $how['network'] && @inet_pton($ip) !== false ? imgboard_ip_network($ip) : $ip);
			if ($no !== '') { $skipped[$no] = ($skipped[$no] ?? 0) + 1; continue; }
			$shared += imgboard_banish($ip, $rows, $how);
			$done++;
		}
		$said = [];
		foreach ($skipped as $no => $n) $said[] = "$n left alone ($no)";
		if ($shared) $said[] = "$shared fingerprint" . ($shared === 1 ? '' : 's') . ' not blocked (many visitors have the same one)';
		setcookie('server_log_said', $done . ' banished' . ($said ? ', ' . implode(', ', $said) : ''), [
			'expires' => time() + 60, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => \Vichan\Functions\Net\is_connection_secure(true),
		]);
		header('Location: ' . $here, true, $config['redirect_http']);
		return;
	}

	$said = is_string($_COOKIE['server_log_said'] ?? null) ? $_COOKIE['server_log_said'] : '';
	if ($said !== '') setcookie('server_log_said', '', ['expires' => 1, 'path' => '/']);

	imgboard_server_log_read(8 * 1048576);
	$find = is_string($_GET['find'] ?? null) ? mb_substr(trim($_GET['find']), 0, 100) : '';
	$page = max(1, (int)$page);
	$where = "`kind` = '$kind'" . ($find === '' ? '' : ' AND CONCAT_WS(\' \', `ip`, `cookie_id`, `device`, `why`, `request`, `agent`, `status`) LIKE :find');
	$ask = function (string $sql) use ($find) {
		$q = prepare($sql);
		if ($find !== '') $q->bindValue(':find', '%' . addcslashes($find, '\\%_') . '%');
		$q->execute() or error(db_error($q));
		return $q;
	};
	$total = (int)$ask("SELECT COUNT(*) FROM ``imgboard_server_log`` WHERE $where")->fetchColumn();
	$rows = $ask("SELECT * FROM ``imgboard_server_log`` WHERE $where ORDER BY `last` DESC, `id` DESC LIMIT "
		. IMGBOARD_SERVER_LOG_PAGE . ' OFFSET ' . (($page - 1) * IMGBOARD_SERVER_LOG_PAGE))->fetchAll(PDO::FETCH_ASSOC);

	$blocked = imgboard_ip_blocklist();
	$known = [];
	foreach ($rows as &$row) {
		$ip = $row['ip'];
		if ($ip !== '' && !isset($known[$ip])) {
			$ban = '';
			foreach (Bans::find($ip, '', false, null, false) as $b) {
				if (empty($b['board']) && (empty($b['expires']) || (int)$b['expires'] >= time())) { $ban = (int)$b['id']; break; }
			}
			$known[$ip] = ['cip' => cloak_ip($ip), 'blocked' => imgboard_ip_blocked($ip, $blocked), 'ban' => $ban,
				'type' => $ban === '' ? '' : imgboard_ban_type($ban), 'keys' => $kind === 'red' ? array_map('strval', array_keys(imgboard_fp_seen_at($ip))) : []];
		}
		$row['at'] = $known[$ip] ?? null;
		// The browser that sent this line first, then others seen at the address.
		$own = imgboard_fp_key($row['device'], $row['cookie_id']);
		$row['own'] = $own;
		$row['keys'] = array_values(array_diff($row['at']['keys'] ?? [], [$own]));
	}
	unset($row);

	mod_page($kind === 'red' ? 'Server red logs' : 'Server yellow logs', 'mod/server_log.html', [
		'kind' => $kind, 'rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => max(1, (int)ceil($total / IMGBOARD_SERVER_LOG_PAGE)),
		'find' => $find, 'can' => $can, 'said' => $said, 'days' => IMGBOARD_SERVER_LOG_DAYS[$kind], 'found_file' => is_readable(imgboard_server_log_file()),
		'token' => make_secure_link_token("server-$kind-logs"),
	], $mod);
}
