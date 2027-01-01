<?php
/*
 *  Copyright (c) 2010-2014 Tinyboard Development Group
 */

require_once 'inc/bootstrap.php';

if ($config['debug']) {
	$parse_start_time = microtime(true);
}

require_once 'inc/mod/pages.php';

// Mod pages must never be cached by the browser or any proxy: stale mod views
// hid control/template changes (e.g. new post controls) until a manual cache
// clear. no-store keeps the panel always fresh.
if (!headers_sent()) {
	header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
	header('Pragma: no-cache');
	header('Expires: 0');
	// Keep private panel content (PMs, role guides, IPs) from leaking: don't send the
	// mod URL as a Referer to anything a staff member clicks through to, and don't let
	// the panel be framed by another site for clickjacking.
	header('Referrer-Policy: no-referrer');
	header('X-Frame-Options: DENY');
}

$ctx = Vichan\build_context($config);

check_login($ctx, true);
if ($mod) imgboard_deliver_role_guide($mod);
if ($mod) imgboard_listed_staff();

// Mod pagination (Previous/Next) renders as GET <form>s that submit status=301 and
// r=<?/board/N.html> back to mod.php, because a form can't carry the ?/… path in its
// action the way a plain link can. Honor that redirect here. Only same-site mod links
// (values beginning with "?") are followed, so this can't be abused as an open redirect.
if (isset($_GET['status'], $_GET['r']) && is_string($_GET['r'])) {
	$dest = $_GET['r'];
	if ($dest !== '' && $dest[0] === '?' && strpbrk($dest, "\r\n") === false) {
		$code = (int)$_GET['status'];
		if (!in_array($code, [301, 302, 303, 307, 308], true)) {
			$code = $config['redirect_http'];
		}
		header('Location: ' . $dest, true, $code);
		exit;
	}
}

$query = isset($_SERVER['QUERY_STRING']) ? rawurldecode($_SERVER['QUERY_STRING']) : '';

// Overboard in mod mode: canonical URL is ?/o/ (with slash). Redirect the bare ?/o form
// to it; normalise ?/o/ back to the registered ?/o route so it dispatches (else the
// generic /(board)/ route treats "o" as a board, "Invalid board!").
if ($query === '/o' || strncmp($query, '/o&', 3) === 0) {
	header('Location: ?/o/' . substr($query, 2), true, $config['redirect_http']);
	exit;
}
if ($query === '/o/' || strncmp($query, '/o/&', 4) === 0) { $query = '/o' . substr($query, 3); }

// Mod URLs carry a file extension (?/dashboard.aspx, see imgboard_mod_ext). Accept any of
// them on bare page names (the suffixless form still works) and add one to every such
// link we output.
$query = preg_replace('!^(/[a-z][a-z0-9_-]*)\.(?:' . implode('|', imgboard_mod_exts()) . ')(?=[&/]|$)!i', '$1', $query);
ob_start(function ($html) {
	return preg_replace_callback('!\b((?:href|action)=["\x27])\?/([a-z][a-z0-9_-]*)(?=["\x27&\#])!i', function ($m) {
		return $m[1] . '?/' . imgboard_mod_ext($m[2]);
	}, $html);
});

$pages = [
	''					=> ':?/',			// bare mod.php -> ?/ (homepage)
	'/'					=> 'home',			// ?/ -> homepage (with mod bar/features, URL stays mod.php?/)
	'/dashboard'				=> 'dashboard',			// mod dashboard
	'/confirm/(.+)'				=> 'confirm',			// confirm action (if javascript didn't work)
	'/logout'				=> 'secure logout',		// logout

	'/two-step'				=> 'secure_POST two_step',	// login codes from a phone app
	'/users'				=> 'users',			// manage users
	'/users/(\d+)/(promote|demote)'		=> 'secure user_promote',	// prmote/demote user
	'/users/(\d+)'				=> 'secure_POST user',		// edit user
	'/users/created/(\d+)'			=> 'users',
	'/users/end-sessions'			=> 'secure_POST end_sessions',	// log out all other staff
	'/users/new'				=> 'secure_POST user_new',	// create a new user

	'/new_PM/([^/]+)'			=> 'secure_POST new_pm',	// create a new pm
	'/PM/(\d+)(/reply)?'			=> 'secure_POST pm',			// read a pm
	'/inbox'				=> 'secure_POST inbox',		// pm inbox (bulk actions POST a token)
	'/pms'					=> 'view_all_pms',		// Managers+: every PM, to or from anyone
	'/pms/(\d+)'				=> 'view_all_pms',		// paginated

	'/log'					=> 'log',			// modlog
	'/log/(\d+)'				=> 'log',			// modlog
	'/log:([^/:]+)'				=> 'user_log',			// modlog
	'/log:([^/:]+)/(\d+)'			=> 'user_log',			// modlog
	'/log:b:([^/]+)'			=> 'board_log',			// modlog
	'/log:b:([^/]+)/(\d+)'			=> 'board_log',			// modlog

	'/edit_news'				=> 'secure_POST news',		// view news
	'/edit_news/(\d+)'			=> 'secure_POST news',		// view news
	'/edit_news/delete/(\d+)'		=> 'secure news_delete',	// delete from news

	'/edit_pages(?:/?(\%b)?)'		=> 'secure_POST pages',
	'/edit_page/(\d+)'			=> 'secure_POST edit_page',
	'/edit_pages/delete/([a-z0-9]+)'	=> 'secure delete_page',
	'/edit_pages/delete/([a-z0-9]+)/(\%b)'	=> 'secure delete_page_board',

	'/noticeboard'				=> 'secure_POST noticeboard',	// view noticeboard
	'/noticeboard/(\d+)'			=> 'secure_POST noticeboard',	// view noticeboard
	'/noticeboard/delete/(\d+)'		=> 'secure noticeboard_delete',	// delete from noticeboard

	'/edit/(\%b)'				=> 'secure_POST edit_board',	// edit board details
	'/new-board'				=> 'secure_POST new_board',	// create a new board

	'/rebuild'				=> 'secure_POST rebuild',	// rebuild static files
	'/reports'				=> 'reports',			// report queue
	'/reports/(\d+)/ban'			=> 'secure_POST report_ban',	// ban whoever sent a report
	'/reports/(\d+)/dismiss(&all|&post)?'		=> 'secure report_dismiss',	// dismiss a report

	'/IP/([\w.:]+)'				=> 'secure_POST ip',		// view ip address
	'/IP/([\w.:]+)/remove_note/(\d+)'	=> 'secure ip_remove_note',	// remove note from ip address

	'/ban'					=> 'secure_POST ban',		// new ban
	'/bans'					=> 'secure_POST bans',		// ban list
	'/bans.json'				=> 'secure bans_json',		// ban list JSON
	'/edit_ban/(\d+)'			=> 'secure_POST edit_ban',
	'/ban-appeals'				=> 'secure_POST ban_appeals',	// view ban appeals

	'/recent/(\d+)'				=> 'recent_posts',		// view recent posts

	'/deleted'				=> 'view_deleted',		// archive of deleted/banned-from posts
	'/deleted/(\d+)'			=> 'view_deleted',		// archive, paginated

	'/search'				=> 'search_redirect',		// search
	'/search/(posts|IP_notes|bans|log)/(.+)/(\d+)'	=> 'search',		// search
	'/search/(posts|IP_notes|bans|log)/(.+)'	=> 'search',		// search

	'/(\%b)/ban(&delete(?:&board|&global)?)?/(\d+)'		=> 'secure_POST ban_post', 	// ban poster (&delete, &delete&board, &delete&global)
	'/(\%b)/ticked'			=> 'secure_POST ticked_posts',	// act on several ticked posts
	'/(\%b)/move/(\d+)'			=> 'secure_POST move',		// move thread
	'/(\%b)/move_reply/(\d+)'			=> 'secure_POST move_reply',		// move reply
	'/(\%b)/edit(_raw)?/(\d+)'		=> 'secure_POST edit_post',	// edit post
	'/(\%b)/delete/(\d+)'			=> 'secure delete',		// delete post
	'/(\%b)/deletefile/(\d+)/(\d+)'		=> 'secure deletefile',		// delete file from post
	'/(\%b+)/spoiler/(\d+)/(\d+)'			=> 'secure spoiler_image',	// spoiler file
	'/(\%b)/deletebyip/(\d+)(/global)?'	=> 'secure deletebyip',		// delete all posts by IP address
	'/(\%b)/(un)?lock/(\d+)'		=> 'secure lock',		// lock thread
	'/(\%b)/(un)?sticky/(\d+)'		=> 'secure sticky',		// sticky thread
	'/(\%b)/(un)?cycle/(\d+)'                         => 'secure cycle',          // cycle thread
	'/(\%b)/(un)?loop/(\d+)'		=> 'secure loop',		// keep a thread from being deleted for being old
	'/(\%b)/bump(un)?lock/(\d+)'		=> 'secure bumplock',		// "bumplock" thread

	'/themes'				=> 'themes_list',		// manage themes
	'/themes/(\w+)'				=> 'secure_POST theme_configure',		// configure/reconfigure theme
	'/themes/(\w+)/rebuild'			=> 'secure theme_rebuild',		// rebuild theme
	'/themes/(\w+)/uninstall'		=> 'secure theme_uninstall',		// uninstall theme

	'/config'				=> 'secure_POST config',	// config editor
	'/config/(\%b)'				=> 'secure_POST config',	// config editor

	// these pages aren't listed in the dashboard without $config['debug']
	//'/debug/antispam'			=> 'debug_antispam',
	//'/debug/recent'				=> 'debug_recent_posts',
	//'/debug/sql'				=> 'secure_POST debug_sql',

	// This should always be at the end:
	'/(\%b)/'										=> 'view_board',
	'/(\%b)/' . preg_quote($config['file_index'], '!')					=> 'view_board',
	'/(\%b)/' . preg_quote($config['file_catalog'], '!')					=> 'view_catalog',
	'/(\%b)/' . str_replace('%d', '(\d+)', preg_quote($config['file_page'], '!'))		=> 'view_board',
	'/(\%b)/' . preg_quote($config['dir']['res'], '!') .
			str_replace('%d', '(\d+)', preg_quote($config['file_page50'], '!'))	=> 'view_thread50',
	'/(\%b)/' . preg_quote($config['dir']['res'], '!') .
			str_replace('%d', '(\d+)', preg_quote($config['file_page'], '!'))	=> 'view_thread',

	'/(\%b)/' . preg_quote($config['dir']['res'], '!') .
			str_replace([ '%d','%s' ], [ '(\d+)', '[a-z0-9-]+' ], preg_quote($config['file_page50_slug'], '!'))	=> 'view_thread50',
	'/(\%b)/' . preg_quote($config['dir']['res'], '!') .
			str_replace([ '%d','%s' ], [ '(\d+)', '[a-z0-9-]+' ], preg_quote($config['file_page_slug'], '!'))	=> 'view_thread',
];


if ($mod && $config['twostep_required'] && !preg_match('!^/(two-step|logout)(/|$)!', $query) && !imgboard_twostep_on((int)$mod['id'])) {
	header('Location: ?/' . imgboard_mod_ext('two-step'), true, $config['redirect_http']);
	exit;
}

if (!$mod) {
	// /s: a newline in the query must not slip past the login catch-all.
	$pages = [ '!^(.+)?$!s' => 'login' ];
} elseif (isset($config['mod']['custom_pages'])) {
	$pages = array_merge($pages, $config['mod']['custom_pages']);
}

$new_pages = [];
foreach ($pages as $key => $callback) {
	if (is_string($callback) && preg_match('/^secure /', $callback)) {
		$key .= '(/(?P<token>[a-f0-9]{32}))?';
	}
	$key = str_replace('\%b', '?P<board>' . sprintf(substr($config['board_path'], 0, -1), $config['board_regex']), $key);
	$new_pages[(!empty($key) and $key[0] == '!') ? $key : '!^' . $key . '(?:&[^&=]+=[^&]*)*$!u'] = $callback;
}
$pages = $new_pages;

foreach ($pages as $uri => $handler) {
	if (preg_match($uri, $query, $matches)) {
		$matches[0] = $ctx; // Replace the text captured by the full pattern with a reference to the context.

		if (isset($matches['board'])) {
			$board_match = $matches['board'];
			unset($matches['board']);
			$key = array_search($board_match, $matches);
			if (preg_match('/^' . sprintf(substr($config['board_path'], 0, -1), '(' . $config['board_regex'] . ')') . '$/u', $matches[$key], $board_match)) {
				$matches[$key] = $board_match[1];
			}
		}

		if (is_string($handler) && preg_match('/^secure(_POST)? /', $handler, $m)) {
			$secure_post_only = isset($m[1]);
			if (!$secure_post_only || $_SERVER['REQUEST_METHOD'] == 'POST') {
				$token = isset($matches['token']) ? $matches['token'] : (isset($_POST['token']) ? $_POST['token'] : false);

				if ($token === false) {
					if ($secure_post_only)
						error($config['error']['csrf']);
					else {
						mod_confirm($ctx, substr($query, 1));
						exit;
					}
				}

				// CSRF-protected page; validate security token
				$actual_query = preg_replace('!/([a-f0-9]{32})$!', '', $query);
				if (!hash_equals((string)make_secure_link_token(substr($actual_query, 1)), (string)$token)) {
					error($config['error']['csrf']);
				}
			}
			$handler = preg_replace('/^secure(_POST)? /', '', $handler);
		}

		if ($config['debug']) {
			$debug['mod_page'] = [
				'req' => $query,
				'match' => $uri,
				'handler' => $handler,
			];
			$debug['time']['parse_mod_req'] = '~' . round((microtime(true) - $parse_start_time) * 1000, 2) . 'ms';
		}

		// We don't want to call named parameters (PHP 8).
		$matches = array_values($matches);

		if (is_string($handler)) {
			if ($handler[0] == ':') {
				header('Location: ' . substr($handler, 1),  true, $config['redirect_http']);
			} elseif (is_callable("mod_$handler")) {
				call_user_func_array("mod_$handler", $matches);
			} else {
				error("Mod page '$handler' not found!");
			}
		} elseif (is_callable($handler)) {
			call_user_func_array($handler, $matches);
		} else {
			error("Mod page '$handler' not a string, and not callable!");
		}

		exit;
	}
}

error($config['error']['404']);
