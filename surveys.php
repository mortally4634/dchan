<?php
/*
 *  surveys.php  --  surveys and community polls, for everyone (inc/mod/surveys.php)
 *    GET   every open survey, then the finished ones whose results are public
 *    POST  id, answer[]
 */
require_once 'inc/bootstrap.php';
require_once 'inc/mod/auth.php';

global $config;

$error = null;
$failed = 0;
$sent = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
	if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site'
		|| ($origin !== '' && $origin !== 'null' && parse_url($origin, PHP_URL_HOST) !== parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST))) {
		error('Please answer on the surveys page itself.');
	}
	checkBan();
	$failed = (int)($_POST['id'] ?? 0);
	$sent = is_array($_POST['answer'] ?? null) ? $_POST['answer'] : [];
	$error = imgboard_survey_answer($failed, $sent);
	if ($error === null) {
		header('Location: ' . $config['root'] . 'surveys.php?thanks=' . $failed . '#s' . $failed, true, 303);
		exit;
	}
}

$answered = imgboard_survey_answered();
$open = $finished = [];
foreach (imgboard_surveys() as $id => $s) {
	if (!$s['running'] && !$s['public']) continue;
	$s['answered'] = isset($answered[$id]);
	// While one is open, the results show only after answering, so they do not sway anyone.
	$s['results'] = $s['public'] && ($s['answered'] || !$s['running']) ? imgboard_survey_results($s, false) : null;
	$s['sent'] = $id === $failed ? $sent : [];
	if ($s['running']) $open[] = $s; else $finished[] = $s;
}

header('Cache-Control: private, no-store');
echo Element('page.html', [
	'config'              => $config,
	'mod'                 => false,
	'hide_dashboard_link' => true,
	'show_banner'         => true,
	'title'               => 'Surveys',
	'subtitle'            => '',
	'boardlist'           => createBoardlist(false),
	'body'                => Element('surveys_page.html', [
		'config' => $config, 'open' => $open, 'finished' => array_slice($finished, 0, 20),
		'error' => $error, 'failed' => $failed, 'thanks' => (int)($_GET['thanks'] ?? 0),
	]),
]);
