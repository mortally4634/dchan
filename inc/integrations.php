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

/* ---- AbuseIPDB ---------------------------------------------------------- */

function imgboard_abuseipdb_on(): bool {
	return imgboard_setting_get('abuseipdb_enabled', '') === '1' && imgboard_setting_get('abuseipdb_key', '') !== '';
}

// ['score' => 0-100, 'reports' => n], or null when unknown. Each address is asked about once a day.
function imgboard_ip_abuse(string $ip): ?array {
	global $config;
	if (!imgboard_abuseipdb_on() || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return null;
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_abuse_cache`` (
		`ip` varchar(45) CHARACTER SET ascii NOT NULL,
		`score` tinyint(3) unsigned DEFAULT NULL,
		`reports` int(11) NOT NULL DEFAULT 0,
		`time` int(11) NOT NULL,
		PRIMARY KEY (`ip`), KEY `time` (`time`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
	$q = prepare("SELECT `score`, `reports`, `time` FROM ``imgboard_abuse_cache`` WHERE `ip` = :ip");
	$q->bindValue(':ip', $ip);
	$q->execute() or error(db_error($q));
	$r = $q->fetch(PDO::FETCH_ASSOC);
	// a failed lookup (no score) is tried again after ten minutes
	if ($r && time() - $r['time'] < ($r['score'] === null ? 600 : 86400)) {
		return $r['score'] === null ? null : ['score' => (int)$r['score'], 'reports' => (int)$r['reports']];
	}
	$api = $config['imgboard_api_urls']['abuseipdb'] ?? 'https://api.abuseipdb.com/api/v2';
	list($status, $body) = imgboard_api_request('GET', $api . '/check?maxAgeInDays=90&ipAddress=' . rawurlencode($ip),
		['Key: ' . imgboard_setting_get('abuseipdb_key', ''), 'Accept: application/json']);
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
		if (!imgboard_cf_ready()) error('Cloudflare is not set up yet. A Manager can add it under APIs & integrations.');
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
