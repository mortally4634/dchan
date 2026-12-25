<?php
// We are using a custom path here to connect to the database.
// Why? Performance reasons.

$root = dirname(__DIR__, 2);
chdir($root);

require_once $root . '/inc/bootstrap.php';
require_once $root . '/inc/database.php';

if (!isset($pdo)) {
    $pdo = null;
}

sql_open();


// Captcha expiration:
$expires_in = 120; // 120 seconds

// Captcha dimensions:
$width = 250;
$height = 80;

// Captcha length:
$length = 6;
