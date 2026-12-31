<?php
/*
 *  survey.php  --  one survey or poll, for whoever has its link (inc/mod/surveys.php)
 *    GET   s=<link code>
 *    POST  s, answer[]
 */
require_once 'inc/bootstrap.php';
require_once 'inc/mod/auth.php';

global $config;

$code = $_POST['s'] ?? $_GET['s'] ?? '';
$survey = imgboard_survey_by_code($code);
if (!$survey) {
	error('There is no survey at this link. It may have been deleted, or part of the link is missing.');
}

$error = null;
$sent = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
	if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site'
		|| ($origin !== '' && $origin !== 'null' && parse_url($origin, PHP_URL_HOST) !== parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST))) {
		error('Please answer on the survey page itself.');
	}
	checkBan();
	$sent = is_array($_POST['answer'] ?? null) ? $_POST['answer'] : [];
	$error = imgboard_survey_answer($survey['id'], $sent);
	if ($error === null) {
		header('Location: ' . $config['root'] . 'survey.php?s=' . $code . '&thanks=1', true, 303);
		exit;
	}
}

header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
echo Element('page.html', [
	'config'              => $config,
	'mod'                 => false,
	'hide_dashboard_link' => true,
	'show_banner'         => true,
	'title'               => utf8tohtml($survey['title']),
	'subtitle'            => '',
	'boardlist'           => createBoardlist(false),
	'body'                => Element('survey_page.html', [
		'config' => $config, 's' => $survey, 'code' => $code, 'sent' => $sent, 'error' => $error,
		'answered' => isset(imgboard_survey_answered()[$survey['id']]), 'thanks' => isset($_GET['thanks']),
	]),
]);
