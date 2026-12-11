<?php
// Rescue commands, run on the server through ./users.sh
require '/usr/src/roundcubemail/plugins/imgboard_admin/lib/Totp.php';
require '/usr/src/roundcubemail/plugins/imgboard_admin/lib/Accounts.php';

$store = new Accounts('/var/lib/accounts', getenv('ADMIN_ADDRESS'), getenv('WEBMAIL_IP'));
$command = $argv[1] ?? 'list';
$user = isset($argv[2]) ? Accounts::address($argv[2]) : getenv('ADMIN_ADDRESS');

try {
    switch ($command) {
        case 'list':
            foreach ($store->all() as $email => $u) {
                echo $email, ' ', json_encode($u), "\n";
            }
            break;
        case 'add':
            echo "One-time password for $user: ", $store->create($user, 'server'), "\n";
            break;
        case 'reset':
            echo "One-time password for $user: ", $store->reset($user, 'server'), "\n";
            break;
        case 'unlock':
            $store->unlock($user, 'server');
            echo "Unlocked $user\n";
            break;
        default:
            fwrite(STDERR, "usage: list | add NAME | reset NAME | unlock NAME\n");
            exit(1);
    }
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
