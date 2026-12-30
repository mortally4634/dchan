/*
 * catalog-search.js
 *   - Search and filters threads when on catalog view
 *   - Optional shortcuts 's' and 'esc' to open and close the search.
 *
 * Usage:
 *   $config['additional_javascript'][] = 'js/jquery.min.js';
 *   $config['additional_javascript'][] = 'js/catalog-search.js';
 */
if (active_page == 'catalog') {
	onReady(function() {
		'use strict';

		// 'true' = enable shortcuts
		let useKeybinds = true;

		// trigger the search 400ms after last keystroke
		let delay = 400;
		let timeoutHandle;

		// hide the threads that do not match
		function filter(search_term) {
			search_term = search_term.trim().toLowerCase();
			$('#Grid > .mix').each(function () {
				let text = $(this).find('.replies').clone().children('strong').remove().end().text().toLowerCase();
				$(this).toggleClass('search-miss', text.indexOf(search_term) === -1);
			});
		}

		// catalog.html#search=word, which >>>#/word/ in a post links to
		function searchFromLink() {
			let word = location.hash.match(/^#search=(.+)$/);
			if (!word) return;
			try { word = decodeURIComponent(word[1]); } catch (e) { return; }
			if (!$('#search_field').length) searchToggle();
			$('#search_field').val(word);
			filter(word);
		}

		function searchToggle() {
			let button = $('#catalog_search_button');

			if (!button.data('expanded')) {
				button.data('expanded', '1');
				button.text('Close');
				$('.catalog_search').append(' <input id="search_field" type="text">');
				$('#search_field').focus();
			} else {
				button.removeData('expanded');
				button.text('Search');
				$('.catalog_search').children().last().remove();
				$('#Grid > .mix').removeClass('search-miss');
			}
		}

		$('.threads').before('<span class="catalog_search">[<a id="catalog_search_button" style="text-decoration:none; cursor:pointer;"></a>]</span>');
		$('#catalog_search_button').text('Search');

		$('#catalog_search_button').on('click', searchToggle);
		$('.catalog_search').on('keyup', 'input#search_field', function (e) {
			window.clearTimeout(timeoutHandle);
			timeoutHandle = window.setTimeout(filter, 400, e.target.value);
		});

		searchFromLink();
		$(window).on('hashchange', searchFromLink);

		if (useKeybinds) {
			// 's'
			$('body').on('keydown', function (e) {
				if (e.which === 83 && e.target.tagName === 'BODY' && !(e.ctrlKey || e.altKey || e.shiftKey)) {
					e.preventDefault();
					if ($('#search_field').length !== 0) {
						$('#search_field').focus();
					} else {
						searchToggle();
					}
				}
			});
			// 'esc'
			$('.catalog_search').on('keydown', 'input#search_field', function (e) {
				if (e.which === 27 && !(e.ctrlKey || e.altKey || e.shiftKey)) {
					window.clearTimeout(timeoutHandle);
					searchToggle();
				}
			});
		}
	});
}
