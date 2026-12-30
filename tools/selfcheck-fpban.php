<?php
// Self-check for the pure parts of fingerprint banning (inc/mod/pending.php).
// Run: docker compose exec -T -u www-data -w /var/www php php tools/selfcheck-fpban.php
define('TINYBOARD', 1);
$config = ['cache' => ['enabled' => false]];
require __DIR__ . '/../inc/mod/pending.php';

$fail = 0;
function chk($cond, $msg) { global $fail; if (!$cond) { echo "FAIL $msg\n"; $fail++; } }

// network key: IPv4 /24, IPv6 /64
chk(imgboard_net_key('93.184.216.10') === '93.184.216.0/24', 'IPv4 /24');
chk(imgboard_net_key('93.184.216.255') === imgboard_net_key('93.184.216.1'), 'same /24');
chk(imgboard_net_key('93.184.217.1') !== imgboard_net_key('93.184.216.1'), 'other /24');
chk(imgboard_net_key('2a00:23c7:891d:ea01:e5f7:da55:c87c:15d5') === '2a00:23c7:891d:ea01::/64', 'IPv6 /64');
chk(imgboard_net_key('::ffff:93.184.216.10') === '93.184.216.0/24', 'IPv4-mapped address counts as IPv4');
// shared or meaningless networks never take part in device matching
foreach (['', 'junk', '127.0.0.1', '10.0.0.5', '172.18.0.4', '192.168.0.9', '::1', 'fdd0:0:0:0:1:2:3:4', 'fdd1::9', 'fe80::1', '::ffff:10.0.0.1', '100.64.0.1'] as $ip) {
	chk(imgboard_net_key($ip) === '', "no network key for [$ip]: " . imgboard_net_key($ip));
}

// identifiers: only well-formed ones are used
$uid = str_repeat('ab', 16);
chk(imgboard_visitor_ids(['imgboard_uid' => $uid, 'imgboard_fp' => 'deadbeefdeadbeef']) === [$uid, 'deadbeefdeadbeef'], 'good identifiers');
foreach ([[], ['imgboard_uid' => 'short', 'imgboard_fp' => 'xyz'], ['imgboard_uid' => $uid . "\n", 'imgboard_fp' => "deadbeef\n"],
		['imgboard_uid' => [$uid], 'imgboard_fp' => ['deadbeef']], ['imgboard_uid' => strtoupper($uid), 'imgboard_fp' => str_repeat('a', 33)]] as $bad) {
	chk(imgboard_visitor_ids($bad) === ['', ''], 'rejected identifiers: ' . json_encode($bad));
}

// two browsers on one computer share a machine key; privacy browsers and thin reports have none
$report = fn(string $ua, string $gpu, string $tz, array $more = []) => $more + ['nav' => ['userAgent' => $ua, 'hardwareConcurrency' => 8, 'maxTouchPoints' => 0],
	'screen' => ['width' => 1920, 'height' => 1080], 'locale' => ['timezone' => $tz], 'webgl' => ['unmaskedRenderer' => $gpu]];
$ff = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:140.0) Gecko/20100101 Firefox/140.0';
$cr = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';
$a = imgboard_fp_machine_key($report($ff, 'ANGLE (NVIDIA, NVIDIA GeForce GTX 980 Direct3D11), or similar', 'Asia/Kolkata'));
$b = imgboard_fp_machine_key($report($cr, 'ANGLE (NVIDIA, NVIDIA GeForce RTX 3060 (0x00002504) Direct3D11 vs_5_0 ps_5_0, D3D11)', 'Asia/Calcutta'));
chk($a !== '' && $a === $b, 'Firefox and Chrome on one computer');
chk($a !== imgboard_fp_machine_key($report($cr, 'ANGLE (Intel, Intel(R) UHD Graphics 630)', 'Asia/Calcutta')), 'another graphics maker is another computer');
chk($a !== imgboard_fp_machine_key($report($cr, 'NVIDIA GeForce', 'Europe/London')), 'another clock is another computer');
foreach ([null, [], $report($ff, '', 'UTC'), $report($ff, 'NVIDIA', 'nonsense'), $report($ff, 'NVIDIA', 'UTC', ['canvas' => ['skipped' => true]]),
		$report($ff, 'NVIDIA', 'UTC', ['timerResolution' => ['coarse' => true]]), ['nav' => 'x', 'screen' => 'y']] as $i => $c) {
	chk(imgboard_fp_machine_key($c) === '', "no machine key for report $i");
}

echo $fail ? "FAILED $fail\n" : "all fp-ban checks passed\n";
exit($fail ? 1 : 0);
