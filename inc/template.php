<?php

/*
 *  Copyright (c) 2010-2013 Tinyboard Development Group
 */
require_once 'inc/bootstrap.php';
defined('TINYBOARD') or exit;
require_once __DIR__ . '/seo.php';
require_once __DIR__ . '/minify.php';

$twig = false;

function load_twig() {
	global $twig, $config;

	$cache_dir = "{$config['dir']['template']}/cache/";

	$loader = new Twig\Loader\FilesystemLoader($config['dir']['template']);
	$loader->setPaths($config['dir']['template']);
	$twig = new Twig\Environment($loader, array(
		'autoescape' => false,
		'cache' => is_writable('templates/') || (is_dir($cache_dir) && is_writable($cache_dir)) ?
			new TinyboardTwigCache($cache_dir) : false,
		'debug' => $config['debug'],
		'auto_reload' => $config['twig_auto_reload']
	));
	if ($config['debug'])
		$twig->addExtension(new \Twig\Extension\DebugExtension());
	$twig->addExtension(new Tinyboard());
	$twig->addExtension(new PhpMyAdmin\Twig\Extensions\I18nExtension());
}

function Element($templateFile, array $options) {
	global $config, $debug, $twig, $build_pages;

	if (!$twig)
		load_twig();

	if (isset($options['body']) && $config['debug']) {
		$_debug = $debug;

		if (isset($debug['start'])) {
			$_debug['time']['total'] = '~' . round((microtime(true) - $_debug['start']) * 1000, 2) . 'ms';
			$_debug['time']['init'] = '~' . round(($_debug['start_debug'] - $_debug['start']) * 1000, 2) . 'ms';
			unset($_debug['start']);
			unset($_debug['start_debug']);
		}
		if ($config['try_smarter'] && isset($build_pages) && !empty($build_pages))
			$_debug['build_pages'] = $build_pages;
		$_debug['included'] = get_included_files();
		$_debug['memory'] = round(memory_get_usage(true) / (1024 * 1024), 2) . ' MiB';
		$_debug['time']['db_queries'] = '~' . round($_debug['time']['db_queries'] * 1000, 2) . 'ms';
		$_debug['time']['exec'] = '~' . round($_debug['time']['exec'] * 1000, 2) . 'ms';
		$options['body'] .=
			'<h3>Debug</h3><pre style="white-space: pre-wrap;font-size: 10px;">' .
				str_replace("\n", '<br/>', utf8tohtml(print_r($_debug, true))) .
			'</pre>';
	}

	// Read the template file
	if (@file_get_contents("{$config['dir']['template']}/{$templateFile}")) {
		$body = $twig->render($templateFile, $options);

		if ($config['minify_html'] && preg_match('/\.html$/', $templateFile)) {
			$body = imgboard_minify_html($body);
		}

		return $body;
	} else {
		throw new Exception("Template file '{$templateFile}' does not exist or is empty in '{$config['dir']['template']}'!");
	}
}

class TinyboardTwigCache extends Twig\Cache\FilesystemCache {
	private string $directory;

	public function __construct(string $directory) {
		parent::__construct($directory);
		$this->directory = $directory;
	}

	/**
	 * This function was removed in Twig 2.x due to developer views on the Twig library.
	 * Who says we can't keep it for ourselves though?
	 */
	public function clear() {
		$iter = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($this->directory),
			RecursiveIteratorIterator::LEAVES_ONLY
		);

		foreach ($iter as $file) {
			if ($file->isFile()) {
				@unlink($file->getPathname());
			}
		}
	}
}

class Tinyboard extends Twig\Extension\AbstractExtension
{
	/**
	* Returns a list of filters to add to the existing list.
	*
	* @return array An array of filters
	*/
	public function getFilters()
	{
		return array(
			new Twig\TwigFilter('filesize', 'format_bytes'),
			new Twig\TwigFilter('truncate', 'twig_truncate_filter'),
			new Twig\TwigFilter('truncate_body', 'truncate'),
			new Twig\TwigFilter('truncate_filename', 'twig_filename_truncate_filter'),
			new Twig\TwigFilter('extension', 'twig_extension_filter'),
			new Twig\TwigFilter('sprintf', 'sprintf'),
			new Twig\TwigFilter('capcode', 'capcode'),
			new Twig\TwigFilter('safe_html', 'imgboard_log_safe_html'),
			new Twig\TwigFilter('remove_modifiers', 'remove_modifiers'),
			new Twig\TwigFilter('hasPermission', 'twig_hasPermission_filter'),
			new Twig\TwigFilter('fp_alt', 'imgboard_fp_alt'),
			new Twig\TwigFilter('fp_key', 'imgboard_fp_key'),
			new Twig\TwigFilter('fp_tag', 'imgboard_fp_tag'),
			new Twig\TwigFilter('fp_ref', 'imgboard_fp_ref'),
			new Twig\TwigFilter('fp_show', 'imgboard_fp_show'),
			new Twig\TwigFilter('fp_id', 'imgboard_fp_id_show'),
			new Twig\TwigFilter('fp_superip', 'imgboard_fp_superip'),
			new Twig\TwigFilter('cloaked_ip', 'imgboard_cloaked_ip'),
			new Twig\TwigFilter('hs_label', 'imgboard_hs_label'),
			new Twig\TwigFilter('flag_board', 'imgboard_flag_board'),
			new Twig\TwigFilter('date', 'twig_date_filter'),
			new Twig\TwigFilter('poster_id', 'poster_id'),
			new Twig\TwigFilter('poster_id_style', 'poster_id_style'),
			new Twig\TwigFilter('count', 'count'),
			new Twig\TwigFilter('ago', 'Vichan\Functions\Format\ago'),
			new Twig\TwigFilter('until', 'Vichan\Functions\Format\until'),
			new Twig\TwigFilter('push', 'twig_push_filter'),
			new Twig\TwigFilter('bidi_cleanup', 'bidi_cleanup'),
			new Twig\TwigFilter('title_text', 'imgboard_title_text'),
			new Twig\TwigFilter('addslashes', 'addslashes'),
			new Twig\TwigFilter('cloak_ip', 'cloak_ip'),
			new Twig\TwigFilter('cloak_mask', 'cloak_mask'),
		);
	}

	/**
	* Returns a list of functions to add to the existing list.
	*
	* @return array An array of filters
	*/
	public function getFunctions()
	{
		return array(
			new Twig\TwigFunction('time', 'time'),
			new Twig\TwigFunction('floor', 'floor'),
			new Twig\TwigFunction('hiddenInputs', 'hiddenInputs'),
			new Twig\TwigFunction('hiddenInputsHash', 'hiddenInputsHash'),
			new Twig\TwigFunction('ratio', 'twig_ratio_function'),
			new Twig\TwigFunction('secure_link_confirm', 'twig_secure_link_confirm'),
			new Twig\TwigFunction('secure_link', 'twig_secure_link'),
			new Twig\TwigFunction('link_for', 'link_for'),
			new Twig\TwigFunction('imgboard_thread_jsonld', 'imgboard_thread_jsonld'),
			new Twig\TwigFunction('imgboard_pow_on', 'imgboard_pow_on'),
			new Twig\TwigFunction('imgboard_thread_opt_choices', 'imgboard_thread_opt_choices'),
			new Twig\TwigFunction('imgboard_ban_note', 'imgboard_ban_note'),
			new Twig\TwigFunction('imgboard_anon_block_on', 'imgboard_anon_block_on'),
			new Twig\TwigFunction('check_container', 'twig_check_container'),
			// Imgboard: live pending file/link counts for the dashboard badges.
			new Twig\TwigFunction('imgboard_pending_count', 'imgboard_pending_count'),
			// Imgboard: open Mediator-proposal count for the dashboard badge.
			new Twig\TwigFunction('imgboard_modreq_count', 'imgboard_modreq_count'),
			new Twig\TwigFunction('imgboard_fp_alerts_count', 'imgboard_fp_alerts_count'),
			new Twig\TwigFunction('imgboard_survey_new_count', 'imgboard_survey_new_count'),
			// Imgboard: Post Pending approval state + queue size for the dashboard.
			new Twig\TwigFunction('imgboard_ppa_enabled', 'imgboard_ppa_enabled'),
			new Twig\TwigFunction('imgboard_ppa_count', 'imgboard_ppa_count'),
			// Imgboard: pending blocked-word/link suggestion counts for the dashboard.
			new Twig\TwigFunction('imgboard_blocklist_suggested_count', 'imgboard_blocklist_suggested_count'),
			// Imgboard: numbered rules from rules.php, for the ban / propose-ban rule picker.
			new Twig\TwigFunction('imgboard_rules_list', 'imgboard_rules_list'),
			// Imgboard: pass system (name + pending application count for the dashboard).
			new Twig\TwigFunction('imgboard_pass_name', 'imgboard_pass_name'),
			new Twig\TwigFunction('imgboard_is_pass_board', 'imgboard_is_pass_board'),
			new Twig\TwigFunction('imgboard_pass_pending_count', 'imgboard_pass_pending_count')
		);
	}

	/**
	* Returns the name of the extension.
	*
	* @return string The extension name
	*/
	public function getName()
	{
		return 'tinyboard';
	}
}

function twig_push_filter($array, $value) {
	array_push($array, $value);
	return $array;
}

function twig_date_filter($date, $format) {
    if (is_numeric($date)) {
        $date = new DateTime("@$date", new DateTimeZone('UTC'));
    } else {
        $date = new DateTime($date, new DateTimeZone('UTC'));
    }
    return $date->format($format);
}

function twig_hasPermission_filter($mod, $permission, $board = null) {
	return hasPermission($permission, $board, $mod);
}

function twig_extension_filter($value, $case_insensitive = true) {
	$ext = mb_substr($value, mb_strrpos($value, '.') + 1);
	if($case_insensitive)
		$ext = mb_strtolower($ext);
	return $ext;
}

function twig_sprintf_filter( $value, $var) {
	return sprintf($value, $var);
}

function twig_truncate_filter($value, $length = 30, $preserve = false, $separator = '…') {
	if (mb_strlen($value) > $length) {
		if ($preserve) {
			if (false !== ($breakpoint = mb_strpos($value, ' ', $length))) {
				$length = $breakpoint;
			}
		}
		return mb_substr($value, 0, $length) . $separator;
	}
	return $value;
}

function twig_filename_truncate_filter($value, $length = 30, $separator = '…') {
	if (mb_strlen($value) > $length) {
		$value = strrev($value);
		$array = array_reverse(explode(".", $value, 2));
		$array = array_map("strrev", $array);

		$filename = &$array[0];
		$extension = isset($array[1]) ? $array[1] : false;

		$filename = mb_substr($filename, 0, $length - ($extension ? mb_strlen($extension) + 1 : 0)) . $separator;

		return implode(".", $array);
	}
	return $value;
}

function twig_ratio_function($w, $h) {
	return fraction($w, $h, ':');
}
function twig_secure_link_confirm($text, $title, $confirm_message, $href) {
	global $config;

	return '<a onclick="if (event.which==2) return true;if (confirm(\'' . htmlentities(addslashes($confirm_message)) . '\')) document.location=\'?/' . htmlspecialchars(addslashes($href . '/' . make_secure_link_token($href))) . '\';return false;" title="' . htmlentities($title) . '" href="?/' . $href . '">' . $text . '</a>';
}
function twig_secure_link($href) {
	return $href . '/' . make_secure_link_token($href);
}

/*
 * ====================
 *  Container Detection
 * ===================
 */

function twig_check_container() {
	static $is_container = null;
	if ($is_container === null) {
		$is_docker = \is_file("/.dockerenv") || \is_file("/run/.containerenv");
		$is_kubernetes = \is_file("/var/run/secrets/kubernetes.io/serviceaccount/namespace");
		$is_container = $is_docker || $is_kubernetes;
	}
	return $is_container;
}

// Any text as the content of <title>: tags dropped, entities kept single, nothing deceptive.
function imgboard_title_text($text): string {
	$text = html_entity_decode(strip_tags((string)$text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	return htmlspecialchars(imgboard_strip_deceptive($text), ENT_QUOTES, 'UTF-8');
}
