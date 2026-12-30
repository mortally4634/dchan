/* Staff: the bar that appears once a post's checkbox is ticked. */
$(function () {
	var $bar = $('#ticked'), $form = $('form[name="postcontrols"]');
	if (!$bar.length || !$form.length) return;

	function ticked() { return $form.find('input.delete:checked'); }

	function update() {
		var ids = ticked().map(function () { return this.name.replace('delete_', ''); }).get();
		$bar.find('[name="posts"]').val(ids.join(','));
		$('#ticked-count').text(ids.length + (ids.length === 1 ? ' post' : ' posts'));
		// Themes have no colour variables: use the one this theme gives replies.
		$bar.css('background-color', $('div.post.reply').first().css('background-color') || '').toggle(ids.length > 0);
	}

	$form.on('change', 'input.delete', update);
	$('#ticked-none').on('click', function (e) {
		e.preventDefault();
		ticked().prop('checked', false).first().trigger('change');
	});
	$bar.on('click', 'button', function (e) {
		if (this.value.indexOf('ban') === 0 && !$.trim($bar.find('[name="reason"]').val())) {
			e.preventDefault();
			$bar.find('[name="reason"]').focus();
			return;
		}
		if (this.dataset.ask && !confirm(this.dataset.ask + ' (' + $('#ticked-count').text() + ')')) e.preventDefault();
	});
	// Enter in a text field must not press the first button, which deletes.
	$bar.on('keydown', 'input', function (e) { if (e.which === 13) e.preventDefault(); });
	update();
});
