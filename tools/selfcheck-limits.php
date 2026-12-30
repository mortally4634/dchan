<?php
// Self-check for who counts as one visitor (inc/limits.php).
// Run: docker compose exec -T -u www-data -w /var/www php php tools/selfcheck-limits.php
define('TINYBOARD', 1);
require __DIR__ . '/../inc/limits.php';

$fail = 0;
function chk($cond, $msg) { global $fail; if (!$cond) { echo "FAIL $msg\n"; $fail++; } }

$net = '2a01:4f8:1:2::/64';
foreach (['2a01:4f8:1:2::1', '2a01:4f8:1:2:ffff:ffff:ffff:ffff', '2A01:04F8:0001:0002:0:0:0:9'] as $ip) {
	chk(imgboard_client_key($ip) === $net, "$ip belongs to $net: " . imgboard_client_key($ip));
}
chk(imgboard_client_key($net) === $net, 'a stored key stays the same');
chk(imgboard_client_key('2a01:4f8:1:3::1') !== $net, 'the next /64 is somebody else');
// Exact address: IPv4, the made-up Tor/I2P addresses, local addresses and junk.
foreach (['1.2.3.4', 'fdd0::1:2:3:4', 'fdd1::9', 'fe80::1', '::1', '::ffff:1.2.3.4', 'junk', 'a:b', ''] as $ip) {
	chk(imgboard_client_key($ip) === $ip, "[$ip] keeps its exact address");
}
list($lo, $hi) = imgboard_client_range('2a01:4f8:1:2::77');
chk(inet_ntop($lo) === '2a01:4f8:1:2::' && inet_ntop($hi) === '2a01:4f8:1:2:ffff:ffff:ffff:ffff', 'range of a /64');
chk(imgboard_client_range('1.2.3.4') === [inet_pton('1.2.3.4'), inet_pton('1.2.3.4')], 'range of one IPv4 address');

echo $fail ? "FAILED $fail\n" : "all visitor-limit checks passed\n";
