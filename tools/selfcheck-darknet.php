<?php
// Self-check for inc/darknet.php: reading the lists, and which links count as darknet links.
// Run: docker compose exec -T -u www-data -w /var/www php php tools/selfcheck-darknet.php
define('TINYBOARD', 1);
$config = ['cache' => ['enabled' => false]];
$inc = is_file(__DIR__ . '/../inc/darknet.php') ? __DIR__ . '/../inc' : '/var/www/inc';
require "$inc/mod/pending.php";
require "$inc/darknet.php";
function remove_modifiers($b) { return $b ? preg_replace('@<tinyboard ([\w\s]+)>(.+?)</tinyboard>@usm', '', $b) : null; }

$fail = 0;
function chk($cond, $msg) { global $fail; if (!$cond) { echo "FAIL $msg\n"; $fail++; } }
$hits = fn(string $text, array $more = []) => imgboard_post_darknet_links(['body' => $text, 'body_nomarkup' => $text] + $more);

$v3 = str_repeat('abcdefgh', 7);
$key = str_repeat('aB3-', 10) . 'xyz';
$nym = fn($n) => substr(str_repeat('3uWnmh36CFAppz4DdBg9WTdSHjyzXFK5', 2), 0, $n);
foreach ([
	'onion' => "$v3.onion", 'onion with path' => "http://$v3.onion/x", 'subdomain' => "www.$v3.onion", 'hidden dot' => "{$v3}[.]onion", 'port' => "$v3.onion:8080/a",
	'onion gateway' => "https://$v3.onion.ly/", 'old onion gateway' => 'https://abcdefghijklmnop.onion.ws', 'tor2web' => "https://$v3.tor2web.org/",
	'i2p' => 'stats.i2p', 'b32' => "abcd.b32.i2p", 'i2p gateway' => 'http://abcd.b32.i2p.to/', 'loki' => "http://$v3.loki", 'session node' => 'x.snode',
	'gns' => 'http://site.gnu/', 'gns key' => 'abc.zkey', 'gnunet uri' => 'gnunet://fs/chk/ABC.DEF.12', 'namecoin' => 'http://site.bit', 'namecoin path' => 'site.bit/page',
	'zeronet' => 'http://127.0.0.1:43110/1HeLLo4uzjaLetFx6NH3PMwFP3qbRbTf3D', 'zero uri' => 'zero://1HeLLo4uzjaLetFx6NH3PMwFP3qbRbTf3D',
	'hyphanet' => "USK@$key,$key,AQACAAE/site/1/", 'hyphanet through a node' => "http://127.0.0.1:8888/SSK@$key,$key,AQACAAE/x", 'hyphanet word key' => 'KSK@gpl.txt',
	'nym client' => $nym(44) . '.' . $nym(43) . '@' . $nym(44), 'yggdrasil' => 'http://[200:1234:5678::1]/', 'yggdrasil subnet' => 'http://[300:12ab::5]:80/', 'cjdns' => 'http://[fc12:3456::1]/',
] as $name => $text) chk($hits("look at $text now") !== [], "should be refused: $name [$text]");
chk($hits('hi', ['embed' => "https://$v3.onion/v"]) !== [], 'embed');
chk($hits('hi', ['subject' => 'stats.i2p']) !== [], 'subject');

foreach (['I like onion. I also like rings', 'peel the onion.then cry', 'https://www.i2p.net/en/', 'https://geti2p.net', 'https://www.torproject.org/', 'https://nym.com/docs', 'https://gnunet.org',
	'call process.exit(1) here', 'just a little.bit more', 'https://example.com/a.onion-soup', 'GNUnet, Lokinet and Freenet are networks', 'http://127.0.0.1:8888/', 'http://[2001:db8::1]/', 'http://[fd00::1]/',
	'mail me@example.com', 'https://onion.com/news', 'https://red.onion.recipes/soup', '>>123', 'loki is a god', 'https://example.com/?q=stats.i2p.html', 'gnu.org/software'] as $text) {
	chk($hits($text) === [], "should pass: $text " . json_encode($hits($text)));
}

chk(imgboard_darknet_parse_tor_list("171.25.193.25\n80.67.167.81\n\njunk\n10.0.0.1\n127.0.0.1\n") === ['171.25.193.25', '80.67.167.81'], 'tor list: public addresses only');
chk(imgboard_darknet_parse_tor_list('<html>busy</html>') === [], 'an error page gives nothing');
$relay = ['relays' => [['exit_addresses' => ['171.25.193.25'], 'or_addresses' => ['171.25.193.20:443', '[2001:67C:289c::25]:80']], ['or_addresses' => ['80.67.167.81:9001']], []]];
chk(imgboard_darknet_parse_onionoo(json_encode($relay)) === ['171.25.193.25', '171.25.193.20', '2001:67c:289c::25', '80.67.167.81'], 'onionoo: both kinds of address, written like nginx does');
$node = fn($ips, $nr, $ipr) => ['description' => ['host_information' => ['ip_address' => $ips], 'declared_role' => ['mixnode' => true, 'exit_nr' => $nr, 'exit_ipr' => $ipr]]];
$body = json_encode(['data' => [$node(['192.253.211.18'], false, false), $node(['171.25.193.25', '192.168.1.1'], true, false), $node(['80.67.167.81'], false, true),
	$node(['1.1.1.1', '1.1.1.2', '1.1.1.3', '1.1.1.4', '1.1.1.5', '1.1.1.6'], true, true), ['description' => null], []]]);
chk(imgboard_darknet_parse_nym($body) === ['171.25.193.25', '80.67.167.81', '1.1.1.1', '1.1.1.2', '1.1.1.3', '1.1.1.4'], 'nym: exits only, a few addresses per node');
chk(imgboard_darknet_parse_nym('no json') === [] && imgboard_darknet_parse_onionoo('{}') === [] && imgboard_darknet_parse_nym('{"data":"x"}') === [], 'junk gives nothing');

foreach (['23.128.248.7', '2602:fc05:12::1', 'fdd1::5', '201::1', '3ff::1', 'fc00::1'] as $ip) chk(imgboard_ip_blocked($ip, IMGBOARD_DARKNET_RANGES), "$ip is in a range");
foreach (['23.128.249.7', '8.8.8.8', 'fdd0::5', 'fd00::1', '2001:db8::1', '400::1', '127.0.0.1'] as $ip) chk(!imgboard_ip_blocked($ip, IMGBOARD_DARKNET_RANGES), "$ip is in no range");

$conf = @file_get_contents("$inc/../docker/nginx/vichan.conf");
if ($conf) foreach (IMGBOARD_DARKNET_RANGES as $range) chk(strpos($conf, "$range 1;") !== false, "nginx has $range too");

echo $fail ? "$fail darknet check(s) failed\n" : "all darknet checks passed\n";
exit($fail ? 1 : 0);
