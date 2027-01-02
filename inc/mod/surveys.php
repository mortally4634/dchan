<?php

/*
 *  Surveys and community polls
 *  ---------------------------
 *  Managers make them on ?/surveys and share each one by its own link, /survey.php?s=<code>. Nothing
 *  lists them for visitors. A poll is a survey with one question. Answers are read on
 *  ?/surveys/<id>/answers, one person at a time; what a staff member has not opened yet counts as new.
 *
 *  One answer per person: per connection (an IPv6 visitor is a whole /64) and per browser cookie,
 *  held by two unique keys, so two requests at once cannot both count.
 */

use Vichan\Context;

defined('TINYBOARD') or exit;

global $config;

$config['mod']['manage_surveys'] = 30; // Managers only
$config['mod']['custom_pages']['/surveys']            = 'secure_POST surveys';
$config['mod']['custom_pages']['/surveys/(new|\d+)']  = 'survey_edit';
$config['mod']['custom_pages']['/surveys/(\d+)/answers(?:/(\d+))?'] = 'survey_answers';

const IMGBOARD_SURVEY_KINDS = ['one' => 'Pick one', 'many' => 'Pick several', 'text' => 'Write an answer'];
const IMGBOARD_SURVEY_QUESTIONS = 15;
const IMGBOARD_SURVEY_OPTIONS = 30;
const IMGBOARD_SURVEY_TEXT = 2000;
const IMGBOARD_SURVEY_ANSWERS = 20000; // per survey

function imgboard_survey_tables(): void {
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_surveys`` (
		`id` int unsigned NOT NULL AUTO_INCREMENT,
		`title` varchar(150) NOT NULL,
		`intro` text NOT NULL,
		`questions` mediumtext NOT NULL,
		`open` tinyint(1) NOT NULL DEFAULT 1,
		`closes` int unsigned DEFAULT NULL,
		`created` int unsigned NOT NULL,
		`created_by` varchar(30) DEFAULT NULL,
		PRIMARY KEY (`id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_survey_answers`` (
		`id` int unsigned NOT NULL AUTO_INCREMENT,
		`survey_id` int unsigned NOT NULL,
		`client` varchar(45) CHARACTER SET ascii NOT NULL,
		`cookie_id` varchar(32) CHARACTER SET ascii DEFAULT NULL,
		`ip` varchar(45) CHARACTER SET ascii NOT NULL,
		`time` int unsigned NOT NULL,
		`answers` mediumtext NOT NULL,
		PRIMARY KEY (`id`),
		UNIQUE KEY `client` (`survey_id`, `client`),
		UNIQUE KEY `cookie` (`survey_id`, `cookie_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
	imgboard_ddl_once("CREATE TABLE IF NOT EXISTS ``imgboard_survey_seen`` (
		`mod_id` int unsigned NOT NULL,
		`answer_id` int unsigned NOT NULL,
		PRIMARY KEY (`mod_id`, `answer_id`)
	) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4") or error(db_error());
}

// Every survey, newest first, with its questions decoded and "running" worked out.
function imgboard_surveys(?int $id = null): array {
	imgboard_survey_tables();
	$q = prepare('SELECT * FROM ``imgboard_surveys``' . ($id === null ? '' : ' WHERE `id` = :id') . ' ORDER BY `id` DESC');
	if ($id !== null) $q->bindValue(':id', $id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	$out = [];
	foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $s) {
		$s['id'] = (int)$s['id'];
		$s['questions'] = json_decode($s['questions'], true) ?: [];
		$s['running'] = $s['open'] && (!$s['closes'] || (int)$s['closes'] > time());
		$out[$s['id']] = $s;
	}
	return $out;
}

// The code in a survey's link. Its second half cannot be guessed, so knowing one link does not give
// away the others.
function imgboard_survey_code(int $id): string {
	global $config;
	return $id . '-' . substr(hash_hmac('sha256', "survey|$id", (string)($config['cookies']['salt'] ?? '')), 0, 16);
}

function imgboard_survey_by_code($code): ?array {
	if (!is_string($code) || !preg_match('/\A([1-9]\d{0,8})-[a-f0-9]{16}\z/', $code, $m)) return null;
	if (!hash_equals(imgboard_survey_code((int)$m[1]), $code)) return null;
	return imgboard_surveys((int)$m[1])[(int)$m[1]] ?? null;
}

function imgboard_survey_count(int $id): int {
	$q = prepare('SELECT COUNT(*) FROM ``imgboard_survey_answers`` WHERE `survey_id` = :id');
	$q->bindValue(':id', $id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	return (int)$q->fetchColumn();
}

// Per survey: how many answers there are, and how many this staff member has not opened yet.
function imgboard_survey_tally(int $mod_id): array {
	imgboard_survey_tables();
	$q = prepare('SELECT a.`survey_id`, COUNT(*) AS `total`, SUM(s.`answer_id` IS NULL) AS `new` FROM ``imgboard_survey_answers`` a
		LEFT JOIN ``imgboard_survey_seen`` s ON s.`mod_id` = :m AND s.`answer_id` = a.`id` GROUP BY a.`survey_id`');
	$q->bindValue(':m', $mod_id, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	$out = [];
	foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['survey_id']] = ['total' => (int)$r['total'], 'new' => (int)$r['new']];
	return $out;
}

// The number on the dashboard.
function imgboard_survey_new_count(): int {
	global $mod, $config;
	if (!$mod || !hasPermission($config['mod']['manage_surveys'])) return 0;
	return array_sum(array_column(imgboard_survey_tally((int)$mod['id']), 'new'));
}

// The surveys this visitor has answered: id => true.
function imgboard_survey_answered(): array {
	imgboard_survey_tables();
	$q = prepare('SELECT `survey_id` FROM ``imgboard_survey_answers`` WHERE `client` = :c OR `cookie_id` = :k');
	$q->bindValue(':c', imgboard_client_key());
	$q->bindValue(':k', imgboard_visitor_ids($_COOKIE)[0]);
	$q->execute() or error(db_error($q));
	return array_fill_keys(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)), true);
}

// Turn what a visitor sent into answers, one per question: a list of option numbers, or text.
// Returns the text of an error instead when something is missing or made up.
function imgboard_survey_read(array $questions, $sent) {
	$sent = is_array($sent) ? $sent : [];
	$out = [];
	foreach ($questions as $i => $question) {
		$a = $sent[$i] ?? null;
		if ($question['kind'] === 'text') {
			$a = is_string($a) ? trim(str_replace("\r\n", "\n", mb_scrub($a, 'UTF-8'))) : '';
			if (mb_strlen($a) > IMGBOARD_SURVEY_TEXT) return 'An answer is too long. The limit is ' . IMGBOARD_SURVEY_TEXT . ' characters.';
			$empty = $a === '';
		} else {
			$picked = [];
			foreach (is_array($a) ? $a : [$a] as $n) {
				if ($n === null || $n === '') continue;
				if (!is_string($n) || !ctype_digit($n) || strlen($n) > 3 || !isset($question['options'][(int)$n])) return 'That is not one of the choices.';
				$picked[(int)$n] = true;
			}
			$a = array_keys($picked);
			sort($a);
			if ($question['kind'] === 'one' && count($a) > 1) return 'Pick only one choice for "' . $question['text'] . '".';
			$empty = !$a;
		}
		if ($empty && !empty($question['required'])) return 'Please answer "' . $question['text'] . '".';
		$out[$i] = $a;
	}
	foreach ($out as $a) if ($a !== '' && $a !== []) return $out;
	return 'Please answer at least one question.';
}

// Save a visitor's answers. Returns an error text, or null when they were counted.
function imgboard_survey_answer(int $id, $sent): ?string {
	$survey = imgboard_surveys($id)[$id] ?? null;
	if (!$survey) return 'That survey does not exist any more.';
	if (!$survey['running']) return 'This survey is closed.';
	if (isset(imgboard_survey_answered()[$id])) return 'You have already answered this one.';
	$answers = imgboard_survey_read($survey['questions'], $sent);
	if (is_string($answers)) return $answers;
	if (imgboard_rate_hit('survey', 600) > 20) return 'Too many answers from your connection. Try again in ten minutes.';
	if (imgboard_survey_count($id) >= IMGBOARD_SURVEY_ANSWERS) return 'This survey is full.';
	$q = prepare('INSERT IGNORE INTO ``imgboard_survey_answers`` (`survey_id`, `client`, `cookie_id`, `ip`, `time`, `answers`) VALUES (:s, :c, :k, :ip, :t, :a)');
	$q->bindValue(':s', $id, PDO::PARAM_INT);
	$q->bindValue(':c', imgboard_client_key());
	$cookie = imgboard_visitor_ids($_COOKIE)[0];
	$q->bindValue(':k', $cookie === '' ? null : $cookie);
	$q->bindValue(':ip', $_SERVER['REMOTE_ADDR']);
	$q->bindValue(':t', time(), PDO::PARAM_INT);
	$q->bindValue(':a', json_encode($answers, JSON_UNESCAPED_UNICODE));
	$q->execute() or error(db_error($q));
	return $q->rowCount() ? null : 'You have already answered this one.';
}

// Count the answers to a survey.
function imgboard_survey_results(array $survey): array {
	$total = 0;
	$out = [];
	foreach ($survey['questions'] as $i => $question) {
		$out[$i] = ['text' => $question['text'], 'kind' => $question['kind'], 'answered' => 0,
			'options' => array_map(fn($o) => ['text' => $o, 'n' => 0, 'share' => 0], $question['options'])];
	}
	$q = prepare('SELECT `id`, `answers` FROM ``imgboard_survey_answers`` WHERE `survey_id` = :id AND `id` > :after ORDER BY `id` LIMIT 500');
	$after = 0;
	do { // in parts: 20000 long answers do not fit in memory
		$q->bindValue(':id', $survey['id'], PDO::PARAM_INT);
		$q->bindValue(':after', $after, PDO::PARAM_INT);
		$q->execute() or error(db_error($q));
		$rows = $q->fetchAll(PDO::FETCH_ASSOC);
		foreach ($rows as $row) {
			$total++;
			$after = (int)$row['id'];
			$answers = json_decode($row['answers'], true) ?: [];
			foreach ($out as $i => &$r) {
				$a = $answers[$i] ?? '';
				if ($a === '' || $a === []) continue;
				$r['answered']++;
				if (is_array($a)) foreach ($a as $n) if (isset($r['options'][$n])) $r['options'][$n]['n']++;
			}
			unset($r);
		}
	} while (count($rows) === 500);
	foreach ($out as &$r) {
		foreach ($r['options'] as &$o) $o['share'] = $r['answered'] ? (int)round(100 * $o['n'] / $r['answered']) : 0;
		unset($o);
	}
	unset($r);
	return ['total' => $total, 'questions' => $out];
}

/* ---- ?/surveys ----------------------------------------------------------- */

// The form for a survey, as sent, checked. Returns [fields, error text or null].
function imgboard_survey_form(array $post, bool $with_questions): array {
	$text = fn($v, int $max) => is_string($v) ? mb_substr(trim(str_replace("\r\n", "\n", mb_scrub($v, 'UTF-8'))), 0, $max) : '';
	$line = fn($v, int $max) => preg_replace('/\s+/u', ' ', $text($v, $max));
	$list = fn(string $name) => is_array($post[$name] ?? null) ? $post[$name] : [];
	$required = !empty($post['required']);
	$survey = ['title' => $line($post['title'] ?? '', 150), 'intro' => $text($post['intro'] ?? '', 4000), 'closes' => null, 'questions' => []];
	$error = $survey['title'] === '' ? 'Give it a title.' : null;

	$closes = $text($post['closes'] ?? '', 20);
	if ($closes !== '') {
		$day = DateTime::createFromFormat('!Y-m-d', $closes, new DateTimeZone('UTC'));
		if (!$day || $day->format('Y-m-d') !== $closes) $error = $error ?? 'Write the last day like 2027-01-31, or leave it empty.';
		else $survey['closes'] = $day->getTimestamp() + 86400; // open until that day is over
	}
	if (!$with_questions) return [$survey, $error];

	$kinds = $list('kind');
	$options = $list('options');
	foreach (array_slice($list('q'), 0, IMGBOARD_SURVEY_QUESTIONS, true) as $i => $q) {
		$q = $line($q, 300);
		$choices = array_values(array_unique(array_filter(array_map(fn($o) => $line($o, 200), explode("\n", $text($options[$i] ?? '', 8000))), 'strlen')));
		if ($q === '' && !$choices) continue;
		$kind = is_string($kinds[$i] ?? null) && isset(IMGBOARD_SURVEY_KINDS[$kinds[$i]]) ? $kinds[$i] : 'one';
		$n = count($survey['questions']) + 1;
		if ($q === '') $error = $error ?? "Question $n has choices but no question.";
		if ($kind === 'text') $choices = [];
		elseif (count($choices) < 2) $error = $error ?? "Question $n needs at least two choices, one per line.";
		elseif (count($choices) > IMGBOARD_SURVEY_OPTIONS) $error = $error ?? "Question $n has more than " . IMGBOARD_SURVEY_OPTIONS . ' choices.';
		$survey['questions'][] = ['text' => $q, 'kind' => $kind, 'options' => $choices, 'required' => $required];
	}
	if (!$survey['questions']) $error = $error ?? 'Write at least one question.';
	return [$survey, $error];
}

function mod_survey_edit(Context $ctx, string $id) {
	global $mod, $config;
	if (!hasPermission($config['mod']['manage_surveys'])) error($config['error']['noaccess']);
	imgboard_survey_tables();
	$survey = ['title' => '', 'intro' => '', 'closes' => null, 'questions' => []];
	$required = true;
	$answers = 0;
	if ($id !== 'new') {
		$survey = imgboard_surveys((int)$id)[(int)$id] ?? null;
		if (!$survey) error($config['error']['404']);
		$answers = imgboard_survey_count((int)$id);
		$required = in_array(true, array_column($survey['questions'], 'required'), true);
	}
	$error = null;
	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		if (!hash_equals(make_secure_link_token('surveys'), is_string($_POST['token'] ?? null) ? $_POST['token'] : '')) error($config['error']['csrf']);
		list($new, $error) = imgboard_survey_form($_POST, !$answers);
		if ($answers) $new['questions'] = $survey['questions'];
		if ($error === null) {
			$q = prepare($id === 'new'
				? 'INSERT INTO ``imgboard_surveys`` (`title`, `intro`, `questions`, `closes`, `created`, `created_by`) VALUES (:title, :intro, :questions, :closes, :now, :by)'
				: 'UPDATE ``imgboard_surveys`` SET `title` = :title, `intro` = :intro, `questions` = :questions, `closes` = :closes WHERE `id` = :id');
			foreach (['title', 'intro'] as $name) $q->bindValue(":$name", $new[$name]);
			$q->bindValue(':questions', json_encode($new['questions'], JSON_UNESCAPED_UNICODE));
			$q->bindValue(':closes', $new['closes'], $new['closes'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
			if ($id === 'new') {
				$q->bindValue(':now', time(), PDO::PARAM_INT);
				$q->bindValue(':by', $mod['username']);
			} else {
				$q->bindValue(':id', (int)$id, PDO::PARAM_INT);
			}
			$q->execute() or error(db_error($q));
			modLog(($id === 'new' ? 'Made' : 'Changed') . ' the survey "' . utf8tohtml($new['title']) . '"');
			header('Location: ?/' . imgboard_mod_ext('surveys'), true, $config['redirect_http']);
			return;
		}
		$survey = $new + $survey;
		$required = !empty($_POST['required']);
	}
	mod_page($id === 'new' ? 'New survey or poll' : 'Edit survey', 'mod/survey_edit.html', [
		'id' => $id, 'survey' => $survey, 'answers' => $answers, 'required' => $required, 'error' => $error, 'kinds' => IMGBOARD_SURVEY_KINDS,
		'slots' => IMGBOARD_SURVEY_QUESTIONS, 'token' => make_secure_link_token('surveys'),
	], $mod);
}

// One person's answers to a survey. Without a number: the oldest one not opened yet, else the newest.
function mod_survey_answers(Context $ctx, string $id, string $answer = '') {
	global $mod, $config;
	if (!hasPermission($config['mod']['manage_surveys'])) error($config['error']['noaccess']);
	$id = (int)$id;
	$survey = imgboard_surveys($id)[$id] ?? null;
	if (!$survey) error($config['error']['404']);

	// Where an answer stands among the others, and what is before and after it.
	$around = function (int $at) use ($id, $mod): array {
		$q = prepare("SELECT COUNT(*) AS `total`, SUM(a.`id` <= $at) AS `place`, MAX(a.`id`) AS `newest`,
				MAX(IF(a.`id` < $at, a.`id`, NULL)) AS `older`, MIN(IF(a.`id` > $at, a.`id`, NULL)) AS `newer`,
				MIN(IF(s.`answer_id` IS NULL AND a.`id` <> $at, a.`id`, NULL)) AS `unread`, SUM(s.`answer_id` IS NULL AND a.`id` <> $at) AS `new`
			FROM ``imgboard_survey_answers`` a LEFT JOIN ``imgboard_survey_seen`` s ON s.`mod_id` = :m AND s.`answer_id` = a.`id`
			WHERE a.`survey_id` = :s");
		$q->bindValue(':m', (int)$mod['id'], PDO::PARAM_INT);
		$q->bindValue(':s', $id, PDO::PARAM_INT);
		$q->execute() or error(db_error($q));
		return array_map('intval', $q->fetch(PDO::FETCH_ASSOC));
	};
	$at = (int)$answer;
	if ($answer === '') {
		$first = $around(0);
		$at = $first['unread'] ?: $first['newest'];
	}

	$row = null;
	if ($at) {
		$q = prepare('SELECT * FROM ``imgboard_survey_answers`` WHERE `id` = :id AND `survey_id` = :s');
		$q->bindValue(':id', $at, PDO::PARAM_INT);
		$q->bindValue(':s', $id, PDO::PARAM_INT);
		$q->execute() or error(db_error($q));
		$row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
	}
	if (!$row && $answer !== '') error($config['error']['404']);

	$given = [];
	if ($row) {
		$q = prepare('INSERT IGNORE INTO ``imgboard_survey_seen`` (`mod_id`, `answer_id`) VALUES (:m, :a)');
		$q->bindValue(':m', (int)$mod['id'], PDO::PARAM_INT);
		$q->bindValue(':a', $at, PDO::PARAM_INT);
		$q->execute() or error(db_error($q));
		$given = json_decode($row['answers'], true) ?: [];
		$row['fp'] = imgboard_fp_key(null, $row['cookie_id']);
	}
	mod_page('Survey answers', 'mod/survey_answers.html', [
		'survey' => $survey, 'row' => $row, 'given' => $given, 'around' => $around($at),
		'results' => imgboard_survey_results($survey), 'can_ip' => hasPermission($config['mod']['show_ip']),
	], $mod);
}

function mod_surveys(Context $ctx) {
	global $mod, $config;
	if (!hasPermission($config['mod']['manage_surveys'])) error($config['error']['noaccess']);
	if ($_SERVER['REQUEST_METHOD'] === 'POST') {
		$id = (int)($_POST['id'] ?? 0);
		$survey = imgboard_surveys($id)[$id] ?? null;
		if (!$survey) error($config['error']['404']);
		$action = $_POST['action'] ?? '';
		$name = '"' . utf8tohtml($survey['title']) . '"';
		if ($action === 'close' || $action === 'open') {
			// opening one again after its last day clears that day
			$q = prepare('UPDATE ``imgboard_surveys`` SET `open` = :o' . ($action === 'open' && !$survey['running'] ? ', `closes` = IF(`closes` <= ' . time() . ', NULL, `closes`)' : '') . ' WHERE `id` = :id');
			$q->bindValue(':o', (int)($action === 'open'), PDO::PARAM_INT);
			$q->bindValue(':id', $id, PDO::PARAM_INT);
			$q->execute() or error(db_error($q));
			modLog(($action === 'open' ? 'Opened' : 'Closed') . " the survey $name");
		} elseif ($action === 'read') {
			$q = prepare('INSERT IGNORE INTO ``imgboard_survey_seen`` (`mod_id`, `answer_id`) SELECT :m, `id` FROM ``imgboard_survey_answers`` WHERE `survey_id` = :id');
			$q->bindValue(':m', (int)$mod['id'], PDO::PARAM_INT);
			$q->bindValue(':id', $id, PDO::PARAM_INT);
			$q->execute() or error(db_error($q));
		} elseif ($action === 'delete') {
			$q = prepare('DELETE s FROM ``imgboard_survey_seen`` s JOIN ``imgboard_survey_answers`` a ON a.`id` = s.`answer_id` WHERE a.`survey_id` = :id');
			$q->bindValue(':id', $id, PDO::PARAM_INT);
			$q->execute() or error(db_error($q));
			foreach (['``imgboard_survey_answers`` WHERE `survey_id`', '``imgboard_surveys`` WHERE `id`'] as $what) {
				$q = prepare("DELETE FROM $what = :id");
				$q->bindValue(':id', $id, PDO::PARAM_INT);
				$q->execute() or error(db_error($q));
			}
			modLog("Deleted the survey $name and its answers");
		}
		header('Location: ?/' . imgboard_mod_ext('surveys'), true, $config['redirect_http']);
		return;
	}
	$surveys = imgboard_surveys();
	$tally = imgboard_survey_tally((int)$mod['id']);
	foreach ($surveys as &$s) {
		$s += $tally[$s['id']] ?? ['total' => 0, 'new' => 0];
		$s['link'] = $config['site_url'] . $config['root'] . 'survey.php?s=' . imgboard_survey_code($s['id']);
	}
	unset($s);
	mod_page('Surveys & polls', 'mod/surveys.html', [
		'surveys' => $surveys, 'token' => make_secure_link_token('surveys'),
	], $mod);
}
