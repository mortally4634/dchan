<?php
/*
 *  update-vpn-lists.php - refresh the VPN/proxy IP set used by the ?/Blocks
 *  "VPN / proxy blocking" panic mode.
 *
 *  Downloads the per-provider IP lists from the public-domain (CC0 1.0) project
 *  Joe12387/open-source-vpn-ip-lists
 *  (https://github.com/Joe12387/open-source-vpn-ip-lists), one plain IP per line,
 *  and loads them into the imgboard_vpn_ip table (exact match). Attribution:
 *  IP data aggregated by Joe12387 from first-party provider data, released CC0 1.0.
 *
 *  Run from the web root as the web user, e.g.:
 *     docker compose exec -T -u www-data -w /var/www php php tools/update-vpn-lists.php
 *  Cron it (daily/weekly) to stay current.
 */

require 'inc/bootstrap.php';

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$base  = 'https://raw.githubusercontent.com/Joe12387/open-source-vpn-ip-lists/master/';
$files = ['airvpn', 'ivpn', 'mullvad', 'nordvpn', 'ovpn', 'pia', 'protonvpn', 'riseupvpn', 'surfshark', 'windscribe'];

function vpn_fetch(string $url): ?string {
	if (function_exists('curl_init')) {
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_TIMEOUT        => 30,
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

$all     = []; // ip-binary => source name (first file that supplied it)
$sources = []; // source name => new-IP count
foreach ($files as $name) {
	$body = vpn_fetch($base . $name . '.txt');
	if ($body === null) { fwrite(STDERR, "WARN: failed to fetch $name\n"); continue; }
	$n = 0;
	foreach (preg_split('/[\r\n]+/', $body) as $line) {
		$line = trim($line);
		if ($line === '' || $line[0] === '#') continue;
		$bin = @inet_pton($line);
		if ($bin === false) continue;
		if (!isset($all[$bin])) { $all[$bin] = $name; $n++; }
	}
	$sources[$name] = $n;
	echo "$name: $n new\n";
}

if (!$all) { fwrite(STDERR, "No IPs fetched; leaving the table unchanged.\n"); exit(1); }

global $pdo;
query('SELECT 1'); // force the PDO connection open (imgboard_vpn_table() may no-op on a DDL cache hit)
$pdo->beginTransaction();
query("DELETE FROM ``imgboard_vpn_ip``") or error(db_error());
$ins   = prepare("INSERT INTO ``imgboard_vpn_ip`` (`ip`, `source`) VALUES (:ip, :src)");
$count = 0;
foreach ($all as $bin => $src) {
	$ins->bindValue(':ip', $bin);
	$ins->bindValue(':src', $src);
	$ins->execute() or error(db_error($ins));
	$count++;
}
$pdo->commit();

imgboard_setting_set('vpn_lists_meta', json_encode([
	'updated' => time(),
	'total'   => $count,
	'sources' => $sources,
]));

echo "Loaded $count VPN/proxy IPs into imgboard_vpn_ip.\n";
