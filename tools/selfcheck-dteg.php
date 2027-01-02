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

// the random chunk Firefox adds to a PNG, new at every start
$chunk = fn(string $type, string $d) => pack('N', strlen($d)) . $type . $d . pack('N', crc32($type . $d));
$png = fn(string $tag, string $idat = 'picture') => 'data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1a\n" . $chunk('IHDR', str_repeat("\0", 13)) . $chunk('IDAT', $idat) . ($tag === '' ? '' : $chunk('deBG', $tag)) . $chunk('IEND', ''));
chk(imgboard_fp_plain_png($png('5E6A5769C5723B7B')) === $png(''), 'the chunk is left out');
foreach (['no chunk' => $png(''), 'not a picture' => 'deBG', 'broken' => 'data:image/png;base64,@@deBG', 'cut short' => substr($png('5E6A5769C5723B7B'), 0, -8), 'the letters inside the picture' => $png('', 'xxxxxdeBGxxxx')] as $what => $url) {
	chk(imgboard_fp_plain_png($url) === $url, "left alone: $what");
}
$firefox = fn(int $version, string $tag, array $v) => ['nav' => ['userAgent' => "Mozilla/5.0 (X11; Linux x86_64; rv:$version.0) Gecko/20100101 Firefox/$version.0"],
	'canvas' => ['hash' => substr(md5($tag), 0, 8), 'data' => $png($tag)], 'precise' => ['v' => ['canvas' => substr(md5($tag), 0, 8), 'emoji' => substr(md5("e$tag"), 0, 8)] + $v]];
$same = array_fill_keys(['fonts', 'text', 'intl', 'intlx', 'math', 'hw', 'screen', 'glyphs', 'added', 'audio', 'codecs', 'css', 'look'], 'aaaaaaaa');
// what changed between real versions on one computer: 158 to 162, and 161 to 162
$old = $firefox(158, 'E0FE54EFD84C3431', ['audio' => 'bbbbbbbb', 'codecs' => 'bbbbbbbb', 'css' => 'bbbbbbbb', 'look' => 'bbbbbbbb'] + $same);
$now = $firefox(162, '5E6A5769C5723B7B', $same); $again = $firefox(162, '1F5CD723FB7F9599', $same);
$score = fn(array $a, array $b) => imgboard_fp_score_vector(imgboard_fp_vector($a), imgboard_fp_vector($b), 0);
chk(imgboard_fp_vector($now)['canvas'] === imgboard_fp_vector($again)['canvas'] && imgboard_fp_vector($now)['emoji'] === '', 'an old report gets its canvas repaired and its emoji dropped');
chk(imgboard_fp_score_vector($now['precise']['v'], $again['precise']['v'], 0)['score'] < 85 && $score($now, $again)['score'] === 100, 'a restart of Firefox is a full match');
$m = $score($old, $now);
chk($m['score'] >= 85 && $m['diff'] === [] && count($m['updated']) === 4 && !$m['exact'], 'an update of Firefox still matches: ' . json_encode($m));
$m = $score($firefox(162, 'A', ['audio' => 'bbbbbbbb', 'codecs' => 'bbbbbbbb', 'css' => 'bbbbbbbb', 'look' => 'bbbbbbbb'] + $same), $now);
chk($m['score'] < 85 && count($m['diff']) === 4, 'the same differences in one version do count: ' . json_encode($m));
$m = $score($firefox(158, 'A', ['fonts' => 'bbbbbbbb', 'glyphs' => 'bbbbbbbb', 'text' => 'bbbbbbbb', 'screen' => 'bbbbbbbb'] + $same), $now);
chk($m['score'] < 85 && $m['updated'] === [], 'another computer is not excused by its version: ' . json_encode($m));
$b = fn(string $ua) => imgboard_fp_vector(['nav' => ['userAgent' => $ua], 'precise' => ['v' => ['hw' => 'a1']]])['build'];
chk(imgboard_fp_other_version($b($chrome), $b(str_replace('159', '158', $chrome))) && !imgboard_fp_other_version($b($chrome), $b($chrome)), 'two versions of Chrome');
chk(!imgboard_fp_other_version($b($chrome), $b($now['nav']['userAgent'])) && !imgboard_fp_other_version($b($chrome), $b('?')) && !imgboard_fp_other_version($b('?'), ''), 'other browsers and unknown ones are never an update');
chk(!imgboard_fp_other_version($b($chrome), $b(str_replace(['Windows NT 10.0; Win64; x64', '159'], ['X11; Linux x86_64', '158'], $chrome))), 'another system is not an update');
foreach ([[], ['precise' => 'x'], ['precise' => ['v' => []]]] as $i => $c) chk(imgboard_fp_vector($c) === [], "no vector for thin report $i");
chk(imgboard_fp_vector(['precise' => ['v' => ['hw' => ['x']]], 'nav' => 'x', 'canvas' => ['data' => ['x']]])['hw'] === '', 'malformed parts are ignored');

// people, not fingerprints
$seen = fn(string $d, string $c, string $ip) => ['stable_hash' => $d, 'cookie_id' => $c, 'ip' => $ip];
chk(imgboard_fp_count_people(array_map(fn($i) => $seen("d$i", 'one', "93.1.2.$i"), range(1, 20))) === 1, 'twenty restarts are one visitor');
chk(imgboard_fp_count_people(array_map(fn($i) => $seen("d$i", '', '93.1.2.3'), range(1, 20))) === 1, 'without a cookie the address tells');
chk(imgboard_fp_count_people(array_map(fn($i) => $seen("d$i", "c$i", "93.1.2.$i"), range(1, 20))) === 20, 'twenty phones of one carrier are twenty people');
chk(imgboard_fp_count_people(array_map(fn($i) => $seen("d$i", "c$i", 'fdd0::1'), range(1, 20))) === 20, 'a shared mirror address proves nothing');
$one = imgboard_fp_one_per_browser([['hash' => 'a', 'cookie' => 'x', 'ip' => null], ['hash' => 'b', 'cookie' => 'x', 'ip' => null], ['hash' => 'c', 'cookie' => '', 'ip' => null], ['hash' => 'd', 'cookie' => '', 'ip' => null]]);
chk(array_column($one, 'more') === [1, 0, 0] && array_column($one, 'hash') === ['a', 'c', 'd'], 'one row per browser: ' . json_encode($one));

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
