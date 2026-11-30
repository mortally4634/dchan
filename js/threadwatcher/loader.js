/*
 * Opt-in thread watcher: adds a checkbox to Options > General and, when it is ticked, loads
 * threadwatcher.user.js. That file is the unmodified Greasy Fork release and is replaced by
 * .github/workflows/update-threadwatcher.yml, so site-specific behaviour belongs here.
 *
 * Usage:
 *   $config['additional_javascript'][] = 'js/jquery.min.js';
 *   $config['additional_javascript'][] = 'js/options.js';
 *   $config['additional_javascript'][] = 'js/options/general.js';
 *   $config['additional_javascript'][] = 'js/threadwatcher/loader.js';
 */
+function () {
	// Only readable while this file is executing. Reusing our ?v= means a rebuilt site
	// never serves a stale cached copy of the watcher.
	var version = new URL(document.currentScript.src).search;
	var loaded = false;

	var load = function () {
		if (loaded) return;
		loaded = true;
		var script = document.createElement('script');
		script.src = configRoot + 'js/threadwatcher/threadwatcher.user.js' + version;
		document.head.appendChild(script);
	};

	$(function () {
		// The watcher cannot build thread links from mod.php?/ URLs.
		if (window.inMod) return;

		if (window.Options && Options.get_tab('general')) {
			var option = $('<label id="threadwatcher-option" style="display:block"><input type="checkbox"> ' +
				_('Thread watcher') + ' <span class="unimportant">(reload to turn off)</span></label>');
			Options.extend_tab('general', option);
			option.find('input')
				.prop('checked', localStorage.threadwatcher === 'true')
				.on('change', function () {
					localStorage.threadwatcher = String(this.checked);
					if (this.checked) load();
				});
		}

		if (localStorage.threadwatcher === 'true') load();
	});
}();
