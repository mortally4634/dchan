<?php
/**
 * Roundcube glue: lockouts and two-factor at login, "send only as yourself",
 * a Security page for everyone and a Users page for the admin.
 */
require_once __DIR__ . '/lib/Totp.php';
require_once __DIR__ . '/lib/Accounts.php';

class imgboard_admin extends rcube_plugin
{
    private $rc;
    private $store;
    private $step;
    private $counted = false;
    private $notice = '';

    public function init()
    {
        $this->rc = rcmail::get_instance();
        $this->store = new Accounts('/var/lib/accounts', getenv('ADMIN_ADDRESS'), getenv('WEBMAIL_IP'));
        $this->add_texts('localization/');

        $this->add_hook('authenticate', [$this, 'authenticate']);
        $this->add_hook('login_failed', [$this, 'login_failed']);
        $this->add_hook('login_after', [$this, 'login_after']);
        $this->add_hook('template_object_loginform', [$this, 'login_form']);
        $this->add_hook('startup', [$this, 'startup']);
        $this->add_hook('message_before_send', [$this, 'own_sender_only']);
        $this->add_hook('settings_actions', [$this, 'settings_actions']);
        $this->register_action('plugin.imgboard-security', [$this, 'security_action']);
        $this->register_action('plugin.imgboard-users', [$this, 'users_action']);
    }

    private function me()
    {
        return strtolower((string) $this->rc->get_user_name());
    }

    private static function ip()
    {
        return $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'];
    }

    private static function post($name)
    {
        return rcube_utils::get_input_string($name, rcube_utils::INPUT_POST, true);
    }

    // Login

    public function login_form($args)
    {
        $row = '<tr><td class="title"><label for="rcmlogintotp">Two-factor code</label></td>'
            . '<td class="input"><input name="_totp" id="rcmlogintotp" inputmode="numeric" autocomplete="one-time-code"'
            . ' class="form-control" placeholder="Two-factor code (if turned on)"></td></tr>';
        $args['content'] = str_replace('</tbody>', $row . '</tbody>', $args['content']);

        return $args;
    }

    public function authenticate($args)
    {
        $user = Accounts::address($args['user']);
        $args['user'] = $user;
        if ($this->store->locked($user, self::ip())) {
            $this->counted = true;
            $args['abort'] = true;
            $args['error'] = rcmail::ERROR_RATE_LIMIT;
        } elseif (!empty($this->store->info($user)['blocked'])) {
            // Checked here too: Dovecot may take a moment to see the change.
            $args['abort'] = true;
        } elseif (!empty($this->store->info($user)['totp'])) {
            $this->step = $this->store->checkCode($user, self::post('_totp'));
            if ($this->step === null) {
                $this->store->failed($user, self::ip());
                $this->counted = true;
                $args['abort'] = true;
            }
        }

        return $args;
    }

    public function login_failed($args)
    {
        if (!$this->counted && $args['code'] != rcmail::ERROR_INVALID_REQUEST) {
            $this->store->failed(Accounts::address($args['user']), self::ip());
        }

        return $args;
    }

    public function login_after($args)
    {
        $user = $this->me();
        $this->store->succeeded($user, self::ip());
        if ($this->step !== null) {
            $this->store->useCode($user, $this->step);
        }
        if (!empty($this->store->info($user)['must_change'])) {
            $args = ['_task' => 'settings', '_action' => 'plugin.imgboard-security'] + $args;
        }

        return $args;
    }

    public function startup($args)
    {
        if (empty($_SESSION['user_id']) || in_array($args['task'], ['login', 'logout'])) {
            return $args;
        }
        $user = $this->me();
        // A blocked or deleted account is signed out on its next click.
        if (!$this->store->exists($user) || !empty($this->store->info($user)['blocked'])) {
            $this->rc->kill_session();
            $this->rc->output->redirect(['_task' => 'login']);
        }
        if (!empty($this->store->info($user)['must_change']) && $args['task'] !== 'settings') {
            $this->rc->output->redirect(['_task' => 'settings', '_action' => 'plugin.imgboard-security']);
        }

        return $args;
    }

    public function own_sender_only($args)
    {
        $me = $this->me();
        $headers = $args['message']->headers();
        $from = array_values(rcube_mime::decode_address_list($headers['From'] ?? '', null, false));
        $extra = array_intersect_key(
            array_change_key_case($headers),
            array_flip(['sender', 'resent-from', 'resent-sender'])
        );
        if (count($from) !== 1 || strtolower($from[0]['mailto']) !== $me
            || strtolower(trim((string) $args['from'], '<> ')) !== $me || $extra
        ) {
            $args['abort'] = true;
            $args['result'] = false;
            $args['error'] = ['label' => 'smtperror', 'vars' => ['code' => '', 'msg' => 'You can only send as your own address.']];
        }

        return $args;
    }

    // Pages

    public function settings_actions($args)
    {
        $args['actions'][] = ['action' => 'plugin.imgboard-security', 'class' => 'password', 'label' => 'security', 'domain' => 'imgboard_admin'];
        if ($this->store->isAdmin($this->me())) {
            $args['actions'][] = ['action' => 'plugin.imgboard-users', 'class' => 'identities', 'label' => 'users', 'domain' => 'imgboard_admin'];
        }

        return $args;
    }

    private function submitted()
    {
        return $_SERVER['REQUEST_METHOD'] === 'POST' && $this->rc->check_request();
    }

    private function show($title, $body)
    {
        $this->register_handler('plugin.body', function () use ($title, $body) {
            return '<div class="formcontent" style="padding:1rem;overflow:auto;height:100%">'
                . '<h2>' . rcube::Q($title) . '</h2>' . $this->notice . $body . '</div>';
        });
        $this->rc->output->set_pagetitle($title);
        $this->rc->output->send('plugin');
    }

    private function say($text, $kind = 'info')
    {
        $this->notice .= '<div class="boxinformation alert alert-' . $kind . '">' . $text . '</div>';
    }

    private function form($action, $inner)
    {
        return '<form method="post" autocomplete="off" action="' . rcube::Q($this->rc->url(['_task' => 'settings', '_action' => $action])) . '">'
            . '<input type="hidden" name="_token" value="' . $this->rc->get_request_token() . '">' . $inner . '</form>';
    }

    private static function input($name, $label, $type = 'password')
    {
        return '<p><label>' . rcube::Q($label) . '<br><input class="form-control" style="max-width:20rem" type="' . $type . '" name="' . $name . '" required></label></p>';
    }

    private static function button($do, $label, $kind = 'primary')
    {
        return '<button class="btn btn-' . $kind . '" name="_do" value="' . $do . '">' . rcube::Q($label) . '</button> ';
    }

    public function security_action()
    {
        $me = $this->me();
        if ($this->submitted()) {
            try {
                $this->security_change($me, self::post('_do'));
            } catch (InvalidArgumentException $e) {
                $this->say(rcube::Q($e->getMessage()), 'danger');
            }
        }

        $info = $this->store->info($me);
        $body = '';
        if (!empty($info['must_change'])) {
            $this->say('Choose your own password to start using your mail.', 'warning');
        }
        $body .= '<h4>Change password</h4>' . $this->form('plugin.imgboard-security',
            self::input('_current', 'Current password')
            . self::input('_new', 'New password (' . Accounts::MIN_PASSWORD . '+ characters)')
            . self::input('_again', 'New password again')
            . self::button('password', 'Change password'));

        $body .= '<hr><h4>Two-factor login</h4>';
        if (!empty($info['totp'])) {
            $body .= '<p>On. You need a code from your authenticator app to log in.</p>'
                . $this->form('plugin.imgboard-security', self::input('_current', 'Current password') . self::button('2fa-off', 'Turn off', 'danger'));
        } elseif (!empty($info['totp_pending'])) {
            $secret = $info['totp_pending'];
            $body .= '<p>1. In your authenticator app or password manager, add an account with this key (time-based):</p>'
                . '<p><code style="font-size:1.2rem">' . rcube::Q(implode(' ', str_split($secret, 4))) . '</code></p>'
                . '<p><a href="otpauth://totp/' . rawurlencode(Accounts::domain() . ':' . $me) . '?secret=' . $secret . '&amp;issuer=' . rawurlencode(Accounts::domain()) . '">Open in an authenticator app</a></p>'
                . '<p>2. Type the 6-digit code it shows:</p>'
                . $this->form('plugin.imgboard-security', self::input('_code', 'Code', 'text') . self::button('2fa-confirm', 'Turn on'));
        } else {
            $body .= '<p>Off. Turning it on means a stolen password is not enough to get in.</p>'
                . $this->form('plugin.imgboard-security', self::input('_current', 'Current password') . self::button('2fa-start', 'Set up two-factor login'));
        }
        $this->show('Security', $body);
    }

    private function security_change($me, $do)
    {
        if ($do === '2fa-confirm') {
            $this->store->confirmTwoFactor($me, self::post('_code'))
                ? $this->say('Two-factor login is on.', 'success')
                : $this->say('That code did not match. Try the next one.', 'danger');
        } elseif ($do === 'password' || $do === '2fa-off' || $do === '2fa-start') {
            if ($this->store->locked($me, self::ip())) {
                throw new InvalidArgumentException('Too many wrong passwords. Wait 15 minutes.');
            }
            if (!$this->store->verifyPassword($me, self::post('_current'))) {
                $this->store->failed($me, self::ip());
                throw new InvalidArgumentException('Current password is wrong.');
            }
            if ($do === '2fa-start') {
                $this->store->startTwoFactor($me);

                return;
            }
            if ($do === '2fa-off') {
                $this->store->disableTwoFactor($me);
                $this->say('Two-factor login is off.', 'warning');

                return;
            }
            $new = self::post('_new');
            if ($new !== self::post('_again')) {
                throw new InvalidArgumentException('The two new passwords differ.');
            }
            $this->store->setPassword($me, $new);
            // Keep this session able to reach the mail server.
            $_SESSION['password'] = $this->rc->encrypt($new);
            $this->say('Password changed.', 'success');
        }
    }

    public function users_action()
    {
        $me = $this->me();
        if (!$this->store->isAdmin($me)) {
            http_response_code(403);
            $this->show('Users', '<p>Only the admin can manage accounts.</p>');

            return;
        }
        // Whoever can manage accounts can read anyone's mail, so a password alone is not enough.
        if (empty($this->store->info($me)['totp'])) {
            $this->show('Users', '<p>Turn on <b>two-factor login</b> under Security first. Then you can manage accounts here.</p>');

            return;
        }
        if ($this->submitted()) {
            try {
                $this->users_change($me, self::post('_do'), Accounts::address(self::post('_user')));
            } catch (InvalidArgumentException $e) {
                $this->say(rcube::Q($e->getMessage()), 'danger');
            }
        }

        $rows = '';
        foreach ($this->store->all() as $email => $u) {
            $status = array_filter([
                $u['admin'] ? 'admin' : '',
                $u['blocked'] ? 'BLOCKED' : '',
                $u['locked'] ? 'LOCKED (wrong passwords)' : '',
                $u['twofactor'] ? '2FA on' : '2FA off',
                $u['must_change'] ? 'has not set a password yet' : '',
            ]);
            $buttons = $u['locked'] ? self::button('unlock', 'Unlock', 'secondary') : '';
            if (!$u['admin']) {
                $buttons .= self::button('reset', 'Reset password', 'secondary')
                    . ($u['blocked'] ? self::button('unblock', 'Unblock', 'secondary') : self::button('block', 'Block', 'secondary'))
                    . self::button('delete', 'Delete', 'danger')
                    . '<label><input type="checkbox" name="_sure" value="1"> confirm delete</label>';
            }
            $rows .= '<tr><td><b>' . rcube::Q($email) . '</b><br><small>' . rcube::Q(implode(', ', $status)) . '</small></td><td>'
                . $this->form('plugin.imgboard-users', '<input type="hidden" name="_user" value="' . rcube::Q($email) . '">' . $buttons)
                . '</td></tr>';
        }

        $body = '<h4>Add a user</h4>' . $this->form('plugin.imgboard-users',
            '<p><input class="form-control" style="display:inline-block;max-width:14rem" name="_user" required pattern="[a-z0-9][a-z0-9._\-]*" placeholder="name"> @' . rcube::Q(Accounts::domain()) . ' '
            . self::button('create', 'Create account') . '</p>')
            . '<h4>Accounts</h4><table class="table">' . $rows . '</table>';

        $log = '';
        foreach (array_slice($this->store->history(), 0, 30) as $entry) {
            $log .= '<li>' . rcube::Q(gmdate('Y-m-d H:i', $entry['t']) . ' UTC: ' . $entry['by'] . ' ' . $entry['what']) . '</li>';
        }
        $this->show('Users', $body . '<h4>Recent changes</h4><ul>' . $log . '</ul>');
    }

    private function users_change($me, $do, $user)
    {
        $once = fn ($password) => $this->say('One-time password for <b>' . rcube::Q($user) . '</b>: <code style="font-size:1.2rem">'
            . rcube::Q($password) . '</code><br>Give it to them privately. It is not shown again, and they must change it at first login.', 'success');
        switch ($do) {
            case 'create':
                $once($this->store->create($user, $me));
                break;
            case 'reset':
                if ($this->store->isAdmin($user)) {
                    throw new InvalidArgumentException('Change your own password under Security.');
                }
                $once($this->store->reset($user, $me));
                break;
            case 'block':
            case 'unblock':
                $this->store->setBlocked($user, $do === 'block', $me);
                break;
            case 'unlock':
                $this->store->unlock($user, $me);
                break;
            case 'delete':
                if (self::post('_sure') !== '1') {
                    throw new InvalidArgumentException('Tick "confirm delete" first.');
                }
                $this->store->delete($user, $me);
                $this->say('Account deleted. Its mail stays on the server, and creating the same address again brings it back.', 'warning');
                break;
        }
    }
}
