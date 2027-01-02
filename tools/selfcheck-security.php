<?php
// Self-check for the pure security helpers.
// Run: docker compose exec -T -u www-data -w /var/www php php tools/selfcheck-security.php
// (from a source checkout: php tools/selfcheck-security.php)
define('TINYBOARD', 1);
$inc = __DIR__ . '/../inc';
if (!is_file("$inc/salts.php")) { $inc = '/var/www/inc'; }
require "$inc/mod/auth.php";
require "$inc/mod/pages.php";
require "$inc/salts.php";
require "$inc/integrations.php";
require "$inc/lib/webm/ffmpeg.php";

$fail = 0;
function chk($cond, $msg) { global $fail; if (!$cond) { echo "FAIL $msg\n"; $fail++; } }

// session issue time, including random parts that look like exponents
chk(imgboard_cookie_issued('1795739253.00e826051bd910e6') === 1795739253, 'exponent-like salt keeps its time');
chk(imgboard_cookie_issued('1795739254.7e427cc44ca1bb80') === 1795739254, 'huge exponent keeps its time');
chk(imgboard_cookie_issued('') === 0 && imgboard_cookie_issued('garbage') === 0, 'junk salt counts as expired');

// account hierarchy
$u = fn($id, $type) => ['id' => $id, 'type' => $type];
chk(!imgboard_can_manage_user($u(2, 30), $u(1, 40)), 'a Manager cannot manage the Admin');
chk(!imgboard_can_manage_user($u(2, 30), $u(3, 30)), 'admin cannot manage another admin');
chk(!imgboard_can_manage_user($u(2, 30), $u(3, 30)), 'a Manager cannot manage another Manager');
chk(imgboard_can_manage_user($u(2, 30), $u(2, 30)), 'self is allowed');
chk(imgboard_can_manage_user($u(2, 30), $u(4, 20)), 'lower rank is allowed');
chk(imgboard_can_manage_user($u(1, '40'), $u(5, '40')), 'Admin manages everyone');

// log redaction
chk(imgboard_redact_ips('User at 203.0.113.9 deleted #4') === 'User at xxxx deleted #4', 'ipv4');
chk(imgboard_redact_ips('User at 2001:db8::77 deleted #4') === 'User at xxxx deleted #4', 'ipv6');
chk(imgboard_redact_ips('<a href="?/IP/fdd0::1:2">fdd0::1:2</a>') === '<a href="?/IP/xxxx">xxxx</a>', 'ipv6 link');
chk(strpos(imgboard_redact_ips('ban for 2001:db8::/32 added'), 'db8') === false, 'ipv6 range');
chk(imgboard_redact_ips('Deleted post #12 at 10:30') === 'Deleted post #12 at 10:30', 'times are not addresses');

// salts: public ones replaced and stable, private ones kept
$file = tempnam(sys_get_temp_dir(), 'salt'); unlink($file);
$mk = fn() => ['cookies' => ['salt' => 'imgboard-cookie-salt-change-me'], 'secure_trip_salt' => 'my-own-salt',
	'secure_password_salt' => IMGBOARD_PUBLIC_SALTS[2]];
$a = $mk(); imgboard_replace_public_salts($a, $file);
$b = $mk(); imgboard_replace_public_salts($b, $file);
chk(strlen($a['cookies']['salt']) === 64 && $a['cookies']['salt'] !== $a['secure_password_salt'], 'public salts replaced');
chk($a['secure_trip_salt'] === 'my-own-salt', 'own salt kept');
chk($a === $b, 'salts are stable');
chk(strpos(file_get_contents($file), '<?php exit; ?>') === 0, 'salt file cannot print itself');
unlink($file);

// MP4 validation
$config = ['webm' => ['allow_audio' => true, 'max_length' => 120], 'error' => ['invalidwebm' => 'bad', 'genwebmerror' => 'gen']];
$mp4 = fn(array $codecs, string $format = 'mov,mp4,m4a,3gp,3g2,mj2') => ['format' => ['filename' => 'a.mp4', 'format_name' => $format, 'duration' => 1],
	'streams' => array_map(fn($c) => ['codec_type' => $c[0], 'codec_name' => $c[1], 'width' => 8, 'height' => 8], $codecs)];
chk(is_valid_webm($mp4([['video', 'h264'], ['audio', 'aac'], ['data', 'bin']])) === null, 'h264 + aac accepted');
chk(is_valid_webm($mp4([['video', 'mpeg4'], ['audio', 'aac']])) !== null, 'wrong video codec rejected');
chk(is_valid_webm($mp4([['video', 'h264'], ['audio', 'pcm_s16le']])) !== null, 'wrong audio codec rejected');
chk(is_valid_webm($mp4([['video', 'h264']], 'hls')) !== null, 'wrong container rejected');

// deployment files (present in a source checkout only)
// push addresses: only the browsers' own services
foreach (['https://fcm.googleapis.com/fcm/send/abc:DEF', 'https://updates.push.services.mozilla.com/wpush/v2/gAAA', 'https://db5p.notify.windows.com/w/?token=a%2b', 'https://web.push.apple.com/QOx'] as $u) chk(imgboard_push_endpoint_ok($u), "push address taken: $u");
foreach (['https://192.168.50.1/x', 'https://db:3306/x', 'https://localhost/x', 'http://fcm.googleapis.com/x', 'https://fcm.googleapis.com.evil.example/x', 'https://evil.example/fcm.googleapis.com/x', 'https://fcm.googleapis.com@10.0.0.1/x', 'https://evilpush.apple.com/x', 'https://fcm.googleapis.com:22/x', "https://fcm.googleapis.com/x\n", ''] as $u) chk(!imgboard_push_endpoint_ok($u), 'push address refused: ' . json_encode($u));

$root = __DIR__ . '/..';
// Every permission that is asked for must exist: an undefined one used to be open to all staff.
$asked = $defined = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/inc", FilesystemIterator::SKIP_DOTS)) as $f) {
	if ($f->getExtension() !== 'php') continue;
	$code = preg_replace('~^\s*(?://|\*|#).*$~m', '', file_get_contents($f));
	if (preg_match_all("/hasPermission\\(\\s*\\$\\w*config\\['mod'\\]\\['(\\w+)'\\]/i", $code, $m)) $asked += array_flip($m[1]);
	if (preg_match_all("/\\\$config\\['mod'\\]\\['(\\w+)'\\]\\s*=[^=]/", $code, $m)) $defined += array_flip($m[1]);
}
foreach (is_dir("$root/templates") ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/templates", FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS)) : [] as $f) {
	if ($f->getExtension() === 'html' && preg_match_all('/hasPermission\(config\.mod\.(\w+)/', file_get_contents($f), $m)) $asked += array_flip($m[1]);
}
// A permission set in inc/mod/ is lost when a board is opened, because the config is loaded again.
foreach (glob("$root/inc/mod/*.php") as $f) {
	if (preg_match_all("/^\\s*\\\$config\\['mod'\\]\\['(?!custom_pages)(\\w+)'\\]\\s*=[^=]/m", file_get_contents($f), $m)) chk(false, basename($f) . ' sets ' . implode(', ', $m[1]) . ': move it to inc/config.php');
}
chk(count($asked) > 80 && count($defined) > 80, 'permissions found');
foreach (array_keys(array_diff_key($asked, $defined)) as $name) chk(false, "permission $name is not defined");
if (is_file("$root/compose.yml")) {
	$compose = file_get_contents("$root/compose.yml");
	$env = file_get_contents("$root/.env.example");
	preg_match_all("/getenv\('(VICHAN_[A-Z_]+)'\)/", file_get_contents("$root/inc/instance-config.php"), $m);
	foreach (array_unique($m[1]) as $var) {
		chk((bool)preg_match("/^\s+$var:/m", $compose), "compose.yml passes $var to PHP");
		chk((bool)preg_match("/^#?\s*$var=/m", $env), ".env.example mentions $var");
	}
	foreach (['VICHAN_MYSQL_PASSWORD', 'MYSQL_PASSWORD', 'MYSQL_ROOT_PASSWORD', 'VICHAN_CACHE_PASSWORD'] as $var) {
		chk((bool)preg_match("/^$var=\s*$/m", $env), ".env.example ships no value for $var");
		chk((bool)preg_match('/\$\{' . $var . ':\?/', $compose), "compose.yml refuses to start without $var");
	}
	chk(strpos(file_get_contents("$root/inc/instance-config.php"), "'vichan!'") === false, 'no fallback database password');
	chk((bool)preg_match('/location ~\*? \^\/\(\?:[a-z|]*\bvendor\b[a-z|]*\)\//', file_get_contents("$root/docker/nginx/vichan.conf")), 'nginx blocks /vendor/');
	// The generic PHP location must only run a file that exists, or fix_pathinfo runs
	// /install.php/x.php as install.php past the exact-match deny (pentest F1).
	chk((bool)preg_match('/location ~ \\\\\.php\$ \{\s*(?:#[^\n]*\n\s*)*try_files \$uri =404;/', file_get_contents("$root/docker/nginx/vichan.conf")), 'nginx .php location has try_files');
	// install.php must refuse the fresh installer when the database is already set up (F1).
	chk(strpos(file_get_contents("$root/install.php"), 'vichan is already installed.') !== false, 'installer self-gates when already set up');
	chk(!is_file("$root/securimage.php"), 'unused securimage.php endpoint is gone');
}

echo $fail ? "FAILED $fail\n" : "all security checks passed\n";
exit($fail ? 1 : 0);
