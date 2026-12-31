<?php

/*
 *  Blocked fingerprints, and keeping the blocks of two sites the same.
 *
 *  A blocked fingerprint is a device hash or a cookie id that gets a bare 403 on every page except
 *  the mod panel, exactly like a blocked address. It is not a ban: nothing shows in the ban list.
 *  nginx looks for one empty flag file per entry (docker/nginx/vichan.conf), as boards are static.
 */

defined('TINYBOARD') or exit;

const IMGBOARD_FP_BLOCK_MAX = 5000;

function imgboard_fp_block_table(): void {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_fp_block`` (
		`fp_key` varchar(32) CHARACTER SET ascii NOT NULL,
		`note` varchar(200) NOT NULL DEFAULT '',
		`added_by` varchar(30) DEFAULT NULL,
		`time` int unsigned NOT NULL,
		PRIMARY KEY (`fp_key`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
}

// key => row, newest first.
function imgboard_fp_blocks(): array {
	imgboard_fp_block_table();
	$q = query('SELECT * FROM ``imgboard_fp_block`` ORDER BY `time` DESC, `fp_key`') or error(db_error());
	$out = [];
	foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) $out[$row['fp_key']] = $row;
	return $out;
}

// Is any of these keys blocked?
function imgboard_fp_blocked(array $keys): bool {
	$keys = array_values(array_unique(array_filter(array_map('strval', $keys), 'strlen')));
	if (!$keys) return false;
	imgboard_fp_block_table();
	$q = prepare('SELECT 1 FROM ``imgboard_fp_block`` WHERE `fp_key` IN (' . implode(', ', array_map(fn($i) => ":k$i", array_keys($keys))) . ') LIMIT 1');
	foreach ($keys as $i => $key) $q->bindValue(":k$i", $key);
	$q->execute() or error(db_error($q));
	return (bool)$q->fetchColumn();
}

// Every device hash and cookie id that staff have used. Blocking one would lock staff out.
function imgboard_fp_staff_keys(): array {
	$keys = [];
	foreach (['``imgboard_staff_fp``', '``imgboard_staff_devices``'] as $table) {
		try {
			$q = query("SELECT `stable_hash`, `cookie_id` FROM $table");
			foreach ($q ? $q->fetchAll(PDO::FETCH_ASSOC) : [] as $r) $keys[$r['stable_hash']] = $keys[$r['cookie_id']] = true;
		} catch (\Throwable $e) { /* table may not exist yet */ }
	}
	unset($keys['']);
	return $keys;
}

// Block keys. Returns how many were added; $refused counts the ones that belong to staff.
function imgboard_fp_block_add(array $keys, string $note, ?string $by, ?int &$refused = null): int {
	$refused = $added = 0;
	$staff = imgboard_fp_staff_keys();
	$known = imgboard_fp_blocks();
	$note = mb_substr(trim(preg_replace('/\s+/u', ' ', mb_scrub($note, 'UTF-8'))), 0, 200);
	$q = null;
	foreach (array_unique(array_map('strval', $keys)) as $key) {
		if (!preg_match('/\A[a-f0-9]{8,32}\z/', $key) || isset($known[$key])) continue;
		if (isset($staff[$key])) { $refused++; continue; }
		if (count($known) + $added >= IMGBOARD_FP_BLOCK_MAX) error('The list of blocked fingerprints is full. Remove old entries on the Blocks page first.');
		$q = $q ?? prepare('INSERT IGNORE INTO ``imgboard_fp_block`` (`fp_key`, `note`, `added_by`, `time`) VALUES (:k, :n, :b, :t)');
		$q->bindValue(':k', $key);
		$q->bindValue(':n', $note);
		$q->bindValue(':b', $by === null ? null : mb_substr($by, 0, 30));
		$q->bindValue(':t', time(), PDO::PARAM_INT);
		$q->execute() or error(db_error($q));
		$added++;
	}
	if ($added) imgboard_fp_block_flags();
	return $added;
}

function imgboard_fp_block_remove(array $keys): int {
	imgboard_fp_block_table();
	$n = 0;
	$q = prepare('DELETE FROM ``imgboard_fp_block`` WHERE `fp_key` = :k');
	foreach (array_unique(array_map('strval', $keys)) as $key) {
		$q->bindValue(':k', $key);
		$q->execute() or error(db_error($q));
		$n += $q->rowCount();
	}
	if ($n) imgboard_fp_block_flags();
	return $n;
}

// What staff typed or copied, as a key on record: a key, a cloak, or the SHA-256 (or its first 16
// characters) that posts and lists show. '' if nobody with it has ever been seen.
function imgboard_fp_find_key(string $typed): string {
	global $config;
	$typed = strtolower(trim($typed));
	if (!preg_match('/\A[a-f0-9]{8,64}\z/', $typed)) return '';
	$typed = imgboard_fp_uncloak($typed);
	$columns = ['stable_hash', 'cookie_id'];
	foreach ($columns as $column) {
		$q = prepare("SELECT `$column` FROM ``imgboard_fp`` WHERE `$column` = :k LIMIT 1");
		$q->bindValue(':k', $typed);
		$q->execute() or error(db_error($q));
		if (($key = (string)$q->fetchColumn()) !== '') return $key;
	}
	if (strlen($typed) !== 16 && strlen($typed) !== 64) return '';
	foreach ($columns as $column) {
		$q = prepare("SELECT `$column` FROM ``imgboard_fp`` WHERE `$column` <> '' AND SHA2(CONCAT(:salt, `$column`), 256) LIKE :k LIMIT 1");
		$q->bindValue(':salt', ($config['cookies']['salt'] ?? '') . '|fp|');
		$q->bindValue(':k', $typed . '%');
		$q->execute() or error(db_error($q));
		if (($key = (string)$q->fetchColumn()) !== '') return $key;
	}
	return '';
}

// Do many different visitors have this device hash? Identical phones and privacy browsers share one,
// so blocking it would close the site to people who did nothing.
function imgboard_fp_is_shared(string $device): bool {
	$q = prepare("SELECT COUNT(DISTINCT `cookie_id`), COUNT(DISTINCT `ip`) FROM ``imgboard_fp`` WHERE `stable_hash` = :h AND `cookie_id` <> ''");
	$q->bindValue(':h', $device);
	$q->execute() or error(db_error($q));
	return min($q->fetch(PDO::FETCH_NUM)) > 5;
}

// Make a folder of flag files match a list of names.
function imgboard_flag_files(string $dir, array $names): void {
	if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
		error_log("blocks not applied: cannot make $dir");
		return;
	}
	$want = array_fill_keys(array_map('strval', $names), true);
	foreach (glob($dir . '/*') ?: [] as $file) {
		if (is_file($file) && !isset($want[basename($file)])) @unlink($file);
	}
	foreach (array_keys($want) as $name) {
		if (!file_exists("$dir/$name") && !@touch("$dir/$name")) error_log("block not applied: cannot write $dir/$name");
	}
}

function imgboard_fp_block_flags(): void {
	imgboard_flag_files(imgboard_ipblock_flag_dir() . '/fp', array_keys(imgboard_fp_blocks()));
}

// The start of a network as nginx compares it: 1.2.3 for a /24, 2001:db8:1 for a /48 and
// 2001:db8:1:2 for a /64. Null for other sizes: PHP alone enforces those.
function imgboard_net_flag(string $cidr): ?string {
	list($net, $bits) = array_pad(explode('/', $cidr, 2), 2, '');
	$bin = @inet_pton($net);
	if ($bin === false) return null;
	if (strlen($bin) === 4) return $bits === '24' ? implode('.', array_slice(unpack('C4', $bin), 0, 3)) : null;
	$groups = ['48' => 3, '64' => 4][$bits] ?? 0;
	return $groups ? implode(':', array_map('dechex', array_slice(array_values(unpack('n8', $bin)), 0, $groups))) : null;
}

// Called on every request, like imgboard_enforce_ip_block(). The mod panel stays open, and fp.php
// answers for itself: it also knows a blocked device that has deleted its cookies.
function imgboard_enforce_fp_block(): void {
	static $done = false;
	if ($done || PHP_SAPI === 'cli') return;
	$done = true;
	if (in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), ['mod.php', 'fp.php'], true)) return;
	try {
		if (!imgboard_fp_blocked(imgboard_visitor_ids($_COOKIE))) return;
	} catch (\Throwable $e) {
		error_log('blocked fingerprint check failed: ' . $e->getMessage());
		return;
	}
	http_response_code(403);
	header('Content-Type: text/plain; charset=utf-8');
	exit('403 Forbidden');
}

/* ---- ?/fp-block --------------------------------------------------------- */

function mod_fp_block(\Vichan\Context $ctx) {
	global $config, $mod;
	if (!hasPermission($config['mod']['edit_ipblock'], '*')) error($config['error']['noaccess']);
	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		if (isset($_POST['add'])) {
			$typed = is_string($_POST['fingerprint'] ?? null) ? $_POST['fingerprint'] : '';
			$key = imgboard_fp_find_key(preg_replace('~^.*\?/fp/|&.*$~', '', trim($typed)));
			if ($key === '') error('Nobody with that fingerprint has been seen here. Copy it from a post, an IP page or a fingerprint page.');
			$added = imgboard_fp_block_add([$key], is_string($_POST['note'] ?? null) ? $_POST['note'] : '', $mod['username'], $refused);
			if ($refused) error('That fingerprint belongs to a staff member, so it was not blocked.');
			if ($added) modLog('Blocked fingerprint ' . imgboard_fp_log_link($key) . ' from every page');
		} elseif (isset($_POST['remove'])) {
			$keys = array_filter((array)($_POST['fp'] ?? []), 'is_string');
			$n = imgboard_fp_block_remove(array_map('imgboard_fp_uncloak', $keys));
			if ($n) modLog("Unblocked $n fingerprint" . ($n === 1 ? '' : 's'));
		}
	}
	header('Location: ?/Blocks#fp-block', true, $config['redirect_http']);
}

/* ---- The same blocks on two sites (tools/blocks-sync.php) ---------------- */

// What a line of the address list says, without its note.
function imgboard_ip_line_key(string $line): string {
	return strtolower(trim(explode('#', $line, 2)[0]));
}

// Every block, by kind: key => what is stored. "synced" is what the last sync left here.
function imgboard_blocks_export(): array {
	$out = ['ips' => [], 'fps' => [], 'words' => [], 'links' => [], 'hashes' => []];
	foreach (preg_split('/[\r\n]+/', imgboard_setting_get('ip_blocklist', '')) as $line) {
		$key = imgboard_ip_line_key($line);
		if ($key !== '') $out['ips'][$key] = trim($line);
	}
	foreach (imgboard_fp_blocks() as $key => $row) $out['fps'][$key] = $row['note'];
	foreach (['words', 'links'] as $type) {
		foreach (imgboard_blocklist_active($type) as $value) $out[$type][mb_strtolower($value)] = $value;
	}
	foreach (imgboard_filehash_all() as $row) $out['hashes'][$row['hash']] = $row['hash'];
	$out['synced'] = json_decode(imgboard_setting_get('blocks_synced', '{}'), true) ?: [];
	return $out;
}

// What a site has to add and remove. Both sites end up with everything either has, except what was
// the same on both after the last sync and has since been removed from one of them.
function imgboard_blocks_plan(array $ours, array $theirs): array {
	$plan = [];
	foreach (['ips', 'fps', 'words', 'links', 'hashes'] as $kind) {
		$a = $ours[$kind] ?? [];
		$b = $theirs[$kind] ?? [];
		$before = array_intersect(array_map('strval', $ours['synced'][$kind] ?? []), array_map('strval', $theirs['synced'][$kind] ?? []));
		$gone = array_flip(array_filter($before, fn($key) => !isset($a[$key]) || !isset($b[$key])));
		$plan[$kind] = ['add' => array_diff_key($b, $a, $gone), 'remove' => array_intersect_key($a, $gone)];
	}
	return $plan;
}

// Apply a plan here. Returns lines that say what happened.
function imgboard_blocks_apply(array $plan): array {
	$said = [];
	$ips = $plan['ips'];
	$refused = [];
	foreach ($ips['add'] as $key => $line) {
		$net = explode('/', (string)$key)[0];
		$no = @inet_pton($net) === false ? 'not an address' : imgboard_banish_refusal($net, (string)$key);
		if ($no !== '') { $refused[] = "$key ($no)"; unset($ips['add'][$key]); }
	}
	if ($ips['add'] || $ips['remove']) {
		$lines = array_filter(preg_split('/[\r\n]+/', imgboard_setting_get('ip_blocklist', '')), fn($line) => !isset($ips['remove'][imgboard_ip_line_key($line)]));
		$lines = array_merge($lines, array_values($ips['add']));
		if (count($lines) > 5000) error('The IP blocklist would be over 5000 lines. Remove old entries first.');
		imgboard_ipblock_save(implode("\n", $lines));
	}
	$staff = $fps = $left = 0;
	foreach ($plan['fps']['add'] as $key => $note) {
		$fps += imgboard_fp_block_add([$key], (string)$note, 'sync', $left);
		$staff += $left;
	}
	imgboard_fp_block_remove(array_keys($plan['fps']['remove']));
	foreach (['words', 'links'] as $type) {
		$q = prepare('DELETE FROM ``' . imgboard_blocklist_table($type) . "`` WHERE `value` = :v AND `status` = 'active'");
		foreach ($plan[$type]['remove'] as $value) {
			$q->bindValue(':v', $value);
			$q->execute() or error(db_error($q));
		}
		foreach ($plan[$type]['add'] as $value) imgboard_blocklist_add($type, (string)$value, 'sync');
		cache_delete_blocklist($type);
	}
	$hashes = $plan['hashes'];
	if ($hashes['add'] || $hashes['remove']) {
		$now = array_column(imgboard_filehash_all(), 'hash');
		imgboard_filehash_set(array_merge(array_diff($now, array_map('strval', array_keys($hashes['remove']))), array_keys($hashes['add'])), 'sync');
	}
	$done = ['ips' => count($ips['add']), 'fps' => $fps];
	foreach (['ips' => 'addresses', 'fps' => 'fingerprints', 'words' => 'words', 'links' => 'links', 'hashes' => 'file hashes'] as $kind => $name) {
		$said[] = sprintf('%-13s %d added, %d removed', $name, $done[$kind] ?? count($plan[$kind]['add']), count($plan[$kind]['remove']));
	}
	foreach ($refused as $r) $said[] = "left out: $r";
	if ($staff) $said[] = "left out: $staff fingerprint(s) used by staff here";

	$now = imgboard_blocks_export();
	unset($now['synced']);
	imgboard_setting_set('blocks_synced', json_encode(array_map(fn($list) => array_map('strval', array_keys($list)), $now)));
	return $said;
}
