<?php
/*
 *  Detegrity (DTEG), server side: checks what a browser reports against what it sent, and
 *  turns the evidence into something staff can read (verdict, timeline, alerts).
 */
defined('TINYBOARD') or exit;

/* ---- Forgery checks ----------------------------------------------------- */

function imgboard_fp_imul(int $a, int $b): int {
	return ((($a & 0xffff) * $b) + ((((($a >> 16) & 0xffff) * $b) & 0xffff) << 16)) & 0xffffffff;
}

// cyrb53 exactly as js/dteg/dteg-collect.js computes it (over UTF-16 code units).
function imgboard_fp_cyrb53(string $s): string {
	$h1 = 0xdeadbeef; $h2 = 0x41c6ce57;
	foreach (unpack('n*', mb_convert_encoding($s, 'UTF-16BE', 'UTF-8')) ?: [] as $ch) {
		$h1 = imgboard_fp_imul($h1 ^ $ch, 2654435761);
		$h2 = imgboard_fp_imul($h2 ^ $ch, 1597334677);
	}
	$h1 = imgboard_fp_imul($h1 ^ ($h1 >> 16), 2246822507) ^ imgboard_fp_imul($h2 ^ ($h2 >> 13), 3266489909);
	$h2 = imgboard_fp_imul($h2 ^ ($h2 >> 16), 2246822507) ^ imgboard_fp_imul($h1 ^ ($h1 >> 13), 3266489909);
	return sprintf('%08x%08x', $h2, $h1);
}

// The stable id these components should produce. Must mirror assemble() in dteg-collect.js.
function imgboard_fp_expected_stable(array $c): string {
	$json = fn($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
	$group = fn(string $g) => is_array($c[$g] ?? null) ? $c[$g] : [];
	$one = fn(string $g, string $k) => array_key_exists($k, $group($g)) ? $json($group($g)[$k]) : '';
	$list = function (string $g, array $keys) use ($group, $json) {
		return $json(array_map(fn($k) => $group($g)[$k] ?? null, $keys));
	};
	$renderer = !empty($group('webgl')['unmaskedRenderer']) ? 'unmaskedRenderer' : 'renderer';
	return imgboard_fp_cyrb53(implode('~', [
		$one('webgl', $renderer),
		$one('canvas', 'hash'),
		$one('audio', 'hash'),
		$one('fonts', 'installed'),
		$list('screen', ['width', 'height', 'colorDepth', 'devicePixelRatio']),
		$one('locale', 'timezone'),
		$list('nav', ['platform', 'hardwareConcurrency', 'deviceMemory', 'maxTouchPoints']),
		$one('voices', 'hash'),
	]));
}

// Browser family, major version and system named by a User-Agent.
function imgboard_fp_ua_brief(string $ua): array {
	$browser = 'Unknown browser'; $version = '';
	foreach (['Edge' => 'Edg(?:e|A|iOS)?', 'Opera' => 'OPR', 'Samsung Internet' => 'SamsungBrowser', 'Vivaldi' => 'Vivaldi',
		'Firefox' => '(?:Firefox|FxiOS)', 'Chrome' => '(?:CriOS|Chrome|Chromium)', 'Safari' => 'Version'] as $name => $token) {
		if (preg_match('~\b' . $token . '/(\d+)~', $ua, $m)) { $browser = $name; $version = $m[1]; break; }
	}
	$os = 'Unknown system';
	foreach (['Windows' => 'Windows', 'Android' => 'Android', 'iPhone' => 'iPhone|iPod', 'iPad' => 'iPad',
		'ChromeOS' => 'CrOS', 'macOS' => 'Mac OS X|Macintosh', 'Linux' => 'Linux|X11'] as $name => $token) {
		if (preg_match('~' . $token . '~', $ua)) { $os = $name; break; }
	}
	return ['browser' => $browser, 'version' => $version, 'os' => $os];
}

// Contradictions between a report and the request that carried it.
function imgboard_fp_server_tells(string $stable, $components, array $server): array {
	if (!is_array($components) || empty($components['nav']) || !is_array($components['nav'])) {
		return ['forged report: no device data in it'];
	}
	$tells = [];
	if (!hash_equals(imgboard_fp_expected_stable($components), $stable)) {
		$tells[] = 'forged report: the fingerprint does not match its own data';
	}
	$sent = (string)($server['HTTP_USER_AGENT'] ?? '');
	$told = is_string($components['nav']['userAgent'] ?? null) ? $components['nav']['userAgent'] : '';
	if ($sent !== '' && $told !== '' && $sent !== $told) {
		$a = imgboard_fp_ua_brief($sent); $b = imgboard_fp_ua_brief($told);
		if ($a['browser'] !== $b['browser'] || $a['version'] !== $b['version']) {
			$tells[] = "browser contradiction: sent {$a['browser']} {$a['version']}, reported {$b['browser']} {$b['version']}";
		} elseif ($a['os'] !== $b['os'] && $a['browser'] !== 'Firefox') { // Tor Browser sends a fixed system on purpose
			$tells[] = "system contradiction: sent {$a['os']}, reported {$b['os']}";
		}
	}
	$hint = trim((string)($server['HTTP_SEC_CH_UA_PLATFORM'] ?? ''), '" ');
	if ($hint !== '' && imgboard_fp_ua_brief($sent)['browser'] === 'Firefox') {
		$tells[] = 'browser contradiction: says Firefox but sends Chrome-only headers';
	}
	// Browsers add these headers themselves and a page cannot change them.
	$site = (string)($server['HTTP_SEC_FETCH_SITE'] ?? '');
	if ($site !== '' && $site !== 'same-origin') {
		$tells[] = 'forged report: it was not sent from one of our pages';
	} elseif ($site === '' && ($server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
		$a = imgboard_fp_ua_brief($sent);
		if (($a['browser'] === 'Chrome' && $a['os'] !== 'iPhone' && $a['os'] !== 'iPad' && $a['version'] >= 80) || ($a['browser'] === 'Firefox' && $a['os'] !== 'iPhone' && $a['os'] !== 'iPad' && $a['version'] >= 90)) {
			$tells[] = "automation: says {$a['browser']} {$a['version']} but lacks headers that browser always sends";
		}
	}
	$b = imgboard_browser_identify($components);
	if ($b['tested'] && $b['fake']) $tells[] = "browser contradiction: says {$b['claim']}, but is really " . trim($b['name'] . ' ' . $b['version']);
	return $tells;
}

// Did another visitor on another network already send exactly this report? A full report holds
// timings that never repeat, so the same one twice means somebody recorded and replayed it.
function imgboard_fp_is_copy(string $fp_hash, string $cookie_id, string $ip, $components): bool {
	if (!is_array($components) || empty($components['clock']) || empty($components['collectMs']) || !empty($components['timerResolution']['coarse'])) return false;
	imgboard_fp_log_table();
	$q = prepare("SELECT DISTINCT `ip` FROM ``imgboard_fp_log`` WHERE `fp_hash` = :f AND `source` = 'fp' AND `cookie_id` <> :c LIMIT 20");
	$q->bindValue(':f', $fp_hash);
	$q->bindValue(':c', $cookie_id);
	$q->execute();
	foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $other) {
		if (imgboard_client_key((string)$other) !== imgboard_client_key($ip) && imgboard_net_key((string)$other) !== imgboard_net_key($ip)) return true;
	}
	return false;
}

/* ---- Hints: worth knowing, never a penalty ------------------------------ */

// Winter and summer offset of a time zone, or '' if it is unknown.
function imgboard_fp_zone_clock(string $zone): string {
	try {
		$z = new DateTimeZone($zone ?: '-');
		$year = date('Y');
		return $z->getOffset(new DateTime("$year-01-15 UTC")) . '/' . $z->getOffset(new DateTime("$year-07-15 UTC"));
	} catch (\Throwable $e) { return ''; }
}

// True when no place in this country (two letters) uses the browser's clock.
function imgboard_fp_clock_abroad(string $zone, string $country): bool {
	if (!preg_match('/\A[A-Z]{2}\z/', $country) || $country === 'XX' || preg_match('~^(UTC|GMT|Etc/|$)~', $zone)) return false;
	$clock = imgboard_fp_zone_clock($zone);
	$there = @DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, $country) ?: [];
	if ($clock === '' || !$there) return false;
	foreach ($there as $z) if (imgboard_fp_zone_clock($z) === $clock) return false;
	return true;
}

// Plain sentences for the verdict: ['watch' => [...], 'info' => [...]].
function imgboard_fp_hints(array $c, array $headers): array {
	$get = fn(string $g, string $k) => is_scalar($c[$g][$k] ?? null) ? (string)$c[$g][$k] : '';
	$watch = []; $info = [];
	$fixed = !empty($c['timerResolution']['coarse']); // Tor Browser and LibreWolf give everyone the same answers
	$country = (string)($headers['cf-ipcountry'] ?? '');
	if (!$fixed && imgboard_fp_clock_abroad($get('locale', 'timezone'), $country)) {
		$name = class_exists('Locale') ? Locale::getDisplayRegion('-' . $country, 'en') : $country;
		$info[] = "Connects from $name, but its clock is set to " . $get('locale', 'timezone') . '. That usually means a VPN, or someone travelling.';
	}
	$first = fn(string $list) => strtolower(preg_split('/[-_,;]/', trim($list))[0] ?? '');
	$sent = $first((string)($headers['accept-language'] ?? '')); $told = $first($get('nav', 'languages') ?: $get('nav', 'language'));
	if ($sent !== '' && $sent !== '*' && $told !== '' && $sent !== $told) {
		$info[] = 'Asks for pages in one language (' . mb_substr($sent, 0, 8) . ') but tells scripts another (' . mb_substr($told, 0, 8) . ').';
	}
	if (!$fixed && !empty($c['behavior']['rigidRhythm'])) {
		$watch[] = 'Types with the exact rhythm of a machine: a script, or a password manager that types for the user.';
	}
	return ['watch' => $watch, 'info' => $info];
}

// Tells from a report, bounded, without the ones that only mean "privacy browser". Pages
// cached from before 2.5.3 still send those.
function imgboard_fp_clean_tells($lies): array {
	$out = [];
	foreach (is_array($lies) ? array_slice(array_values($lies), 0, 40) : [] as $l) {
		if (!is_string($l) || $l === '') continue;
		if (preg_match('/^canvas 2d noise|^coarse timer|^patched: |contradicts Intl locale/i', $l)) continue;
		$out[] = mb_substr($l, 0, 200);
	}
	return array_values(array_unique($out));
}

// 100 minus a penalty per tell. Same weights as lieWeight() in dteg-collect.js, plus forgery.
function imgboard_fp_trust_from(array $tells): int {
	$sum = 0;
	foreach ($tells as $t) {
		$t = strtolower($t);
		if (strpos($t, 'forged') !== false) $sum += 40;
		elseif (preg_match('/webdriver|automation|headless|phantom|selenium|puppeteer|\.tostring (patched|throws)|getter patched/', $t)) $sum += 26;
		elseif (preg_match('/contradict|implausible|zero screen|zero viewport|but platform=|but no touch/', $t)) $sum += 22;
		elseif (preg_match('/spoof|lie|mismatch|inconsistent/', $t)) $sum += 18;
		else $sum += 11;
	}
	return max(0, 100 - $sum);
}

/* ---- The identity vector ------------------------------------------------ */

// A PNG as a data URL without the "deBG" chunk that Firefox adds: a random value, new at every
// start, beside an unchanged picture. Must mirror plainPng() in dteg-collect.js.
function imgboard_fp_plain_png(string $url): string {
	$head = 'data:image/png;base64,';
	if (strncmp($url, $head, strlen($head)) !== 0) return $url;
	$b = (string)base64_decode(substr($url, strlen($head)), true);
	$tag = strrpos($b, 'deBG');
	if ($tag === false || $tag < 12) return $url;
	$at = $tag - 4;
	$end = $at + 12 + ord($b[$at + 2]) * 256 + ord($b[$at + 3]);
	return $end + 12 === strlen($b) ? $head . base64_encode(substr($b, 0, $at) . substr($b, $end)) : $url;
}

// What is compared between devices: [group => sub-hash], '' where a stored value must go. Adds two
// groups that are not scored: `machine` and `build` (browser and version). [] for a thin report.
function imgboard_fp_vector(array $c): array {
	$v = $c['precise']['v'] ?? null;
	if (!is_array($v) || !$v) return [];
	$v = array_map(fn($h) => is_string($h) ? $h : '', $v);
	$short = fn(string $s) => substr(imgboard_fp_cyrb53($s), 0, 8);
	$png = $c['canvas']['data'] ?? '';
	if (is_string($png) && $png !== '' && empty($c['canvas']['noise']) && empty($c['canvas']['image']) && ($plain = imgboard_fp_plain_png($png)) !== $png) {
		// From a page loaded before 2.8.4, which hashed the random chunk too.
		$v['canvas'] = $short($short($plain));
		$v['emoji'] = '';
	}
	$ua = imgboard_fp_ua_brief(is_string($c['nav']['userAgent'] ?? null) ? $c['nav']['userAgent'] : '');
	$v['machine'] = imgboard_fp_machine_key($c);
	$v['build'] = $ua['version'] === '' ? '00000000' : substr(md5($ua['browser'] . '|' . $ua['os']), 0, 4) . sprintf('%04x', min(65535, (int)$ua['version']));
	return $v;
}

// True when two `build` values are the same browser on the same system in another version.
function imgboard_fp_other_version(string $a, string $b): bool {
	return strlen($a) === 8 && strlen($b) === 8 && $a !== $b && substr($a, 0, 4) === substr($b, 0, 4) && $a !== '00000000' && $b !== '00000000';
}

// Other fingerprints that came with one of these cookies, newest first. A cookie belongs to one
// browser, so this is certain: an update or a restart of Firefox changed the fingerprint.
function imgboard_fp_same_browser(string $device, array $cookies, int $limit = 200): array {
	global $pdo;
	$cookies = array_filter(array_map('strval', $cookies), fn($c) => $c !== '');
	if (!$cookies) return [];
	$in = implode(',', array_map([$pdo, 'quote'], $cookies));
	$q = prepare("SELECT `stable_hash` AS `hash`, MIN(`first_seen`) AS `first`, MAX(`last_seen`) AS `last` FROM ``imgboard_fp``
		WHERE `cookie_id` IN ($in) AND `stable_hash` <> :d GROUP BY `stable_hash` ORDER BY `last` DESC LIMIT " . $limit);
	$q->execute([':d' => $device]);
	return $q->fetchAll(PDO::FETCH_ASSOC);
}

// One row per browser, the first of each; `more` = how many fingerprints were left out. Without a
// cookie the address stands in for it.
function imgboard_fp_one_per_browser(array $rows): array {
	$out = [];
	foreach ($rows as $r) {
		$ip = (string)($r['ip'] ?? '');
		$key = ($r['cookie'] ?? '') ?: (imgboard_net_key($ip) !== '' ? imgboard_client_key($ip) : $r['hash']);
		if (isset($out[$key])) { $out[$key]['more']++; continue; }
		$out[$key] = $r + ['more' => 0];
	}
	return array_values($out);
}

// Bring vectors stored before 2.8.4 up to date. Run by the rebuild after a deploy; finished ones are skipped.
function imgboard_fp_reindex(int $max = 5000): int {
	imgboard_fp_sig_table();
	$q = query("SELECT MAX(f.`id`) FROM ``imgboard_fp`` f
		INNER JOIN (SELECT `stable_hash` FROM ``imgboard_fp_sig`` GROUP BY `stable_hash` HAVING SUM(`grp` = 'build') = 0) s ON s.`stable_hash` = f.`stable_hash`
		GROUP BY f.`stable_hash` LIMIT " . $max);
	$done = 0;
	$get = prepare("SELECT `stable_hash`, `components`, `last_seen` FROM ``imgboard_fp`` WHERE `id` = :i");
	foreach ($q ? $q->fetchAll(PDO::FETCH_COLUMN) : [] as $id) {
		$get->execute([':i' => $id]);
		if (!$r = $get->fetch(PDO::FETCH_ASSOC)) continue;
		$c = json_decode((string)imgboard_fp_decrypt($r['components']), true);
		$v = is_array($c) ? imgboard_fp_vector($c) : [];
		imgboard_fp_sig_index((string)$r['stable_hash'], $v ?: ['build' => '00000000'], (int)$r['last_seen']);
		$done++;
	}
	return $done;
}

/* ---- The computer behind the browser ------------------------------------ */

// A key for the machine rather than the browser: what Firefox and Chrome on one computer both
// report. Plenty of computers share a key, so it only means something together with a shared
// network. '' when the report is too thin or the browser gives everyone the same answers.
function imgboard_fp_machine_key($c): string {
	if (!is_array($c) || !empty($c['canvas']['skipped']) || !empty($c['timerResolution']['coarse'])) return '';
	$get = fn(string $g, string $k) => is_scalar($c[$g][$k] ?? null) ? (string)$c[$g][$k] : '';
	$os = imgboard_fp_ua_brief($get('nav', 'userAgent'))['os'];
	$w = (int)$get('screen', 'width'); $h = (int)$get('screen', 'height'); $cores = (int)$get('nav', 'hardwareConcurrency');
	if ($os === 'Unknown system' || $w < 1 || $h < 1 || $cores < 1) return '';
	// The same place has different names in different browsers (Kolkata / Calcutta): compare its clock.
	$clock = imgboard_fp_zone_clock($get('locale', 'timezone'));
	if ($clock === '') return '';
	// Firefox names a similar card, not the exact one, so only the maker is comparable.
	$gpu = '';
	$renderer = $get('webgl', 'unmaskedRenderer') ?: $get('webgl', 'renderer');
	foreach (['software' => 'llvmpipe|swiftshader|softpipe|basic render', 'nvidia' => 'nvidia|geforce|quadro', 'amd' => 'amd|radeon|\bati\b',
		'intel' => 'intel', 'apple' => 'apple', 'qualcomm' => 'adreno', 'arm' => 'mali', 'powervr' => 'powervr'] as $name => $p) {
		if (preg_match("~$p~i", $renderer)) { $gpu = $name; break; }
	}
	if ($gpu === '') return '';
	return substr(hash('sha256', implode('|', [$os, $cores, min($w, $h), max($w, $h), (int)$get('nav', 'maxTouchPoints') > 0 ? 1 : 0, $clock, $gpu])), 0, 16);
}

// The networks a device was seen on.
function imgboard_fp_device_nets(array $devices): array {
	global $pdo;
	$out = [];
	if (!$devices) return $out;
	$in = implode(',', array_map([$pdo, 'quote'], $devices));
	$q = query("SELECT DISTINCT `stable_hash`, `ip` FROM ``imgboard_fp`` WHERE `stable_hash` IN ($in) LIMIT 5000");
	foreach ($q ? $q->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
		if (($net = imgboard_net_key((string)$r['ip'])) !== '') $out[$r['stable_hash']][$net] = true;
	}
	return $out;
}

// Devices on the same kind of computer and the same network that use a different browser.
// 'common' = many computers on record look like this one, so it may well be somebody else.
// One row per browser, unless $every asks for each fingerprint.
function imgboard_fp_same_machine(string $device, string $key, array $nets, int $limit = 20, bool $every = false): array {
	global $pdo;
	$nets = array_fill_keys(array_filter($nets), true);
	if ($key === '' || !$nets) return [];
	imgboard_fp_sig_table();
	$q = prepare("SELECT `stable_hash` FROM ``imgboard_fp_sig`` WHERE `grp` = 'machine' AND `subhash` = :k ORDER BY `last_seen` DESC LIMIT 500");
	$q->bindValue(':k', $key);
	$q->execute();
	$all = array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN));
	$found = array_keys(array_filter(imgboard_fp_device_nets(array_values(array_diff($all, [$device]))), fn($n) => (bool)array_intersect_key($n, $nets)));
	if (!$found) return [];
	$brief = fn($ua) => imgboard_fp_ua_brief((string)$ua);
	$in = implode(',', array_map([$pdo, 'quote'], array_map('strval', [...$found, $device])));
	$info = [];
	$q = query("SELECT t.`stable_hash`, t.`user_agent`, t.`components`, t.`last_seen`, t.`ip`, t.`cookie_id` FROM ``imgboard_fp`` t
		JOIN (SELECT MAX(`id`) AS `id` FROM ``imgboard_fp`` WHERE `stable_hash` IN ($in) GROUP BY `stable_hash`) m ON m.`id` = t.`id`");
	foreach ($q ? $q->fetchAll(PDO::FETCH_ASSOC) : [] as $r) $info[$r['stable_hash']] = $r;
	$name = function (string $d) use ($info) {
		static $names = [];
		return $names[$d] ??= imgboard_browser_identify((array)json_decode((string)imgboard_fp_decrypt($info[$d]['components']), true), [], (string)$info[$d]['user_agent']);
	};
	$own = isset($info[$device]) ? $brief($info[$device]['user_agent'])['browser'] : '';
	$out = []; $common = imgboard_fp_sig_holders('machine', $key) > IMGBOARD_FP_COMMON_MACHINES;
	foreach ($found as $d) {
		$d = (string)$d;
		$b = isset($info[$d]) ? $brief($info[$d]['user_agent']) : null;
		if (!$b) continue;
		// The same browser is for the near matches to judge. LibreWolf and Firefox both say Firefox,
		// so look closer, but only when both reports are new enough to be sure.
		if ($b['browser'] === $own && !($name($device)['tested'] && $name($d)['tested'] && $name($device)['name'] !== $name($d)['name'])) continue;
		$out[] = ['hash' => $d, 'tag' => imgboard_fp_tag($d), 'browser' => $name($d)['label'],
			'ip' => $info[$d]['ip'], 'cookie' => $info[$d]['cookie_id'], 'last' => (int)$info[$d]['last_seen'], 'common' => $common];
	}
	usort($out, fn($a, $b) => $b['last'] <=> $a['last']);
	return array_slice($every ? $out : imgboard_fp_one_per_browser($out), 0, $limit);
}
const IMGBOARD_FP_COMMON_MACHINES = 12;

// A banned device this one looks like the same computer as, or null. Weak evidence: staff are
// told, and nothing is ever blocked because of it.
function imgboard_fp_machine_ban(string $device, string $ip, string $board): ?array {
	$key = imgboard_fp_sig_vector($device)['machine'] ?? '';
	$near = array_filter(imgboard_fp_same_machine($device, $key, [imgboard_net_key($ip)], 100, true), fn($m) => !$m['common']);
	if (!$near) return null;
	global $pdo;
	imgboard_fp_ban_ids_table();
	$in = implode(',', array_map(fn($m) => $pdo->quote($m['hash']), $near));
	$q = prepare("SELECT f.`device`, b.`id` FROM ``imgboard_fp_ban_ids`` f INNER JOIN ``bans`` b ON b.`id` = f.`ban_id`
		WHERE f.`device` IN ($in) AND (b.`expires` IS NULL OR b.`expires` > :now) AND (b.`board` IS NULL OR b.`board` = :board)
		ORDER BY b.`id` DESC LIMIT 1");
	$q->bindValue(':now', time(), PDO::PARAM_INT);
	$q->bindValue(':board', $board);
	$q->execute();
	if (!$ban = $q->fetch(PDO::FETCH_ASSOC)) return null;
	foreach ($near as $m) if ($m['hash'] === (string)$ban['device']) return $m + ['ban_id' => (int)$ban['id']];
	return null;
}

/* ---- Verdict ------------------------------------------------------------ */

// One headline and a few sentences from facts already on the page. Callers leave out what
// the viewer's rank may not see.
function imgboard_fp_verdict(array $f): array {
	$n = fn(int $c, string $one, string $many) => $c . ' ' . ($c === 1 ? $one : $many);
	$act = []; $watch = []; $info = [];

	if (!empty($f['active_bans'])) $act[] = 'Has ' . $n($f['active_bans'], 'active ban', 'active bans') . '.';
	if (!empty($f['ban_near'])) {
		$line = 'Matches a banned device by ' . $f['ban_near']['score'] . '% (FP ' . $f['ban_near']['tag'] . ', ban #' . $f['ban_near']['ban_id'] . ').'
			. (!empty($f['ban_near']['updated']) ? ' The browser has another version than the banned one.' : '');
		if (!empty($f['ban_near']['common'])) $watch[] = $line . ' That kind of device is common here, so this may be a different person.';
		else $act[] = $line;
	}
	if (!empty($f['tells'])) $watch[] = 'The browser contradicts itself in ' . $n(count($f['tells']), 'way', 'ways') . ', which points to faked details.';
	if (!empty($f['sfs'])) $watch[] = 'One of its addresses is on the StopForumSpam list.';
	if (!empty($f['alts'])) $watch[] = 'Probably the same person as ' . $n($f['alts'], 'other device', 'other devices') . ' on record.';
	if (!empty($f['machine_ban'])) $watch[] = 'Looks like the same computer as banned device FP ' . $f['machine_ban']['tag'] . ' (ban #' . $f['machine_ban']['ban_id'] . '), on the same network with another browser.';
	elseif (!empty($f['browsers'])) $watch[] = 'Probably also uses ' . $n($f['browsers'], 'other browser', 'other browsers') . ' on the same computer.';
	if (($f['cookies'] ?? 0) > 2) $watch[] = 'Used ' . $f['cookies'] . ' separate cookies, so it clears them or uses private windows.';
	if (($f['networks_today'] ?? 0) > 4) $watch[] = 'Changes address quickly: ' . $f['networks_today'] . ' networks in the last 24 hours.';
	foreach ($f['hints']['watch'] ?? [] as $line) $watch[] = $line;
	if (!empty($f['removed']) && $f['removed'] >= 3 && $f['removed'] > ($f['posts'] ?? 0)) $watch[] = 'Most of its posts are gone (deleted, pruned or refused).';

	if (!empty($f['browser']) && $f['browser']['tested']) {
		$b = $f['browser'];
		$info[] = 'Browser: ' . $b['label'] . ' (' . $b['sure_text'] . ')' . ($b['fake'] && $b['claim'] !== '' ? ', although it says ' . $b['claim'] : '') . '.';
	}
	if (!empty($f['privacy'])) $info[] = 'Privacy protection: ' . $f['privacy'] . '. This is not suspicious by itself.';
	foreach ($f['hints']['info'] ?? [] as $line) $info[] = $line;
	if (!empty($f['earlier'])) $info[] = 'The same browser is on record with ' . $n($f['earlier'], 'other fingerprint', 'other fingerprints') . '. Updates change it, and Firefox changes it at every start.';
	if (($f['networks'] ?? 0) > 1) $info[] = 'Seen on ' . $f['networks'] . ' networks.';
	$age = !empty($f['first']) ? time() - (int)$f['first'] : 0;
	$new = $age < 86400;
	if (!empty($f['first'])) $info[] = $new ? 'First seen less than a day ago.' : 'First seen ' . $n(intdiv($age, 86400), 'day', 'days') . ' ago.';
	$info[] = empty($f['posts']) ? 'No posts up right now.' : 'Has ' . $n($f['posts'], 'post', 'posts') . ' up.';

	if ($act) { $level = 'act'; $head = !empty($f['active_bans']) ? 'This visitor is banned.' : 'Looks like someone who is already banned.'; }
	elseif ($watch) { $level = 'watch'; $head = 'Worth a closer look.'; }
	elseif ($new) { $level = 'new'; $head = 'New here, so there is little to go on.'; }
	else { $level = 'ok'; $head = 'Nothing suspicious on record.'; }
	return ['level' => $level, 'headline' => $head, 'lines' => array_merge($act, $watch, $info)];
}

/* ---- Identity timeline -------------------------------------------------- */

// When each address, cookie, browser and device trait first turned up, newest first.
// $raw adds what needs the decrypted device data.
function imgboard_fp_timeline(string $hash, bool $raw): array {
	$seen = []; $events = []; $started = false;
	foreach (array_reverse(imgboard_fp_history($hash, 200)) as $h) {
		$headers = json_decode((string)imgboard_fp_decrypt($h['headers'] ?? ''), true) ?: [];
		$now = ['Address' => (string)$h['ip'], 'Cookie' => (string)$h['cookie_id']];
		$ua = is_string($headers['user-agent'] ?? null) ? $headers['user-agent'] : '';
		if ($ua !== '') {
			$b = imgboard_fp_ua_brief($ua);
			$now['Browser'] = trim($b['browser'] . ' ' . $b['version']) . ' on ' . $b['os'];
		}
		if ($raw && $h['source'] === 'fp') {
			$c = json_decode((string)imgboard_fp_decrypt($h['payload'] ?? ''), true)['components'] ?? null;
			if (is_array($c)) {
				$get = fn(string $g, string $k) => is_scalar($c[$g][$k] ?? null) ? (string)$c[$g][$k] : '';
				$now['Time zone'] = $get('locale', 'timezone');
				$now['Language'] = $get('nav', 'language');
				$now['Screen'] = $get('screen', 'width') !== '' ? $get('screen', 'width') . ' x ' . $get('screen', 'height') : '';
				$now['Graphics'] = $get('webgl', 'unmaskedRenderer') ?: $get('webgl', 'renderer');
				$now['Privacy'] = $get('privacy', 'label');
				$id = imgboard_browser_identify($c, $headers, $ua);
				$now['Identified browser'] = $id['tested'] && $id['label'] !== ($now['Browser'] ?? '') ? $id['label'] : '';
			}
		}
		$fresh = [];
		foreach ($now as $what => $value) {
			if ($value === '' || isset($seen[$what][$value])) continue;
			$first = empty($seen[$what]);
			$seen[$what][$value] = true;
			if ($started && $first) continue; // only now known, not changed
			$fresh[] = ['what' => $what, 'html' => $what === 'Cookie' ? imgboard_fp_id_show($value, 12) : htmlspecialchars(mb_strimwidth($value, 0, 160, '...'))];
		}
		if ($fresh) $events[] = ['time' => (int)$h['time'], 'first' => !$started, 'changes' => $fresh];
		$started = true;
	}
	return array_slice(array_reverse($events), 0, 60);
}

/* ---- Alerts: suspected ban evasion and raids ---------------------------- */

const IMGBOARD_FP_RAID_WINDOW = 600;

function imgboard_fp_alerts_table(): void {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_fp_alerts`` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`time` int(11) NOT NULL,
		`type` varchar(16) CHARACTER SET ascii NOT NULL,
		`fp_key` varchar(64) CHARACTER SET ascii NOT NULL DEFAULT '',
		`ban_id` int(11) NOT NULL DEFAULT 0,
		`board` varchar(58) NOT NULL DEFAULT '',
		`post` int(11) NOT NULL DEFAULT 0,
		`detail` text,
		`seen` tinyint(1) NOT NULL DEFAULT 0,
		PRIMARY KEY (`id`),
		KEY `k_type_time` (`type`, `time`),
		KEY `k_seen` (`seen`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

// Record one alert unless the same thing was raised within $quiet seconds.
function imgboard_fp_alert(string $type, array $a, int $quiet): bool {
	imgboard_fp_alerts_table();
	$q = prepare("SELECT 1 FROM ``imgboard_fp_alerts`` WHERE `type` = :t AND `fp_key` = :k AND `ban_id` = :b AND `time` > :since LIMIT 1");
	$q->bindValue(':t', $type);
	$q->bindValue(':k', (string)($a['fp_key'] ?? ''));
	$q->bindValue(':b', (int)($a['ban_id'] ?? 0), PDO::PARAM_INT);
	$q->bindValue(':since', time() - $quiet, PDO::PARAM_INT);
	$q->execute();
	if ($q->fetchColumn()) return false;
	$q = prepare("INSERT INTO ``imgboard_fp_alerts`` (`time`, `type`, `fp_key`, `ban_id`, `board`, `post`, `detail`) VALUES (:time, :t, :k, :b, :board, :post, :detail)");
	$q->bindValue(':time', time(), PDO::PARAM_INT);
	$q->bindValue(':t', $type);
	$q->bindValue(':k', (string)($a['fp_key'] ?? ''));
	$q->bindValue(':b', (int)($a['ban_id'] ?? 0), PDO::PARAM_INT);
	$q->bindValue(':board', (string)($a['board'] ?? ''));
	$q->bindValue(':post', (int)($a['post'] ?? 0), PDO::PARAM_INT);
	$q->bindValue(':detail', (string)($a['detail'] ?? ''));
	$q->execute();
	return true;
}

// Alerts name fingerprints, addresses and bans across boards.
function imgboard_fp_alerts_level(): int {
	global $config;
	return max($config['mod']['show_ip'], $config['mod']['view_banlist']);
}

function imgboard_fp_alerts_allowed(): bool {
	return $GLOBALS['mod'] && hasPermission(imgboard_fp_alerts_level(), '*');
}

function imgboard_fp_alerts_count(): int {
	if (!imgboard_fp_alerts_allowed()) return 0;
	try {
		imgboard_flood_alert();
		imgboard_fp_alerts_table();
		$q = query("SELECT COUNT(*) FROM ``imgboard_fp_alerts`` WHERE `seen` = 0");
		return $q ? (int)$q->fetchColumn() : 0;
	} catch (\Throwable $e) { return 0; }
}

// After a visitor's post went up or was held: does the device match a banned one?
function imgboard_fp_after_post(string $board, int $post, ?string $device): void {
	try {
		if (imgboard_fp_precise_ban_mode() !== 'off' && $device) {
			$m = imgboard_fp_precise_ban_match($device);
			if ($m !== null && !$m['precise']['common'] && (empty($m['board']) || $m['board'] === $board)) {
				$new = imgboard_fp_alert('ban_alt', [
					'fp_key' => $device, 'ban_id' => (int)$m['id'], 'board' => $board, 'post' => $post,
					'detail' => 'Matches banned device [fp:' . $m['precise']['device'] . '] by ' . $m['precise']['score'] . '%.',
				], 86400);
				if ($new) imgboard_push_send('Possible ban evasion', 'A poster closely matches a banned device.', '/mod.php?/fp-alerts', imgboard_fp_alerts_level(), '*');
			} elseif ($m === null && ($m = imgboard_fp_machine_ban($device, (string)($_SERVER['REMOTE_ADDR'] ?? ''), $board))) {
				$new = imgboard_fp_alert('ban_alt', [
					'fp_key' => $device, 'ban_id' => $m['ban_id'], 'board' => $board, 'post' => $post,
					'detail' => 'Looks like the same computer as banned device [fp:' . $m['hash'] . '], on the same network with another browser (' . $m['browser'] . ' was banned). This can also be someone in the same home.',
				], 86400);
				if ($new) imgboard_push_send('Possible ban evasion', 'A poster looks like a banned visitor using another browser.', '/mod.php?/fp-alerts', imgboard_fp_alerts_level(), '*');
			}
		}
		imgboard_fp_raid_check();
	} catch (\Throwable $e) {
		error_log('fingerprint alert failed: ' . $e->getMessage());
	}
}

// Whether these sightings (newest first: ip, cookie_id, stable_hash, first_seen) are a raid.
// Counts networks, since one privacy browser makes a new fingerprint every session.
function imgboard_fp_raid_measure(array $rows, int $now, int $limit): ?array {
	$start = $now - IMGBOARD_FP_RAID_WINDOW;
	$known = []; $nets = []; $devices = []; $before = []; $oldest = $now;
	foreach ($rows as $r) {
		if ((int)$r['first_seen'] < $start) {
			if ($r['cookie_id'] !== '') $known[$r['cookie_id']] = true;
			$net = imgboard_net_key((string)$r['ip']);
			$before[$net] = true;
			$oldest = min($oldest, (int)$r['first_seen']);
		}
	}
	foreach ($rows as $r) {
		if ((int)$r['first_seen'] < $start || isset($known[$r['cookie_id']])) continue;
		$net = imgboard_net_key((string)$r['ip']);
		if ($net === '' || isset($before[$net])) continue;
		$nets[$net] = true;
		$devices[$r['stable_hash']] = true;
	}
	$new = min(count($nets), count($devices));
	$usual = $before ? count($before) / max(1, ($start - $oldest) / IMGBOARD_FP_RAID_WINDOW) : 0;
	return $new >= max($limit, (int)ceil($usual * 4)) ? ['new' => $new, 'usual' => round($usual, 1), 'devices' => array_keys($devices)] : null;
}

function imgboard_fp_raid_check(): void {
	global $config;
	$limit = (int)imgboard_setting_get('fp_raid_limit', '12');
	if ($limit < 1) return; // 0 turns it off
	if (!empty($config['cache']['enabled'])) {
		if (Cache::get('fp_raid_check')) return;
		Cache::set('fp_raid_check', 1, 15);
	}
	$q = query("SELECT `ip`, `cookie_id`, `stable_hash`, `first_seen` FROM ``imgboard_fp`` ORDER BY `id` DESC LIMIT 1500");
	$raid = $q ? imgboard_fp_raid_measure($q->fetchAll(PDO::FETCH_ASSOC), time(), $limit) : null;
	if (!$raid) return;
	$minutes = intdiv(IMGBOARD_FP_RAID_WINDOW, 60);
	$text = "{$raid['new']} new visitors in $minutes minutes (usually about {$raid['usual']}).";
	if (imgboard_fp_alert('raid', ['detail' => $text . "\n" . implode(',', array_slice($raid['devices'], 0, 50))], 1800)) {
		imgboard_push_send('Possible raid', $text, '/mod.php?/fp-alerts', imgboard_fp_alerts_level(), '*');
		imgboard_attack_mode_auto();
	}
}

// ?/fp-alerts
function mod_fp_alerts($ctx) {
	global $config, $mod;
	if (!imgboard_fp_alerts_allowed()) error($config['error']['noaccess']);
	imgboard_fp_alerts_table();
	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		if (isset($_POST['raid_limit'])) {
			if (!hasPermission($config['mod']['edit_protection'], '*')) error($config['error']['noaccess']);
			$limit = max(0, min(1000, (int)$_POST['raid_limit']));
			imgboard_setting_set('fp_raid_limit', (string)$limit);
			modLog('Set the raid alert to ' . ($limit ? $limit . ' new visitors' : 'off'));
		} else {
			query("UPDATE ``imgboard_fp_alerts`` SET `seen` = 1 WHERE `seen` = 0") or error(db_error());
			query("DELETE FROM ``imgboard_fp_alerts`` WHERE `time` < " . (time() - 90 * 86400)) or error(db_error());
		}
		header('Location: ?/' . imgboard_mod_ext('fp-alerts'), true, $config['redirect_http']);
		return;
	}
	$q = query("SELECT * FROM ``imgboard_fp_alerts`` ORDER BY `id` DESC LIMIT 100") or error(db_error());
	$alerts = $q->fetchAll(PDO::FETCH_ASSOC);
	foreach ($alerts as &$a) {
		list($text, $devices) = array_pad(explode("\n", (string)$a['detail'], 2), 2, '');
		// Alerts from before 2.6.3 hold the plain hash of the other device.
		if (!imgboard_fp_can_raw()) $text = preg_replace('/ FP [a-f0-9]{16}\b/', '', $text);
		$a['html'] = preg_replace_callback('/\[fp:([a-f0-9]{8,32})\]/', fn($m) => '<a href="?/fp/' . imgboard_fp_ref($m[1]) . '">FP ' . imgboard_fp_show($m[1]) . '</a>', htmlspecialchars($text));
		$a['devices'] = array_values(array_filter(explode(',', $devices), fn($d) => preg_match('/\A[a-f0-9]{8,32}\z/', $d)));
		$a['link'] = $a['post'] && $a['board'] !== '' ? '?/' . sprintf($config['board_path'], $a['board']) : '';
	}
	unset($a);
	echo mod_page('Detegrity alerts', 'mod/fp_alerts.html', [
		'alerts'     => $alerts,
		'raid_limit' => (int)imgboard_setting_get('fp_raid_limit', '12'),
		'can_edit'   => hasPermission($config['mod']['edit_protection'], '*'),
		'token'      => make_secure_link_token('fp-alerts'),
	], $mod);
}
