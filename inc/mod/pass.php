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
 *    - may view and post on pass-only boards.
 *
 *  Pass-only boards: ticked on the new/edit board form. The board is listed in the
 *  imgboard_settings row `pass_boards` and gets an empty `.pass_only` marker file in
 *  its directory. nginx checks for that file and sends every request for the board
 *  through passcheck.php (see docker/nginx/vichan.conf), so its static pages, JSON and
 *  uploads are only served to staff and logged-in pass holders.
 *
 *  Settings live in $config['pass'] (inc/config.php). Loaded from inc/mod/pending.php.
 */

use Vichan\Context;

defined('TINYBOARD') or exit;

global $config;

$config['mod']['custom_pages']['/passes'] = 'secure_POST passes';

const IMGBOARD_PASS_COOKIE = 'imgboard_pass';
const IMGBOARD_PASS_MARKER = '.pass_only';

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

// Boards no static/public listing may show: staff-only and pass-only.
function imgboard_hidden_board_uris(): array {
	global $config;
	return array_values(array_unique(array_merge($config['imgboard_staff_boards'] ?? [], imgboard_pass_boards())));
}

function imgboard_is_hidden_board(string $uri): bool {
	return in_array($uri, imgboard_hidden_board_uris(), true);
}

// Turn pass-only on or off for a board: the settings list (for PHP) and the marker
// file (for nginx). Returns true if it changed.
function imgboard_pass_board_set(string $uri, bool $on): bool {
	$list = imgboard_pass_boards();
	$had = in_array($uri, $list, true);
	$list = $on ? array_merge($list, [$uri]) : array_diff($list, [$uri]);
	imgboard_setting_set('pass_boards', implode(',', array_values(array_unique($list))));

	$marker = $uri . '/' . IMGBOARD_PASS_MARKER;
	if ($on) {
		if (is_dir($uri) && !file_exists($marker)) {
			@file_put_contents($marker, "This board is pass-only. nginx gates it on this file.\n");
		}
	} elseif (file_exists($marker)) {
		@unlink($marker);
	}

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

// IPs currently locked out of logging in or applying, with when each block ends.
function imgboard_pass_blocked(): array {
	$out = [];
	$sources = [
		'login' => ["SELECT `ip`, `time` AS `t` FROM ``pass_login_fails`` WHERE `time` > :since ORDER BY `time`",
			IMGBOARD_PASS_LOGIN_WINDOW, (int)imgboard_pass_cfg('max_login_fails', 10)],
		'apply' => ["SELECT p.`applied_ip` AS `ip`, p.`applied_at` AS `t` FROM ``passes`` p
			LEFT JOIN ``pass_apply_lifts`` l ON l.`ip` = p.`applied_ip`
			WHERE p.`applied_at` > :since AND (l.`time` IS NULL OR p.`applied_at` > l.`time`) ORDER BY p.`applied_at`",
			IMGBOARD_PASS_APPLY_WINDOW, (int)imgboard_pass_cfg('applications_per_hour', 3)],
	];
	foreach ($sources as $type => [$sql, $window, $max]) {
		$q = prepare($sql);
		$q->bindValue(':since', time() - $window, PDO::PARAM_INT);
		$q->execute() or error(db_error($q));
		$hits = [];
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
			$hits[(string)$r['ip']][] = (int)$r['t'];
		}
		foreach ($hits as $ip => $times) {
			if ($ip !== '' && count($times) >= $max) {
				$out[] = ['type' => $type, 'ip' => (string)$ip, 'count' => count($times),
					'until' => $times[count($times) - $max] + $window];
			}
		}
	}
	return $out;
}

function imgboard_pass_unblock(string $type, string $ip): void {
	if ($type === 'login') {
		$q = prepare("DELETE FROM ``pass_login_fails`` WHERE `ip` = :ip");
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
		// Lax, not Strict: a link into a pass-only board from another site must still
		// carry the cookie, or nginx would bounce the holder to the login page.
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
	$window = IMGBOARD_PASS_LOGIN_WINDOW;

	$q = prepare("SELECT COUNT(*) FROM ``pass_login_fails`` WHERE `ip` = :ip AND `time` > :t");
	$q->bindValue(':ip', $ip);
	$q->bindValue(':t', time() - $window, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	if ((int)$q->fetchColumn() >= (int)imgboard_pass_cfg('max_login_fails', 10)) {
		return 'Too many failed logins. Try again in a few minutes.';
	}

	$q = prepare("SELECT * FROM ``passes`` WHERE BINARY `username` = :u LIMIT 1");
	$q->bindValue(':u', $username);
	$q->execute() or error(db_error($q));
	$row = $q->fetch(PDO::FETCH_ASSOC);

	if (!$row || !password_verify($password, $row['password'])) {
		$f = prepare("INSERT INTO ``pass_login_fails`` (`ip`, `time`) VALUES (:ip, :t)");
		$f->bindValue(':ip', $ip);
		$f->bindValue(':t', time(), PDO::PARAM_INT);
		$f->execute();
		query("DELETE FROM ``pass_login_fails`` WHERE `time` < " . (time() - $window));
		return 'Wrong username or password.';
	}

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
	$q = prepare("SELECT COUNT(*) FROM ``passes`` WHERE `applied_ip` = :ip AND `applied_at` > :t
		AND `applied_at` > COALESCE((SELECT `time` FROM ``pass_apply_lifts`` WHERE `ip` = :lip), 0)");
	$q->bindValue(':ip', $ip);
	$q->bindValue(':lip', $ip);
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
	if (!$q->execute()) {
		return 'That username is taken.';
	}

	if (function_exists('imgboard_notify_item')) {
		imgboard_notify_item(imgboard_pass_name() . ' application', '/mod.php?/passes');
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
 *  Admin page: ?/passes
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
			header('Location: ?/passes', true, $config['redirect_http']);
			return;
		}

		if ($action === 'unblock') {
			$type = (string)($_POST['type'] ?? '');
			$ip = (string)($_POST['ip'] ?? '');
			if (!hasPermission($config['mod']['show_ip']) || !in_array($type, ['login', 'apply'], true)
				|| !filter_var($ip, FILTER_VALIDATE_IP)) {
				error($config['error']['noaccess']);
			}
			imgboard_pass_unblock($type, $ip);
			modLog("Lifted the $hname " . ($type === 'login' ? 'login' : 'application') . ' limit for an address');
			header('Location: ?/passes', true, $config['redirect_http']);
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
		header('Location: ?/passes', true, $config['redirect_http']);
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
