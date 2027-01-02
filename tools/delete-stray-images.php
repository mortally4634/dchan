#!/usr/bin/php
<?php
/*
 *  delete-stray-images.php - find files in src/ and thumb/ that belong to no post and to no post that waits
 *  for approval. Before 2.8.5 a refused upload left its files behind.
 *
 *  Lists them only, unless --delete is given. Files less than an hour old are skipped: their post may still
 *  be on its way.
 *
 *  docker compose exec -T -u www-data php php tools/delete-stray-images.php [--delete]
 */

require dirname(__FILE__) . '/inc/cli.php';

$delete = in_array('--delete', $argv, true);

imgboard_ppa_table();
$wanted = [];
$keep = function ($json) use (&$wanted) {
	foreach ((array)json_decode((string)$json, true) as $file) {
		foreach (['file', 'thumb'] as $key) $wanted[$key][basename((string)($file[$key] ?? ''))] = true;
	}
};
$held = query('SELECT `data` FROM ``imgboard_pending_posts``') or error(db_error());
while ($data = $held->fetchColumn()) $keep(json_encode(json_decode($data, true)['files'] ?? []));
// All boards together: a file name is unique enough, and a moved post may have been caught halfway.
foreach (listBoards(true) as $uri) {
	$posts = query(sprintf('SELECT `files` FROM ``posts_%s`` WHERE `files` IS NOT NULL', $uri)) or error(db_error());
	while ($files = $posts->fetchColumn()) $keep($files);
}

foreach (listBoards(true) as $uri) {
	openBoard($uri);
	$count = $size = 0;
	foreach (['file' => 'img', 'thumb' => 'thumb'] as $key => $dir) {
		foreach (glob($board['dir'] . $config['dir'][$dir] . '*') as $path) {
			if (!is_file($path) || isset($wanted[$key][basename($path)]) || filemtime($path) > time() - 3600) continue;
			$count++;
			$size += filesize($path);
			if (!$delete) echo "  $path\n";
			elseif (!file_shred($path)) exit("Could not delete $path\n");
		}
	}
	echo "/$uri/: " . ($delete ? 'deleted ' : 'found ') . "$count stray files (" . format_bytes($size) . ")\n";
}
if (!$delete) echo "Nothing was deleted. Add --delete to do that.\n";
