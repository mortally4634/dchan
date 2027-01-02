<?php
/*
 *  update-vpn-lists.php - refresh the VPN/proxy/datacenter IP set used by the
 *  ?/Blocks "VPN / proxy blocking" panic mode.
 *
 *  Sources (all freely reusable, credited):
 *    - Joe12387/open-source-vpn-ip-lists  (CC0 1.0, public domain) - per-provider
 *      VPN exit IPs, one plain IP per line.
 *      https://github.com/Joe12387/open-source-vpn-ip-lists
 *    - X4BNet/lists_vpn  (MIT, (c) 2026 X4B / Mathew Heard) - known VPN networks and
 *      datacenter / hosting networks, in CIDR form. Upstream ASN data from IPLocate
 *      is CC BY-SA 4.0.  https://github.com/X4BNet/lists_vpn
 *
 *  IPv4 single IPs and CIDRs are merged into one minimal, non-overlapping set of
 *  ranges in imgboard_vpn_net (fast indexed predecessor lookup). IPv6 single IPs go
 *  in imgboard_vpn_ip (exact match).
 *
 *  Also refreshes the darknet exit lists (Tor, Nym): see inc/darknet.php.
 *
 *  Run from the web root as the web user, e.g.:
 *     docker compose exec -T -u www-data php php tools/update-vpn-lists.php
 *  (A nightly cron already runs this on the live servers.)
 */

require 'inc/bootstrap.php';

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

// The darknet lists (inc/darknet.php) first: they do not depend on the VPN lists below.
foreach (imgboard_darknet_update() as $network => $count) {
	echo "darknet:$network: " . ($count ?? 'download failed') . "\n";
}

// source key => [url, is_cidr]
$sources_def = [];
$joe = 'https://raw.githubusercontent.com/Joe12387/open-source-vpn-ip-lists/master/';
foreach (['airvpn', 'ivpn', 'mullvad', 'nordvpn', 'ovpn', 'pia', 'protonvpn', 'riseupvpn', 'surfshark', 'windscribe'] as $p)
	$sources_def['joe:' . $p] = [$joe . $p . '.txt', false];
$x4b = 'https://raw.githubusercontent.com/X4BNet/lists_vpn/master/output/';
$sources_def['x4bnet:vpn']        = [$x4b . 'vpn/ipv4.txt', true];
$sources_def['x4bnet:datacenter'] = [$x4b . 'datacenter/ipv4.txt', true];

function vpn_fetch(string $url): ?string {
	if (function_exists('curl_init')) {
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_TIMEOUT        => 60,
			CURLOPT_USERAGENT      => 'dchan-vpn-list-updater',
		]);
		$body = curl_exec($ch);
		$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		return ($body !== false && $code >= 200 && $code < 300) ? $body : null;
	}
	$body = @file_get_contents($url);
	return $body === false ? null : $body;
}

imgboard_vpn_table();

$last = json_decode((string)imgboard_setting_get('vpn_lists_meta', ''), true) ?: [];
$bad = []; // sources we had last time that now failed, or sent much less

$intervals = []; // list of [start_u32, end_u32] for IPv4
$ipv6      = []; // ipv6-binary => source key
$sources   = []; // source key => parsed-entry count

foreach ($sources_def as $key => $def) {
	list($url, ) = $def;
	$body = vpn_fetch($url);
	if ($body === null) { fwrite(STDERR, "WARN: failed to fetch $key ($url)\n"); if (isset($last['sources'][$key])) $bad[] = $key; continue; }
	$n = 0;
	foreach (preg_split('/[\r\n]+/', $body) as $line) {
		$line = trim($line);
		if ($line === '' || $line[0] === '#') continue;
		$prefix = null;
		if (strpos($line, '/') !== false) { list($line, $pfx) = explode('/', $line, 2); $prefix = (int)$pfx; }
		$bin = @inet_pton($line);
		if ($bin === false) continue;
		if (strlen($bin) === 4) {
			$u = unpack('N', $bin)[1]; // 0 .. 2^32-1
			if ($prefix === null) { $start = $u; $end = $u; }
			else {
				if ($prefix < 0 || $prefix > 32) continue;
				$size  = 1 << (32 - $prefix);       // fits in a 64-bit PHP int
				$start = intdiv($u, $size) * $size; // align down to the network address
				$end   = $start + $size - 1;
			}
			$intervals[] = [$start, $end];
			$n++;
		} elseif (strlen($bin) === 16) {
			// IPv6: keep single hosts only (no v6 CIDR support in the range table yet).
			if ($prefix === null || $prefix === 128) { if (!isset($ipv6[$bin])) $ipv6[$bin] = $key; $n++; }
		}
	}
	$sources[$key] = $n;
	echo "$key: $n\n";
	if ($n < ($last['sources'][$key] ?? 0) / 2) $bad[] = $key;
}

// The old list, a few days old, is better than a new one with holes. After a week the source is probably gone for good.
if ($bad && ($last['updated'] ?? 0) > time() - 7 * 86400) {
	fwrite(STDERR, 'Kept the present list, because of: ' . implode(', ', $bad) . ".\n");
	exit(1);
}
if (!$intervals && !$ipv6) { fwrite(STDERR, "No IPs fetched; leaving the tables unchanged.\n"); exit(1); }

// Merge IPv4 intervals into a minimal, non-overlapping, sorted set.
usort($intervals, function ($a, $b) { return $a[0] <=> $b[0] ?: $a[1] <=> $b[1]; });
$merged = [];
foreach ($intervals as $iv) {
	$m = count($merged);
	if ($m === 0 || $iv[0] > $merged[$m - 1][1] + 1) {
		$merged[] = $iv;
	} elseif ($iv[1] > $merged[$m - 1][1]) {
		$merged[$m - 1][1] = $iv[1];
	}
}
$addresses = 0;
foreach ($merged as $iv) $addresses += ($iv[1] - $iv[0] + 1);

global $pdo;
query('SELECT 1'); // force the PDO connection open (imgboard_vpn_table() may no-op on a DDL cache hit)
$pdo->beginTransaction();
query("DELETE FROM ``imgboard_vpn_net``") or error(db_error());
query("DELETE FROM ``imgboard_vpn_ip``")  or error(db_error());

// Batched multi-row inserts for the ranges (tens of thousands of rows).
$total = count($merged);
for ($i = 0; $i < $total; $i += 1000) {
	$slice = array_slice($merged, $i, 1000);
	$ph = []; $vals = [];
	foreach ($slice as $iv) {
		$ph[]   = '(?,?,?)';
		$vals[] = pack('N', $iv[0]);
		$vals[] = pack('N', $iv[1]);
		$vals[] = 'vpn';
	}
	$st = prepare("INSERT INTO ``imgboard_vpn_net`` (`start_ip`,`end_ip`,`source`) VALUES " . implode(',', $ph));
	$st->execute($vals) or error(db_error($st));
}

if ($ipv6) {
	$ins6 = prepare("INSERT INTO ``imgboard_vpn_ip`` (`ip`,`source`) VALUES (:ip,:src)");
	foreach ($ipv6 as $bin => $src) {
		$ins6->bindValue(':ip', $bin);
		$ins6->bindValue(':src', $src);
		$ins6->execute() or error(db_error($ins6));
	}
}
$pdo->commit();

imgboard_setting_set('vpn_lists_meta', json_encode([
	'updated'   => time(),
	'total'     => $total + count($ipv6),
	'nets'      => $total,
	'ipv6'      => count($ipv6),
	'addresses' => $addresses,
	'sources'   => $sources,
]));

echo 'Loaded ' . $total . ' merged IPv4 ranges (~' . number_format($addresses) . ' addresses) + ' . count($ipv6) . " IPv6 IPs.\n";
if ($bad) echo 'Without, or with less from: ' . implode(', ', $bad) . ".\n";
