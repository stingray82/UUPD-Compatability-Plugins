(function ($) {
	'use strict';
	$(function () {
		const root = $('#stackless-fluentcart-uupd-generator');
		if (!root.length) return;
		const fields = root.find('[data-field]');
		let request = null;
		function refresh() {
			if (request) request.abort();
			const data = { action: stacklessFluentCartUupd.action, product_id: root.data('product-id'), nonce: root.data('nonce') };
			fields.each(function () { data[$(this).data('field')] = $(this).val(); });
			request = $.post(ajaxurl, data, function (response) {
				if (!response || !response.success) {
					$('#stackless-fc-uupd-help').text(response && response.data ? response.data : 'Code preview failed.');
					return;
				}
				['constants', 'bootloader', 'inline'].forEach(function (key) {
					$('#stackless-fc-uupd-output-' + key).val(response.data[key] || '');
				});
				$('#stackless-fc-uupd-help').text(response.data.help || '');
			}).fail(function (xhr, status) {
				if (status !== 'abort') $('#stackless-fc-uupd-help').text('Code preview failed. Reload the page and try again.');
			});
		}
		fields.on('input change', refresh);
		refresh();
		root.on('click', '.stackless-fc-uupd-copy', async function () {
			const button = $(this), target = document.getElementById(button.data('target'));
			try { await navigator.clipboard.writeText(target.value); button.nextAll('.stackless-fc-uupd-status').first().text('Copied'); }
			catch (error) { target.focus(); target.select(); button.nextAll('.stackless-fc-uupd-status').first().text('Press Ctrl+C to copy'); }
		});
	});
})(jQuery);
