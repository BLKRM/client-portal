/* BLKRM Portal admin: logo picker for client organizations. */
(function ($) {
	'use strict';
	$(function () {
		$(document).on('click', '[data-blkrm-pick-logo]', function (e) {
			e.preventDefault();
			var $form = $(this).closest('form');
			var frame = wp.media({ title: 'Client logo', library: { type: 'image' }, multiple: false });
			frame.on('select', function () {
				var a = frame.state().get('selection').first().toJSON();
				var url = (a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url);
				$form.find('[data-blkrm-logo-id]').val(a.id);
				$form.find('[data-blkrm-logo-preview]').empty().append($('<img>', { src: url, alt: '', css: { maxWidth: 120, maxHeight: 64 } }));
			});
			frame.open();
		});
		// Settings: move stored files to Cloudflare R2, one short batch at a time.
		$(document).on('click', '[data-blkrm-r2-move]', function (e) {
			e.preventDefault();
			var $btn = $(this);
			var $status = $('[data-blkrm-r2-status]');
			var $left = $('[data-blkrm-r2-remaining]');
			if ($btn.data('running')) {
				$btn.data('stop', true).text('Stopping…');
				return;
			}
			$btn.data('running', true).data('stop', false).text('Stop');
			var moved = 0;
			function done(msg) {
				$btn.data('running', false).text('Move files to R2');
				$status.text(msg);
			}
			function next() {
				$.post(ajaxurl, { action: 'blkrm_r2_move', nonce: $btn.data('nonce') })
					.done(function (res) {
						if (!res || !res.success) {
							done((res && res.data && res.data.message) || 'Something went wrong.');
							return;
						}
						var d = res.data;
						moved += d.moved;
						$left.text(d.remaining_label);
						if (d.error) {
							done('Moved ' + moved + '. Stopped: ' + d.error);
							return;
						}
						if (d.remaining.count === 0) {
							done('Done: ' + moved + ' moved. All files are now in R2.');
							$btn.prop('disabled', true);
							return;
						}
						if ($btn.data('stop')) {
							done('Paused after ' + moved + ' moved. Click again to resume.');
							return;
						}
						$status.text('Moving… ' + moved + ' moved so far.');
						next();
					})
					.fail(function (xhr) {
						done('Request failed (HTTP ' + xhr.status + '). Click again to resume; finished files stay moved.');
					});
			}
			$status.text('Moving…');
			next();
		});
		$(document).on('click', '[data-blkrm-clear-logo]', function (e) {
			e.preventDefault();
			var $form = $(this).closest('form');
			$form.find('[data-blkrm-logo-id]').val('0');
			$form.find('[data-blkrm-logo-preview]').empty();
		});
	});
})(jQuery);
