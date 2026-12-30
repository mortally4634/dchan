<?php
// Self-check for Detegrity's server side (inc/mod/dteg-insight.php): forgery tells and hints.
// Run: docker compose exec -T -u www-data -w /var/www php php tools/selfcheck-dteg.php
define('TINYBOARD', 1);
$config = ['cache' => ['enabled' => false]];
require __DIR__ . '/../inc/limits.php';
require __DIR__ . '/../inc/mod/pending.php';
require_once __DIR__ . '/../inc/mod/dteg-browser.php';
require_once __DIR__ . '/../inc/mod/dteg-insight.php';
error_reporting(E_ALL);
set_error_handler(function ($no, $msg, $file, $line) { throw new ErrorException("$msg at line $line"); });

$fail = 0;
function chk($cond, $msg) { global $fail; if (!$cond) { echo "FAIL $msg\n"; $fail++; } }

$chrome = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36';
$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 27_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/159.0 Mobile/15E148 Safari/604.1';
$c = ['nav' => ['userAgent' => $chrome]];
$stable = imgboard_fp_expected_stable($c);
$tells = fn(array $server, ?array $comp = null) => implode('; ', imgboard_fp_server_tells(imgboard_fp_expected_stable($comp ?? $c), $comp ?? $c, $server));
$good = ['HTTP_USER_AGENT' => $chrome, 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
chk($tells($good) === '', 'an honest browser has no tells: ' . $tells($good));
chk(strpos($tells(['HTTP_SEC_FETCH_SITE' => 'cross-site'] + $good), 'not sent from one of our pages') !== false, 'a report from another site');
$bare = $good; unset($bare['HTTP_SEC_FETCH_SITE']);
chk(strpos($tells($bare), 'automation: says Chrome 159') !== false, 'a script posing as Chrome');
chk($tells(['HTTP_X_FORWARDED_PROTO' => 'http'] + $bare) === '', 'plain http: browsers leave the headers out');
chk($tells(['HTTP_USER_AGENT' => $iphone] + $bare, ['nav' => ['userAgent' => $iphone]]) === '', 'Chrome on an iPhone is really Safari');
chk(imgboard_fp_trust_from(imgboard_fp_server_tells($stable, $c, $bare)) === 74, 'a missing header costs 26');

// clock against country
foreach ([['America/New_York', 'US', false], ['America/New_York', 'DE', true], ['Europe/Berlin', 'FR', false], ['Asia/Calcutta', 'IN', false],
	['Australia/Perth', 'AU', false], ['Asia/Tokyo', 'KR', false], ['Europe/London', 'NL', true], ['UTC', 'DE', false], ['Etc/GMT+5', 'DE', false],
	['', 'DE', false], ['Not/AZone', 'DE', false], ['Europe/Berlin', 'XX', false], ['Europe/Berlin', 'T1', false], ['Europe/Berlin', '', false], ['Europe/Berlin', "D\n", false]] as list($zone, $cc, $want)) {
	chk(imgboard_fp_clock_abroad($zone, $cc) === $want, "clock $zone in $cc");
}

$h = imgboard_fp_hints(['locale' => ['timezone' => 'America/Chicago'], 'nav' => ['languages' => 'en-US,en'], 'behavior' => ['rigidRhythm' => true]], ['cf-ipcountry' => 'SE', 'accept-language' => 'ru-RU,ru;q=0.9']);
chk(count($h['watch']) === 1 && count($h['info']) === 2 && strpos($h['info'][0], 'Sweden') !== false, 'three hints: ' . json_encode($h));
$h = imgboard_fp_hints(['timerResolution' => ['coarse' => true], 'locale' => ['timezone' => 'Atlantic/Reykjavik'], 'nav' => ['languages' => 'en-US'], 'behavior' => ['rigidRhythm' => true]], ['cf-ipcountry' => 'SE', 'accept-language' => 'en-US,en;q=0.5']);
chk($h === ['watch' => [], 'info' => []], 'a privacy browser gets none: ' . json_encode($h));
chk(imgboard_fp_hints([], []) === ['watch' => [], 'info' => []], 'an empty report gets none');
chk(imgboard_fp_hints(['nav' => ['languages' => ['x']], 'locale' => 'x', 'behavior' => 'x'], ['accept-language' => '*'])['watch'] === [], 'malformed parts are ignored');

// stored reports: packed, readable again, and the old form still opens
$long = json_encode(['a' => str_repeat('canvas webgl audio ', 400)]);
$config['cookies']['salt'] = 'x'; $config['secure_trip_salt'] = 'y';
$box = imgboard_fp_encrypt($long);
if (strncmp($box, 'FP', 2) === 0) { // needs the site's key
	chk(strncmp($box, 'FPZ1:', 5) === 0 && strlen($box) < strlen($long) / 5, 'long reports are packed: ' . strlen($box) . ' of ' . strlen($long));
	chk(imgboard_fp_decrypt($box) === $long, 'packed report opens');
	$short = imgboard_fp_encrypt('{}');
	chk(strncmp($short, 'FPE1:', 5) === 0 && imgboard_fp_decrypt($short) === '{}', 'short report opens');
	chk(imgboard_fp_decrypt(substr($box, 0, -8) . 'AAAAAAA=') === '', 'a changed report does not open');
} else echo "note: no key here, packing not checked\n";

echo $fail ? "$fail dteg check(s) failed\n" : "all dteg checks passed\n";
exit($fail ? 1 : 0);
