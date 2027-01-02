<?php
/*
 *  Copyright (c) 2010-2013 Tinyboard Development Group
 */
use Vichan\Context;
use Vichan\Functions\Format;
use Vichan\Functions\Net;
use Vichan\Data\Driver\CacheDriver;

defined('TINYBOARD') or exit;


function _link_or_copy(string $target, string $link): bool {
	if (!link($target, $link)) {
		error_log("Failed to link() $target to $link. Falling back to copy()");
		return copy($target, $link);
	}
	return true;
}

// Carry a post's files to another board, as they are. Placeholders ("spoiler", "deleted") are no files.
function _move_post_files(array $files, string $from_board, string $to_board, callable $carry): void {
	global $config;
	if ($from_board === $to_board) return;
	foreach ($files as $file) {
		foreach ([ 'file' => 'img', 'thumb' => 'thumb' ] as $key => $dir) {
			if (empty($file[$key])) continue;
			$from = sprintf($config['board_path'], $from_board) . $config['dir'][$dir] . $file[$key];
			if (is_file($from)) $carry($from, sprintf($config['board_path'], $to_board) . $config['dir'][$dir] . $file[$key]);
		}
	}
}

// What post() resets on a moved post: a file or link still waiting for approval keeps waiting,
// and a thread keeps its place in the index.
function _restore_moved_post(string $board_uri, $new_id, array $old, ?int $bump): void {
	$query = prepare(sprintf('UPDATE ``posts_%s`` SET `approved` = :approved, `approved_link` = :link, `bump` = IFNULL(:bump, `bump`) WHERE `id` = :id', $board_uri));
	$query->bindValue(':approved', (int)$old['approved'], PDO::PARAM_INT);
	$query->bindValue(':link', (int)$old['approved_link'], PDO::PARAM_INT);
	$query->bindValue(':bump', $bump, $bump === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
	$query->bindValue(':id', $new_id, PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
}

function mod_page($title, $template, $args, $mod, $subtitle = false) {
	global $config;

	$options = [
		'config' => $config,
		'mod' => $mod,
		'hide_dashboard_link' => $template == $config['file_mod_dashboard'],
		'title' => $title,
		'subtitle' => $subtitle,
		'boardlist' => createBoardlist($mod),
		'body' => Element(
			$template,
			array_merge(
				[ 'config' => $config, 'mod' => $mod ],
				$args
			)
		)
	];

	if ($mod) {
		$options['pm'] = create_pm_header();
	}

	echo Element($config['file_page_template'], $options);
}

// Proof that a browser has logged in as this account before.
function imgboard_known_device(string $username): string {
	global $config;
	return hash_hmac('sha256', 'known-device|' . strtolower($username), $config['cookies']['salt']);
}

function mod_login(Context $ctx, $redirect = false) {
	global $mod;
	$config = $ctx->get('config');

	$args = [];

	$secure_login_mode = $config['cookies']['secure_login_only'];
	if ($secure_login_mode !== 0 && !Net\is_connection_secure($secure_login_mode === 1)) {
		$args['error'] = $config['error']['insecure'];
	} elseif (isset($_POST['login'])) {
		$username = $_POST['username'] ?? null;
		$password = $_POST['password'] ?? null;
		$login_keys = [];
		$allowed = true;
		if (!is_string($username) || !is_string($password) || $username === '' || $password === '') {
			$args['error'] = $config['error']['invalid'];
		} elseif (strlen($password) > 128 || strlen($username) > 128) {
			$args['error'] = $config['error']['infotoolong'];
		} else {
			// Brute-force throttle: count this attempt BEFORE checking the password.
			$known = is_string($_COOKIE['imgboard_known'] ?? null)
				&& (hash_equals(imgboard_known_device($username), $_COOKIE['imgboard_known'])
					|| (($former = imgboard_former_name($username)) !== '' && hash_equals(imgboard_known_device($former), $_COOKIE['imgboard_known'])));
			$login_keys = imgboard_login_keys((string)($_SERVER['REMOTE_ADDR'] ?? ''), $username, $known);
			foreach ($login_keys as $key => $max) {
				// stop at the first refusal, so a locked address cannot go on to lock the username
				if (!imgboard_login_attempt($key, $max)) { $allowed = false; break; }
			}
		}

		if (isset($args['error'])) {
			// rejected above
		} elseif (!$allowed) {
			$args['error'] = 'Too many failed login attempts. Try again in ' . ceil(IMGBOARD_LOGIN_LOCKOUT / 60) . ' minutes.';
		} elseif (!login($username, $password)) {
			if ($config['syslog'])
				_syslog(LOG_WARNING, 'Unauthorized login attempt!');

			$args['error'] = $config['error']['invalid'];
		} elseif (!imgboard_twostep_check((int)$mod['id'], $_POST['code'] ?? '')) {
			modLog('Right password but wrong login code');
			$mod = false;
			$args['error'] = _('The login code is missing or wrong. Use the newest code from your app, or a backup code.');
		} else {
			foreach ($login_keys as $key => $max) imgboard_login_clear($key);
			modLog('Logged in');

			// Login successful
			// Set cookies
			setCookies();
			setcookie('imgboard_known', imgboard_known_device($_POST['username']), [
				'expires'  => time() + 60 * 60 * 24 * 365,
				'path'     => '/',
				'secure'   => imgboard_https(),
				'httponly' => true,
				'samesite' => 'Strict',
			]);

			if ($redirect)
				header('Location: ?' . $redirect, true, $config['redirect_http']);
			else
				header('Location: ?/' . imgboard_mod_ext('dashboard'), true, $config['redirect_http']);
		}
	}

	if (is_string($_POST['username'] ?? null))
		$args['username'] = $_POST['username'];

	mod_page(_('Login'), $config['file_mod_login'], $args, $mod);
}

function mod_confirm(Context $ctx, $request) {
	global $mod;
	$config = $ctx->get('config');
	mod_page(
		_('Confirm action'),
		$config['file_mod_confim'],
		[
			'request' => $request,
			'token' => make_secure_link_token($request)
		],
		$mod
	);
}

function mod_logout(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');
	// Server-side: copies of this account's cookies stop working too.
	imgboard_setting_set('logout_' . $mod['id'], (string)time());
	destroyCookies();

	header('Location: ?/' . imgboard_mod_ext('dashboard'), true, $config['redirect_http']);
}

function mod_dashboard(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');

	$args = [];

	$args['boards'] = listBoards();

	if (hasPermission($config['mod']['noticeboard'])) {
		if (!$args['noticeboard'] = $ctx->get(CacheDriver::class)->get('noticeboard_preview')) {
			$query = prepare("SELECT ``noticeboard``.*, `username` FROM ``noticeboard`` LEFT JOIN ``mods`` ON ``mods``.`id` = `mod` ORDER BY `id` DESC LIMIT :limit");
			$query->bindValue(':limit', $config['mod']['noticeboard_dashboard'], PDO::PARAM_INT);
			$query->execute() or error(db_error($query));
			$args['noticeboard'] = $query->fetchAll(PDO::FETCH_ASSOC);

			$ctx->get(CacheDriver::class)->set('noticeboard_preview', $args['noticeboard']);
		}
	}

	// Visitors on record, shown next to "User fingerprint data" (same count as that page's
	// "Download all (N)"). Only computed for staff who can open that page.
	if (hasPermission($config['mod']['fp_data'])) {
		try {
			$not_staff = function_exists('imgboard_staff_fp_where') ? imgboard_staff_fp_where() : '1';
			$args['fp_count'] = (int)query("SELECT COUNT(DISTINCT `stable_hash`) FROM ``imgboard_fp`` WHERE $not_staff")->fetchColumn();
		} catch (Exception $e) {
			$args['fp_count'] = null; // table not created yet: show no number
		}
	}

	$unread = $ctx->get(CacheDriver::class)->get('pm_unreadcount_' . $mod['id']);
	if ($unread === null || $unread === false) {
		$query = prepare('SELECT COUNT(*) FROM ``pms`` WHERE `to` = :id AND `unread` = 1');
		$query->bindValue(':id', $mod['id']);
		$query->execute() or error(db_error($query));
		$unread = $query->fetchColumn();

		$ctx->get(CacheDriver::class)->set('pm_unreadcount_' . $mod['id'], $unread);
	}
	$args['unread_pms'] = $unread;

	$query = query('SELECT COUNT(*) FROM ``reports``') or error(db_error($query));
	$args['reports'] = $query->fetchColumn();

	$query = query('SELECT COUNT(*) FROM ``ban_appeals`` WHERE `denied` != 1') or error(db_error($query));
	$args['appeals'] = $query->fetchColumn();

	if ($mod['type'] >= MANAGER && $config['check_updates']) {
		if (!$config['version'])
			error(_('Could not find current version! (Check .installed)'));

		if (isset($_COOKIE['update'])) {
			$latest = unserialize($_COOKIE['update'], ['allowed_classes' => false]);
		} else {
			$ctx = stream_context_create(array('http' => array('timeout' => 5)));
			if ($code = @file_get_contents('http://engine.vichan.info/version.txt', 0, $ctx)) {
				$ver = strtok($code, "\n");

				if (preg_match('@^// v(\d+)\.(\d+)\.(\d+)\s*?$@', $ver, $matches)) {
					$latest = array(
						'massive' => $matches[1],
						'major' => $matches[2],
						'minor' => $matches[3]
					);
					if (preg_match('/(\d+)\.(\d)\.(\d+)(-dev.+)?$/', $config['version'], $matches)) {
						$current = array(
							'massive' => (int) $matches[1],
							'major' => (int) $matches[2],
							'minor' => (int) $matches[3]
						);
						if (isset($m[4])) {
							// Development versions are always ahead in the versioning numbers
							$current['minor'] --;
						}
						// Check if it's newer
						if (!(	$latest['massive'] > $current['massive'] ||
							$latest['major'] > $current['major'] ||
								($latest['massive'] == $current['massive'] &&
									$latest['major'] == $current['major'] &&
									$latest['minor'] > $current['minor']
								)))
							$latest = false;
					} else {
						$latest = false;
					}
				} else {
					// Couldn't get latest version
					$latest = false;
				}
			} else {
				// Couldn't get latest version
				$latest = false;
			}

			setcookie('update', serialize($latest), time() + $config['check_updates_time'], $config['cookies']['jail'] ? $config['cookies']['path'] : '/', null, !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] != 'off', true);
		}

		if ($latest)
			$args['newer_release'] = $latest;
	}

	$args['logout_token'] = make_secure_link_token('logout');

	$args['twostep_on'] = imgboard_twostep_on((int)$mod['id']);

	mod_page(_('Dashboard'), $config['file_mod_dashboard'], $args, $mod);
}

function mod_search_redirect(Context $ctx) {
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['search']))
		error($config['error']['noaccess']);

	if (isset($_POST['query'], $_POST['type']) && in_array($_POST['type'], array('posts', 'IP_notes', 'bans', 'log'))) {
		$query = $_POST['query'];
		$query = urlencode($query);
		$query = str_replace('_', '%5F', $query);
		$query = str_replace('+', '_', $query);

		if ($query === '') {
			header('Location: ?/' . imgboard_mod_ext('dashboard'), true, $config['redirect_http']);
			return;
		}

		header('Location: ?/search/' . $_POST['type'] . '/' . $query, true, $config['redirect_http']);
	} else {
		header('Location: ?/' . imgboard_mod_ext('dashboard'), true, $config['redirect_http']);
	}
}

function mod_search(Context $ctx, $type, $search_query_escaped, $page_no = 1) {
	global $pdo, $config, $mod;

	if (!hasPermission($config['mod']['search']))
		error($config['error']['noaccess']);

	// Unescape query
	$query = str_replace('_', ' ', $search_query_escaped);
	$query = urldecode($query);
	$search_query = $query;

	// Form a series of LIKE clauses for the query.
	// This gets a little complicated.

	// Escape "escape" character
	$query = str_replace('!', '!!', $query);

	// Escape SQL wildcard
	$query = str_replace('%', '!%', $query);

	// Use asterisk as wildcard instead
	$query = str_replace('*', '%', $query);

	$query = str_replace('`', '!`', $query);

	// Array of phrases to match
	$match = [];

	// Exact phrases ("like this")
	if (preg_match_all('/"(.+?)"/', $query, $exact_phrases)) {
		$exact_phrases = $exact_phrases[1];
		foreach ($exact_phrases as $phrase) {
			$query = str_replace("\"{$phrase}\"", '', $query);
			$match[] = $pdo->quote($phrase);
		}
	}

	// Non-exact phrases (ie. plain keywords)
	$keywords = explode(' ', $query);
	foreach ($keywords as $word) {
		if (empty($word))
			continue;
		$match[] = $pdo->quote($word);
	}

	// Which `field` to search?
	if ($type == 'posts')
		$sql_field = array('body_nomarkup', 'files', 'subject', 'filehash', 'ip', 'name', 'trip', 'hwid', 'cookie_id', 'fp_hash');
	// Matching on a hidden column would reveal it one character at a time.
	if ($type == 'posts' && !hasPermission($config['mod']['show_ip']))
		$sql_field = array_diff($sql_field, ['ip']);
	if ($type == 'posts' && !imgboard_fp_can_raw()) {
		$sql_field = array_diff($sql_field, ['hwid', 'cookie_id', 'fp_hash']);
		$cloaked = imgboard_fp_uncloak(trim($search_query));
	}
	if ($type == 'IP_notes')
		$sql_field = 'body';
	if ($type == 'bans')
		$sql_field = 'reason';
	if ($type == 'log')
		$sql_field = 'text';

	// Build the "LIKE 'this' AND LIKE 'that'" etc. part of the SQL query
	$sql_like = '';
	foreach ($match as $phrase) {
		if (!empty($sql_like))
			$sql_like .= ' AND ';
		$phrase = preg_replace('/^\'(.+)\'$/', '\'%$1%\'', $phrase);
		if (is_array($sql_field)) {
			$sql_like .= '(';
			// These columns are ASCII only, and MySQL refuses to compare other text with them.
			$fields = preg_match('/[^\x00-\x7F]/', $phrase) ? array_diff($sql_field, ['filehash', 'ip', 'hwid', 'cookie_id', 'fp_hash']) : $sql_field;
			foreach ($fields as $field) {
				$sql_like .= '`' . $field . '` LIKE ' . $phrase . ' ESCAPE \'!\' OR';
			}
			$sql_like = preg_replace('/ OR$/', '', $sql_like);
			$sql_like .= ')';
		} else {
			$sql_like .= '`' . $sql_field . '` LIKE ' . $phrase . ' ESCAPE \'!\'';
		}
	}

	// A whole cloak finds the posts of the fingerprint or cookie it stands for.
	if (isset($cloaked) && $cloaked !== trim($search_query))
		$sql_like = '(`fp_hash` = ' . $pdo->quote($cloaked) . ' OR `cookie_id` IN (' . implode(',', array_map([$pdo, 'quote'], imgboard_fp_cookies($cloaked))) . '))';

	// Compile SQL query

	if ($type == 'posts') {
		$query = '';
		$boards = listBoards();
		if (empty($boards))
			error(_('There are no boards to search!'));

		foreach ($boards as $board) {
			openBoard($board['uri']);
			if (!hasPermission($config['mod']['search_posts'], $board['uri']))
				continue;

			if (!empty($query))
				$query .= ' UNION ALL ';
			$query .= sprintf("SELECT *, '%s' AS `board` FROM ``posts_%s`` WHERE %s", $board['uri'], $board['uri'], $sql_like);
		}

		// You weren't allowed to search any boards
		if (empty($query))
				error($config['error']['noaccess']);

		$query .= ' ORDER BY `sticky` DESC, `id` DESC';
	}

	if ($type == 'IP_notes') {
		$query = 'SELECT * FROM ``ip_notes`` LEFT JOIN ``mods`` ON `mod` = ``mods``.`id` WHERE ' . $sql_like . ' ORDER BY `time` DESC';
		$sql_table = 'ip_notes';
		if (!hasPermission($config['mod']['view_notes']) || !hasPermission($config['mod']['show_ip']))
			error($config['error']['noaccess']);
	}

	if ($type == 'bans') {
		$query = 'SELECT ``bans``.*, `username` FROM ``bans`` LEFT JOIN ``mods`` ON `creator` = ``mods``.`id` WHERE ' . $sql_like . ' ORDER BY (`expires` IS NOT NULL AND `expires` < UNIX_TIMESTAMP()), `created` DESC';
		$sql_table = 'bans';
		if (!hasPermission($config['mod']['view_banlist']))
			error($config['error']['noaccess']);
	}

	if ($type == 'log') {
		$query = 'SELECT `username`, `mod`, `ip`, `board`, `time`, `text` FROM ``modlogs`` LEFT JOIN ``mods`` ON `mod` = ``mods``.`id` WHERE ' . $sql_like . ' ORDER BY `time` DESC';
		$sql_table = 'modlogs';
		if (!hasPermission($config['mod']['modlog']))
			error($config['error']['noaccess']);
	}

	// Execute SQL query (with pages)
	$q = query($query . ' LIMIT ' . (($page_no - 1) * $config['mod']['search_page']) . ', ' . $config['mod']['search_page']) or error(db_error());
	$results = $q->fetchAll(PDO::FETCH_ASSOC);

	// Get total result count
	if ($type == 'posts') {
		$q = query("SELECT COUNT(*) FROM ($query) AS `tmp_table`") or error(db_error());
		$result_count = $q->fetchColumn();
	} else {
		$q = query('SELECT COUNT(*) FROM `' . $sql_table . '` WHERE ' . $sql_like) or error(db_error());
		$result_count = $q->fetchColumn();
	}

	if ($type == 'bans') {
		foreach ($results as &$ban) {
			$ban['mask'] = Bans::range_to_string(array($ban['ipstart'], $ban['ipend']));
			if (filter_var($ban['mask'], FILTER_VALIDATE_IP) !== false)
				$ban['single_addr'] = true;
		}
	}

	if ($type == 'posts') {
		foreach ($results as &$post) {
			$post['snippet'] = pm_snippet($post['body']);
		}
	}

	// $results now contains the search results

	mod_page(
		_('Search results'),
		$config['file_mod_search_results'],
		[
			'search_type' => $type,
			'search_query' => $search_query,
			'search_query_escaped' => $search_query_escaped,
			'result_count' => $result_count,
			'results' => $results
		],
		$mod
	);
}

function mod_edit_board(Context $ctx, $boardName) {
	global $board, $config, $mod;

	$cache = $ctx->get(CacheDriver::class);

	if (!openBoard($boardName))
		error($config['error']['noboard']);

	if (!hasPermission($config['mod']['manageboards'], $board['uri']))
			error($config['error']['noaccess']);

	if (isset($_POST['title'], $_POST['subtitle'])) {
		if (isset($_POST['delete'])) {
			if (!hasPermission($config['mod']['deleteboard'], $board['uri']))
				error($config['error']['noaccess']);

			$query = prepare('DELETE FROM ``boards`` WHERE `uri` = :uri');
			$query->bindValue(':uri', $board['uri']);
			$query->execute() or error(db_error($query));

			$cache->delete('board_' . $board['uri']);
			$cache->delete('all_boards');
			$cache->delete('all_boards_uri');

			modLog('Deleted board: ' . sprintf($config['board_abbreviation'], $board['uri']), false);

			// Delete posting table
			$query = query(sprintf('DROP TABLE IF EXISTS ``posts_%s``', $board['uri'])) or error(db_error());

			// Clear reports
			$query = prepare('DELETE FROM ``reports`` WHERE `board` = :id');
			$query->bindValue(':id', $board['uri'], PDO::PARAM_STR);
			$query->execute() or error(db_error($query));

			// Delete from table
			$query = prepare('DELETE FROM ``boards`` WHERE `uri` = :uri');
			$query->bindValue(':uri', $board['uri'], PDO::PARAM_STR);
			$query->execute() or error(db_error($query));

			$query = prepare("SELECT `board`, `post` FROM ``cites`` WHERE `target_board` = :board ORDER BY `board`");
			$query->bindValue(':board', $board['uri']);
			$query->execute() or error(db_error($query));
			while ($cite = $query->fetch(PDO::FETCH_ASSOC)) {
				if ($board['uri'] != $cite['board']) {
					if (!isset($tmp_board))
						$tmp_board = $board;
					openBoard($cite['board']);
					rebuildPost($cite['post']);
				}
			}

			if (isset($tmp_board))
				$board = $tmp_board;

			$query = prepare('DELETE FROM ``cites`` WHERE `board` = :board OR `target_board` = :board');
			$query->bindValue(':board', $board['uri']);
			$query->execute() or error(db_error($query));

			$query = prepare('DELETE FROM ``antispam`` WHERE `board` = :board');
			$query->bindValue(':board', $board['uri']);
			$query->execute() or error(db_error($query));

			// Remove board from users/permissions table
			$query = query('SELECT `id`,`boards` FROM ``mods``') or error(db_error());
			while ($user = $query->fetch(PDO::FETCH_ASSOC)) {
				$user_boards = explode(',', $user['boards']);
				if (in_array($board['uri'], $user_boards)) {
					unset($user_boards[array_search($board['uri'], $user_boards)]);
					$_query = prepare('UPDATE ``mods`` SET `boards` = :boards WHERE `id` = :id');
					$_query->bindValue(':boards', implode(',', $user_boards));
					$_query->bindValue(':id', $user['id']);
					$_query->execute() or error(db_error($_query));
				}
			}

			// Delete entire board directory
			rrmdir($board['uri'] . '/');
			if (function_exists('imgboard_pass_board_forget')) imgboard_pass_board_forget($board['uri']);
		} else {
			$query = prepare('UPDATE ``boards`` SET `title` = :title, `subtitle` = :subtitle WHERE `uri` = :uri');
			$query->bindValue(':uri', $board['uri']);
			$query->bindValue(':title', $_POST['title']);
			$query->bindValue(':subtitle', $_POST['subtitle']);
			$query->execute() or error(db_error($query));

			modLog('Edited board information for ' . sprintf($config['board_abbreviation'], $board['uri']), false);

			if (function_exists('imgboard_board_options_save') && hasPermission($config['mod']['edit_board_names'])) {
				imgboard_board_options_save($board['uri'], $_POST);
				imgboard_rebuild_board($board['uri']); // existing posts pick up flags / IDs
			}
		}

		$cache->delete('board_' . $board['uri']);
		$cache->delete('all_boards');
		$cache->delete('all_boards_uri');


		Vichan\Functions\Theme\rebuild_themes('boards');

		header('Location: ?/' . imgboard_mod_ext('dashboard'), true, $config['redirect_http']);
	} else {
		mod_page(
			sprintf('%s: ' . $config['board_abbreviation'], _('Edit board'), $board['uri']),
			$config['file_mod_board'],
			[
				'board' => $board,
				'opts' => function_exists('imgboard_board_options_get') ? imgboard_board_options_get($board['uri']) : [],
				'token' => make_secure_link_token('edit/' . $board['uri'])
			],
			$mod
		);
	}
}

function mod_new_board(Context $ctx) {
	global $board, $mod;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['newboard']))
		error($config['error']['noaccess']);

	if (isset($_POST['uri'], $_POST['title'], $_POST['subtitle'])) {
		if ($_POST['uri'] == '')
			error(sprintf($config['error']['required'], 'URI'));

		if ($_POST['title'] == '')
			error(sprintf($config['error']['required'], 'title'));

		if (!preg_match('/^' . $config['board_regex'] . '$/u', $_POST['uri']))
			error(sprintf($config['error']['invalidfield'], 'URI'));

		$cache = $ctx->get(CacheDriver::class);

		$bytes = 0;
		$chars = preg_split('//u', $_POST['uri'], -1, PREG_SPLIT_NO_EMPTY);
		foreach ($chars as $char) {
			$o = 0;
			$ord = ordutf8($char, $o);
			if ($ord > 0x0080)
				$bytes += 5; // @01ff
			else
				$bytes ++;
		}
		$bytes + strlen('posts_.frm');

		if ($bytes > 255) {
			error('Your filesystem cannot handle a board URI of that length (' . $bytes . '/255 bytes)');
			exit;
		}

		if (openBoard($_POST['uri'])) {
			error(sprintf($config['error']['boardexists'], $board['url']));
		}

		$query = prepare('INSERT INTO ``boards`` VALUES (:uri, :title, :subtitle)');
		$query->bindValue(':uri', $_POST['uri']);
		$query->bindValue(':title', $_POST['title']);
		$query->bindValue(':subtitle', $_POST['subtitle']);
		$query->execute() or error(db_error($query));

		modLog('Created a new board: ' . sprintf($config['board_abbreviation'], $_POST['uri']));

		if (!openBoard($_POST['uri']))
			error(_("Couldn't open board after creation."));

		$query = Element('posts.sql', [ 'board' => $board['uri'] ]);

		if (mysql_version() < 50503)
			$query = preg_replace('/(CHARSET=|CHARACTER SET )utf8mb4/', '$1utf8', $query);

		query($query) or error(db_error());

		// Pending approval option from the form.
		if (function_exists('imgboard_board_options_save')) imgboard_board_options_save($board['uri'], $_POST);

		$cache = $ctx->get(CacheDriver::class);
		$cache->delete('all_boards');
		$cache->delete('all_boards_uri');

		// Build the board
		buildIndex();

		Vichan\Functions\Theme\rebuild_themes('boards');

		header('Location: ?/' . $board['uri'] . '/' . $config['file_index'], true, $config['redirect_http']);
	}

	mod_page(
		_('New board'),
		$config['file_mod_board'],
		[
			'new' => true,
			'opts' => ['ppa' => false, 'pass_only' => false],
			'token' => make_secure_link_token('new-board')
		],
		$mod
	);
}

function mod_noticeboard(Context $ctx, $page_no = 1) {
	global $pdo, $mod;
	$config = $ctx->get('config');

	if ($page_no < 1)
		error($config['error']['404']);

	if (!hasPermission($config['mod']['noticeboard']))
		error($config['error']['noaccess']);

	if (isset($_POST['subject'], $_POST['body'])) {
		if (!hasPermission($config['mod']['noticeboard_post']))
			error($config['error']['noaccess']);

		$_POST['body'] = escape_markup_modifiers($_POST['body']);
		markup($_POST['body']);

		$query = prepare('INSERT INTO ``noticeboard`` VALUES (NULL, :mod, :time, :subject, :body)');
		$query->bindValue(':mod', $mod['id']);
		$query->bindvalue(':time', time());
		$query->bindValue(':subject', $_POST['subject']);
		$query->bindValue(':body', $_POST['body']);
		$query->execute() or error(db_error($query));

		$cache = $ctx->get(CacheDriver::class);
		$cache->delete('noticeboard_preview');

		modLog('Posted a noticeboard entry');

		header('Location: ?/noticeboard#' . $pdo->lastInsertId(), true, $config['redirect_http']);
	}

	$query = prepare("SELECT ``noticeboard``.*, `username` FROM ``noticeboard`` LEFT JOIN ``mods`` ON ``mods``.`id` = `mod` ORDER BY `id` DESC LIMIT :offset, :limit");
	$query->bindValue(':limit', $config['mod']['noticeboard_page'], PDO::PARAM_INT);
	$query->bindValue(':offset', ($page_no - 1) * $config['mod']['noticeboard_page'], PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
	$noticeboard = $query->fetchAll(PDO::FETCH_ASSOC);

	if (empty($noticeboard) && $page_no > 1)
		error($config['error']['404']);

	foreach ($noticeboard as &$entry) {
		$entry['delete_token'] = make_secure_link_token('noticeboard/delete/' . $entry['id']);
	}

	$query = prepare("SELECT COUNT(*) FROM ``noticeboard``");
	$query->execute() or error(db_error($query));
	$count = $query->fetchColumn();

	mod_page(
		_('Noticeboard'),
		$config['file_mod_noticeboard'],
		[
			'noticeboard' => $noticeboard,
			'count' => $count,
			'token' => make_secure_link_token('noticeboard')
		],
		$mod
	);
}

function mod_noticeboard_delete(Context $ctx, $id) {
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['noticeboard_delete']))
		error($config['error']['noaccess']);

	$query = prepare('DELETE FROM ``noticeboard`` WHERE `id` = :id');
	$query->bindValue(':id', $id);
	$query->execute() or error(db_error($query));

	modLog('Deleted a noticeboard entry');

	$cache = $ctx->get(CacheDriver::class);
	$cache->delete('noticeboard_preview');

	header('Location: ?/' . imgboard_mod_ext('noticeboard'), true, $config['redirect_http']);
}

function mod_news(Context $ctx, $page_no = 1) {
	global $pdo, $mod;
	$config = $ctx->get('config');

	if ($page_no < 1)
		error($config['error']['404']);

	if (isset($_POST['subject'], $_POST['body'])) {
		if (!hasPermission($config['mod']['news']))
			error($config['error']['noaccess']);

		// Written in the visual editor, so this is HTML. It is cleaned wherever it is shown.
		$news_body = $_POST['body'];

		$query = prepare('INSERT INTO ``news`` VALUES (NULL, :name, :time, :subject, :body)');
		$query->bindValue(':name', $mod['username']);
		$query->bindvalue(':time', time());
		$query->bindValue(':subject', $_POST['subject']);
		$query->bindValue(':body', $news_body);
		$query->execute() or error(db_error($query));

		modLog('Posted a news entry');

		Vichan\Functions\Theme\rebuild_themes('news');

		header('Location: ?/edit_news#' . $pdo->lastInsertId(), true, $config['redirect_http']);
	}

	$query = prepare("SELECT * FROM ``news`` ORDER BY `id` DESC LIMIT :offset, :limit");
	$query->bindValue(':limit', $config['mod']['news_page'], PDO::PARAM_INT);
	$query->bindValue(':offset', ($page_no - 1) * $config['mod']['news_page'], PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
	$news = $query->fetchAll(PDO::FETCH_ASSOC);

	if (empty($news) && $page_no > 1)
		error($config['error']['404']);

	foreach ($news as &$entry) {
		$entry['delete_token'] = make_secure_link_token('edit_news/delete/' . $entry['id']);
		$entry['body'] = imgboard_sanitize_html((string)$entry['body']);
	}

	$query = prepare("SELECT COUNT(*) FROM ``news``");
	$query->execute() or error(db_error($query));
	$count = $query->fetchColumn();

	mod_page(
		_('News'),
		$config['file_mod_news'],
		[
			'news' => $news,
			'count' => $count,
			'token' => make_secure_link_token('edit_news')
		],
		$mod
	);
}

function mod_news_delete(Context $ctx, $id) {
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['news_delete']))
		error($config['error']['noaccess']);

	$query = prepare('DELETE FROM ``news`` WHERE `id` = :id');
	$query->bindValue(':id', $id);
	$query->execute() or error(db_error($query));

	modLog('Deleted a news entry');

	header('Location: ?/' . imgboard_mod_ext('edit_news'), true, $config['redirect_http']);
}

function mod_log(Context $ctx, $page_no = 1) {
	global $mod;
	$config = $ctx->get('config');

	if ($page_no < 1)
		error($config['error']['404']);

	if (!hasPermission($config['mod']['modlog']))
		error($config['error']['noaccess']);

	$query = prepare("SELECT ``modlogs``.`id`, `username`, `mod`, `ip`, `board`, `time`, `text` FROM ``modlogs`` LEFT JOIN ``mods`` ON `mod` = ``mods``.`id` ORDER BY `time` DESC LIMIT :offset, :limit");
	$query->bindValue(':limit', $config['mod']['modlog_page'], PDO::PARAM_INT);
	$query->bindValue(':offset', ($page_no - 1) * $config['mod']['modlog_page'], PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
	$logs = $query->fetchAll(PDO::FETCH_ASSOC);

	if (empty($logs) && $page_no > 1)
		error($config['error']['404']);

	$query = prepare("SELECT COUNT(*) FROM ``modlogs``");
	$query->execute() or error(db_error($query));
	$count = $query->fetchColumn();

	// Admin-only inline curation (edit / delete / add / wipe), folded into this page.
	$can_edit_log = hasPermission($config['mod']['edit_modlog']);
	mod_page(_('Moderation log'), $config['file_mod_log'], [
		'logs' => $logs,
		'count' => $count,
		'can_edit_log' => $can_edit_log,
		'edit_token' => $can_edit_log ? make_secure_link_token('modlog-edit') : '',
	], $mod);
}

function mod_user_log(Context $ctx, $username, $page_no = 1) {
	global $mod;
	$config = $ctx->get('config');

	if ($page_no < 1)
		error($config['error']['404']);

	if (!hasPermission($config['mod']['modlog']))
		error($config['error']['noaccess']);

	$query = prepare("SELECT `username`, `mod`, `ip`, `board`, `time`, `text` FROM ``modlogs`` LEFT JOIN ``mods`` ON `mod` = ``mods``.`id` WHERE `username` = :username ORDER BY `time` DESC LIMIT :offset, :limit");
	$query->bindValue(':username', $username);
	$query->bindValue(':limit', $config['mod']['modlog_page'], PDO::PARAM_INT);
	$query->bindValue(':offset', ($page_no - 1) * $config['mod']['modlog_page'], PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
	$logs = $query->fetchAll(PDO::FETCH_ASSOC);

	if (empty($logs) && $page_no > 1)
		error($config['error']['404']);

	$query = prepare("SELECT COUNT(*) FROM ``modlogs`` LEFT JOIN ``mods`` ON `mod` = ``mods``.`id` WHERE `username` = :username");
	$query->bindValue(':username', $username);
	$query->execute() or error(db_error($query));
	$count = $query->fetchColumn();

	mod_page(_('Moderation log'), $config['file_mod_log'], [ 'logs' => $logs, 'count' => $count, 'username' => $username ], $mod);
}

// Replace every IPv4 / IPv6 address (and range) in a log line with xxxx.
function imgboard_redact_ips(string $text): string {
	return preg_replace_callback('/(?:\d{1,3}(?:\.\d{1,3}){3}|[0-9A-Fa-f]{0,4}(?::[0-9A-Fa-f]{0,4}){2,7}(?:(?:\.\d{1,3}){3})?)/', function ($m) {
		return filter_var($m[0], FILTER_VALIDATE_IP) !== false ? 'xxxx' : $m[0];
	}, $text);
}

function mod_board_log(Context $ctx, $board, $page_no = 1, $hide_names = false, $public = false) {
	global $mod;
	$config = $ctx->get('config');

	if ($page_no < 1)
		error($config['error']['404']);

	if (!hasPermission($config['mod']['mod_board_log'], $board) && !$public)
		error($config['error']['noaccess']);

	$query = prepare("SELECT `username`, `mod`, `ip`, `board`, `time`, `text` FROM ``modlogs`` LEFT JOIN ``mods`` ON `mod` = ``mods``.`id` WHERE `board` = :board ORDER BY `time` DESC LIMIT :offset, :limit");
	$query->bindValue(':board', $board);
	$query->bindValue(':limit', $config['mod']['modlog_page'], PDO::PARAM_INT);
	$query->bindValue(':offset', ($page_no - 1) * $config['mod']['modlog_page'], PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
	$logs = $query->fetchAll(PDO::FETCH_ASSOC);

	if (empty($logs) && $page_no > 1)
		error($config['error']['404']);

	if (!hasPermission($config['mod']['show_ip'])) {
		foreach ($logs as &$log) {
			$log['text'] = imgboard_redact_ips((string)$log['text']);
		}
		unset($log);
	}

	$query = prepare("SELECT COUNT(*) FROM ``modlogs`` LEFT JOIN ``mods`` ON `mod` = ``mods``.`id` WHERE `board` = :board");
	$query->bindValue(':board', $board);
	$query->execute() or error(db_error($query));
	$count = $query->fetchColumn();

	mod_page(
		_('Board log'),
		$config['file_mod_log'],
		[
			'logs' => $logs,
			'count' => $count,
			'board' => $board,
			'hide_names' => $hide_names,
			'public' => $public
		],
		$mod
	);
}

function mod_view_catalog(Context $ctx, $boardName) {
	$config = $ctx->get('config');
	require_once($config['dir']['themes'].'/catalog/theme.php');
	$settings = [];
	$settings['boards'] = $boardName;
	$settings['update_on_posts'] = true;
	$settings['title'] = 'Catalog';
	$settings['use_tooltipster'] = true;
	$catalog = new Catalog();
	echo $catalog->build($settings, $boardName, true);
}

function mod_view_board(Context $ctx, $boardName, $page_no = 1) {
	global $mod;
	$config = $ctx->get('config');

	if (!openBoard($boardName))
		error($config['error']['noboard']);

	if (!$page = index($page_no, $mod)) {
		error($config['error']['404']);
	}

	$page['pages'] = getPages(true);
	$page['pages'][$page_no - 1]['selected'] = true;
	$page['btn'] = getPageButtons($page['pages'], true);
	$page['mod'] = true;
	$page['config'] = $GLOBALS['config']; // with this board's overrides
	$page['pm'] = create_pm_header();

	echo Element($config['file_board_index'], $page);
}

function mod_view_thread(Context $ctx, $boardName, $thread) {
	global $mod;
	$config = $ctx->get('config');

	if (!openBoard($boardName))
		error($config['error']['noboard']);

	$page = buildThread($thread, true, $mod);
	echo $page;
}

function mod_view_thread50(Context $ctx, $boardName, $thread) {
	global $mod;
	$config = $ctx->get('config');

	if (!openBoard($boardName))
		error($config['error']['noboard']);

	$page = buildThread50($thread, true, $mod);
	echo $page;
}

function mod_ip_remove_note(Context $ctx, $cloaked_ip, $id) {
	$ip = uncloak_ip($cloaked_ip);
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['remove_notes']))
		error($config['error']['noaccess']);

	if (filter_var($ip, FILTER_VALIDATE_IP) === false)
		error("Invalid IP address.");

	$query = prepare('DELETE FROM ``ip_notes`` WHERE `ip` = :ip AND `id` = :id');
	$query->bindValue(':ip', $ip);
	$query->bindValue(':id', $id);
	$query->execute() or error(db_error($query));

	modLog("Removed a note for <a href=\"?/IP/{$cloaked_ip}\">{$cloaked_ip}</a>");

	header('Location: ?/IP/' . $cloaked_ip . '#notes', true, $config['redirect_http']);
}



function mod_ip(Context $ctx, $cip) {
	$ip = uncloak_ip($cip);
	global $mod, $pdo;
	$config = $ctx->get('config');

	if (filter_var($ip, FILTER_VALIDATE_IP) === false)
		error("Invalid IP address.");

	if (isset($_POST['ban_id'], $_POST['unban'])) {
		if (!hasPermission($config['mod']['unban']))
			error($config['error']['noaccess']);

		Bans::delete($_POST['ban_id'], true, $mod['boards']);

		header('Location: ?/IP/' . $cip . '#bans', true, $config['redirect_http']);
		return;
	}

	if (isset($_POST['ban_id'], $_POST['edit_ban'])) {
		if (!hasPermission($config['mod']['edit_ban']))
			error($config['error']['noaccess']);

		header('Location: ?/edit_ban/' . $_POST['ban_id'], true, $config['redirect_http']);
		return;
	}

	if (isset($_POST['note'])) {
		if (!hasPermission($config['mod']['create_notes']))
			error($config['error']['noaccess']);

		$_POST['note'] = escape_markup_modifiers($_POST['note']);
		markup($_POST['note']);
		$query = prepare('INSERT INTO ``ip_notes`` VALUES (NULL, :ip, :mod, :time, :body)');
		$query->bindValue(':ip', $ip);
		$query->bindValue(':mod', $mod['id']);
		$query->bindValue(':time', time());
		$query->bindValue(':body', $_POST['note']);
		$query->execute() or error(db_error($query));

		modLog("Added a note for <a href=\"?/IP/{$cip}\">{$cip}</a>");

		header('Location: ?/IP/' . $cip . '#notes', true, $config['redirect_http']);
		return;
	}


	$args = [];
	$args['ip'] = $ip;
	$args['sfs'] = function_exists('imgboard_ip_sfs') ? imgboard_ip_sfs($ip) : null;
	$args['abuse_on'] = imgboard_abuseipdb_on();
	$args['abuse'] = imgboard_ip_abuse($ip);
	$args['listed'] = imgboard_listed_action($ip);
	$args['posts'] = [];

	// Device fingerprints seen at this address, so the picture is complete from the IP
	// page too (the reverse of the IPs already listed on each ?/fp page). Only for staff who see
	// addresses or ban by them: for anyone else it would tell whose address a cloak stands for.
	$args['fp_keys'] = [];
	$may_link = hasPermission($config['mod']['fp_hashed']) && (hasPermission($config['mod']['show_ip']) || hasPermission($config['mod']['ban']));
	if ($may_link && function_exists('imgboard_fp_seen_at')) {
		try {
			foreach (imgboard_fp_seen_at($ip) as $k => $by_staff) {
				$k = (string)$k; // an all-digit key comes back as a number
				$args['fp_keys'][] = [
					'key' => $k,
					'staff' => $by_staff && hasPermission($config['mod']['fp_staff']),
					'alt' => function_exists('imgboard_fp_alt') ? !empty(imgboard_fp_alt($k)['alt']) : false,
					'alts' => function_exists('imgboard_fp_signal_alt_count') ? imgboard_fp_signal_alt_count($k) : 0,
				];
			}
		} catch (\Throwable $e) { /* fp tables may not exist yet */ }
	}

	if ($config['mod']['dns_lookup'] && empty($config['ipcrypt_key']))
		$args['hostname'] = htmlspecialchars((string)rDNS($ip));

	$boards = listBoards();
	foreach ($boards as $board) {
		openBoard($board['uri']);
		if (!hasPermission($config['mod']['show_ip'], $board['uri']))
			continue;
		$query = prepare(sprintf('SELECT * FROM ``posts_%s`` WHERE `ip` = :ip ORDER BY `sticky` DESC, `id` DESC LIMIT :limit', $board['uri']));
		$query->bindValue(':ip', $ip);
		$query->bindValue(':limit', $config['mod']['ip_recentposts'], PDO::PARAM_INT);
		$query->execute() or error(db_error($query));

		while ($post = $query->fetch(PDO::FETCH_ASSOC)) {
			if (!$post['thread']) {
				$po = new Thread($post, '?/', $mod, false);
			} else {
				$po = new Post($post, '?/', $mod);
			}

			if (!isset($args['posts'][$board['uri']]))
				$args['posts'][$board['uri']] = array('board' => $board, 'posts' => []);
			$args['posts'][$board['uri']]['posts'][] = $po->build(true);
		}
	}

	// Archived (deleted / banned-from) posts from this IP, for staff who may view deleted
	// posts on the board. The archive stores the IP, so it keys straight off it. Bodies are
	// neutralised (links/embeds made inert) exactly as on the ?/deleted page.
	$args['deleted_posts'] = [];
	$del_boards = array_values(array_filter($boards, fn($b) => hasPermission($config['mod']['view_deleted'], $b['uri'])));
	if ($del_boards && function_exists('imgboard_deleted_posts_table')) {
		imgboard_deleted_posts_table();
		$allowed = array_map(fn($b) => $b['uri'], $del_boards);
		$ph = []; $params = [':ip' => $ip];
		foreach ($allowed as $i => $uri) { $ph[] = ":db$i"; $params[":db$i"] = $uri; }
		$q = prepare("SELECT * FROM ``deleted_posts`` WHERE `ip` = :ip AND `board` IN (" . implode(',', $ph) . ") ORDER BY `deleted_at` DESC, `id` DESC LIMIT 100");
		foreach ($params as $k => $v) $q->bindValue($k, $v);
		$q->execute() or error(db_error($q));
		$dels = $q->fetchAll(PDO::FETCH_ASSOC);
		if (function_exists('imgboard_archive_neutralize_body')) {
			foreach ($dels as &$e) { $e['body'] = imgboard_archive_neutralize_body((string)($e['body'] ?? '')); }
			unset($e);
		}
		$args['deleted_posts'] = $dels;
	}

	$args['boards'] = $boards;
	$args['token'] = make_secure_link_token('ban');

	if (hasPermission($config['mod']['view_ban'])) {
		$args['bans'] = Bans::find($ip, false, true, null, $config['auto_maintenance']);
	}

	if (hasPermission($config['mod']['view_notes'])) {
		// Unified notes: this IP's own notes PLUS notes on the device fingerprints seen at
		// this IP, so a moderator sees the whole picture from either page. The IP's own
		// notes are "native" (removable here); fingerprint notes are shown read-only with a
		// link to their ?/fp page (removing them there avoids any cross-identifier mishap).
		$notes = [];
		$query = prepare("SELECT ``ip_notes``.*, `username` FROM ``ip_notes`` LEFT JOIN ``mods`` ON `mod` = ``mods``.`id` WHERE `ip` = :ip ORDER BY `time` DESC");
		$query->bindValue(':ip', $ip);
		$query->execute() or error(db_error($query));
		foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $n) {
			$n['scope'] = 'ip'; $n['native'] = true;
			$n['scope_label'] = $ip; $n['scope_url'] = '?/IP/' . $cip;
			$notes[] = $n;
		}
		if ($may_link && function_exists('imgboard_fp_seen_at') && function_exists('imgboard_fp_cookies')) {
			try {
				$keys = [];
				foreach (array_keys(imgboard_fp_seen_at($ip)) as $k) { foreach (imgboard_fp_cookies((string)$k) as $c) { $keys[$c] = true; } }
				if ($keys) {
					imgboard_fp_notes_table();
					$in = implode(',', array_map([$pdo, 'quote'], array_keys($keys)));
					$q = query("SELECT ``imgboard_fp_notes``.*, `username` FROM ``imgboard_fp_notes`` LEFT JOIN ``mods`` ON `mod` = ``mods``.`id` WHERE `fp_key` IN ($in) ORDER BY `time` DESC");
					foreach (($q ? $q->fetchAll(PDO::FETCH_ASSOC) : []) as $n) {
						$n['scope'] = 'fp'; $n['native'] = false;
						$n['scope_label'] = 'FP ' . imgboard_fp_show($n['fp_key']); $n['scope_url'] = '?/fp/' . imgboard_fp_ref($n['fp_key']);
						$notes[] = $n;
					}
				}
			} catch (\Throwable $e) { /* fp tables may not exist yet */ }
		}
		usort($notes, fn($a, $b) => (int)$b['time'] <=> (int)$a['time']);
		$args['notes'] = $notes;
	}

	if (hasPermission($config['mod']['modlog_ip'])) {
		$query = prepare("SELECT `username`, `mod`, `ip`, `board`, `time`, `text` FROM ``modlogs`` LEFT JOIN ``mods`` ON `mod` = ``mods``.`id` WHERE `text` LIKE :search ORDER BY `time` DESC LIMIT 50");
		$query->bindValue(':search', '%' . $cip . '%');
		$query->execute() or error(db_error($query));
		$args['logs'] = $query->fetchAll(PDO::FETCH_ASSOC);
	} else {
		$args['logs'] = [];
	}

	$args['security_token'] = make_secure_link_token('IP/' . $cip);

	mod_page(sprintf('%s: %s', _('IP'), htmlspecialchars($cip)), $config['file_mod_view_ip'], $args, $mod, $args['hostname']);
}

// A ban may only cover boards this account is assigned; an all-boards ban needs an all-boards account.
function imgboard_require_ban_scope($ban_board): void {
	global $config;
	if (!hasPermission($config['mod']['ban'], $ban_board ?: '*'))
		error($config['error']['noaccess']);
}

function mod_edit_ban(Context $ctx, $ban_id) {
	global $mod;
	$config = $ctx->get('config');

	// The editor shows the banned address.
	if (!hasPermission($config['mod']['edit_ban']) || !hasPermission($config['mod']['show_ip']))
		error($config['error']['noaccess']);

	$args['bans'] = Bans::find(null, false, true, $ban_id, $config['auto_maintenance']);
	$args['ban_id'] = $ban_id;
	$args['boards'] = listBoards();
	$args['current_board'] = isset($args['bans'][0]['board']) ? $args['bans'][0]['board'] : false;

	if (!$args['bans'])
		error($config['error']['404']);

	imgboard_require_ban_scope($args['current_board']);

	if (isset($_POST['new_ban'])) {
		$to = $_POST['board'] ?? ($args['current_board'] ?: '*');
		$to = $to === '*' ? false : $to;
		imgboard_require_ban_scope($to);
		Bans::edit_ban((int)$ban_id, (string)($_POST['reason'] ?? ''), (string)($_POST['length'] ?? ''), $to, (string)($_POST['range'] ?? ''), (string)($_POST['note'] ?? ''));

		header('Location: ?/' . imgboard_mod_ext('dashboard'), true, $config['redirect_http']);
		return;
	}

	$args['token'] = make_secure_link_token('edit_ban/' . $ban_id);

	mod_page(_('Edit ban'), 'mod/edit_ban.html', $args, $mod);
}

function mod_ban(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');

	// Banning a typed-in address or range needs show_ip; other ranks ban from a post.
	if (!hasPermission($config['mod']['ban']) || !hasPermission($config['mod']['show_ip']))
		error($config['error']['noaccess']);

	if (!isset($_POST['ip'], $_POST['reason'], $_POST['length'], $_POST['board'])) {
		mod_page(_('New ban'), $config['file_mod_ban_form'], [
			'token' => make_secure_link_token('ban'),
			'can_special' => hasPermission($config['mod']['ban_special']),
		], $mod);
		return;
	}

	$scope = $_POST['board'] == '*' ? false : $_POST['board'];
	imgboard_require_ban_scope($scope);

	// A ban on one public address becomes a ban on the fingerprints seen there.
	$ip = uncloak_mask($_POST['ip']);
	$keys = filter_var($ip, FILTER_VALIDATE_IP) && imgboard_net_key($ip) !== '' ? imgboard_fp_keys_at($ip) : [];
	if ($keys && !isset($_POST['fp_confirm'])) {
		mod_page(_('Fingerprint ban'), 'mod/fp_ban_pick.html', [
			'keys'     => $keys,
			'ip'       => $_POST['ip'],
			'reason'   => $_POST['reason'],
			'length'   => $_POST['length'],
			'board'    => $_POST['board'],
			'ban_type' => $_POST['ban_type'] ?? 'normal',
			'redirect' => $_POST['redirect'] ?? '',
			'token'    => make_secure_link_token('ban'),
		], $mod);
		return;
	}

	$chosen = array_values(array_intersect($keys, array_map('imgboard_fp_uncloak', array_filter((array)($_POST['fp'] ?? []), 'is_string'))));
	$identity = fn(string $key) => [ 'fp_hash' => $key, 'ip' => $ip ];
	$ban_id = Bans::new_ban($_POST['ip'], $_POST['reason'], $_POST['length'], $scope, false, false,
		$chosen ? $identity($chosen[0]) : false);
	imgboard_ban_note_set($ban_id, $_POST['note'] ?? '');
	foreach (array_slice($chosen, 1) as $key) {
		imgboard_fp_ban_capture($ban_id, $identity($key), true);
	}
	if (isset($_POST['ban_type']) && function_exists('imgboard_ban_set_type'))
		imgboard_ban_set_type((int)$ban_id, (string)$_POST['ban_type']);

	// Only honour a same-site redirect target (no open redirect to an attacker URL).
	header('Location: ' . imgboard_local_redirect($_POST['redirect'] ?? '', '?/' . imgboard_mod_ext('dashboard')), true, $config['redirect_http']);
}

function mod_bans(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['view_banlist']))
		error($config['error']['noaccess']);

	if (isset($_POST['unban'])) {
		if (!hasPermission($config['mod']['unban']))
			error($config['error']['noaccess']);

		$unban = [];
		foreach ($_POST as $name => $unused) {
			if (preg_match('/^ban_(\d+)$/', $name, $match))
				$unban[] = $match[1];
		}
		if (isset($config['mod']['unban_limit']) && $config['mod']['unban_limit'] && count($unban) > $config['mod']['unban_limit'])
			error(sprintf($config['error']['toomanyunban'], $config['mod']['unban_limit'], count($unban)));

		foreach ($unban as $id) {
			Bans::delete($id, true, $mod['boards'], true);
		}
		Vichan\Functions\Theme\rebuild_themes('bans');
		header('Location: ?/' . imgboard_mod_ext('bans'), true, $config['redirect_http']);
		return;
	}

	mod_page(
		_('Ban list'),
		$config['file_mod_ban_list'],
		[
			'mod' => $mod,
			'boards' => json_encode($mod['boards']),
			'token' => make_secure_link_token('bans'),
			'token_json' => make_secure_link_token('bans.json')
		],
		$mod
	);
}

function mod_bans_json(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['ban']))
		error($config['error']['noaccess']);

	// Compress the json for faster loads
	if (substr_count($_SERVER['HTTP_ACCEPT_ENCODING'], 'gzip')) ob_start("ob_gzhandler");

	Bans::stream_json(false, !hasPermission($config['mod']['show_ip']), !hasPermission($config['mod']['view_banstaff']), $mod['boards']);
}

function mod_ban_appeals(Context $ctx) {
	global $board, $mod;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['view_ban_appeals']))
		error($config['error']['noaccess']);

	if (isset($_POST['appeal_id']) && (isset($_POST['unban']) || isset($_POST['deny']))) {
		if (!hasPermission($config['mod']['ban_appeals']))
			error($config['error']['noaccess']);

		$query = query("SELECT *, ``ban_appeals``.`id` AS `id` FROM ``ban_appeals``
			LEFT JOIN ``bans`` ON `ban_id` = ``bans``.`id`
			WHERE ``ban_appeals``.`id` = " . (int)$_POST['appeal_id']) or error(db_error());
		if (!$ban = $query->fetch(PDO::FETCH_ASSOC)) {
			error(_('Ban appeal not found!'));
		}

		$ban['mask'] = cloak_mask(Bans::range_to_string(array($ban['ipstart'], $ban['ipend'])));

		if (isset($_POST['unban'])) {
			modLog('Accepted ban appeal #' . $ban['id'] . ' for ' . $ban['mask']);
			Bans::delete($ban['ban_id'], true, $mod['boards']);
			query("DELETE FROM ``ban_appeals`` WHERE `id` = " . $ban['id']) or error(db_error());
		} else {
			modLog('Denied ban appeal #' . $ban['id'] . ' for ' . $ban['mask']);
			query("UPDATE ``ban_appeals`` SET `denied` = 1 WHERE `id` = " . $ban['id']) or error(db_error());
		}

		header('Location: ?/' . imgboard_mod_ext('ban-appeals'), true, $config['redirect_http']);
		return;
	}

	$query = query("SELECT *, ``ban_appeals``.`id` AS `id` FROM ``ban_appeals``
		LEFT JOIN ``bans`` ON `ban_id` = ``bans``.`id`
		LEFT JOIN ``mods`` ON ``bans``.`creator` = ``mods``.`id`
		WHERE `denied` != 1 ORDER BY `time`") or error(db_error());
	$ban_appeals = $query->fetchAll(PDO::FETCH_ASSOC);
	foreach ($ban_appeals as &$ban) {
		if ($ban['post'])
			$ban['post'] = json_decode($ban['post'], true);
		$ban['mask'] = Bans::range_to_string(array($ban['ipstart'], $ban['ipend']));

		if ($ban['post'] && isset($ban['post']['board'], $ban['post']['id'])) {
			if (openBoard($ban['post']['board'])) {
				$query = query(sprintf("SELECT `num_files`, `files` FROM ``posts_%s`` WHERE `id` = " .
					(int)$ban['post']['id'], $board['uri']));
				if ($_post = $query->fetch(PDO::FETCH_ASSOC)) {
					$_post['files'] = $_post['files'] ? json_decode($_post['files']) : [];
					$ban['post'] = array_merge($ban['post'], $_post);
				} else {
					$ban['post']['files'] = array([]);
					$ban['post']['files'][0]['file'] = 'deleted';
					$ban['post']['files'][0]['thumb'] = false;
					$ban['post']['num_files'] = 1;
				}
			} else {
				$ban['post']['files'] = array([]);
				$ban['post']['files'][0]['file'] = 'deleted';
				$ban['post']['files'][0]['thumb'] = false;
				$ban['post']['num_files'] = 1;
			}

			if ($ban['post']['thread']) {
				$ban['post'] = new Post($ban['post']);
			} else {
				$ban['post'] = new Thread($ban['post'], null, false, false);
			}
		}
	}

	mod_page(
		_('Ban appeals'),
		$config['file_mod_ban_appeals'],
		[
			'ban_appeals' => $ban_appeals,
			'token' => make_secure_link_token('ban-appeals')
		],
		$mod
	);
}

function mod_lock(Context $ctx, $board, $unlock, $post) {
	$config = $ctx->get('config');

	if (!openBoard($board))
		error($config['error']['noboard']);

	if (!hasPermission($config['mod']['lock'], $board))
		error($config['error']['noaccess']);

	$query = prepare(sprintf('UPDATE ``posts_%s`` SET `locked` = :locked WHERE `id` = :id AND `thread` IS NULL', $board));
	$query->bindValue(':id', $post);
	$query->bindValue(':locked', $unlock ? 0 : 1);
	$query->execute() or error(db_error($query));
	if ($query->rowCount()) {
		modLog(($unlock ? 'Unlocked' : 'Locked') . " thread #{$post}");
		buildThread($post);
		buildIndex();
	}

	if ($config['mod']['dismiss_reports_on_lock']) {
		$query = prepare('DELETE FROM ``reports`` WHERE `board` = :board AND `post` = :id');
		$query->bindValue(':board', $board);
		$query->bindValue(':id', $post);
		$query->execute() or error(db_error($query));
	}

	header('Location: ?/' . sprintf($config['board_path'], $board) . $config['file_index'], true, $config['redirect_http']);

	if ($unlock)
		event('unlock', $post);
	else
		event('lock', $post);
}

function mod_sticky(Context $ctx, $board, $unsticky, $post) {
	$config = $ctx->get('config');

	if (!openBoard($board))
		error($config['error']['noboard']);

	if (!hasPermission($config['mod']['sticky'], $board))
		error($config['error']['noaccess']);

	$query = prepare(sprintf('UPDATE ``posts_%s`` SET `sticky` = :sticky WHERE `id` = :id AND `thread` IS NULL', $board));
	$query->bindValue(':id', $post);
	$query->bindValue(':sticky', $unsticky ? 0 : 1);
	$query->execute() or error(db_error($query));
	if ($query->rowCount()) {
		modLog(($unsticky ? 'Unstickied' : 'Stickied') . " thread #{$post}");
		buildThread($post);
		buildIndex();
	}

	header('Location: ?/' . sprintf($config['board_path'], $board) . $config['file_index'], true, $config['redirect_http']);
}

function mod_cycle(Context $ctx, $board, $uncycle, $post) {
	$config = $ctx->get('config');

	if (!openBoard($board))
		error($config['error']['noboard']);

	if (!hasPermission($config['mod']['cycle'], $board))
		error($config['error']['noaccess']);

	$query = prepare(sprintf('UPDATE ``posts_%s`` SET `cycle` = :cycle WHERE `id` = :id AND `thread` IS NULL', $board));
	$query->bindValue(':id', $post);
	$query->bindValue(':cycle', $uncycle ? 0 : 1);
	$query->execute() or error(db_error($query));
	if ($query->rowCount()) {
		modLog(($uncycle ? 'Made not cyclical' : 'Made cyclical') . " thread #{$post}");
		buildThread($post);
		buildIndex();
	}

	header('Location: ?/' . sprintf($config['board_path'], $board) . $config['file_index'], true, $config['redirect_http']);
}

function mod_loop(Context $ctx, $board, $unloop, $post) {
	$config = $ctx->get('config');

	if (!openBoard($board))
		error($config['error']['noboard']);

	if (!hasPermission($config['mod']['loop'], $board))
		error($config['error']['noaccess']);

	if (imgboard_thread_opt_set($board, (int)$post, 'looped', !$unloop)) {
		modLog(($unloop ? 'Made not looped' : 'Looped') . " thread #{$post}");
		buildThread($post);
		buildIndex();
	}

	header('Location: ?/' . sprintf($config['board_path'], $board) . $config['file_index'], true, $config['redirect_http']);
}

function mod_bumplock(Context $ctx, $board, $unbumplock, $post) {
	$config = $ctx->get('config');

	if (!openBoard($board))
		error($config['error']['noboard']);

	if (!hasPermission($config['mod']['bumplock'], $board))
		error($config['error']['noaccess']);

	$query = prepare(sprintf('UPDATE ``posts_%s`` SET `sage` = :bumplock WHERE `id` = :id AND `thread` IS NULL', $board));
	$query->bindValue(':id', $post);
	$query->bindValue(':bumplock', $unbumplock ? 0 : 1);
	$query->execute() or error(db_error($query));
	if ($query->rowCount()) {
		modLog(($unbumplock ? 'Unbumplocked' : 'Bumplocked') . " thread #{$post}");
		buildThread($post);
		buildIndex();
	}

	header('Location: ?/' . sprintf($config['board_path'], $board) . $config['file_index'], true, $config['redirect_http']);
}

function mod_move_reply(Context $ctx, $originBoard, $postID) {
	global $board, $config, $mod;

	if (!openBoard($originBoard))
		error($config['error']['noboard']);

	if (!hasPermission($config['mod']['move'], $originBoard))
		error($config['error']['noaccess']);

	$query = prepare(sprintf('SELECT * FROM ``posts_%s`` WHERE `id` = :id', $originBoard));
	$query->bindValue(':id', $postID);
	$query->execute() or error(db_error($query));
	if (!$post = $query->fetch(PDO::FETCH_ASSOC))
		error($config['error']['404']);

	if (isset($_POST['board'])) {
		$targetBoard = $_POST['board'];
		$target = trim((string)($_POST['target_thread'] ?? ''));

		// validate the target before it reaches any SQL identifier, and before anything is changed
		if (!is_string($targetBoard) || !preg_match("/^{$config['board_regex']}$/u", $targetBoard)
				|| !in_array($targetBoard, listBoards(true), true) || !openBoard($targetBoard))
			error($config['error']['noboard']);
		if ($target !== '' && (!ctype_digit($target) || !threadExists($target)))
			error($config['error']['nonexistant']);

		$old = $post;
		$post['op'] = $target === '';
		$post['thread'] = $post['op'] ? null : (int)$target;
		$post['files'] = $post['files'] ? json_decode($post['files'], true) : [];
		$post['has_file'] = (bool)$post['files'];
		$post['mod'] = true; // keeps the capcode

		$newID = post($post);
		_restore_moved_post($targetBoard, $newID, $old, $post['op'] ? time() : null);
		_move_post_files($post['files'], $originBoard, $targetBoard, 'rename');

		buildThread($post['op'] ? $newID : $post['thread']);
		buildIndex();
		Vichan\Functions\Theme\rebuild_themes('post', $targetBoard);
		modLog("Moved post #{$postID} to " . sprintf($config['board_abbreviation'], $targetBoard) . " (#{$newID})", $originBoard);

		// Delete the original. Its files belong to the new post now, so detach them first.
		openBoard($originBoard);
		$query = prepare(sprintf('UPDATE ``posts_%s`` SET `files` = NULL, `num_files` = 0 WHERE `id` = :id', $originBoard));
		$query->bindValue(':id', $postID, PDO::PARAM_INT);
		$query->execute() or error(db_error($query));
		deletePost($postID);
		buildIndex();

		openBoard($targetBoard);
		$query = prepare(sprintf('SELECT `id`, `thread`, `slug` FROM ``posts_%s`` WHERE `id` = :id', $targetBoard));
		$query->bindValue(':id', $newID, PDO::PARAM_INT);
		$query->execute() or error(db_error($query));
		$post = $query->fetch(PDO::FETCH_ASSOC);

		header('Location: ?/' . sprintf($config['board_path'], $board['uri']) . $config['dir']['res'] . link_for($post) . '#' . $newID, true, $config['redirect_http']);
	}
	else {
		$boards = listBoards();

		$security_token = make_secure_link_token($originBoard . '/move_reply/' . $postID);

		mod_page(
			_('Move reply'),
			$config['file_mod_move_reply'],
			[
				'post' => $postID,
				'board' => $originBoard,
				'boards' => $boards,
				'token' => $security_token
			],
			$mod
		);
	}
}

function mod_move(Context $ctx, $originBoard, $postID) {
	global $board, $config, $pdo, $mod;

	if (!openBoard($originBoard))
		error($config['error']['noboard']);

	if (!hasPermission($config['mod']['move'], $originBoard))
		error($config['error']['noaccess']);

	$query = prepare(sprintf('SELECT * FROM ``posts_%s`` WHERE `id` = :id AND `thread` IS NULL', $originBoard));
	$query->bindValue(':id', $postID);
	$query->execute() or error(db_error($query));
	if (!$post = $query->fetch(PDO::FETCH_ASSOC))
		error($config['error']['404']);

	if (isset($_POST['board'])) {
		$targetBoard = $_POST['board'];
		$shadow = isset($_POST['shadow']);

		if (!is_string($targetBoard) || !in_array($targetBoard, listBoards(true), true))
			error($config['error']['noboard']);

		if ($targetBoard === $originBoard)
			error(_('Target and source board are the same.'));

		// link() if leaving a shadow thread behind; else, rename().
		$clone = $shadow ? '_link_or_copy' : 'rename';

		// indicate that the post is a thread
		$post['op'] = true;

		$old = $post;
		$post['files'] = $post['files'] ? json_decode($post['files'], true) : [];
		$post['has_file'] = (bool)$post['files'];

		// allow thread to keep its same traits (stickied, locked, etc.)
		$post['mod'] = true;

		if (!openBoard($targetBoard))
			error($config['error']['noboard']);

		// create the new thread
		$newID = post($post);

		$op = $post;
		$op['id'] = $newID;

		_restore_moved_post($targetBoard, $newID, $old, (int)$old['bump']);
		_move_post_files($post['files'], $originBoard, $targetBoard, $clone);

		// go back to the original board to fetch replies
		openBoard($originBoard);

		$query = prepare(sprintf('SELECT * FROM ``posts_%s`` WHERE `thread` = :id ORDER BY `id`', $originBoard));
		$query->bindValue(':id', $postID, PDO::PARAM_INT);
		$query->execute() or error(db_error($query));

		$replies = [];

		while ($post = $query->fetch(PDO::FETCH_ASSOC)) {
			$post['mod'] = true;
			$post['thread'] = $newID;
			$post['files'] = $post['files'] ? json_decode($post['files'], true) : [];
			$post['has_file'] = (bool)$post['files'];

			$replies[] = $post;
		}

		$newIDs = array($postID => $newID);

		openBoard($targetBoard);

		foreach ($replies as &$post) {
			// Point >>links inside the thread at the new numbers, all at once so that none is changed twice.
			$post['body_nomarkup'] = preg_replace_callback(
				'~>>(?:>/' . preg_quote($originBoard, '~') . '/)?(\d+)~',
				fn($m) => isset($newIDs[$m[1]]) ? '>>' . $newIDs[$m[1]] : $m[0],
				$post['body_nomarkup']);

			$post['body'] = $post['body_nomarkup'];

			$post['op'] = false;
			$post['tracked_cites'] = markup($post['body'], true);

			// insert reply
			$newIDs[$post['id']] = $newPostID = post($post);
			_restore_moved_post($targetBoard, $newPostID, $post, null);
			_move_post_files($post['files'], $originBoard, $targetBoard, $clone);

			if (!empty($post['tracked_cites'])) {
				$insert_rows = [];
				foreach ($post['tracked_cites'] as $cite) {
					$insert_rows[] = '(' .
						$pdo->quote($board['uri']) . ', ' . $newPostID . ', ' .
						$pdo->quote($cite[0]) . ', ' . (int)$cite[1] . ')';
				}
				query('INSERT INTO ``cites`` VALUES ' . implode(', ', $insert_rows)) or error(db_error());
			}
		}

		modLog("Moved thread #{$postID} to " . sprintf($config['board_abbreviation'], $targetBoard) . " (#{$newID})", $originBoard);

		// build new thread
		buildThread($newID);

		clean();
		buildIndex();

		// trigger themes
		Vichan\Functions\Theme\rebuild_themes('post', $targetBoard);

		$newboard = $board;

		// return to original board
		openBoard($originBoard);

		if ($shadow) {
			// lock old thread
			$query = prepare(sprintf('UPDATE ``posts_%s`` SET `locked` = 1 WHERE `id` = :id', $originBoard));
			$query->bindValue(':id', $postID, PDO::PARAM_INT);
			$query->execute() or error(db_error($query));

			// leave a reply, linking to the new thread
			$spost = array(
				'mod' => true,
				'subject' => '',
				'email' => '',
				'name' => (!$config['mod']['shadow_name'] ? $config['anonymous'] : $config['mod']['shadow_name']),
				// Capcode the "Moved to" notice as the role of whoever moved it (Mod/Manager/…),
				// falling back to the configured shadow capcode.
				'capcode' => (isset($mod['type'], $config['mod']['groups'][$mod['type']]) ? $config['mod']['groups'][$mod['type']] : $config['mod']['shadow_capcode']),
				'trip' => '',
				'password' => '',
				'has_file' => false,
				// attach to original thread
				'thread' => $postID,
				'op' => false
			);

			$spost['body'] = $spost['body_nomarkup'] = sprintf($config['mod']['shadow_mesage'], '>>>/' . $targetBoard . '/' . $newID);

			markup($spost['body']);

			$botID = post($spost);
			buildThread($postID);

			buildIndex();

			header('Location: ?/' . sprintf($config['board_path'], $newboard['uri']) . $config['dir']['res'] . link_for($op, false, $newboard) .
				'#' . $botID, true, $config['redirect_http']);
		} else {
			deletePost($postID);
			buildIndex();

			openBoard($targetBoard);
			header('Location: ?/' . sprintf($config['board_path'], $newboard['uri']) . $config['dir']['res'] . link_for($op, false, $newboard), true, $config['redirect_http']);
		}
	}

	$boards = listBoards();
	if (count($boards) <= 1)
		error(_('Impossible to move thread; there is only one board.'));

	$security_token = make_secure_link_token($originBoard . '/move/' . $postID);

	mod_page(
		_('Move thread'),
		$config['file_mod_move'],
		[
			'post' => $postID,
			'board' => $originBoard,
			'boards' => $boards,
			'token' => $security_token
		],
		$mod
	);
}

function mod_ban_post(Context $ctx, $board, $delete, $post, $token = false) {
	global $mod;
	$config = $ctx->get('config');

	if (!openBoard($board))
		error($config['error']['noboard']);

	if (!hasPermission($config['mod']['ban'], $board))
		error($config['error']['noaccess']);

	$security_token = make_secure_link_token($board . '/ban/' . $post);

	// Always the full row: the snapshot / hash-ban / link-ban options below need the files,
	// hashes and links as well as the identity columns.
	$query = prepare(sprintf('SELECT * FROM ``posts_%s`` WHERE `id` = :id', $board));
	$query->bindValue(':id', $post);
	$query->execute() or error(db_error($query));
	if (!$_post = $query->fetch(PDO::FETCH_ASSOC))
		error($config['error']['404']);

	$thread = $_post['thread'];
	$ip = $_post['ip'];

	// imgboard B&D+/++: the delete-scope arrives in the route ($delete can be
	// '&delete', '&delete&board' or '&delete&global') on GET, and in a hidden
	// field on submit. 'board' deletes all posts by this IP on this board,
	// 'global' across all boards - otherwise just the single post.
	$delete_scope = (strpos((string)$delete, '&global') !== false) ? 'global'
		: ((strpos((string)$delete, '&board') !== false) ? 'board' : 'single');

	if (isset($_POST['new_ban'], $_POST['reason'], $_POST['length'], $_POST['board'])) {
		if (isset($_POST['ip']) && hasPermission($config['mod']['show_ip'], $board))
			$ip = $_POST['ip'];

		imgboard_require_ban_scope($_POST['board'] == '*' ? false : $_POST['board']);

		// "Show this post in the ban list" — a per-ban choice (independent of the global
		// $config['ban_show_post'] and of the public "(USER WAS BANNED FOR THIS POST)"
		// message). When shown, staff may also keep a copy of the file's thumbnail: it is
		// stashed aside here (before any B&D shreds the original) and referenced from the
		// stored post JSON as `snap_thumb`, which only the in-mod ban list renders.
		$show_post = isset($_POST['snap_show']) ? (bool)$_POST['snap_show'] : (bool)$config['ban_show_post'];
		$snap = false;
		if ($show_post) {
			$snap = $_post;
			$snap_files = @json_decode($_post['files'] ?? '', true);
			// Recorded so the ban list can render the attached post faithfully: which
			// board it came from, and whether it had a file (shown as "File Deleted"
			// when no copy is kept, so the offending image is never re-served).
			$snap['board'] = $board;
			$snap['had_file'] = (is_array($snap_files) && $snap_files) || (int)($_post['num_files'] ?? 0) > 0;
			$keep_file = (($_POST['snap_file'] ?? 'strip') === 'keep');
			if ($keep_file && function_exists('imgboard_ban_snapshot_thumb')) {
				$ext = (is_array($snap_files) && isset($snap_files[0]['thumb'])) ? pathinfo((string)$snap_files[0]['thumb'], PATHINFO_EXTENSION) : '';
				$name = bin2hex(random_bytes(8)) . ($ext !== '' ? '.' . preg_replace('/[^a-z0-9]/i', '', $ext) : '');
				$saved = imgboard_ban_snapshot_thumb($board, $_post, $name);
				if ($saved !== '') $snap['snap_thumb'] = $saved;
			}
			unset($snap['files']); // the ban list shows body + (optional) snap_thumb, not the raw files json
		}

		// The $_post identity is always passed, so every post ban also bans the offender's
		// fingerprint, not just their IP (Bans::new_ban -> imgboard_fp_ban_capture).
		$new_ban_id = Bans::new_ban($ip, $_POST['reason'], $_POST['length'], $_POST['board'] == '*' ? false : $_POST['board'],
			false, $snap, $_post);
		imgboard_ban_note_set($new_ban_id, $_POST['note'] ?? '');
		if (isset($_POST['ban_type']) && hasPermission($config['mod']['ban_special'], $board) && function_exists('imgboard_ban_set_type'))
			imgboard_ban_set_type((int)$new_ban_id, (string)$_POST['ban_type']);

		// Hash-ban the file(s) and/or link-ban the link(s) in the post, if chosen. Same
		// machinery the pending-file "Reject + hashban / ban link" actions use; the values
		// land in the Hash Blocker / Blocked links lists on ?/Blocks.
		if (!empty($_POST['hashban']) && function_exists('imgboard_filehash_ban')) {
			$hashes = [];
			if (!empty($_post['filehash'])) $hashes[] = $_post['filehash'];
			$files = @json_decode($_post['files'] ?? '', true);
			if (is_array($files)) foreach ($files as $f) { if (isset($f['hash'])) $hashes[] = $f['hash']; }
			if ($hashes) imgboard_filehash_ban($hashes, isset($mod['username']) ? $mod['username'] : null);
		}
		if (!empty($_POST['banlinks']) && function_exists('imgboard_post_links') && function_exists('imgboard_blocklist_add')) {
			foreach (imgboard_post_links($_post) as $url)
				imgboard_blocklist_add('links', $url, isset($mod['username']) ? $mod['username'] : null);
		}

		if (isset($_POST['public_message'], $_POST['message']) && hasPermission($config['mod']['ban_special'], $board)) {
			// public ban message
			$length_english = Bans::parse_time($_POST['length']) ? 'for ' . Format\until(Bans::parse_time($_POST['length'])) : 'permanently';
			$_POST['message'] = preg_replace('/[\r\n]/', '', $_POST['message']);
			$_POST['message'] = str_replace('%length%', $length_english, $_POST['message']);
			$_POST['message'] = str_replace('%LENGTH%', strtoupper($length_english), $_POST['message']);
			$query = prepare(sprintf('UPDATE ``posts_%s`` SET `body_nomarkup` = CONCAT(`body_nomarkup`, :body_nomarkup) WHERE `id` = :id', $board));
			$query->bindValue(':id', $post);
			$query->bindValue(':body_nomarkup', sprintf("\n<tinyboard ban message>%s</tinyboard>", utf8tohtml($_POST['message'])));
			$query->execute() or error(db_error($query));
			rebuildPost($post);

			modLog("Attached a public ban message to post #{$post}: " . utf8tohtml($_POST['message']));
			buildThread($thread ? $thread : $post);
			buildIndex();
		} elseif (isset($_POST['delete']) && (int) $_POST['delete']) {
			$scope = isset($_POST['delete_scope']) ? $_POST['delete_scope'] : 'single';
			if (($scope === 'board' || $scope === 'global') && function_exists('imgboard_delete_posts_by_ip')) {
				// B&D+ / B&D++: ban, then delete every post by this IP.
				$global = ($scope === 'global');
				if ($global && !hasPermission($config['mod']['deletebyip_global'], '*'))
					error($config['error']['noaccess']);
				if (!$global && !hasPermission($config['mod']['deletebyip'], $board))
					error($config['error']['noaccess']);
				imgboard_delete_posts_by_ip($ip, $global, $board, $_POST['reason']);
			} else {
				// Delete post (archived with the ban reason; files are shredded)
				deletePost($post, true, true, true, array(
					'mod' => isset($mod['username']) ? $mod['username'] : null,
					'reason' => $_POST['reason'],
					'banned' => true,
				));
				modLog("Deleted post #{$post}");
				// Rebuild board
				buildIndex();
				// Rebuild themes
				Vichan\Functions\Theme\rebuild_themes('post-delete', $board);
			}
		}

		header('Location: ?/' . sprintf($config['board_path'], $board) . $config['file_index'], true, $config['redirect_http']);
		return;
	}

	$files_json = @json_decode($_post['files'] ?? '', true);

	// The poster's device fingerprint, so the ban form can offer its .txt report.
	// The ?/fp .txt download keys on the device hash (stable_hash / fp_hash) and needs
	// the global show_ip permission, so gate on that and only when a device is on record.
	$fp_txt_hash = '';
	if (hasPermission($config['mod']['show_ip']) && function_exists('imgboard_visitor_ids')) {
		list($_cid, $_dev) = imgboard_visitor_ids([
			'imgboard_uid' => $_post['cookie_id'] ?? null,
			'imgboard_fp'  => $_post['fp_hash'] ?? null,
		]);
		$fp_txt_hash = imgboard_fp_ref($_dev);
	}

	$args = array(
		'ip' => $ip,
		'hide_ip' => !hasPermission($config['mod']['show_ip'], $board),
		'post' => $post,
		'board' => $board,
		'delete' => (bool)$delete,
		'delete_scope' => $delete_scope,
		'boards' => listBoards(),
		'reasons' => $config['premade_ban_reasons'],
		'token' => $security_token,
		'fp_txt_hash' => $fp_txt_hash,
		'has_file' => (is_array($files_json) && $files_json) || (int)($_post['num_files'] ?? 0) > 0,
		'has_link' => function_exists('imgboard_post_links') && count(imgboard_post_links($_post)) > 0,
		// Below ban_special the form drops the Screamer/Blacklist type, the public
		// attached message and the fingerprint .txt — the limited janitor ban form.
		'can_special' => hasPermission($config['mod']['ban_special'], $board),
	);

	mod_page(_('New ban'), $config['file_mod_ban_form'], $args, $mod);
}

function mod_edit_post(Context $ctx, $board, $edit_raw_html, $postID) {
	global $mod;
	$config = $ctx->get('config');

	if (!openBoard($board))
		error($config['error']['noboard']);

	if (!hasPermission($config['mod']['editpost'], $board))
		error($config['error']['noaccess']);

	if ($edit_raw_html && !hasPermission($config['mod']['rawhtml'], $board))
		error($config['error']['noaccess']);

	$security_token = make_secure_link_token($board . '/edit' . ($edit_raw_html ? '_raw' : '') . '/' . $postID);

	$query = prepare(sprintf('SELECT * FROM ``posts_%s`` WHERE `id` = :id', $board));
	$query->bindValue(':id', $postID);
	$query->execute() or error(db_error($query));

	if (!$post = $query->fetch(PDO::FETCH_ASSOC))
		error($config['error']['404']);

	if (isset($_POST['email'], $_POST['subject'], $_POST['name'], $_POST['body'])) {
		// Remove any modifiers they may have put in
		// Escaping afterwards stops nested tags from re-forming a modifier once the inner one is removed.
		$_POST['body'] = escape_markup_modifiers((string)remove_modifiers($_POST['body']));

		// Add back modifiers in the original post
		$modifiers = extract_modifiers($post['body_nomarkup']);
		// 'raw html' prints the body as it is. Only a raw edit, which needs its own permission, may set it.
		unset($modifiers['raw html']);
		$modifiers['edited'] = (string)time();
		foreach ($modifiers as $key => $value) {
			$_POST['body'] .= "<tinyboard $key>" . utf8tohtml($value) . '</tinyboard>';
		}

		// Name is the display name column (stored raw, escaped at display); cap to its width.
		$edit_name = mb_substr((string)$_POST['name'], 0, 35);
		$edit_email = htmlspecialchars($_POST['email'], ENT_QUOTES, 'UTF-8', false);
		if (mb_strlen($edit_email) > 30) error(sprintf($config['error']['toolong'], 'email'));
		if (mb_strlen($_POST['subject']) > 100) error(sprintf($config['error']['toolong'], 'subject'));

		if ($edit_raw_html)
			$query = prepare(sprintf('UPDATE ``posts_%s`` SET `email` = :email, `subject` = :subject, `name` = :name, `body` = :body, `body_nomarkup` = :body_nomarkup WHERE `id` = :id', $board));
		else
			$query = prepare(sprintf('UPDATE ``posts_%s`` SET `email` = :email, `subject` = :subject, `name` = :name, `body_nomarkup` = :body WHERE `id` = :id', $board));
		$query->bindValue(':id', $postID);
		$query->bindValue(':email', $edit_email);
		$query->bindValue(':subject', $_POST['subject']);
		$query->bindValue(':name', $edit_name);
		$query->bindValue(':body', $_POST['body']);
		if ($edit_raw_html) {
			$body_nomarkup = $_POST['body'] . "\n<tinyboard raw html>1</tinyboard>";
			$query->bindValue(':body_nomarkup', $body_nomarkup);
		}
		$query->execute() or error(db_error($query));

		if ($edit_raw_html) {
			modLog("Edited raw HTML of post #{$postID}");
		} else {
			modLog("Edited post #{$postID}");
			rebuildPost($postID);
		}

		buildIndex();

		Vichan\Functions\Theme\rebuild_themes('post', $board);

		header('Location: ?/' . sprintf($config['board_path'], $board) . $config['dir']['res'] . link_for($post) . '#' . $postID, true, $config['redirect_http']);
	} else {
		// Remove modifiers
		$post['body_nomarkup'] = remove_modifiers($post['body_nomarkup']);

		$post['body_nomarkup'] = utf8tohtml($post['body_nomarkup']);
		$post['body'] = utf8tohtml($post['body']);
		if ($config['minify_html']) {
			$post['body_nomarkup'] = str_replace("\n", '&#010;', $post['body_nomarkup']);
			$post['body'] = str_replace("\n", '&#010;', $post['body']);
			$post['body_nomarkup'] = str_replace("\r", '', $post['body_nomarkup']);
			$post['body'] = str_replace("\r", '', $post['body']);
			$post['body_nomarkup'] = str_replace("\t", '&#09;', $post['body_nomarkup']);
			$post['body'] = str_replace("\t", '&#09;', $post['body']);
		}

		mod_page(
			_('Edit post'),
			$config['file_mod_edit_post_form'],
			[
				'token' => $security_token,
				'board' => $board,
				'raw' => $edit_raw_html,
				'post' => $post
			],
			$mod
		);
	}
}

function mod_delete(Context $ctx, $board, $post) {
	global $mod;
	$config = $ctx->get('config');

	if (!openBoard($board))
		error($config['error']['noboard']);

	if (!hasPermission($config['mod']['delete'], $board))
		error($config['error']['noaccess']);

	// Delete post (archived for staff review; files are shredded)
	deletePost($post, true, true, true, array('mod' => isset($mod['username']) ? $mod['username'] : null));
	// Record the action
	modLog("Deleted post #{$post}");
	// Rebuild board
	buildIndex();
	// Rebuild themes
	Vichan\Functions\Theme\rebuild_themes('post-delete', $board);
	// Redirect
	header('Location: ?/' . sprintf($config['board_path'], $board) . $config['file_index'], true, $config['redirect_http']);
}

function mod_deletefile(Context $ctx, $board, $post, $file) {
	$config = $ctx->get('config');

	if (!openBoard($board))
		error($config['error']['noboard']);

	if (!hasPermission($config['mod']['deletefile'], $board))
		error($config['error']['noaccess']);

	// Delete file
	deleteFile($post, TRUE, $file);
	// Record the action
	modLog("Deleted file from post #{$post}");

	// Rebuild board
	buildIndex();
	// Rebuild themes
	Vichan\Functions\Theme\rebuild_themes('post-delete', $board);

	// Redirect
	header('Location: ?/' . sprintf($config['board_path'], $board) . $config['file_index'], true, $config['redirect_http']);
}

// Swap the thumbnails of a post's files (or of one) for the spoiler image. Returns how many changed.
function imgboard_spoiler_files(string $uri, array $post, ?int $only = null): int {
	global $config;
	$files = json_decode((string)$post['files']) ?: [];
	$size = @getimagesize($config['spoiler_image']) ?: [ 128, 128 ];
	$changed = 0;
	foreach ($files as $i => $file) {
		if (($only !== null && $i !== $only) || $file->file === 'deleted' || ($file->thumb ?? '') === 'spoiler') continue;
		if (!empty($file->thumb)) file_unlink($uri . '/' . $config['dir']['thumb'] . $file->thumb);
		$file->thumb = 'spoiler';
		$file->thumbwidth = $size[0];
		$file->thumbheight = $size[1];
		$changed++;
	}
	if ($changed) {
		$query = prepare(sprintf('UPDATE ``posts_%s`` SET `files` = :files WHERE `id` = :id', $uri));
		$query->bindValue(':files', json_encode($files));
		$query->bindValue(':id', $post['id'], PDO::PARAM_INT);
		$query->execute() or error(db_error($query));
	}
	return $changed;
}

function mod_spoiler_image(Context $ctx, $board, $post, $file) {
	$config = $ctx->get('config');

	if (!openBoard($board))
		error($config['error']['noboard']);

	if (!hasPermission($config['mod']['spoilerimage'], $board))
		error($config['error']['noaccess']);

	$query = prepare(sprintf("SELECT `id`, `files`, `thread` FROM ``posts_%s`` WHERE id = :id", $board));
	$query->bindValue(':id', $post, PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
	$result = $query->fetch(PDO::FETCH_ASSOC) ?: error($config['error']['invalidpost']);
	if (!imgboard_spoiler_files($board, $result, (int)$file))
		error('There is no such file, or it is already hidden.');

	// Record the action
	modLog("Spoilered file from post #{$post}");

	// Rebuild thread
	buildThread($result['thread'] ? $result['thread'] : $post);

	// Rebuild board
	buildIndex();

	// Rebuild themes
	Vichan\Functions\Theme\rebuild_themes('post-delete', $board);

	// Redirect
	header('Location: ?/' . sprintf($config['board_path'], $board) . $config['file_index'], true, $config['redirect_http']);
}

function mod_deletebyip(Context $ctx, $boardName, $post, $global = false) {
	global $board, $mod;
	$config = $ctx->get('config');

	$global = (bool)$global;

	if (!openBoard($boardName))
		error($config['error']['noboard']);

	if (!$global && !hasPermission($config['mod']['deletebyip'], $boardName))
		error($config['error']['noaccess']);

	if ($global && !hasPermission($config['mod']['deletebyip_global'], '*'))
		error($config['error']['noaccess']);

	// Find IP address
	$query = prepare(sprintf('SELECT `ip` FROM ``posts_%s`` WHERE `id` = :id', $boardName));
	$query->bindValue(':id', $post);
	$query->execute() or error(db_error($query));
	if (!$ip = $query->fetchColumn())
		error($config['error']['invalidpost']);

	$boards = $global ? listBoards() : array(array('uri' => $boardName));

	$query = '';
	foreach ($boards as $_board) {
		$query .= sprintf("SELECT `thread`, `id`, '%s' AS `board` FROM ``posts_%s`` WHERE `ip` = :ip UNION ALL ", $_board['uri'], $_board['uri']);
	}
	$query = preg_replace('/UNION ALL $/', '', $query);

	$query = prepare($query);
	$query->bindValue(':ip', $ip);
	$query->execute() or error(db_error($query));

	if ($query->rowCount() < 1)
		error($config['error']['invalidpost']);

	imgboard_remove_posts($query->fetchAll(PDO::FETCH_ASSOC), 'Deleted by IP');

	if ($global) {
		$board = false;
	}

	// Record the action
	$cip = cloak_ip($ip);
	modLog("Deleted all posts by IP address: <a href=\"?/IP/$cip\">$cip</a>");

	// Redirect
	header('Location: ?/' . sprintf($config['board_path'], $boardName) . $config['file_index'], true, $config['redirect_http']);
}

// Staff may manage accounts ranked below their own, and themselves. Admin manages everyone.
function imgboard_can_manage_user(array $actor, array $target): bool {
	$rank = (int)($actor['real_type'] ?? $actor['type']);
	return $rank === 40 || (int)$actor['id'] === (int)$target['id'] || (int)$target['type'] < $rank;
}

function mod_user(Context $ctx, $uid) {
	global $mod;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['editusers']) && !(hasPermission($config['mod']['change_password']) && $uid == $mod['id']))
		error($config['error']['noaccess']);

	$query = prepare('SELECT * FROM ``mods`` WHERE `id` = :id');
	$query->bindValue(':id', $uid);
	$query->execute() or error(db_error($query));
	if (!$user = $query->fetch(PDO::FETCH_ASSOC))
		error($config['error']['404']);

	if (!imgboard_can_manage_user($mod, $user))
		error($config['error']['noaccess']);

	// A stolen session must not be enough to take an account over or make a new one.
	if (isset($_POST['password']))
		imgboard_confirm_password();

	if (hasPermission($config['mod']['editusers']) && isset($_POST['password'])) {
		if (isset($_POST['allboards'])) {
			$boards = array('*');
		} else {
			$_boards = listBoards();
			foreach ($_boards as &$board) {
				$board = $board['uri'];
			}

			$boards = [];
			foreach ($_POST as $name => $value) {
				if (preg_match('/^board_(' . $config['board_regex'] . ')$/u', $name, $matches) && in_array($matches[1], $_boards))
					$boards[] = $matches[1];
			}
		}

		if (isset($_POST['delete'])) {
			if (!hasPermission($config['mod']['deleteusers']))
				error($config['error']['noaccess']);

			if (preg_match('/^([a-z]+)(\d+)$/i', $user['username'], $m)) {
				$seq = 'staff_seq_' . strtolower($m[1]);
				imgboard_setting_set($seq, (string)max((int)$m[2], (int)imgboard_setting_get($seq, '0')));
			}

			$query = prepare('DELETE FROM ``mods`` WHERE `id` = :id');
			$query->bindValue(':id', $uid);
			$query->execute() or error(db_error($query));
			imgboard_twostep_delete((int)$uid);

			modLog('Deleted user ' . utf8tohtml($user['username']) . ' <small>(#' . $user['id'] . ')</small>');

			header('Location: ?/' . imgboard_mod_ext('users'), true, $config['redirect_http']);

			return;
		}

		if (isset($_POST['twostep_off']) && $uid != $mod['id'] && imgboard_twostep_on((int)$uid)) {
			imgboard_twostep_delete((int)$uid);
			modLog('Turned off two-step login for ' . utf8tohtml($user['username']) . ' <small>(#' . $user['id'] . ')</small>');
		}

		$query = prepare('UPDATE ``mods`` SET `boards` = :boards WHERE `id` = :id');
		$query->bindValue(':id', $uid);
		$query->bindValue(':boards', implode(',', $boards));
		$query->execute() or error(db_error($query));

		if ($_POST['password'] != '') {
			if (function_exists('imgboard_require_strong_password'))
				imgboard_require_strong_password($_POST['password']);
			list($version, $password) = crypt_password($_POST['password']);

			$query = prepare('UPDATE ``mods`` SET `password` = :password, `version` = :version WHERE `id` = :id');
			$query->bindValue(':id', $uid);
			$query->bindValue(':password', $password);
			$query->bindValue(':version', $version);
			$query->execute() or error(db_error($query));

			modLog('Changed password for ' . utf8tohtml($user['username']) . ' <small>(#' . $user['id'] . ')</small>');

			if ($uid == $mod['id']) {
				login($user['username'], $_POST['password']);
				setCookies();
			}
		}

		if (hasPermission($config['mod']['manageusers']))
			header('Location: ?/' . imgboard_mod_ext('users'), true, $config['redirect_http']);
		else
			header('Location: ?/' . imgboard_mod_ext('dashboard'), true, $config['redirect_http']);

		return;
	}

	if (hasPermission($config['mod']['change_password']) && $uid == $mod['id'] && isset($_POST['password'])) {
		if ($_POST['password'] != '') {
			if (function_exists('imgboard_require_strong_password'))
				imgboard_require_strong_password($_POST['password']);
			list($version, $password) = crypt_password($_POST['password']);

			$query = prepare('UPDATE ``mods`` SET `password` = :password, `version` = :version WHERE `id` = :id');
			$query->bindValue(':id', $uid);
			$query->bindValue(':password', $password);
			$query->bindValue(':version', $version);
			$query->execute() or error(db_error($query));

			modLog('Changed own password');

			login($user['username'], $_POST['password']);
			setCookies();
		}

		if (hasPermission($config['mod']['manageusers']))
			header('Location: ?/' . imgboard_mod_ext('users'), true, $config['redirect_http']);
		else
			header('Location: ?/' . imgboard_mod_ext('dashboard'), true, $config['redirect_http']);

		return;
	}

	if (hasPermission($config['mod']['modlog'])) {
		$query = prepare('SELECT * FROM ``modlogs`` WHERE `mod` = :id ORDER BY `time` DESC LIMIT 5');
		$query->bindValue(':id', $uid);
		$query->execute() or error(db_error($query));
		$log = $query->fetchAll(PDO::FETCH_ASSOC);
	} else {
		$log = [];
	}

	$user['boards'] = explode(',', $user['boards']);

	mod_page(
		_('Edit user'),
		$config['file_mod_user'],
		[
			'user' => $user,
			'logs' => $log,
			'boards' => listBoards(),
			'twostep_on' => imgboard_twostep_on((int)$user['id']),
			'token' => make_secure_link_token('users/' . $user['id'])
		],
		$mod
	);
}

function mod_user_new(Context $ctx) {
	global $pdo, $config, $mod;

	if (!hasPermission($config['mod']['createusers']))
		error($config['error']['noaccess']);

	if (isset($_POST['password'], $_POST['type'])) {
		imgboard_confirm_password();
		if ($_POST['password'] == '')
			error(sprintf($config['error']['required'], 'password'));

		if (isset($_POST['allboards'])) {
			$boards = array('*');
		} else {
			$_boards = listBoards();
			foreach ($_boards as &$board) {
				$board = $board['uri'];
			}

			$boards = [];
			foreach ($_POST as $name => $value) {
				if (preg_match('/^board_(' . $config['board_regex'] . ')$/u', $name, $matches) && in_array($matches[1], $_boards))
					$boards[] = $matches[1];
			}
		}

		$type = (int)$_POST['type'];
		if (!isset($config['mod']['groups'][$type]) || $type == DISABLED)
			error(sprintf($config['error']['invalidfield'], 'type'));

		// Imgboard: only the owner (Admin, 40) may create a Manager (30) or hand over the Admin role.
		if ($type >= 30 && (int)($mod['real_type'] ?? $mod['type'] ?? 0) !== 40)
			error('Only the Admin can appoint a Manager or hand over the Admin role.');
		if (!imgboard_may_give_role($mod, $type))
			error('You can only give roles below your own.');

		if (function_exists('imgboard_require_strong_password'))
			imgboard_require_strong_password($_POST['password']);
		list($version, $password) = crypt_password($_POST['password']);

		$role = $config['mod']['groups'][$type];

		// A creator may name the account themselves; a blank field falls back
		// to the auto-assigned role preset (e.g. admin1, mod2).
		$custom = isset($_POST['username']) ? trim($_POST['username']) : '';
		if ($custom !== '') {
			if (mb_strlen($custom) > 30 || preg_match('/[\x00-\x1f\x7f]/', $custom))
				error(sprintf($config['error']['invalidfield'], 'username'));

			$check = prepare("SELECT 1 FROM ``mods`` WHERE BINARY `username` = :username LIMIT 1");
			$check->bindValue(':username', $custom);
			$check->execute() or error(db_error($check));
			if ($check->fetchColumn())
				error(_('That username is already taken.'));

			$username = $custom;
		} else {
			$seq = 'staff_seq_' . strtolower($role);
			$names = query("SELECT `username` FROM ``mods``") or error(db_error());
			list($username, $number) = imgboard_next_staff_name($role, $names->fetchAll(PDO::FETCH_COLUMN), (int)imgboard_setting_get($seq, '0'));
			imgboard_setting_set($seq, (string)$number);
		}

		$query = prepare('INSERT INTO ``mods`` VALUES (NULL, :username, :password, :version, :type, :boards)');
		$query->bindValue(':username', $username);
		$query->bindValue(':password', $password);
		$query->bindValue(':version', $version);
		$query->bindValue(':type', $type);
		$query->bindValue(':boards', implode(',', $boards));
		$query->execute() or error(db_error($query));

		$userID = $pdo->lastInsertId();

		// There is only one Admin: whoever had the role becomes a Manager.
		if (function_exists('imgboard_enforce_singleton_role'))
			imgboard_enforce_singleton_role($type, (int)$userID);

		modLog('Created a new user: ' . utf8tohtml($username) . ' <small>(#' . $userID . ')</small>');

		header('Location: ?/users/created/' . $userID, true, $config['redirect_http']);
		return;
	}

	mod_page(
		_('New user'),
		$config['file_mod_user'],
		[
			'new' => true,
			'boards' => listBoards(),
			'token' => make_secure_link_token('users/new')
		],
		$mod
	);
}


function mod_users(Context $ctx, $created_id = null) {
	global $mod;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['manageusers']))
		error($config['error']['noaccess']);

	// NOTE: qualify the correlated `id` as ``mods``.`id`. ``modlogs`` gained its
	// own `id` column (surrogate key for modlog editing), so an unqualified `id`
	// in these subqueries now binds to ``modlogs``.`id` and the per-user lookup
	// matches the wrong rows (every user showed the same "last action").
	$query = query("SELECT
		*,
		(SELECT `time` FROM ``modlogs`` WHERE ``modlogs``.`mod` = ``mods``.`id` ORDER BY `time` DESC LIMIT 1) AS `last`,
		(SELECT `text` FROM ``modlogs`` WHERE ``modlogs``.`mod` = ``mods``.`id` ORDER BY `time` DESC LIMIT 1) AS `action`
		FROM ``mods`` ORDER BY `type` DESC,`id`") or error(db_error());
	$users = $query->fetchAll(PDO::FETCH_ASSOC);

	foreach ($users as &$user) {
		$user['promote_token'] = make_secure_link_token("users/{$user['id']}/promote");
		$user['demote_token'] = make_secure_link_token("users/{$user['id']}/demote");
		$user['twostep'] = imgboard_twostep_on((int)$user['id']);
		$user['seen'] = (int)imgboard_setting_get('seen_' . $user['id'], '0');
	}

	mod_page(sprintf('%s (%d)', _('Manage users'), count($users)), $config['file_mod_users'], [
		'users' => $users,
		'created_id' => $created_id,
		'end_token' => make_secure_link_token('users/end-sessions'),
	], $mod);
}

// Log out every staff member except the one asking.
function mod_end_sessions(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');
	if (!hasPermission($config['mod']['site_settings']))
		error($config['error']['noaccess']);
	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		imgboard_confirm_password();
		// A Manager does not log out the Admin.
		$query = query('SELECT `id` FROM ``mods`` WHERE `id` != ' . (int)$mod['id'] . ' AND `type` <= ' . (int)($mod['real_type'] ?? $mod['type'])) or error(db_error());
		foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $id) imgboard_setting_set('logout_' . $id, (string)time());
		modLog('Logged out all other staff');
	}
	header('Location: ?/' . imgboard_mod_ext('users'), true, $config['redirect_http']);
}

function mod_user_promote(Context $ctx, $uid, $action) {
	$config = $ctx->get('config');
	$actor = $GLOBALS['mod'] ?? null; // the logged-in mod ($mod is reused below for the target)

	if (!hasPermission($config['mod']['promoteusers']))
		error($config['error']['noaccess']);

	$query = prepare("SELECT `id`, `type`, `username` FROM ``mods`` WHERE `id` = :id");
	$query->bindValue(':id', $uid);
	$query->execute() or error(db_error($query));

	if (!$mod = $query->fetch(PDO::FETCH_ASSOC))
		error($config['error']['404']);

	if (!$actor || !imgboard_can_manage_user($actor, $mod))
		error($config['error']['noaccess']);

	$new_group = false;

	$groups = $config['mod']['groups'];
	if ($action == 'demote')
		$groups = array_reverse($groups, true);

	foreach ($groups as $group_value => $group_name) {
		if ($action == 'promote' && $group_value > $mod['type']) {
			$new_group = $group_value;
			break;
		} elseif ($action == 'demote' && $group_value < $mod['type']) {
			$new_group = $group_value;
			break;
		}
	}

	if ($new_group === false || $new_group == DISABLED)
		error(_('Impossible to promote/demote user.'));

	// Imgboard: only the owner (Admin, 40) may appoint a Manager (30) or hand over the Admin role.
	if ($new_group >= 30 && (int)($actor['real_type'] ?? $actor['type'] ?? 0) !== 40)
		error('Only the Admin can appoint a Manager or hand over the Admin role.');
	if (!imgboard_may_give_role($actor, (int)$new_group))
		error('You can only give roles below your own.');

	$query = prepare("UPDATE ``mods`` SET `type` = :group_value WHERE `id` = :id");
	$query->bindValue(':id', $uid);
	$query->bindValue(':group_value', $new_group);
	$query->execute() or error(db_error($query));

	// There is only one Admin: whoever had the role becomes a Manager.
	if (function_exists('imgboard_enforce_singleton_role'))
		imgboard_enforce_singleton_role($new_group, (int)$uid);

	modLog(($action == 'promote' ? 'Promoted' : 'Demoted') . ' user "' .
		utf8tohtml($mod['username']) . '" to ' . $config['mod']['groups'][$new_group]);

	header('Location: ?/' . imgboard_mod_ext('users'), true, $config['redirect_http']);
}

function mod_pm(Context $ctx, $id, $reply = false) {
	global $mod, $config;

	if ($reply && !hasPermission($config['mod']['create_pm']))
		error($config['error']['noaccess']);

	$query = prepare("SELECT ``mods``.`username`, `mods_to`.`username` AS `to_username`, ``pms``.* FROM ``pms`` LEFT JOIN ``mods`` ON ``mods``.`id` = `sender` LEFT JOIN ``mods`` AS `mods_to` ON `mods_to`.`id` = `to` WHERE ``pms``.`id` = :id");
	$query->bindValue(':id', $id);
	$query->execute() or error(db_error($query));

	if ((!$pm = $query->fetch(PDO::FETCH_ASSOC)) || ($pm['to'] != $mod['id'] && !hasPermission($config['mod']['master_pm'])))
		error($config['error']['404']);

	if (function_exists('imgboard_pm_decrypt'))
		$pm['message'] = imgboard_pm_decrypt($pm['message']);

	if (isset($_POST['delete'])) {
		$query = prepare("DELETE FROM ``pms`` WHERE `id` = :id");
		$query->bindValue(':id', $id);
		$query->execute() or error(db_error($query));

		$cache = $ctx->get(CacheDriver::class);
		$cache->delete('pm_unread_' . $mod['id']);
		$cache->delete('pm_unreadcount_' . $mod['id']);

		// Return to the inbox, not the dashboard, after deleting a message.
		header('Location: ?/' . imgboard_mod_ext('inbox'), true, $config['redirect_http']);
		return;
	}

	if ($pm['unread'] && $pm['to'] == $mod['id']) {
		$query = prepare("UPDATE ``pms`` SET `unread` = 0 WHERE `id` = :id");
		$query->bindValue(':id', $id);
		$query->execute() or error(db_error($query));

		$cache = $ctx->get(CacheDriver::class);
		$cache->delete('pm_unread_' . $mod['id']);
		$cache->delete('pm_unreadcount_' . $mod['id']);
		// No mod-log entry for reading a PM: who-read-what is too invasive to record.
	}

	if ($reply) {
		if (!$pm['to_username'])
			error($config['error']['404']); // deleted?

		mod_page(
			sprintf('%s %s', _('New PM for'), $pm['to_username']),
			$config['file_mod_new_pm'],
			[
				'username' => $pm['username'],
				'id' => $pm['sender'],
				'message' => quote($pm['message']),
				'token' => make_secure_link_token('new_PM/' . $pm['username'])
			],
			$mod
		);
	} else {
		$pm['token'] = make_secure_link_token('PM/' . $id);
		mod_page(sprintf('%s &ndash; #%d', _('Private message'), $id), $config['file_mod_pm'], $pm, $mod);
	}
}

function mod_inbox(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');

	// Bulk actions on selected messages. Every id is scoped to `to` = this mod, so a
	// request can never touch another staff member's inbox even with forged ids.
	if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['delete_selected']) || isset($_POST['markread_selected']))) {
		$ids = isset($_POST['pms']) && is_array($_POST['pms']) ? $_POST['pms'] : [];
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($v) => $v > 0)));

		if ($ids) {
			$in = implode(',', array_fill(0, count($ids), '?'));
			if (isset($_POST['delete_selected'])) {
				$query = prepare("DELETE FROM ``pms`` WHERE `to` = ? AND `id` IN ($in)");
			} else {
				$query = prepare("UPDATE ``pms`` SET `unread` = 0 WHERE `to` = ? AND `id` IN ($in)");
			}
			$query->bindValue(1, $mod['id'], PDO::PARAM_INT);
			foreach ($ids as $i => $pmid) {
				$query->bindValue($i + 2, $pmid, PDO::PARAM_INT);
			}
			$query->execute() or error(db_error($query));

			$cache = $ctx->get(CacheDriver::class);
			$cache->delete('pm_unread_' . $mod['id']);
			$cache->delete('pm_unreadcount_' . $mod['id']);

			modLog(isset($_POST['delete_selected'])
				? 'Deleted ' . count($ids) . ' PM(s) from the inbox'
				: 'Marked ' . count($ids) . ' PM(s) as read');
		}

		// Stay on the inbox.
		header('Location: ?/' . imgboard_mod_ext('inbox'), true, $config['redirect_http']);
		return;
	}

	$query = prepare('SELECT `unread`,``pms``.`id`, `time`, `sender`, `to`, `message`, `username` FROM ``pms`` LEFT JOIN ``mods`` ON ``mods``.`id` = `sender` WHERE `to` = :mod ORDER BY `unread` DESC, `time` DESC');
	$query->bindValue(':mod', $mod['id']);
	$query->execute() or error(db_error($query));
	$messages = $query->fetchAll(PDO::FETCH_ASSOC);

	$query = prepare('SELECT COUNT(*) FROM ``pms`` WHERE `to` = :mod AND `unread` = 1');
	$query->bindValue(':mod', $mod['id']);
	$query->execute() or error(db_error($query));
	$unread = $query->fetchColumn();

	foreach ($messages as &$message) {
		if (function_exists('imgboard_pm_decrypt'))
			$message['message'] = imgboard_pm_decrypt($message['message']);
		$message['snippet'] = pm_snippet($message['message']);
	}

	mod_page(
		sprintf('%s (%s)', _('PM inbox'), count($messages) > 0 ? $unread . ' unread' : 'empty'),
		$config['file_mod_inbox'],
		[
			'messages' => $messages,
			'unread' => $unread,
			'token' => make_secure_link_token('inbox'),
			'can_pm' => hasPermission($config['mod']['create_pm'])
		],
		$mod
	);
}


function mod_new_pm(Context $ctx, $username) {
	global $mod;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['create_pm']))
		error($config['error']['noaccess']);

	$query = prepare("SELECT `id` FROM ``mods`` WHERE `username` = :username");
	$query->bindValue(':username', $username);
	$query->execute() or error(db_error($query));
	if (!$id = $query->fetchColumn()) {
		// Old style ?/PM: by user ID
		$query = prepare("SELECT `username` FROM ``mods`` WHERE `id` = :username");
		$query->bindValue(':username', $username);
		$query->execute() or error(db_error($query));
		if ($username = $query->fetchColumn())
			header('Location: ?/new_PM/' . $username, true, $config['redirect_http']);
		else
			error($config['error']['404']);
	}

	if (isset($_POST['message'])) {
		$_POST['message'] = escape_markup_modifiers($_POST['message']);
		markup($_POST['message']);

		$query = prepare("INSERT INTO ``pms`` VALUES (NULL, :me, :id, :message, :time, 1)");
		$query->bindValue(':me', $mod['id']);
		$query->bindValue(':id', $id);
		$query->bindValue(':message', function_exists('imgboard_pm_encrypt') ? imgboard_pm_encrypt($_POST['message']) : $_POST['message']);
		$query->bindValue(':time', time());
		$query->execute() or error(db_error($query));

		$cache = $ctx->get(CacheDriver::class);

		$cache->delete('pm_unread_' . $id);
		$cache->delete('pm_unreadcount_' . $id);

		modLog('Sent a PM to ' . utf8tohtml($username));

		header('Location: ?/' . imgboard_mod_ext('dashboard'), true, $config['redirect_http']);
	}

	mod_page(
		sprintf('%s %s', _('New PM for'), $username),
		$config['file_mod_new_pm'],
		[
			'username' => $username,
			'id' => $id,
			'token' => make_secure_link_token('new_PM/' . $username)
		],
		$mod
	);
}

function mod_rebuild(Context $ctx) {
	global $twig, $mod;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['rebuild']))
		error($config['error']['noaccess']);

	$cache = $ctx->get(CacheDriver::class);

	if (isset($_POST['rebuild'])) {
		@set_time_limit($config['mod']['rebuild_timelimit']);

		$log = [];
		$boards = listBoards();
		$rebuilt_scripts = [];

		if (isset($_POST['rebuild_cache'])) {
			if ($config['cache']['enabled']) {
				$log[] = 'Flushing cache';
				$cache->flush();
			}

			$log[] = 'Clearing template cache';
			load_twig();
			$twig->getCache()->clear();
		}

		if (isset($_POST['rebuild_themes'])) {
			$log[] = 'Regenerating theme files';
			Vichan\Functions\Theme\rebuild_themes('all');
		}

		if (isset($_POST['rebuild_javascript'])) {
			$log[] = 'Rebuilding <strong>' . $config['file_script'] . '</strong>';
			buildJavascript();
			$rebuilt_scripts[] = $config['file_script'];
		}

		foreach ($boards as $board) {
			if (!(isset($_POST['boards_all']) || isset($_POST['board_' . $board['uri']])))
				continue;

			openBoard($board['uri']);
			$config['try_smarter'] = false;

			if (isset($_POST['rebuild_index'])) {
				buildIndex();
				$log[] = '<strong>' . sprintf($config['board_abbreviation'], $board['uri']) . '</strong>: Creating index pages';
			}

			if (isset($_POST['rebuild_javascript']) && !in_array($config['file_script'], $rebuilt_scripts)) {
				$log[] = '<strong>' . sprintf($config['board_abbreviation'], $board['uri']) . '</strong>: Rebuilding <strong>' . $config['file_script'] . '</strong>';
				buildJavascript();
				$rebuilt_scripts[] = $config['file_script'];
			}

			if (isset($_POST['rebuild_thread'])) {
				$query = query(sprintf("SELECT `id` FROM ``posts_%s`` WHERE `thread` IS NULL", $board['uri'])) or error(db_error());
				while ($post = $query->fetch(PDO::FETCH_ASSOC)) {
					$log[] = '<strong>' . sprintf($config['board_abbreviation'], $board['uri']) . '</strong>: Rebuilding thread #' . $post['id'];
					buildThread($post['id']);
				}
			}
		}

		mod_page(_('Rebuild'), $config['file_mod_rebuilt'], [ 'logs' => $log ], $mod);
		return;
	}

	mod_page(
		_('Rebuild'),
		$config['file_mod_rebuild'],
		[
			'boards' => listBoards(),
			'token' => make_secure_link_token('rebuild')
		],
		$mod
	);
}

function mod_reports(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['reports']))
		error($config['error']['noaccess']);

	$query = prepare("SELECT * FROM ``reports`` ORDER BY `time` DESC LIMIT :limit");
	$query->bindValue(':limit', $config['mod']['recent_reports'], PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
	$reports = $query->fetchAll(PDO::FETCH_ASSOC);

	$report_queries = [];
	foreach ($reports as $report) {
		if (!isset($report_queries[$report['board']]))
			$report_queries[$report['board']] = [];
		$report_queries[$report['board']][] = $report['post'];
	}

	$report_posts = [];
	foreach ($report_queries as $board => $posts) {
		$report_posts[$board] = [];

		$query = query(sprintf('SELECT * FROM ``posts_%s`` WHERE `id` = ' . implode(' OR `id` = ', array_map('intval', $posts)), $board)) or error(db_error());
		while ($post = $query->fetch(PDO::FETCH_ASSOC)) {
			$report_posts[$board][$post['id']] = $post;
		}
	}

	$count = 0;
	$body = '';
	foreach ($reports as $report) {
		if (!isset($report_posts[$report['board']][$report['post']])) {
			// // Invalid report (post has since been deleted)
			$query = prepare("DELETE FROM ``reports`` WHERE `post` = :id AND `board` = :board");
			$query->bindValue(':id', $report['post'], PDO::PARAM_INT);
			$query->bindValue(':board', $report['board']);
			$query->execute() or error(db_error($query));
			continue;
		}

		openBoard($report['board']);

		$post = &$report_posts[$report['board']][$report['post']];

		if (!$post['thread']) {
			// Still need to fix this:
			$po = new Thread($post, '?/', $mod, false);
		} else {
			$po = new Post($post, '?/', $mod);
		}

		// a little messy and inefficient
		$append_html = Element($config['file_mod_report'], array(
			'report' => $report,
			'config' => $config,
			'mod' => $mod,
			'pm' => create_pm_header(),
			'token' => make_secure_link_token('reports/' . $report['id'] . '/dismiss'),
			'token_all' => make_secure_link_token('reports/' . $report['id'] . '/dismiss&all'),
			'token_post' => make_secure_link_token('reports/'. $report['id'] . '/dismiss&post'),
		));

		// Bug fix for https://github.com/savetheinternet/Tinyboard/issues/21
		$po->body = truncate($po->body, $po->link(), $config['body_truncate'] - substr_count($append_html, '<br>'));

		if (mb_strlen($po->body) + mb_strlen($append_html) > $config['body_truncate_char']) {
			// still too long; temporarily increase limit in the config
			$__old_body_truncate_char = $config['body_truncate_char'];
			$config['body_truncate_char'] = mb_strlen($po->body) + mb_strlen($append_html);
		}

		$po->body .= $append_html;

		$body .= $po->build(true) . '<hr>';

		if (isset($__old_body_truncate_char))
			$config['body_truncate_char'] = $__old_body_truncate_char;

		$count++;
	}

	// Imgboard: surface pending ban appeals here, under the Report queue.
	if (!empty($config['ban_appeals']) && hasPermission($config['mod']['view_ban_appeals'] ?? 20)) {
		$appeal_count = 0;
		try { if ($aq = query('SELECT COUNT(*) FROM ``ban_appeals`` WHERE `denied` != 1')) { $appeal_count = (int)$aq->fetchColumn(); } } catch (\Throwable $e) {}
		if ($appeal_count > 0) {
			$body = '<div class="ban-appeals-banner" style="margin:6px 0;padding:8px 12px;background:#ffe9a8;border:1px solid #d9a600;border-radius:4px;">'
				. '&#9878; <a href="?/ban-appeals"><strong>Ban appeals (' . $appeal_count . ')</strong></a> awaiting review.</div>' . $body;
		}
	}

	mod_page(
		sprintf('%s (%d)', _('Report queue'), $count),
		$config['file_mod_reports'],
		[
			'reports' => $body,
			'count' => $count
		],
		$mod
	);
}

// Drop everything one address reported, on the boards this staff member looks after.
function imgboard_drop_reports_by(string $ip): void {
	global $mod, $pdo;
	$boards = in_array('*', $mod['boards']) ? '' : ' AND `board` IN (' . implode(',', array_map([$pdo, 'quote'], $mod['boards'])) . ')';
	$query = prepare('DELETE FROM ``reports`` WHERE `ip` = :ip' . $boards);
	$query->bindValue(':ip', $ip);
	$query->execute() or error(db_error($query));
}

// Ban whoever sent a report, and drop everything else they reported.
function mod_report_ban(Context $ctx, $id) {
	global $mod;
	$config = $ctx->get('config');

	$query = prepare('SELECT `post`, `board`, `ip` FROM ``reports`` WHERE `id` = :id');
	$query->bindValue(':id', $id, PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
	$report = $query->fetch(PDO::FETCH_ASSOC) ?: error($config['error']['404']);
	if (!hasPermission($config['mod']['ban'], $report['board']) || !hasPermission($config['mod']['reports'], $report['board']))
		error($config['error']['noaccess']);
	$can_special = hasPermission($config['mod']['ban_special'], $report['board']);

	if (!isset($_POST['reason'], $_POST['length'], $_POST['board'])) {
		mod_page('Ban reporter', $config['file_mod_ban_form'], [
			'fp_action'   => '?/reports/' . (int)$id . '/ban',
			'reason'      => 'False reports',
			'boards'      => listBoards(),
			'reasons'     => $config['premade_ban_reasons'],
			'token'       => make_secure_link_token('reports/' . (int)$id . '/ban'),
			'can_special' => $can_special,
		], $mod);
		return;
	}

	$scope = $_POST['board'] == '*' ? false : $_POST['board'];
	imgboard_require_ban_scope($scope);
	$ban_id = Bans::new_ban($report['ip'], $_POST['reason'], $_POST['length'], $scope);
	imgboard_ban_note_set($ban_id, ($_POST['note'] ?? '') !== '' ? $_POST['note'] : "Reported /{$report['board']}/{$report['post']}");
	if ($can_special && isset($_POST['ban_type'])) imgboard_ban_set_type((int)$ban_id, (string)$_POST['ban_type']);
	imgboard_drop_reports_by($report['ip']);
	header('Location: ?/' . imgboard_mod_ext('reports'), true, $config['redirect_http']);
}

// The bar for ticked posts on a board or in a thread (js/mod/ticked.js).
function mod_ticked_posts(Context $ctx, $uri) {
	global $board, $mod;
	$config = $ctx->get('config');

	if (!openBoard($uri)) error($config['error']['noboard']);
	$index = '?/' . sprintf($config['board_path'], $uri) . $config['file_index'];
	if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
		header('Location: ' . $index, true, $config['redirect_http']);
		return;
	}

	$do = (string)($_POST['do'] ?? '');
	$needs = [
		'delete' => ['delete'], 'files' => ['deletefile'], 'spoiler' => ['spoilerimage'], 'theirs' => ['deletebyip'],
		'ban' => ['ban'], 'bandelete' => ['ban', 'bandelete'],
	][$do] ?? error($config['error']['bot']);
	foreach ($needs as $permission)
		if (!hasPermission($config['mod'][$permission], $uri)) error($config['error']['noaccess']);

	$ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['posts'] ?? ''))), fn($id) => $id > 0)));
	if (!$ids) error('Tick at least one post first.');
	if (count($ids) > 100) error('That is more than 100 posts. Do them in smaller groups.');
	$query = query(sprintf('SELECT * FROM ``posts_%s`` WHERE `id` IN (%s) ORDER BY `id`', $uri, implode(',', $ids))) or error(db_error());
	$posts = $query->fetchAll(PDO::FETCH_ASSOC) ?: error($config['error']['invalidpost']);
	$list = '#' . implode(', #', array_column($posts, 'id'));
	$row = fn(array $post) => [ 'board' => $uri, 'id' => $post['id'], 'thread' => $post['thread'] ];

	if ($do === 'ban' || $do === 'bandelete') {
		$reason = trim((string)($_POST['reason'] ?? ''));
		if ($reason === '') error('Write a reason for the ban.');
		$scope = hasPermission($config['mod']['ban'], '*') ? false : $uri;
		$banned = [];
		foreach ($posts as $post) {
			if (isset($banned[$post['ip']])) continue;
			$banned[$post['ip']] = true;
			$snap = false;
			if ($config['ban_show_post']) {
				$snap = [ 'board' => $uri, 'had_file' => (int)$post['num_files'] > 0 ] + $post;
				unset($snap['files']);
			}
			Bans::new_ban($post['ip'], $reason, trim((string)($_POST['length'] ?? '')), $scope, false, $snap, $post);
		}
	}

	if ($do === 'delete' || $do === 'bandelete') {
		imgboard_remove_posts(array_map($row, $posts), $reason ?? null, $do === 'bandelete');
		modLog("Deleted posts $list", $uri);
	} elseif ($do === 'theirs') {
		$rows = [];
		foreach ($posts as $post) {
			$query = prepare(sprintf('SELECT `id`, `thread` FROM ``posts_%s`` WHERE `thread` = :thread AND `ip` = :ip', $uri));
			$query->bindValue(':thread', $post['thread'] ?: $post['id'], PDO::PARAM_INT);
			$query->bindValue(':ip', $post['ip']);
			$query->execute() or error(db_error($query));
			foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $reply) $rows[$reply['id']] = $row($reply);
		}
		if (!$rows) error('They have no replies in that thread.');
		imgboard_remove_posts($rows, 'All their replies in the thread');
		modLog('Deleted ' . count($rows) . " replies by the posters of $list in the same thread", $uri);
	} elseif ($do === 'files' || $do === 'spoiler') {
		$threads = [];
		foreach ($posts as $post) {
			$changed = 0;
			if ($do === 'spoiler') $changed = imgboard_spoiler_files($uri, $post);
			else foreach (json_decode((string)$post['files']) ?: [] as $i => $file) {
				if ($file->file === 'deleted') continue;
				deleteFile($post['id'], false, $i);
				$changed++;
			}
			if ($changed) $threads[$post['thread'] ?: $post['id']] = true;
		}
		if (!$threads) error('None of those posts has a file to change.');
		foreach (array_keys($threads) as $thread) buildThread($thread);
		buildIndex();
		Vichan\Functions\Theme\rebuild_themes('post-delete', $uri);
		modLog(($do === 'files' ? 'Deleted the files of' : 'Spoilered the files of') . " posts $list", $uri);
	}

	// Back to the thread they were in, if it is still there.
	openBoard($uri);
	$query = prepare(sprintf('SELECT `id`, `thread`, `slug` FROM ``posts_%s`` WHERE `id` = :id AND `thread` IS NULL', $uri));
	$query->bindValue(':id', (int)($_POST['thread'] ?? 0), PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
	$thread = $query->fetch(PDO::FETCH_ASSOC);
	header('Location: ' . ($thread ? '?/' . $board['dir'] . $config['dir']['res'] . link_for($thread) : $index), true, $config['redirect_http']);
}

function mod_report_dismiss(Context $ctx, $id, $action) {
	$config = $ctx->get('config');

	$query = prepare("SELECT `post`, `board`, `ip` FROM ``reports`` WHERE `id` = :id");
	$query->bindValue(':id', $id);
	$query->execute() or error(db_error($query));
	if ($report = $query->fetch(PDO::FETCH_ASSOC)) {
		$ip = $report['ip'];
		$board = $report['board'];
		$post = $report['post'];
	} else
		error($config['error']['404']);

	switch($action){
		case '&post':
			if (!hasPermission($config['mod']['report_dismiss_post'], $board))
				error($config['error']['noaccess']);

			$query = prepare("DELETE FROM ``reports`` WHERE `post` = :post AND `board` = :board");
			$query->bindValue(':post', $post);
			$query->bindValue(':board', $board);
			modLog("Dismissed all reports for post #{$post}", $board);
			break;
		case '&all':
			if (!hasPermission($config['mod']['report_dismiss_ip'], $board))
				error($config['error']['noaccess']);

			imgboard_drop_reports_by($ip);
			$query = null;
			$cip = cloak_ip($ip);
			modLog("Dismissed all reports by <a href=\"?/IP/$cip\">$cip</a>");
			break;
		case '':
		default:
			if (!hasPermission($config['mod']['report_dismiss'], $board))
				error($config['error']['noaccess']);

			$query = prepare("DELETE FROM ``reports`` WHERE `id` = :id");
			$query->bindValue(':id', $id);
			modLog("Dismissed a report for post #{$post}", $board);
			break;
	}
	if ($query) $query->execute() or error(db_error($query));

	header('Location: ?/' . imgboard_mod_ext('reports'), true, $config['redirect_http']);
}

function mod_recent_posts(Context $ctx, $lim) {
	global $mod, $pdo;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['recent']))
		error($config['error']['noaccess']);

	$limit = (is_numeric($lim))? $lim : 25;
	$last_time = (isset($_GET['last']) && is_numeric($_GET['last'])) ? $_GET['last'] : 0;

	$mod_boards = [];
	$boards = listBoards();

	//if not all boards
	if ($mod['boards'][0]!='*') {
		foreach ($boards as $board) {
			if (in_array($board['uri'], $mod['boards']))
				$mod_boards[] = $board;
		}
	} else {
		$mod_boards = $boards;
	}

	if (!$mod_boards)
		error($config['error']['noboard']);

	// Manually build an SQL query
	$query = 'SELECT * FROM (';
	foreach ($mod_boards as $board) {
		$query .= sprintf('SELECT *, %s AS `board` FROM ``posts_%s`` UNION ALL ', $pdo->quote($board['uri']), $board['uri']);
	}
	// Remove the last "UNION ALL" separator and complete the query
	$query = preg_replace('/UNION ALL $/', ') AS `all_posts` WHERE (`time` < :last_time OR NOT :last_time) ORDER BY `time` DESC LIMIT ' . $limit, $query);
	$query = prepare($query);
	$query->bindValue(':last_time', $last_time);
	$query->execute() or error(db_error($query));
	$posts = $query->fetchAll(PDO::FETCH_ASSOC);

	foreach ($posts as &$post) {
		openBoard($post['board']);
		if (!$post['thread']) {
			// Still need to fix this:
			$po = new Thread($post, '?/', $mod, false);
			$post['built'] = $po->build(true);
		} else {
			$po = new Post($post, '?/', $mod);
			$post['built'] = $po->build(true);
		}
		$last_time = $post['time'];
	}

	echo mod_page(
		_('Recent posts'),
		$config['file_mod_recent_posts'],
		[
			'posts' => $posts,
			'limit' => $limit,
			'last_time' => $last_time
		],
		$mod
	);
}

// Replace links and embedded media in an archived post body with inert placeholders.
// A deleted/rejected post may point at illegal content, so the Deleted posts view must
// never show a live link or embed -- only the surrounding text plus a placeholder.
function imgboard_archive_neutralize_body(string $html): string {
	if ($html === '') return $html;
	$html = preg_replace('~<a\b[^>]*>.*?</a>~is', '<span class="unimportant">[link removed]</span>', $html);
	$html = preg_replace('~<(iframe|video|audio|object)\b[^>]*>.*?</\1>~is', '<span class="unimportant">[embed removed]</span>', $html);
	$html = preg_replace('~<(img|source|embed|track)\b[^>]*/?>~is', '<span class="unimportant">[embed removed]</span>', $html);
	return $html === null ? '' : $html;
}

function mod_view_deleted(Context $ctx, $page_no = 1) {
	global $mod;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['view_deleted']))
		error($config['error']['noaccess']);

	if (!is_numeric($page_no) || $page_no < 1)
		$page_no = 1;

	$per_page = 50;

	// Scope to the boards this mod may moderate: a board-restricted mod must not read
	// archived names/tripcodes/bodies from boards they can't access.
	$boards = array_values(array_filter(listBoards(),
		fn($b) => hasPermission($config['mod']['view_deleted'], $b['uri'])));
	if (!$boards)
		error($config['error']['noaccess']);
	$allowed = array_map(fn($b) => $b['uri'], $boards);

	// Optional board filter, constrained to the allowed set.
	$board_filter = (isset($_GET['board']) && in_array($_GET['board'], $allowed, true))
		? $_GET['board'] : false;

	// Always restrict to the allowed boards (plus the optional single-board filter).
	$scope = $board_filter ? [$board_filter] : $allowed;
	$ph = [];
	$params = [];
	foreach ($scope as $i => $uri) { $ph[] = ":b$i"; $params[":b$i"] = $uri; }
	$where = 'WHERE `board` IN (' . implode(',', $ph) . ')';

	$count_q = prepare("SELECT COUNT(*) FROM ``deleted_posts`` $where");
	foreach ($params as $k => $v) $count_q->bindValue($k, $v);
	$count_q->execute() or error(db_error($count_q));
	$total = (int)$count_q->fetchColumn();

	$pages = max(1, (int)ceil($total / $per_page));
	if ($page_no > $pages)
		$page_no = $pages;
	$offset = ($page_no - 1) * $per_page;

	$q = prepare("SELECT * FROM ``deleted_posts`` $where ORDER BY `deleted_at` DESC, `id` DESC LIMIT :offset, :limit");
	foreach ($params as $k => $v) $q->bindValue($k, $v);
	$q->bindValue(':offset', $offset, PDO::PARAM_INT);
	$q->bindValue(':limit', $per_page, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	$entries = $q->fetchAll(PDO::FETCH_ASSOC);

	// Neutralise links and embeds in the archived body. A rejected/deleted post can point
	// at illegal content, so staff see an inert placeholder, never a live/clickable link or
	// an embedded media element. Text is kept; files already archive as "deleted".
	foreach ($entries as &$e) { $e['body'] = imgboard_archive_neutralize_body((string)($e['body'] ?? '')); }
	unset($e);

	echo mod_page(
		_('Deleted posts'),
		$config['file_mod_deleted_posts'],
		[
			'entries' => $entries,
			'board_filter' => $board_filter,
			'page_no' => $page_no,
			'pages' => $pages,
			'total' => $total,
			'boards' => $boards,
		],
		$mod
	);
}

// Admin only: every private message, to or from anyone. Bodies are decrypted only
// here (an authorised rank); lower ranks never reach this page. Opening a single message
// still goes through ?/PM/<id>, governed by master_pm.
function mod_view_all_pms(Context $ctx, $page_no = 1) {
	global $mod;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['view_all_pms']))
		error($config['error']['noaccess']);

	if (!is_numeric($page_no) || $page_no < 1)
		$page_no = 1;

	$per_page = 50;

	$total = (int)query("SELECT COUNT(*) FROM ``pms``")->fetchColumn();
	$pages = max(1, (int)ceil($total / $per_page));
	if ($page_no > $pages)
		$page_no = $pages;
	$offset = ($page_no - 1) * $per_page;

	$q = prepare("SELECT ``pms``.`id`, ``pms``.`time`, ``pms``.`unread`, ``pms``.`message`, `s`.`username` AS `from_username`, `r`.`username` AS `to_username` FROM ``pms`` LEFT JOIN ``mods`` AS `s` ON `s`.`id` = ``pms``.`sender` LEFT JOIN ``mods`` AS `r` ON `r`.`id` = ``pms``.`to` ORDER BY ``pms``.`id` DESC LIMIT :offset, :limit");
	$q->bindValue(':offset', $offset, PDO::PARAM_INT);
	$q->bindValue(':limit', $per_page, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	$messages = $q->fetchAll(PDO::FETCH_ASSOC);

	foreach ($messages as &$m) {
		if (function_exists('imgboard_pm_decrypt'))
			$m['message'] = imgboard_pm_decrypt($m['message']);
		$m['snippet'] = pm_snippet($m['message']);
	}
	unset($m);

	mod_page(
		sprintf('%s (%d)', _('All private messages'), $total),
		$config['file_mod_pms_all'],
		[
			'messages' => $messages,
			'page_no' => $page_no,
			'pages' => $pages,
			'total' => $total,
		],
		$mod
	);
}

function mod_config(Context $ctx, $board_config = false) {
	global $mod, $board;
	$config = $ctx->get('config');

	if ($board_config && !openBoard($board_config))
		error($config['error']['noboard']);

	elseif ($board_config && is_file($board_config . '/config.php')) {
		include $board_config . '/config.php';
	}

	if (!hasPermission($config['mod']['edit_config'], $board_config))
		error($config['error']['noaccess']);

	if ($_SERVER['REQUEST_METHOD'] === 'POST')
		imgboard_confirm_password();

	$config_file = $board_config ? $board['dir'] . 'config.php' : 'inc/secrets.php';

	if ($config['mod']['config_editor_php']) {
		$readonly = !(is_file($config_file) ? is_writable($config_file) : is_writable(dirname($config_file)));

		if (!$readonly && isset($_POST['code'])) {
			$code = $_POST['code'];
			// Save previous instance_config if php_check_syntax fails
			$old_code = file_get_contents($config_file);
			file_put_contents($config_file, $code);
			$resp = shell_exec_error('php -l ' . $config_file);
			if (preg_match('/No syntax errors detected/', $resp)) {
				header('Location: ?/' . imgboard_mod_ext('config') . ($board_config ? '/' . $board_config : ''), true, $config['redirect_http']);
				return;
			}
			else {
				file_put_contents($config_file, $old_code);
				error($config['error']['badsyntax'] . $resp);
			}
		}

		$instance_config = @file_get_contents($config_file);
		if ($instance_config === false) {
			$instance_config = "<?php\n\n// This file does not exist yet. You are creating it.";
		}
		$instance_config = str_replace("\n", '&#010;', utf8tohtml($instance_config));

		mod_page(
			_('Config editor'),
			$config['file_mod_config_editor_php'],
			[
				'php' => $instance_config,
				'readonly' => $readonly,
				'boards' => listBoards(),
				'board' => $board_config,
				'file' => $config_file,
				'token' => make_secure_link_token('config' . ($board_config ? '/' . $board_config : ''))
			],
			$mod
		);
		return;
	}

	require_once 'inc/mod/config-editor.php';

	$conf = config_vars();

	foreach ($conf as &$var) {
		if (is_array($var['name'])) {
			$c = &$config;
			foreach ($var['name'] as $n)
				$c = &$c[$n];
		} else {
			$c = @$config[$var['name']];
		}

		$var['value'] = $c;
		// config.php is only read as text, so the live value is what tells the types apart.
		if ($c !== null) {
			$var['type'] = gettype($c);
		}
	}
	unset($var);

	if (isset($_POST['save'])) {
		$config_append = '';

		foreach ($conf as $var) {
			$field_name = 'cf_' . (is_array($var['name']) ? implode('/', $var['name']) : $var['name']);

			// Lists have no input here, and casting a form value over one would destroy it.
			if ($var['type'] == 'array')
				continue;

			if ($var['type'] == 'boolean')
				$value = isset($_POST[$field_name]);
			elseif (isset($_POST[$field_name]) && is_string($_POST[$field_name]))
				$value = $_POST[$field_name];
			else
				continue; // ???

			if (!settype($value, $var['type']))
				continue; // invalid

			if ($value != $var['value']) {
				// This value has been changed.

				$config_append .= '$config';

				if (is_array($var['name'])) {
					foreach ($var['name'] as $name)
						$config_append .= '[' . var_export($name, true) . ']';
				} else {
					$config_append .= '[' . var_export($var['name'], true) . ']';
				}


				$config_append .= ' = ';
				if (@$var['permissions'] && isset($config['mod']['groups'][$value])) {
					$config_append .= strtoupper($config['mod']['groups'][$value]);
				} else {
					$config_append .= var_export($value, true);
				}
				$config_append .= ";\n";
			}
		}

		if (!empty($config_append)) {
			// The name lands in a PHP comment: a newline or closing tag in it would become code.
			$editor = preg_replace('/[^\p{L}\p{N} _.@-]/u', '?', $mod['username']);
			$config_append = "\n// Changes made via web editor by \"" . $editor . "\" @ " . date('r') . ":\n" . $config_append . "\n";
			if (!is_file($config_file))
				$config_append = "<?php\n\n$config_append";
			if (!@file_put_contents($config_file, $config_append, FILE_APPEND)) {
				$config_append = htmlentities($config_append);

				if ($config['minify_html'])
					$config_append = str_replace("\n", '&#010;', $config_append);
				$page = [];
				$page['title'] = 'Cannot write to file!';
				$page['config'] = $config;
				$page['body'] = '
					<p style="text-align:center">The board software could not write to <strong>' . $config_file . '</strong> with the amended configuration, probably due to a permissions error.</p>
					<p style="text-align:center">You may proceed with these changes manually by copying and pasting the following code to the end of <strong>' . $config_file . '</strong>:</p>
					<textarea style="width:700px;height:370px;margin:auto;display:block;background:white;color:black" readonly>' . $config_append . '</textarea>
				';
				$page['pm'] = create_pm_header();
				echo Element($config['file_page_template'], $page);
				exit;
			}
		}

		header('Location: ?/' . imgboard_mod_ext('config') . ($board_config ? '/' . $board_config : ''), true, $config['redirect_http']);

		exit;
	}

	mod_page(
		_('Config editor') . ($board_config ? ': ' . sprintf($config['board_abbreviation'], $board_config) : ''),
		$config['file_mod_config_editor'],
		[
			'boards' => listBoards(),
			'board' => $board_config,
			'conf' => $conf,
			'file' => $config_file,
			'token' => make_secure_link_token('config' . ($board_config ? '/' . $board_config : ''))
		],
		$mod
	);
}

function mod_themes_list(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['themes']))
		error($config['error']['noaccess']);

	if (!is_dir($config['dir']['themes']))
		error(_('Themes directory doesn\'t exist!'));
	if (!$dir = opendir($config['dir']['themes']))
		error(_('Cannot open themes directory; check permissions.'));

	$query = query('SELECT `theme` FROM ``theme_settings`` WHERE `name` IS NULL AND `value` IS NULL') or error(db_error());
	$themes_in_use = $query->fetchAll(PDO::FETCH_COLUMN);

	// Scan directory for themes
	$themes = [];
	while ($file = readdir($dir)) {
		if ($file[0] != '.' && is_dir($config['dir']['themes'] . '/' . $file)) {
			$themes[$file] = Vichan\Functions\Theme\load_theme_config($file);
		}
	}
	closedir($dir);

	foreach ($themes as $theme_name => &$theme) {
		$theme['rebuild_token'] = make_secure_link_token('themes/' . $theme_name . '/rebuild');
		$theme['uninstall_token'] = make_secure_link_token('themes/' . $theme_name . '/uninstall');
	}

	mod_page(
		_('Manage themes'),
		$config['file_mod_themes'],
		[
			'themes' => $themes,
			'themes_in_use' => $themes_in_use,
		],
		$mod
	);
}

function mod_theme_configure(Context $ctx, $theme_name) {
	global $mod;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['themes']))
		error($config['error']['noaccess']);

	if (!$theme = Vichan\Functions\Theme\load_theme_config($theme_name)) {
		error($config['error']['invalidtheme']);
	}

	$cache = $ctx->get(CacheDriver::class);

	if (isset($_POST['install'])) {
		// Check if everything is submitted
		foreach ($theme['config'] as &$conf) {
			if (!isset($_POST[$conf['name']]) && $conf['type'] != 'checkbox')
				error(sprintf($config['error']['required'], $c['title']));
		}

		// Clear previous settings
		$query = prepare("DELETE FROM ``theme_settings`` WHERE `theme` = :theme");
		$query->bindValue(':theme', $theme_name);
		$query->execute() or error(db_error($query));

		foreach ($theme['config'] as &$conf) {
			$query = prepare("INSERT INTO ``theme_settings`` VALUES(:theme, :name, :value)");
			$query->bindValue(':theme', $theme_name);
			$query->bindValue(':name', $conf['name']);
			if ($conf['type'] == 'checkbox')
				$query->bindValue(':value', isset($_POST[$conf['name']]) ? 1 : 0);
			else
				$query->bindValue(':value', $_POST[$conf['name']]);
			$query->execute() or error(db_error($query));
		}

		$query = prepare("INSERT INTO ``theme_settings`` VALUES(:theme, NULL, NULL)");
		$query->bindValue(':theme', $theme_name);
		$query->execute() or error(db_error($query));

		// Clean cache
		$cache->delete("themes");
		$cache->delete("theme_settings_$theme_name");

		$result = true;
		$message = false;
		if (isset($theme['install_callback'])) {
			$ret = $theme['install_callback'](Vichan\Functions\Theme\theme_settings($theme_name));
			if ($ret && !empty($ret)) {
				if (is_array($ret) && count($ret) == 2) {
					$result = $ret[0];
					$message = $ret[1];
				}
			}
		}

		if (!$result) {
			// Install failed
			$query = prepare("DELETE FROM ``theme_settings`` WHERE `theme` = :theme");
			$query->bindValue(':theme', $theme_name);
			$query->execute() or error(db_error($query));
		}

		// Build themes
		Vichan\Functions\Theme\rebuild_themes('all');

		mod_page(
			sprintf(_($result ? 'Installed theme: %s' : 'Installation failed: %s'), $theme['name']),
			$config['file_mod_theme_installed'],
			[
				'theme_name' => $theme_name,
				'theme' => $theme,
				'result' => $result,
				'message' => $message
			],
			$mod
		);
		return;
	}

	$settings = Vichan\Functions\Theme\theme_settings($theme_name);

	mod_page(
		sprintf(_('Configuring theme: %s'), $theme['name']),
		$config['file_mod_theme_config'],
		[
			'theme_name' => $theme_name,
			'theme' => $theme,
			'settings' => $settings,
			'token' => make_secure_link_token('themes/' . $theme_name)
		],
		$mod
	);
}

function mod_theme_uninstall(Context $ctx, $theme_name) {
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['themes']))
		error($config['error']['noaccess']);

	$cache = $ctx->get(CacheDriver::class);

	$query = prepare("DELETE FROM ``theme_settings`` WHERE `theme` = :theme");
	$query->bindValue(':theme', $theme_name);
	$query->execute() or error(db_error($query));

	// Clean cache
	$cache->delete("themes");
	$cache->delete("theme_settings_$theme_name");

	header('Location: ?/' . imgboard_mod_ext('themes'), true, $config['redirect_http']);
}

function mod_theme_rebuild(Context $ctx, $theme_name) {
	global $mod;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['themes']))
		error($config['error']['noaccess']);

	Vichan\Functions\Theme\rebuild_theme($theme_name, 'all');

	mod_page(
		sprintf(_('Rebuilt theme: %s'), $theme_name),
		$config['file_mod_theme_rebuilt'],
		[
			'theme_name' => $theme_name,
		],
		$mod
	);
}

// This needs to be done for `secure` CSRF prevention compatibility, otherwise the $board will be read in as the token if editing global pages.
function delete_page_base(Context $ctx, $page = '', $board = false) {
	global $config, $mod;

	if (empty($board))
		$board = false;

	if (!$board && $mod['boards'][0] !== '*')
		error($config['error']['noaccess']);

	if (!hasPermission($config['mod']['edit_pages'], $board))
		error($config['error']['noaccess']);

	if ($board !== FALSE && !openBoard($board))
		error($config['error']['noboard']);

	if ($board) {
		$query = prepare('DELETE FROM ``pages`` WHERE `board` = :board AND `name` = :name');
		$query->bindValue(':board', ($board ? $board : NULL));
	} else {
		$query = prepare('DELETE FROM ``pages`` WHERE `board` IS NULL AND `name` = :name');
	}
	$query->bindValue(':name', $page);
	$query->execute() or error(db_error($query));

	header('Location: ?/' . imgboard_mod_ext('edit_pages') . ($board ? ('/' . $board) : ''), true, $config['redirect_http']);
}

function mod_delete_page(Context $ctx, $page = '') {
	delete_page_base($ctx, $page);
}

function mod_delete_page_board(Context $ctx, $page = '', $board = false) {
	delete_page_base($ctx, $page, $board);
}

function mod_edit_page(Context $ctx, $id) {
	global $mod, $board;
	$config = $ctx->get('config');

	$query = prepare('SELECT * FROM ``pages`` WHERE `id` = :id');
	$query->bindValue(':id', $id);
	$query->execute() or error(db_error($query));
	$page = $query->fetch();

	if (!$page)
		error(_('Could not find the page you are trying to edit.'));

	if (!$page['board'] && $mod['boards'][0] !== '*')
		error($config['error']['noaccess']);

	if (!hasPermission($config['mod']['edit_pages'], $page['board']))
		error($config['error']['noaccess']);

	if ($page['board'] && !openBoard($page['board']))
		error($config['error']['noboard']);

	if (isset($_POST['method'], $_POST['content'])) {
		$content = $_POST['content'];
		$method = $_POST['method'];
		$page['type'] = $method;

		if (!in_array($method, array('markdown', 'html', 'infinity')))
			error(_('Unrecognized page markup method.'));

		switch ($method) {
			case 'markdown':
				$write = markdown($content);
				break;
			case 'html':
				if (hasPermission($config['mod']['rawhtml'])) {
					$write = $content;
				} else {
					$write = purify_html($content);
				}
				break;
			case 'infinity':
				$c = $content;
				markup($content);
				$write = $content;
				$content = $c;
		}

		if (!isset($write) or !$write)
			error(_('Failed to mark up your input for some reason...'));

		$query = prepare('UPDATE ``pages`` SET `type` = :method, `content` = :content WHERE `id` = :id');
		$query->bindValue(':method', $method);
		$query->bindValue(':content', $content);
		$query->bindValue(':id', $id);
		$query->execute() or error(db_error($query));

		$fn = (isset($board['uri']) ? ($board['uri'] . '/') : '') . $page['name'] . '.html';
		$body = "<div class='ban'>$write</div>";
		$html = Element($config['file_page_template'], [
			'config' => $config,
			'boardlist' => createBoardlist(),
			'body' => $body,
			'title' => utf8tohtml($page['title']),
			'pm' => create_pm_header()
		]);
		file_write($fn, $html);
	}

	if (!isset($content)) {
		$query = prepare('SELECT `content` FROM ``pages`` WHERE `id` = :id');
		$query->bindValue(':id', $id);
		$query->execute() or error(db_error($query));
		$content = $query->fetchColumn();
	}

	mod_page(
		sprintf(_('Editing static page: %s'), $page['name']),
		$config['file_mod_edit_page'],
		[
			'page' => $page,
			'token' => make_secure_link_token("edit_page/$id"),
			'content' => prettify_textarea($content),
			'board' => $board
		],
		$mod
	);
}

function mod_pages(Context $ctx, $board = false) {
	global $mod, $pdo;
	$config = $ctx->get('config');

	if (empty($board))
		$board = false;

	if (!$board && $mod['boards'][0] !== '*')
		error($config['error']['noaccess']);

	if (!hasPermission($config['mod']['edit_pages'], $board))
		error($config['error']['noaccess']);

	if ($board !== FALSE && !openBoard($board))
		error($config['error']['noboard']);

	if ($board) {
		$query = prepare('SELECT * FROM ``pages`` WHERE `board` = :board');
		$query->bindValue(':board', $board);
	} else {
		$query = query('SELECT * FROM ``pages`` WHERE `board` IS NULL');
	}
	$query->execute() or error(db_error($query));
	$pages = $query->fetchAll(PDO::FETCH_ASSOC);

	if (isset($_POST['page'])) {
		if ($board and sizeof($pages) > $config['pages_max'])
			error(sprintf(_('Sorry, this site only allows %d pages per board.'), $config['pages_max']));

		if (!preg_match('/^[a-z0-9]{1,255}$/', $_POST['page']))
			error(_('Page names must be < 255 chars and may only contain lowercase letters A-Z and digits 1-9.'));

		foreach ($pages as $i => $p) {
			if ($_POST['page'] === $p['name'])
				error(_('Refusing to create a new page with the same name as an existing one.'));
		}

		$title = ($_POST['title'] ? $_POST['title'] : NULL);

		$query = prepare('INSERT INTO ``pages``(board, title, name) VALUES(:board, :title, :name)');
		$query->bindValue(':board', ($board ? $board : NULL));
		$query->bindValue(':title', $title);
		$query->bindValue(':name', $_POST['page']);
		$query->execute() or error(db_error($query));

		$pages[] = array('id' => $pdo->lastInsertId(), 'name' => $_POST['page'], 'board' => $board, 'title' => $title);
	}

	foreach ($pages as $i => &$p) {
		$p['delete_token'] = make_secure_link_token('edit_pages/delete/' . $p['name'] . ($board ? ('/' . $board) : ''));
	}

	mod_page(
		_('Pages'),
		$config['file_mod_pages'],
		[
			'pages' => $pages,
			'token' => make_secure_link_token('edit_pages' . ($board ? ('/' . $board) : '')),
			'board' => $board
		],
		$mod
	);
}

function mod_debug_antispam(Context $ctx) {
	global $pdo, $config, $mod;

	$args = [];

	if (isset($_POST['board'], $_POST['thread'])) {
		$where = '`board` = ' . $pdo->quote($_POST['board']);
		if ($_POST['thread'] != '')
			$where .= ' AND `thread` = ' . $pdo->quote($_POST['thread']);

		if (isset($_POST['purge'])) {
			$query = prepare(', DATE ``antispam`` SET `expires` = UNIX_TIMESTAMP() + :expires WHERE' . $where);
			$query->bindValue(':expires', $config['spam']['hidden_inputs_expire']);
			$query->execute() or error(db_error());
		}

		$args['board'] = $_POST['board'];
		$args['thread'] = $_POST['thread'];
	} else {
		$where = '';
	}

	$query = query('SELECT COUNT(*) FROM ``antispam``' . ($where ? " WHERE $where" : '')) or error(db_error());
	$args['total'] = number_format($query->fetchColumn());

	$query = query('SELECT COUNT(*) FROM ``antispam`` WHERE `expires` IS NOT NULL' . ($where ? " AND $where" : '')) or error(db_error());
	$args['expiring'] = number_format($query->fetchColumn());

	$query = query('SELECT * FROM ``antispam`` ' . ($where ? "WHERE $where" : '') . ' ORDER BY `passed` DESC LIMIT 40') or error(db_error());
	$args['top'] = $query->fetchAll(PDO::FETCH_ASSOC);

	$query = query('SELECT * FROM ``antispam`` ' . ($where ? "WHERE $where" : '') . ' ORDER BY `created` DESC LIMIT 20') or error(db_error());
	$args['recent'] = $query->fetchAll(PDO::FETCH_ASSOC);

	mod_page(_('Debug: Anti-spam'), $config['file_mod_debug_antispam'], $args, $mod);
}

function mod_debug_recent_posts(Context $ctx) {
	global $pdo, $config, $mod;

	$limit = 500;

	$boards = listBoards();

	// Manually build an SQL query
	$query = 'SELECT * FROM (';
	foreach ($boards as $board) {
		$query .= sprintf('SELECT *, %s AS `board` FROM ``posts_%s`` UNION ALL ', $pdo->quote($board['uri']), $board['uri']);
	}
	// Remove the last "UNION ALL" separator and complete the query
	$query = preg_replace('/UNION ALL $/', ') AS `all_posts` ORDER BY `time` DESC LIMIT ' . $limit, $query);
	$query = query($query) or error(db_error());
	$posts = $query->fetchAll(PDO::FETCH_ASSOC);

	// Fetch recent posts from flood prevention cache
	$query = query("SELECT * FROM ``flood`` ORDER BY `time` DESC") or error(db_error());
	$flood_posts = $query->fetchAll(PDO::FETCH_ASSOC);

	foreach ($posts as &$post) {
		$post['snippet'] = pm_snippet($post['body']);
		foreach ($flood_posts as $flood_post) {
			if ($flood_post['time'] == $post['time'] &&
				$flood_post['posthash'] == make_comment_hex($post['body_nomarkup']) &&
				$flood_post['filehash'] == $post['filehash'])
				$post['in_flood_table'] = true;
		}
	}

	mod_page(_('Debug: Recent posts'), $config['file_mod_debug_recent_posts'], [ 'posts' => $posts, 'flood_posts' => $flood_posts ], $mod);
}

function mod_debug_sql(Context $ctx) {
	global $mod;
	$config = $ctx->get('config');

	if (!hasPermission($config['mod']['debug_sql']))
		error($config['error']['noaccess']);

	$args['security_token'] = make_secure_link_token('debug/sql');

	if (isset($_POST['query'])) {
		$args['query'] = $_POST['query'];
		if ($query = query($_POST['query'])) {
			$args['result'] = $query->fetchAll(PDO::FETCH_ASSOC);
			if (!empty($args['result']))
				$args['keys'] = array_keys($args['result'][0]);
			else
				$args['result'] = 'empty';
		} else {
			$args['error'] = db_error();
		}
	}

	mod_page(_('Debug: SQL'), $config['file_mod_debug_sql'], $args, $mod);
}
