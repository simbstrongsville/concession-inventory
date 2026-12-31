/* wp-admin > Inventory > Items: drag sections, and items inside their section.
 * jQuery UI sortable and touch-punch both come with WordPress. Every drop is
 * saved at once. The handles also work with the up and down arrow keys. */
jQuery(function ($) {
	'use strict';
	var status = $('#cinv-status'), last = $.Deferred().resolve();

	function save(data) {
		status.removeClass('bad').text('Saving…');
		// One after the other, so quick drags are saved in the order they were made.
		var send = function () { return $.post(window.ajaxurl, $.extend({ action: 'cinv_order', _ajax_nonce: window.CINV_ITEMS.nonce }, data)); };
		last = last.then(send, send).then(function () {
			status.text('Order saved.');
		}, function () {
			status.addClass('bad').text('The new order could not be saved. Reload the page and try again.');
			return $.Deferred().reject();
		});
	}
	function saveSections() {
		save({ sections: $('.cinv-section').map(function () { return $(this).attr('data-section'); }).get() });
	}
	function saveItems(list) {
		save({ items: list.children('.cinv-row').map(function () { return $(this).attr('data-id'); }).get() });
	}
	var options = {
		axis: 'y',
		placeholder: 'cinv-gap',
		forcePlaceholderSize: true,
		tolerance: 'pointer',
		cancel: '' // The handles are buttons, which sortable ignores by default.
	};
	$('.cinv-sections').sortable($.extend({}, options, { handle: '> header .cinv-handle', update: saveSections }));
	$('.cinv-rows').each(function () {
		var list = $(this);
		list.sortable($.extend({}, options, { handle: '.cinv-handle', update: function (e) { e.stopPropagation(); saveItems(list); } }));
	});

	$('.cinv-sections').on('keydown', '.cinv-handle', function (e) {
		var up = e.key === 'ArrowUp';
		if (!up && e.key !== 'ArrowDown') return;
		e.preventDefault();
		var row = $(this).closest('.cinv-row, .cinv-section'), other = up ? row.prev() : row.next();
		if (!other.length) return;
		if (up) row.insertBefore(other); else row.insertAfter(other);
		$(this).trigger('focus');
		if (row.hasClass('cinv-row')) saveItems(row.parent()); else saveSections();
	});
});
