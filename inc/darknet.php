<?php
/*
 *  Darknets: who is refused while the block at ?/tor-i2p is on, and which links count as darknet links.
 *
 *  A visitor can only be recognised when their network has exits to the normal web and it is known
 *  where those are. Tor and Nym publish theirs, I2P has one big outproxy. GNUnet, Hyphanet (Freenet),
 *  ZeroNet and Lokinet have no exits or no list of them, so only links to them can be refused.
 *
 *  tools/update-vpn-lists.php refreshes the lists every night. Each address gets a flag file, so that
 *  nginx refuses it on the static pages too (docker/nginx/vichan.conf).
 */
defined('TINYBOARD') or exit;

// Networks with fixed ranges. Keep the same list in docker/nginx/vichan.conf.
const IMGBOARD_DARKNET_RANGES = [
	'23.128.248.0/24', '204.197.171.0/24', '2602:fc05::/40', // I2P: StormyCloud, AS400226 (stat.ripe.net, 2027-01-01)
	'fdd1::/16',  // I2P: our own front door (docker/nginx/onion.conf)
	'200::/7',    // Yggdrasil
	'fc00::/8',   // cjdns / Hyperboria
];

// Fewer addresses than this means the download went wrong, and the old list stays.
const IMGBOARD_DARKNET_MIN = ['tor' => 200, 'nym' => 50];
const IMGBOARD_DARKNET_MAX = 20000;
// A list that could not be refreshed for this long is dropped: the addresses have new owners by then.
const IMGBOARD_DARKNET_MAX_AGE = 14 * 86400;

/* ---- The lists ---------------------------------------------------------- */

function imgboard_darknet_table(): void {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_darknet_ip`` (
		`ip` varchar(45) CHARACTER SET ascii NOT NULL,
		`network` varchar(10) CHARACTER SET ascii NOT NULL,
		PRIMARY KEY (`network`, `ip`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
}

// Public addresses only, written the way nginx writes them.
function imgboard_darknet_clean(array $ips): array {
	$out = [];
	foreach ($ips as $ip) {
		if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) continue;
		$out[inet_ntop(inet_pton($ip))] = true;
	}
	return array_map('strval', array_keys($out));
}

function imgboard_darknet_rows(string $json, string $key): array {
	$rows = json_decode($json, true)[$key] ?? [];
	return is_array($rows) ? array_filter($rows, 'is_array') : [];
}

// https://check.torproject.org/torbulkexitlist : one address per line.
function imgboard_darknet_parse_tor_list(string $body): array {
	return imgboard_darknet_clean(preg_split('/\s+/', $body, -1, PREG_SPLIT_NO_EMPTY));
}

// Onionoo: also has the IPv6 addresses, which the list above lacks.
function imgboard_darknet_parse_onionoo(string $body): array {
	$ips = [];
	foreach (imgboard_darknet_rows($body, 'relays') as $relay) {
		foreach ((array)($relay['exit_addresses'] ?? []) as $ip) $ips[] = $ip;
		foreach ((array)($relay['or_addresses'] ?? []) as $addr) $ips[] = trim((string)preg_replace('/:\d+$/', '', (string)$addr), '[]');
	}
	return imgboard_darknet_clean($ips);
}

// Nodes that let traffic out to the normal web. Operators fill in their own addresses, so only a
// few are taken from each node.
function imgboard_darknet_parse_nym(string $body): array {
	$ips = [];
	foreach (imgboard_darknet_rows($body, 'data') as $node) {
		$d = $node['description'] ?? [];
		if (empty($d['declared_role']['exit_nr']) && empty($d['declared_role']['exit_ipr'])) continue;
		$ips = array_merge($ips, array_slice((array)($d['host_information']['ip_address'] ?? []), 0, 4));
	}
	return imgboard_darknet_clean($ips);
}

function imgboard_darknet_sources(): array {
	return [
		'tor' => [
			['https://check.torproject.org/torbulkexitlist', 'imgboard_darknet_parse_tor_list'],
			['https://onionoo.torproject.org/details?flag=Exit&running=true&fields=exit_addresses,or_addresses', 'imgboard_darknet_parse_onionoo'],
		],
		'nym' => [
			['https://validator.nymtech.net/api/v1/nym-nodes/described', 'imgboard_darknet_parse_nym'],
		],
	];
}

// All downloads at the same time. url => body, null when it failed.
function imgboard_darknet_fetch(array $urls): array {
	$multi = curl_multi_init();
	$handles = $out = [];
	foreach ($urls as $url) {
		$c = curl_init($url);
		curl_setopt_array($c, [
			CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 25,
			CURLOPT_ENCODING => '', CURLOPT_USERAGENT => 'imageboard', CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_NOPROGRESS => false, CURLOPT_PROGRESSFUNCTION => fn($c, $total, $now) => $now > 30 * 1048576 ? 1 : 0,
		]);
		curl_multi_add_handle($multi, $c);
		$handles[$url] = $c;
	}
	do {
		$status = curl_multi_exec($multi, $running);
		if ($running) curl_multi_select($multi, 1);
	} while ($running && $status === CURLM_OK);
	foreach ($handles as $url => $c) {
		$body = curl_multi_getcontent($c);
		$out[$url] = curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 200 && curl_errno($c) === 0 && is_string($body) && $body !== '' ? $body : null;
		curl_multi_remove_handle($multi, $c);
	}
	return $out;
}

// network => ['count' => n, 'updated' => time of the last good download]
function imgboard_darknet_meta(): array {
	$meta = json_decode(imgboard_setting_get('darknet_lists', ''), true);
	return is_array($meta) ? $meta : [];
}

// Refresh every list. Returns network => number of addresses, or null when the old list was kept.
function imgboard_darknet_update(): array {
	imgboard_darknet_table();
	$sources = imgboard_darknet_sources();
	$bodies = imgboard_darknet_fetch(array_column(array_merge(...array_values($sources)), 0));
	$meta = imgboard_darknet_meta();
	$result = [];
	foreach ($sources as $network => $list) {
		$ips = [];
		foreach ($list as [$url, $parse]) {
			if ($bodies[$url] !== null) $ips = array_merge($ips, $parse($bodies[$url]));
		}
		$ips = array_values(array_unique($ips));
		if (count($ips) < IMGBOARD_DARKNET_MIN[$network] || count($ips) > IMGBOARD_DARKNET_MAX) {
			$result[$network] = null;
			if (($meta[$network]['updated'] ?? 0) >= time() - IMGBOARD_DARKNET_MAX_AGE) continue;
			$ips = [];
		} else {
			$result[$network] = count($ips);
			$meta[$network]['updated'] = time();
		}
		$meta[$network]['count'] = count($ips);
		imgboard_darknet_store($network, $ips);
	}
	imgboard_setting_set('darknet_lists', json_encode($meta));
	imgboard_darknet_flags();
	return $result;
}

function imgboard_darknet_store(string $network, array $ips): void {
	global $pdo;
	query('SELECT 1'); // opens the connection
	$pdo->beginTransaction();
	$q = prepare('DELETE FROM ``imgboard_darknet_ip`` WHERE `network` = :n');
	$q->bindValue(':n', $network);
	$q->execute() or error(db_error($q));
	foreach (array_chunk($ips, 500) as $chunk) {
		$q = prepare('INSERT INTO ``imgboard_darknet_ip`` (`network`, `ip`) VALUES ' . implode(',', array_fill(0, count($chunk), '(?,?)')));
		$values = [];
		foreach ($chunk as $ip) array_push($values, $network, $ip);
		$q->execute($values) or error(db_error($q));
	}
	$pdo->commit();
}

/* ---- Refusing visitors -------------------------------------------------- */

function imgboard_darknet_flag_dir(): string {
	return imgboard_ipblock_flag_dir() . '/darknet';
}

// One file per address, and "on" for the fixed ranges. No files while the block is off.
function imgboard_darknet_flags(): void {
	$names = [];
	if (imgboard_anon_block_on()) {
		imgboard_darknet_table();
		$q = query('SELECT DISTINCT `ip` FROM ``imgboard_darknet_ip``') or error(db_error());
		$names = $q->fetchAll(PDO::FETCH_COLUMN);
		$names[] = 'on';
	}
	imgboard_flag_files(imgboard_darknet_flag_dir(), $names);
}

function imgboard_request_is_darknet(): bool {
	$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
	$bin = @inet_pton($ip);
	$dir = imgboard_darknet_flag_dir();
	if ($bin === false || !is_file("$dir/on")) return false;
	return is_file($dir . '/' . inet_ntop($bin)) || imgboard_ip_blocked($ip, IMGBOARD_DARKNET_RANGES);
}

/* ---- Links -------------------------------------------------------------- */

// Domain endings that only exist inside a darknet.
const IMGBOARD_DARKNET_TLDS = ['onion', 'i2p', 'loki', 'snode', 'zkey'];
// These are also ordinary words after a dot, so they need a scheme or a path: http://site.bit, site.bit/x
const IMGBOARD_DARKNET_WEAK_TLDS = ['gnu', 'bit', 'ygg', 'exit'];

function imgboard_darknet_host(string $url): ?string {
	$scheme = preg_match('~^[a-z][a-z0-9+.\-]*://~i', $url, $m) === 1;
	$rest = $scheme ? substr($url, strlen($m[0])) : $url;
	$host = (string)preg_replace('~[/?#].*$~s', '', $rest);
	$path = strlen($host) < strlen($rest);
	$host = strtolower((string)preg_replace('~^.*@|:\d*$~', '', $host));
	$labels = explode('.', trim($host, '.'));
	$last = end($labels);
	if (count($labels) < 2) return null;
	if (in_array($last, IMGBOARD_DARKNET_TLDS, true)) return $host;
	if (($scheme || $path) && in_array($last, IMGBOARD_DARKNET_WEAK_TLDS, true)) return $host;
	// Gateways that show a darknet site on the normal web: <name>.onion.ly, <name>.b32.i2p.to
	if (preg_match('~(?:^|\.)(?:[a-z2-7]{16}|[a-z2-7]{56})\.(?:onion|tor2web)\.~', $host) || preg_match('~\.b32\.i2p\.|(?:^|\.)i2p\.to$|(?:^|\.)tor2web\.[a-z]+$~', $host)) return $host;
	return null;
}

// Addresses that do not look like an ordinary link. $s has been through imgboard_deobfuscate().
function imgboard_darknet_addresses(string $s): array {
	static $patterns = null;
	$patterns ??= [
		'~\b(?:gnunet|zero|freenet|hyphanet|lokinet|retroshare)://[^\s<>"\']+~i',
		'~\b(?:USK|SSK|CHK)@[a-z0-9\~\-]{43},[a-z0-9\~\-]{43}~i',               // Hyphanet keys
		'~(?<![\w./\-])[\w.\-]+\.(?:' . implode('|', IMGBOARD_DARKNET_WEAK_TLDS) . ')/\w[^\s<>"\']*~iu',
		'~\bKSK@[^\s<>"\']{3,}~',
		'~\b(?:127\.0\.0\.1|localhost):43110/[^\s<>"\']+~i',                     // ZeroNet
		'~\b[1-9A-HJ-NP-Za-km-z]{43,44}\.[1-9A-HJ-NP-Za-km-z]{43,44}@[1-9A-HJ-NP-Za-km-z]{43,44}\b~', // Nym clients
		'~\[(?:0?[23][0-9a-f]{2}|fc[0-9a-f]{2}):[0-9a-f:]{2,}\]~i',              // Yggdrasil and cjdns
	];
	$out = [];
	foreach ($patterns as $p) {
		if (preg_match_all($p, $s, $m)) $out = array_merge($out, $m[0]);
	}
	return $out;
}
