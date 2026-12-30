<?php
/*
 *  Detegrity (DTEG): names the exact browser behind a report.
 *
 *  A User-Agent is only a claim (LibreWolf and Tor Browser say Firefox, Vivaldi says Chrome), so
 *  this reads js/dteg/dteg-engine.js instead: the engine, the version its features date it to, and
 *  the features each brand switches on or off. The rules below were taken from recordings of the
 *  real browsers; tools/selfcheck-browser.php replays those recordings.
 */
defined('TINYBOARD') or exit;

const IMGBOARD_BROWSER_SURE = ['certain' => 'certain', 'high' => 'very likely', 'medium' => 'likely', 'low' => 'only what it says about itself'];
const IMGBOARD_BROWSER_ENGINES = ['gecko' => 'Gecko', 'blink' => 'Chromium', 'webkit' => 'WebKit'];
const IMGBOARD_FIREFOX_ESR = [91, 102, 115, 128, 140, 153];
// Tor Browser and Mullvad Browser count their own versions; each follows one long-term Firefox.
const IMGBOARD_TOR_BROWSER = [115 => '13', 128 => '14', 140 => '15', 153 => '16'];

// What a User-Agent says: name, version, and the engine that browser would have.
function imgboard_browser_claim(string $ua): array {
	static $names = [
		// apps and rarer browsers first: they also carry the token of the browser they are built on
		['Pale Moon', 'PaleMoon', ''], ['Basilisk', 'Basilisk', ''], ['SeaMonkey', 'SeaMonkey', ''], ['Waterfox', 'Waterfox', 'gecko'],
		['Floorp', 'Floorp', 'gecko'], ['Zen Browser', 'Zen', 'gecko'], ['LibreWolf', 'LibreWolf', 'gecko'], ['Firefox Focus', '(?:Focus|Klar)', ''],
		['Facebook app', '(?:FBAV|FBAN|FB_IAB)', ''], ['Instagram app', 'Instagram', ''], ['Discord app', '[Dd]iscord', ''], ['Google app', 'GSA', ''],
		['Yandex Browser', 'YaBrowser', 'blink'], ['Vivaldi', 'Vivaldi', 'blink'], ['Opera GX', 'OPRGX', 'blink'], ['Opera', 'OPR', 'blink'],
		['Opera for iPhone', '(?:OPiOS|OPT)', 'webkit'], ['Edge for iPhone', 'EdgiOS', 'webkit'], ['Edge', 'Edg(?:A|e)?', 'blink'],
		['Samsung Internet', 'SamsungBrowser', 'blink'], ['DuckDuckGo', '(?:DuckDuckGo|Ddg)', ''], ['UC Browser', 'UCBrowser', ''],
		['Mi Browser', '(?:XiaoMi/)?MiuiBrowser', 'blink'], ['Huawei Browser', 'HuaweiBrowser', 'blink'], ['Whale', 'Whale', 'blink'],
		['Amazon Silk', 'Silk', 'blink'], ['QQ Browser', 'M?QQBrowser', ''], ['Brave for iPhone', 'Brave', 'webkit'],
		['Firefox for iPhone', 'FxiOS', 'webkit'], ['Chrome for iPhone', 'CriOS', 'webkit'], ['Firefox', 'Firefox', 'gecko'],
		['Google Chrome', '(?:HeadlessChrome|Chrome)', 'blink'], ['Chromium', 'Chromium', 'blink'],
	];
	foreach ($names as [$name, $token, $engine]) {
		if (preg_match('~(?<![A-Za-z])' . $token . '/(\d{1,4}(?:\.\d{1,6}){0,4})~', $ua, $m)) return ['name' => $name, 'version' => $m[1], 'engine' => $engine];
	}
	if (preg_match('~Version/(\d{1,4}(?:\.\d{1,6}){0,4}).*Safari/~', $ua, $m)) return ['name' => 'Safari', 'version' => $m[1], 'engine' => 'webkit'];
	return ['name' => '', 'version' => '', 'engine' => ''];
}

// Chrome-type browsers list their brands: [name => version], without the made-up filler brand.
function imgboard_browser_brands(array $c, array $headers): array {
	$get = fn(string $g, string $k) => is_string($c[$g][$k] ?? null) ? $c[$g][$k] : '';
	$pairs = [];
	foreach (explode(',', $get('clientHints', 'fullVersionList') ?: $get('uaData', 'brands')) as $item) {
		if (($at = strrpos($item, ';')) !== false) $pairs[trim(substr($item, 0, $at))] = trim(substr($item, $at + 1));
	}
	$header = is_string($headers['sec-ch-ua'] ?? null) ? $headers['sec-ch-ua'] : '';
	if (!$pairs && preg_match_all('~"([^"]{1,60})";\s*v="([\d.]{1,30})"~', $header, $m)) $pairs = array_combine($m[1], $m[2]);
	return array_filter($pairs, fn($v, $k) => $k !== '' && preg_match('~^\d+(\.\d+)*$~', $v)
		&& !preg_match('~not.*brand~i', preg_replace('~[^a-z]~i', '', (string)$k)), ARRAY_FILTER_USE_BOTH);
}

// A whole number out of a report, where anything can be written.
function imgboard_browser_int($v): int {
	return is_numeric($v) && abs((float)$v) < 1e6 ? (int)$v : 0;
}

// The system, as exactly as the browser tells.
function imgboard_browser_system(array $c, array $headers, string $ua): string {
	$get = fn(string $g, string $k) => is_scalar($c[$g][$k] ?? null) ? trim((string)$c[$g][$k]) : '';
	$hint = $get('clientHints', 'platform') ?: $get('uaData', 'platform')
		?: (is_string($headers['sec-ch-ua-platform'] ?? null) ? trim($headers['sec-ch-ua-platform'], '" ') : '');
	$ver = $get('clientHints', 'platformVersion');
	$major = imgboard_browser_int(strtok($ver, '.'));
	if ($hint === 'Windows' && $ver !== '') return $major >= 13 ? 'Windows 11' : ($major >= 1 ? 'Windows 10' : 'Windows 7 or 8');
	if ($hint === 'macOS' && $major > 0) return 'macOS ' . preg_replace('~\.0$~', '', substr($ver, 0, 12));
	if ($hint === 'Android' || preg_match('~Android~', $ua)) {
		$v = $major ?: (preg_match('~Android (\d+)~', $ua, $m) ? $m[1] : '');
		$model = mb_substr($get('clientHints', 'model'), 0, 40);
		return trim('Android ' . $v) . ($model !== '' ? " ($model)" : '');
	}
	if (preg_match('~(iPhone|iPod|iPad)~', $ua, $m)) {
		// from 26 on Safari leaves the system version frozen at 18, and its own version equals the system's
		$v = preg_match('~Version/(\d+)~', $ua, $s) && (int)$s[1] >= 26 ? $s[1] : (preg_match('~ OS (\d+)~', $ua, $s) ? $s[1] : '');
		return trim(($m[1] === 'iPad' ? 'iPad, iPadOS ' : 'iPhone, iOS ') . $v, ' ');
	}
	if (preg_match('~Macintosh|Mac OS X~', $ua)) return imgboard_browser_int($get('nav', 'maxTouchPoints')) > 1 && $hint === '' && strpos($ua, 'Firefox') === false ? 'iPad' : 'macOS';
	if (preg_match('~Windows NT (\d+\.\d+)~', $ua, $m)) {
		return ['10.0' => 'Windows 10 or 11', '6.3' => 'Windows 8.1', '6.2' => 'Windows 8', '6.1' => 'Windows 7', '5.1' => 'Windows XP'][$m[1]] ?? 'Windows';
	}
	if (preg_match('~CrOS~', $ua) || $hint === 'Chrome OS') return 'ChromeOS';
	return preg_match('~Linux|X11~', $ua) || $hint === 'Linux' ? 'Linux' : 'an unknown system';
}

/*
 * The browser behind a report. $c: its decrypted components ([] for a visitor without scripts),
 * $headers: the request headers, lower-case names. Returns name, version, build, engine, system,
 * sure (a key of IMGBOARD_BROWSER_SURE), claim, fake, why[] and a one-line label.
 */
function imgboard_browser_identify(array $c, array $headers = [], string $ua = ''): array {
	$get = fn(string $g, string $k) => is_scalar($c[$g][$k] ?? null) ? $c[$g][$k] : null;
	$header_ua = is_string($headers['user-agent'] ?? null) ? $headers['user-agent'] : '';
	$ua = mb_substr((string)($get('nav', 'userAgent') ?: ($ua ?: $header_ua)), 0, 512);
	$claim = imgboard_browser_claim($ua);
	$brands = imgboard_browser_brands($c, $headers);
	$system = imgboard_browser_system($c, $headers, $ua);
	$mobile = (bool)preg_match('~Android|iPhone|iPad|Mobile~', $ua . $system);

	$e = is_array($c['engine'] ?? null) ? $c['engine'] : [];
	$engine = is_string($e['name'] ?? null) && isset(IMGBOARD_BROWSER_ENGINES[$e['name']]) ? $e['name'] : '';
	$num = fn($v) => is_scalar($v) && preg_match('~^\d{1,3}(\.\d{1,2})?$~', (string)$v) ? (float)$v : null;
	$newest = $num($e['newest'] ?? null); $next = $num($e['next'] ?? null);
	$early = is_array($e['early'] ?? null) ? array_filter(array_map($num, $e['early'])) : [];
	$t = is_array($e['traces'] ?? null) ? array_fill_keys(array_filter($e['traces'], 'is_string'), true) : [];
	$has = fn(string $k) => isset($t[$k]);
	$secure = !empty($e['secure']);
	$tested = $engine !== '' && $newest !== null;
	$coarse = !empty($c['timerResolution']['coarse']) || !empty($c['canvas']['skipped']);

	$name = $claim['name'] ?: 'Unknown browser'; $version = $claim['version']; $sure = 'low'; $why = []; $maybe = '';
	$fake = $engine !== '' && $claim['engine'] !== '' && $claim['engine'] !== $engine;

	if ($engine === 'gecko') {
		$own = in_array($claim['name'], ['Waterfox', 'Floorp', 'Zen Browser', 'LibreWolf', 'Pale Moon', 'Basilisk', 'SeaMonkey', 'Firefox Focus'], true);
		$name = $own ? $claim['name'] : ($mobile ? 'Firefox for Android' : 'Firefox'); $sure = $own ? 'certain' : 'medium';
		$gone = !$has('push') && !$has('passkey') && !$has('midi'); // Tor Browser and Mullvad Browser remove all three
		$w = imgboard_browser_int($get('screen', 'outerWidth')) - imgboard_browser_int($get('screen', 'innerWidth'));
		$h = imgboard_browser_int($get('screen', 'outerHeight')) - imgboard_browser_int($get('screen', 'innerHeight'));
		if ($own) $why[] = 'It gives its own name.';
		elseif ($coarse && !$has('rtc')) {
			$name = $mobile ? 'Tor Browser for Android' : 'Tor Browser'; $sure = $gone ? 'high' : 'medium';
			$why[] = 'Fingerprint resistance is on, and video calling (WebRTC) is removed completely, as in Tor Browser.';
			if ($gone && $secure) $why[] = 'Push messages, passkeys and MIDI are removed too.';
		} elseif ($coarse && $secure && $gone && !$mobile) {
			$name = 'Mullvad Browser'; $sure = 'high';
			$why[] = 'It is built like Tor Browser (no push messages, passkeys or MIDI), but video calling (WebRTC) is still there. That is Mullvad Browser.';
		} elseif (!$mobile && $secure && $newest >= 151 && !$has('serial') && ($newest < 162 || !$has('speech'))) {
			$name = 'LibreWolf'; $sure = $newest >= 162 ? 'high' : 'medium';
			$why[] = 'Firefox has serial-port ' . ($newest >= 162 ? 'and speech-recognition ' : '') . 'support since version ' . ($newest >= 162 ? '162' : '151') . '. LibreWolf ships without, and so does this browser.';
			$why[] = $coarse ? 'Fingerprint resistance is on, the LibreWolf default.' : 'Fingerprint resistance, on by default in LibreWolf, was turned off.';
		} elseif ($coarse) {
			if (!$secure || $newest < 151) $maybe = 'LibreWolf or Mullvad Browser';
			$why[] = 'Fingerprint resistance is on' . ($maybe === '' ? ', but nothing is missing that LibreWolf or Tor Browser remove. So this is Firefox with that setting turned on by hand.' : '.');
		} elseif (!$mobile && (($corners = $has('corners') && $newest <= 162 && $claim['version'] < 165) || ($has('gpcOn') && $w >= 60 && $h >= 0 && $h <= 30))) {
			$name = 'Zen Browser'; $sure = $corners ? 'high' : 'medium';
			if ($corners) $why[] = 'It can draw shaped corners (CSS corner-shape). Zen Browser turns that on; Firefox leaves it off.';
			if ($w >= 60 && $h >= 0 && $h <= 30) $why[] = 'The window has a wide side bar and almost no top bar, which is how Zen Browser looks.';
			if (!$corners) $maybe = 'Firefox with a changed layout';
		} elseif (!$mobile && $has('timelines') && $newest < 159 && $early) {
			$name = 'Waterfox'; $sure = 'medium';
			$why[] = 'It has scroll animations, which its Firefox version leaves off. Waterfox turns them on.';
			$maybe = 'Firefox with that setting turned on by hand';
		} else {
			$why[] = 'It has everything Firefox has.';
			if (!$has('rtc')) $why[] = 'Video calling (WebRTC) was turned off by hand.';
			if (!$mobile) $maybe = 'Floorp or another close copy that answers exactly like Firefox';
		}
		if ($tested && !$mobile && $name === 'Firefox' && in_array((int)$newest, IMGBOARD_FIREFOX_ESR, true) && $next !== null) {
			$why[] = 'Version ' . (int)$newest . ' is a long-term (ESR) release.';
		}
	} elseif ($engine === 'blink' || ($engine === '' && $brands)) {
		$brand = array_diff_key($brands, ['Chromium' => 1, 'HeadlessChrome' => 1]);
		$bname = (string)array_key_first($brand);
		$known = ['Google Chrome' => 'Google Chrome', 'Microsoft Edge' => 'Microsoft Edge', 'YaBrowser' => 'Yandex Browser', 'Yowser' => 'Yandex Browser',
			'Android WebView' => 'Android app (built-in WebView)', 'Microsoft Edge WebView2' => 'Windows app (built-in WebView2)'];
		if ($bname !== '') {
			$name = $known[$bname] ?? mb_substr($bname, 0, 40); $version = $brand[$bname]; $sure = $engine !== '' ? 'certain' : 'high';
			$why[] = 'Its brand list, which the User-Agent does not show, says ' . mb_substr($bname, 0, 40) . '.';
		} elseif ($brands) {
			$name = 'Chromium'; $sure = 'high'; $version = $brands['Chromium'] ?? $version;
			$why[] = 'Its brand list names only Chromium and no company. Plain Chromium and Ungoogled Chromium do that.';
		} elseif ($fake) {
			$name = 'a Chromium browser'; $version = '';
		} elseif ($engine !== '' && !$secure) {
			$why[] = 'The page was opened over plain http, where browsers hide their brand list.';
		}
		if ($has('brave')) { $name = 'Brave'; $sure = 'certain'; $why[] = 'It has the marker that only Brave has.'; }
		elseif ($has('opera') && strpos($name, 'Opera') !== 0) { $name = 'Opera'; $sure = 'certain'; $why[] = 'It has the marker that only Opera has.'; }
		elseif ($has('arc')) { $name = 'Arc'; $sure = 'certain'; $why[] = 'It has the color settings that only Arc adds to pages.'; }
		elseif ($has('duckduckgo') && $bname === '') { $name = 'DuckDuckGo'; $sure = 'high'; $why[] = 'It has the DuckDuckGo marker.'; }
		elseif ($claim['name'] === 'Opera GX' || $claim['name'] === 'Vivaldi') { $name = $claim['name']; $version = $claim['version']; $sure = 'certain'; $why[] = 'It gives its own name.'; }
		elseif ($bname === '' && preg_match('~; wv\)~', $ua)) { $name = 'Android app (built-in WebView)'; $sure = 'high'; $why[] = 'Its User-Agent marks a page opened inside another app.'; }
		elseif ($bname === 'Google Chrome' && $tested && $secure && !$mobile && $system !== 'ChromeOS') {
			// Vivaldi hides behind the Chrome name, but not in what it can do.
			$odd = array_filter([
				$newest >= 148 && !$has('model') ? 'has no built-in AI model' : '',
				$newest < 159 && $has('gpc') && !$has('gpcOn') ? 'has the privacy signal (GPC) before Chrome got it' : '',
				$newest >= 148 && $has('adAuction') ? 'still has the ad auctions that Chrome removed' : '',
			]);
			if (count($odd) >= 2) {
				$name = 'Vivaldi'; $sure = 'high'; $version = '';
				$last_odd = array_pop($odd);
				$why = ['It says Google Chrome everywhere, but it ' . implode(', ', $odd) . ' and ' . $last_odd . '. Vivaldi does exactly that.'];
			} elseif ($odd) {
				$sure = 'medium'; $maybe = 'Vivaldi, which uses the Chrome name';
				$why[] = 'Unlike a normal Chrome, it ' . reset($odd) . '.';
			} else {
				$why[] = 'It has everything a real Google Chrome has.';
			}
		}
		if (preg_match('~Headless|Electron/~', $ua . implode(',', array_keys($brands)), $m)) {
			$why[] = $m[0] === 'Headless' ? 'It runs without a window, so a program is steering it.' : 'It is a desktop app made with Electron, not a normal browser.';
		}
	} elseif ($engine === 'webkit') {
		$ios = (bool)preg_match('~iPhone|iPad~', $system);
		$sure = 'high';
		if ($has('brave')) { $name = 'Brave for iPhone'; $sure = 'certain'; $version = ''; $why[] = 'It has the marker that only Brave has.'; }
		elseif ($has('chromeIos')) { $name = 'Chrome for iPhone'; $sure = 'certain'; $why[] = 'It has the marker that only Chrome for iPhone has.'; }
		elseif ($has('firefoxIos')) { $name = 'Firefox for iPhone'; $sure = 'certain'; $why[] = 'It has the marker that only Firefox for iPhone has.'; }
		elseif ($system === 'Linux') { $name = 'Linux WebKit browser (such as GNOME Web)'; $version = ''; $why[] = 'It runs the Safari engine on Linux.'; }
		elseif ($claim['name'] !== '' && $claim['name'] !== 'Safari' && !$fake) $why[] = 'It gives its own name.';
		elseif ($ios && !preg_match('~Version/~', $ua) && $claim['name'] === '') { $name = 'iPhone app (built-in browser)'; $why[] = 'Its User-Agent leaves out the Safari version, as apps with a built-in browser do.'; }
		elseif ($fake) { $name = 'a Safari-type browser'; $version = ''; }
		else { $name = 'Safari'; $why[] = 'It runs the Safari engine and has no marker of another browser.'; }
	} else {
		$why[] = $c ? 'This visit came from before the browser check existed, so there is only its own word for it.' : 'Scripts did not run, so there is only what it sent with the page request.';
	}

	$gives_build = preg_match('~^\d+\.\d+\.\d*[1-9]\d*~', $version) && !preg_match('~^\d+(\.0)+$~', $version);
	// Which version the engine really is.
	$eng_claim = ''; // the engine version it claims to be
	if ($engine === 'blink') $eng_claim = preg_match('~Chrome/(\d{1,4})~', $ua, $m) ? $m[1] : ($brands['Chromium'] ?? '');
	elseif ($engine === 'gecko') $eng_claim = preg_match('~Firefox/(\d{1,4})~', $ua, $m) ? $m[1] : '';
	elseif ($engine === 'webkit' && $system !== 'Linux') $eng_claim = preg_match('~Version/(\d{1,4}(?:\.\d{1,2})?)~', $ua, $m) ? $m[1] : '';
	$says = $eng_claim === '' ? null : ($engine === 'webkit' ? (float)$eng_claim : (float)(int)$eng_claim);
	$engine_version = $says !== null ? (string)$says : '';
	if ($tested && !in_array($name, ['Pale Moon', 'Basilisk', 'SeaMonkey'], true)) { // those three number their engine their own way
		$short = fn(float $v) => rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
		$last = $next !== null && $engine !== 'webkit' ? $next - 1 : null; // newest version it can be
		$span = $last === null ? ($next === null ? $short($newest) . ' or newer' : $short($newest)) : ($last > $newest ? $short($newest) . ' to ' . $short($last) : $short($newest));
		$kind = IMGBOARD_BROWSER_ENGINES[$engine];
		if ($fake || $says === null) {
			$engine_version = $span;
			$why[] = "Its features date the $kind engine to version $span.";
		} elseif ($newest - $says >= ($engine === 'webkit' ? 1 : 4)) {
			$engine_version = $span; $fake = true;
			$why[] = "It says version " . $short($says) . ", but has features that only came with version " . $short($newest) . '.';
		} elseif ($next !== null && $says >= $next + ($engine === 'webkit' ? 1 : 4)) { // some slack: a feature can arrive early or late
			$engine_version = $span; $fake = true;
			$why[] = "It says version " . $short($says) . ', but lacks features that came with version ' . $short($next) . '.';
		} else {
			$why[] = 'Its features ' . ($next === null ? 'are those of version ' . $short($newest) . ' or newer' : "fit version $span") . ', which agrees with the version it gives.';
		}
		if ($fake && $version === $claim['version']) $version = '';
	}
	if ($fake && $claim['engine'] !== $engine && $claim['name'] !== '' && $claim['engine'] !== '') {
		array_unshift($why, 'It says ' . trim($claim['name'] . ' ' . (int)$claim['version']) . ', but it runs the ' . IMGBOARD_BROWSER_ENGINES[$engine] . ' engine, which ' . $claim['name'] . ' does not use.');
	}
	if ($fake) { // the system in a made-up User-Agent is made up too
		$pf = (string)$get('nav', 'platform');
		foreach (['Win' => 'Windows', 'iPhone' => 'iPhone, iOS', 'iPad' => 'iPad, iPadOS', 'Mac' => 'macOS', 'Linux arm' => 'Android', 'Linux aarch64' => 'Android', 'Linux' => 'Linux'] as $start => $os) {
			if (strpos($pf, $start) === 0) { if (strpos($system, $os) !== 0) $system = $os; break; }
		}
	}

	if ($maybe !== '') $why[] = 'It could also be ' . $maybe . '.';

	$major = $version !== '' ? preg_replace('~^(\d+).*~', '$1', $version) : '';
	if ($name === 'Safari' && preg_match('~^\d+\.[1-9]\d*~', $version, $m)) $major = $m[0];
	if (in_array($name, ['Tor Browser', 'Tor Browser for Android', 'Mullvad Browser'], true)) $major = IMGBOARD_TOR_BROWSER[(int)$engine_version] ?? '';
	if ($name === 'Zen Browser' || $name === 'Waterfox') $major = $claim['name'] === $name ? $major : '';
	$own_number = $major === '' && ($engine !== 'gecko' || !in_array($name, ['Firefox', 'Firefox for Android'], true)) || in_array($name, ['Vivaldi', 'Arc'], true)
		|| in_array($name, ['Tor Browser', 'Tor Browser for Android', 'Mullvad Browser'], true);
	$build = $gives_build && $version !== '' ? $version : '';
	if (!$build && isset($brands['Chromium']) && preg_match('~\.[1-9]\d*$~', $brands['Chromium']) && !$fake) $build = 'Chromium ' . $brands['Chromium'];
	$engine_label = $engine === '' ? '' : trim(IMGBOARD_BROWSER_ENGINES[$engine] . ' ' . $engine_version);
	$based = $engine === 'gecko' ? 'Firefox ' . $engine_version : $engine_label;
	$label = trim($name . ' ' . ($major !== '' ? $major : ($own_number ? '' : $engine_version)));
	if ($own_number && $based !== '') $label .= " ($based)";
	return [
		'name' => $name, 'version' => $major, 'build' => $build, 'engine' => $engine_label, 'system' => $system,
		'sure' => $sure, 'sure_text' => IMGBOARD_BROWSER_SURE[$sure], 'tested' => $tested, 'fake' => $fake,
		'claim' => trim($claim['name'] . ' ' . preg_replace('~^(\d+).*~', '$1', $claim['version'])),
		'why' => $why, 'label' => ucfirst($label) . ' on ' . $system,
	];
}
