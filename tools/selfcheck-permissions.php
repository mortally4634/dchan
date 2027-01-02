<?php
// Self-check for ?/roles (inc/permissions.php, inc/mod/roles.php).
// Run: php tools/selfcheck-permissions.php
define('TINYBOARD', 1);
$root = dirname(__DIR__);
if (!is_file("$root/inc/permissions.php")) { $root = '/var/www'; }
$stored = [];
function imgboard_setting_get($name, $default = '') { return $GLOBALS['stored'][$name] ?? $default; }
require "$root/inc/permissions.php";
require "$root/inc/mod/roles.php";
require "$root/inc/mod/staff-roles.php";
define('DISABLED', 99);

$fail = 0;
function chk($cond, $msg) { global $fail; if (!$cond) { echo "FAIL $msg\n"; $fail++; } }

// A site's own permissions, as its instance-config.php lists them.
$config = ['mod' => []];
$own = [];
if (preg_match_all("/more_permissions'\\]\\['(\\w+)'\\]/", file_get_contents("$root/inc/instance-config.php"), $m)) $own = array_flip($m[1]);

// Every permission the code asks for is on the page, or kept for the Admin on purpose.
$asked = $defined = [];
foreach (['inc' => 'php', 'templates' => 'html'] as $dir => $ext) {
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS)) as $f) {
		if ($f->getExtension() !== $ext) continue;
		$code = preg_replace('~^\s*(?://|\*|#).*$~m', '', file_get_contents($f));
		// config.php replaces the whole $config['mod'] once: what was set before that is gone.
		if (preg_match("/^\\s*\\\$config\\['mod'\\] *= *\\[/m", $code, $m, PREG_OFFSET_CAPTURE)) $code = substr($code, $m[0][1]);
		if (preg_match_all("/hasPermission\\(\\s*(?:\\$\\w*config\\['mod'\\]\\['(\\w+)'\\]|config\\.mod\\.(\\w+))/i", $code, $m)) $asked += array_flip(array_filter(array_merge($m[1], $m[2])));
		if (preg_match_all("/\\\$config\\['mod'\\]\\['(\\w+)'\\]\\s*=[^=]/", $code, $m)) $defined += array_flip($m[1]);
	}
}
foreach (glob("$root/*.php") as $f) {
	if (preg_match_all("/hasPermission\\(\\s*\\\$config\\['mod'\\]\\['(\\w+)'\\]/", file_get_contents($f), $m)) $asked += array_flip($m[1]);
}
$list = imgboard_permission_list();
// edit_ban follows ban, flood follows bypass_filters; edit_turnstile only shows a heading,
// view_banquestionmark is a yes/no setting.
$known = $list + $own + IMGBOARD_ADMIN_ONLY_PERMISSIONS + ['edit_ban' => 1, 'flood' => 1, 'edit_turnstile' => 1, 'view_banquestionmark' => 1];
chk(count($asked) > 80, 'permissions found');
foreach (array_keys(array_diff_key($asked, $known)) as $name) chk(false, "$name is missing from imgboard_permission_list()");
foreach (array_keys(array_diff_key($list, $defined)) as $name) chk(false, "$name is on the page but not defined");
chk(!array_intersect_key($list, IMGBOARD_ADMIN_ONLY_PERMISSIONS), 'nothing that could take over the site is on the page');
chk(count(array_unique(array_column($list, 1))) === count($list), 'every label is different');
foreach (['Posts', 'Staff'] as $s) chk(in_array($s, array_column($list, 0), true), "section $s");

// applying what is stored
$fresh = function () {
	$c = ['mod' => ['groups' => [5 => 'Mediator', 10 => 'Janitor', 20 => 'Mod', 30 => 'Manager', 40 => 'Admin', 99 => 'Disabled'],
		'ban' => 10, 'delete' => 10, 'show_ip' => 20, 'rawhtml' => 40, 'edit_config' => 40]];
	$c['mod']['edit_ban'] = &$c['mod']['ban'];
	return $c;
};
$config = $fresh();
imgboard_apply_permissions();
chk($config['mod']['ban'] === 10 && imgboard_permission_changes(10) === [[], []], 'nothing stored, nothing changed');
$stored['role_permissions'] = json_encode(['ban' => 20, 'show_ip' => 10, 'delete' => 35, 'rawhtml' => 5, 'edit_config' => 5, 'groups' => 5, 'nonsense' => 5]);
for ($i = 0; $i < 2; $i++) { // the config is loaded again on every board opened
	$config = $fresh();
	imgboard_apply_permissions();
	chk($config['mod']['ban'] === 20 && $config['mod']['edit_ban'] === 20, 'ban moves, and editing bans with it');
	chk($config['mod']['show_ip'] === 10, 'show_ip moves');
	chk($config['mod']['delete'] === 10, 'a level that is no role is ignored');
	chk($config['mod']['rawhtml'] === 40 && $config['mod']['edit_config'] === 40, 'Admin-only permissions cannot be stored');
	chk(is_array($config['mod']['groups']) && !isset($config['mod']['nonsense']), 'other keys cannot be stored');
	chk(imgboard_permission_defaults()['ban'] === 10, 'the default is remembered');
}
chk(imgboard_permission_changes(10) === [['See real IP addresses'], ['Ban, and edit bans']], 'what a Janitor gained and lost');
chk(imgboard_permission_changes(20) === [[], []] && imgboard_permission_changes(5) === [[], []], 'the others did not change');
foreach (['junk', '[]', 'null', '{"ban":[1]}', '{"ban":"5; x"}', '{"ban":-1}'] as $bad) {
	$stored['role_permissions'] = $bad;
	$config = $fresh();
	imgboard_apply_permissions();
	chk($config['mod']['ban'] === 10, "junk is ignored: $bad");
}
chk(imgboard_permission_clean('99') === 99 && imgboard_permission_clean("5\n") === null && imgboard_permission_clean('') === null, 'levels');

// the guide says so
$stored['role_permissions'] = json_encode(['show_ip' => 10, 'ban' => 99]);
$stored['role_permissions_time'] = '1999999999';
$config = $fresh();
imgboard_apply_permissions();
$g = imgboard_role_guide(10, []);
chk(strpos($g, 'You may now also:</p><ul><li>See real IP addresses') !== false && strpos($g, 'You may no longer:</p><ul><li>Ban, and edit bans') !== false, 'guide lists the changes');
chk(strpos($g, 'Updated 1999999999') !== false, 'guide shows when');
chk(strpos(imgboard_role_guide(5, []), 'Changed on this site') === false, 'no such part for an unchanged role');

// nobody gives a role as high as their own
$a = fn($type) => ['id' => 1, 'type' => $type];
chk(imgboard_may_give_role($a(40), 40) && imgboard_may_give_role($a(30), 20) && !imgboard_may_give_role($a(30), 30), 'Admin and Manager');
chk(!imgboard_may_give_role($a(10), 20) && !imgboard_may_give_role($a(10), 10) && imgboard_may_give_role($a(10), 5), 'a Janitor only makes Mediators');
chk(!imgboard_may_give_role(['type' => 40, 'real_type' => 10], 20), 'the real rank counts');

echo $fail ? "FAILED $fail\n" : "all permission checks passed\n";
exit($fail ? 1 : 0);
