// threadwatcher.user.js is overwritten by CI; site-specific behaviour belongs here.
+function () {
	// currentScript is only set while this file executes.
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
