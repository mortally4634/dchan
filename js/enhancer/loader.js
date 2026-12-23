// enhancer.user.js is overwritten by CI; site-specific behaviour belongs here.
+function () {
	// currentScript is only set while this file executes.
	var version = new URL(document.currentScript.src).search;
	var loaded = false;

	var load = function () {
		if (loaded) return;
		loaded = true;
		var script = document.createElement('script');
		script.src = configRoot + 'js/enhancer/enhancer.user.js' + version;
		document.head.appendChild(script);
	};

	$(function () {
		// The enhancer cannot build thread links from mod.php?/ URLs.
		if (window.inMod) return;

		if (window.Options && Options.get_tab('general')) {
			var option = $('<label id="enhancer-option" style="display:block"><input type="checkbox"> ' +
				_('Soyjak Party Enhancer') + ' <span class="unimportant">(reload to turn off)</span></label>');
			Options.extend_tab('general', option);
			option.find('input')
				.prop('checked', localStorage.enhancer === 'true')
				.on('change', function () {
					localStorage.enhancer = String(this.checked);
					if (this.checked) load();
				});

			Options.extend_tab('general', $('<div id="enhancer-note" class="unimportant" style="margin-left:1.6em">' +
				'Like this enhancer? Use it on Soyjak.Party by installing ' +
				'<a href="https://greasyfork.org/en/scripts/612049-soyjak-party-enhancer" target="_blank" rel="noopener">this</a> userscript.' +
				'</div>'));
		}

		if (localStorage.enhancer === 'true') load();
	});
}();
