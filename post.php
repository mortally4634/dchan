<?php
/*
 *  Copyright (c) 2010-2014 Tinyboard Development Group
 */

require_once 'inc/bootstrap.php';

use Vichan\{Context, WebDependencyFactory};
use Vichan\Data\Driver\{LogDriver, HttpDriver};
use Vichan\Service\{RemoteCaptchaQuery, NativeCaptchaQuery};
use Vichan\Functions\Format;

/**
 * Utility functions
 */

/**
 * Get the md5 hash of the file.
 *
 * @param array $config instance configuration.
 * @param string $file file to the the md5 of.
 * @return string|false
 */
function md5_hash_of_file($config, $path) {
	$cmd = false;
	if ($config['bsd_md5']) {
		$cmd = '/sbin/md5 -r';
	}
	if ($config['gnu_md5']) {
		$cmd = 'md5sum';
	}

	if ($cmd) {
		$output = shell_exec_error($cmd . " " . escapeshellarg($path));
		$output = explode(' ', $output);
		return $output[0];
	} else {
		return md5_file($path);
	}
}

/**
 * Strip the symbols incompatible with the current database version.
 *
 * @param string @input The input string.
 * @return string The value stripped of incompatible symbols.
 */
function strip_symbols($input) {
	if (mysql_version() >= 50503) {
		return $input; // Assume we're using the utf8mb4 charset
	} else {
		// MySQL's `utf8` charset only supports up to 3-byte symbols
		// Remove anything >= 0x010000

		$chars = preg_split('//u', $input, -1, PREG_SPLIT_NO_EMPTY);
		$ret = '';
		foreach ($chars as $char) {
			$o = 0;
			$ord = ordutf8($char, $o);
			if ($ord >= 0x010000) {
				continue;
			}
			$ret .= $char;
		}
		return $ret;
	}
}

/**
 * Download a remote file from the given url.
 * The file is deleted at shutdown.
 *
 * @param HttpDriver $http The http client.
 * @param string $file_url The url to download the file from.
 * @param int $request_timeout Timeout to retrieve the file.
 * @param array $extra_extensions Allowed file extensions.
 * @param string $tmp_dir Temporary directory to save the file into.
 * @param array $error_array An array with error codes, used to create exceptions on failure.
 * @return array|false Returns an array describing the file on success, or false if the file was too large
 * @throws InvalidArgumentException|RuntimeException Throws on invalid arguments and IO errors.
 */
function download_file_from_url(HttpDriver $http, $file_url, $request_timeout, $allowed_extensions, $tmp_dir, &$error_array) {
	if (!preg_match('@^https?://@', $file_url)) {
		throw new InvalidArgumentException($error_array['invalidimg']);
	}

	$param_idx = mb_strpos($file_url, '?');
	if ($param_idx !== false) {
		$url_without_params = mb_substr($file_url, 0, $param_idx);
	} else {
		$url_without_params = $file_url;
	}

	$extension = strtolower(mb_substr($url_without_params, mb_strrpos($url_without_params, '.') + 1));

	if (!in_array($extension, $allowed_extensions)) {
		throw new InvalidArgumentException($error_array['unknownext']);
	}

	$tmp_file = tempnam($tmp_dir, 'url');
	function unlink_tmp_file($file) {
		// Shred, not just unlink: a rejected remote upload may be illegal content.
		if (function_exists('file_shred')) { file_shred($file); } else { @unlink($file); }
		fatal_error_handler();
	}
	register_shutdown_function('unlink_tmp_file', $tmp_file);

	$fd = fopen($tmp_file, 'w');

	try {
		$success = $http->requestGetInto($url_without_params, null, $fd, $request_timeout);
		if (!$success) {
			return false;
		}
	} finally {
		fclose($fd);
	}

	return array(
		'name' => basename($url_without_params),
		'tmp_name' => $tmp_file,
		'file_tmp' => true,
		'error' => 0,
		'size' => filesize($tmp_file)
	);
}

/**
 * Try extract text from the given image.
 *
 * @param array $config Instance configuration.
 * @param string $img_path The file path to the image.
 * @return string|false Returns a string with the extracted text on success (if any).
 * @throws RuntimeException Throws if executing tesseract fails.
 */
function ocr_image(array $config, string $img_path): string {
	// The default preprocess command is an ImageMagick b/w quantization.
	$ret = shell_exec_error(
		sprintf($config['tesseract_preprocess_command'], escapeshellarg($img_path))
		 . ' | tesseract stdin stdout 2>/dev/null'
		 . $config['tesseract_params']
	);
	if ($ret === false) {
		throw new RuntimeException('Unable to run tesseract');
	}

	return trim($ret);
}


/**
 * Trim an image's EXIF metadata
 *
 * @param string $img_path The file path to the image.
 * @return int The size of the stripped file.
 * @throws RuntimeException Throws on IO errors.
 */
function strip_image_metadata(string $img_path): int {
	// Keeps only the orientation tag. Judged by exit status: any failure must reject the upload.
	$out = [];
	exec('exiftool -overwrite_original -ignoreMinorErrors -q -q -all= -CommonIFD0= -tagsfromfile @ -Orientation ' . escapeshellarg($img_path) . ' 2>&1', $out, $status);
	if ($status !== 0) {
		throw new RuntimeException('Could not strip EXIF metadata! ' . implode(' ', $out));
	}
	clearstatcache(true, $img_path);
	$ret = filesize($img_path);
	if ($ret === false) {
		throw new RuntimeException('Could not calculate file size!');
	}
	return $ret;
}

// The camera, GPS and editing data of a Photoshop file is in its "image resources", which exiftool cannot always
// remove. Only what shows the picture stays: resolution, colour profile and alpha channels.
function strip_psd_metadata(string $path): int {
	$in = fopen($path, 'rb');
	$read = function (int $length) use ($in): string {
		$data = $length > 0 ? stream_get_contents($in, $length) : '';
		if (strlen((string)$data) !== $length) throw new RuntimeException('Damaged PSD file');
		return $data;
	};
	$head = $read(26);
	if (!str_starts_with($head, '8BPS')) throw new RuntimeException('Not a PSD file');
	$size = $read(4);
	$head .= $size . $read(unpack('N', $size)[1]); // colours
	$all = $read(unpack('N', $read(4))[1]);

	$kept = '';
	for ($at = 0; $at + 12 <= strlen($all); $at = $end) {
		$id = unpack('n', $all, $at + 4)[1];
		$name = 1 + ord($all[$at + 6]);
		$data = $at + 6 + $name + $name % 2;
		if ($data + 4 > strlen($all)) break;
		$size = unpack('N', $all, $data)[1];
		$end = $data + 4 + $size + $size % 2;
		if (in_array($id, [1005, 1006, 1039, 1045, 1053], true)) $kept .= substr($all, $at, $end - $at);
	}

	$out = fopen($path . '.clean', 'wb');
	fwrite($out, $head . pack('N', strlen($kept)) . $kept);
	stream_copy_to_stream($in, $out);
	fclose($in);
	if (!fclose($out) || !copy($path . '.clean', $path)) throw new RuntimeException('Could not rewrite the PSD file');
	unlink($path . '.clean');
	clearstatcache(true, $path);
	return filesize($path);
}

/**
 * Delete posts in a cyclical thread.
 *
 * @param string $boardUri The URI of the board.
 * @param int $threadId The ID of the thread.
 * @param int $cycleLimit The number of most recent posts to retain.
 */
function delete_cyclical_posts(string $boardUri, int $threadId, int $cycleLimit): void
{
    $query = prepare(sprintf('
        SELECT p.`id`
        FROM ``posts_%s`` p
        LEFT JOIN (
            SELECT `id`
            FROM ``posts_%s``
            WHERE `thread` = :thread
            ORDER BY `id` DESC
            LIMIT :limit
        ) recent_posts ON p.id = recent_posts.id
        WHERE p.thread = :thread
        AND recent_posts.id IS NULL',
        $boardUri, $boardUri
    ));

    $query->bindValue(':thread', $threadId, PDO::PARAM_INT);
    $query->bindValue(':limit', $cycleLimit, PDO::PARAM_INT);

    $query->execute() or error(db_error($query));
    $ids = $query->fetchAll(PDO::FETCH_COLUMN);

    foreach ($ids as $id) {
        deletePost($id, false);
    }
}

/**
 * Method handling functions
 */

$dropped_post = false;
$context = Vichan\build_context($config);

// Is it a post coming from NNTP? Let's extract it and pretend it's a normal post.
if (isset($_GET['Newsgroups']) && $config['nntpchan']['enabled']) {
	if ($_SERVER['REMOTE_ADDR'] != $config['nntpchan']['trusted_peer']) {
		error("NNTPChan: Forbidden. $_SERVER[REMOTE_ADDR] is not a trusted peer");
	}

	$_POST = array();
	$_POST['json_response'] = true;

	$headers = json_encode($_GET);

	if (!isset ($_GET['Message-Id'])) {
		if (!isset ($_GET['Message-ID'])) {
			error("NNTPChan: No message ID");
		}
		else $msgid = $_GET['Message-ID'];
	}
	else $msgid = $_GET['Message-Id'];

	$groups = preg_split("/,\s*/", $_GET['Newsgroups']);
	if (count($groups) != 1) {
		error("NNTPChan: Messages can go to only one newsgroup");
	}
	$group = $groups[0];

	if (!isset($config['nntpchan']['dispatch'][$group])) {
		error("NNTPChan: We don't synchronize $group");
	}
	$xboard = $config['nntpchan']['dispatch'][$group];

	$ref = null;
	if (isset ($_GET['References'])) {
		$refs = preg_split("/,\s*/", $_GET['References']);

		if (count($refs) > 1) {
			error("NNTPChan: We don't support multiple references");
		}

		$ref = $refs[0];

		$query = prepare("SELECT `board`,`id` FROM ``nntp_references`` WHERE `message_id` = :ref");
		$query->bindValue(':ref', $ref);
		$query->execute() or error(db_error($query));

		$ary = $query->fetchAll(PDO::FETCH_ASSOC);

		if (count($ary) == 0) {
			error("NNTPChan: We don't have $ref that $msgid references");
		}

		$p_id = $ary[0]['id'];
		$p_board = $ary[0]['board'];

		if ($p_board != $xboard) {
			error("NNTPChan: Cross board references not allowed. Tried to reference $p_board on $xboard");
		}

		$_POST['thread'] = $p_id;
	}

	$date = isset($_GET['Date']) ? strtotime($_GET['Date']) : time();

	list($ct) = explode('; ', $_GET['Content-Type']);

	$query = prepare("SELECT COUNT(*) AS `c` FROM ``nntp_references`` WHERE `message_id` = :msgid");
	$query->bindValue(":msgid", $msgid);
	$query->execute() or error(db_error($query));

	$a = $query->fetch(PDO::FETCH_ASSOC);
	if ($a['c'] > 0) {
		error("NNTPChan: We already have this post. Post discarded.");
	}

	if ($ct == 'text/plain') {
		$content = file_get_contents("php://input");
	}
	elseif ($ct == 'multipart/mixed' || $ct == 'multipart/form-data') {
		$context->get(LogDriver::class)->log(LogDriver::DEBUG, 'MM: Files: ' . print_r($GLOBALS, true));

		$content = '';

		$newfiles = array();
		foreach ($_FILES['attachment']['error'] as $id => $error) {
			if ($_FILES['attachment']['type'][$id] == 'text/plain') {
				$content .= file_get_contents($_FILES['attachment']['tmp_name'][$id]);
			}
			elseif ($_FILES['attachment']['type'][$id] == 'message/rfc822') { // Signed message, ignore for now
			}
			else { // A real attachment :^)
				$file = array();
				$file['name']     = $_FILES['attachment']['name'][$id];
				$file['type']     = $_FILES['attachment']['type'][$id];
				$file['size']     = $_FILES['attachment']['size'][$id];
				$file['tmp_name'] = $_FILES['attachment']['tmp_name'][$id];
				$file['error']    = $_FILES['attachment']['error'][$id];

				$newfiles["file$id"] = $file;
			}
		}

		$_FILES = $newfiles;
	}
	else {
		error("NNTPChan: Wrong mime type: $ct");
	}

	$_POST['subject'] = isset($_GET['Subject']) ? ($_GET['Subject'] == 'None' ? '' : $_GET['Subject']) : '';
	$_POST['board'] = $xboard;

	if (isset($_GET['From'])) {
		$_POST['email'] = '';
	}

	if (isset ($_GET['X_Sage'])) {
		$_POST['email'] = 'sage';
	}

	$content = preg_replace_callback('/>>([0-9a-fA-F]{6,})/', function($id) use ($xboard) {
		$id = $id[1];

		$query = prepare("SELECT `board`,`id` FROM ``nntp_references`` WHERE `message_id_digest` LIKE :rule");
		$idx = $id . "%";
		$query->bindValue(':rule', $idx);
		$query->execute() or error(db_error($query));

		$ary = $query->fetchAll(PDO::FETCH_ASSOC);
		if (count($ary) == 0) {
			return ">>>>$id";
		}
		else {
			$ret = array();
			foreach ($ary as $v) {
				if ($v['board'] != $xboard) {
					$ret[] = ">>>/".$v['board']."/".$v['id'];
				}
				else {
					$ret[] = ">>".$v['id'];
				}
			}
			return implode(", ", $ret);
		}
	}, $content);

	$_POST['body'] = $content;

	$dropped_post = array(
		'date' => $date,
		'board' => $xboard,
		'msgid' => $msgid,
		'headers' => $headers,
		'from_nntp' => true,
	);
}
elseif (isset($_GET['Newsgroups'])) {
	error("NNTPChan: NNTPChan support is disabled");
}

// A field sent as an array (body[]=x) would reach string functions and crash the request.
if (!$dropped_post) {
	foreach (['board', 'thread', 'body', 'subject', 'name', 'email', 'password', 'post', 'reason', 'appeal', 'embed',
			'file_url', 'captcha_text', 'captcha_cookie', 'user_flag', 'tag', 'simple_spam', 'ban_id'] as $field) {
		if (isset($_POST[$field]) && !is_string($_POST[$field])) {
			error($config['error']['bot']);
		}
	}
}

session_start();
if (!isset($_POST['captcha_cookie']) && isset($_SESSION['captcha_cookie'])) {
	$_POST['captcha_cookie'] = $_SESSION['captcha_cookie'];
}

if (isset($_POST['delete'])) {
	// Delete

	if (!isset($_POST['board'], $_POST['password']))
		error($config['error']['bot']);

	if (empty($_POST['password'])){
		error($config['error']['invalidpassword']);
	}

	$password = hashPassword($_POST['password']);

	$delete = array();
	foreach ($_POST as $post => $value) {
		if (preg_match('/^delete_(\d+)$/', $post, $m)) {
			$delete[] = (int)$m[1];
		}
	}

	checkDNSBL();

	// Check if board exists
	if (!openBoard($_POST['board']))
		error($config['error']['noboard']);

	if ($config['board_locked']) {
		check_login($context, false);
		if (empty($mod)) error("Board is locked");
	}

	// Check if banned
	checkBan($board['uri']);

	// Check if deletion enabled
	if (!$config['allow_delete'])
		error(_('Post deletion is not allowed!'));

	if (empty($delete))
		error($config['error']['nodelete']);

	foreach ($delete as &$id) {
		$query = prepare(sprintf("SELECT `id`,`thread`,`time`,`password` FROM ``posts_%s`` WHERE `id` = :id", $board['uri']));
		$query->bindValue(':id', $id, PDO::PARAM_INT);
		$query->execute() or error(db_error($query));

		if ($post = $query->fetch(PDO::FETCH_ASSOC)) {
			$thread = false;
			if ($config['user_moderation'] && $post['thread']) {
				$thread_query = prepare(sprintf("SELECT `time`,`password` FROM ``posts_%s`` WHERE `id` = :id", $board['uri']));
				$thread_query->bindValue(':id', $post['thread'], PDO::PARAM_INT);
				$thread_query->execute() or error(db_error($query));

				$thread = $thread_query->fetch(PDO::FETCH_ASSOC);
			}

			if ($post['time'] < time() - $config['max_delete_time'] && $config['max_delete_time'] != false) {
				error(sprintf($config['error']['delete_too_late'], Format\until($post['time'] + $config['max_delete_time'])));
			}

			// Posts made without a password (NULL) can't be deleted with one.
			$owns_thread = $thread && hash_equals((string)$thread['password'], $password);
			if (!hash_equals((string)$post['password'], $password) && !$owns_thread) {
				error($config['error']['invalidpassword']);
			}


			if ($post['time'] > time() - $config['delete_time'] && !$owns_thread) {
				error(sprintf($config['error']['delete_too_soon'], Format\until($post['time'] + $config['delete_time'])));
			}

			$ip = $_SERVER['REMOTE_ADDR'];
			if (isset($_POST['file'])) {
				// Delete just the file
				deleteFile($id);
				modLog("User at $ip deleted file from their own post #$id");
			} else {
				// Delete entire post
				if (!$post['thread']) refuse_protected_thread((int)$id, (int)$post['time']);
				deletePost($id);
				modLog("User at $ip deleted their own post #$id");
			}

			$context->get(LogDriver::class)->log(
				LogDriver::INFO,
				'Deleted post: /' . $board['dir'] . $config['dir']['res'] . link_for($post) . ($post['thread'] ? '#' . $id : '')
			);
		}
	}

	buildIndex();

	$is_mod = isset($_POST['mod']) && $_POST['mod'];
	$root = $is_mod ? $config['root'] . $config['file_mod'] . '?/' : $config['root'];

	if (!isset($_POST['json_response'])) {
		header('Location: ' . $root . $board['dir'] . $config['file_index'], true, $config['redirect_http']);
	} else {
		header('Content-Type: text/json');
		echo json_encode(array('success' => true));
	}

	// We are already done, let's continue our heavy-lifting work in the background (if we run off FastCGI)
	if (function_exists('fastcgi_finish_request'))
		@fastcgi_finish_request();

	Vichan\Functions\Theme\rebuild_themes('post-delete', $board['uri']);

} elseif (isset($_POST['report'])) {
	if (!isset($_POST['board'], $_POST['reason']))
		error($config['error']['bot']);

	$report = array();
	foreach ($_POST as $post => $value) {
		if (preg_match('/^delete_(\d+)$/', $post, $m)) {
			$report[] = (int)$m[1];
		}
	}

	checkDNSBL();

	// Check if board exists
	if (!openBoard($_POST['board']))
		error($config['error']['noboard']);

	if ($config['board_locked']) {
		check_login($context, false);
		if (empty($mod)) error("Board is locked");
	}

	// Check if banned
	checkBan($board['uri']);

	if (empty($report))
		error($config['error']['noreport']);

	if (count($report) > $config['report_limit'])
		error($config['error']['toomanyreports']);

	// One address cannot bury the queue. Staff lift this by dismissing its reports on ?/reports.
	$open = prepare("SELECT COUNT(*) FROM ``reports`` WHERE INET6_ATON(`ip`) BETWEEN :lo AND :hi");
	list($lo, $hi) = imgboard_client_range();
	$open->bindValue(':lo', $lo);
	$open->bindValue(':hi', $hi);
	$open->execute() or error(db_error($open));
	if ((int)$open->fetchColumn() + count($report) > $config['report_max_open'])
		error($config['error']['toomanyreports']);

	if ($config['report_captcha']) {
		if (!isset($_POST['captcha_text'], $_POST['captcha_cookie'])) {
			error($config['error']['bot']);
		}

		try {
			$query = new NativeCaptchaQuery(
				$context->get(HttpDriver::class),
				$config['domain'],
				$config['captcha']['provider_check'],
				$config['captcha']['extra']
			);
			$success = $query->verify(
				$_POST['captcha_text'],
				$_POST['captcha_cookie']
			);

			if (!$success) {
				error($config['error']['captcha']);
			}
		} catch (RuntimeException $e) {
			$context->get(LogDriver::class)->log(LogDriver::ERROR, "Native captcha IO exception: {$e->getMessage()}");
			error($config['error']['local_io_error']);
		}
	}

	if (mb_strlen(trim($_POST['reason'])) > $config['report_max_length']) {
		error($config['error']['toolongreport']);
	}

	$reason = escape_markup_modifiers($_POST['reason']);
	markup($reason);

	foreach ($report as &$id) {
		$query = prepare(sprintf("SELECT `id`, `thread` FROM ``posts_%s`` WHERE `id` = :id", $board['uri']));
		$query->bindValue(':id', $id, PDO::PARAM_INT);
		$query->execute() or error(db_error($query));

		$post = $query->fetch(PDO::FETCH_ASSOC);
		if ($post === false) {
			$context->get(LogDriver::class)->log(LogDriver::INFO, "Failed to report non-existing post #{$id} in {$board['dir']}");
			error($config['error']['nopost']);
		}

		// The same visitor reporting the same post again adds nothing for staff.
		$query = prepare('SELECT 1 FROM ``reports`` WHERE `board` = :board AND `post` = :post AND INET6_ATON(`ip`) BETWEEN :lo AND :hi LIMIT 1');
		$query->bindValue(':board', $board['uri']);
		$query->bindValue(':post', $id, PDO::PARAM_INT);
		$query->bindValue(':lo', $lo);
		$query->bindValue(':hi', $hi);
		$query->execute() or error(db_error($query));
		if ($query->fetchColumn()) continue;

		$error = event('report', array('ip' => $_SERVER['REMOTE_ADDR'], 'board' => $board['uri'], 'post' => $post, 'reason' => $reason, 'link' => link_for($post)));
		if ($error) {
			error($error);
		}

		$context->get(LogDriver::class)->log(
			LogDriver::INFO,
			'Reported post: /'
				 . $board['dir'] . $config['dir']['res'] . link_for($post) . ($post['thread'] ? '#' . $id : '')
				 . " for \"$reason\""
		);
		$query = prepare("INSERT INTO ``reports`` VALUES (NULL, :time, :ip, :board, :post, :reason)");
		$query->bindValue(':time', time(), PDO::PARAM_INT);
		$query->bindValue(':ip', $_SERVER['REMOTE_ADDR'], PDO::PARAM_STR);
		$query->bindValue(':board', $board['uri'], PDO::PARAM_STR);
		$query->bindValue(':post', $id, PDO::PARAM_INT);
		$query->bindValue(':reason', $reason, PDO::PARAM_STR);
		$query->execute() or error(db_error($query));
		if (function_exists('imgboard_notify_item')) { imgboard_notify_item('report', '/mod.php?/reports', $config['mod']['reports'], $board['uri']); }
	}

	$is_mod = isset($_POST['mod']) && $_POST['mod'];
	$root = $is_mod ? $config['root'] . $config['file_mod'] . '?/' : $config['root'];

	if (!isset($_POST['json_response'])) {
		$index = $root . $board['dir'] . $config['file_index'];
		echo Element($config['file_page_template'], array('config' => $config, 'body' => '<div style="text-align:center"><a href="javascript:window.close()">[ ' . _('Close window') ." ]</a> <a href='$index'>[ " . _('Return') . ' ]</a></div>', 'title' => _('Report submitted!')));
	} else {
		header('Content-Type: text/json');
		echo json_encode(array('success' => true));
	}
} elseif (isset($_POST['post']) || $dropped_post) {
	if (!isset($_POST['body'], $_POST['board']) && !$dropped_post)
		error($config['error']['bot']);

	$post = array('board' => $_POST['board'], 'files' => array());

	// Check if board exists
	if (!openBoard($post['board']))
		error($config['error']['noboard']);

	// Imgboard: pass holder (inc/mod/pass.php)? Drives the pass perks below.
	$pass_user = (!$dropped_post && function_exists('imgboard_pass_current')) ? imgboard_pass_current() : null;
	$pass_skip_captcha = $pass_user && !empty($config['pass']['skip_captcha']) && !imgboard_is_hs();

	// A posted mod=1 proves nothing: only a real staff session may post on a locked board.
	if ($config['board_locked']) {
		check_login($context, false);
		if (empty($mod)) error("Board is locked");
	}

	if (!isset($_POST['email']))
		$_POST['email'] = '';

	if (!isset($_POST['subject']))
		$_POST['subject'] = '';

	if (!isset($_POST['password']))
		$_POST['password'] = '';

	// You VVILL fill in the password field!
	if (empty($_POST['password']))
		error('Spam detected; Post discarded.');

	if (isset($_POST['thread'])) {
		$post['op'] = false;
		$post['thread'] = (int)$_POST['thread'];
	} else
		$post['op'] = true;


	if (!$dropped_post) {
		if ($config['simple_spam'] && $post['op']) {
			if (!isset($_POST['simple_spam']) || strtolower($config['simple_spam']['answer']) != strtolower($_POST['simple_spam'])) {
				error($config['error']['simple_spam']);
			}
		}

		// Check if banned
		checkBan($board['uri']);

		// Imgboard: staff-only boards (e.g. /j/) only accept posts from staff.
		if (function_exists('imgboard_is_staff_board') && imgboard_is_staff_board($board['uri'])) {
			check_login($context, false);
			if (!$mod) {
				error($config['error']['noaccess']);
			}
		}

		// Imgboard: pass-only boards only accept posts from pass holders and staff.
		if (function_exists('imgboard_is_pass_board') && imgboard_is_pass_board($board['uri']) && !$pass_user) {
			check_login($context, false);
			if (!$mod) {
				error('This board is for ' . utf8tohtml(imgboard_pass_name()) . ' users only.');
			}
		}

		// example.com killswitch: while the site is down, only staff may post
		// (JSID: only the owner, Admin). Public posting is blocked.
		if (function_exists('imgboard_killswitch_mode') && ($ks_mode = imgboard_killswitch_mode()) !== 'none') {
			check_login($context, false);
			$ks_ok = $mod && ($ks_mode !== 'jsid' || (int)($mod['real_type'] ?? $mod['type'] ?? 0) === 40);
			if (!$ks_ok) {
				error('The site is currently down.');
			}
		}

		// Check for CAPTCHA right after opening the board so the "return" link is in there.
		try {
			// Pass holders skip it (no provider = neither branch below runs).
			$provider = $pass_skip_captcha ? false : $config['captcha']['provider'];
			$new_thread_capt = $config['captcha']['native']['new_thread_capt'];
			$dynamic = $config['captcha']['dynamic'];

			// With our custom captcha provider
			if (($provider === 'native' && !$new_thread_capt)
				|| ($provider === 'native' && $new_thread_capt && $post['op'])) {
				$query = $context->get(NativeCaptchaQuery::class);
				$success = $query->verify($_POST['captcha_text'], $_POST['captcha_cookie']);

				if (!$success) {
					error(
						"{$config['error']['captcha']}
						<script>
							if (actually_load_captcha !== undefined)
								actually_load_captcha(
									\"{$config['captcha']['provider_get']}\",
									\"{$config['captcha']['extra']}\"
								);
						</script>"
					);
				}
			}
			// Remote 3rd party captchas.
			elseif ($provider && (!$dynamic || $dynamic === $_SERVER['REMOTE_ADDR'])) {
				$query = $context->get(RemoteCaptchaQuery::class);
				$field = $query->responseField();

				if (!isset($_POST[$field])) {
					error($config['error']['bot']);
				}
				$response = $_POST[$field];
				/*
				 * Do not query with the IP if the mode is dynamic. This config is meant for proxies and internal
				 * loopback addresses.
				 */
				$ip = $dynamic ? null : $_SERVER['REMOTE_ADDR'];

				$success = $query->verify($response, $ip);
				if (!$success) {
					error($config['error']['captcha']);
				}
			}
		} catch (RuntimeException $e) {
			$context->get(LogDriver::class)->log(LogDriver::ERROR, "Captcha IO exception: {$e->getMessage()}");
			error($config['error']['remote_io_error']);
		} catch (JsonException $e) {
			$context->get(LogDriver::class)->log(LogDriver::ERROR, "Bad JSON reply to captcha: {$e->getMessage()}");
			error($config['error']['remote_io_error']);
		}


		// Imgboard: no-JS image captcha (see captcha.php). Required to start a
		// NEW THREAD only (not for replies); mods (mod=1) are exempt, like
		// Turnstile. The answer is matched case-insensitively; each image allows one guess.
		if ((!empty($config['imgboard_captcha']) || imgboard_is_hs()) && $post['op'] && empty($_POST['mod']) && !$pass_skip_captcha) {
			$cid = isset($_COOKIE['imgboard_captcha_id']) ? (string)$_COOKIE['imgboard_captcha_id'] : '';
			$ans = isset($_POST['captcha_text']) ? trim((string)$_POST['captcha_text']) : '';
			$ok = false;
			// Some puzzles have only a few possible answers, so guessing has to run out.
			if (imgboard_rate_count('captcha') >= IMGBOARD_CAPTCHA_MAX_WRONG)
				error('Too many wrong captcha answers. Wait ten minutes and try again.');
			if ($cid !== '' && $ans !== '' && ctype_xdigit($cid) && strlen($cid) <= 50) {
				try {
					// Enforce the same 600s TTL captcha.php stamps codes with: an
					// expired code must be rejected even if its row hasn't been
					// garbage-collected yet (GC only runs when a new image is drawn).
					$cq = prepare("SELECT `text` FROM ``captchas`` WHERE `cookie` = :c AND `extra` = 'imgboard' AND `created_at` >= :min");
					$cq->bindValue(':c', $cid);
					$cq->bindValue(':min', time() - 600, PDO::PARAM_INT);
					$cq->execute();
					$crow = $cq->fetch(PDO::FETCH_ASSOC);
					if ($crow) {
						// One guess per image, right or wrong. The DELETE is the claim: of
						// simultaneous requests, only the one that removes the row may pass.
						$cd = prepare("DELETE FROM ``captchas`` WHERE `cookie` = :c AND `extra` = 'imgboard'");
						$cd->bindValue(':c', $cid);
						$cd->execute();
						$ok = $cd->rowCount() === 1 && strcasecmp((string)$crow['text'], $ans) === 0;
					}
				} catch (\Throwable $e) {
					$ok = false;
				}
			}
			if (!$ok) {
				imgboard_rate_hit('captcha', IMGBOARD_CAPTCHA_WINDOW);
				error($config['error']['captcha']);
			}
		}

		// Imgboard: Cloudflare Turnstile - required to start a NEW THREAD only
		// (not for replies). Enabled when both Turnstile keys are configured.
		if ($post['op'] && empty($_POST['mod']) && !$pass_skip_captcha
				&& function_exists('imgboard_turnstile_enabled') && imgboard_turnstile_enabled()) {
			$tstoken = $_POST['cf-turnstile-response'] ?? '';
			if ($tstoken === '' || !imgboard_turnstile_verify($tstoken, $_SERVER['REMOTE_ADDR'])) {
				error('Please complete the Turnstile challenge to start a new thread.');
			}
		}

		if (!(($post['op'] && $_POST['post'] == $config['button_newtopic']) ||
			(!$post['op'] && $_POST['post'] == $config['button_reply'])))
			error($config['error']['bot']);

		// Check the referrer
		if ($config['referer_match'] !== false) {
			$referer = $_SERVER['HTTP_REFERER'] ?? '';
			$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

			$refererMatches = false;

			if ($referer !== '') {
				$refererMatches = preg_match(
					$config['referer_match'], rawurldecode($referer)) === 1;
			}

			// Keep this fixed to your canonical site origin.
			$trustedOrigin = $config['site_url'];
			$originMatches = $origin !== '' && hash_equals($trustedOrigin, $origin);

			if (!$refererMatches && !$originMatches) {
				error($config['error']['referer']);
			}
		}

		checkDNSBL();


		if ($post['mod'] = isset($_POST['mod']) && $_POST['mod']) {
			check_login($context, false);
			if (!$mod) {
				// Liar. You're not a mod.
				error($config['error']['notamod']);
			}

			// Record the posting mod's account id so staff-board SIDs can show
			// the user id (same value as in Manage users) instead of an IP hash.
			if (isset($mod['id'])) {
				$post['mod_id'] = (int) $mod['id'];
			}

			$post['sticky'] = $post['op'] && isset($_POST['sticky']);
			$post['locked'] = $post['op'] && isset($_POST['lock']);
			$post['raw'] = isset($_POST['raw']);

			if ($mod['type'] >= MANAGER)
				$config['allowed_ext_files'] = array_merge($config['allowed_ext_files'], $config['allowed_ext_files_admin']);

			if ($post['sticky'] && !hasPermission($config['mod']['sticky'], $board['uri']))
				error($config['error']['noaccess']);
			if ($post['locked'] && !hasPermission($config['mod']['lock'], $board['uri']))
				error($config['error']['noaccess']);
			if ($post['raw'] && !hasPermission($config['mod']['rawhtml'], $board['uri']))
				error($config['error']['noaccess']);
		} elseif (!empty($mod) && function_exists('imgboard_is_staff_board') && imgboard_is_staff_board($board['uri'])) {
			// Staff posting from a staff board's public page still get their account id as SID.
			$post['mod_id'] = (int) $mod['id'];
		}

		if ($config['robot_enable'] && $config['robot_mute']) {
			checkMute();
		}
	}
	else {
		$mod = $post['mod'] = false;
	}

	//Check if thread exists
	if (!$post['op']) {
		$query = prepare(sprintf("SELECT `sticky`,`locked`,`cycle`,`sage`,`slug`,`time`,`body_nomarkup` FROM ``posts_%s`` WHERE `id` = :id AND `thread` IS NULL LIMIT 1", $board['uri']));
		$query->bindValue(':id', $post['thread'], PDO::PARAM_INT);
		$query->execute() or error(db_error());

		if (!$thread = $query->fetch(PDO::FETCH_ASSOC)) {
			// Non-existent
			error($config['error']['nonexistant']);
		}
	}
	else {
		$thread = false;
		if ($config['busy_max_threads'] > 0 && !$post['mod'] && !$dropped_post && posts_last_hour($board['uri'], true) >= $config['busy_max_threads'])
			error('This board has had a lot of new threads in the last hour. Reply to one of them, or try again later.');
	}

	// Options the OP turned on for this thread.
	$thread_opts = [];
	if ($thread) {
		$thread_opts = imgboard_thread_opts($thread['body_nomarkup']);
	} elseif ($post['op']) {
		foreach ($config['thread_opts'] as $opt) {
			if (!empty($_POST['thread_opt_' . $opt]))
				$thread_opts[] = $opt;
		}
	}
	if (!$dropped_post && ($refusal = imgboard_thread_refusal($thread_opts, $board['uri'])) !== null)
		error($refusal);
	$images_only = !$post['op'] && !$dropped_post && in_array('images', $thread_opts, true);


	// Check for an embed field
	if ($config['enable_embedding'] && isset($_POST['embed']) && !empty($_POST['embed'])) {
		// yep; validate it
		$value = $_POST['embed'];
		foreach ($config['embedding'] as &$embed) {
			if (preg_match($embed[0], $value)) {
				// Valid link
				$post['embed'] = $value;
				// This is bad, lol.
				$post['no_longer_require_an_image_for_op'] = true;
				break;
			}
		}
		if (!isset($post['embed'])) {
			error($config['error']['invalid_embed']);
		}
	}

	if (!hasPermission($config['mod']['bypass_field_disable'], $board['uri'])) {
		if ($config['field_disable_email'])
			$_POST['email'] = '';

		if ($config['field_disable_password'])
			$_POST['password'] = '';

		if ($config['field_disable_subject'] || (!$post['op'] && $config['field_disable_reply_subject']))
			$_POST['subject'] = '';
	}

	if ($config['allow_upload_by_url'] && isset($_POST['file_url']) && !empty($_POST['file_url'])) {
		$allowed_extensions = $config['allowed_ext_files'];

		// Add allowed extensions for OP, if enabled.
		if ($post['op'] && $config['allowed_ext_op']) {
			array_merge($allowed_extensions, $config['allowed_ext_op']);
		}

		try {
			$ret = download_file_from_url(
				$context->get(HttpDriver::class),
				$_POST['file_url'],
				$config['upload_by_url_timeout'],
				$allowed_extensions,
				$config['tmp'],
				$config['error']
			);
			if ($ret === false) {
				error(sprintf3($config['error']['filesize'], array(
					'filesz' => 'more than that',
					'maxsz' => number_format($config['max_filesize'])
				)));
			}
			$_FILES['file'] = $ret;
		} catch (Exception $e) {
			error($e->getMessage());
		}
	}

	$post['name'] = htmlspecialchars($config['anonymous'], ENT_QUOTES);
	$post['subject'] = $_POST['subject'];
	$post['email'] = str_replace(' ', '%20', htmlspecialchars($_POST['email']));
	$post['body'] = $_POST['body'];
	$post['password'] = hashPassword($_POST['password']);
	$post['unhashed_password'] = $_POST['password'];
	$post['unhashed_tripcode'] = '';
	$post['has_file'] = (!isset($post['embed']) && (($post['op'] && !isset($post['no_longer_require_an_image_for_op']) && $config['force_image_op']) || count($_FILES) > 0));

	if ($images_only && !$post['has_file'])
		error('This thread is for images only. Every reply needs an image.');

	if (!$dropped_post) {

		if (!($post['has_file'] || isset($post['embed'])) || (($post['op'] && $config['force_body_op']) || (!$post['op'] && $config['force_body'] && !$images_only))) {
			$stripped_whitespace = preg_replace('/[\s]/u', '', $post['body']);
			if ($stripped_whitespace == '') {
				error($config['error']['tooshort_body']);
			}
		}

		if (!$post['op']) {
			// Check if thread is locked
			// but allow mods to post
			if ($thread['locked'] && !hasPermission($config['mod']['postinlocked'], $board['uri']))
				error($config['error']['locked']);

			$numposts = numPosts($post['thread']);

			if ($config['reply_hard_limit'] != 0 && $config['reply_hard_limit'] <= $numposts['replies'])
				error($config['error']['reply_hard_limit']);

			if ($post['has_file'] && $config['image_hard_limit'] != 0 && $config['image_hard_limit'] <= $numposts['images'])
				error($config['error']['image_hard_limit']);
		}
	}
	else {
		if (!$post['op']) {
			$numposts = numPosts($post['thread']);
		}
	}

	if ($post['has_file']) {
		// Safety net: if this upload is rejected (banned hash, filter, oversize, any error)
		// the raw temp file could be illegal content. Shred every uploaded temp still on
		// disk at request end; a successful post has already moved its file out of temp, so
		// this only ever hits the leftovers of a rejected upload.
		register_shutdown_function(function () {
			if (!function_exists('file_shred') || empty($_FILES)) { return; }
			foreach ($_FILES as $f) {
				foreach ((array)($f['tmp_name'] ?? []) as $t) {
					if (is_string($t) && $t !== '' && @is_uploaded_file($t)) { file_shred($t); }
				}
			}
		});
		// Determine size sanity
		$size = 0;
		if ($config['multiimage_method'] == 'split') {
			foreach ($_FILES as $key => $file) {
				$size += $file['size'];
			}
		} elseif ($config['multiimage_method'] == 'each') {
			foreach ($_FILES as $key => $file) {
				if ($file['size'] > $size) {
					$size = $file['size'];
				}
			}
		} else {
			error(_('Unrecognized file size determination method.'));
		}

		if ($size > $config['max_filesize'])
			error(sprintf3($config['error']['filesize'], array(
				'sz' => number_format($size),
				'filesz' => number_format($size),
				'maxsz' => number_format($config['max_filesize'])
			)));
		$post['filesize'] = $size;
	}


	$post['capcode'] = false;
	$trip = '';

	// The Name field carries the name, the tripcode and (for staff) the capcode in one box,
	// vichan-native: "name#pass" is a tripcode, "name##pass" a secure tripcode, and
	// "name ## Capcode" a staff capcode (the space after ## tells it apart from a secure
	// trip). Stored raw; the Post class escapes name/subject with utf8tohtml at display.
	$name_allowed = !$config['field_disable_name']
		|| ($mod && hasPermission($config['mod']['bypass_field_disable'], $board['uri']));
	$raw_name = ($name_allowed && is_string($_POST['name'] ?? null)) ? trim($_POST['name']) : '';

	// Staff capcode: "## <text>" at the end of the name. A defined custom capcode enforces its
	// own role/member restrictions on everyone (Managers included); an undefined name is an ad-hoc
	// capcode for Manager+, and lower ranks otherwise post their own role capcode. The text is
	// escaped and length-capped since it renders to everyone.
	if ($mod && $raw_name !== '' && hasPermission($config['mod']['capcode_box'], $board['uri'])
			&& preg_match('/^(.*?)\s*##\s+(.+)$/u', $raw_name, $m)) {
		$want = mb_substr(trim($m[2]), 0, 30);
		$type = (int)$mod['type'];
		$def = ($want !== '' && function_exists('imgboard_capcode_resolve')) ? imgboard_capcode_resolve($want) : null;
		if ($def !== null) {
			// A defined capcode (built-in role or custom): enforce its min rank + member lock
			// on everyone, so it can't be used by typing it as free text.
			if ($type < $def['minrank'] || !imgboard_capcode_members_ok($def['members'], $mod))
				error('You are not allowed to use the ## ' . htmlspecialchars($want, ENT_QUOTES, 'UTF-8') . ' capcode.');
			$post['capcode'] = mb_substr(htmlspecialchars($def['name'], ENT_QUOTES, 'UTF-8'), 0, 50);
		} elseif ($type >= IMGBOARD_ROLE_RANKS['Manager']) {
			if ($want !== '')
				$post['capcode'] = mb_substr(htmlspecialchars($want, ENT_QUOTES, 'UTF-8'), 0, 50);
		} elseif (($role_cap = imgboard_role_capcode($type)) !== null) {
			$post['capcode'] = $role_cap;
		}
		if ($post['capcode'] !== false)
			$raw_name = $m[1];
	}

	// Tripcode from what is left of the name. Non-staff tripcodes need the name field and the
	// board not to have tripcodes disabled; boards without the name field are anonymous.
	$may_trip = (!$config['field_disable_name'] && ($mod || !$config['disable_tripcodes']))
		|| ($mod && hasPermission($config['mod']['tripcode_box'], $board['uri']));
	if ($raw_name !== '' && preg_match('/^([^#]*)(##?)([^#].*)$/u', $raw_name, $tm)) {
		if ($may_trip) {
			$post['unhashed_tripcode'] = mb_substr($tm[2] . $tm[3], 0, 64);
			$res = generate_tripcode($raw_name);
			$raw_name = (string)($res[0] ?? '');
			$trip = $res[1] ?? '';
		} else {
			// Tripcodes not allowed here: drop the "#..." rather than post it as a name.
			$raw_name = $tm[1];
		}
	}

	if ($name_allowed && $raw_name !== '')
		$post['name'] = $raw_name;

	// example.com nameroll: on boards with no name field, a non-staff post gets a random name
	// from the list (?/nameroll) unless it contains a ">" anywhere.
	$post['trip'] = $trip;
	if (!$mod && $config['field_disable_name'] && $trip === '' && function_exists('imgboard_nameroll_pick')) {
		$rolled = imgboard_nameroll_pick((string)$post['body'], $board['uri']);
		if ($rolled !== null) $post['name'] = htmlspecialchars($rolled, ENT_QUOTES);
	}

	list($options, $email) = imgboard_post_options((string)$_POST['email']);
	$supersage = in_array('supersage', $options, true);
	$anonymous = in_array('anonymous', $options, true);
	$noko = in_array('nonoko', $options, true) ? false : ($config['always_noko'] || in_array('noko', $options, true));
	// Everything that decides about bumping looks for exactly "sage".
	if ($supersage || in_array('sage', $options, true))
		$post['email'] = 'sage';
	elseif ($options)
		$post['email'] = str_replace(' ', '%20', htmlspecialchars($email));
	if ($anonymous) {
		$post['name'] = htmlspecialchars($config['anonymous'], ENT_QUOTES);
		$post['trip'] = '';
	}

	if ($post['has_file']) {
		$i = 0;
		foreach ($_FILES as $key => $file) {
			if (!in_array($file['error'], array(UPLOAD_ERR_NO_FILE, UPLOAD_ERR_OK))) {
				error(sprintf3($config['error']['phpfileserror'], array(
					'index' => $i+1,
					'code' => $file['error']
				)));
			}

			if ($file['size'] && $file['tmp_name']) {
				$file['filename'] = urldecode($file['name']);
				$file['extension'] = strtolower(mb_substr($file['filename'], mb_strrpos($file['filename'], '.') + 1));
				if (isset($config['filename_func']))
					$file['file_id'] = $config['filename_func']($file);
				else {
					// Stored name: the unix epoch timestamp plus three random lowercase letters. Visitors'
					// files get a long one until they are approved: see imgboard_short_file_names().
					$file['file_id'] = time() . ($mod ? imgboard_random_letters(3) : bin2hex(random_bytes(10)));
				}

				if (sizeof($_FILES) > 1)
					$file['file_id'] .= "-$i";

				$file['file'] = $board['dir'] . $config['dir']['img'] . $file['file_id'] . '.' . $file['extension'];
				$file['thumb'] = $board['dir'] . $config['dir']['thumb'] . $file['file_id'] . '.' . ($config['thumb_ext'] ? $config['thumb_ext'] : $file['extension']);
				$post['files'][] = $file;
				$i++;
			}
		}
	}

	if (empty($post['files'])) $post['has_file'] = false;

	if (!$dropped_post) {
		// Check for a file
		if ($post['op'] && !isset($post['no_longer_require_an_image_for_op'])) {
			if (!$post['has_file'] && $config['force_image_op'])
				error($config['error']['noimage']);
		}

		// Check for too many files
		if (sizeof($post['files']) > $config['max_images'])
			error($config['error']['toomanyimages']);
	}

	foreach (['name', 'email', 'subject'] as $field) $post[$field] = imgboard_strip_deceptive((string)$post[$field]);
	$post['body'] = imgboard_strip_deceptive((string)$post['body'], false);

	if ($config['strip_combining_chars']) {
		$post['name'] = strip_combining_chars($post['name']);
		$post['email'] = strip_combining_chars($post['email']);
		$post['subject'] = strip_combining_chars($post['subject']);
		$post['body'] = strip_combining_chars($post['body']);
	}

	if (!$dropped_post) {
		// Check string lengths
		if (mb_strlen($post['name']) > 35)
			error(sprintf($config['error']['toolong'], 'name'));
		if (mb_strlen($post['email']) > 30)
			error(sprintf($config['error']['toolong'], 'email'));
		if (mb_strlen($post['unhashed_password']) > 64)
			error(sprintf($config['error']['toolong'], 'password'));
		if (mb_strlen($post['subject']) > 100)
			error(sprintf($config['error']['toolong'], 'subject'));
		if (!$mod && mb_strlen($post['body']) > $config['max_body'])
			error($config['error']['toolong_body']);
		if (!$mod && substr_count($post['body'], "\n") >= $config['maximum_lines'])
			error($config['error']['toomanylines']);
	}
	wordfilters($post['body']);

	$post['body'] = escape_markup_modifiers($post['body']);

	if ($mod && isset($post['raw']) && $post['raw']) {
		$post['body'] .= "\n<tinyboard raw html>1</tinyboard>";
	}

	if (!$dropped_post)
	if (($config['country_flags'] || in_array('flags', $thread_opts)) && !($config['allow_no_country'] && isset($_POST['no_country']))) {
		// example.com sits behind Cloudflare, which stamps the client's country
		// in the CF-IPCountry header - use that instead of a GeoIP database.
		$country_code = strtolower($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '');
		// Skip Cloudflare's non-country / unknown codes.
		// The header is only trustworthy behind Cloudflare, and it lands inside post markup:
		// accept nothing but a two-letter code.
		if (preg_match('/^[a-z]{2}$/D', $country_code) && !in_array($country_code, array('eu', 'ap', 'o1', 'a1', 'a2', 'xx'))) {
			$post['body'] .= "\n<tinyboard flag>" . $country_code . "</tinyboard>" .
				"\n<tinyboard flag alt>" . strtoupper($country_code) . "</tinyboard>";
		}
	}

	if ($config['user_flag'] && isset($_POST['user_flag']) && !empty($_POST['user_flag'])) {
		$user_flag = $_POST['user_flag'];

		if (!is_string($user_flag) || !isset($config['user_flags'][$user_flag])) {
			error(_('Invalid flag selection!'));
		}

		$flag_alt = isset($user_flag_alt) ? $user_flag_alt : $config['user_flags'][$user_flag];

		$post['body'] .= "\n<tinyboard flag>" . strtolower($user_flag) . "</tinyboard>" .
			"\n<tinyboard flag alt>" . $flag_alt . "</tinyboard>";
	}

	if ($anonymous)
		$post['body'] .= "\n<tinyboard anonymous>1</tinyboard>";

	if ($post['op'] && $thread_opts) {
		$post['body'] .= "\n<tinyboard thread opts>" . implode(',', $thread_opts) . "</tinyboard>";
	}

	if ($config['allowed_tags'] && $post['op'] && is_string($_POST['tag'] ?? null) && isset($config['allowed_tags'][$_POST['tag']])) {
		$post['body'] .= "\n<tinyboard tag>" . $_POST['tag'] . "</tinyboard>";
	}

	if (!$dropped_post)
		if ($config['proxy_save'] && isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
		$proxy = preg_replace("/[^0-9a-fA-F.,: ]/", '', $_SERVER['HTTP_X_FORWARDED_FOR']);
		$post['body'] .= "\n<tinyboard proxy>".$proxy."</tinyboard>";
	}

	// Imgboard: poll creation. Builds a poll from the post-form fields and
	// attaches it via the <tinyboard poll> modifier, which markup() renders as
	// an embedded iframe (/poll.php). Must run before body_nomarkup/markup.
	if ($config['enable_polls'] && isset($_POST['poll-choices'])) {
		$choices = $_POST['poll-choices'];
		if (!is_array($choices) || array_filter($choices, fn($c) => !is_string($c))) error('Invalid data for poll choices.');
		$choices = array_values(array_filter(array_map('trim', $choices), fn($c) => $c !== ''));
		$choice_count = count($choices);
		if ($choice_count < 2) error('Polls must have at least two choices.');
		if (!hasPermission($config['mod']['bypass_poll_choice_limit'], $board['uri']) && $choice_count > $config['max_poll_choices'])
			error('Polls cannot have more than ' . $config['max_poll_choices'] . ' choices.');
		foreach ($choices as $choice) {
			if (mb_strlen($choice) > $config['max_poll_choice_length'])
				error('Poll choices must be under ' . $config['max_poll_choice_length'] . ' characters.');
		}
		$poll_flags = array();
		if (!empty($_POST['poll-expires'])) {
			$dur = is_string($_POST['poll-expires']) ? Bans::parse_time($_POST['poll-expires']) : false;
			if ($dur === false) error('Invalid poll expiration time.');
			$poll_flags['expires'] = ($dur > time()) ? $dur : time() + $dur;
		}
		if (!empty($_POST['poll-multiple-choice']))      $poll_flags['multiple_choice'] = 1;
		if (!empty($_POST['poll-reveal-on-expiration']))  $poll_flags['reveal_on_expiration'] = 1;
		elseif (!empty($_POST['poll-hide-results']))      $poll_flags['hide_results'] = 1;
		// A poll is served on its own (poll.php), so it cannot wait in the link queue: no links in it.
		if (empty($post['mod']) && imgboard_detect_links(implode("\n", $choices)))
			error('Links are not allowed in poll choices.');
		$post['poll_text'] = implode("\n", $choices); // for the word filter
		$poll_id = create_poll($choices, $poll_flags);
		imgboard_if_refused(fn() => delete_poll($poll_id));
		$post['body'] .= "\r\n<tinyboard poll>" . $poll_id . "</tinyboard>";
	}

	$post['body_nomarkup'] = strip_symbols($post['body']);
	imgboard_check_cites($post['body_nomarkup']);

	$post['tracked_cites'] = markup($post['body'], true);


	if ($post['has_file']) {
		$allhashes = '';

		foreach ($post['files'] as $key => &$file) {
			if ($post['op'] && $config['allowed_ext_op']) {
				if (!in_array($file['extension'], $config['allowed_ext_op']))
					error($config['error']['unknownext']);
			}
			elseif (!in_array($file['extension'], $config['allowed_ext']) && !in_array($file['extension'], $config['allowed_ext_files']))
				error($config['error']['unknownext']);

			$file['is_an_image'] = !in_array($file['extension'], $config['allowed_ext_files']);
			if ($images_only && !$file['is_an_image'])
				error('This thread is for images only. Other files are not allowed.');

			// Truncate filename if it is too long
			$file['filename'] = mb_substr(imgboard_strip_deceptive($file['filename']), 0, $config['max_filename_len']);

			$upload = $file['tmp_name'];

			if (!is_readable($upload))
				error($config['error']['nomove']);

			$hash = md5_hash_of_file($config, $upload);

			$file['hash'] = $hash;
			$allhashes .= $hash;
		}

		if (count ($post['files']) == 1) {
			$post['filehash'] = $hash;
		}
		else {
			$post['filehash'] = md5($allhashes);
		}
	}

	if (!hasPermission($config['mod']['bypass_filters'], $board['uri']) && !$dropped_post) {
		require_once 'inc/filters.php';

		// Pass holders post faster: shorter flood waits (also applies to the OCR re-check).
		if ($pass_user) {
			imgboard_pass_soften_filters();
		}

		imgboard_post_lock();
		do_filters($post);
	}

	// Darknet link block (general mechanic; off unless a site enables it). Runs regardless of
	// bypass_filters so it can't be dodged; staff of post_darknet_links rank are exempt.
	if (function_exists('imgboard_enforce_darknet_link_block')) {
		imgboard_enforce_darknet_link_block($post, $board['uri']);
	}

	if ($post['has_file']) {
		foreach ($post['files'] as $key => &$file) {
		$stored = [$file['file'], $file['thumb']];
		imgboard_if_refused(fn() => array_map('file_shred', $stored));
		if ($file['is_an_image']) {
			if ($config['ie_mime_type_detection'] !== false) {
				// Check IE MIME type detection XSS exploit
				$buffer = file_get_contents($file['tmp_name'], false, null, 0, 255);
				if (preg_match($config['ie_mime_type_detection'], $buffer)) {
					undoImage($post);
					error($config['error']['mime_exploit']);
				}
			}

			require_once 'inc/image.php';

			// find dimensions of an image using GD, with an Imagick fallback for valid
			// WebP variants that getimagesize() can't read (see inc/image.php)
			if (!$size = imgboard_image_probe($file['tmp_name'])) {
				error($config['error']['invalidimg']);
			}
			if (!in_array($size[2], array(IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_JPEG, IMAGETYPE_BMP, IMAGETYPE_WEBP))) {
				error($config['error']['invalidimg']);
			}
			if ($size[0] > $config['max_width'] || $size[1] > $config['max_height']) {
				error($config['error']['maxsize']);
			}

			imgboard_make_room_for_image($size[0], $size[1]);

			$file['exif_stripped'] = false;
			// Formats that carry camera / GPS metadata. A GIF can hold comments, but only exiftool keeps it moving.
			$file_image_has_operable_metadata = in_array($size[2], array(IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP))
				|| ($size[2] === IMAGETYPE_GIF && $config['use_exiftool']);

			if ($file_image_has_operable_metadata && $config['convert_auto_orient']) {
				// The following code corrects the image orientation.
				// Currently only works with the 'convert' option selected but it could easily be expanded to work with the rest if you can be bothered.
				if (!($config['redraw_image'] || (($config['strip_exif'] && !$config['use_exiftool'])))) {
					if (in_array($config['thumb_method'], array('convert', 'convert+gifsicle', 'gm', 'gm+gifsicle'))) {
						$exif = @exif_read_data($file['tmp_name']);
						$gm = in_array($config['thumb_method'], array('gm', 'gm+gifsicle'));
						if (isset($exif['Orientation']) && $exif['Orientation'] != 1) {
							$error = shell_exec_error(($gm ? 'gm ' : '') . 'convert ' .
									escapeshellarg($file['tmp_name']) . ' -auto-orient ' . escapeshellarg($file['tmp_name']));

							if ($error)
								error(_('Could not auto-orient image!'), null, $error);
							$size = @getimagesize($file['tmp_name']);
						}
					}
				}
			}

			// create image object
			$image = new Image($file['tmp_name'], $file['extension'], $size);
			if ($image->size->width > $config['max_width'] || $image->size->height > $config['max_height']) {
				$image->delete();
				error($config['error']['maxsize']);
			}

			$file['width'] = $image->size->width;
			$file['height'] = $image->size->height;

			if ($config['spoiler_images'] && isset($_POST['spoiler'])) {
				$file['thumb'] = 'spoiler';

				$size = @getimagesize($config['spoiler_image']);
				$file['thumbwidth'] = $size[0];
				$file['thumbheight'] = $size[1];
			} elseif ($config['minimum_copy_resize'] &&
				$image->size->width <= $config['thumb_width'] &&
				$image->size->height <= $config['thumb_height'] &&
				$file['extension'] == ($config['thumb_ext'] ? $config['thumb_ext'] : $file['extension'])) {

				// Copy, because there's nothing to resize
				copy($file['tmp_name'], $file['thumb']);

				$file['thumbwidth'] = $image->size->width;
				$file['thumbheight'] = $image->size->height;
			} else {
				$thumb = $image->resize(
					$config['thumb_ext'] ? $config['thumb_ext'] : $file['extension'],
					$post['op'] ? $config['thumb_op_width'] : $config['thumb_width'],
					$post['op'] ? $config['thumb_op_height'] : $config['thumb_height']
				);

				$thumb->to($file['thumb']);

				$file['thumbwidth'] = $thumb->width;
				$file['thumbheight'] = $thumb->height;

				$thumb->_destroy();
			}

			$dont_copy_file = false;

			if ($config['redraw_image'] || ($file_image_has_operable_metadata && !$file['exif_stripped'] && $config['strip_exif'])) {
				if (!$config['redraw_image'] && $config['use_exiftool']) {
					try {
						$file['size'] = strip_image_metadata($file['tmp_name']);
					} catch (RuntimeException $e) {
						$context->get(LogDriver::class)->log(LogDriver::ERROR, "Could not strip image metadata: {$e->getMessage()}");
						// Since EXIF metadata can contain sensitive info, fail the request.
						error(_('Could not strip EXIF metadata!'));
					}
				} else {
					$image->to($file['file']);
					$dont_copy_file = true;
				}
			}
			$image->destroy();
		} else {
			// not an image
			$file['thumb'] = 'file';

			// Phone photos and videos carry GPS data too. (exiftool cannot rewrite WebM or ICO.)
			if ($config['strip_exif'] && $config['use_exiftool']
					&& in_array($file['extension'], array('heic', 'heif', 'avif', 'tif', 'tiff', 'jxl', 'mp4', 'psd'))) {
				try {
					$file['size'] = $file['extension'] === 'psd' ? strip_psd_metadata($file['tmp_name']) : strip_image_metadata($file['tmp_name']);
				} catch (RuntimeException $e) {
					$context->get(LogDriver::class)->log(LogDriver::ERROR, "Could not strip file metadata: {$e->getMessage()}");
					error(_('Could not strip EXIF metadata!'));
				}
			}

			$size = @getimagesize(sprintf($config['file_thumb'],
				isset($config['file_icons'][$file['extension']]) ?
					$config['file_icons'][$file['extension']] : $config['file_icons']['default']));
			$file['thumbwidth'] = $size[0];
			$file['thumbheight'] = $size[1];
			$dont_copy_file = false;
		}

		if ($config['tesseract_ocr'] && $file['thumb'] != 'file') { // Let's OCR it!
			$fname = $file['tmp_name'];

			if ($file['height'] > 500 || $file['width'] > 500) {
				$fname = $file['thumb'];
			}

			if ($fname !== 'spoiler') { // We don't have that much CPU time, do we?
				try {
					$txt = ocr_image($config, $fname);
					if ($txt !== '') {
						// This one has an effect, that the body is appended to a post body. So you can write a correct
						// spamfilter.
						$post['body_nomarkup'] .= "<tinyboard ocr image $key>" . htmlspecialchars($txt) . "</tinyboard>";
					}
				} catch (RuntimeException $e) {
					$context->get(LogDriver::class)->log(LogDriver::ERROR, "Could not OCR image: {$e->getMessage()}");
				}
			}
		}

		if (!$dont_copy_file) {
			if (isset($file['file_tmp'])) {
				if (!@rename($file['tmp_name'], $file['file']))
					error($config['error']['nomove']);
				chmod($file['file'], 0644);
			} elseif (!@move_uploaded_file($file['tmp_name'], $file['file']))
				error($config['error']['nomove']);
			}
		}

		if ($config['image_reject_repost']) {
			if ($p = getPostByHash($post['filehash'])) {
				undoImage($post);
				error(sprintf($config['error']['fileexists'],
					($post['mod'] ? $config['root'] . $config['file_mod'] . '?/' : $config['root']) .
					($board['dir'] . $config['dir']['res'] .
						($p['thread'] ?
							$p['thread'] . '.html#' . $p['id']
						:
							$p['id'] . '.html'
						))
				));
			}
		} else if (!$post['op'] && $config['image_reject_repost_in_thread']) {
			if ($p = getPostByHashInThread($post['filehash'], $post['thread'])) {
				undoImage($post);
				error(sprintf($config['error']['fileexistsinthread'],
					($post['mod'] ? $config['root'] . $config['file_mod'] . '?/' : $config['root']) .
					($board['dir'] . $config['dir']['res'] .
						($p['thread'] ?
							$p['thread'] . '.html#' . $p['id']
						:
							$p['id'] . '.html'
						))
				));
			}
		}
		}

	// Do filters again if OCRing
	if ($config['tesseract_ocr'] && !hasPermission($config['mod']['bypass_filters'], $board['uri']) && !$dropped_post) {
		do_filters($post);
	}

	if (!hasPermission($config['mod']['postunoriginal'], $board['uri']) && $config['robot_enable'] && checkRobot($post['body_nomarkup']) && !$dropped_post) {
		undoImage($post);
		if ($config['robot_mute']) {
			error(sprintf($config['error']['muted'], mute()));
		} else {
			error($config['error']['unoriginal']);
		}
	}


	// Imgboard: reject posts containing an active blocked word or link
	// (moderators are exempt). Clean up any uploaded file first.
	// Every poster gets the id cookie before anything below can ban them.
	if (function_exists('imgboard_issue_visitor_id')) {
		imgboard_issue_visitor_id();
	}

	if (empty($post['mod']) && function_exists('imgboard_blocklist_match_post')
			&& imgboard_blocklist_match_post($post) !== null) {
		undoImage($post);
		// A blocked word or link never bans the poster and never reveals the filter: they get
		// the ordinary flood message, so staff can keep the lists loose without a mishap
		// banning an innocent post or tipping anyone off. The attempt is archived to ?/deleted
		// (deduped + capped, pentest M1) so staff can review it; a blocked LINK is stripped
		// from the stored copy first (it may point at illegal content), blocked WORDS are kept.
		$has_link = function_exists('imgboard_blocklist_post_has_link') && imgboard_blocklist_post_has_link($post);
		$archive_post = ($has_link && function_exists('imgboard_blocklist_redact_links'))
			? imgboard_blocklist_redact_links($post) : $post;
		if (function_exists('imgboard_archive_rejected_post'))
			imgboard_archive_rejected_post($archive_post, $has_link ? 'Blocked link (auto-filtered)' : 'Blocked word (auto-filtered)', false, 'blocklist');
		error($config['error']['flood']);
	}

	// Imgboard: reject posts from IPs on the StopForumSpam abuser list when auto-reject
	// is enabled. Known spammers only - VPN/proxy users are intentionally NOT blocked.
	if (empty($post['mod']) && !empty($config['imgboard_sfs']['reject']) && function_exists('imgboard_ip_sfs')) {
		$sfs = imgboard_ip_sfs($_SERVER['REMOTE_ADDR'] ?? '');
		if (!empty($sfs['listed'])) {
			undoImage($post);
			error(_('Your IP address is listed as a known spam source (StopForumSpam).'));
		}
	}

	if (empty($post['mod']) && imgboard_abuse_rejects($_SERVER['REMOTE_ADDR'] ?? '')) {
		undoImage($post);
		error('Your IP address has been reported for abuse too often to post here.');
	}

	// Imgboard: VPN/proxy posting block (?/Blocks -> VPN/proxy, Manager+). Off by default;
	// refuses posts from known VPN/proxy IPs when the "block posting" switch is on. Staff
	// posts (empty check) are exempt.
	if (empty($post['mod']) && function_exists('imgboard_vpn_block_posting_on')
			&& imgboard_vpn_block_posting_on()
			&& imgboard_vpn_ip_listed($_SERVER['REMOTE_ADDR'] ?? '')) {
		undoImage($post);
		error($config['error']['vpn_block'] ?? _('Posting from VPNs and proxies is currently disabled.'));
	}

	// Imgboard: refuse files whose hash a mod has banned (Reject + hashban).
	if (empty($post['mod']) && $post['has_file'] && function_exists('imgboard_filehash_is_banned')) {
		$hashes = [];
		if (!empty($post['filehash'])) $hashes[] = $post['filehash'];
		foreach ($post['files'] as $f) { if (isset($f['hash'])) $hashes[] = $f['hash']; }
		if (imgboard_filehash_is_banned($hashes)) {
			undoImage($post);
			error('That file has been banned.');
		}
	}

	// example.com poster identification (shown next to the IP for mods):
	//   cookie_id - a persistent random per-visitor cookie
	//   hwid      - a device fingerprint derived from request headers
	$post['cookie_id'] = imgboard_issue_visitor_id();
	$post['hwid'] = substr(sha1('imgboard-hwid' . $config['cookies']['salt']
		. ($_SERVER['HTTP_USER_AGENT'] ?? '') . '|'
		. ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '') . '|'
		. ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '')), 0, 16);

	// Client-side browser fingerprint: DTEG (js/dteg/) computes a stable hash
	// and stores it in the imgboard_fp cookie; fp.php keeps the full un-hashed
	// signal breakdown keyed to the same cookie id for the mod panel.
	$post['fp_hash'] = (isset($_COOKIE['imgboard_fp']) && preg_match('/^[a-f0-9]{8,32}$/', $_COOKIE['imgboard_fp']))
		? $_COOKIE['imgboard_fp'] : null;

	// Fingerprint history: what every poster's browser sent, JavaScript or not.
	if (function_exists('imgboard_fp_log')) {
		imgboard_fp_log('post', ['cookie_id' => $post['cookie_id'], 'hwid' => $post['hwid'],
			'fp_hash' => $post['fp_hash'], 'stable_hash' => $post['fp_hash'], 'board' => $board['uri']]);
	}

	// VPN/proxy flag (shown next to the IP for mods) + per-post Poster ID.
	$post['is_vpn'] = (function_exists('imgboard_ip_is_vpn') && imgboard_ip_is_vpn($_SERVER['REMOTE_ADDR'])) ? 1 : 0;
	$post['show_poster_id'] = isset($_POST['show_id']) || in_array('ids', $thread_opts) ? 1 : 0;

	// Remove board directories before inserting them into the database.
	if ($post['has_file']) {
		foreach ($post['files'] as $key => &$file) {
			$file['file_path'] = $file['file'];
			$file['thumb_path'] = $file['thumb'];
			$file['file'] = mb_substr($file['file'], mb_strlen($board['dir'] . $config['dir']['img']));
			if ($file['is_an_image'] && $file['thumb'] != 'spoiler')
				$file['thumb'] = mb_substr($file['thumb'], mb_strlen($board['dir'] . $config['dir']['thumb']));
		}
	}

	$post = (object)$post;
	$post->files = array_map(function($a) { return (object)$a; }, $post->files);

	$error = event('post', $post);
	$post->files = array_map(function($a) { return (array)$a; }, $post->files);

	if ($error) {
		undoImage((array)$post);
		error($error);
	}
	$post = (array)$post;

	$post['num_files'] = sizeof($post['files']);

	$post['pass_id'] = $pass_user ? (int)$pass_user['id'] : null;

	// Pass holder: post() publishes their files without Media Pending Approval.
	$post['pass'] = ($pass_user && !empty($config['pass']['skip_file_approval'])) ? (int)$pass_user['id'] : 0;

	// example.com Post Pending approval: when enabled, hold a non-staff post for
	// staff approval instead of publishing it. The uploaded files are already on
	// disk; imgboard_ppa_hold() stashes the post, shows the poster an "awaiting
	// approval" page and stops here, so nothing is inserted or built.
	// Hidden-service (Tor/I2P) posts are ALWAYS held: the source is unbannable, so
	// pre-moderation is the only way to keep illegal content from going public.
	if (empty($post['mod']) && imgboard_csam_doubtful($post))
		$post['held_for'] = 'It may be about child abuse material. Look at it before you let it through.';
	if (empty($post['mod']) && function_exists('imgboard_ppa_enabled')
			&& (isset($post['held_for']) || ((imgboard_ppa_enabled($board['uri']) || ($config['busy_hold_posts'] > 0 && posts_last_hour($board['uri']) >= $config['busy_hold_posts']))
					&& !($pass_user && !empty($config['pass']['skip_ppa'])))
				|| imgboard_is_hs())) {
		imgboard_fp_after_post($board['uri'], 0, $post['fp_hash']);
		imgboard_ppa_hold($board['uri'], $post);
	}

	if ($post['pass']) {
		$post['files'] = imgboard_short_file_names($post['files'], $board['dir']);
		imgboard_if_refused(fn() => undoImage($post));
	}

	$post['id'] = $id = post($post);
	imgboard_post_accepted();
	$post['slug'] = slugify($post);
	if (empty($post['mod'])) imgboard_fp_after_post($board['uri'], (int)$id, $post['fp_hash']);

	// Imgboard: if this non-staff post entered the approval queue (a file -> MPA, or an
	// external link -> LPA), notify staff (offline push; open tabs poll it themselves).
	if (empty($post['mod']) && function_exists('imgboard_notify_pending')
			&& ((!empty($post['has_file']) && empty($post['pass']))
				|| (function_exists('imgboard_post_has_link') && imgboard_post_has_link($post)))) {
		imgboard_notify_pending($board['uri']);
	}

	if ($dropped_post && $dropped_post['from_nntp']) {
		$query = prepare("INSERT INTO ``nntp_references`` (`board`, `id`, `message_id`, `message_id_digest`, `own`, `headers`) VALUES ".
			"(:board , :id , :message_id , :message_id_digest , false, :headers)");

		$query->bindValue(':board', $dropped_post['board']);
		$query->bindValue(':id', $id);
		$query->bindValue(':message_id', $dropped_post['msgid']);
		$query->bindValue(':message_id_digest', sha1($dropped_post['msgid']));
		$query->bindValue(':headers', $dropped_post['headers']);
		$query->execute() or error(db_error($query));
	}	// ^^^^^ For inbound posts  ^^^^^
	elseif ($config['nntpchan']['enabled'] && $config['nntpchan']['group']) {
		// vvvvv For outbound posts vvvvv

		require_once('inc/nntpchan/nntpchan.php');
		$msgid = gen_msgid($post['board'], $post['id']);

		list($headers, $files) = post2nntp($post, $msgid);

		$message = gen_nntp($headers, $files);

		$query = prepare("INSERT INTO ``nntp_references`` (`board`, `id`, `message_id`, `message_id_digest`, `own`, `headers`) VALUES ".
			"(:board , :id , :message_id , :message_id_digest , true , :headers)");

		$query->bindValue(':board', $post['board']);
		$query->bindValue(':id', $post['id']);
		$query->bindValue(':message_id', $msgid);
		$query->bindValue(':message_id_digest', sha1($msgid));
		$query->bindValue(':headers', json_encode($headers));
		$query->execute() or error(db_error($query));

		// Let's broadcast it!
		nntp_publish($message, $msgid);
	}

	insertFloodPost($post);
	imgboard_post_lock(true);

	// Handle cyclical threads
	if (!$post['op'] && isset($thread['cycle']) && $thread['cycle']) {
		delete_cyclical_posts($board['uri'], $post['thread'], $config['cycle_limit']);
	}

	if (isset($post['antispam_hash'])) {
		incrementSpamHash($post['antispam_hash']);
	}

	if (isset($post['tracked_cites']) && !empty($post['tracked_cites'])) {
		$insert_rows = array();
		foreach ($post['tracked_cites'] as $cite) {
			$insert_rows[] = '(' .
				$pdo->quote($board['uri']) . ', ' . (int)$id . ', ' .
				$pdo->quote($cite[0]) . ', ' . (int)$cite[1] . ')';
		}
		query('INSERT INTO ``cites`` VALUES ' . implode(', ', $insert_rows)) or error(db_error());
	}

	if (!$post['op'] && strtolower($post['email']) != 'sage' && !$thread['sage'] && !thread_too_old_to_bump((int)$thread['time']) && ($config['reply_limit'] == 0 || $numposts['replies']+1 < $config['reply_limit'])) {
		bumpThread($post['thread']);
	} elseif (!$post['op'] && $supersage) {
		imgboard_supersage((int)$post['thread']);
	}

	if (isset($_SERVER['HTTP_REFERER'])) {
		// Tell Javascript that we posted successfully
		$js = json_decode(is_string($_COOKIE[$config['cookies']['js']] ?? null) ? $_COOKIE[$config['cookies']['js']] : '');
		if (!is_object($js)) $js = (object)array();
		// Tell it to delete the cached post for referer
		$js->{$_SERVER['HTTP_REFERER']} = true;

		// Encode and set cookie.
		$options = [
			'expires' => 0,
			'path' => $config['cookies']['jail'] ? $config['cookies']['path'] : '/',
			'httponly' => false,
			'samesite' => 'Strict'
		];
		setcookie($config['cookies']['js'], json_encode($js), $options);
	}

	$root = $post['mod'] ? $config['root'] . $config['file_mod'] . '?/' : $config['root'];

	if ($noko) {
		$redirect = $root . $board['dir'] . $config['dir']['res'] .
			link_for($post, false, false, $thread) . (!$post['op'] ? '#' . $id : '');

		if (!$post['op'] && isset($_SERVER['HTTP_REFERER'])) {
			$regex = array(
				'board' => str_replace('%s', '(\w{1,8})', preg_quote($config['board_path'], '/')),
				'page' => str_replace('%d', '(\d+)', preg_quote($config['file_page'], '/')),
				'page50' => '(' . str_replace('%d', '(\d+)', preg_quote($config['file_page50'], '/')) . '|' .
						  str_replace(array('%d', '%s'), array('(\d+)', '[a-z0-9-]+'), preg_quote($config['file_page50_slug'], '/')) . ')',
				'res' => preg_quote($config['dir']['res'], '/'),
			);

			if (preg_match('/\/' . $regex['board'] . $regex['res'] . $regex['page50'] . '([?&].*)?$/', $_SERVER['HTTP_REFERER'])) {
				$redirect = $root . $board['dir'] . $config['dir']['res'] .
					link_for($post, true, false, $thread) . (!$post['op'] ? '#' . $id : '');
			}
		}
	} else {
		$redirect = $root . $board['dir'] . $config['file_index'];

	}

	buildThread($post['op'] ? $id : $post['thread']);

	$context->get(LogDriver::class)->log(
		LogDriver::INFO,
		'New post: /' . $board['dir'] . $config['dir']['res'] . link_for($post) . (!$post['op'] ? '#' . $id : '')
	);

	if (!$post['mod']) header('X-Associated-Content: "' . $redirect . '"');


	if (!isset($_POST['json_response'])) {
		header('Location: ' . $redirect, true, $config['redirect_http']);
	} else {
		header('Content-Type: text/json; charset=utf-8');
		echo json_encode(array(
			'redirect' => $redirect,
			'noko' => $noko,
			'id' => $id
		));
	}

	if ($config['try_smarter'] && $post['op'])
		$build_pages = range(1, $config['max_pages']);

	if ($post['op'])
		clean($id);

	event('post-after', $post);

	buildIndex();

	// We are already done, let's continue our heavy-lifting work in the background (if we run off FastCGI)
	if (function_exists('fastcgi_finish_request'))
		@fastcgi_finish_request();

	if ($post['op'])
		Vichan\Functions\Theme\rebuild_themes('post-thread', $board['uri']);
	else
		Vichan\Functions\Theme\rebuild_themes('post', $board['uri']);

} elseif (isset($_POST['appeal'])) {
	if (!isset($_POST['ban_id']))
		error($config['error']['bot']);

	$ban_id = (int)$_POST['ban_id'];

	$ban = Bans::findSingle($_SERVER['REMOTE_ADDR'], $ban_id, $config['require_ban_view'], $config['auto_maintenance']);

	// Someone held by that ban's fingerprint links may appeal it from another address.
	if (empty($ban) && function_exists('imgboard_visitor_ban')) {
		$ban = imgboard_visitor_ban(false, $ban_id);
	}

	if (empty($ban)) {
		error($config['error']['noban']);
	}

	if ($ban['expires'] && $ban['expires'] - $ban['created'] <= $config['ban_appeals_min_length']) {
		error($config['error']['tooshortban']);
	}

	$query = query("SELECT `denied` FROM ``ban_appeals`` WHERE `ban_id` = $ban_id") or error(db_error());
	$ban_appeals = $query->fetchAll(PDO::FETCH_COLUMN);

	if (count($ban_appeals) >= $config['ban_appeals_max']) {
		error($config['error']['toomanyappeals']);
	}

	foreach ($ban_appeals as $is_denied) {
		if (!$is_denied) {
			error($config['error']['pendingappeal']);
		}
	}

	if (strlen($_POST['appeal']) > $config['ban_appeal_max_chars']) {
		error($config['error']['toolongappeal']);
	}

	$query = prepare("INSERT INTO ``ban_appeals`` VALUES (NULL, :ban_id, :time, :message, 0)");
	$query->bindValue(':ban_id', $ban_id, PDO::PARAM_INT);
	$query->bindValue(':time', time(), PDO::PARAM_INT);
	$query->bindValue(':message', $_POST['appeal']);
	$query->execute() or error(db_error($query));
	if (function_exists('imgboard_notify_item')) { imgboard_notify_item('ban appeal', '/mod.php?/ban-appeals', $config['mod']['view_ban_appeals'], $ban['board'] ?? '*'); }

	displayBan($ban);
} else {
	if (!file_exists($config['has_installed'])) {
		header('Location: install.php', true, $config['redirect_http']);
	} else {
		// They opened post.php in their browser manually.
		error($config['error']['nopost']);
	}
}
