<?php
// Self-check for two-step login codes (inc/mod/two-step.php).
// Usage: php tools/selfcheck-twostep.php
define('TINYBOARD', true);
$inc = is_file(__DIR__ . '/../inc/mod/two-step.php') ? __DIR__ . '/../inc' : '/var/www/inc';
require "$inc/mod/two-step.php";
$bad = 0;
$ok = function (string $what, bool $pass) use (&$bad) { if (!$pass) { $bad++; echo "FAIL $what\n"; } };

// RFC 6238 test values (SHA-1), last six digits.
$secret = imgboard_base32_encode('12345678901234567890');
$ok('base32', $secret === 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ' && imgboard_base32_decode($secret) === '12345678901234567890');
foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $t => $code) {
	$ok("code at $t", imgboard_totp($secret, intdiv($t, 30)) === $code);
	$ok("step at $t", imgboard_totp_step($secret, $code, $t) === intdiv($t, 30));
	$ok("30 s late at $t", imgboard_totp_step($secret, $code, $t + 30) === intdiv($t, 30));
	$ok("90 s late at $t", imgboard_totp_step($secret, $code, $t + 90) === 0);
}
$ok('no secret, no code', imgboard_totp_step('', imgboard_totp('', 1), 30) === 0);
$ok('wrong code', imgboard_totp_step($secret, '000000', 59) === 0);
for ($i = 0; $i < 200; $i++) {
	$raw = random_bytes(20);
	$ok('base32 round trip', imgboard_base32_decode(imgboard_base32_encode($raw)) === $raw);
}

echo $bad ? "$bad failed\n" : "two-step: all OK\n";
exit($bad ? 1 : 0);
