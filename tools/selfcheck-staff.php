<?php
// Self-check for staff capcodes and role guides (inc/mod/staff-roles.php).
// Run: docker compose exec -T -u www-data -w /var/www php php tools/selfcheck-staff.php
// (from a source checkout: php tools/selfcheck-staff.php)
define('TINYBOARD', 1);
$inc = __DIR__ . '/../inc';
if (!is_file("$inc/mod/staff-roles.php")) { $inc = '/var/www/inc'; }
require "$inc/mod/staff-roles.php";

$fail = 0;
function chk($cond, $msg) { global $fail; if (!$cond) { echo "FAIL $msg\n"; $fail++; } }

// the rules list the guide prints (pure function pulled out of pending.php)
preg_match('/^function imgboard_rules_list.*?^}\r?\n/ms', file_get_contents("$inc/mod/pending.php"), $f);
eval($f[0]);
const IMGBOARD_DEFAULT_RULES = '';
$stored = '';
function imgboard_setting_get($n, $d = '') { return $GLOBALS['stored']; }

$long = str_repeat('word ', 60) . 'END';
$stored = "<ol><li>Not allowed, including:<ul><li>Child abuse</li><li>Animal crush</li><li>Other content. </li></ul></li><li>$long</li></ol>";
$full = imgboard_rules_list(2000);
chk($full[0]['text'] === 'Not allowed, including: Child abuse; Animal crush; Other content.', 'nested rules are separated: ' . $full[0]['text']);
chk($full[1]['text'] === $long, 'long rules are whole for the guide');
chk(mb_strlen(imgboard_rules_list()[1]['text']) === 200, 'the ban picker stays short');

// capcodes
$config = ['mod' => ['capcode' => [20 => ['Mod'], 30 => true, 40 => true]]];
chk(imgboard_role_capcode(20) === 'Mod' && imgboard_role_capcode(30) === 'Manager', 'mod and manager');
chk(imgboard_role_capcode(35) === null && imgboard_role_capcode(40) === 'Admin', 'admin is the top role, 35 is gone');
chk(imgboard_role_capcode(5) === null && imgboard_role_capcode(10) === null && imgboard_role_capcode(99) === null, 'no box below Mod');

// the capcode a typed name stands for: no spelling gets past the rank it needs
foreach (['imgboard_capcode_resolve', 'imgboard_capcode_lookup', 'imgboard_capcode_custom_list', 'imgboard_capcode_builtin_members'] as $name) {
	preg_match('/^function ' . $name . '\b.*?^}\r?\n/ms', file_get_contents("$inc/mod/pending.php"), $f);
	eval($f[0]);
}
$stored = '';
foreach (['Admin', 'admin', 'ADMIN', 'Root', 'root'] as $cap) {
	chk((imgboard_capcode_resolve($cap)['minrank'] ?? 0) === 40 && imgboard_capcode_resolve($cap)['name'] === 'Admin', "## $cap needs the Admin");
}
chk(imgboard_capcode_resolve('manager')['name'] === 'Manager' && imgboard_capcode_resolve('manager')['minrank'] === 30, '## manager is Manager');
chk(imgboard_capcode_resolve('Something') === null, 'other text is free');

// account names
chk(imgboard_next_staff_name('Mod', [], 0) === ['mod1', 1], 'first of a role');
chk(imgboard_next_staff_name('Mod', ['admin', 'Mod2', 'mod1', 'moderator9'], 0) === ['mod3', 3], 'follows the highest');
chk(imgboard_next_staff_name('Janitor', ['mod7'], 4) === ['janitor5', 5], 'deleted numbers are not reused');

// role guides
$rules = [['n' => 1, 'text' => 'No <b>x</b> & y']];
foreach ([5, 10, 20, 30, 40] as $t) {
	$g = imgboard_role_guide($t, $rules);
	chk($g && strpos($g, 'MPA') !== false && strpos($g, 'LPA') !== false, "queues $t");
	chk(strpos($g, 'No &lt;b&gt;x&lt;/b&gt; &amp; y') !== false, "rules escaped $t");
	chk((strpos($g, 'Stay anonymous') !== false) === ($t <= 30), "anonymity $t");
	chk(strlen($g) < 60000, "fits pms.message $t");
	chk((strpos($g, '## ' . (IMGBOARD_ROLE_CAPCODES[$t] ?? 'none')) !== false) === ($t >= 20), "own capcode $t");
}
chk(strpos(imgboard_role_guide(30, $rules), 'Open and export') === false && strpos(imgboard_role_guide(40, $rules), 'Open and export') !== false, 'bulk data is for the Admin');
foreach ([5, 10, 20, 30, 40] as $t) chk(!preg_match('/\b(an Manager|a Admin|tells? Root)\b/', imgboard_role_guide($t, $rules)), "wording $t");
chk(strpos(imgboard_role_guide(5, $rules), 'cannot delete or ban') !== false, 'mediator only proposes');
chk(imgboard_role_guide(99, $rules) === null, 'disabled gets none');
chk(strpos(imgboard_role_guide(10, []), '<ol></ol>') === false, 'no empty rules list');
$huge = array_fill(0, 100, ['n' => 1, 'text' => str_repeat('x', 2000)]);
chk(strlen(imgboard_role_guide(40, $huge)) < 60000, 'huge rules still fit pms.message');
chk(strpos(imgboard_role_guide(10, $rules), 'on the post shown in the queue') !== false, 'guide points at the queued post');

echo $fail ? "FAILED $fail\n" : "all staff checks passed\n";
exit($fail ? 1 : 0);
