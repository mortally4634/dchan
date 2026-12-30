<?php
// Self-check for naming the exact browser (inc/mod/dteg-browser.php). fixtures/browsers.json holds
// what the real browsers reported; the lie-* ones are real browsers told to claim another name.
// Run: docker compose exec -T -u www-data -w /var/www php php tools/selfcheck-browser.php
define('TINYBOARD', 1);
require __DIR__ . '/../inc/mod/dteg-browser.php';
error_reporting(E_ALL);
set_error_handler(function ($no, $msg, $file, $line) { throw new ErrorException("$msg at line $line"); });

$fail = 0;
function chk($cond, $msg) { global $fail; if (!$cond) { echo "FAIL $msg\n"; $fail++; } }
function expect(string $case, array $c, array $h, string $label, string $sure, bool $fake = false, string $build = '') {
	$r = imgboard_browser_identify($c, $h);
	chk($r['label'] === $label, "$case: named [{$r['label']}], not [$label]");
	chk($r['sure'] === $sure, "$case: sure is {$r['sure']}, not $sure");
	chk($r['fake'] === $fake, "$case: fake is " . var_export($r['fake'], true));
	if ($build !== '') chk($r['build'] === $build, "$case: build [{$r['build']}], not [$build]");
	chk($r['why'] !== [] && $r['sure_text'] !== '', "$case: gives a reason");
}

$real = json_decode(file_get_contents(__DIR__ . '/fixtures/browsers.json'), true);
foreach ([
	'chrome' => ['Google Chrome 159 on Linux', 'certain', false, '159.0.8154.112'],
	'edge' => ['Microsoft Edge 159 on Linux', 'certain', false, '159.0.4402.72'],
	'opera' => ['Opera 143 on Linux', 'certain', false, '143.0.6115.8'],
	'brave' => ['Brave 159 on Linux', 'certain'],
	'vivaldi' => ['Vivaldi (Chromium 156) on Linux', 'high', false, 'Chromium 156.0.8078.164'],
	'ungoogled' => ['Chromium 159 on Linux', 'high', false, '159.0.8154.112'],
	'c125' => ['Chromium 125 on Linux', 'high'], 'c138' => ['Chromium 138 on Linux', 'high'],
	'c148' => ['Chromium 148 on Linux', 'high'], 'c156' => ['Chromium 156 on Linux', 'high'],
	'firefox' => ['Firefox 162 on Linux', 'medium'], 'esr' => ['Firefox 153 on Linux', 'medium'],
	'f140' => ['Firefox 140 on Linux', 'medium'], 'f158' => ['Firefox 158 on Linux', 'medium'],
	'ff-rfp' => ['Firefox 162 on Linux', 'medium'],
	'floorp' => ['Firefox 162 on Linux', 'medium'], // cannot be told apart, and the page says so
	'librewolf' => ['LibreWolf 162 on Linux', 'high'], 'lw-off' => ['LibreWolf 162 on Linux', 'high'],
	'tor' => ['Tor Browser 16 (Firefox 153) on Linux', 'high'], 'mullvad' => ['Mullvad Browser 16 (Firefox 153) on Linux', 'high'],
	'zen' => ['Zen Browser (Firefox 162) on Linux', 'high'], 'waterfox' => ['Waterfox (Firefox 153) on Linux', 'medium'],
	'webkitgtk' => ['Linux WebKit browser (such as GNOME Web) (WebKit 27.3 or newer) on Linux', 'high'],
	'lie-firefox' => ['Google Chrome 159 on Linux', 'certain', true], 'lie-old' => ['Google Chrome 159 on Linux', 'certain', true],
	'lie-chrome' => ['Firefox 162 or newer on Linux', 'medium', true],
] as $case => $want) {
	if (!isset($real[$case])) { chk(false, "no recording of $case"); continue; }
	expect($case, $real[$case], [], ...$want);
}
chk(strpos(implode(' ', imgboard_browser_identify($real['floorp'])['why']), 'Floorp') !== false, 'plain Firefox mentions its look-alikes');

// Not recorded here: phones, Macs and Windows, built from what those browsers document.
$engine = fn(string $name, $newest, $next, array $traces = []) => ['name' => $name, 'secure' => true, 'newest' => $newest, 'next' => $next, 'missing' => [], 'early' => [], 'traces' => $traces];
$ios = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) ';
expect('Safari on iPhone', ['nav' => ['userAgent' => $ios . 'Version/26.2 Mobile/15E148 Safari/604.1'], 'engine' => $engine('webkit', '26.2', '26.4')], [], 'Safari 26.2 on iPhone, iOS 26', 'high');
expect('Chrome on iPhone', ['nav' => ['userAgent' => $ios . 'CriOS/159.0.8154.90 Mobile/15E148 Safari/604.1'], 'engine' => $engine('webkit', '26.2', '26.4')], [], 'Chrome for iPhone 159 on iPhone, iOS 18', 'high');
expect('app on iPhone', ['nav' => ['userAgent' => $ios . 'Mobile/15E148'], 'engine' => $engine('webkit', '18.4', '18.5')], [], 'IPhone app (built-in browser) (WebKit 18.4) on iPhone, iOS 18', 'high');
expect('Chrome on Windows 11', ['nav' => ['userAgent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36'],
	'uaData' => ['platform' => 'Windows', 'brands' => 'Google Chrome;159,Not/A)Brand;8,Chromium;159'],
	'clientHints' => ['platform' => 'Windows', 'platformVersion' => '19.0.0', 'fullVersionList' => 'Google Chrome;159.0.8154.112,Not/A)Brand;8.0.0.0,Chromium;159.0.8154.112'],
	'engine' => $engine('blink', '159', '160', ['model', 'chrome'])], [], 'Google Chrome 159 on Windows 11', 'certain', false, '159.0.8154.112');
expect('Tor Browser on Android', ['nav' => ['userAgent' => 'Mozilla/5.0 (Android 10; Mobile; rv:153.0) Gecko/153.0 Firefox/153.0'], 'timerResolution' => ['coarse' => true], 'engine' => $engine('gecko', '153', '154')],
	[], 'Tor Browser for Android 16 (Firefox 153) on Android 10', 'high');
expect('no scripts', [], ['user-agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:153.0) Gecko/20100101 Firefox/153.0'], 'Firefox 153 on Linux', 'low');
expect('no scripts, Brave', [], ['user-agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36',
	'sec-ch-ua' => '"Brave";v="159", "Not/A)Brand";v="8", "Chromium";v="159"', 'sec-ch-ua-platform' => '"Linux"'], 'Brave 159 on Linux', 'high');
expect('nothing at all', [], [], 'Unknown browser on an unknown system', 'low');

// A report is written by the visitor: any junk must still give a plain answer.
srand(7);
$junk = [null, true, -1, 1e99, '', "\0", 'gecko', '999999', ['a' => ['b']], [[]], str_repeat('9', 5000), '<b>', '162', "\xff\xfe"];
$pick = fn() => $junk[array_rand($junk)];
for ($i = 0; $i < 20000; $i++) {
	$c = $real[array_rand($real)];
	foreach (array_rand($c, 2) as $g) {
		if (rand(0, 4) === 0 || !is_array($c[$g]) || !$c[$g]) $c[$g] = $pick(); else $c[$g][array_rand($c[$g])] = $pick();
	}
	try {
		$r = imgboard_browser_identify($c, ['user-agent' => $pick(), 'sec-ch-ua' => $pick(), 'sec-ch-ua-platform' => $pick()], '');
		if (strlen($r['label']) > 600) throw new Exception('label too long');
	} catch (\Throwable $e) { chk(false, 'junk report: ' . $e->getMessage() . ' ' . substr((string)json_encode($c, JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 300)); if ($fail > 8) break; }
}
echo $fail ? "FAILED $fail\n" : "all browser checks passed\n";
exit($fail ? 1 : 0);
