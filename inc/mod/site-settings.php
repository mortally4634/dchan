<?php
/*
 *  Site settings (?/settings, Manager+). The list of settings is in inc/settings.php.
 */
defined('TINYBOARD') or exit;

// Stop unless the form carried the signed-in account's own password. Guards settings against
// a stolen session or an unattended browser. Wrong guesses are limited like logins.
function imgboard_confirm_password(): void {
	global $config, $mod;
	$given = $_POST['confirm_password'] ?? null;
	if (!is_string($given) || $given === '') error('Enter your password to save changes.');
	if (strlen($given) > 128) error($config['error']['invalid']);
	$key = 'c:' . (int)$mod['id'];
	if (!imgboard_login_attempt($key, IMGBOARD_LOGIN_MAX_FAILS)) {
		error('Too many wrong passwords. Try again in ' . ceil(IMGBOARD_LOGIN_LOCKOUT / 60) . ' minutes.');
	}
	$q = prepare("SELECT `password`, `version` FROM ``mods`` WHERE `id` = :id");
	$q->bindValue(':id', (int)$mod['id'], PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	$row = $q->fetch(PDO::FETCH_ASSOC);
	if (!$row || (!test_password($row['password'], $row['version'], $given)[1]
			&& !test_password($row['password'], $row['version'], mb_substr($given, 0, 30))[1])) { // see login()
		modLog('Wrong password when confirming a change');
		error('That is not your password.');
	}
	imgboard_login_clear($key);
}

// Every static page carries some settings, so all of them are built again.
function imgboard_rebuild_everything(): void {
	global $config;
	@set_time_limit(0);
	ignore_user_abort(true);
	Cache::flush();
	loadConfig();
	imgboard_pow_level_write((int)$config['pow_level']);
	buildJavascript();
	Vichan\Functions\Theme\rebuild_themes('all');
	foreach (listBoards() as $b) {
		openBoard($b['uri']);
		$config['try_smarter'] = false;
		buildIndex();
		$q = query(sprintf("SELECT `id` FROM ``posts_%s`` WHERE `thread` IS NULL", $b['uri'])) or error(db_error());
		foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) buildThread($id);
	}
}

function mod_site_settings($ctx) {
	global $config, $mod;
	if (!hasPermission($config['mod']['site_settings'], '*')) error($config['error']['noaccess']);
	$defs = imgboard_site_settings();

	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		imgboard_confirm_password();
		$posted = is_array($_POST['s'] ?? null) ? $_POST['s'] : [];
		$changes = []; $wrong = [];
		foreach ($defs as $name => $def) {
			if (!empty($_POST['reset'][$name])) {
				$changes[$name] = null;
				continue;
			}
			if (!array_key_exists($name, $posted)) continue;
			$value = imgboard_site_setting_clean($def, $posted[$name]);
			if ($value === null) {
				$wrong[] = '<li>' . htmlspecialchars($def[1]) . (in_array($def[2], ['int', 'range', 'mb'], true) ? ': use a whole number from ' . $def[4] . ' to ' . $def[5] : '') . '</li>';
				continue;
			}
			$value = is_bool($value) ? ($value ? '1' : '0') : (string)$value;
			if ($value !== imgboard_site_setting_current($name, $def)) $changes[$name] = $value;
		}
		if ($wrong) error('Nothing was saved. Check these:<ul>' . implode('', $wrong) . '</ul>');
		foreach ($changes as $name => $value) {
			if ($value === null) {
				imgboard_setting_delete('site.' . $name);
				modLog('Site setting put back to default: ' . $defs[$name][1]);
			} else {
				imgboard_setting_set('site.' . $name, $value);
				modLog('Site setting changed: ' . $defs[$name][1] . ' = ' . htmlspecialchars($value === '' ? '(empty)' : mb_strimwidth($value, 0, 80, '...')));
			}
		}
		header('Location: ?/' . imgboard_mod_ext('settings') . '&saved=' . count($changes), true, $config['redirect_http']);
		if ($changes) {
			// answer first; a big site takes a while to rebuild
			if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
			imgboard_rebuild_everything();
		}
		return;
	}

	$sections = [];
	foreach ($defs as $name => $def) {
		$sections[$def[0]][] = [
			'name' => $name, 'id' => 'set-' . preg_replace('/[^a-z0-9]+/', '-', $name),
			'label' => $def[1], 'type' => $def[2], 'help' => $def[3], 'min' => $def[4] ?? 0, 'max' => $def[5] ?? 0,
			'value' => imgboard_site_setting_current($name, $def),
			'changed' => imgboard_setting_get('site.' . $name, "\0") !== "\0",
		];
	}
	echo mod_page('Site settings', 'mod/site_settings.html', [
		'sections' => $sections,
		'styles'   => array_keys($config['stylesheets']),
		'saved'    => isset($_GET['saved']) ? (int)$_GET['saved'] : null,
		'token'    => make_secure_link_token('settings'),
	], $mod);
}
