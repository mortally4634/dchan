<?php
/*
 *  HTML that staff below Admin may write (rules, news, messages, log lines). Only listed tags
 *  and attributes survive, so a browser cannot read anything as code that this did not.
 */

const IMGBOARD_HTML_TAGS = 'a abbr article aside audio b big blockquote br caption center cite code col colgroup dd del details dfn div dl dt em figcaption figure font footer h1 h2 h3 h4 h5 h6 header hr i img ins kbd li main mark marquee nav ol p picture pre q rp rt ruby s samp section small source span strike strong sub summary sup table tbody td tfoot th thead time tr tt u ul var video wbr';
const IMGBOARD_HTML_ATTRS = 'align alt border bgcolor cellpadding cellspacing class color cols colspan controls datetime dir face height href id lang loop muted open poster rel reversed rowspan size span src start style target title type valign value width';
// Removed with everything inside; any other unlisted tag is dropped but its text stays.
const IMGBOARD_HTML_DROP = 'applet base embed frame frameset iframe link math meta noembed noframes noscript object plaintext script style svg template textarea title xmp';

function imgboard_html_url_ok(string $url, bool $image): bool {
	$url = strtolower(preg_replace('/[\x00-\x20\x7f-\xa0]+/', '', $url));
	if ($image && preg_match('~\Adata:image/(?:png|gif|jpe?g|webp|avif);~', $url)) return true;
	if (!preg_match('~\A([^/?#]*?):~', $url, $m)) return true; // no scheme: a path on this site, or //host
	return in_array($m[1], $image ? ['http', 'https'] : ['http', 'https', 'mailto', 'irc', 'ircs', 'xmpp', 'magnet', 'tox', 'matrix'], true);
}

// Declarations that cannot load anything or lay text over the staff panel's own controls.
function imgboard_html_style(string $css): string {
	if (preg_match('~[\\\\<>@]|/\*|url\s*\(|expression\s*\(|image-set\s*\(~i', $css)) return '';
	$keep = [];
	foreach (explode(';', $css) as $rule) {
		$rule = trim($rule);
		if ($rule !== '' && !preg_match('/\A(?:position|z-index|behavior|-moz-binding)\s*:/i', $rule)) $keep[] = $rule;
	}
	return implode('; ', $keep);
}

function imgboard_sanitize_html(string $html): string {
	static $tags = null, $attrs, $drop;
	if ($tags === null) {
		list($tags, $attrs, $drop) = array_map(fn($l) => array_fill_keys(explode(' ', $l), true), [IMGBOARD_HTML_TAGS, IMGBOARD_HTML_ATTRS, IMGBOARD_HTML_DROP]);
	}
	if (trim($html) === '') return '';
	$d = new DOMDocument();
	$before = libxml_use_internal_errors(true);
	$ok = $d->loadHTML('<?xml encoding="utf-8"?><div>' . str_replace("\0", '', $html) . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
	libxml_clear_errors();
	libxml_use_internal_errors($before);
	if (!$ok) return htmlspecialchars($html, ENT_QUOTES, 'UTF-8');

	$walk = function (DOMNode $parent) use (&$walk, $tags, $attrs, $drop): void {
		foreach (iterator_to_array($parent->childNodes) as $n) {
			if ($n instanceof DOMText && !($n instanceof DOMCdataSection)) continue;
			if (!($n instanceof DOMElement) || isset($drop[strtolower($n->tagName)])) {
				$parent->removeChild($n);
				continue;
			}
			$walk($n);
			if (!isset($tags[strtolower($n->tagName)])) {
				while ($n->firstChild) $parent->insertBefore($n->firstChild, $n);
				$parent->removeChild($n);
				continue;
			}
			foreach (iterator_to_array($n->attributes) as $a) {
				$name = strtolower($a->name);
				if (!isset($attrs[$name])
						|| ($name === 'href' && !imgboard_html_url_ok($a->value, false))
						|| (($name === 'src' || $name === 'poster') && !imgboard_html_url_ok($a->value, true))) {
					$n->removeAttributeNode($a);
				} elseif ($name === 'style') {
					$css = imgboard_html_style($a->value);
					if ($css === '') $n->removeAttributeNode($a);
					else $n->setAttribute('style', $css);
				}
			}
			if ($n->hasAttribute('target')) $n->setAttribute('rel', 'noopener noreferrer');
		}
	};
	$walk($d);
	$out = '';
	// loadHTML puts anything after a stray </div> beside the wrapper, so read every top node
	foreach ($d->childNodes as $top) {
		if ($top === $d->documentElement && $top instanceof DOMElement && $top->tagName === 'div') {
			foreach ($top->childNodes as $c) $out .= $d->saveHTML($c);
		} else {
			$out .= $d->saveHTML($top);
		}
	}
	return $out;
}
