<?php
/*
 *  passcheck.php  --  nginx auth_request target for pass-only boards
 *  -----------------------------------------------------------------
 *  nginx sends every request for a board whose directory holds a `.pass_only` marker
 *  through here first (docker/nginx/vichan.conf). Answers 204 for a staff session or an
 *  active pass login, 403 otherwise. Fails closed like staffcheck.php: the status starts
 *  at 403, so an early exit can never turn into an "allowed" 200.
 *  Not reachable from outside: nginx marks /_passcheck "internal".
 */
http_response_code(403);
require 'inc/bootstrap.php';
global $config, $mod;

if (function_exists('imgboard_pass_current') && imgboard_pass_current()) {
	http_response_code(204);
	exit;
}

$mod = false;
if (function_exists('imgboard_has_staff_cookie') && imgboard_has_staff_cookie()) {
	check_login(Vichan\build_context($config), false);
}
if ($mod) {
	http_response_code(204);
}
