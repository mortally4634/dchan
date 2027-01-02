<?php
/*
 *  Settings kept in the database (imgboard_settings) and changed from the dashboard.
 *  Loaded first by instance-config.php, so they apply on every page. Order of precedence:
 *  config.php, then instance-config.php / .env, then secrets.php, then what is stored here.
 */
defined('TINYBOARD') or exit;

require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/cache.php'; // imgboard_ddl_once() needs it, and this runs before anything else loads it

function imgboard_settings_table(): string {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_settings`` (
		`name` varchar(64) NOT NULL,
		`value` mediumtext,
		PRIMARY KEY (`name`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
	return 'imgboard_settings';
}

// Is there a usable database yet? install.php has to open without one.
function imgboard_installer_has_db(): bool {
	global $config;
	static $ok = null;
	if ($ok !== null) return $ok;
	try {
		new PDO('mysql:host=' . $config['db']['server'] . ';dbname=' . $config['db']['database'], $config['db']['user'], $config['db']['password'], [PDO::ATTR_TIMEOUT => 3]);
		return $ok = true;
	} catch (PDOException $e) {
		return $ok = false;
	}
}

// All settings, read once per request. A long value (page content) is null here and fetched
// only when something asks for it.
function &imgboard_settings_cache(): array {
	static $all = null;
	$none = [];
	if ($all === null) {
		if (defined('IMGBOARD_INSTALLER') && !imgboard_installer_has_db()) return $none;
		imgboard_settings_table();
		$q = query("SELECT `name`, IF(LENGTH(`value`) > 4096, NULL, IFNULL(`value`, '')) AS `value` FROM ``imgboard_settings``") or error(db_error());
		$all = $q->fetchAll(PDO::FETCH_KEY_PAIR);
	}
	return $all;
}

function imgboard_setting_get(string $name, string $default = ''): string {
	$all = &imgboard_settings_cache();
	if (!array_key_exists($name, $all)) return $default;
	if ($all[$name] === null) {
		$q = prepare("SELECT `value` FROM ``imgboard_settings`` WHERE `name` = :n");
		$q->bindValue(':n', $name);
		$q->execute() or error(db_error($q));
		$all[$name] = (string)$q->fetchColumn();
	}
	return $all[$name] !== '' ? $all[$name] : $default;
}

function imgboard_setting_set(string $name, string $value): void {
	$all = &imgboard_settings_cache();
	$q = prepare("REPLACE INTO ``imgboard_settings`` (`name`, `value`) VALUES (:n, :v)");
	$q->bindValue(':n', $name);
	$q->bindValue(':v', $value);
	$q->execute() or error(db_error($q));
	$all[$name] = $value;
}

function imgboard_setting_delete(string $name): void {
	$all = &imgboard_settings_cache();
	$q = prepare("DELETE FROM ``imgboard_settings`` WHERE `name` = :n");
	$q->bindValue(':n', $name);
	$q->execute() or error(db_error($q));
	unset($all[$name]);
}

// ?name[]=x arrives as an array, which code expecting text crashes on. Only these fields are ever
// lists. The Admin-only config and theme editors and the installer have their own.
function imgboard_refuse_array_input(): void {
	static $done = false;
	if ($done || PHP_SAPI === 'cli' || defined('IMGBOARD_INSTALLER')) return;
	$done = true;
	if (preg_match('~^/(config|themes)\b~', (string)($_SERVER['QUERY_STRING'] ?? ''))) return;
	$lists = ['perm', 'choices', 'poll-choices', 'fp', 'pms', 'msg', 's', 'row', 'reset', 'custom_name', 'custom_style', 'custom_minrole', 'custom_members', 'q', 'kind', 'options', 'answer'];
	foreach ([$_GET, array_diff_key($_POST, array_flip($lists)), $_COOKIE] as $input) {
		foreach ($input as $value) {
			if (!is_array($value)) continue;
			http_response_code(400);
			header('Content-Type: text/plain; charset=utf-8');
			exit('Bad request.');
		}
	}
}

/* ---- Site settings (?/settings) ----------------------------------------- */

// Every setting a Manager may change: name => [section, label, type, help, min, max].
// The name is the $config key, 'a>b' for a nested one. Only plain values belong here: nothing
// that is a path, a command, a permission, HTML, or that decides which files may be uploaded.
function imgboard_site_settings(): array {
	return [
		'sitetitle'            => ['Site', 'Site name', 'text', 'Shown in the browser tab, on the homepage and in link previews.', 1, 60],
		'global_message'       => ['Site', 'Announcement', 'text', 'One line shown on every board. Leave empty for none.', 0, 300],
		'default_style'        => ['Site', 'Default style', 'style', 'What new visitors see. They can still pick their own.'],
		'home_popular'         => ['Site', 'Popular threads on the homepage', 'int', 'How many to list. 0 hides the box. A thread needs 10 replies and must be under a month old.', 0, 15],
		'display_flags'        => ['Site', 'Show flags', 'bool', 'Show country flags on boards that use them.'],

		'max_body'             => ['Posting', 'Longest post', 'int', 'In characters.', 100, 20000],
		'maximum_lines'        => ['Posting', 'Most lines in a post', 'int', '0 means no limit.', 0, 1000],
		'max_links'            => ['Posting', 'Most links in a post', 'int', 'Spam usually has many.', 0, 100],
		'force_body_op'        => ['Posting', 'New threads need text', 'bool', ''],
		'force_image_op'       => ['Posting', 'New threads need a file', 'bool', ''],
		'force_body'           => ['Posting', 'Replies need text', 'bool', 'Even when they have a file.'],
		'always_noko'          => ['Posting', 'Go to the thread after posting', 'bool', 'Off sends people back to the board.'],
		'allow_delete'         => ['Posting', 'People can delete their own posts', 'bool', ''],
		'show_edited'          => ['Posting', 'Show that staff edited a post', 'bool', 'Adds "Edited by staff" and the time under the post.'],
		'delete_time'          => ['Posting', 'Wait before deleting', 'int', 'In seconds.', 0, 86400],
		'thread_delete_max_replies' => ['Posting', 'Protect threads with more replies than', 'int', 'The poster can then no longer delete the thread. 0 means never protect.', 0, 10000],
		'thread_delete_max_hours' => ['Posting', 'Protect threads older than', 'int', 'In hours. The poster can then no longer delete the thread. 0 means never protect.', 0, 100000],

		'max_images'           => ['Files', 'Files per post', 'int', '', 1, 5],
		'max_filesize'         => ['Files', 'Largest file', 'mb', 'In MB. The server refuses anything over 10.', 1, 10],
		'max_width'            => ['Files', 'Widest image', 'int', 'In pixels.', 100, 20000],
		'max_height'           => ['Files', 'Tallest image', 'int', 'In pixels.', 100, 20000],
		'spoiler_images'       => ['Files', 'Spoiler images', 'bool', 'Lets posters hide an image behind a spoiler.'],
		'image_reject_repost'  => ['Files', 'Refuse files already posted', 'bool', 'Checks the whole board.'],
		'show_filename'        => ['Files', 'Show original file names', 'bool', ''],

		'flood_time'           => ['Flood limits', 'Wait between posts', 'int', 'In seconds, for each visitor.', 0, 3600],
		'flood_time_ip'        => ['Flood limits', 'Wait before repeating a post', 'int', 'In seconds, for the same visitor and the same text.', 0, 86400],
		'flood_time_same'      => ['Flood limits', 'Wait before anyone repeats a post', 'int', 'In seconds. Slows down copy-paste raids.', 0, 86400],
		'supersage_cooldown'   => ['Flood limits', 'Wait between supersages', 'int', 'In seconds, for each visitor. "supersage" in the email field moves a thread from page 1 to page 2. Sooner than this it is an ordinary sage. 0 turns it off.', 0, 86400],
		'report_limit'         => ['Flood limits', 'Posts per report', 'int', 'How many posts one report may cover.', 1, 50],

		'threads_per_page'     => ['Threads', 'Threads per page', 'int', '', 1, 50],
		'max_pages'            => ['Threads', 'Pages per board', 'int', 'Older threads are deleted when a board has more.', 1, 100],
		'threads_preview'      => ['Threads', 'Replies shown on the board page', 'int', '', 0, 20],
		'reply_limit'          => ['Threads', 'Bump limit', 'int', 'After this many replies a thread stops moving up.', 0, 10000],
		'bump_max_days'        => ['Threads', 'Stop bumping old threads', 'int', 'In days. Replies to an older thread no longer move it up. 0 means never.', 0, 3650],
		'restricted_hours'     => ['Threads', 'Restricted threads: wait for new visitors', 'int', 'In hours. Visitors the site first saw less than this long ago cannot read a restricted thread. Banned visitors never can. 0 only keeps banned visitors out.', 0, 8760],
		'reply_hard_limit'     => ['Threads', 'Most replies in a thread', 'int', '0 means no limit.', 0, 10000],
		'image_hard_limit'     => ['Threads', 'Most files in a thread', 'int', '0 means no limit.', 0, 10000],

		'imgboard_captcha'     => ['Protection', 'Captcha for new threads', 'bool', 'The built-in one. It turns off by itself while Turnstile, reCAPTCHA or hCaptcha is on.'],
		'imgboard_block_darknet_links' => ['Protection', 'Refuse links to darknets', 'bool', 'In posts: Tor, I2P, Nym, GNUnet, Lokinet, Hyphanet (Freenet), ZeroNet, Yggdrasil, and websites that open .onion or .i2p pages. Staff from Janitor up can still post them.'],
		'busy_max_threads'     => ['Protection', 'Most new threads an hour', 'int', 'On each board. After that only staff can start threads until it calms down. 0 means no limit.', 0, 10000],
		'busy_hold_posts'      => ['Protection', 'Hold posts when a board is busier than', 'int', 'In posts an hour. New posts then wait for approval until it calms down. 0 means never.', 0, 100000],
		'pow_level'            => ['Protection', 'Proof-of-work difficulty', 'range', 'How long the check keeps a new visitor waiting. Each step is about 16 times more work than the one before: 1 to 3 pass almost at once, 4 is short, 5 is the default, and 6 can take many minutes on a phone. Lower is easier for scrapers too. After a change everyone has to pass the check once more.', 1, 6],
		'ban_appeals'          => ['Protection', 'Banned people can appeal', 'bool', ''],
		'ban_show_post'        => ['Protection', 'Show the post on the ban page', 'bool', 'So people see what they were banned for.'],
		'twostep_required'     => ['Protection', 'Staff must use two-step login', 'bool', 'Anyone without it, you included, only sees the page to turn it on until they have.'],
		'mod>lock_ip'          => ['Protection', 'Tie staff logins to an address', 'bool', 'A stolen login stops working elsewhere, but staff are logged out when their address changes. Everyone has to log in again after you change this.'],
	];
}

// A posted or stored value as the type $config needs, or null when it is not acceptable.
function imgboard_site_setting_clean(array $def, $value) {
	global $config;
	if (!is_scalar($value)) return null;
	$value = trim((string)$value);
	switch ($def[2]) {
		case 'bool':
			return in_array($value, ['0', '1'], true) ? $value === '1' : null;
		case 'int':
		case 'range':
		case 'mb':
			if (!preg_match('/\A\d{1,9}\z/', $value) || (int)$value < $def[4] || (int)$value > $def[5]) return null;
			return (int)$value;
		case 'style':
			return isset($config['stylesheets'][$value]) ? $value : null;
		case 'text':
			if (preg_match('/[\x00-\x1f\x7f]/', $value) || !mb_check_encoding($value, 'UTF-8')) return null;
			$n = mb_strlen($value);
			return $n >= $def[4] && $n <= $def[5] ? $value : null;
	}
	return null;
}

// What is in force now, as the form shows it.
function imgboard_site_setting_current(string $name, array $def): string {
	global $config;
	if ($name === 'default_style') return (string)($config['default_stylesheet'][0] ?? '');
	if ($name === 'global_message') return imgboard_setting_get('site.global_message', html_entity_decode(strip_tags((string)($config['global_message'] ?? '')), ENT_QUOTES));
	$v = $config;
	foreach (explode('>', $name) as $k) $v = $v[$k] ?? '';
	if ($def[2] === 'bool') return $v ? '1' : '0';
	if ($def[2] === 'mb') return (string)intdiv((int)$v, 1048576);
	return is_scalar($v) ? (string)$v : '';
}

function imgboard_apply_site_settings(): void {
	global $config;
	foreach (imgboard_site_settings() as $name => $def) {
		$stored = imgboard_setting_get('site.' . $name, "\0");
		if ($stored === "\0") continue;
		$value = imgboard_site_setting_clean($def, $stored);
		if ($value === null) continue;
		if ($name === 'default_style') $config['default_stylesheet'] = [$value, $config['stylesheets'][$value]];
		elseif ($name === 'global_message') $config['global_message'] = htmlspecialchars($value, ENT_QUOTES); // templates print it as HTML
		elseif (strpos($name, '>') !== false) { list($a, $b) = explode('>', $name); $config[$a][$b] = $value; }
		else $config[$name] = $def[2] === 'mb' ? $value * 1048576 : $value;
	}
}

/* ---- APIs and integrations (?/apis) ------------------------------------- */

function imgboard_apply_api_settings(): void {
	global $config;
	$get = fn(string $name) => imgboard_setting_get($name, '');

	if ($get('turnstile_enabled') === '1' && $get('turnstile_sitekey') !== '' && $get('turnstile_secret') !== '') {
		$config['imgboard_turnstile'] = ['sitekey' => $get('turnstile_sitekey'), 'secret' => $get('turnstile_secret')];
	} elseif ($get('turnstile_enabled') === '0') {
		$config['imgboard_turnstile'] = ['sitekey' => '', 'secret' => ''];
	}

	foreach (['sfs_enabled' => ['imgboard_sfs', 'enabled'], 'sfs_reject' => ['imgboard_sfs', 'reject'], 'vpn_enabled' => ['imgboard_vpn', 'enabled']] as $name => list($group, $key)) {
		if ($get($name) !== '') $config[$group][$key] = $get($name) === '1';
	}
	if ($get('vpn_key') !== '') $config['imgboard_vpn']['api_key'] = $get('vpn_key');

	// Only switched on with real keys: config.php ships public test keys that accept anything.
	$provider = $get('captcha_provider');
	if ($provider === 'none') {
		$config['captcha']['provider'] = false;
	} elseif (in_array($provider, ['recaptcha', 'hcaptcha'], true) && $get($provider . '_sitekey') !== '' && $get($provider . '_secret') !== '') {
		$config['captcha']['provider'] = $provider;
		$config['captcha'][$provider]['sitekey'] = $get($provider . '_sitekey');
		$config['captcha'][$provider]['secret'] = $get($provider . '_secret');
	}

	// one challenge at a time
	if ((!empty($config['imgboard_turnstile']['sitekey']) && !empty($config['imgboard_turnstile']['secret']))
			|| in_array($config['captcha']['provider'] ?? false, ['recaptcha', 'hcaptcha'], true)) {
		$config['imgboard_captcha'] = false;
	}
}

// Everything stored, onto $config. Never breaks a page load: without a database (first
// install) the file settings simply stay.
function imgboard_apply_stored_settings(): void {
	global $config;
	try {
		// ?/tor-i2p
		$anon = imgboard_setting_get('anon_block_enabled', '');
		if ($anon !== '') $config['imgboard_block_tor'] = $config['imgboard_block_i2p'] = $anon === '1';
		imgboard_apply_site_settings();
		imgboard_apply_api_settings();
		imgboard_apply_permissions();
	} catch (\Throwable $e) {
		error_log('stored settings not applied: ' . $e->getMessage());
	}
}
