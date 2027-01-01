<?php
/*
 *  thread.php  --  a thread that not everybody may read (inc/thread-opts.php)
 *  nginx sends /<board>/thread/<id>.html here when there is a <id>.lock for it.
 */
require_once 'inc/bootstrap.php';

global $config, $board, $mod;

header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');

$path = rawurldecode((string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
if (!preg_match('@^/([^/]+)/' . preg_quote($config['dir']['res'], '@') . '(\d{1,10})[^/]*\.html$@D', $path, $m) || !openBoard($m[1])) {
	http_response_code(404);
	exit(file_get_contents('404.html'));
}
$id = (int)$m[2];

$mod = false;
check_login(Vichan\build_context($config), false);

$q = prepare(sprintf('SELECT `body_nomarkup` FROM ``posts_%s`` WHERE `id` = :id AND `thread` IS NULL', $board['uri']));
$q->bindValue(':id', $id, PDO::PARAM_INT);
$q->execute() or error(db_error($q));
$text = $q->fetchColumn();
$file = imgboard_thread_gate_file($id);
if ($text === false || !is_file($file)) {
	http_response_code(404);
	exit(file_get_contents('404.html'));
}

$refusal = imgboard_thread_refusal(imgboard_thread_opts($text), $board['uri']);
if ($refusal === null) {
	header('Content-Type: text/html; charset=utf-8');
	readfile($file);
	exit;
}

http_response_code(403);
echo Element('page.html', [
	'config'              => $config,
	'mod'                 => false,
	'hide_dashboard_link' => true,
	'title'               => 'You cannot open this thread',
	'subtitle'            => '',
	'boardlist'           => createBoardlist(false),
	'body'                => '<p style="text-align:center">' . $refusal . '</p>'
		. '<p style="text-align:center"><a href="' . $config['root'] . $board['dir'] . $config['file_index'] . '">Back to /' . $board['uri'] . '/</a></p>',
]);
