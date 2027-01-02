if (active_page == 'catalog') $(function(){
	if (localStorage.catalog !== undefined) {
		var catalog = JSON.parse(localStorage.catalog);
	} else {
		var catalog = {};
		localStorage.catalog = JSON.stringify(catalog);
	}

	// Highest first, with sticky threads on top.
	function sortGrid(key) {
		var grid = document.getElementById('Grid');
		var rows = Array.prototype.map.call(grid.querySelectorAll('.mix'), function(el) {
			return { el: el, sticky: el.dataset.sticky === 'true' ? 1 : 0, value: key === 'random' ? Math.random() : Number(el.dataset[key]) || 0 };
		});
		rows.sort(function(a, b) { return b.sticky - a.sticky || b.value - a.value; });
		var sorted = document.createDocumentFragment();
		rows.forEach(function(row) { sorted.append(row.el, ' '); });
		grid.textContent = '';
		grid.append(sorted);
	}

	$("#sort_by").change(function(){
		var value = this.value;
		sortGrid(value.split(':')[0]);
		catalog.sort_by = value;
		localStorage.catalog = JSON.stringify(catalog);
	});

	$("#image_size").change(function(){
		var value = this.value, old;
		$(".grid-li").removeClass("grid-size-vsmall");
		$(".grid-li").removeClass("grid-size-small");
		$(".grid-li").removeClass("grid-size-large");
		$(".grid-li").addClass("grid-size-"+value);
		catalog.image_size = value;
		localStorage.catalog = JSON.stringify(catalog);
	});

	if (catalog.sort_by !== undefined) {
		$('#sort_by').val(catalog.sort_by).trigger('change');
	}
	if (catalog.image_size !== undefined) {
		$('#image_size').val(catalog.image_size).trigger('change');
	}

	$('div.thread').on('click', function(e) {
		if ($(this).css('overflow-y') === 'hidden') {
			$(this).css('overflow-y', 'auto');
			$(this).css('width', '100%');
		} else {
			$(this).css('overflow-y', 'hidden');
			$(this).css('width', 'auto');
		}
	});
});
