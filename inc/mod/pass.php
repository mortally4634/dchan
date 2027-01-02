<?php

/*
 *  Pass system
 *  -----------
 *  A "Pass" (the name is set by admins on ?/passes) is a poster account, separate from
 *  staff accounts. People apply on /pass.php with a username, password, a reason and an
 *  optional email; a Mod or higher approves or rejects the application on ?/passes,
 *  and can revoke (with a reason) or restore a pass later.
 *
 *  While logged in to an active pass, a poster:
 *    - skips Media Pending Approval: their files show straight away (links are still
 *      held by LPA, and boards with Post Pending approval still hold their posts unless
 *      $config['pass']['skip_ppa'] is on; hidden-service posts are always held),
 *    - posts faster: every flood filter's wait is multiplied by flood_multiplier,
 *    - skips the captcha / Turnstile (when skip_captcha is on; never on hidden services),
 *    - may post on pass-only boards.
 *
 *  Pass-only boards: ticked on the new/edit board form and listed in the imgboard_settings
 *  row `pass_boards`. Anyone can read them; only pass holders and staff can post.
 *
 *  Settings live in $config['pass'] (inc/config.php). Loaded from inc/mod/pending.php.
 */

use Vichan\Context;

defined('TINYBOARD') or exit;

global $config;

$config['mod']['custom_pages']['/passes'] = 'secure_POST passes';

const IMGBOARD_PASS_COOKIE = 'imgboard_pass';

/* ----------------------------------------------------------------------- *
 *  Tables
 * ----------------------------------------------------------------------- */

function imgboard_pass_tables(): void {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``passes`` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`username` varchar(32) NOT NULL,
		`password` varchar(255) NOT NULL,
		`email` varchar(254) DEFAULT NULL,
		`reason` text NOT NULL,
		`status` enum('pending','active','rejected','revoked') NOT NULL DEFAULT 'pending',
		`applied_at` int(10) unsigned NOT NULL,
		`applied_ip` varchar(39) CHARACTER SET ascii DEFAULT NULL,
		`decided_at` int(10) unsigned DEFAULT NULL,
		`decided_by` varchar(64) DEFAULT NULL,
		`revoke_reason` text DEFAULT NULL,
		`last_login` int(10) unsigned DEFAULT NULL,
		`last_ip` varchar(39) CHARACTER SET ascii DEFAULT NULL,
		PRIMARY KEY (`id`),
		UNIQUE KEY `username` (`username`),
		KEY `status` (`status`),
		KEY `applied_ip` (`applied_ip`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());

	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``pass_sessions`` (
		`token` char(64) CHARACTER SET ascii NOT NULL,
		`pass_id` int(10) unsigned NOT NULL,
		`created` int(10) unsigned NOT NULL,
		`expires` int(10) unsigned NOT NULL,
		PRIMARY KEY (`token`),
		KEY `pass_id` (`pass_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());

	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``pass_login_fails`` (
		`ip` varchar(39) CHARACTER SET ascii NOT NULL,
		`time` int(10) unsigned NOT NULL,
		KEY `ip_time` (`ip`, `time`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());

	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``pass_apply_lifts`` (
		`ip` varchar(39) CHARACTER SET ascii NOT NULL,
		`time` int(10) unsigned NOT NULL,
		PRIMARY KEY (`ip`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
}

/* ----------------------------------------------------------------------- *
 *  Settings
 * ----------------------------------------------------------------------- */

function imgboard_pass_cfg(string $key, $default = null) {
	global $config;
	return $config['pass'][$key] ?? $default;
}

// The admin-chosen name of the pass ("Pass", "Gold Account", ...).
function imgboard_pass_name(?string $renamed = null): string {
	static $name = null;
	if ($renamed !== null) {
		$name = $renamed;
	}
	if ($name === null) {
		$name = imgboard_setting_get('pass_name', (string)imgboard_pass_cfg('default_name', 'Pass'));
	}
	return $name;
}

/* ----------------------------------------------------------------------- *
 *  Pass-only boards
 * ----------------------------------------------------------------------- */

function imgboard_pass_boards(bool $reset = false): array {
	static $list = null;
	if ($list === null || $reset) {
		$raw = imgboard_setting_get('pass_boards', '');
		$list = $raw === '' ? [] : array_values(array_filter(explode(',', $raw), 'strlen'));
	}
	return $list;
}

function imgboard_is_pass_board(string $uri): bool {
	return in_array($uri, imgboard_pass_boards(), true);
}

// Turn pass-only posting on or off for a board. Returns true if it changed.
function imgboard_pass_board_set(string $uri, bool $on): bool {
	$list = imgboard_pass_boards();
	$had = in_array($uri, $list, true);
	$list = $on ? array_merge($list, [$uri]) : array_diff($list, [$uri]);
	imgboard_setting_set('pass_boards', implode(',', array_values(array_unique($list))));
	imgboard_pass_boards(true);
	return $had !== $on;
}

// Drop a deleted board from the list.
function imgboard_pass_board_forget(string $uri): void {
	$list = array_diff(imgboard_pass_boards(), [$uri]);
	imgboard_setting_set('pass_boards', implode(',', array_values($list)));
	imgboard_pass_boards(true);
}

/* ----------------------------------------------------------------------- *
 *  Rate limits
 * ----------------------------------------------------------------------- */

const IMGBOARD_PASS_LOGIN_WINDOW = 15 * 60;
const IMGBOARD_PASS_APPLY_WINDOW = 60 * 60;

// Visitors currently locked out of logging in, applying or answering captchas, with when each
// block ends. Keyed like the limits themselves: an IPv6 visitor is a whole /64.
function imgboard_pass_blocked(): array {
	$rows = function (string $sql, int $window): array {
		$q = prepare($sql);
		$q->bindValue(':since', time() - $window, PDO::PARAM_INT);
		$q->execute() or error(db_error($q));
		return $q->fetchAll(PDO::FETCH_ASSOC);
	};
	$hits = ['login' => [], 'apply' => []];
	foreach ($rows("SELECT `ip`, `time` FROM ``pass_login_fails`` WHERE `time` > :since ORDER BY `time`", IMGBOARD_PASS_LOGIN_WINDOW) as $r) {
		$hits['login'][imgboard_client_key((string)$r['ip'])][] = (int)$r['time'];
	}
	$lifted = array_column($rows("SELECT `ip`, `time` FROM ``pass_apply_lifts`` WHERE `time` > :since", IMGBOARD_PASS_APPLY_WINDOW), 'time', 'ip');
	foreach ($rows("SELECT `applied_ip` AS `ip`, `applied_at` AS `time` FROM ``passes`` WHERE `applied_at` > :since ORDER BY `applied_at`", IMGBOARD_PASS_APPLY_WINDOW) as $r) {
		$key = imgboard_client_key((string)$r['ip']);
		if ((int)$r['time'] > (int)($lifted[$key] ?? 0)) $hits['apply'][$key][] = (int)$r['time'];
	}
	$out = [];
	foreach (['login' => [IMGBOARD_PASS_LOGIN_WINDOW, (int)imgboard_pass_cfg('max_login_fails', 10)],
			'apply' => [IMGBOARD_PASS_APPLY_WINDOW, (int)imgboard_pass_cfg('applications_per_hour', 3)]] as $type => [$window, $max]) {
		foreach ($hits[$type] as $ip => $times) {
			if ($ip !== '' && count($times) >= $max) {
				$out[] = ['type' => $type, 'ip' => (string)$ip, 'count' => count($times),
					'until' => $times[count($times) - $max] + $window];
			}
		}
	}
	imgboard_rate_table();
	$q = query("SELECT `client`, `n`, `until` FROM ``imgboard_rate`` WHERE `what` = 'captcha' AND `until` > " . time()
		. " AND `n` >= " . IMGBOARD_CAPTCHA_MAX_WRONG . " ORDER BY `until`") or error(db_error());
	foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
		$out[] = ['type' => 'captcha', 'ip' => $r['client'], 'count' => (int)$r['n'], 'until' => (int)$r['until']];
	}
	return $out;
}

function imgboard_pass_unblock(string $type, string $ip): void {
	if ($type === 'login') {
		$q = prepare("DELETE FROM ``pass_login_fails`` WHERE `ip` = :ip");
	} elseif ($type === 'captcha') {
		$q = prepare("DELETE FROM ``imgboard_rate`` WHERE `what` = 'captcha' AND `client` = :ip");
	} else {
		// Applications are kept; the limit just stops counting the ones before now.
		$q = prepare("REPLACE INTO ``pass_apply_lifts`` (`ip`, `time`) VALUES (:ip, :t)");
		$q->bindValue(':t', time(), PDO::PARAM_INT);
	}
	$q->bindValue(':ip', $ip);
	$q->execute() or error(db_error($q));
}

/* ----------------------------------------------------------------------- *
 *  Sessions
 * ----------------------------------------------------------------------- */

// The logged-in, active pass for this request, or null.
function imgboard_pass_current(): ?array {
	static $done = false, $pass = null;
	if ($done) return $pass;
	$done = true;

	if (!imgboard_pass_cfg('enabled', true)) return null;
	$raw = $_COOKIE[IMGBOARD_PASS_COOKIE] ?? '';
	if (!is_string($raw) || !preg_match('/^[a-f0-9]{64}$/', $raw)) return null;

	imgboard_pass_tables();
	$q = prepare("SELECT p.* FROM ``pass_sessions`` s JOIN ``passes`` p ON p.`id` = s.`pass_id`
		WHERE s.`token` = :t AND s.`expires` > :now AND p.`status` = 'active' LIMIT 1");
	$q->bindValue(':t', hash('sha256', $raw));
	$q->bindValue(':now', time(), PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	$row = $q->fetch(PDO::FETCH_ASSOC);
	if ($row) {
		unset($row['password']);
		$pass = $row;
	}
	return $pass;
}

function imgboard_pass_cookie_set(string $value, int $expires): void {
	setcookie(IMGBOARD_PASS_COOKIE, $value, [
		'expires'  => $expires,
		'path'     => '/',
		'secure'   => imgboard_https(),
		'httponly' => true,
		'samesite' => 'Lax',
	]);
	$_COOKIE[IMGBOARD_PASS_COOKIE] = $value;
}

function imgboard_pass_cookie_clear(): void {
	setcookie(IMGBOARD_PASS_COOKIE, 'deleted', [
		'expires' => time() - 86400 * 365, 'path' => '/', 'secure' => imgboard_https(),
		'httponly' => true, 'samesite' => 'Lax',
	]);
	unset($_COOKIE[IMGBOARD_PASS_COOKIE]);
}

// Try to log in. Returns null on success, or an error message.
function imgboard_pass_login(string $username, string $password): ?string {
	imgboard_pass_tables();
	$ip = $_SERVER['REMOTE_ADDR'];
	$key = imgboard_client_key();
	$window = IMGBOARD_PASS_LOGIN_WINDOW;
	$now = time();

	// Counted before the password is checked, or guesses sent together would all get through.
	$f = prepare("INSERT INTO ``pass_login_fails`` (`ip`, `time`) VALUES (:ip, :t)");
	$f->bindValue(':ip', $key);
	$f->bindValue(':t', $now, PDO::PARAM_INT);
	$f->execute() or error(db_error($f));
	$uncount = function () use ($key, $now) {
		$d = prepare("DELETE FROM ``pass_login_fails`` WHERE `ip` = :ip AND `time` = :t LIMIT 1");
		$d->bindValue(':ip', $key);
		$d->bindValue(':t', $now, PDO::PARAM_INT);
		$d->execute();
	};

	$q = prepare("SELECT COUNT(*) FROM ``pass_login_fails`` WHERE `ip` = :ip AND `time` > :t");
	$q->bindValue(':ip', $key);
	$q->bindValue(':t', $now - $window, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	if ((int)$q->fetchColumn() > (int)imgboard_pass_cfg('max_login_fails', 10)) {
		$uncount(); // a refused try does not make the wait longer
		return 'Too many failed logins. Try again in a few minutes.';
	}

	$q = prepare("SELECT * FROM ``passes`` WHERE BINARY `username` = :u LIMIT 1");
	$q->bindValue(':u', $username);
	$q->execute() or error(db_error($q));
	$row = $q->fetch(PDO::FETCH_ASSOC);

	$password = str_replace("\0", '', $password); // bcrypt refuses these outright
	if (!$row) {
		password_hash($password, PASSWORD_DEFAULT);
	}
	if (!$row || !password_verify($password, $row['password'])) {
		query("DELETE FROM ``pass_login_fails`` WHERE `time` < " . (time() - $window));
		return 'Wrong username or password.';
	}
	$uncount();

	$name = imgboard_pass_name();
	switch ($row['status']) {
		case 'pending':  return "Your $name application is still waiting for a decision.";
		case 'rejected': return "Your $name application was not approved.";
		case 'revoked':
			return "Your $name was revoked" . ($row['revoke_reason'] !== null && $row['revoke_reason'] !== ''
				? ': ' . $row['revoke_reason'] : '.');
	}

	if (password_needs_rehash($row['password'], PASSWORD_DEFAULT)) {
		$u = prepare("UPDATE ``passes`` SET `password` = :p WHERE `id` = :id");
		$u->bindValue(':p', password_hash($password, PASSWORD_DEFAULT));
		$u->bindValue(':id', $row['id'], PDO::PARAM_INT);
		$u->execute();
	}

	$token = bin2hex(random_bytes(32));
	$expires = time() + 86400 * (int)imgboard_pass_cfg('session_days', 30);
	$s = prepare("INSERT INTO ``pass_sessions`` (`token`, `pass_id`, `created`, `expires`) VALUES (:t, :id, :c, :e)");
	$s->bindValue(':t', hash('sha256', $token));
	$s->bindValue(':id', $row['id'], PDO::PARAM_INT);
	$s->bindValue(':c', time(), PDO::PARAM_INT);
	$s->bindValue(':e', $expires, PDO::PARAM_INT);
	$s->execute() or error(db_error($s));

	$u = prepare("UPDATE ``passes`` SET `last_login` = :t, `last_ip` = :ip WHERE `id` = :id");
	$u->bindValue(':t', time(), PDO::PARAM_INT);
	$u->bindValue(':ip', $ip);
	$u->bindValue(':id', $row['id'], PDO::PARAM_INT);
	$u->execute();

	query("DELETE FROM ``pass_sessions`` WHERE `expires` < " . time());
	imgboard_pass_cookie_set($token, $expires);
	return null;
}

function imgboard_pass_logout(): void {
	$raw = $_COOKIE[IMGBOARD_PASS_COOKIE] ?? '';
	if (is_string($raw) && preg_match('/^[a-f0-9]{64}$/', $raw)) {
		imgboard_pass_tables();
		$q = prepare("DELETE FROM ``pass_sessions`` WHERE `token` = :t");
		$q->bindValue(':t', hash('sha256', $raw));
		$q->execute();
	}
	imgboard_pass_cookie_clear();
}

// Per-session token for the logout form (CSRF).
function imgboard_pass_form_token(): string {
	global $config;
	$raw = (string)($_COOKIE[IMGBOARD_PASS_COOKIE] ?? '');
	return substr(hash_hmac('sha256', 'pass-logout:' . $raw, (string)($config['cookies']['salt'] ?? 'pass')), 0, 16);
}

/* ----------------------------------------------------------------------- *
 *  Applications
 * ----------------------------------------------------------------------- */

// Store an application. Returns null on success, or an error message.
function imgboard_pass_apply(string $username, string $password, string $password2, string $reason, string $email): ?string {
	imgboard_pass_tables();
	$username = trim($username);
	$reason = trim($reason);
	$email = trim($email);

	if (!preg_match('/^[A-Za-z0-9_]{3,32}$/', $username)) {
		return 'Usernames are 3 to 32 letters, numbers or underscores.';
	}
	if (strlen($password) < 8 || strlen($password) > 200) {
		return 'Pick a password between 8 and 200 characters.';
	}
	if (strpos($password, "\0") !== false) {
		return 'That password contains a character that can\'t be used.';
	}
	if (!hash_equals($password, $password2)) {
		return 'The two passwords don\'t match.';
	}
	$rlen = mb_strlen($reason);
	if ($rlen < 10 || $rlen > 2000) {
		return 'Give a reason between 10 and 2000 characters.';
	}
	if ($email !== '' && (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
		return 'That email address doesn\'t look right. Leave it blank if you don\'t want to give one.';
	}

	$ip = $_SERVER['REMOTE_ADDR'];
	$q = prepare("SELECT COUNT(*) FROM ``passes`` WHERE INET6_ATON(`applied_ip`) BETWEEN :lo AND :hi AND `applied_at` > :t
		AND `applied_at` > COALESCE((SELECT `time` FROM ``pass_apply_lifts`` WHERE `ip` = :lip), 0)");
	list($lo, $hi) = imgboard_client_range();
	$q->bindValue(':lo', $lo);
	$q->bindValue(':hi', $hi);
	$q->bindValue(':lip', imgboard_client_key());
	$q->bindValue(':t', time() - IMGBOARD_PASS_APPLY_WINDOW, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	if ((int)$q->fetchColumn() >= (int)imgboard_pass_cfg('applications_per_hour', 3)) {
		return 'Too many applications from your connection. Try again later.';
	}

	$q = prepare("SELECT 1 FROM ``passes`` WHERE `username` = :u");
	$q->bindValue(':u', $username);
	$q->execute() or error(db_error($q));
	if ($q->fetchColumn()) {
		return 'That username is taken.';
	}

	$q = prepare("INSERT INTO ``passes`` (`username`, `password`, `email`, `reason`, `status`, `applied_at`, `applied_ip`)
		VALUES (:u, :p, :e, :r, 'pending', :t, :ip)");
	$q->bindValue(':u', $username);
	$q->bindValue(':p', password_hash($password, PASSWORD_DEFAULT));
	$q->bindValue(':e', $email !== '' ? $email : null, $email !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
	$q->bindValue(':r', $reason);
	$q->bindValue(':t', time(), PDO::PARAM_INT);
	$q->bindValue(':ip', $ip);
	try {
		$q->execute();
	} catch (PDOException $e) {
		if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e; // 1062: someone else took the name just now
		return 'That username is taken.';
	}

	if (function_exists('imgboard_notify_item')) {
		imgboard_notify_item(imgboard_pass_name() . ' application', '/mod.php?/passes', $config['mod']['manage_passes'] ?? 20);
	}
	return null;
}

function imgboard_pass_pending_count(): int {
	imgboard_pass_tables();
	$q = query("SELECT COUNT(*) FROM ``passes`` WHERE `status` = 'pending'");
	return $q ? (int)$q->fetchColumn() : 0;
}

/* ----------------------------------------------------------------------- *
 *  Posting perks
 * ----------------------------------------------------------------------- */

// Shorten every flood filter's wait for a pass holder. Rebuilds the filter list
// without PHP references (inc/config.php binds some flood-time values by reference
// to $config['flood_time'] etc.), so shared values are not scaled twice.
function imgboard_pass_soften_filters(): void {
	global $config;
	$mult = (float)imgboard_pass_cfg('flood_multiplier', 0.25);
	if ($mult >= 1 || empty($config['filters'])) return;
	$out = [];
	foreach ($config['filters'] as $filter) {
		$copy = [];
		foreach ($filter as $k => $v) {
			if ($k === 'condition' && is_array($v)) {
				$cond = [];
				foreach ($v as $ck => $cv) {
					$cond[$ck] = ($ck === 'flood-time') ? max(0, (int)floor($cv * $mult)) : $cv;
				}
				$copy[$k] = $cond;
			} else {
				$copy[$k] = $v;
			}
		}
		$out[] = $copy;
	}
	$config['filters'] = $out;
}

/* ----------------------------------------------------------------------- *
 *  Manager page: ?/passes
 * ----------------------------------------------------------------------- */

function mod_passes(Context $ctx) {
	global $mod, $config;
	if (!hasPermission($config['mod']['manage_passes'] ?? 20)) {
		error($config['error']['noaccess']);
	}
	imgboard_pass_tables();
	$name = imgboard_pass_name();
	$hname = utf8tohtml($name);  // for modLog, which stores HTML

	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		$action = (string)($_POST['action'] ?? '');
		$id = (int)($_POST['id'] ?? 0);

		if ($action === 'rename') {
			if (!hasPermission($config['mod']['admin_passes'])) {
				error($config['error']['noaccess']);
			}
			$new = trim((string)($_POST['pass_name'] ?? ''));
			if ($new === '' || mb_strlen($new) > 40) {
				error('The name must be 1 to 40 characters.');
			}
			imgboard_setting_set('pass_name', $new);
			modLog('Renamed the pass from "' . $hname . '" to "' . utf8tohtml($new) . '"');
			// The top bar link carries the name and is baked into built pages.
			if ($new !== $name && ($config['pass']['enabled'] ?? true)) {
				imgboard_pass_name($new);
				imgboard_topbar_rebuild_all();
			}
			header('Location: ?/' . imgboard_mod_ext('passes'), true, $config['redirect_http']);
			return;
		}

		if ($action === 'unblock') {
			$type = (string)($_POST['type'] ?? '');
			$ip = (string)($_POST['ip'] ?? '');
			if (!hasPermission($config['mod']['show_ip']) || !in_array($type, ['login', 'apply', 'captcha'], true)
				|| !filter_var(preg_replace('~/64$~', '', $ip), FILTER_VALIDATE_IP)) {
				error($config['error']['noaccess']);
			}
			imgboard_pass_unblock($type, $ip);
			modLog($type === 'captcha' ? 'Lifted the captcha limit for an address'
				: "Lifted the $hname " . ($type === 'login' ? 'login' : 'application') . ' limit for an address');
			header('Location: ?/' . imgboard_mod_ext('passes'), true, $config['redirect_http']);
			return;
		}

		$q = prepare("SELECT * FROM ``passes`` WHERE `id` = :id");
		$q->bindValue(':id', $id, PDO::PARAM_INT);
		$q->execute() or error(db_error($q));
		$row = $q->fetch(PDO::FETCH_ASSOC);
		if (!$row) {
			error('No such pass or application.');
		}
		$who = utf8tohtml($row['username']);

		$set_status = function (string $status, ?string $reason = null) use ($row, $mod) {
			$u = prepare("UPDATE ``passes`` SET `status` = :s, `decided_at` = :t, `decided_by` = :by, `revoke_reason` = :r WHERE `id` = :id");
			$u->bindValue(':s', $status);
			$u->bindValue(':t', time(), PDO::PARAM_INT);
			$u->bindValue(':by', $mod['username']);
			$u->bindValue(':r', $reason, $reason === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
			$u->bindValue(':id', $row['id'], PDO::PARAM_INT);
			$u->execute() or error(db_error($u));
		};
		$kill_sessions = function () use ($row) {
			$d = prepare("DELETE FROM ``pass_sessions`` WHERE `pass_id` = :id");
			$d->bindValue(':id', $row['id'], PDO::PARAM_INT);
			$d->execute();
		};

		switch ($action) {
			case 'approve':
				if ($row['status'] !== 'pending') error('That application has already been decided.');
				$set_status('active');
				modLog("Approved $hname application #{$row['id']} ($who)");
				break;
			case 'reject':
				if ($row['status'] !== 'pending') error('That application has already been decided.');
				$set_status('rejected');
				modLog("Rejected $hname application #{$row['id']} ($who)");
				break;
			case 'revoke':
				if ($row['status'] !== 'active') error('Only an active pass can be revoked.');
				$reason = trim((string)($_POST['reason'] ?? ''));
				if ($reason === '') error('Give a reason for revoking it.');
				if (mb_strlen($reason) > 1000) error('Keep the reason under 1000 characters.');
				$set_status('revoked', $reason);
				$kill_sessions();
				modLog("Revoked $hname #{$row['id']} ($who): " . utf8tohtml($reason));
				break;
			case 'restore':
				if (!in_array($row['status'], ['revoked', 'rejected'], true)) error('Only a revoked or rejected pass can be restored.');
				$set_status('active');
				modLog("Restored $hname #{$row['id']} ($who)");
				break;
			case 'delete':
				if ($row['status'] === 'active') error('Revoke an active pass before deleting it.');
				$kill_sessions();
				$d = prepare("DELETE FROM ``passes`` WHERE `id` = :id");
				$d->bindValue(':id', $row['id'], PDO::PARAM_INT);
				$d->execute() or error(db_error($d));
				modLog("Deleted $hname record #{$row['id']} ($who)");
				break;
			default:
				error('Unknown action.');
		}
		header('Location: ?/' . imgboard_mod_ext('passes'), true, $config['redirect_http']);
		return;
	}

	$rows = query("SELECT * FROM ``passes`` ORDER BY `applied_at` DESC") or error(db_error());
	$groups = ['pending' => [], 'active' => [], 'revoked' => [], 'rejected' => []];
	foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
		$groups[$r['status']][] = $r;
	}
	// Oldest application first: work the queue in order.
	$groups['pending'] = array_reverse($groups['pending']);

	mod_page(utf8tohtml($name) . ' management', 'mod/passes.html', [
		'pass_name'   => $name,
		'groups'      => $groups,
		'pass_boards' => imgboard_pass_boards(),
		'blocked'     => hasPermission($config['mod']['show_ip']) ? imgboard_pass_blocked() : [],
		'token'       => make_secure_link_token('passes'),
	], $mod);
}
