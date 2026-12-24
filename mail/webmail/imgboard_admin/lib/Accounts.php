<?php
/**
 * Mail accounts, shared with Dovecot and the receiver through two files:
 *   users      Dovecot passwd-file (name, hash, where it may log in from)
 *   state.json two-factor secrets, flags, failed logins, admin history
 * There is exactly one admin, fixed by configuration, so no screen can grant it.
 */
class Accounts
{
    const MIN_PASSWORD = 12;
    // [failures, within seconds]
    const LIMIT_USER_IP = [5, 900];
    const LIMIT_IP = [30, 900];
    const LIMIT_USER = [50, 3600];

    private $dir;
    private $admin;
    private $webmailIp;
    private $now;

    public function __construct($dir, $admin, $webmailIp, ?callable $clock = null)
    {
        $this->dir = rtrim($dir, '/');
        $this->admin = strtolower($admin);
        $this->webmailIp = $webmailIp;
        $this->now = $clock ?: 'time';
    }

    public static function domain()
    {
        // Fail loudly rather than silently minting name@example.com addresses (which can
        // never receive the real domain's mail) if MAIL_DOMAIN is somehow unset.
        $d = strtolower((string) getenv('MAIL_DOMAIN'));
        if ($d === '') {
            throw new \RuntimeException('MAIL_DOMAIN is not set');
        }
        return $d;
    }

    public static function address($name)
    {
        $name = strtolower(trim((string) $name));

        return str_contains($name, '@') ? $name : $name . '@' . self::domain();
    }

    public static function validAddress($email)
    {
        return preg_match('/^[a-z0-9][a-z0-9._-]{0,63}@' . preg_quote(self::domain(), '/') . '$/D', $email) === 1
            && !str_contains($email, '..');
    }

    public function isAdmin($email)
    {
        return strtolower((string) $email) === $this->admin;
    }

    public function exists($email)
    {
        return isset($this->hashes()[$email]);
    }

    public function all()
    {
        $state = $this->read();
        $list = [];
        foreach (array_keys($this->hashes()) as $email) {
            $u = $state['users'][$email] ?? [];
            $list[$email] = [
                'admin' => $this->isAdmin($email),
                'blocked' => !empty($u['blocked']),
                'twofactor' => !empty($u['totp']),
                'must_change' => !empty($u['must_change']),
                'locked' => $this->lockedIn($state, $email, null),
            ];
        }
        ksort($list);

        return $list;
    }

    public function info($email)
    {
        return $this->read()['users'][$email] ?? [];
    }

    /** Creates an account and returns its one-time password. */
    public function create($email, $by)
    {
        if (!self::validAddress($email)) {
            throw new InvalidArgumentException('Use letters, digits, dot, dash or underscore.');
        }
        $password = self::generatePassword();
        $this->change(function (&$state, &$hashes) use ($email, $password, $by) {
            if (isset($hashes[$email])) {
                throw new InvalidArgumentException('That account already exists.');
            }
            $hashes[$email] = self::hash($password);
            $state['users'][$email] = ['must_change' => !$this->isAdmin($email)];
            $this->record($state, $by, "created $email");
        });

        return $password;
    }

    /** A new one-time password; also removes two-factor so a locked-out person can get back in. */
    public function reset($email, $by)
    {
        $password = self::generatePassword();
        $this->change(function (&$state, &$hashes) use ($email, $password, $by) {
            $this->mustExist($hashes, $email);
            $hashes[$email] = self::hash($password);
            $state['users'][$email] = ['must_change' => true, 'blocked' => !empty($state['users'][$email]['blocked'])];
            $this->unlockIn($state, $email);
            $this->record($state, $by, "reset password and two-factor for $email");
        });

        return $password;
    }

    public function setPassword($email, $password)
    {
        if (strlen($password) < self::MIN_PASSWORD) {
            throw new InvalidArgumentException('Use at least ' . self::MIN_PASSWORD . ' characters.');
        }
        $this->change(function (&$state, &$hashes) use ($email, $password) {
            $this->mustExist($hashes, $email);
            $hashes[$email] = self::hash($password);
            $state['users'][$email]['must_change'] = false;
        });
    }

    public function verifyPassword($email, $password)
    {
        $hash = $this->hashes()[$email] ?? null;

        return $hash !== null && password_verify($password, $hash);
    }

    public function setBlocked($email, $blocked, $by)
    {
        $this->change(function (&$state, &$hashes) use ($email, $blocked, $by) {
            $this->mustExist($hashes, $email);
            $this->protectAdmin($email);
            $state['users'][$email]['blocked'] = (bool) $blocked;
            $this->record($state, $by, ($blocked ? 'blocked ' : 'unblocked ') . $email);
        });
    }

    public function delete($email, $by)
    {
        $this->change(function (&$state, &$hashes) use ($email, $by) {
            $this->mustExist($hashes, $email);
            $this->protectAdmin($email);
            unset($hashes[$email], $state['users'][$email]);
            $this->record($state, $by, "deleted $email");
        });
    }

    public function unlock($email, $by)
    {
        $this->change(function (&$state) use ($email, $by) {
            $this->unlockIn($state, $email);
            $this->record($state, $by, "unlocked $email");
        });
    }

    public function history()
    {
        return array_reverse($this->read()['log']);
    }

    // Two-factor

    public function startTwoFactor($email)
    {
        $secret = Totp::secret();
        $this->change(function (&$state) use ($email, $secret) {
            // Replacing a working secret would be a way around knowing it.
            if (!empty($state['users'][$email]['totp'])) {
                throw new InvalidArgumentException('Two-factor login is already on. Turn it off first.');
            }
            $state['users'][$email]['totp_pending'] = $secret;
        });

        return $secret;
    }

    public function confirmTwoFactor($email, $code)
    {
        $ok = false;
        $this->change(function (&$state) use ($email, $code, &$ok) {
            $secret = $state['users'][$email]['totp_pending'] ?? null;
            $step = $secret ? Totp::match($secret, $code, ($this->now)()) : null;
            if ($step !== null) {
                $state['users'][$email]['totp'] = $secret;
                $state['users'][$email]['last_step'] = $step;
                unset($state['users'][$email]['totp_pending']);
                $ok = true;
            }
        });

        return $ok;
    }

    public function disableTwoFactor($email)
    {
        $this->change(function (&$state) use ($email) {
            unset($state['users'][$email]['totp'], $state['users'][$email]['totp_pending'], $state['users'][$email]['last_step']);
        });
    }

    /** The time step of a valid, not yet used code, or null. */
    public function checkCode($email, $code)
    {
        $u = $this->info($email);
        if (empty($u['totp'])) {
            return null;
        }
        $step = Totp::match($u['totp'], $code, ($this->now)());

        return $step !== null && $step > ($u['last_step'] ?? 0) ? $step : null;
    }

    public function useCode($email, $step)
    {
        $this->change(function (&$state) use ($email, $step) {
            $state['users'][$email]['last_step'] = $step;
        });
    }

    // Lockouts

    public function locked($email, $ip)
    {
        return $this->lockedIn($this->read(), $email, $ip);
    }

    public function failed($email, $ip)
    {
        $this->change(function (&$state) use ($email, $ip) {
            $now = ($this->now)();
            foreach ($this->keys($email, $ip) as $key => [, $window]) {
                $f = $state['fails'][$key] ?? null;
                if (!$f || $now - $f['t'] >= $window) {
                    $f = ['n' => 0, 't' => $now];
                }
                $f['n']++;
                $state['fails'][$key] = $f;
            }
            $state['fails'] = array_filter($state['fails'], fn ($f) => $now - $f['t'] < 3600);
            $state['fails'] = array_slice($state['fails'], -5000, null, true);
        });
    }

    public function succeeded($email, $ip)
    {
        $this->change(function (&$state) use ($email, $ip) {
            unset($state['fails']["ui|$email|$ip"]);
        });
    }

    private function keys($email, $ip)
    {
        return ["ui|$email|$ip" => self::LIMIT_USER_IP, "i|$ip" => self::LIMIT_IP, "u|$email" => self::LIMIT_USER];
    }

    /** With no address given, asks whether the account is locked from anywhere. */
    private function lockedIn($state, $email, $ip)
    {
        $now = ($this->now)();
        foreach ($state['fails'] as $key => $f) {
            if ($ip !== null) {
                $limit = $this->keys($email, $ip)[$key] ?? null;
            } else {
                $limit = $key === "u|$email" ? self::LIMIT_USER
                    : (str_starts_with($key, "ui|$email|") ? self::LIMIT_USER_IP : null);
            }
            if ($limit && $f['n'] >= $limit[0] && $now - $f['t'] < $limit[1]) {
                return true;
            }
        }

        return false;
    }

    private function unlockIn(&$state, $email)
    {
        foreach (array_keys($state['fails']) as $key) {
            if ($key === "u|$email" || str_starts_with($key, "ui|$email|")) {
                unset($state['fails'][$key]);
            }
        }
    }

    // Storage

    private function record(&$state, $by, $what)
    {
        $state['log'][] = ['t' => ($this->now)(), 'by' => $by, 'what' => $what];
        $state['log'] = array_slice($state['log'], -200);
        error_log("[imgboard_admin] $by $what");
    }

    private function mustExist($hashes, $email)
    {
        if (!isset($hashes[$email])) {
            throw new InvalidArgumentException('No such account.');
        }
    }

    private function protectAdmin($email)
    {
        if ($this->isAdmin($email)) {
            throw new InvalidArgumentException('The admin account cannot be blocked or deleted.');
        }
    }

    private static function hash($password)
    {
        return password_hash($password, PASSWORD_ARGON2ID);
    }

    private static function generatePassword()
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $groups = [];
        for ($g = 0; $g < 4; $g++) {
            $s = '';
            for ($i = 0; $i < 5; $i++) {
                $s .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $groups[] = $s;
        }

        return implode('-', $groups);
    }

    private function hashes()
    {
        $hashes = [];
        foreach (@file("$this->dir/users", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $parts = explode(':', $line);
            if (count($parts) > 1) {
                $hashes[$parts[0]] = preg_replace('/^\{ARGON2ID\}/', '', $parts[1]);
            }
        }

        return $hashes;
    }

    private function read()
    {
        $state = json_decode((string) @file_get_contents("$this->dir/state.json"), true);

        return (is_array($state) ? $state : []) + ['users' => [], 'fails' => [], 'log' => []];
    }

    /** Runs one change under an exclusive lock and writes both files atomically. */
    private function change(callable $fn)
    {
        $lock = fopen("$this->dir/lock", 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the account store.');
        }
        try {
            $state = $this->read();
            $hashes = $this->hashes();
            $fn($state, $hashes);
            $lines = '';
            foreach ($hashes as $email => $hash) {
                $nets = '';
                if (!empty($state['users'][$email]['blocked'])) {
                    $nets = 'allow_nets=127.0.0.2/32';
                } elseif (!$this->isAdmin($email)) {
                    // Everyone but the admin gets in through the webmail only, which enforces the sender.
                    $nets = "allow_nets=$this->webmailIp";
                }
                $lines .= "$email:{ARGON2ID}$hash::::::$nets\n";
            }
            $this->write('state.json', json_encode($state), 0600);
            $this->write('users', $lines, 0644);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function write($name, $data, $mode)
    {
        $tmp = "$this->dir/.$name." . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, $data) !== strlen($data) || !chmod($tmp, $mode) || !rename($tmp, "$this->dir/$name")) {
            @unlink($tmp);
            throw new RuntimeException("Cannot write $name.");
        }
    }
}
