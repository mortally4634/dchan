/*
 * strip-filenames.js - "Strip filenames" option for the General tab.
 *
 * Per-visitor toggle, on by default: the file link shows the stored name, and staff
 * get the original in the details behind it. Unticked, the original is the link and
 * the name of a download. The page holds both names; to withhold originals
 * server-side use $config['strip_filenames'].
 *
 * Usage:
 *   $config['additional_javascript'][] = 'js/strip-filenames.js';
 */

$(document).ready(function(){
	var KEY = 'strip_filenames';

	var stripped = function(){
		return localStorage[KEY] !== 'false';
	};

	var apply = function(){
		$(document.body).toggleClass('original-filenames', !stripped());
	};

	apply();

	// Visitors' download links carry no name of their own.
	$(document).on('click', 'a.file-download', function(){
		var original = $(this).closest('.file').attr('data-filename'), given = this.getAttribute('download');
		if (original && (given === '' || given === original && $(this).data('named')))
			$(this).data('named', true).attr('download', stripped() ? '' : original);
	});

	if (window.Options && Options.get_tab('general')) {
		Options.extend_tab('general',
			"<label id='strip-filenames'><input type='checkbox' /> " + _('Strip filenames') + "</label>");
		var cb = $('#strip-filenames > input');
		cb.prop('checked', stripped());
		cb.on('change', function(){
			localStorage[KEY] = this.checked ? 'true' : 'false';
			apply();
		});
	}
});
