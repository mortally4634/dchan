<?php
// We are using a custom path here to connect to the database.
// Why? Performance reasons.

global $pdo;

if (!isset($pdo) || !$pdo instanceof PDO) {
    sql_open();
}


// Captcha expiration:
$expires_in = 120; // 120 seconds

// Captcha dimensions:
$width = 250;
$height = 80;

// Captcha length:
$length = 6;
