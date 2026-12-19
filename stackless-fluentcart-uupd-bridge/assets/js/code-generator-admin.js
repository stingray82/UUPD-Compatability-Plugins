(function ($) {
	'use strict';
	$(function () {
		const root = $('#stackless-fluentcart-uupd-generator');
		if (!root.length) return;
		const fields = root.find('[data-field]');
		const help = root.find('#stackless-fc-uupd-help');
		const buttons = root.find('.stackless-fc-uupd-copy');
		const notice = $('<div class="notice notice-error inline" role="alert"><p></p></div>').hide().prependTo(root);
		const keys = ['constants', 'bootloader', 'inline'];
		let request = null;
		let generation = 0;

		function setError(message) {
			notice.find('p').text(message);
			notice.show();
			help.text(message);
			buttons.prop('disabled', true);
		}

		function errorMessage(response, fallback) {
			if (response && typeof response.data === 'string' && response.data.trim()) {
				return response.data;
			}
			if (response && response.data && typeof response.data.message === 'string') {
				return response.data.message;
			}
			return fallback;
		}

		function syncCustomParent() {
			const show = root.find('#stackless-fc-uupd-menu_parent').val() === 'custom'
				&& root.find('#stackless-fc-uupd-menu_placement').val() === 'submenu'
				&& root.find('#stackless-fc-uupd-mode').val() !== 'inline';
			root.find('#stackless-fc-uupd-custom-parent-row').prop('hidden', !show);
		}

		function refresh() {
			syncCustomParent();
			const current = ++generation;
			if (request) request.abort();
			notice.hide();
			help.text('Generating code preview…');
			buttons.prop('disabled', true);
			root.find('.stackless-fc-uupd-status').text('');
			keys.forEach(function (key) {
				root.find('#stackless-fc-uupd-output-' + key).val('');
			});

			if (!window.stacklessFluentCartUupd || !window.ajaxurl) {
				setError('Code preview could not start. Reload the page and try again.');
				return;
			}
			const data = { action: window.stacklessFluentCartUupd.action, product_id: root.data('product-id'), nonce: root.data('nonce') };
			fields.each(function () { data[$(this).data('field')] = $(this).val(); });
			request = $.post(window.ajaxurl, data, function (response) {
				if (current !== generation) return;
				if (!response || !response.success || !response.data) {
					setError(errorMessage(response, 'Code preview failed.'));
					return;
				}
				keys.forEach(function (key) {
					root.find('#stackless-fc-uupd-output-' + key).val(response.data[key] || '');
				});
				help.text(response.data.help || '');
				buttons.prop('disabled', false);
			}).fail(function (xhr, status) {
				if (current !== generation || status === 'abort') return;
				const fallback = xhr.status === 403
					? 'Code preview was denied. Reload the product licensing page and try again.'
					: 'Code preview failed' + (xhr.status ? ' (HTTP ' + xhr.status + ')' : '') + '. Reload the page and try again.';
				setError(errorMessage(xhr.responseJSON, fallback));
			});
		}
		fields.on('input change', refresh);
		refresh();
		root.on('click', '.stackless-fc-uupd-copy', async function () {
			const button = $(this), target = document.getElementById(button.data('target'));
			if (button.prop('disabled') || !target || !target.value) return;
			try { await navigator.clipboard.writeText(target.value); button.nextAll('.stackless-fc-uupd-status').first().text('Copied'); }
			catch (error) { target.focus(); target.select(); button.nextAll('.stackless-fc-uupd-status').first().text('Press Ctrl+C to copy'); }
		});
	});
})(jQuery);
