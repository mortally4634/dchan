<?php
/*
 *  Search engine helpers: thread structured data (schema.org).
 */
defined('TINYBOARD') or exit;

// Plain text of a post as a visitor sees it, or '' if there is nothing to describe.
// Call only on non-mod Post/Thread objects: their body_nomarkup has held links covered.
function imgboard_seo_text($post): string {
	// remove_modifiers() yields null on invalid UTF-8.
	$text = trim((string)remove_modifiers((string)($post->body_nomarkup ?? '')));
	if ($text === '[Link Pending Approval]') return '';
	return mb_substr($text, 0, 2000);
}

// Fields shared by the opening post and its replies. Never add IPs, poster IDs,
// tripcodes, emails or flags here.
function imgboard_seo_post($post, string $url): array {
	global $config, $board;

	// Post/Thread names arrive HTML-escaped; JSON wants the plain characters.
	$name = trim(html_entity_decode(strip_tags((string)($post->name ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	$data = [
		'url'           => $url,
		'author'        => ['@type' => 'Person', 'name' => $name !== '' ? $name : $config['anonymous']],
		'datePublished' => gmdate('c', (int)$post->time),
	];

	$text = imgboard_seo_text($post);
	if ($text !== '') $data['text'] = $text;

	// First file that is approved and has a real thumbnail.
	foreach ((array)($post->files ?? []) as $file) {
		if (!is_object($file) || !empty($file->pending) || ($file->file ?? 'deleted') === 'deleted') continue;
		if (!preg_match('/\.(jpe?g|png|gif|webp)$/i', (string)($file->thumb ?? ''))) continue;
		$data['image'] = $config['site_url'] . '/' . $board['uri'] . '/' . $config['dir']['thumb'] . $file->thumb;
		break;
	}

	return $data;
}

// schema.org DiscussionForumPosting for a thread page, as JSON that is safe inside
// <script>: every < > & ' " in user text is \u-escaped. Returns '' when not applicable.
function imgboard_thread_jsonld($thread): string {
	global $config, $board;

	if (empty($config['site_url']) || !empty($thread->mod)) return '';

	$url = $config['site_url'] . '/' . $board['uri'] . '/' . $config['dir']['res'] . link_for((array)$thread);
	$data = imgboard_seo_post($thread, $url);
	// Google requires text or an image on the post itself.
	if (!isset($data['text']) && !isset($data['image'])) return '';

	$subject = trim(html_entity_decode((string)($thread->subject ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	$headline = $subject !== '' ? $subject : ($data['text'] ?? '/' . $board['uri'] . '/ thread');

	$comments = [];
	// shortcut: the first 100 replies are described; commentCount still reports all.
	foreach (array_slice($thread->posts, 0, 100) as $post) {
		$comment = imgboard_seo_post($post, $url . '#' . (int)$post->id);
		if (isset($comment['text']) || isset($comment['image'])) {
			$comments[] = ['@type' => 'Comment'] + $comment;
		}
	}

	$data = [
		'@context'         => 'https://schema.org',
		'@type'            => 'DiscussionForumPosting',
		'mainEntityOfPage' => $url,
		'headline'         => mb_substr($headline, 0, 110),
	] + $data + ['commentCount' => $thread->postCount()];
	if ($comments) $data['comment'] = $comments;

	return (string)json_encode($data,
		JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}
