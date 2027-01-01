<?php

/*
 *  Options of a single thread, kept in the OP's <tinyboard thread opts> modifier.
 *    ids, flags, restricted, images, desktop   chosen by whoever starts the thread, if ?/boards allows it
 *    looped                                    set by staff
 *
 *  Boards are static files, so a thread that not everybody may read has none: its page is
 *  kept as thread/<id>.lock, which nginx refuses to serve, and thread.php hands it out.
 */

defined('TINYBOARD') or exit;

// What an OP can choose: name => [label, explanation].
function imgboard_thread_opt_choices(): array {
	global $config;
	$hours = (int)$config['restricted_hours'];
	return [
		'ids'        => ['Poster IDs', 'Everyone gets an ID and a colour in this thread'],
		'flags'      => ['Country flags', 'Shows the country each post comes from'],
		'restricted' => ['Restricted', "Banned visitors, and visitors first seen less than $hours hours ago, cannot read the thread"],
		'images'     => ['Images only', 'Every reply needs an image'],
		'desktop'    => ['Desktop only', 'Phones and tablets cannot read the thread'],
	];
}

function imgboard_thread_opts(?string $nomarkup): array {
	$opts = extract_modifiers((string)$nomarkup)['thread opts'] ?? '';
	return array_values(array_filter(explode(',', $opts)));
}

// The options that keep some visitors out. Staff boards are closed to visitors already.
function imgboard_thread_gate(array $opts, string $uri): array {
	return imgboard_is_staff_board($uri) ? [] : array_values(array_intersect($opts, ['restricted', 'desktop']));
}

function imgboard_thread_gate_file(int $id): string {
	global $board, $config;
	return $board['dir'] . $config['dir']['res'] . $id . '.lock';
}

function imgboard_thread_opt_set(string $uri, int $id, string $opt, bool $on): bool {
	$q = prepare(sprintf('SELECT `body_nomarkup` FROM ``posts_%s`` WHERE `id` = :id AND `thread` IS NULL', $uri));
	$q->bindValue(':id', $id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	$text = $q->fetchColumn();
	if ($text === false) return false;

	$opts = array_diff(imgboard_thread_opts($text), [$opt]);
	if ($on) $opts[] = $opt;
	$text = preg_replace('@\n?<tinyboard thread opts>[^<]*</tinyboard>@', '', (string)$text);
	if ($opts) $text .= "\n<tinyboard thread opts>" . implode(',', $opts) . '</tinyboard>';

	$q = prepare(sprintf('UPDATE ``posts_%s`` SET `body_nomarkup` = :text WHERE `id` = :id', $uri));
	$q->bindValue(':text', $text);
	$q->bindValue(':id', $id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	return true;
}

// Threads on a board that have any of these options.
function imgboard_threads_with_opt(string $uri, array $wanted): array {
	$q = query(sprintf("SELECT `id`, `body_nomarkup` FROM ``posts_%s`` WHERE `thread` IS NULL AND `body_nomarkup` LIKE '%%<tinyboard thread opts>%%'", $uri)) or error(db_error());
	$ids = [];
	foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $t) {
		if (array_intersect(imgboard_thread_opts($t['body_nomarkup']), $wanted)) $ids[] = (int)$t['id'];
	}
	return $ids;
}

// Condition for public lists of posts (homepage, recent posts, feeds, search): leaves out
// everything from threads that not everybody may read.
function imgboard_public_posts_sql(string $uri): string {
	$ids = imgboard_is_staff_board($uri) ? [] : imgboard_threads_with_opt($uri, ['restricted', 'desktop']);
	return $ids ? ' AND IFNULL(`thread`, `id`) NOT IN (' . implode(',', $ids) . ')' : '';
}

// For the public board pages, catalog, overboard and JSON: such a thread is listed without its
// replies, and a restricted one also without what its OP says and shows. $thread is a Thread,
// or a catalog row cast to an object.
function imgboard_cover_gated_thread(object $thread, string $uri): void {
	$gate = imgboard_thread_gate(imgboard_thread_opts($thread->body_nomarkup ?? ''), $uri);
	if (!$gate) return;

	if (!empty($thread->posts)) {
		$thread->omitted += count($thread->posts);
		foreach ($thread->posts as $p) $thread->omitted_images += (int)$p->num_files;
		$thread->posts = [];
	}
	if (!in_array('restricted', $gate, true)) return;

	$notice = 'This thread is restricted. Open it to read it.';
	$thread->files = null;
	$thread->num_files = 0;
	$thread->embed = null;
	$thread->body = '<em>' . $notice . '</em>';
	preg_match_all('@<tinyboard (?!escape )[\w\s]+>.*?</tinyboard>@us', (string)$thread->body_nomarkup, $m);
	$thread->body_nomarkup = $notice . "\n" . implode("\n", $m[0]);
}

function imgboard_is_mobile(): bool {
	if (($_SERVER['HTTP_SEC_CH_UA_MOBILE'] ?? '') === '?1') return true;
	return (bool)preg_match('/Mobi|Android|iPhone|iPad|iPod|Windows Phone|Opera Mini|Silk\//i', $_SERVER['HTTP_USER_AGENT'] ?? '');
}

// Has the site known this connection, or this browser, for that many hours?
function imgboard_visitor_known(int $hours): bool {
	if ($hours <= 0) return true;
	$key = imgboard_client_key();
	$cookie = (string)(imgboard_visitor_ids($_COOKIE)[0] ?? '');
	$cache_key = 'visitor_known_' . $hours . '_' . md5($key . '|' . $cookie);
	$cached = cache::get($cache_key);
	if ($cached === 'yes' || $cached === 'no') return $cached === 'yes';

	$before = time() - $hours * 3600;
	if (substr($key, -3) === '/64') {
		// LIKE narrows it down through the index; the range is what counts.
		list($from, $to) = imgboard_client_range();
		$ip_sql = '`ip` LIKE :ip AND INET6_ATON(`ip`) BETWEEN :from AND :to';
		$ip = [':ip' => rtrim(substr($key, 0, -3), ':') . ':%', ':from' => $from, ':to' => $to];
	} else {
		$ip_sql = '`ip` = :ip';
		$ip = [':ip' => $key];
	}

	imgboard_fp_log_table();
	$checks = [];
	foreach (['imgboard_fp_log' => 'time', 'imgboard_fp' => 'first_seen'] as $table => $column) {
		$checks[] = ["SELECT 1 FROM ``$table`` WHERE $ip_sql AND `$column` <= $before LIMIT 1", $ip];
		if ($cookie !== '') $checks[] = ["SELECT 1 FROM ``$table`` WHERE `cookie_id` = :c AND `$column` <= $before LIMIT 1", [':c' => $cookie]];
	}
	foreach (listBoards(true) as $uri)
		$checks[] = [sprintf("SELECT 1 FROM ``posts_%s`` WHERE $ip_sql AND `time` <= $before LIMIT 1", $uri), $ip];

	$known = false;
	foreach ($checks as list($sql, $values)) {
		$q = prepare($sql);
		foreach ($values as $name => $value) $q->bindValue($name, $value);
		$q->execute() or error(db_error($q));
		if ($known = (bool)$q->fetchColumn()) break;
	}
	cache::set($cache_key, $known ? 'yes' : 'no', $known ? 3600 : 60);
	return $known;
}

// Why this visitor may not read or answer a thread with these options; null when they may.
function imgboard_thread_refusal(array $opts, string $uri): ?string {
	global $config, $mod;
	$gate = imgboard_thread_gate($opts, $uri);
	if (!$gate || $mod) return null;

	if (in_array('desktop', $gate, true) && imgboard_is_mobile())
		return 'This thread is for desktop computers only. Phones and tablets cannot open it.';

	if (in_array('restricted', $gate, true)) {
		foreach (Bans::find($_SERVER['REMOTE_ADDR'], $uri, false, null, false) as $ban) {
			if (!$ban['expires'] || $ban['expires'] > time())
				return 'This thread is restricted. Banned visitors cannot read it.';
		}
		if (imgboard_visitor_ban($uri) !== null)
			return 'This thread is restricted. Banned visitors cannot read it.';
		$hours = (int)$config['restricted_hours'];
		if (!imgboard_visitor_known($hours))
			return "This thread is restricted. You can read it once the site has known you for $hours hours.";
	}
	return null;
}

/* ---- Posting options, typed in the email field -------------------------- */

// The options in it, in any order and case, and whatever else was typed.
function imgboard_post_options(string $email): array {
	$known = ['sage', 'supersage', 'noko', 'nonoko', 'anonymous', 'bump'];
	$used = $rest = [];
	foreach (preg_split('/\s+/', $email, -1, PREG_SPLIT_NO_EMPTY) as $word) {
		if (in_array(strtolower($word), $known, true)) $used[] = strtolower($word);
		else $rest[] = $word;
	}
	return [$used, implode(' ', $rest)];
}

// Moves a thread from the first page to the top of the second. Anywhere else, or too soon after the
// visitor's last one, it does nothing, so the post is an ordinary sage.
function imgboard_supersage(int $id): void {
	global $board, $config, $build_pages;
	$wait = (int)$config['supersage_cooldown'];
	$size = (int)$config['threads_per_page'];
	if ($wait <= 0) return;

	$q = query(sprintf('SELECT `id`, `sticky`, `bump` FROM ``posts_%s`` WHERE `thread` IS NULL ORDER BY `sticky` DESC, `bump` DESC LIMIT %d', $board['uri'], $size + 1)) or error(db_error());
	$threads = $q->fetchAll(PDO::FETCH_ASSOC);
	$next = $threads[$size] ?? null;
	if (!$next || $next['sticky']) return;
	$moving = array_filter(array_slice($threads, 0, $size), fn($t) => (int)$t['id'] === $id && !$t['sticky']);
	if (!$moving || imgboard_rate_hit('supersage', $wait) > 1) return;

	$q = prepare(sprintf('UPDATE ``posts_%s`` SET `bump` = :bump WHERE `id` = :id', $board['uri']));
	$q->bindValue(':bump', (int)$next['bump'] - 1, PDO::PARAM_INT);
	$q->bindValue(':id', $id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	if ($config['try_smarter']) $build_pages = array_merge([1, 2], (array)$build_pages);
}
