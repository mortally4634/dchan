<?php
/*
 *  animated.php  --  animated thumbnails for animated GIF, WebP and PNG (APNG)
 *  uploads, so they play in the thumbnail without being clicked. Still images
 *  are left alone, and video (webm/mp4) keeps its own ffmpeg still thumbnail.
 *
 *  Runs after the normal thumbnailer, which has already written a still thumb.
 *  When the source has more than one frame, the thumbnail is rebuilt with every
 *  frame kept, in the source's own browser-animatable format. ImageMagick is
 *  always given an explicit coder prefix (gif:, webp:, apng:), so an upload can
 *  never make it pick another decoder, and every run has hard memory/time limits
 *  against decompression bombs. On any failure the still thumbnail is kept.
 */
defined('TINYBOARD') or exit;

// upload extension => [frame-reading coder, output coder, thumbnail extension]
function imgboard_animated_formats(): array {
	return [
		'gif'  => ['gif',  'gif',  'gif'],
		'webp' => ['webp', 'webp', 'webp'],
		'png'  => ['apng', 'apng', 'png'],
	];
}

function imgboard_animated_magick(string $args): int {
	$limits = '-limit memory 256MiB -limit map 512MiB -limit disk 1GiB -limit time 20 ';
	exec('timeout 25 magick ' . $limits . $args . ' 2>/dev/null', $out, $rc);
	return $rc;
}

// Frame count of a file read strictly as $coder, or 0 if it can't be read.
function imgboard_animated_frames(string $coder, string $path): int {
	$limits = '-limit memory 256MiB -limit map 512MiB -limit disk 1GiB -limit time 20 ';
	exec('timeout 25 magick identify ' . $limits . '-format "%n\n" '
		. escapeshellarg($coder . ':' . $path) . ' 2>/dev/null', $out, $rc);
	if ($rc !== 0 || !isset($out[0]) || !ctype_digit(trim($out[0]))) return 0;
	return (int)trim($out[0]);
}

function imgboard_animatedThumbHandler($post) {
	global $board, $config;
	if (!$post->has_file) return;
	$formats = imgboard_animated_formats();

	foreach ($post->files as &$file) {
		if (empty($file->is_an_image) || $file->thumb === 'spoiler' || $file->thumb === 'file') continue;
		$ext = strtolower($file->extension);
		if (!isset($formats[$ext])) continue;

		$src = $file->file_path;
		if (!is_file($src)) continue;

		[$in_coder, $out_coder, $tn_ext] = $formats[$ext];
		if (imgboard_animated_frames($in_coder, $src) < 2) continue; // not animated

		$maxw = $post->op ? $config['thumb_op_width'] : $config['thumb_width'];
		$maxh = $post->op ? $config['thumb_op_height'] : $config['thumb_height'];
		$tn_name = $file->file_id . '.' . $tn_ext;
		$tn_path = $board['dir'] . $config['dir']['thumb'] . $tn_name;

		$rc = imgboard_animated_magick(escapeshellarg($in_coder . ':' . $src)
			. ' -coalesce -resize ' . escapeshellarg($maxw . 'x' . $maxh . '>')
			. ' -layers optimize ' . escapeshellarg($out_coder . ':' . $tn_path));
		clearstatcache();
		if ($rc !== 0 || !(@filesize($tn_path) > 0)) continue; // keep the still thumbnail

		// The animated thumbnail replaces the still one (same name when both are .png).
		if ($file->thumb_path !== $tn_path && is_file($file->thumb_path)) {
			@unlink($file->thumb_path);
		}
		$file->thumb = $tn_name;
		$file->thumb_path = $tn_path;

		exec('magick identify -format "%w %h" '
			. escapeshellarg($out_coder . ':' . $tn_path . '[0]') . ' 2>/dev/null', $dim, $drc);
		if ($drc === 0 && isset($dim[0]) && preg_match('/^(\d+) (\d+)$/', trim($dim[0]), $m)) {
			$file->thumbwidth = (int)$m[1];
			$file->thumbheight = (int)$m[2];
		}
	}
}
