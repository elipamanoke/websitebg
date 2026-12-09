/* global jQuery, wp, websitebgAdmin */
jQuery(function ($) {
	'use strict';

	var $input = $('#websitebg-images');
	var $list = $('#websitebg-image-list');
	var l10n = window.websitebgAdmin || {};
	var frame;

	function sync() {
		var ids = $list.children('li').map(function () {
			return $(this).data('id');
		}).get();
		$input.val(ids.join(','));
	}

	function addItem(att) {
		if ($list.children('[data-id="' + att.id + '"]').length) {
			return;
		}
		var isVideo = att.type === 'video';
		var thumb;
		if (isVideo) {
			thumb = att.thumb && att.thumb.src && att.thumb.src !== att.icon ? att.thumb.src : att.icon;
		} else {
			thumb = att.sizes && att.sizes.thumbnail ? att.sizes.thumbnail.url : att.url;
		}
		var $li = $('<li/>').attr('data-id', att.id).toggleClass('is-video', isVideo);
		$('<img/>').attr({ src: thumb, alt: '' }).appendTo($li);
		$('<button type="button" class="websitebg-remove">&times;</button>')
			.attr('aria-label', l10n.remove || 'Remove')
			.appendTo($li);
		$list.append($li);
	}

	$list.sortable({ tolerance: 'pointer', update: sync });

	$list.on('click', '.websitebg-remove', function (e) {
		e.preventDefault();
		$(this).closest('li').remove();
		sync();
	});

	$('#websitebg-clear').on('click', function (e) {
		e.preventDefault();
		if ($list.children().length && window.confirm(l10n.confirmAll)) {
			$list.empty();
			sync();
		}
	});

	$('#websitebg-add').on('click', function (e) {
		e.preventDefault();
		if (!frame) {
			frame = wp.media({
				title: l10n.frameTitle,
				button: { text: l10n.frameButton },
				library: { type: ['image', 'video'] },
				multiple: true
			});
			frame.on('open', function () {
				frame.state().get('selection').reset();
			});
			frame.on('select', function () {
				frame.state().get('selection').each(function (model) {
					addItem(model.toJSON());
				});
				sync();
			});
		}
		frame.open();
	});
});
