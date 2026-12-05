/**
 * BLKRM Client Portal — client script (no build step, no dependencies).
 *
 * - Light / dark toggle (saved per browser and to the user's account).
 * - Resumable chunked uploads: files are sliced into chunks (8 MB by default),
 *   each sent with its SHA-256, retried with backoff, two at a time. If the
 *   page closes or the connection drops, re-adding the same file resumes from
 *   the chunks the server already has.
 * - Downloads: asks the server for a signed link, then follows it.
 * - Projects: Board / Grid toggle (remembered per user), filters, grid
 *   sorting, and for staff drag-and-drop (or "Move to") between stages.
 * - Project detail: tabs, milestones, phase dates and Scope + Brief approvals.
 * - Home: month calendar with a date box per day.
 * - To-dos: tick done, "Visible to client" switch, inline edit, add form.
 */
(function () {
	'use strict';

	var cfg = window.BLKRM_PORTAL || {};
	var t = cfg.i18n || {};

	function api(method, path, body, headers) {
		var opts = {
			method: method,
			credentials: 'same-origin',
			headers: Object.assign({ 'X-WP-Nonce': cfg.nonce }, headers || {})
		};
		if (body !== undefined) {
			if (body instanceof Blob || body instanceof ArrayBuffer) {
				opts.headers['Content-Type'] = 'application/octet-stream';
				opts.body = body;
			} else {
				opts.headers['Content-Type'] = 'application/json';
				opts.body = JSON.stringify(body);
			}
		}
		return fetch(cfg.restUrl + path, opts).then(function (res) {
			return res.json().catch(function () { return {}; }).then(function (data) {
				if (!res.ok) {
					var err = new Error((data && data.message) || ('HTTP ' + res.status));
					err.status = res.status;
					err.data = data;
					throw err;
				}
				return data;
			});
		});
	}

	/* ---------- Theme ---------- */
	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-blkrm-theme-toggle]');
		if (!btn) { return; }
		var root = document.documentElement;
		var next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
		root.setAttribute('data-theme', next);
		try { localStorage.setItem('blkrm-theme', next); } catch (x) {}
		if (cfg.restUrl) { api('POST', 'me/preferences', { theme: next }).catch(function () {}); }
	});

	/* ---------- Downloads ---------- */
	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-blkrm-download]');
		if (!btn) { return; }
		btn.disabled = true;
		api('POST', 'files/' + btn.getAttribute('data-blkrm-download') + '/download-link', {})
			.then(function (res) { window.location.assign(res.url); })
			.catch(function (err) { window.alert(err.message); })
			.then(function () { setTimeout(function () { btn.disabled = false; }, 1500); });
	});

	/* ---------- Uploads ---------- */
	function sha256Hex(buffer) {
		if (!window.crypto || !window.crypto.subtle) { return Promise.resolve(''); }
		return window.crypto.subtle.digest('SHA-256', buffer).then(function (hash) {
			return Array.prototype.map.call(new Uint8Array(hash), function (b) {
				return ('0' + b.toString(16)).slice(-2);
			}).join('');
		});
	}

	function fmtBytes(n) {
		var u = ['B', 'KB', 'MB', 'GB'], i = 0;
		while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
		return (i ? n.toFixed(1) : n) + ' ' + u[i];
	}

	function storeKey(projectId, file) {
		return 'blkrm-upload:' + projectId + ':' + file.name + ':' + file.size + ':' + file.lastModified;
	}

	function Upload(file, projectId, listEl) {
		this.file = file;
		this.projectId = projectId;
		this.paused = false;
		this.cancelled = false;
		this.done = {};
		this.inFlight = 0;
		this.render(listEl);
	}

	Upload.prototype.render = function (listEl) {
		var li = document.createElement('li');
		li.className = 'upload';
		var row = document.createElement('div');
		row.className = 'upload__row';
		var name = document.createElement('span');
		name.className = 'upload__name';
		name.textContent = this.file.name;
		this.statusEl = document.createElement('span');
		this.statusEl.className = 'upload__status';
		this.pauseBtn = document.createElement('button');
		this.pauseBtn.type = 'button';
		this.pauseBtn.className = 'btn btn--ghost';
		this.pauseBtn.textContent = t.pause || 'Pause';
		this.cancelBtn = document.createElement('button');
		this.cancelBtn.type = 'button';
		this.cancelBtn.className = 'btn btn--ghost';
		this.cancelBtn.textContent = t.cancel || 'Cancel';
		row.appendChild(name);
		row.appendChild(this.statusEl);
		row.appendChild(this.pauseBtn);
		row.appendChild(this.cancelBtn);
		var bar = document.createElement('div');
		bar.className = 'bar';
		this.fill = document.createElement('div');
		this.fill.className = 'bar__fill';
		bar.appendChild(this.fill);
		li.appendChild(row);
		li.appendChild(bar);
		listEl.appendChild(li);
		this.el = li;

		var self = this;
		this.pauseBtn.addEventListener('click', function () { self.togglePause(); });
		this.cancelBtn.addEventListener('click', function () { self.cancel(); });
	};

	Upload.prototype.setStatus = function (text, cls) {
		this.statusEl.textContent = text;
		this.statusEl.className = 'upload__status' + (cls ? ' ' + cls : '');
	};

	Upload.prototype.progress = function () {
		var doneCount = Object.keys(this.done).length;
		var pct = this.total ? Math.round(doneCount / this.total * 100) : 0;
		var bytes = Math.min(this.file.size, doneCount * this.chunkSize);
		this.fill.style.width = pct + '%';
		this.setStatus((t.uploading || 'Uploading') + ' · ' + fmtBytes(bytes) + ' / ' + fmtBytes(this.file.size) + ' · ' + pct + '%');
	};

	Upload.prototype.start = function () {
		var self = this;
		if (cfg.maxBytes && this.file.size > cfg.maxBytes) {
			this.fail(new Error(t.tooLarge || 'Too large'));
			return;
		}
		var key = storeKey(this.projectId, this.file);
		var saved = null;
		try { saved = localStorage.getItem(key); } catch (x) {}

		var begin = saved
			? api('GET', 'uploads/' + saved).catch(function () { return null; })
			: Promise.resolve(null);

		begin.then(function (status) {
			if (status && status.upload_id) { return status; }
			return api('POST', 'uploads', { project_id: Number(self.projectId), name: self.file.name, size: self.file.size });
		}).then(function (session) {
			self.id = session.upload_id;
			self.chunkSize = session.chunk_size;
			self.total = session.total_chunks;
			(session.received || []).forEach(function (i) { self.done[i] = true; });
			try { localStorage.setItem(key, self.id); } catch (x) {}
			self.storageKey = key;
			self.queue = [];
			for (var i = 0; i < self.total; i++) {
				if (!self.done[i]) { self.queue.push(i); }
			}
			self.progress();
			self.pump();
		}).catch(function (err) { self.fail(err); });
	};

	Upload.prototype.pump = function () {
		var self = this;
		if (this.paused || this.cancelled || this.failed) { return; }
		while (this.inFlight < 2 && this.queue.length) {
			this.sendChunk(this.queue.shift(), 0);
		}
		if (!this.inFlight && !this.queue.length && Object.keys(this.done).length === this.total) {
			this.finish();
		}
	};

	Upload.prototype.sendChunk = function (index, attempt) {
		var self = this;
		this.inFlight++;
		var start = index * this.chunkSize;
		var blob = this.file.slice(start, Math.min(start + this.chunkSize, this.file.size));
		blob.arrayBuffer().then(function (buf) {
			return sha256Hex(buf).then(function (hex) {
				return api('PUT', 'uploads/' + self.id + '/chunks/' + index, buf, hex ? { 'X-Chunk-SHA256': hex } : {});
			});
		}).then(function () {
			self.inFlight--;
			self.done[index] = true;
			self.progress();
			self.pump();
		}).catch(function (err) {
			self.inFlight--;
			var permanent = err.status && err.status >= 400 && err.status < 500 && err.status !== 408 && err.status !== 429 && err.data && err.data.code !== 'blkrm_chunk_checksum' && err.data.code !== 'blkrm_chunk_length';
			if (permanent || attempt >= 4) {
				self.fail(err);
				return;
			}
			// Back off 1s, 2s, 4s, 8s, then try this chunk again.
			setTimeout(function () {
				if (self.cancelled || self.failed) { return; }
				if (self.paused) { self.queue.unshift(index); return; }
				self.sendChunk(index, attempt + 1);
			}, Math.pow(2, attempt) * 1000);
		});
	};

	Upload.prototype.finish = function () {
		var self = this;
		if (this.finishing) { return; }
		this.finishing = true;
		this.pauseBtn.hidden = true;
		this.cancelBtn.hidden = true;
		api('POST', 'uploads/' + this.id + '/complete', {}).then(function () {
			try { localStorage.removeItem(self.storageKey); } catch (x) {}
			self.fill.style.width = '100%';
			self.setStatus((t.done || 'Uploaded') + ' · ' + fmtBytes(self.file.size), 'is-done');
			document.dispatchEvent(new CustomEvent('blkrm:uploaded'));
		}).catch(function (err) {
			self.finishing = false;
			self.fail(err);
		});
	};

	Upload.prototype.togglePause = function () {
		this.paused = !this.paused;
		this.el.classList.toggle('is-paused', this.paused);
		this.pauseBtn.textContent = this.paused ? (t.resume || 'Resume') : (t.pause || 'Pause');
		if (this.paused) {
			this.setStatus(t.paused || 'Paused');
		} else {
			this.progress();
			this.pump();
		}
	};

	Upload.prototype.cancel = function () {
		this.cancelled = true;
		if (this.id) { api('DELETE', 'uploads/' + this.id).catch(function () {}); }
		try { localStorage.removeItem(this.storageKey); } catch (x) {}
		this.el.remove();
	};

	Upload.prototype.fail = function (err) {
		this.failed = true;
		this.pauseBtn.hidden = true;
		this.setStatus((t.failed || 'Upload failed') + ': ' + err.message, 'is-error');
	};

	function initUploader(root) {
		var input = root.querySelector('[data-blkrm-file-input]');
		var list = root.querySelector('[data-blkrm-upload-list]');
		var zone = root.querySelector('.dropzone');
		var projectId = root.getAttribute('data-project-id');
		var pending = 0;

		function add(files) {
			Array.prototype.forEach.call(files, function (f) {
				pending++;
				new Upload(f, projectId, list).start();
			});
		}

		input.addEventListener('change', function () { add(input.files); input.value = ''; });
		['dragenter', 'dragover'].forEach(function (ev) {
			zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.add('is-over'); });
		});
		['dragleave', 'drop'].forEach(function (ev) {
			zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.remove('is-over'); });
		});
		zone.addEventListener('drop', function (e) { if (e.dataTransfer && e.dataTransfer.files) { add(e.dataTransfer.files); } });

		// Refresh the file list once every upload in this batch has finished.
		document.addEventListener('blkrm:uploaded', function () {
			pending--;
			if (pending <= 0 && !root.querySelector('.upload__status:not(.is-done)')) {
				setTimeout(function () { window.location.reload(); }, 900);
			}
		});

		window.addEventListener('beforeunload', function (e) {
			if (root.querySelector('.upload__status:not(.is-done):not(.is-error)')) {
				e.preventDefault();
				e.returnValue = '';
			}
		});
	}

	/* ---------- Shared ---------- */
	function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

	function fmt(str) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return String(str).replace(/%(\d)\$[sd]|%[sd]/g, function (m, n) {
			return String(n ? args[Number(n) - 1] : args[i++]);
		});
	}

	var toastTimer;
	function toast(msg, isError) {
		var el = document.querySelector('[data-blkrm-toast]');
		if (!el) { if (isError) { window.alert(msg); } return; }
		el.textContent = msg;
		el.classList.toggle('is-error', !!isError);
		el.hidden = false;
		clearTimeout(toastTimer);
		toastTimer = setTimeout(function () { el.hidden = true; }, isError ? 7000 : 3500);
	}

	function stageName(key) { return (cfg.stages && cfg.stages[key]) || key; }

	/* ---------- Projects: view toggle ---------- */
	function setView(view, save) {
		var board = document.querySelector('[data-blkrm-board]');
		var grid = document.querySelector('[data-blkrm-grid]');
		if (!board || !grid) { return; }
		board.hidden = view !== 'board';
		grid.hidden = view !== 'grid';
		$all('[data-board-only]').forEach(function (el) { el.hidden = view !== 'board'; });
		$all('[data-grid-only]').forEach(function (el) { el.hidden = view !== 'grid'; });
		$all('[data-blkrm-view]').forEach(function (b) {
			b.setAttribute('aria-pressed', b.getAttribute('data-blkrm-view') === view ? 'true' : 'false');
		});
		if (view === 'board') {
			// The stage filter only applies to the grid.
			var st = document.querySelector('[data-filter="stage"]');
			if (st && st.value) { st.value = ''; }
		}
		applyFilters();
		if (save) { api('POST', 'me/preferences', { projects_view: view }).catch(function () {}); }
	}

	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-blkrm-view]');
		if (b) { setView(b.getAttribute('data-blkrm-view'), true); }
	});

	/* ---------- Projects: filters ---------- */
	function filterValues() {
		var f = {};
		$all('[data-filter]').forEach(function (s) { f[s.getAttribute('data-filter')] = s.value; });
		return f;
	}

	function matches(el, f) {
		if (f.type && (' ' + el.getAttribute('data-types') + ' ').indexOf(' ' + f.type + ' ') === -1) { return false; }
		if (f.org && el.getAttribute('data-org') !== f.org) { return false; }
		if (f.lead && el.getAttribute('data-lead') !== f.lead) { return false; }
		if (f.stage && el.tagName === 'TR' && el.getAttribute('data-stage') !== f.stage) { return false; }
		return true;
	}

	function refreshColumns() {
		$all('.col').forEach(function (col) {
			var visible = $all('.card', col).filter(function (c) { return !c.hidden; }).length;
			var n = col.querySelector('[data-col-count]');
			if (n) { n.textContent = visible; }
			var empty = col.querySelector('.col__empty');
			if (empty) { empty.hidden = visible > 0; }
		});
	}

	function applyFilters() {
		var f = filterValues();
		var cards = $all('.board .card');
		cards.forEach(function (c) { c.hidden = !matches(c, f); });
		refreshColumns();
		var rows = $all('[data-grid-body] tr[data-project]');
		var shown = 0;
		rows.forEach(function (r) { r.hidden = !matches(r, f); if (!r.hidden) { shown++; } });
		var empty = document.querySelector('[data-grid-empty]');
		if (empty) { empty.hidden = shown > 0; }
		var count = document.querySelector('[data-blkrm-filter-count]');
		var active = Object.keys(f).some(function (k) { return f[k]; });
		if (count) { count.textContent = active ? fmt(t.shown || 'Showing %1$d of %2$d', shown, rows.length) : ''; }
	}

	document.addEventListener('change', function (e) {
		if (e.target.matches('[data-filter]')) { applyFilters(); }
	});

	/* ---------- Projects: grid sorting ---------- */
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-sort]');
		if (!b) { return; }
		var key = b.getAttribute('data-sort');
		var th = b.closest('th');
		var dir = th.getAttribute('aria-sort') === 'ascending' ? 'descending' : 'ascending';
		$all('th[aria-sort]', th.parentNode).forEach(function (h) { h.setAttribute('aria-sort', 'none'); });
		th.setAttribute('aria-sort', dir);
		var body = document.querySelector('[data-grid-body]');
		var rows = $all('tr[data-project]', body);
		var numeric = key === 'stage' || key === 'progress';
		rows.sort(function (a, b2) {
			var x = a.getAttribute('data-sort-' + key), y = b2.getAttribute('data-sort-' + key);
			var c = numeric ? Number(x) - Number(y) : (x < y ? -1 : x > y ? 1 : 0);
			if (c === 0) { c = a.getAttribute('data-sort-name') < b2.getAttribute('data-sort-name') ? -1 : 1; }
			return dir === 'ascending' ? c : -c;
		});
		var empty = body.querySelector('[data-grid-empty]');
		rows.forEach(function (r) { body.insertBefore(r, empty); });
	});

	/* ---------- Projects: moving cards (staff) ---------- */
	function placeCard(card, stage) {
		var col = document.querySelector('.col[data-stage="' + stage + '"] [data-col-cards]');
		if (!col) { return; }
		col.insertBefore(card, col.querySelector('.col__empty'));
		card.setAttribute('data-stage', stage);
		var sel = card.querySelector('[data-blkrm-move]');
		if (sel) {
			$all('option', sel).forEach(function (o) {
				o.textContent = o.value === stage ? (t.moveTo || 'Move to…') : stageName(o.value);
			});
			sel.value = stage;
		}
		refreshColumns();
	}

	function updateGridRow(id, stage) {
		var row = document.querySelector('[data-grid-body] tr[data-project="' + id + '"]');
		if (!row) { return; }
		var keys = Object.keys(cfg.stages || {});
		var idx = keys.indexOf(stage);
		row.setAttribute('data-stage', stage);
		row.setAttribute('data-sort-stage', idx);
		var label = row.querySelector('[data-stage-label]');
		if (label) { label.textContent = stageName(stage); }
		$all('.steps__s', row).forEach(function (s, i) {
			s.className = 'steps__s' + (i < idx ? ' is-done' : i === idx ? ' is-current' : '');
		});
	}

	function moveProject(id, stage, card) {
		var from = card ? card.getAttribute('data-stage') : null;
		if (card && from === stage) { return Promise.resolve(); }
		var name = card ? card.querySelector('.card__name').textContent : '';
		if (card) { placeCard(card, stage); card.classList.add('is-saving'); }
		return api('POST', 'projects/' + id + '/stage', { stage: stage }).then(function () {
			if (card) {
				card.classList.remove('is-saving');
				updateGridRow(id, stage);
				toast(fmt(t.movedTo || '%1$s moved to %2$s.', name, stageName(stage)));
			}
		}).catch(function (err) {
			if (card) { card.classList.remove('is-saving'); placeCard(card, from); }
			toast(err.message, true);
			throw err;
		});
	}

	document.addEventListener('change', function (e) {
		var sel = e.target.closest('[data-blkrm-move]');
		if (!sel) { return; }
		var id = sel.getAttribute('data-blkrm-move');
		var card = sel.closest('.card');
		sel.disabled = true;
		moveProject(id, sel.value, card).then(function () {
			if (sel.hasAttribute('data-reload')) { window.location.reload(); }
		}).catch(function () {
			if (!card && sel.querySelector('option[selected]')) { sel.value = sel.querySelector('option[selected]').value; }
		}).then(function () { sel.disabled = false; if (card) { sel.focus(); } });
	});

	function initBoard(board) {
		if (!board.hasAttribute('data-editable')) { return; }
		var dragged = null;
		board.addEventListener('dragstart', function (e) {
			var card = e.target.closest('.card');
			if (!card) { return; }
			dragged = card;
			card.classList.add('is-dragging');
			e.dataTransfer.effectAllowed = 'move';
			try { e.dataTransfer.setData('text/plain', card.getAttribute('data-project')); } catch (x) {}
		});
		board.addEventListener('dragend', function () {
			if (dragged) { dragged.classList.remove('is-dragging'); }
			dragged = null;
			$all('.col.is-over', board).forEach(function (c) { c.classList.remove('is-over'); });
		});
		board.addEventListener('dragover', function (e) {
			var col = e.target.closest('.col');
			if (!col || !dragged) { return; }
			e.preventDefault();
			e.dataTransfer.dropEffect = 'move';
			$all('.col.is-over', board).forEach(function (c) { if (c !== col) { c.classList.remove('is-over'); } });
			col.classList.add('is-over');
		});
		board.addEventListener('dragleave', function (e) {
			var col = e.target.closest('.col');
			if (col && !col.contains(e.relatedTarget)) { col.classList.remove('is-over'); }
		});
		board.addEventListener('drop', function (e) {
			var col = e.target.closest('.col');
			if (!col || !dragged) { return; }
			e.preventDefault();
			col.classList.remove('is-over');
			moveProject(dragged.getAttribute('data-project'), col.getAttribute('data-stage'), dragged).catch(function () {});
		});
	}

	/* ---------- Project detail: tabs ---------- */
	function initTabs(root) {
		var tabs = $all('[role="tab"]', root);
		function select(name, focus) {
			var found = tabs.some(function (tab) { return tab.getAttribute('href') === '#' + name; });
			if (!found) { name = 'overview'; }
			tabs.forEach(function (tab) {
				var on = tab.getAttribute('href') === '#' + name;
				tab.setAttribute('aria-selected', on ? 'true' : 'false');
				tab.tabIndex = on ? 0 : -1;
				var panel = document.getElementById(tab.getAttribute('aria-controls'));
				if (panel) { panel.hidden = !on; }
				if (on && focus) { tab.focus(); }
			});
		}
		root.addEventListener('click', function (e) {
			var tab = e.target.closest('[role="tab"]');
			if (!tab) { return; }
			e.preventDefault();
			var name = tab.getAttribute('href').slice(1);
			select(name);
			if (history.replaceState) { history.replaceState(null, '', '#' + name); }
		});
		root.addEventListener('keydown', function (e) {
			var tab = e.target.closest('[role="tab"]');
			if (!tab || ['ArrowLeft', 'ArrowRight', 'Home', 'End'].indexOf(e.key) === -1) { return; }
			e.preventDefault();
			var i = tabs.indexOf(tab);
			var next = e.key === 'Home' ? 0 : e.key === 'End' ? tabs.length - 1 : (i + (e.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
			var name = tabs[next].getAttribute('href').slice(1);
			select(name, true);
			if (history.replaceState) { history.replaceState(null, '', '#' + name); }
		});
		document.addEventListener('click', function (e) {
			var link = e.target.closest('[data-blkrm-tab-link]');
			if (!link) { return; }
			e.preventDefault();
			var name = link.getAttribute('data-blkrm-tab-link');
			select(name);
			if (history.replaceState) { history.replaceState(null, '', '#' + name); }
			var target = document.getElementById((link.getAttribute('href') || '').slice(1));
			(target || root).scrollIntoView({ behavior: 'smooth', block: 'start' });
		});
		var hash = (window.location.hash || '').slice(1);
		select(hash.indexOf('approve-') === 0 ? 'overview' : hash);
	}

	/* ---------- Project detail: actions ---------- */
	function busy(el, on) { $all('button, input, select, textarea', el).forEach(function (x) { x.disabled = on; }); }
	function reload() { window.location.reload(); }

	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-blkrm-request-approval]');
		if (b) {
			b.disabled = true;
			api('POST', 'projects/' + b.getAttribute('data-project') + '/approvals', { kind: b.getAttribute('data-blkrm-request-approval') })
				.then(reload).catch(function (err) { b.disabled = false; toast(err.message, true); });
			return;
		}
		var c = e.target.closest('[data-blkrm-changes]');
		if (c) {
			var box = c.closest('form').querySelector('.decide__note');
			box.hidden = false;
			box.querySelector('textarea').focus();
			return;
		}
		var del = e.target.closest('[data-blkrm-ms-delete]');
		if (del) {
			if (!window.confirm(t.delMs || 'Remove this milestone?')) { return; }
			del.disabled = true;
			api('DELETE', 'milestones/' + del.closest('[data-milestone]').getAttribute('data-milestone'))
				.then(reload).catch(function (err) { del.disabled = false; toast(err.message, true); });
		}
	});

	document.addEventListener('change', function (e) {
		var cb = e.target.closest('[data-blkrm-ms-done]');
		if (!cb) { return; }
		cb.disabled = true;
		api('POST', 'milestones/' + cb.closest('[data-milestone]').getAttribute('data-milestone'), { status: cb.checked ? 'done' : 'upcoming' })
			.then(reload).catch(function (err) { cb.checked = !cb.checked; cb.disabled = false; toast(err.message, true); });
	});

	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (form.matches('[data-blkrm-decide]')) {
			e.preventDefault();
			var decision = (e.submitter && e.submitter.value) || 'approved';
			var note = form.querySelector('textarea').value.trim();
			if (decision === 'changes_requested' && !note) { toast(t.needNote || 'Tell us what to change.', true); return; }
			busy(form, true);
			api('POST', 'approvals/' + form.getAttribute('data-blkrm-decide'), { decision: decision, note: note })
				.then(reload).catch(function (err) { busy(form, false); toast(err.message, true); });
		} else if (form.matches('[data-blkrm-ms-add]')) {
			e.preventDefault();
			busy(form, true);
			api('POST', 'projects/' + form.getAttribute('data-blkrm-ms-add') + '/milestones', {
				name: form.elements.name.value, due_date: form.elements.due_date.value
			}).then(reload).catch(function (err) { busy(form, false); toast(err.message, true); });
		} else if (form.matches('[data-blkrm-phases]')) {
			e.preventDefault();
			var phases = {};
			$all('input[type="date"]', form).forEach(function (input) {
				var m = input.name.match(/^([a-z_]+)\[(start|end)\]$/);
				if (!m) { return; }
				phases[m[1]] = phases[m[1]] || {};
				phases[m[1]][m[2]] = input.value;
			});
			busy(form, true);
			api('POST', 'projects/' + form.getAttribute('data-blkrm-phases') + '/phases', { phases: phases })
				.then(reload).catch(function (err) { busy(form, false); toast(err.message, true); });
		}
	});


	/* ---------- Filters that submit on change ---------- */
	document.addEventListener('change', function (e) {
		var form = e.target.closest('form[data-blkrm-autosubmit]');
		if (form && e.target.matches('select')) { form.submit(); }
	});

	/* ---------- Home calendar: date box ---------- */
	function initCalendar(cal) {
		var open = null; // { cell, box }

		function close(restoreFocus) {
			if (!open) { return; }
			open.box.hidden = true;
			open.cell.setAttribute('aria-expanded', 'false');
			open.cell.classList.remove('is-selected');
			if (restoreFocus) { open.cell.focus(); }
			open = null;
		}

		function place(cell, box) {
			var body = cal.querySelector('.cal__body');
			if (window.matchMedia('(max-width: 720px)').matches) {
				box.style.left = ''; box.style.top = ''; box.classList.add('is-sheet');
				return;
			}
			box.classList.remove('is-sheet');
			var b = body.getBoundingClientRect();
			var c = cell.getBoundingClientRect();
			var w = box.offsetWidth;
			var left = c.right - b.left + 8;
			if (left + w > b.width) { left = c.left - b.left - w - 8; }
			left = Math.max(0, Math.min(left, b.width - w));
			var top = Math.max(0, Math.min(c.top - b.top, body.offsetHeight - box.offsetHeight));
			box.style.left = left + 'px';
			box.style.top = top + 'px';
		}

		cal.addEventListener('click', function (e) {
			if (e.target.closest('[data-daybox-close]')) { close(true); return; }
			var cell = e.target.closest('button[data-day]');
			if (!cell) { return; }
			var same = open && open.cell === cell;
			close(false);
			if (same) { return; }
			var box = cal.querySelector('[data-daybox="' + cell.getAttribute('data-day') + '"]');
			if (!box) { return; }
			box.hidden = false;
			cell.setAttribute('aria-expanded', 'true');
			cell.classList.add('is-selected');
			place(cell, box);
			open = { cell: cell, box: box };
			var first = box.querySelector('a, button');
			if (first) { first.focus({ preventScroll: true }); }
			if (box.classList.contains('is-sheet')) { box.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }
		});
		document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && open) { close(true); } });
		document.addEventListener('click', function (e) {
			if (open && !open.box.contains(e.target) && !e.target.closest('button[data-day]')) { close(false); }
		});
		window.addEventListener('resize', function () { if (open) { place(open.cell, open.box); } });
	}

	/* ---------- To-dos ---------- */
	function todoId(el) { var li = el.closest('[data-todo]'); return li ? li.getAttribute('data-todo') : null; }

	document.addEventListener('change', function (e) {
		var cb = e.target.closest('[data-blkrm-todo-done]');
		if (cb) {
			var li = cb.closest('[data-todo]');
			cb.disabled = true;
			api('POST', 'todos/' + todoId(cb), { status: cb.checked ? 'done' : 'open' })
				.then(function () {
					cb.disabled = false;
					li.classList.toggle('is-done', cb.checked);
					toast(cb.checked ? (t.todoDone || 'Done.') : (t.todoOpen || 'Reopened.'));
				})
				.catch(function (err) { cb.checked = !cb.checked; cb.disabled = false; toast(err.message, true); });
			return;
		}
		var form = e.target.closest('[data-blkrm-todo-add]');
		if (form) { syncAddForm(form); }
	});

	document.addEventListener('click', function (e) {
		var sw = e.target.closest('[data-blkrm-todo-vis]');
		if (sw) {
			var on = sw.getAttribute('aria-checked') !== 'true';
			sw.disabled = true;
			api('POST', 'todos/' + todoId(sw), { visible_to_client: on })
				.then(function () {
					sw.disabled = false;
					sw.setAttribute('aria-checked', on ? 'true' : 'false');
					var txt = sw.querySelector('.switch__text');
					txt.textContent = txt.getAttribute(on ? 'data-on' : 'data-off');
					toast(on ? (t.todoShown || 'Now visible to the client.') : (t.todoHidden || 'Hidden from the client.'));
				})
				.catch(function (err) { sw.disabled = false; toast(err.message, true); });
			return;
		}
		var ed = e.target.closest('[data-blkrm-todo-edit]');
		if (ed) {
			var li = ed.closest('[data-todo]');
			var f = li.querySelector('.todo__edit');
			var btn = li.querySelector('.todo__act [data-blkrm-todo-edit]');
			f.hidden = !f.hidden;
			btn.setAttribute('aria-expanded', f.hidden ? 'false' : 'true');
			li.classList.toggle('is-editing', !f.hidden);
			if (!f.hidden) { f.elements.title.focus(); } else { btn.focus(); }
			return;
		}
		var del = e.target.closest('[data-blkrm-todo-delete]');
		if (del) {
			if (!window.confirm(t.delTodo || 'Delete this to-do?')) { return; }
			del.disabled = true;
			var row = del.closest('[data-todo]');
			api('DELETE', 'todos/' + todoId(del))
				.then(function () { row.parentNode.removeChild(row); toast(t.todoDeleted || 'Deleted.'); })
				.catch(function (err) { del.disabled = false; toast(err.message, true); });
		}
	});

	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (form.matches('[data-blkrm-todo-save]')) {
			e.preventDefault();
			busy(form, true);
			api('POST', 'todos/' + todoId(form), {
				title: form.elements.title.value,
				assignee_id: Number(form.elements.assignee_id.value),
				due_date: form.elements.due_date.value,
				notes: form.elements.notes.value
			}).then(reload).catch(function (err) { busy(form, false); toast(err.message, true); });
		} else if (form.matches('[data-blkrm-todo-add]')) {
			e.preventDefault();
			busy(form, true);
			api('POST', 'todos', {
				project_id: Number(form.elements.project_id.value),
				title: form.elements.title.value,
				assignee_id: Number(form.elements.assignee_id.value),
				due_date: form.elements.due_date.value,
				visible_to_client: form.elements.visible_to_client.checked
			}).then(reload).catch(function (err) { busy(form, false); syncAddForm(form); toast(err.message, true); });
		}
	});

	// Offer only the chosen project's team; a client assignee is always visible.
	function syncAddForm(form) {
		var pick = form.elements.project_id;
		var opt = pick.tagName === 'SELECT' ? pick.options[pick.selectedIndex] : pick;
		var org = opt && opt.getAttribute('data-org');
		var who = form.elements.assignee_id;
		$all('optgroup', who).forEach(function (g) {
			var ok = g.getAttribute('data-org') === '0' || g.getAttribute('data-org') === org;
			g.hidden = !ok;
			$all('option', g).forEach(function (o) { o.disabled = !ok; });
		});
		if (who.selectedOptions[0] && who.selectedOptions[0].disabled) { who.value = '0'; }
		var sel = who.selectedOptions[0];
		var isClient = sel && sel.getAttribute('data-kind') === 'client';
		var vis = form.elements.visible_to_client;
		if (isClient) { vis.checked = true; }
		vis.disabled = isClient;
		var btn = form.querySelector('button[type="submit"]');
		btn.textContent = btn.getAttribute(vis.checked ? 'data-label-visible' : 'data-label-hidden');
	}

	document.addEventListener('DOMContentLoaded', function () {
		Array.prototype.forEach.call(document.querySelectorAll('[data-blkrm-uploader]'), initUploader);
		$all('[data-blkrm-board]').forEach(initBoard);
		$all('[data-blkrm-tabs]').forEach(initTabs);
		$all('[data-blkrm-cal]').forEach(initCalendar);
		$all('[data-blkrm-todo-add]').forEach(syncAddForm);
	});
})();
