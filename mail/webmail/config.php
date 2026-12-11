<?php
$domain = getenv('MAIL_DOMAIN');
$config['product_name'] = $domain . ' mail';
$config['support_url'] = '';
$config['enable_installer'] = false;

// The mail server is fixed; people cannot point the webmail anywhere else.
$config['imap_host'] = "ssl://mail.$domain:993";
$config['smtp_host'] = "ssl://mail.$domain:465";
$config['smtp_user'] = '%u';
$config['smtp_pass'] = '%p';
$tls = ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'cafile' => '/etc/mail-ca.crt']];
$config['imap_conn_options'] = $tls;
$config['smtp_conn_options'] = $tls;
$config['username_domain'] = $domain;
$config['username_domain_forced'] = true;

// One identity per person, and its address cannot be edited.
$config['identities_level'] = 3;

// Only reachable over HTTPS through the Cloudflare tunnel.
$config['use_https'] = true;
$config['session_lifetime'] = 60;
$config['session_samesite'] = 'Strict';
$config['x_frame_options'] = 'deny';
$config['login_rate_limit'] = 10;
$config['log_logins'] = true;
$config['log_driver'] = 'stdout';
$config['plugins'] = ['imgboard_admin', 'archive', 'zipdownload'];
