<?php
// php test.php
$lib = is_dir(__DIR__ . '/imgboard_admin') ? __DIR__ . '/imgboard_admin/lib' : '/usr/src/roundcubemail/plugins/imgboard_admin/lib';
require $lib . '/Totp.php';
require $lib . '/Accounts.php';

putenv('MAIL_DOMAIN=example.com');
$failures = 0;
function check($what, $ok)
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    $failures += $ok ? 0 : 1;
}
function throws(callable $fn)
{
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        return true;
    }

    return false;
}

$dir = sys_get_temp_dir() . '/accounts-' . bin2hex(random_bytes(4));
mkdir($dir);
$time = 1000000;
$store = new Accounts($dir, 'root@example.com', '10.0.0.10', function () use (&$time) { return $time; });
$root = 'root@example.com';
$bob = 'bob@example.com';

// RFC 6238 test secret "12345678901234567890" at T=59 gives 94287082, six digits 287082
check('totp matches the RFC vector', Totp::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1) === '287082');

check('address gets the domain', Accounts::address(' Bob ') === $bob);
foreach (['a..b@example.com', '.a@example.com', 'a@evil.org', "a@example.com\n", 'a:b@example.com', '../a@example.com', 'a/b@example.com'] as $bad) {
    check('refuses ' . json_encode($bad), !Accounts::validAddress($bad));
}

$rootPass = $store->create($root, 'test');
$bobPass = $store->create($bob, $root);
check('passwords verify', $store->verifyPassword($bob, $bobPass) && !$store->verifyPassword($bob, $rootPass));
check('no duplicates', throws(fn () => $store->create($bob, $root)));
$users = file_get_contents("$dir/users");
check('users are limited to the webmail', str_contains($users, "$bob:{ARGON2ID}") && preg_match('/^bob@.*allow_nets=10\.0\.0\.10$/m', $users));
check('admin is not limited', preg_match('/^root@.*::::::$/m', $users) === 1);
check('new user must change password', $store->info($bob)['must_change']);
check('short password refused', throws(fn () => $store->setPassword($bob, 'short')));
$store->setPassword($bob, 'a-long-enough-password');
check('password change works', $store->verifyPassword($bob, 'a-long-enough-password') && empty($store->info($bob)['must_change']));

check('admin cannot be blocked', throws(fn () => $store->setBlocked($root, true, $root)));
check('admin cannot be deleted', throws(fn () => $store->delete($root, $root)));
$store->setBlocked($bob, true, $root);
check('blocked user cannot log in anywhere', preg_match('/^bob@.*allow_nets=127\.0\.0\.2\/32$/m', file_get_contents("$dir/users")) === 1);
$store->setBlocked($bob, false, $root);

$secret = $store->startTwoFactor($bob);
check('two-factor stays off until confirmed', empty($store->info($bob)['totp']) && !$store->confirmTwoFactor($bob, '000000x'));
check('two-factor confirms with a good code', $store->confirmTwoFactor($bob, Totp::code($secret, intdiv($time, 30))));
check('a used code is refused', $store->checkCode($bob, Totp::code($secret, intdiv($time, 30))) === null);
$time += 60;
$step = $store->checkCode($bob, Totp::code($secret, intdiv($time, 30)));
check('a fresh code works', $step !== null);
$store->useCode($bob, $step);
check('and only once', $store->checkCode($bob, Totp::code($secret, $step)) === null);
check('a working secret cannot be replaced', throws(fn () => $store->startTwoFactor($bob)));

for ($i = 0; $i < 4; $i++) {
    $store->failed($bob, '1.1.1.1');
}
check('four failures do not lock', !$store->locked($bob, '1.1.1.1'));
$store->failed($bob, '1.1.1.1');
check('five failures lock that address', $store->locked($bob, '1.1.1.1') && !$store->locked($bob, '2.2.2.2'));
check('the lock is visible to the admin', $store->all()[$bob]['locked']);
$store->unlock($bob, $root);
check('admin can unlock', !$store->locked($bob, '1.1.1.1'));
for ($i = 0; $i < 30; $i++) {
    $store->failed("guess$i@example.com", '3.3.3.3');
}
check('one address guessing many names is locked', $store->locked($bob, '3.3.3.3'));
$time += 901;
check('locks expire', !$store->locked($bob, '3.3.3.3'));

$new = $store->reset($bob, $root);
check('reset clears two-factor and forces a change', empty($store->info($bob)['totp']) && $store->info($bob)['must_change'] && $store->verifyPassword($bob, $new));
$store->delete($bob, $root);
check('delete removes the login', !$store->exists($bob));
check('actions are recorded', str_contains(json_encode($store->history()), "deleted $bob"));

array_map('unlink', glob("$dir/{,.}[!.]*", GLOB_BRACE));
rmdir($dir);
echo $failures ? "$failures FAILED\n" : "all passed\n";
exit($failures ? 1 : 0);
