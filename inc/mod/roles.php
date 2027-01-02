<?php
/*
 *  Roles & permissions (?/roles). The Admin's alone, whatever is stored. The list of permissions
 *  is in inc/permissions.php.
 */
defined('TINYBOARD') or exit;

// May $actor give someone this role? Only the Admin gives roles as high as their own, or higher.
function imgboard_may_give_role(array $actor, int $type): bool {
	$rank = (int)($actor['real_type'] ?? $actor['type'] ?? 0);
	return $rank === 40 || $type < $rank;
}

function imgboard_role_from(int $level): string {
	global $config;
	if ($level === DISABLED) return 'nobody';
	$top = max(array_diff(imgboard_permission_levels(), [DISABLED]));
	return ($config['mod']['groups'][$level] ?? "level $level") . ($level === $top ? ' only' : ' and up');
}

function mod_roles($ctx) {
	global $config, $mod;
	if ((int)$mod['type'] !== ADMIN) error($config['error']['noaccess']);
	$defaults = imgboard_permission_defaults();
	$list = array_intersect_key(imgboard_permission_list(), $defaults);

	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		imgboard_confirm_password();
		$posted = is_array($_POST['perm'] ?? null) ? $_POST['perm'] : [];
		$reset = !empty($_POST['reset_all']);
		$store = $changes = [];
		foreach ($list as $name => $def) {
			$now = (int)$config['mod'][$name];
			$level = $reset ? $defaults[$name] : (array_key_exists($name, $posted) ? imgboard_permission_clean($posted[$name]) : $now);
			if ($level === null) error('That is not a role. Nothing was saved.');
			if ($level !== $defaults[$name]) $store[$name] = $level;
			if ($level !== $now) $changes[] = $def[1] . ': ' . imgboard_role_from($now) . ' -> ' . imgboard_role_from($level);
		}
		if ($changes) {
			imgboard_setting_set('role_permissions', json_encode($store, JSON_FORCE_OBJECT));
			imgboard_setting_set('role_permissions_time', (string)time());
			foreach ($changes as $line) modLog('Permission changed: ' . htmlspecialchars($line));
		}
		header('Location: ?/' . imgboard_mod_ext('roles') . '&saved=' . count($changes), true, $config['redirect_http']);
		return;
	}

	$sections = [];
	$changed = 0;
	foreach ($list as $name => $def) {
		$level = (int)$config['mod'][$name];
		if ($level !== $defaults[$name]) $changed++;
		$sections[$def[0]][] = [
			'name' => $name, 'label' => $def[1], 'help' => $def[2] ?? '', 'risky' => !empty($def[3]), 'level' => $level,
			'default' => $level !== $defaults[$name] ? imgboard_role_from($defaults[$name]) : '',
		];
	}
	$roles = [];
	foreach (imgboard_permission_levels() as $level) $roles[$level] = ucfirst(imgboard_role_from($level));
	echo mod_page('Roles & permissions', 'mod/roles.html', [
		'sections'   => $sections,
		'roles'      => $roles,
		'changed'    => $changed,
		'admin_only' => array_values(IMGBOARD_ADMIN_ONLY_PERMISSIONS),
		'saved'      => isset($_GET['saved']) ? (int)$_GET['saved'] : null,
		'token'      => make_secure_link_token('roles'),
	], $mod);
}
