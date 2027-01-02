<?php
/*
 *  Optional outside services (?/apis): AbuseIPDB, Cloudflare attack mode, leaked-password check.
 *  All are off until someone turns them on. If a service does not answer, the site carries on
 *  as if it were off.
 */
defined('TINYBOARD') or exit;

// One HTTPS request to a fixed service. Never follows redirects. Returns [status, body];
// status 0 means no answer.
function imgboard_api_request(string $method, string $url, array $headers = [], ?string $body = null): array {
	$c = curl_init($url);
	curl_setopt_array($c, [
		CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5,
		CURLOPT_USERAGENT => 'imageboard',
	]);
	if ($body !== null) curl_setopt($c, CURLOPT_POSTFIELDS, $body);
	$out = curl_exec($c);
	$status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
	return $out === false ? [0, ''] : [$status, (string)$out];
}

/* ---- Staff push notifications ------------------------------------------- */

// The server posts to this address itself, so only the browsers' own push services are taken: anything
// else could be a machine on the server's network.
function imgboard_push_endpoint_ok(string $url): bool {
	return strlen($url) <= 512 && preg_match('~\Ahttps://(?:fcm\.googleapis\.com|(?:[a-z0-9-]+\.)*(?:push\.services\.mozilla\.com|notify\.windows\.com|push\.apple\.com))/[\x21-\x7e]+\z~i', $url) === 1;
}

/* ---- AbuseIPDB ---------------------------------------------------------- */

function imgboard_abuseipdb_on(): bool {
	return imgboard_setting_get('abuseipdb_enabled', '') === '1' && imgboard_setting_get('abuseipdb_key', '') !== '';
}

// After a service fails or says no, leave it alone for a while. Otherwise every new visitor
// would hold a PHP worker until the request times out.
function imgboard_service_pause(string $name, int $seconds): void {
	imgboard_setting_set('pause_' . $name, (string)(time() + $seconds));
}

function imgboard_service_paused(string $name): bool {
	return (int)imgboard_setting_get('pause_' . $name, '0') > time();
}

function imgboard_abuse_cache_table(): void {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_abuse_cache`` (
		`ip` varchar(45) CHARACTER SET ascii NOT NULL,
		`score` tinyint(3) unsigned DEFAULT NULL,
		`reports` int(11) NOT NULL DEFAULT 0,
		`time` int(11) NOT NULL,
		PRIMARY KEY (`ip`), KEY `time` (`time`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
}

// ['score' => 0-100, 'reports' => n], or null when unknown. Each address is asked about once a day.
function imgboard_ip_abuse(string $ip): ?array {
	global $config;
	if (!imgboard_abuseipdb_on() || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return null;
	imgboard_abuse_cache_table();
	$q = prepare("SELECT `score`, `reports`, `time` FROM ``imgboard_abuse_cache`` WHERE `ip` = :ip");
	$q->bindValue(':ip', $ip);
	$q->execute() or error(db_error($q));
	$r = $q->fetch(PDO::FETCH_ASSOC);
	// a failed lookup (no score) is tried again after ten minutes
	if ($r && time() - $r['time'] < ($r['score'] === null ? 600 : 86400)) {
		return $r['score'] === null ? null : ['score' => (int)$r['score'], 'reports' => (int)$r['reports']];
	}
	if (imgboard_service_paused('abuseipdb')) return null;
	$api = $config['imgboard_api_urls']['abuseipdb'] ?? 'https://api.abuseipdb.com/api/v2';
	list($status, $body) = imgboard_api_request('GET', $api . '/check?maxAgeInDays=90&ipAddress=' . rawurlencode($ip),
		['Key: ' . imgboard_setting_get('abuseipdb_key', ''), 'Accept: application/json']);
	if ($status !== 200) imgboard_service_pause('abuseipdb', $status === 429 ? 3600 : 60); // 429: the day's lookups are used up
	$data = $status === 200 ? (json_decode($body, true)['data'] ?? null) : null;
	$score = isset($data['abuseConfidenceScore']) ? max(0, min(100, (int)$data['abuseConfidenceScore'])) : null;
	$reports = max(0, (int)($data['totalReports'] ?? 0));
	$q = prepare("REPLACE INTO ``imgboard_abuse_cache`` (`ip`, `score`, `reports`, `time`) VALUES (:ip, :s, :r, :t)");
	$q->bindValue(':ip', $ip);
	$q->bindValue(':s', $score, $score === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
	$q->bindValue(':r', $reports, PDO::PARAM_INT);
	$q->bindValue(':t', time(), PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	if (random_int(1, 200) === 1) query("DELETE FROM ``imgboard_abuse_cache`` WHERE `time` < " . (time() - 30 * 86400));
	return $score === null ? null : ['score' => $score, 'reports' => $reports];
}

// Should a visitor's post be refused because of the address's score? 0 = never refuse.
function imgboard_abuse_rejects(string $ip): bool {
	$limit = (int)imgboard_setting_get('abuseipdb_reject', '0');
	if ($limit < 1) return false;
	$abuse = imgboard_ip_abuse($ip);
	return $abuse !== null && $abuse['score'] >= $limit;
}

/* ---- Listed addresses: block every page, or show the Screamer ------------ */

// A visitor is checked once a day in the background (fp.php) and when posting. What to do with
// a listed one is set at ?/apis. nginx applies it to every page, static ones included, through
// one flag file per address. Blocked visitors no longer reach PHP, so a flag ends after a week
// and they are checked again.
const IMGBOARD_LISTED_ACTIONS = ['block', 'screamer'];
const IMGBOARD_LISTED_SECONDS = 7 * 86400;

// The services that act on a listed address: name => [action, lowest score].
function imgboard_listed_rules(): array {
	global $config;
	$rules = [];
	$on = ['sfs' => !empty($config['imgboard_sfs']['enabled']), 'abuseipdb' => imgboard_abuseipdb_on()];
	foreach (array_filter($on) as $name => $_) {
		$action = imgboard_setting_get($name . '_action', '');
		if (in_array($action, IMGBOARD_LISTED_ACTIONS, true)) {
			$rules[$name] = [$action, (int)imgboard_setting_get($name . '_action_from', $name === 'sfs' ? '0' : '25')];
		}
	}
	return $rules;
}

// Every address known to be listed: ip => action. One address, or all of them.
function imgboard_listed_known(?string $ip = null): array {
	$out = [];
	foreach (imgboard_listed_rules() as $name => list($action, $from)) {
		if ($name === 'sfs') {
			imgboard_sfs_cache_table();
			$sql = "SELECT `ip` FROM ``imgboard_sfs_cache`` WHERE `listed` = 1 AND IFNULL(`confidence`, 0) >= :from";
		} else {
			imgboard_abuse_cache_table();
			$sql = "SELECT `ip` FROM ``imgboard_abuse_cache`` WHERE `score` >= :from";
		}
		$q = prepare($sql . ' AND `time` > :since' . ($ip === null ? '' : ' AND `ip` = :ip'));
		$q->bindValue(':from', $name === 'sfs' ? $from : max(1, $from), PDO::PARAM_INT);
		$q->bindValue(':since', time() - IMGBOARD_LISTED_SECONDS, PDO::PARAM_INT);
		if ($ip !== null) $q->bindValue(':ip', $ip);
		$q->execute() or error(db_error($q));
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $found) {
			if (($out[$found] ?? '') !== 'screamer') $out[$found] = $action;
		}
	}
	if (!$out) return [];

	$allow = imgboard_ip_lines(imgboard_setting_get('listed_allow', ''));
	imgboard_rate_table();
	$staff = query("SELECT `client` FROM ``imgboard_rate`` WHERE `what` = 'staff' AND `until` > " . time()) or error(db_error());
	$staff = array_flip($staff->fetchAll(PDO::FETCH_COLUMN));
	return array_filter($out, fn($found) => !isset($staff[imgboard_client_key((string)$found)]) && !imgboard_ip_blocked((string)$found, $allow), ARRAY_FILTER_USE_KEY);
}

// What to do with this visitor: '', 'block' or 'screamer'. $ask = look the address up first if
// it was not looked up today.
function imgboard_listed_action(string $ip, bool $ask = false): string {
	$rules = imgboard_listed_rules();
	if (!$rules) return '';
	if ($ask && !imgboard_flood_on()) {
		$sfs = isset($rules['sfs']) ? imgboard_ip_sfs($ip) : ['listed' => false];
		// AbuseIPDB allows few lookups a day, so it is not asked when the answer cannot matter.
		if (isset($rules['abuseipdb']) && !($sfs['listed'] && (imgboard_listed_known($ip)[$ip] ?? '') === 'screamer')) imgboard_ip_abuse($ip);
	}
	return imgboard_listed_known($ip)[$ip] ?? '';
}

function imgboard_listed_dir(string $action): string {
	return imgboard_ipblock_flag_dir() . '/listed-' . $action;
}

// Set the visitor's flag for nginx, or take it away ('').
function imgboard_listed_flag(string $ip, string $action): void {
	if (@inet_pton($ip) === false) return;
	foreach (IMGBOARD_LISTED_ACTIONS as $a) {
		$file = imgboard_listed_dir($a) . '/' . $ip;
		if ($a !== $action) { if (file_exists($file)) @unlink($file); continue; }
		if (!is_dir(dirname($file))) @mkdir(dirname($file), 0755, true);
		if (!file_exists($file) && !@touch($file)) error_log('listed address not blocked: cannot write to the web root');
	}
}

// Make the flags match the settings and what is known. Runs after a change and once an hour.
function imgboard_listed_sync(): void {
	imgboard_setting_set('listed_synced', (string)time());
	$known = imgboard_listed_known();
	foreach (IMGBOARD_LISTED_ACTIONS as $a) {
		foreach (glob(imgboard_listed_dir($a) . '/*') ?: [] as $file) {
			if (($known[basename($file)] ?? '') !== $a) @unlink($file);
		}
	}
	foreach ($known as $ip => $action) imgboard_listed_flag((string)$ip, $action);
}

// How many addresses are blocked or screamed at right now.
function imgboard_listed_counts(): array {
	$out = [];
	foreach (IMGBOARD_LISTED_ACTIONS as $a) $out[$a] = count(glob(imgboard_listed_dir($a) . '/*') ?: []);
	return $out;
}

// fp.php calls this for each visitor. True when they have to leave.
function imgboard_listed_visit(string $ip): bool {
	if (!imgboard_listed_rules()) return false;
	if (time() - (int)imgboard_setting_get('listed_synced', '0') > 3600) imgboard_listed_sync();
	$action = imgboard_listed_action($ip, true);
	imgboard_listed_flag($ip, $action);
	return $action !== '';
}

// The address of someone logged in as staff is never blocked, for 30 days at a time.
function imgboard_listed_staff(): void {
	if (!imgboard_listed_rules()) return;
	if (!imgboard_rate_count('staff')) imgboard_rate_hit('staff', 30 * 86400);
	imgboard_listed_flag((string)$_SERVER['REMOTE_ADDR'], '');
}

// Called on every request, like imgboard_enforce_ip_block(): covers a listed visitor who has no
// flag yet. The mod panel stays open, and fp.php answers for itself.
function imgboard_enforce_listed(): void {
	global $config;
	static $done = false;
	if ($done || PHP_SAPI === 'cli' || empty($_SERVER['REMOTE_ADDR'])) return;
	$done = true;
	$script = basename($_SERVER['SCRIPT_NAME'] ?? '');
	if (in_array($script, ['mod.php', 'fp.php'], true)) return;
	try {
		$ip = (string)$_SERVER['REMOTE_ADDR'];
		$action = imgboard_listed_action($ip, $script === 'post.php' && $_SERVER['REQUEST_METHOD'] === 'POST');
		if ($action === '') return;
		imgboard_listed_flag($ip, $action);
	} catch (\Throwable $e) {
		error_log('listed address check failed: ' . $e->getMessage());
		return;
	}
	if ($action === 'screamer') {
		if ($script === 'banned.php') return; // it shows the page
		header('Cache-Control: no-store');
		header('Location: ' . $config['root'] . 'banned.php', true, 303);
		exit;
	}
	http_response_code(403);
	header('Content-Type: text/plain; charset=utf-8');
	exit('403 Forbidden');
}

// banned.php: the same page a Screamer ban shows.
function imgboard_listed_screamer(): void {
	global $config;
	if (imgboard_listed_action((string)$_SERVER['REMOTE_ADDR']) !== 'screamer') return;
	http_response_code(403);
	header('Cache-Control: no-store');
	header('Content-Type: text/html; charset=utf-8');
	exit(Element('banned_screamer.html', ['config' => $config]));
}

/* ---- Cloudflare attack mode --------------------------------------------- */

const IMGBOARD_CF_AUTO_SECONDS = 3600; // how long an automatic attack mode lasts

function imgboard_cf_ready(): bool {
	return imgboard_setting_get('cf_zone', '') !== '' && imgboard_setting_get('cf_token', '') !== '';
}

// Read ($level = null) or set the zone's security level. Returns the level, or null on failure.
function imgboard_cf_level(?string $level = null): ?string {
	global $config;
	if (!imgboard_cf_ready()) return null;
	$api = $config['imgboard_api_urls']['cloudflare'] ?? 'https://api.cloudflare.com/client/v4';
	list($status, $body) = imgboard_api_request($level === null ? 'GET' : 'PATCH',
		$api . '/zones/' . imgboard_setting_get('cf_zone', '') . '/settings/security_level',
		['Authorization: Bearer ' . imgboard_setting_get('cf_token', ''), 'Content-Type: application/json'],
		$level === null ? null : json_encode(['value' => $level]));
	$data = json_decode($body, true);
	if ($status !== 200 || empty($data['success'])) {
		error_log("Cloudflare security level: HTTP $status");
		return null;
	}
	return (string)($data['result']['value'] ?? '');
}

// Turn attack mode on for $seconds (0 = until someone turns it off). False if Cloudflare refused.
function imgboard_attack_mode_on(int $seconds): bool {
	$before = imgboard_cf_level();
	if ($before === null || imgboard_cf_level('under_attack') !== 'under_attack') return false;
	if ($before !== 'under_attack') imgboard_setting_set('cf_level_before', $before);
	imgboard_setting_set('cf_attack', $seconds ? (string)(time() + $seconds) : 'on');
	return true;
}

function imgboard_attack_mode_off(): bool {
	$level = imgboard_setting_get('cf_level_before', 'medium');
	if (!in_array($level, ['off', 'essentially_off', 'low', 'medium', 'high'], true)) $level = 'medium';
	if (imgboard_cf_level($level) !== $level) return false;
	imgboard_setting_set('cf_attack', '');
	return true;
}

// Called on a raid alert.
function imgboard_attack_mode_auto(): void {
	if (imgboard_setting_get('cf_auto', '') === '1' && imgboard_setting_get('cf_attack', '') === '' && imgboard_attack_mode_on(IMGBOARD_CF_AUTO_SECONDS)) {
		imgboard_fp_alert('attack', ['detail' => 'Attack mode was turned on because of the raid. It ends by itself in ' . intdiv(IMGBOARD_CF_AUTO_SECONDS, 60) . ' minutes.'], 60);
	}
}

// End an attack mode whose time is up. Called from fp.php, which every page view reaches.
function imgboard_attack_mode_expire(): void {
	global $config;
	$until = imgboard_setting_get('cf_attack', '');
	if (!ctype_digit($until) || (int)$until > time()) return;
	if (!empty($config['cache']['enabled'])) {
		if (Cache::get('cf_attack_expire')) return;
		Cache::set('cf_attack_expire', 1, 60);
	}
	imgboard_attack_mode_off();
}

function mod_attack_mode($ctx) {
	global $config, $mod;
	if (!hasPermission($config['mod']['attack_mode'], '*')) error($config['error']['noaccess']);
	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		if (!imgboard_cf_ready()) error('Cloudflare is not set up yet. The Admin can add it under APIs & integrations.');
		$on = ($_POST['attack'] ?? '') === 'on';
		$ok = $on ? imgboard_attack_mode_on(!empty($_POST['hours']) ? max(1, min(48, (int)$_POST['hours'])) * 3600 : 0) : imgboard_attack_mode_off();
		if (!$ok) error('Cloudflare did not accept the change. Check the zone ID and the token under APIs & integrations.');
		modLog('Attack mode turned ' . ($on ? 'on' : 'off'));
		header('Location: ?/' . imgboard_mod_ext('attack-mode'), true, $config['redirect_http']);
		return;
	}
	$state = imgboard_setting_get('cf_attack', '');
	echo mod_page('Attack mode', 'mod/attack_mode.html', [
		'ready' => imgboard_cf_ready(),
		'level' => imgboard_cf_level(),
		'until' => ctype_digit($state) ? (int)$state : 0,
		'auto'  => imgboard_setting_get('cf_auto', '') === '1',
		'can_configure' => hasPermission($config['mod']['edit_apis'], '*'),
		'token' => make_secure_link_token('attack-mode'),
	], $mod);
}

/* ---- Leaked passwords --------------------------------------------------- */

// Is this password in a known leak? Only the first five characters of its SHA-1 are sent, so
// the service never learns the password. False when the check is off or unanswered.
function imgboard_password_leaked(string $password): bool {
	global $config;
	if (imgboard_setting_get('pwned_enabled', '') !== '1') return false;
	$sha = strtoupper(sha1($password));
	$api = $config['imgboard_api_urls']['pwned'] ?? 'https://api.pwnedpasswords.com';
	list($status, $body) = imgboard_api_request('GET', $api . '/range/' . substr($sha, 0, 5), ['Add-Padding: true']);
	return $status === 200 && preg_match('/^' . substr($sha, 5) . ':0*[1-9]/m', $body) === 1;
}
