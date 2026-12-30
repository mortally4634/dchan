<?php
/*
 *  Rewrites stored device reports in the compressed form (2.5.9) and gives the freed space back.
 *  Reports from before encryption was added are encrypted on the way.
 *  Safe to run again: finished rows are skipped. Usage: php tools/compact-fingerprints.php
 */
if (PHP_SAPI !== 'cli') exit;
require 'inc/bootstrap.php';
require_once 'inc/mod/auth.php';

foreach (['imgboard_fp_log' => ['headers', 'payload'], 'imgboard_fp' => ['components']] as $table => $columns) {
	$done = 0; $bad = 0; $last = 0;
	while (true) {
		$q = query("SELECT `id`, `" . implode('`, `', $columns) . "` FROM ``$table`` WHERE `id` > $last ORDER BY `id` LIMIT 50") or exit(db_error() . "\n");
		$rows = $q->fetchAll(PDO::FETCH_ASSOC);
		if (!$rows) break;
		foreach ($rows as $row) {
			$last = (int)$row['id'];
			foreach ($columns as $c) {
				$raw = strncmp((string)$row[$c], '{"', 2) === 0;
				if (!$raw && strncmp((string)$row[$c], 'FPE1:', 5) !== 0) continue;
				$plain = imgboard_fp_decrypt($row[$c]);
				$new = $plain === '' ? '' : imgboard_fp_encrypt($plain);
				if ($new === '' || imgboard_fp_decrypt($new) !== $plain) { $bad++; continue; } // leave it as it is
				if ($raw ? $new === $plain : strlen($new) >= strlen($row[$c])) continue;
				$u = prepare("UPDATE ``$table`` SET `$c` = :v WHERE `id` = :id AND `$c` = :old");
				$u->bindValue(':v', $new);
				$u->bindValue(':old', $row[$c]);
				$u->bindValue(':id', $last, PDO::PARAM_INT);
				$u->execute() or exit(db_error($u) . "\n");
				$done++;
			}
		}
	}
	query("OPTIMIZE TABLE ``$table``") or exit(db_error() . "\n");
	echo "$table: $done compressed, $bad left alone\n";
}
