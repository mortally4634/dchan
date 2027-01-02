<?php

use Vichan\Functions\Format;
use Lifo\IP\CIDR;

class Bans {
	static private function shouldDelete(array $ban, bool $require_ban_view) {
		return $ban['expires'] && ($ban['seen'] || !$require_ban_view) && $ban['expires'] < time();
	}

	static private function deleteBans(array $ban_ids) {
		$len = count($ban_ids);
		if ($len === 1) {
			if (function_exists('imgboard_ban_snapshot_thumb_delete')) imgboard_ban_snapshot_thumb_delete((int)$ban_ids[0]);
			$query = prepare('DELETE FROM ``bans`` WHERE `id` = :id');
			$query->bindValue(':id', $ban_ids[0], PDO::PARAM_INT);
			$query->execute() or error(db_error());

			Vichan\Functions\Theme\rebuild_themes('bans');
		} elseif ($len >= 1) {
			// Build the query.
			$query = 'DELETE FROM ``bans`` WHERE `id` IN (';
			for ($i = 0; $i < $len; $i++) {
				$query .= ":id{$i},";
			}
			// Substitute the last comma with a parenthesis.
			substr_replace($query, ')', strlen($query) - 1);

			// Bind the params
			$query = prepare($query);
			for ($i = 0; $i < $len; $i++) {
				$query->bindValue(":id{$i}", (int)$ban_ids[$i], PDO::PARAM_INT);
			}

			$query->execute() or error(db_error());

			Vichan\Functions\Theme\rebuild_themes('bans');
		}
	}

	static private function findSingleAutoGc(string $ip, int $ban_id, bool $require_ban_view) {
		// Only bans covering this address: the ID alone must never reveal someone else's ban.
		$query = prepare(
			'SELECT ``bans``.* FROM ``bans``
			 WHERE (`ipstart` = :ip OR (:ip >= `ipstart` AND :ip <= `ipend`))
			 ORDER BY `expires` IS NULL, `expires` DESC'
		);

		$query->bindValue(':ip', $ip === null ? null : inet_pton($ip));

		$query->execute() or error(db_error($query));

		$found_ban = null;
		$to_delete_list = [];

		while ($ban = $query->fetch(PDO::FETCH_ASSOC)) {
			if (self::shouldDelete($ban, $require_ban_view)) {
				$to_delete_list[] = $ban['id'];
			} elseif ($ban['id'] === $ban_id) {
				if ($ban['post']) {
					$ban['post'] = json_decode($ban['post'], true);
				}
				$ban['mask'] = self::range_to_string([$ban['ipstart'], $ban['ipend']]);
				$found_ban = $ban;
			}
		}

		self::deleteBans($to_delete_list);

		return $found_ban;
	}

	static private function findSingleNoGc(string $ip, int $ban_id) {
		$query = prepare(
			'SELECT ``bans``.* FROM ``bans``
			 WHERE ``bans``.id = :id AND (`ipstart` = :ip OR (:ip >= `ipstart` AND :ip <= `ipend`))
			 LIMIT 1'
		);

		$query->bindValue(':id', $ban_id);
		$query->bindValue(':ip', $ip === null ? null : inet_pton($ip));

		$query->execute() or error(db_error($query));
		$ret = $query->fetch(PDO::FETCH_ASSOC);
		if ($query->rowCount() == 0) {
			return null;
		} else {
			if ($ret['post']) {
				$ret['post'] = json_decode($ret['post'], true);
			}
			$ret['mask'] = self::range_to_string([$ret['ipstart'], $ret['ipend']]);

			return $ret;
		}
	}

	static private function findAutoGc(?string $ip, $board, bool $get_mod_info, bool $require_ban_view, ?int $ban_id): array {
		$query = prepare('SELECT ``bans``.*' . ($get_mod_info ? ', `username`' : '') . ' FROM ``bans``
		' . ($get_mod_info ? 'LEFT JOIN ``mods`` ON ``mods``.`id` = `creator`' : '') . '
		WHERE
			(' . ($board !== false ? '(`board` IS NULL OR `board` = :board) AND' : '') . '
			(`ipstart` = :ip OR (:ip >= `ipstart` AND :ip <= `ipend`)) OR (``bans``.id = :id))
		ORDER BY `expires` IS NULL, `expires` DESC');

		if ($board !== false) {
			$query->bindValue(':board', $board, PDO::PARAM_STR);
		}

		$query->bindValue(':id', $ban_id);
		$query->bindValue(':ip', $ip === null ? null : inet_pton($ip));
		$query->execute() or error(db_error($query));

		$ban_list = [];
		$to_delete_list = [];

		while ($ban = $query->fetch(PDO::FETCH_ASSOC)) {
			if (self::shouldDelete($ban, $require_ban_view)) {
				$to_delete_list[] = $ban['id'];
			} else {
				if ($ban['post']) {
					$ban['post'] = json_decode($ban['post'], true);
				}
				$ban['mask'] = self::range_to_string([$ban['ipstart'], $ban['ipend']]);
				$ban_list[] = $ban;
			}
		}

		self::deleteBans($to_delete_list);

		return $ban_list;
	}

	static private function findNoGc(?string $ip, string $board, bool $get_mod_info, ?int $ban_id): array {
		$query = prepare('SELECT ``bans``.*' . ($get_mod_info ? ', `username`' : '') . ' FROM ``bans``
		' . ($get_mod_info ? 'LEFT JOIN ``mods`` ON ``mods``.`id` = `creator`' : '') . '
		WHERE
			(' . ($board !== false ? '(`board` IS NULL OR `board` = :board) AND' : '') . '
			(`ipstart` = :ip OR (:ip >= `ipstart` AND :ip <= `ipend`)) OR (``bans``.id = :id))
			AND (`expires` IS NULL OR `expires` >= :curr_time)
		ORDER BY `expires` IS NULL, `expires` DESC');

		if ($board !== false) {
			$query->bindValue(':board', $board, PDO::PARAM_STR);
		}

		$query->bindValue(':id', $ban_id);
		$query->bindValue(':ip', $ip === null ? null : inet_pton($ip));
		$query->bindValue(':curr_time', time());
		$query->execute() or error(db_error($query));

		$ban_list = $query->fetchAll(PDO::FETCH_ASSOC);
		array_walk($ban_list, function (&$ban, $_index) {
			if ($ban['post']) {
				$ban['post'] = json_decode($ban['post'], true);
			}
			$ban['mask'] = self::range_to_string([$ban['ipstart'], $ban['ipend']]);
		});
		return $ban_list;
	}

	static public function range_to_string($mask) {
		list($ipstart, $ipend) = $mask;

		if (!isset($ipend) || $ipend === false) {
			// Not a range. Single IP address.
			$ipstr = inet_ntop($ipstart);
			return $ipstr;
		}

		if (strlen($ipstart) != strlen($ipend))
			return '???'; // What the fuck are you doing, son?

		$range = CIDR::range_to_cidr(inet_ntop($ipstart), inet_ntop($ipend));
		if ($range !== false)
			return $range;

		return '???';
	}

	private static function calc_cidr($mask) {
		$cidr = new CIDR($mask);
		$range = $cidr->getRange();

		return [ inet_pton($range[0]), inet_pton($range[1]) ];
	}

	public static function parse_time($str) {
		if (empty($str))
			return false;

		if (($time = @strtotime($str)) !== false)
			return $time;

		if (!preg_match('/^((\d+)\s?ye?a?r?s?)?\s?+((\d+)\s?mon?t?h?s?)?\s?+((\d+)\s?we?e?k?s?)?\s?+((\d+)\s?da?y?s?)?((\d+)\s?ho?u?r?s?)?\s?+((\d+)\s?mi?n?u?t?e?s?)?\s?+((\d+)\s?se?c?o?n?d?s?)?$/', $str, $matches))
			return false;

		$expire = 0;

		if (isset($matches[2])) {
			// Years
			$expire += (int)$matches[2]*60*60*24*365;
		}
		if (isset($matches[4])) {
			// Months
			$expire += (int)$matches[4]*60*60*24*30;
		}
		if (isset($matches[6])) {
			// Weeks
			$expire += (int)$matches[6]*60*60*24*7;
		}
		if (isset($matches[8])) {
			// Days
			$expire += (int)$matches[8]*60*60*24;
		}
		if (isset($matches[10])) {
			// Hours
			$expire += (int)$matches[10]*60*60;
		}
		if (isset($matches[12])) {
			// Minutes
			$expire += (int)$matches[12]*60;
		}
		if (isset($matches[14])) {
			// Seconds
			$expire += (int)$matches[14];
		}

		return time() + $expire;
	}

	static public function parse_range($mask) {
		$ipstart = false;
		$ipend = false;

		if (preg_match('@^(\d{1,3}\.){1,3}([\d*]{1,3})?$@', $mask) && substr_count($mask, '*') == 1) {
			// IPv4 wildcard mask
			$parts = explode('.', $mask);
			$ipv4 = '';
			foreach ($parts as $part) {
				if ($part == '*') {
					$ipstart = inet_pton($ipv4 . '0' . str_repeat('.0', 3 - substr_count($ipv4, '.')));
					$ipend = inet_pton($ipv4 . '255' . str_repeat('.255', 3 - substr_count($ipv4, '.')));
					break;
				} elseif(($wc = strpos($part, '*')) !== false) {
					$ipstart = inet_pton($ipv4 . substr($part, 0, $wc) . '0' . str_repeat('.0', 3 - substr_count($ipv4, '.')));
					$ipend = inet_pton($ipv4 . substr($part, 0, $wc) . '9' . str_repeat('.255', 3 - substr_count($ipv4, '.')));
					break;
				}
				$ipv4 .= "$part.";
			}
		} elseif (preg_match('@^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}/\d+$@', $mask)) {
			list($ipv4, $bits) = explode('/', $mask);
			if ($bits > 32)
				return false;

			list($ipstart, $ipend) = self::calc_cidr($mask);
		} elseif (preg_match('@^[:a-z\d]+/\d+$@i', $mask)) {
			list($ipv6, $bits) = explode('/', $mask);
			if ($bits > 128)
				return false;

			list($ipstart, $ipend) = self::calc_cidr($mask);
		} else {
			if (($ipstart = @inet_pton($mask)) === false)
				return false;
		}

		return [$ipstart, $ipend];
	}

	static public function findSingle(string $ip, int $ban_id, bool $require_ban_view, bool $auto_gc) {
		if ($auto_gc) {
			return self::findSingleAutoGc($ip, $ban_id, $require_ban_view);
		} else {
			return self::findSingleNoGc($ip, $ban_id);
		}
	}

	static public function find(?string $ip, $board = false, bool $get_mod_info = false, ?int $ban_id = null, bool $auto_gc = true) {
		global $config;

		if ($auto_gc) {
			return self::findAutoGc($ip, $board, $get_mod_info, $config['require_ban_view'], $ban_id);
		} else {
			return self::findNoGc($ip, $board, $get_mod_info, $ban_id);
		}
	}

	static public function stream_json($out = false, $filter_ips = false, $filter_staff = false, $board_access = false, $max = 0) {
		// $max > 0 keeps only that many most-recent bans (the public list shows about a
		// page-full; older ones drop off). The mod list passes 0 and sees every ban.
		$limit = ((int)$max > 0) ? ' LIMIT ' . (int)$max : '';
		$query = query("SELECT ``bans``.*, `username` FROM ``bans``
			LEFT JOIN ``mods`` ON ``mods``.`id` = `creator`
 			ORDER BY `created` DESC" . $limit) or error(db_error());
                $bans = $query->fetchAll(PDO::FETCH_ASSOC);

		if ($board_access && $board_access[0] == '*') $board_access = false;

		// Imgboard: fold the fingerprint bans in with the regular list - each ban carries
		// its type (screamer/blacklist) and how many fingerprint identifiers it also covers.
		$type_map  = function_exists('imgboard_ban_type_map')  ? imgboard_ban_type_map()  : [];
		$fp_counts = function_exists('imgboard_fp_ban_counts') ? imgboard_fp_ban_counts() : [];

		$out ? fputs($out, "[") : print("[");

		$end = end($bans);

		foreach ($bans as &$ban) {
			$ban['mask'] = self::range_to_string([$ban['ipstart'], $ban['ipend']]);

			if ($ban['post']) {
				// Whitelist only the fields needed to render the attached post. The stored
				// post JSON also holds the poster's IP, email and password hash — never emit
				// those. The ban list renders this as a proper post under "Display all
				// attached posts".
				$post = json_decode($ban['post'], true);
				if (is_array($post)) {
					$snap = [
						'name'     => isset($post['name'])    ? $post['name']    : '',
						'trip'     => isset($post['trip'])    ? $post['trip']    : '',
						'capcode'  => isset($post['capcode']) ? $post['capcode'] : '',
						'subject'  => isset($post['subject']) ? $post['subject'] : '',
						'body'     => isset($post['body'])    ? $post['body']    : '',
						'time'     => isset($post['time'])    ? (int)$post['time'] : 0,
						'no'       => isset($post['id'])      ? (int)$post['id']   : 0,
						'board'    => isset($post['board']) && $post['board'] !== '' ? $post['board'] : ($ban['board'] ?: ''),
						'had_file' => !empty($post['had_file']),
					];
					// The kept thumbnail is staff-only; the public feed never re-serves the
					// offending image (it shows "File Deleted" instead).
					if (!$filter_ips && isset($post['snap_thumb']) && $post['snap_thumb'] !== '') {
						$snap['thumb'] = 'static/banthumbs/' . basename((string)$post['snap_thumb']);
					}
					$ban['snap'] = $snap;
				}
			}
			unset($ban['ipstart'], $ban['ipend'], $ban['post'], $ban['creator']);

			if ($board_access === false || in_array ($ban['board'], $board_access)) {
				$ban['access'] = true;
			}

			if (filter_var($ban['mask'], FILTER_VALIDATE_IP) !== false) {
				$ban['single_addr'] = true;
			}
			if ($filter_staff || ($board_access !== false && !in_array($ban['board'], $board_access))) {
				$ban['username'] = '?';
			}
			if ($filter_ips || ($board_access !== false && !in_array($ban['board'], $board_access))) {
				@list($ban['mask'], $subnet) = explode("/", $ban['mask']);
				$ban['mask'] = preg_split("/[\.:]/", $ban['mask']);
				$ban['mask'] = array_slice($ban['mask'], 0, 2);
				$ban['mask'] = implode(".", $ban['mask']);
				$ban['mask'] .= ".x.x";
				if (isset ($subnet)) {
					$ban['mask'] .= "/$subnet";
				}
				$ban['masked'] = true;
			}

			// Ban-type and fingerprint-reach are staff detail. The cloaked feed (janitors,
			// who lack show_ip, and the public list) does not carry them, so no FP / Screamer
			// / Blacklist badge is revealed there.
			if (!$filter_ips) {
				$ban['type'] = $type_map[(int)$ban['id']] ?? 'normal';
				$ban['fp_links'] = $fp_counts[(int)$ban['id']] ?? 0;
				$ban['note'] = imgboard_ban_note($ban['id']);
			}

			$json = json_encode($ban);
			$out ? fputs($out, $json) : print($json);

			if ($ban['id'] != $end['id']) {
				$out ? fputs($out, ",") : print(",");
			}
		}

		$out ? fputs($out, "]") : print("]");

	}

	static public function seen($ban_id) {
		$query = query("UPDATE ``bans`` SET `seen` = 1 WHERE `id` = " . (int)$ban_id) or error(db_error());
                Vichan\Functions\Theme\rebuild_themes('bans');
	}

	static public function purge($require_seen, $moratorium) {
		if ($require_seen) {
			$query = prepare("DELETE FROM ``bans`` WHERE `expires` IS NOT NULL AND `expires` + :moratorium < :curr_time AND `seen` = 1");
		} else {
			$query = prepare("DELETE FROM ``bans`` WHERE `expires` IS NOT NULL AND `expires` + :moratorium < :curr_time");
		}
		$query->bindValue(':moratorium', $moratorium);
		$query->bindValue(':curr_time', time());
		$query->execute() or error(db_error($query));

		$affected = $query->rowCount();
		if ($affected > 0) {
			Vichan\Functions\Theme\rebuild_themes('bans');
		}
		return $affected;
	}

	static public function delete($ban_id, $modlog = false, $boards = false, $dont_rebuild = false) {
		global $config;

		if ($boards && $boards[0] == '*') $boards = false;

		if ($modlog) {
			$query = query("SELECT `ipstart`, `ipend`, `board` FROM ``bans`` WHERE `id` = " . (int)$ban_id) or error(db_error());
			if (!$ban = $query->fetch(PDO::FETCH_ASSOC)) {
				// Ban doesn't exist
				return false;
			}

			if ($boards !== false && !in_array($ban['board'], $boards))
		                error($config['error']['noaccess']);

			$mask = self::range_to_string([$ban['ipstart'], $ban['ipend']]);

			modLog("Removed ban #{$ban_id} for " .
				(filter_var($mask, FILTER_VALIDATE_IP) !== false ? "<a href=\"?/IP/$cloaked_mask\">$cloaked_mask</a>" : $cloaked_mask));
		}

		if (function_exists('imgboard_ban_snapshot_thumb_delete')) imgboard_ban_snapshot_thumb_delete((int)$ban_id);
		query("DELETE FROM ``bans`` WHERE `id` = " . (int)$ban_id) or error(db_error());
		if (function_exists('imgboard_fp_ban_delete')) imgboard_fp_ban_delete((int)$ban_id);
		if (function_exists('imgboard_ban_meta_delete')) imgboard_ban_meta_delete((int)$ban_id);

		if (!$dont_rebuild) Vichan\Functions\Theme\rebuild_themes('bans');

		return true;
	}

	// $identity (a post row: cookie_id, fp_hash, ip) names the offender, so that the ban
	// can follow them to another address. Pass it only when it is known to be theirs.
	// Returns the new ban's id.
	// When a ban of this length ends, or false if it cannot be read.
	static public function parse_length($length) {
		$end = is_int($length) || ctype_digit($length) ? time() + (int)$length : self::parse_time($length);
		return $end === false || $end > 4294967295 ? false : $end; // all the column can hold
	}

	// The network around a ban's address: 'narrow' or 'wide'. Never smaller than what it covers now.
	static private function wider_range(int $ban_id, string $size): array {
		$bits = [ 'narrow' => [ 4 => 24, 16 => 48 ], 'wide' => [ 4 => 16, 16 => 32 ] ][$size] ?? error('Unknown range.');
		$query = query('SELECT `ipstart`, `ipend` FROM ``bans`` WHERE `id` = ' . $ban_id) or error(db_error());
		list($start, $end) = $query->fetch(PDO::FETCH_NUM) ?: error('That ban no longer exists.');
		$ip = inet_ntop($start);
		if (function_exists('imgboard_hs_label') && imgboard_hs_label($ip) !== '')
			error('Tor and I2P visitors have no real address, so a range would hit unrelated people.');
		$range = self::parse_range($ip . '/' . $bits[strlen($start)]);
		if (strcmp($range[1], $end ?? $start) <= 0 && strcmp($range[0], $start) >= 0)
			error('This ban already covers that much.');
		return $range;
	}

	// Change a ban in place, so its appeals, linked devices, type and saved picture stay with it.
	// An empty reason or length leaves that part as it was.
	static public function edit_ban(int $ban_id, string $reason, string $length, $ban_board, string $range = '', string $note = ''): void {
		if ($ban_board && !getBoardInfo($ban_board))
			error('There is no board with that name.');

		$set = [ '`board` = :board' ];
		$log = [ 'now on ' . ($ban_board ? "/$ban_board/" : 'all boards') ];
		$length = trim($length);
		if ($length !== '') {
			$end = null;
			if (!in_array(strtolower($length), [ 'permanent', 'forever' ], true) && ($end = self::parse_length($length)) === false)
				error('Write the ban length like 2d, 1w3d or 6 months, or "permanent". Leave it empty to keep the present end date.');
			$set[] = '`expires` = :expires';
			$log[] = $end === null ? 'permanent' : 'ends in ' . Format\until($end);
		}
		if (trim($reason) !== '') {
			$reason = escape_markup_modifiers($reason);
			markup($reason);
			$set[] = '`reason` = :reason';
			$log[] = 'reason: ' . utf8tohtml($reason);
		}

		if ($range !== '') {
			list($start, $end_ip) = self::wider_range($ban_id, $range);
			$set[] = '`ipstart` = :ipstart, `ipend` = :ipend';
			$log[] = 'now covers ' . cloak_mask(self::range_to_string([ $start, $end_ip ]));
		}

		$query = prepare('UPDATE ``bans`` SET ' . implode(', ', $set) . ' WHERE `id` = :id');
		$query->bindValue(':id', $ban_id, PDO::PARAM_INT);
		$query->bindValue(':board', $ban_board ?: null, $ban_board ? PDO::PARAM_STR : PDO::PARAM_NULL);
		if ($length !== '')
			$query->bindValue(':expires', $end, $end === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
		if (trim($reason) !== '')
			$query->bindValue(':reason', $reason);
		if ($range !== '') {
			$query->bindValue(':ipstart', $start);
			$query->bindValue(':ipend', $end_ip);
		}
		$query->execute() or error(db_error($query));
		imgboard_ban_note_set($ban_id, $note);

		modLog("Edited ban <small># $ban_id</small>: " . implode(', ', $log));
		Vichan\Functions\Theme\rebuild_themes('bans');
	}

	static public function new_ban($cloaked_mask, $reason, $length = false, $ban_board = false, $mod_id = false, $post = false, $identity = false) {
		$mask = uncloak_mask($cloaked_mask);

		global $mod, $pdo, $board;

		if ($mod_id === false) {
			$mod_id = isset($mod['id']) ? $mod['id'] : -1;
		}

		$range = self::parse_range($mask);
		if (empty($range[0]))
			error('That is not a valid IP address or range.');
		// One public IPv6 address is a whole connection's /64: see inc/limits.php.
		if ($range[1] === false && strlen($range[0]) === 16)
			$range = self::parse_range(imgboard_client_key(inet_ntop($range[0])));
		$mask = self::range_to_string($range);
		$cloaked_mask = cloak_mask($mask);

		$query = prepare("INSERT INTO ``bans`` VALUES (NULL, :ipstart, :ipend, :time, :expires, :board, :mod, :reason, 0, :post)");

		$query->bindValue(':ipstart', $range[0]);
		if ($range[1] !== false && $range[1] != $range[0])
			$query->bindValue(':ipend', $range[1]);
		else
			$query->bindValue(':ipend', null, PDO::PARAM_NULL);

		$query->bindValue(':mod', $mod_id);
		$query->bindValue(':time', time());

		if ($reason !== '') {
			$reason = escape_markup_modifiers($reason);
			markup($reason);
			$query->bindValue(':reason', $reason);
		} else
			$query->bindValue(':reason', null, PDO::PARAM_NULL);

		if ($length) {
			$length = self::parse_length($length);
			if ($length === false)
				error('Write the ban length like 2d, 1w3d or 6 months, or leave it empty for a permanent ban.');
			$query->bindValue(':expires', $length);
		} else {
			$query->bindValue(':expires', null, PDO::PARAM_NULL);
		}

		if ($ban_board && !getBoardInfo($ban_board))
			error('There is no board with that name.');
		if ($ban_board)
			$query->bindValue(':board', $ban_board);
		else
			$query->bindValue(':board', null, PDO::PARAM_NULL);

		if ($post) {
			if (!isset($board['uri']))
				openBoard($post['board']);

			$post['board'] = $board['uri'];
			/*
			 * The body can be so long to make the json longer than 64KBs, causing the query to fail.
			 * Truncate it to a safe length (32KBs). It could probably be longer, but if the deleted body is THAT big
			 * already, the likelihood of it being just assorted spam/garbage is about 101%.
			 */
			// We're on UTF-8 only, right...?
			$post['body'] = mb_strcut($post['body'], 0, 32768);

			$query->bindValue(':post', json_encode($post));
		} else
			$query->bindValue(':post', null, PDO::PARAM_NULL);

		$query->execute() or error(db_error($query));

		$ban_id = (int)$pdo->lastInsertId(); // before anything else inserts a row

		// Imgboard: fingerprint links, so the ban follows the offender across IP changes.
		if ($identity && function_exists('imgboard_fp_ban_capture')) {
			imgboard_fp_ban_capture($ban_id, $identity, $mod_id != -1);
		}

		$ban_len = $length > 0 ? preg_replace('/^(\d+) (\w+?)s?$/', '$1-$2', Format\until($length)) : 'permanent';
		$ban_board = $ban_board ? "/$ban_board/" : 'all boards';
		$ban_ip = filter_var($mask, FILTER_VALIDATE_IP) !== false ? "<a href=\"?/IP/$cloaked_mask\">$cloaked_mask</a>" : $cloaked_mask;
		$ban_reason = $reason ? 'reason: ' . utf8tohtml($reason) : 'no reason';

		modLog("Created a new $ban_len ban on $ban_board for $ban_ip (<small># $ban_id </small>) with $ban_reason");

		Vichan\Functions\Theme\rebuild_themes('bans');

		return $ban_id;
	}
}
