<?php

/*
 *  Copyright (c) 2010-2013 Tinyboard Development Group
 */

use Vichan\Context;
use Vichan\Functions\Net;

defined('TINYBOARD') or exit;

// Imgboard: the stable key lock_ip binds a session to. IPv6 clients rotate
// their address constantly (privacy / temporary addresses), so binding to the
// full /128 logs them out repeatedly; bind to the /64 network prefix instead
// (what the ISP actually allocates). IPv4 keeps the full address.
function imgboard_ip_lock_key(string $ip): string {
	if ($ip === '') {
		return '';
	}
	if (strpos($ip, ':') !== false) { // IPv6
		$bin = @inet_pton($ip);
		if ($bin !== false && strlen($bin) === 16) {
			$net = @inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8));
			if ($net !== false) {
				return $net . '/64';
			}
		}
	}
	return $ip;
}

// Issue time from a session salt "<time>.<random>". Cut at the dot first: casting the whole
// salt would read e.g. "1795739253.00e826" as scientific notation and give 0.
function imgboard_cookie_issued(string $salt): int {
	return (int)explode('.', $salt, 2)[0];
}

// create a hash/salt pair for validate logins
function mkhash(string $username, $password = null, $salt = false) {
	global $config;

	if (!$salt) {
		// The salt starts with the issue time. It is part of the hash, so it cannot be altered.
		$salt = time() . '.' . bin2hex(random_bytes(8));

		$generated_salt = true;
	}

	$hash = hash_hmac('sha256', json_encode([
		$username, (string)$password, $salt,
		$config['mod']['lock_ip'] ? imgboard_ip_lock_key($_SERVER['REMOTE_ADDR'] ?? '') : '',
		$config['password_crypt_version'], // a new password scheme logs everyone out
	], JSON_INVALID_UTF8_SUBSTITUTE), $config['cookies']['salt']);

	if (isset($generated_salt)) {
		return [ $hash, $salt ];
	} else {
		return $hash;
	}
}

// Version 2: Argon2id. Version 1 (SHA-512 crypt) and older still log in, and are upgraded then.
function crypt_password(string $password): array {
	global $config;
	$hash = defined('PASSWORD_ARGON2ID')
		? password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1])
		: password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
	return [ max(1, (int)$config['password_crypt_version']), $hash ];
}

function test_password(string $password, string $salt, string $test): array {
	// Version = 0 denotes an old password hashing schema. In the same column, the
	// password hash was kept previously
	$version = strlen($salt) <= 8 ? (int)$salt : 0;

	if ($version == 0) {
		return [ $version, hash_equals($password, hash('sha256', $salt . sha1($test))) ];
	}
	return [ $version, password_verify($test, $password) ]; // also reads version 1
}

// First run: creates the owner account `admin` with a random password. Also replaces the old
// stock "password" on sites seeded before. Returns the new password, or null if nothing changed.
function secure_admin_account(): ?string {
	$query = query("SELECT COUNT(*) FROM ``mods``") or error(db_error());
	$empty = !$query->fetchColumn();
	if (!$empty) {
		$query = query("SELECT `id`, `password`, `version` FROM ``mods`` WHERE `username` IN ('admin', 'root') ORDER BY `username` LIMIT 1") or error(db_error());
		$admin = $query->fetch(PDO::FETCH_ASSOC);
		if (!$admin || !test_password($admin['password'], $admin['version'], 'password')[1]) {
			return null;
		}
	}

	$password = bin2hex(random_bytes(12));
	list($version, $hash) = crypt_password($password);
	if ($empty) {
		$query = prepare("INSERT INTO ``mods`` (`username`, `password`, `version`, `type`, `boards`) VALUES ('admin', :password, :version, 40, '*')");
	} else {
		$query = prepare("UPDATE ``mods`` SET `password` = :password, `version` = :version WHERE `id` = :id");
		$query->bindValue(':id', $admin['id'], PDO::PARAM_INT);
	}
	$query->bindValue(':password', $hash);
	$query->bindValue(':version', $version);
	$query->execute() or error(db_error($query));
	return $password;
}

// Whether to treat this request's cookies as HTTPS-only. Behind the Cloudflare tunnel TLS
// ends at the edge, so the forwarded protocol counts. A client forging that header only
// changes which cookie it gets itself. (Whether plain-http LOGIN is allowed at all is the
// separate secure_login_only setting.)
function imgboard_https(): bool {
	return Net\is_connection_secure(true);
}

// Does the request carry a staff cookie under any of its names? Says nothing about validity.
function imgboard_has_staff_cookie(): bool {
	global $config;
	$base = $config['cookies']['mod'];
	return isset($_COOKIE[$base]) || isset($_COOKIE["__Host-$base"]) || isset($_COOKIE["__Secure-$base"]);
}

// The one test of a staff session [username, hash, salt] against its mods row: not
// expired, not issued before this account's last logout, and the hash matches.
function imgboard_session_valid(array $cookie, $user): bool {
	global $config;
	if (count($cookie) !== 3 || !$user) return false;
	$issued = imgboard_cookie_issued($cookie[2]);
	return $issued > time() - $config['cookies']['expire']
		&& $issued > (int)imgboard_setting_get('logout_' . $user['id'], '0')
		&& hash_equals(mkhash($cookie[0], $user['password'], $cookie[2]), $cookie[1]);
}

function calc_cookie_name(bool $is_https, bool $is_path_jailed, string $base_name): string {
	if ($is_https) {
		if ($is_path_jailed) {
			return "__Host-$base_name";
		} else {
			return "__Secure-$base_name";
		}
	} else {
		return $base_name;
	}
}

function login(string $username, string $password) {
	global $mod, $config;

	$query = prepare("SELECT `id`, `type`, `boards`, `password`, `version` FROM ``mods`` WHERE BINARY `username` = :username");
	$query->bindValue(':username', $username);
	$query->execute() or error(db_error($query));

	if ($user = $query->fetch(PDO::FETCH_ASSOC)) {
		list($version, $ok) = test_password($user['password'], $user['version'], $password);
		// The forms used to cut passwords off at 30 characters, so older long ones are stored that way.
		if (!$ok && mb_strlen($password) > 30) {
			$password = mb_substr($password, 0, 30);
			$ok = test_password($user['password'], $user['version'], $password)[1];
		}

		if ($ok) {
			if ($config['password_crypt_version'] > $version) {
				// It's time to upgrade the password hashing method!
				list($new_version, $new_hash) = crypt_password($password);
				$query = prepare("UPDATE ``mods`` SET `password` = :password, `version` = :version WHERE `id` = :id AND `password` = :old");
				$query->bindValue(':password', $new_hash);
				$query->bindValue(':version', $new_version);
				$query->bindValue(':id', $user['id']);
				$query->bindValue(':old', $user['password']);
				$query->execute() or error(db_error($query));
				if ($query->rowCount()) {
					$user['password'] = $new_hash;
				} else {
					// Another login upgraded it first. Use that hash, or its session would end.
					$query = prepare("SELECT `password` FROM ``mods`` WHERE `id` = :id");
					$query->bindValue(':id', $user['id']);
					$query->execute() or error(db_error($query));
					$user['password'] = (string)$query->fetchColumn();
					if (!test_password($user['password'], $new_version, $password)[1]) return false;
				}
			}

			// example.com JSID: while JSID is active only the owner (Admin, 40) may log in.
			if ((int)$user['type'] !== 40
					&& function_exists('imgboard_killswitch_mode') && imgboard_killswitch_mode() === 'jsid') {
				return false;
			}

			return $mod = [
				'id' => $user['id'],
				'type' => $user['type'],
				'username' => $username,
				'hash' => mkhash($username, $user['password']),
				'boards' => explode(',', $user['boards'])
			];
		}
	} else {
		// An unknown name must cost as much as a wrong password, or timing lists the accounts.
		crypt_password($password);
		if (mb_strlen($password) > 30) crypt_password($password);
	}

	return false;
}

function setCookies(): void {
	global $mod, $config;
	if (!$mod) {
		error('setCookies() was called for a non-moderator!');
	}

	$is_https = imgboard_https();
	$is_path_jailed = $config['cookies']['jail'];
	$name = calc_cookie_name($is_https, $is_path_jailed, $config['cookies']['mod']);

	// <username>:<password>:<salt>
	$value = "{$mod['username']}:{$mod['hash'][0]}:{$mod['hash'][1]}";

	$options = [
		'expires' => time() + $config['cookies']['expire'],
		'path' => $is_path_jailed ? $config['cookies']['path'] : '/',
		'secure' => $is_https,
		'httponly' => $config['cookies']['httponly'],
		'samesite' => 'Strict'
	];

	setcookie($name, $value, $options);

	// Readable (non-httponly) flag so staff-only client scripts (approval-queue
	// notifications) can tell a logged-in mod from an ordinary visitor. Carries no secret.
	setcookie('imgboard_staff', '1', [
		'expires'  => time() + $config['cookies']['expire'],
		'path'     => '/',
		'secure'   => $is_https,
		'httponly' => false,
		'samesite' => 'Strict',
	]);
}

function destroyCookies(): void {
	global $config;
	$base_name = $config['cookies']['mod'];
	$del_time = time() - 60 * 60 * 24 * 365; // 1 year.
	$jailed_path = $config['cookies']['jail'] ? $config['cookies']['path'] : '/';
	$http_only = $config['cookies']['httponly'];

	$options_multi = [
		$base_name => [
			'expires' => $del_time,
			'path' => $jailed_path ,
			'secure' => false,
			'httponly' => $http_only,
			'samesite' => 'Strict'
		],
		"__Host-$base_name" => [
			'expires' => $del_time,
			'path' => $jailed_path,
			'secure' => true,
			'httponly' => $http_only,
			'samesite' => 'Strict'
		],
		"__Secure-$base_name" => [
			'expires' => $del_time,
			'path' => '/',
			'secure' => true,
			'httponly' => $http_only,
			'samesite' => 'Strict'
		]
	];

	foreach ($options_multi as $name => $options) {
		if (isset($_COOKIE[$name])) {
			setcookie($name, 'deleted', $options);
			unset($_COOKIE[$name]);
		}
	}

	// Clear the readable staff flag set in setCookies().
	setcookie('imgboard_staff', 'deleted', [ 'expires' => $del_time, 'path' => '/', 'secure' => false, 'httponly' => false, 'samesite' => 'Strict' ]);
	unset($_COOKIE['imgboard_staff']);
}

function modLog(string $action, ?string $_board = null): void {
	global $mod, $board, $config;
	// Explicit column list so an added surrogate `id` column (for the admin
	// mod-log editor) doesn't break this insert.
	$query = prepare("INSERT INTO ``modlogs`` (`mod`, `ip`, `board`, `time`, `text`) VALUES (:id, :ip, :board, :time, :text)");
	$query->bindValue(':id', (isset($mod['id']) ? $mod['id'] : -1), PDO::PARAM_INT);
	$query->bindValue(':ip', $_SERVER['REMOTE_ADDR']);
	$query->bindValue(':time', time(), PDO::PARAM_INT);
	$query->bindValue(':text', $action);
	if (isset($_board))
		$query->bindValue(':board', $_board);
	elseif (isset($board))
		$query->bindValue(':board', $board['uri']);
	else
		$query->bindValue(':board', null, PDO::PARAM_NULL);
	$query->execute() or error(db_error($query));

	if ($config['syslog']) {
		_syslog(LOG_INFO, '[mod/' . $mod['username'] . ']: ' . $action);
	}
}

function create_pm_header() {
	global $mod, $config;

	if ($config['cache']['enabled'] && ($header = cache::get('pm_unread_' . $mod['id'])) != false) {
		if ($header === true) {
			return false;
		}

		return $header;
	}

	$query = prepare("SELECT `id` FROM ``pms`` WHERE `to` = :id AND `unread` = 1");
	$query->bindValue(':id', $mod['id'], PDO::PARAM_INT);
	$query->execute() or error(db_error($query));

	if ($pm = $query->fetch(PDO::FETCH_ASSOC)) {
		$header = [ 'id' => $pm['id'], 'waiting' => $query->rowCount() - 1 ];
	} else {
		$header = true;
	}

	if ($config['cache']['enabled']) {
		cache::set('pm_unread_' . $mod['id'], $header);
	}

	if ($header === true) {
		return false;
	}

	return $header;
}

function make_secure_link_token(string $uri): string {
	global $mod, $config;
	// Tied to the session, so a token stops working at logout.
	return substr(hash_hmac('sha256', 'csrf|' . $mod['id'] . '|' . ($mod['session'] ?? '') . '|' . $uri, $config['cookies']['salt']), 0, 32);
}

function check_login(Context $ctx, bool $prompt = false): void {
	global $config, $mod;

	$is_https = imgboard_https();
	$is_path_jailed = $config['cookies']['jail'];
	$expected_cookie_name = calc_cookie_name($is_https, $is_path_jailed, $config['cookies']['mod']);

	// Validate session
	if (isset($_COOKIE[$expected_cookie_name])) {
		// Should be username:hash:salt
		$cookie = explode(':', $_COOKIE[$expected_cookie_name]);
		if (count($cookie) != 3) {
			// Malformed cookies
			destroyCookies();
			if ($prompt) {
				mod_login($ctx);
			}
			exit;
		}

		$query = prepare("SELECT `id`, `type`, `boards`, `password` FROM ``mods`` WHERE `username` = :username");
		$query->bindValue(':username', $cookie[0]);
		$query->execute() or error(db_error($query));
		$user = $query->fetch(PDO::FETCH_ASSOC);

		// Reject expired cookies, cookies issued before this account's last logout, and bad hashes.
		if (!imgboard_session_valid($cookie, $user)) {
			// Malformed cookies
			destroyCookies();
			if ($prompt) {
				mod_login($ctx);
			}
			exit;
		}

		if (time() - (int)imgboard_setting_get('seen_' . $user['id'], '0') > 600)
			imgboard_setting_set('seen_' . $user['id'], (string)time());

		$mod = array(
			'id' => (int)$user['id'],
			'type' => (int)$user['type'],
			'username' => $cookie[0],
			'session' => $cookie[1],
			'boards' => explode(',', $user['boards'])
		);

		// example.com "view as a lower role": preview the site as a rank below
		// your own. The imgboard_viewas cookie ONLY lowers the effective type and
		// never raises it, so it grants no power - a forged value can at most
		// reduce the viewer's own access. real_type keeps the true rank for the
		// dashboard control and the lower-role links.
		$mod['real_type'] = $mod['type'];
		// "View as a regular user": the whole site behaves as if nobody were logged in (no staff
		// bar, controls, IPs or staff-only boards; posting is an ordinary visitor's). The only staff
		// route that still works is /viewas/ itself, so the preview can always be exited.
		if (isset($_COOKIE['imgboard_viewas']) && $_COOKIE['imgboard_viewas'] === 'user'
				&& strncmp((string)($_SERVER['QUERY_STRING'] ?? ''), '/viewas/', 8) !== 0) {
			$mod = false;
			return;
		}
		if (isset($_COOKIE['imgboard_viewas']) && ctype_digit((string)$_COOKIE['imgboard_viewas'])) {
			$as = (int)$_COOKIE['imgboard_viewas'];
			if (isset($config['mod']['groups'][$as]) && $as < $mod['real_type'] && $as != 99) {
				$mod['type']   = $as;
				$mod['viewas'] = $as;
			}
		}

		// example.com JSID: while JSID is active only the owner (Admin, 40) may be logged in.
		if ((int)($mod['real_type'] ?? $mod['type']) !== 40
				&& function_exists('imgboard_killswitch_mode') && imgboard_killswitch_mode() === 'jsid') {
			$mod = false;
			if ($prompt) {
				mod_login($ctx);
			}
		}
	}
}
