<?php
// Self-check for the server log pages (inc/server-log.php): which lines are kept, and how they read.
// Run: docker compose exec -T -u www-data -w /var/www php php tools/selfcheck-serverlog.php
define('TINYBOARD', 1);
$inc = is_file(__DIR__ . '/../inc/server-log.php') ? __DIR__ . '/../inc' : '/var/www/inc';
preg_match('/^function imgboard_visitor_ids.*?^}\r?\n/ms', file_get_contents("$inc/mod/pending.php"), $f);
eval($f[0]);
require "$inc/server-log.php";

$fail = 0;
function chk($cond, $msg) { global $fail; if (!$cond) { echo "FAIL $msg\n"; $fail++; } }
$web = fn(array $over) => imgboard_server_log_parse(json_encode($over + ['t' => '1798700930.034', 'why' => '', 'ip' => '1.2.3.4',
	'q' => 'GET / HTTP/1.1', 's' => '403', 'r' => '', 'a' => 'Firefox', 'u' => '', 'f' => '']));

$r = $web(['why' => 'looked for secret files', 's' => '404', 'u' => str_repeat('ab', 16), 'f' => 'deadbeef12345678']);
chk($r['kind'] === 'red' && $r['why'] === 'looked for secret files' && $r['device'] === 'deadbeef12345678' && $r['time'] === 1798700930, 'an attack is red, with its device');
chk($web([])['kind'] === 'yellow' && $web([])['why'] === 'refused', 'a refusal is yellow');
chk($web(['u' => "x' OR 1", 'f' => '<b>'])['cookie_id'] === '' && $web(['f' => '<b>'])['device'] === '', 'made-up cookies are dropped');
chk($web(['ip' => 'nonsense'])['ip'] === '', 'a bad address is dropped');
chk($web(['a' => "a\x1b[31m\u{202e}b"])['agent'] === 'a\u{1b}[31m\u{202e}b', 'control characters are spelled out');
chk($web(['t' => '1798700999.1'])['sig'] === $web([])['sig'] && $web(['ip' => '1.2.3.5'])['sig'] !== $web([])['sig'], 'repeats count as one line');
chk(imgboard_server_log_parse('{"t":') === null && imgboard_server_log_parse('') === null && imgboard_server_log_parse('#0 {main}') === null, 'broken lines are skipped');
chk(mb_strlen($web(['q' => str_repeat("\u{e9}", 5000)])['request']) === 1000, 'long requests are cut');

$e = '2026/12/31 01:04:04 [error] 12#12: *34 ';
$tail = ', client: 5.6.7.8, server: vichan, request: "GET /x.php?a=$1 HTTP/1.1", upstream: "fastcgi://1:9000"';
$r = imgboard_server_log_parse($e . "FastCGI sent in stderr: \"PHP message: boom\n#0 {main}\" while reading" . $tail);
chk($r['why'] === 'PHP error' && $r['ip'] === '5.6.7.8' && strpos($r['request'], 'GET /x.php?a=$1') !== false && strpos($r['request'], 'upstream') === false, 'a PHP error over several lines');
chk($r['time'] === gmmktime(1, 4, 4, 12, 31, 2026), 'its time is UTC');
foreach (['limiting requests, excess: 30.1 by zone "pages_ip"', 'client intended to send too large body: 9 bytes', 'recv() failed (104: Connection reset by peer)',
	'FastCGI sent in stderr: "Primary script unknown" while reading'] as $noise) chk(imgboard_server_log_parse($e . $noise . $tail) === null, "skipped: $noise");

chk(imgboard_ip_network('1.2.3.4') === '1.2.3.0/24' && imgboard_ip_network('2001:db8:1:2::3') === '2001:db8:1::/48', 'networks');

echo $fail ? "FAILED $fail\n" : "all server log checks passed\n";
exit($fail ? 1 : 0);
