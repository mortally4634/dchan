/*
 * strip-filenames.js - "Strip filenames" option for the General tab.
 *
 * Per-visitor toggle that hides original filenames. Cosmetic only; to withhold
 * them server-side use $config['strip_filenames'].
 *
 * Usage:
 *   $config['additional_javascript'][] = 'js/strip-filenames.js';
 */

$(document).ready(function(){
	var KEY = 'strip_filenames';

	var apply = function(){
		$(document.body).toggleClass('strip-filenames', localStorage[KEY] === 'true');
	};

	apply();

	if (window.Options && Options.get_tab('general')) {
		Options.extend_tab('general',
			"<label id='strip-filenames'><input type='checkbox' /> " + _('Strip filenames') + "</label>");
		var cb = $('#strip-filenames > input');
		cb.prop('checked', localStorage[KEY] === 'true');
		cb.on('change', function(){
			localStorage[KEY] = this.checked ? 'true' : 'false';
			apply();
		});
	}
});
