/**
 * BLKRM Portal: proof review page.
 *
 * - Shows the proof: the image, or every page of a PDF drawn with pdf.js
 *   (bundled in assets/vendor/pdfjs, loaded only here).
 * - Click the proof to drop a pin, write the comment in the side panel.
 * - Threads: reply, resolve / reopen, delete; pins and threads link both ways.
 * - Staff: send this version to the client as the next round (R1, R2…).
 *
 * Approve / request changes uses the shared decision form in portal.js.
 */
(function () {
	'use strict';

	var root = document.querySelector('[data-blkrm-review]');
	if (!root || !window.BLKRM_UI) { return; }

	var ui = window.BLKRM_UI;
	var cfg = window.BLKRM_PORTAL || {};
	var t = cfg.i18n || {};
	var fileId = root.getAttribute('data-file');
	var versionId = parseInt(root.getAttribute('data-version'), 10);
	var kind = root.getAttribute('data-kind');
	var pagesEl = root.querySelector('[data-blkrm-pages]');
	var list = root.querySelector('[data-blkrm-threads]');
	var composer = root.querySelector('[data-blkrm-composer]');
	var pinNote = root.querySelector('[data-blkrm-composer-pin]');
	var clearPin = root.querySelector('[data-blkrm-clear-pin]');
	var showResolved = root.querySelector('[data-blkrm-show-resolved]');
	var openN = root.querySelector('[data-blkrm-open-n]');

	var threads = [];
	var filter = 'open';
	var draft = null; // {page, x, y}

	function fmt(s) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return String(s).replace(/%(\d+\$)?d|%(\d+\$)?s/g, function (m, p1, p2) {
			var n = p1 || p2;
			return n ? args[parseInt(n, 10) - 1] : args[i++];
		});
	}
	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (text !== undefined && text !== null) { e.textContent = text; }
		return e;
	}
	function pageOf(n) { return pagesEl ? pagesEl.querySelector('.rpage[data-page="' + n + '"]') : null; }

	/* ---------- Proof rendering ---------- */
	function layerFor(page) {
		var layer = page.querySelector('.rpage__pins');
		if (!layer) {
			layer = el('div', 'rpage__pins');
			page.appendChild(layer);
		}
		return layer;
	}

	function renderPdf() {
		var base = root.getAttribute('data-pdfjs');
		var loading = root.querySelector('[data-blkrm-pdf-loading]');
		var fail = function (err) {
			if (window.console && err) { window.console.warn('BLKRM review: PDF', err); }
			if (loading) { loading.textContent = t.pdfFailed || 'This PDF couldn’t be shown here. Download it to open it.'; }
		};
		import(base + 'pdf.min.js').then(function (pdfjs) {
			pdfjs.GlobalWorkerOptions.workerSrc = base + 'pdf.worker.min.js';
			return pdfjs.getDocument({
				url: root.getAttribute('data-src'),
				disableRange: true,
				disableStream: true,
				disableAutoFetch: true,
				isEvalSupported: false,
				withCredentials: true,
				standardFontDataUrl: base + 'standard_fonts/'
			}).promise;
		}).then(function (doc) {
			if (loading) { loading.remove(); }
			var width = Math.min(pagesEl.clientWidth || 800, 1400);
			var ratio = Math.min(window.devicePixelRatio || 1, 2);
			var observer = 'IntersectionObserver' in window ? new IntersectionObserver(function (entries) {
				entries.forEach(function (entry) {
					if (entry.isIntersecting) {
						observer.unobserve(entry.target);
						draw(entry.target);
					}
				});
			}, { rootMargin: '600px 0px' }) : null;

			function draw(holder) {
				var n = parseInt(holder.getAttribute('data-page'), 10);
				doc.getPage(n).then(function (page) {
					var base1 = page.getViewport({ scale: 1 });
					var vp = page.getViewport({ scale: (width / base1.width) * ratio });
					var canvas = holder.querySelector('canvas');
					canvas.width = Math.floor(vp.width);
					canvas.height = Math.floor(vp.height);
					return page.render({ canvasContext: canvas.getContext('2d'), viewport: vp }).promise;
				}).then(function () { holder.classList.add('is-drawn'); }).catch(function () {});
			}

			var chain = Promise.resolve();
			for (var i = 1; i <= doc.numPages; i++) {
				(function (n) {
					chain = chain.then(function () { return doc.getPage(n); }).then(function (page) {
						var v = page.getViewport({ scale: 1 });
						var holder = el('div', 'rpage rpage--pdf');
						holder.setAttribute('data-page', String(n));
						holder.style.aspectRatio = v.width + ' / ' + v.height;
						holder.appendChild(el('canvas'));
						holder.appendChild(el('span', 'rpage__n', fmt(t.pageN || 'Page %d', n)));
						pagesEl.appendChild(holder);
						if (observer) { observer.observe(holder); } else { draw(holder); }
					});
				}(i));
			}
			return chain.then(drawPins);
		}).catch(fail);
	}

	/* ---------- Pins ---------- */
	function drawPins() {
		if (!pagesEl) { return; }
		Array.prototype.forEach.call(pagesEl.querySelectorAll('.rpage__pins'), function (l) { l.textContent = ''; });
		var show = showResolved && showResolved.checked;
		threads.forEach(function (th) {
			if (!th.pin || th.x === null) { return; }
			if (th.resolved && !show) { return; }
			var page = pageOf(kind === 'pdf' ? th.page : 0);
			if (!page) { return; }
			var pin = el('button', 'pin' + (th.resolved ? ' is-resolved' : ''), String(th.pin));
			pin.type = 'button';
			pin.style.left = th.x + '%';
			pin.style.top = th.y + '%';
			pin.setAttribute('data-pin-for', th.id);
			pin.setAttribute('aria-label', fmt(t.pinN || 'Pin %d', th.pin));
			layerFor(page).appendChild(pin);
		});
		if (draft) {
			var dpage = pageOf(draft.page);
			if (dpage) {
				var d = el('span', 'pin pin--draft', String(nextPin()));
				d.style.left = draft.x + '%';
				d.style.top = draft.y + '%';
				layerFor(dpage).appendChild(d);
			}
		}
	}

	function nextPin() {
		return threads.filter(function (th) { return th.pin; }).length + 1;
	}

	function setDraft(d) {
		draft = d;
		if (clearPin) { clearPin.hidden = !d; }
		if (pinNote) {
			pinNote.classList.toggle('is-set', !!d);
			pinNote.textContent = d
				? (kind === 'pdf' ? fmt(t.pinOnPage || 'Pin %1$d on page %2$d', nextPin(), d.page) : fmt(t.pinN || 'Pin %d', nextPin()))
				: (kind ? (t.pinHere || '') : (t.general || 'General'));
		}
		drawPins();
	}

	if (pagesEl) {
		pagesEl.addEventListener('click', function (e) {
			var pin = e.target.closest('[data-pin-for]');
			if (pin) {
				focusThread(pin.getAttribute('data-pin-for'));
				return;
			}
			var page = e.target.closest('.rpage');
			if (!page || e.target.closest('.pin--draft')) { return; }
			var box = page.getBoundingClientRect();
			var x = ((e.clientX - box.left) / box.width) * 100;
			var y = ((e.clientY - box.top) / box.height) * 100;
			if (x < 0 || x > 100 || y < 0 || y > 100) { return; }
			setDraft({ page: parseInt(page.getAttribute('data-page'), 10), x: Math.round(x * 1000) / 1000, y: Math.round(y * 1000) / 1000 });
			var area = composer.querySelector('textarea');
			area.focus({ preventScroll: window.innerWidth > 900 });
		});
	}
	if (clearPin) { clearPin.addEventListener('click', function () { setDraft(null); }); }
	if (showResolved) { showResolved.addEventListener('change', drawPins); }

	function flash(node) {
		node.classList.remove('is-flash');
		void node.offsetWidth; // Restart the animation.
		node.classList.add('is-flash');
	}

	function focusThread(id) {
		var th = threads.filter(function (x) { return String(x.id) === String(id); })[0];
		if (!th) { return; }
		var want = th.resolved ? 'resolved' : 'open';
		if (filter !== want) { setFilter(want); }
		var li = list.querySelector('[data-thread="' + id + '"]');
		if (li) {
			li.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
			flash(li);
		}
	}

	function focusPin(id) {
		var pin = pagesEl && pagesEl.querySelector('[data-pin-for="' + id + '"]');
		if (!pin && showResolved && !showResolved.checked) {
			showResolved.checked = true;
			drawPins();
			pin = pagesEl.querySelector('[data-pin-for="' + id + '"]');
		}
		if (pin) {
			pin.scrollIntoView({ behavior: 'smooth', block: 'center' });
			flash(pin);
		}
	}

	/* ---------- Threads ---------- */
	function setFilter(f) {
		filter = f;
		Array.prototype.forEach.call(root.querySelectorAll('[data-blkrm-cfilter]'), function (b) {
			b.setAttribute('aria-pressed', b.getAttribute('data-blkrm-cfilter') === f ? 'true' : 'false');
		});
		renderThreads();
	}

	function who(c) {
		var line = el('span', 'cmt__who');
		line.appendChild(el('strong', '', c.author || '—'));
		if (c.staff) { line.appendChild(el('span', 'cmt__tag', t.blkrm || 'BLKRM')); }
		var time = el('time', 'muted', c.when);
		time.setAttribute('datetime', c.created_at);
		line.appendChild(time);
		return line;
	}

	function action(label, attr, id, cls) {
		var b = el('button', 'link small' + (cls ? ' ' + cls : ''), label);
		b.type = 'button';
		b.setAttribute(attr, id);
		return b;
	}

	function renderThreads() {
		list.textContent = '';
		var shown = threads.filter(function (th) { return filter === 'resolved' ? th.resolved : !th.resolved; });
		if (!shown.length) {
			list.appendChild(el('li', 'muted small threads__empty', filter === 'resolved' ? (t.noResolved || '') : (t.noOpen || '')));
			return;
		}
		shown.forEach(function (th) {
			var li = el('li', 'thread' + (th.resolved ? ' is-resolved' : ''));
			li.setAttribute('data-thread', th.id);

			var head = el('div', 'thread__head');
			var badge;
			if (th.pin) {
				badge = el('button', 'pin pin--list' + (th.resolved ? ' is-resolved' : ''), String(th.pin));
				badge.type = 'button';
				badge.setAttribute('data-goto-pin', th.id);
				badge.setAttribute('aria-label', kind === 'pdf' ? fmt(t.pinOnPage || 'Pin %1$d on page %2$d', th.pin, th.page) : fmt(t.pinN || 'Pin %d', th.pin));
			} else {
				badge = el('span', 'thread__general', t.general || 'General');
			}
			head.appendChild(badge);
			if (th.deleted) {
				head.appendChild(el('span', 'muted small', t.deleted || 'Comment deleted'));
			} else {
				head.appendChild(who(th));
			}
			if (th.pin && kind === 'pdf') { head.appendChild(el('span', 'thread__page muted small', fmt(t.pageN || 'Page %d', th.page))); }
			li.appendChild(head);
			if (!th.deleted) { li.appendChild(el('p', 'cmt__body', th.body)); }

			if (th.replies.length) {
				var ol = el('ol', 'replies');
				th.replies.forEach(function (r) {
					var rli = el('li', 'reply');
					rli.appendChild(who(r));
					rli.appendChild(el('p', 'cmt__body', r.body));
					if (r.can_delete) { rli.appendChild(action(t['delete'] || 'Delete', 'data-del-comment', r.id, 'link--danger')); }
					ol.appendChild(rli);
				});
				li.appendChild(ol);
			}

			if (th.resolved && th.resolved_by) {
				li.appendChild(el('p', 'muted small', fmt(t.resolvedBy || 'Resolved by %s', th.resolved_by)));
			}

			var acts = el('div', 'thread__acts');
			if (!th.deleted) { acts.appendChild(action(t.reply || 'Reply', 'data-reply', th.id)); }
			if (th.can_resolve) { acts.appendChild(action(th.resolved ? (t.reopen || 'Reopen') : (t.resolve || 'Resolve'), 'data-resolve', th.id)); }
			if (th.can_delete) { acts.appendChild(action(t['delete'] || 'Delete', 'data-del-comment', th.id, 'link--danger')); }
			li.appendChild(acts);

			var form = el('form', 'reply-form');
			form.hidden = true;
			form.setAttribute('data-reply-form', th.id);
			var area = el('textarea');
			area.name = 'body';
			area.rows = 2;
			area.maxLength = 2000;
			area.setAttribute('aria-label', t.reply || 'Reply');
			form.appendChild(area);
			var send = el('button', 'btn btn--ghost btn--sm', t.reply || 'Reply');
			send.type = 'submit';
			form.appendChild(send);
			li.appendChild(form);

			list.appendChild(li);
		});
	}

	function apply(data) {
		threads = data.threads || [];
		if (openN) { openN.textContent = data.open ? String(data.open) : ''; }
		renderThreads();
		drawPins();
	}

	function load() {
		ui.api('GET', 'files/' + fileId + '/comments?version_id=' + versionId).then(apply).catch(function (err) {
			list.textContent = '';
			list.appendChild(el('li', 'muted small threads__empty', err.message));
		});
	}

	function busy(form, on) {
		Array.prototype.forEach.call(form.querySelectorAll('button, textarea'), function (x) { x.disabled = on; });
	}

	composer.addEventListener('submit', function (e) {
		e.preventDefault();
		var area = composer.querySelector('textarea');
		var body = area.value.trim();
		if (!body) { ui.toast(t.needComment || 'Write a comment first.', true); area.focus(); return; }
		var payload = { version_id: versionId, body: body };
		if (draft) {
			payload.page = draft.page;
			payload.x = draft.x;
			payload.y = draft.y;
		}
		busy(composer, true);
		ui.api('POST', 'files/' + fileId + '/comments', payload).then(function (data) {
			area.value = '';
			setDraft(null);
			if (filter !== 'open') { filter = 'open'; setFilter('open'); }
			apply(data);
			ui.toast(t.posted || 'Comment posted.');
			if (data.id) {
				var li = list.querySelector('[data-thread="' + data.id + '"]');
				if (li) { flash(li); }
			}
		}).catch(function (err) { ui.toast(err.message, true); }).then(function () { busy(composer, false); });
	});

	list.addEventListener('click', function (e) {
		var b;
		if ((b = e.target.closest('[data-goto-pin]'))) {
			focusPin(b.getAttribute('data-goto-pin'));
		} else if ((b = e.target.closest('[data-reply]'))) {
			var form = list.querySelector('[data-reply-form="' + b.getAttribute('data-reply') + '"]');
			form.hidden = !form.hidden;
			if (!form.hidden) { form.querySelector('textarea').focus(); }
		} else if ((b = e.target.closest('[data-resolve]'))) {
			var th = threads.filter(function (x) { return String(x.id) === b.getAttribute('data-resolve'); })[0];
			b.disabled = true;
			ui.api('POST', 'comments/' + th.id, { resolved: !th.resolved }).then(function (data) {
				apply(data);
				ui.toast(th.resolved ? (t.reopen || 'Reopen') : (t.resolve || 'Resolve'));
			}).catch(function (err) { b.disabled = false; ui.toast(err.message, true); });
		} else if ((b = e.target.closest('[data-del-comment]'))) {
			if (!window.confirm(t.delComment || 'Delete this comment?')) { return; }
			b.disabled = true;
			ui.api('DELETE', 'comments/' + b.getAttribute('data-del-comment')).then(apply)
				.catch(function (err) { b.disabled = false; ui.toast(err.message, true); });
		}
	});

	list.addEventListener('submit', function (e) {
		var form = e.target.closest('[data-reply-form]');
		if (!form) { return; }
		e.preventDefault();
		var area = form.querySelector('textarea');
		var body = area.value.trim();
		if (!body) { area.focus(); return; }
		busy(form, true);
		ui.api('POST', 'files/' + fileId + '/comments', { version_id: versionId, body: body, parent_id: parseInt(form.getAttribute('data-reply-form'), 10) })
			.then(apply).catch(function (err) { busy(form, false); ui.toast(err.message, true); });
	});

	Array.prototype.forEach.call(root.querySelectorAll('[data-blkrm-cfilter]'), function (b) {
		b.addEventListener('click', function () { setFilter(b.getAttribute('data-blkrm-cfilter')); });
	});

	/* ---------- Staff: send this version as the next round ---------- */
	root.addEventListener('click', function (e) {
		var b = e.target.closest('[data-blkrm-send-proof]');
		if (!b) { return; }
		b.disabled = true;
		ui.api('POST', 'files/' + fileId + '/proofs', { version_id: parseInt(b.getAttribute('data-blkrm-send-proof'), 10) })
			.then(function () { window.location.reload(); })
			.catch(function (err) { b.disabled = false; ui.toast(err.message, true); });
	});

	if (kind === 'pdf') {
		renderPdf();
	} else if (kind === 'image') {
		var img = pagesEl.querySelector('img');
		if (img && !img.complete) { img.addEventListener('load', drawPins); }
	}
	setDraft(null);
	load();
}());
