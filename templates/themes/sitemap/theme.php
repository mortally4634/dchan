<?php
	require 'info.php';
	
	function sitemap_build($action, $settings, $board) {
		global $config;
		
		// Possible values for $action:
		//	- all (rebuild everything, initialization)
		//	- news (news has been updated)
		//	- boards (board list changed)
		//	- post (a post has been made)
		//	- thread (a thread has been made)

		if ($action != 'all') {
			if (!in_array($action, array('post', 'post-thread', 'post-delete', 'boards'), true))
				return;

			// Only new posts are throttled: removed threads and boards drop out at once.
			if (($action == 'post' || $action == 'post-thread') && isset($settings['regen_time']) && $settings['regen_time'] > 0) {
				if ($last_gen = @filemtime($settings['path'])) {
					if (time() - $last_gen < (int)$settings['regen_time'])
						return; // Too soon
				}
			}
		}

		$action = generation_strategy('sb_sitemap', array());

		if ($action == 'delete') {
			file_unlink($settings['path']);
		}
		elseif ($action == 'rebuild') {
			// An empty "Boards" setting means every board. Staff boards are never listed, and
			// names that no longer match a board are skipped.
			$wanted = preg_split('/\s+/', isset($settings['boards']) ? $settings['boards'] : '', -1, PREG_SPLIT_NO_EMPTY);
			$boards = array();
			foreach (listBoards() as $b) {
				if (in_array($b['uri'], isset($config['imgboard_staff_boards']) ? $config['imgboard_staff_boards'] : array(), true))
					continue;
				if ($wanted && !in_array($b['uri'], $wanted, true))
					continue;
				$boards[] = $b['uri'];
			}

			$threads = array();
		
			foreach ($boards as $board) {
				$query = query(sprintf("SELECT `id`, `id` AS `thread_id`, `slug`, (SELECT `time` FROM ``posts_%s`` WHERE `thread` = `thread_id` OR `id` = `thread_id` ORDER BY `time` DESC LIMIT 1) AS `lastmod` FROM ``posts_%s`` WHERE `thread` IS NULL", $board, $board)) or error(db_error());
				$threads[$board] = $query->fetchAll(PDO::FETCH_ASSOC);
			}
				
			file_write($settings['path'], Element('themes/sitemap/sitemap.xml', Array(
				'settings' => $settings,
				'config' => $config,
				'threads' => $threads,
				'boards' => $boards,
			)));

			// Atom feed of the most recently active threads. Addresses and dates only.
			$recent = array();
			foreach ($threads as $uri => $list) {
				foreach ($list as $thread)
					$recent[] = array('board' => $uri, 'thread' => $thread);
			}
			usort($recent, function ($a, $b) { return $b['thread']['lastmod'] <=> $a['thread']['lastmod']; });
			file_write('feed.xml', Element('themes/sitemap/feed.xml', Array(
				'settings' => $settings,
				'config' => $config,
				'entries' => array_slice($recent, 0, 50),
			)));
		}
	}
