<?php
/*
 *  pass.php  --  the public side of the pass system (inc/mod/pass.php)
 *  ------------------------------------------------------------------
 *    pass.php            status page when logged in, otherwise the login form
 *    pass.php?apply      application form (username, password, reason, optional email)
 *    POST action=login|logout|apply
 *  Also where nginx sends anyone who opens a pass-only board without a pass.
 */
require_once 'inc/bootstrap.php';
require_once 'inc/mod/auth.php';

global $config;

if (!function_exists('imgboard_pass_current') || !($config['pass']['enabled'] ?? true)) {
	error('The pass system is turned off.');
}

$name    = imgboard_pass_name();
$view    = isset($_GET['apply']) ? 'apply' : 'login';
$message = null;
$error   = null;
$form    = ['username' => '', 'email' => '', 'reason' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$action = (string)($_POST['action'] ?? '');

	if ($action === 'logout') {
		if (hash_equals(imgboard_pass_form_token(), (string)($_POST['token'] ?? ''))) {
			imgboard_pass_logout();
		}
		header('Location: ' . $config['root'] . 'pass.php', true, 303);
		exit;
	}

	if ($action === 'login') {
		$error = imgboard_pass_login((string)($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''));
		if ($error === null) {
			// Back to the pass-only board they were bounced from, if any (same-site paths only).
			$next = (string)($_POST['next'] ?? '');
			$to = (preg_match('#^/[A-Za-z0-9_$\-./]*$#', $next) && strpos($next, '//') === false)
				? $next : $config['root'] . 'pass.php';
			header('Location: ' . $to, true, 303);
			exit;
		}
		$form['username'] = (string)($_POST['username'] ?? '');
	}

	if ($action === 'apply') {
		$view = 'apply';
		checkBan();
		$form = [
			'username' => (string)($_POST['username'] ?? ''),
			'email'    => (string)($_POST['email'] ?? ''),
			'reason'   => (string)($_POST['reason'] ?? ''),
		];
		$error = imgboard_pass_apply($form['username'], (string)($_POST['password'] ?? ''),
			(string)($_POST['password2'] ?? ''), $form['reason'], $form['email']);
		if ($error === null) {
			$view = 'applied';
		}
	}
}

$pass = imgboard_pass_current();
if ($pass && $view !== 'applied') {
	$view = 'status';
}

$boards = [];
if ($pass) {
	foreach (imgboard_pass_boards() as $uri) {
		if ($b = getBoardInfo($uri)) {
			$boards[] = $b;
		}
	}
}

// A request bounced here from a pass-only board (see docker/nginx/vichan.conf).
$next = isset($_GET['next']) && is_string($_GET['next']) ? $_GET['next'] : '';

echo Element('page.html', [
	'config'              => $config,
	'mod'                 => false,
	'hide_dashboard_link' => true,
	'show_banner'         => true,
	'title'               => utf8tohtml($name),
	'subtitle'            => '',
	'boardlist'           => createBoardlist(false),
	'body'                => Element('pass_page.html', [
		'config'      => $config,
		'view'        => $view,
		'pass_name'   => $name,
		'pass'        => $pass,
		'boards'      => $boards,
		'error'       => $error,
		'form'        => $form,
		'next'        => $next,
		'token'       => $pass ? imgboard_pass_form_token() : '',
		'perks'       => [
			'files'   => !empty($config['pass']['skip_file_approval']),
			'captcha' => !empty($config['pass']['skip_captcha']),
			'flood'   => ($config['pass']['flood_multiplier'] ?? 1) < 1,
			'ppa'     => !empty($config['pass']['skip_ppa']),
		],
	]),
]);
