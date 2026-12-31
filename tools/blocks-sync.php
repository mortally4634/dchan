<?php
/*
 *  blocks-sync.php - give two sites the same blocks: addresses, fingerprints, words, links, file hashes.
 *
 *    php tools/blocks-sync.php export            print this site's blocks as JSON
 *    php tools/blocks-sync.php merge < other     take over the other site's blocks (its export)
 *    php tools/blocks-sync.php plan < other      only say what merge would do
 *
 *  Run it from the web root as the web user, e.g.:
 *     docker compose exec -T -u www-data -w /var/www php php tools/blocks-sync.php export
 *
 *  Export both sites first, then merge each one with the other's export. A block that was on both
 *  sites after the last sync and has been removed from one of them is removed from the other too.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require 'inc/bootstrap.php';
require_once 'inc/mod/auth.php';

$do = $argv[1] ?? '';
if ($do === 'export') {
	echo json_encode(imgboard_blocks_export(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
	exit;
}
if ($do !== 'merge' && $do !== 'plan') exit("Use: export, plan or merge.\n");

$other = json_decode((string)stream_get_contents(STDIN), true);
if (!is_array($other) || !isset($other['ips'], $other['fps'], $other['words'], $other['links'], $other['hashes'])) {
	fwrite(STDERR, "That is not an export of blocks. Nothing was changed.\n");
	exit(1);
}
$plan = imgboard_blocks_plan(imgboard_blocks_export(), $other);
if ($do === 'plan') {
	foreach ($plan as $kind => $p) {
		foreach ($p as $what => $list) echo "$kind: $what ", count($list), $list ? ' - ' . implode(', ', array_slice(array_keys($list), 0, 20)) : '', "\n";
	}
	exit;
}
echo implode("\n", imgboard_blocks_apply($plan)), "\n";
