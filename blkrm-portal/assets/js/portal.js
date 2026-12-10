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
 * - Requests: 3-step form saved as a draft as you go; staff accept / ask for
 *   changes / decline.
 * - Resources: kind filter, staff add / edit / delete.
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

	/* ---------- Choose your view (staff) ---------- */
	function viewAs(orgId, el) {
		if (el) { el.disabled = true; }
		api('POST', 'me/view', { org_id: orgId })
			.then(function () { window.location.reload(); })
			.catch(function (err) { if (el) { el.disabled = false; } toast(err.message, true); });
	}
	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-blkrm-viewas]');
		if (!btn || btn.getAttribute('aria-pressed') === 'true') { return; }
		viewAs(parseInt(btn.getAttribute('data-blkrm-viewas'), 10), btn);
	});
	document.addEventListener('change', function (e) {
		var sel = e.target.closest('[data-blkrm-viewas-client]');
		if (sel) { viewAs(parseInt(sel.value, 10), sel); }
	});

	/* ---------- Downloads ---------- */
	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-blkrm-download]');
		if (!btn) { return; }
		btn.disabled = true;
		var dlBody = btn.hasAttribute('data-version') ? { version_id: parseInt(btn.getAttribute('data-version'), 10) } : {};
		api('POST', 'files/' + btn.getAttribute('data-blkrm-download') + '/download-link', dlBody)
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

	function storeKey(target, file, opts) {
		var where = target.key === 'project_id' ? target.id : target.key + '-' + target.id;
		var extra = (opts.fileId ? ':v' + opts.fileId : '') + (opts.folder ? ':' + opts.folder : '');
		return 'blkrm-upload:' + where + extra + ':' + file.name + ':' + file.size + ':' + file.lastModified;
	}

	// target: {key: 'project_id' | 'request_id' | 'resource_id' | 'library_org_id', id: Number}.
	// opts: {folder, fileId (upload a new version of this file), note}.
	function Upload(file, target, listEl, root, opts) {
		this.file = file;
		this.target = target;
		this.root = root;
		this.opts = opts || {};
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
		name.textContent = (this.opts.folder ? this.opts.folder + '/' : '') + this.file.name;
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
		var key = storeKey(this.target, this.file, this.opts);
		var saved = null;
		try { saved = localStorage.getItem(key); } catch (x) {}

		var begin = saved
			? api('GET', 'uploads/' + saved).catch(function () { return null; })
			: Promise.resolve(null);

		begin.then(function (status) {
			if (status && status.upload_id) { return status; }
			var body = { name: self.file.name, size: self.file.size };
			body[self.target.key] = Number(self.target.id);
			if (self.opts.folder) { body.folder = self.opts.folder; }
			if (self.opts.fileId) { body.file_id = Number(self.opts.fileId); }
			return api('POST', 'uploads', body);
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
		api('POST', 'uploads/' + this.id + '/complete', { note: this.opts.note || '' }).then(function (res) {
			try { localStorage.removeItem(self.storageKey); } catch (x) {}
			self.fill.style.width = '100%';
			self.setStatus((t.done || 'Uploaded') + ' · ' + fmtBytes(self.file.size), 'is-done');
			self.result = res || {};
			document.dispatchEvent(new CustomEvent('blkrm:uploaded', { detail: { root: self.root, fileId: self.opts.fileId, newFileId: res && res.file_id, upload: self } }));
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
		var pending = 0;

		// Where files go: a project, a request or a resource. A request form
		// may not be saved yet, so it can supply the ID when the first file is
		// added (root.blkrmTarget returns a promise of the ID).
		function target() {
			if (Number(root.getAttribute('data-library-org')) > 0) {
				return Promise.resolve({ key: 'library_org_id', id: root.getAttribute('data-library-org') });
			}
			var keys = ['project', 'request', 'resource'];
			for (var i = 0; i < keys.length; i++) {
				if (root.hasAttribute('data-' + keys[i] + '-id')) {
					var key = keys[i] + '_id';
					var id = root.getAttribute('data-' + keys[i] + '-id');
					if (Number(id) > 0) { return Promise.resolve({ key: key, id: id }); }
					if (root.blkrmTarget) {
						return root.blkrmTarget().then(function (newId) {
							root.setAttribute('data-' + key.replace('_id', '') + '-id', newId);
							return { key: key, id: newId };
						});
					}
				}
			}
			return Promise.reject(new Error('No upload target'));
		}

		var folderInput = root.querySelector('[data-blkrm-upload-folder]');

		// items: File objects, or {file, dir} from a dropped folder.
		function add(items) {
			items = Array.prototype.slice.call(items);
			if (!items.length) { return; }
			var base = folderInput ? folderInput.value.trim().replace(/^\/+|\/+$/g, '') : '';
			target().then(function (tg) {
				items.forEach(function (it) {
					var file = it instanceof Blob ? it : it.file;
					var dir = it instanceof Blob ? '' : it.dir;
					var folder = [base, dir].filter(Boolean).join('/');
					pending++;
					new Upload(file, tg, list, root, { folder: folder }).start();
				});
			}).catch(function (err) { toast(err.message, true); });
		}

		input.addEventListener('change', function () { add(input.files); input.value = ''; });
		['dragenter', 'dragover'].forEach(function (ev) {
			zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.add('is-over'); });
		});
		['dragleave', 'drop'].forEach(function (ev) {
			zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.remove('is-over'); });
		});
		zone.addEventListener('drop', function (e) {
			var dt = e.dataTransfer;
			if (!dt) { return; }
			var entries = dt.items ? Array.prototype.map.call(dt.items, function (i) { return i.webkitGetAsEntry ? i.webkitGetAsEntry() : null; }) : [];
			if (folderInput && entries.length && entries.every(Boolean) && entries.some(function (en) { return en.isDirectory; })) {
				// Folders keep their structure (when this list has folders).
				collect(entries).then(add);
			} else if (dt.files) {
				add(dt.files);
			}
		});

		// Refresh the file list once every upload in this batch has finished.
		document.addEventListener('blkrm:uploaded', function (e) {
			if (e.detail && e.detail.root !== root) { return; }
			pending--;
			if (root.hasAttribute('data-no-reload')) { return; }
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

	// Walk dropped folders: [{file, dir}] with the path of folders inside.
	function collect(entries) {
		var out = [];
		function walk(entry, dir) {
			if (entry.isFile) {
				return new Promise(function (res) {
					entry.file(function (f) {
						if (f.name.charAt(0) !== '.') { out.push({ file: f, dir: dir }); }
						res();
					}, function () { res(); });
				});
			}
			var reader = entry.createReader();
			var path = dir ? dir + '/' + entry.name : entry.name;
			return new Promise(function (res) {
				var all = [];
				(function more() {
					reader.readEntries(function (batch) {
						if (!batch.length) {
							Promise.all(all.map(function (en) { return walk(en, path); })).then(res);
							return;
						}
						all = all.concat(Array.prototype.slice.call(batch));
						more();
					}, function () { res(); });
				}());
			});
		}
		return Promise.all(entries.map(function (en) { return walk(en, ''); })).then(function () { return out; });
	}

	/* ---------- Files: search, folder filter ---------- */
	function filterFiles(view) {
		var q = (view.querySelector('[data-blkrm-file-search]') || {}).value || '';
		q = q.trim().toLowerCase();
		var chip = view.querySelector('[data-blkrm-folder-filter][aria-pressed="true"]');
		var folder = chip ? chip.getAttribute('data-blkrm-folder-filter') : '*';
		var any = false;
		$all('[data-blkrm-fgroup]', view).forEach(function (g) {
			var gf = g.getAttribute('data-blkrm-fgroup');
			var groupOn = folder === '*' || gf === '*' || gf === folder;
			var shown = 0;
			$all('[data-blkrm-file-row]', g).forEach(function (row) {
				var on = groupOn && (!q || row.getAttribute('data-name').indexOf(q) !== -1);
				row.hidden = !on;
				if (on) { shown++; }
			});
			g.hidden = !shown;
			if (shown) { any = true; }
		});
		var none = view.querySelector('[data-blkrm-file-none]');
		if (none) { none.hidden = any; }
	}
	document.addEventListener('input', function (e) {
		var s = e.target.closest('[data-blkrm-file-search]');
		if (s) { filterFiles(s.closest('[data-blkrm-files]')); }
	});
	document.addEventListener('click', function (e) {
		var chip = e.target.closest('[data-blkrm-folder-filter]');
		if (!chip) { return; }
		var view = chip.closest('[data-blkrm-files]');
		$all('[data-blkrm-folder-filter]', view).forEach(function (c) { c.setAttribute('aria-pressed', c === chip ? 'true' : 'false'); });
		filterFiles(view);
	});
	document.addEventListener('change', function (e) {
		var sel = e.target.closest('[data-blkrm-autosubmit]');
		if (sel && sel.form) { sel.form.submit(); }
	});

	/* ---------- Files: viewer (preview, versions, new version, rename / move) ---------- */
	(function () {
		var dlg = document.querySelector('[data-blkrm-viewer]');
		if (!dlg || typeof dlg.showModal !== 'function') { return; }
		var stage = dlg.querySelector('[data-blkrm-viewer-stage]');
		var list = dlg.querySelector('[data-blkrm-viewer-versions]');
		var staff = dlg.getAttribute('data-staff') === '1';
		var vroot = dlg.querySelector('[data-blkrm-version-uploader]');
		var edit = dlg.querySelector('[data-blkrm-file-edit]');
		var file = null, showing = 0, dirty = false;

		function el(tag, cls, text) {
			var n = document.createElement(tag);
			if (cls) { n.className = cls; }
			if (text !== undefined) { n.textContent = text; }
			return n;
		}
		function when(iso) {
			try { return new Date(iso).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' }); } catch (x) { return ''; }
		}
		function ext(name) { var m = /\.([^.]+)$/.exec(name || ''); return m ? m[1].toUpperCase().slice(0, 4) : ''; }

		function show(v) {
			showing = v.id;
			stage.textContent = '';
			$all('.version', list).forEach(function (li) { li.classList.toggle('is-showing', Number(li.getAttribute('data-id')) === v.id); });
			if (!v.preview) {
				var box = el('div', 'viewer__none');
				box.appendChild(el('span', 'file__ext', ext(file.name)));
				box.appendChild(el('p', '', t.noPreview || 'This file type can’t be shown in the browser. Download it to open it.'));
				stage.appendChild(box);
				return;
			}
			stage.appendChild(el('p', 'viewer__none', t.loading || 'Loading…'));
			api('POST', 'files/' + file.id + '/download-link', { version_id: v.id, inline: true }).then(function (res) {
				if (showing !== v.id) { return; }
				stage.textContent = '';
				var m;
				if (v.preview === 'image') { m = el('img'); m.alt = file.name; m.src = res.url; }
				else if (v.preview === 'pdf') { m = el('iframe'); m.title = file.name; m.src = res.url; }
				else if (v.preview === 'video') { m = el('video'); m.controls = true; m.preload = 'metadata'; m.src = res.url; }
				else { m = el('audio'); m.controls = true; m.src = res.url; }
				stage.appendChild(m);
			}).catch(function (err) { stage.textContent = ''; stage.appendChild(el('p', 'viewer__none', err.message)); });
		}

		function render() {
			dlg.querySelector('[data-blkrm-viewer-name]').textContent = file.name;
			dlg.querySelector('[data-blkrm-viewer-meta]').textContent = [file.folder, 'v' + file.version, file.size_human].filter(Boolean).join(' · ');
			var rev = dlg.querySelector('[data-blkrm-viewer-review]');
			if (rev) {
				rev.hidden = !file.review_url;
				rev.href = file.review_url || '#';
			}
			list.textContent = '';
			file.versions.forEach(function (v) {
				var li = el('li', 'version' + (v.current ? ' is-current' : ''));
				li.setAttribute('data-id', v.id);
				li.appendChild(el('span', 'version__n', 'v' + v.version));
				li.appendChild(el('span', 'version__meta', [v.current ? (t.current || 'Current') : '', v.size_human, v.uploader, when(v.created)].filter(Boolean).join(' · ')));
				if (v.note) { li.appendChild(el('span', 'version__note', v.note)); }
				var acts = el('span', 'version__acts');
				if (v.preview) {
					var b1 = el('button', '', t.view || 'View');
					b1.type = 'button';
					b1.addEventListener('click', function () { show(v); });
					acts.appendChild(b1);
				}
				var b2 = el('button', '', t.download || 'Download');
				b2.type = 'button';
				b2.addEventListener('click', function () { download(v.id); });
				acts.appendChild(b2);
				if (staff && !v.current) {
					var b3 = el('button', '', t.makeCurrent || 'Make current');
					b3.type = 'button';
					b3.addEventListener('click', function () {
						b3.disabled = true;
						api('POST', 'files/' + file.id + '/restore', { version_id: v.id }).then(function () { dirty = true; load(file.id); })
							.catch(function (err) { b3.disabled = false; toast(err.message, true); });
					});
					acts.appendChild(b3);
				}
				li.appendChild(acts);
				list.appendChild(li);
			});
			// Uploads go where the file lives.
			vroot.hidden = !(file.project_id || file.library);
			if (edit) {
				edit.elements.name.value = file.name;
				edit.elements.folder.value = file.folder || '';
			}
			var cur = file.versions.filter(function (v) { return v.current; })[0] || file.versions[0];
			if (cur) { show(cur); }
		}

		function load(id) {
			return api('GET', 'files/' + id).then(function (f) { file = f; render(); })
				.catch(function (err) { toast(err.message, true); dlg.close(); });
		}
		function download(versionId) {
			api('POST', 'files/' + file.id + '/download-link', versionId ? { version_id: versionId } : {})
				.then(function (res) { window.location.assign(res.url); })
				.catch(function (err) { toast(err.message, true); });
		}

		document.addEventListener('click', function (e) {
			var open = e.target.closest('[data-blkrm-file-open]');
			if (!open) { return; }
			e.preventDefault();
			stage.textContent = '';
			list.textContent = '';
			dlg.querySelector('[data-blkrm-viewer-name]').textContent = open.closest('[data-blkrm-file-row]') ? open.closest('[data-blkrm-file-row]').querySelector('.file__open').textContent : '';
			$all('[data-blkrm-upload-list]', vroot).forEach(function (u) { u.textContent = ''; });
			dlg.showModal();
			load(open.getAttribute('data-blkrm-file-open'));
		});
		dlg.querySelector('[data-blkrm-viewer-close]').addEventListener('click', function () { dlg.close(); });
		dlg.querySelector('[data-blkrm-viewer-download]').addEventListener('click', function () { if (file) { download(0); } });
		dlg.addEventListener('click', function (e) { if (e.target === dlg) { dlg.close(); } });
		dlg.addEventListener('close', function () {
			stage.textContent = ''; // Stop video / audio.
			if (dirty) { window.location.reload(); }
		});

		// New version.
		var vinput = vroot.querySelector('[data-blkrm-file-input]');
		var vnote = vroot.querySelector('[data-blkrm-version-note]');
		vinput.addEventListener('change', function () {
			var f = vinput.files[0];
			vinput.value = '';
			if (!f || !file) { return; }
			var tg = file.project_id ? { key: 'project_id', id: file.project_id } : { key: 'library_org_id', id: file.org_id };
			new Upload(f, tg, vroot.querySelector('[data-blkrm-upload-list]'), vroot, { fileId: file.id, note: vnote.value.trim() }).start();
		});
		document.addEventListener('blkrm:uploaded', function (e) {
			if (!e.detail || e.detail.root !== vroot || !file) { return; }
			vnote.value = '';
			dirty = true;
			load(file.id);
		});

		if (edit) {
			edit.addEventListener('submit', function (e) {
				e.preventDefault();
				busy(edit, true);
				api('POST', 'files/' + file.id, { name: edit.elements.name.value.trim(), folder: edit.elements.folder.value.trim() })
					.then(function () { dirty = true; busy(edit, false); toast(t.saved || 'Saved'); return load(file.id); })
					.catch(function (err) { busy(edit, false); toast(err.message, true); });
			});
			edit.querySelector('[data-blkrm-file-delete]').addEventListener('click', function () {
				if (!window.confirm(t.delFile || 'Delete this file and all its versions?')) { return; }
				api('DELETE', 'files/' + file.id).then(function () { dirty = true; dlg.close(); })
					.catch(function (err) { toast(err.message, true); });
			});
		}
	}());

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

	// Shared with page scripts (review.js).
	window.BLKRM_UI = { api: api, toast: toast, Upload: Upload };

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

	/* ---------- Project detail: Download PDF picker ---------- */
	(function () {
		var pick = document.querySelector('[data-blkrm-pdfpick]');
		if (!pick) { return; }
		function choose(part) {
			var r = pick.querySelector('input[name="part"][value="' + part + '"]');
			if (r) { r.checked = true; }
		}
		pick.addEventListener('toggle', function () {
			if (!pick.open) { return; }
			// From the Timeline tab, start on Timeline.
			var tab = document.querySelector('[role="tab"][aria-selected="true"]');
			if (tab && tab.id === 'tab-timeline' && !pick.hasAttribute('data-picked')) { choose('timeline'); }
		});
		pick.addEventListener('change', function () { pick.setAttribute('data-picked', ''); });
		pick.querySelector('form').addEventListener('submit', function () {
			// The browser downloads the file and stays on the page: just close the menu.
			setTimeout(function () { pick.open = false; }, 0);
		});
		document.addEventListener('click', function (e) {
			var link = e.target.closest('[data-blkrm-pdf-part]');
			if (link) {
				e.preventDefault();
				choose(link.getAttribute('data-blkrm-pdf-part'));
				pick.setAttribute('data-picked', '');
				pick.open = true;
				pick.scrollIntoView({ behavior: 'smooth', block: 'center' });
				var first = pick.querySelector('input:checked');
				if (first) { first.focus({ preventScroll: true }); }
				return;
			}
			if (pick.open && !pick.contains(e.target)) { pick.open = false; }
		});
		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' && pick.open) { pick.open = false; pick.querySelector('summary').focus(); }
		});
	}());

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
			if (decision === 'changes_requested' && !note && !form.hasAttribute('data-note-optional')) { toast(t.needNote || 'Tell us what to change.', true); return; }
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

	/* ---------- Requests: the 3-step form (clients) ---------- */
	function initRequestForm(form) {
		var step = 1;
		var id = Number(form.getAttribute('data-id')) || 0;
		var saving = null;
		var dirty = false;
		var timer;
		var errBox = form.querySelector('[data-blkrm-form-error]');
		var savedHint = form.querySelector('[data-blkrm-saved]');
		var nextBtn = form.querySelector('button[type="submit"]');
		var backBtn = form.querySelector('[data-blkrm-step-back]');
		var uploader = form.querySelector('[data-blkrm-uploader]');
		var tabs = $all('[data-step-tab]');
		var required = { 1: ['title', 'types', 'overview'], 2: ['goal', 'deliverables'], 3: ['target_date'] };

		function rows(name, keys) {
			return $all('[data-blkrm-rows="' + name + '"] [data-row]', form).map(function (row) {
				var o = {};
				keys.forEach(function (k) { o[k] = row.querySelector('[name="' + k + '"]').value; });
				return o;
			});
		}
		function collect() {
			var el = form.elements;
			return {
				title: el.title.value,
				types: $all('[name="types"]:checked', form).map(function (c) { return c.value; }),
				overview: el.overview.value,
				goal: el.goal.value,
				audience: el.audience.value,
				deliverables: rows('deliverables', ['item', 'size', 'material', 'qty']),
				target_date: el.target_date.value,
				key_dates: rows('key_dates', ['label', 'date']),
				budget: el.budget.value,
				direction: el.direction.value
			};
		}
		function save() {
			clearTimeout(timer);
			if (saving) { return saving.then(function () { return dirty ? save() : id; }); }
			dirty = false;
			if (savedHint) { savedHint.textContent = t.saving || 'Saving…'; }
			var data = collect();
			saving = api('POST', id ? 'requests/' + id : 'requests', data).then(function (res) {
				id = res.id;
				form.setAttribute('data-id', id);
				if (uploader) { uploader.setAttribute('data-request-id', id); }
				if (savedHint) { savedHint.textContent = t.draftSaved || 'Draft saved.'; }
				saving = null;
				return id;
			}, function (err) {
				saving = null;
				if (savedHint) { savedHint.textContent = t.saveFailed || 'Could not save.'; }
				throw err;
			});
			return saving;
		}
		function later() {
			dirty = true;
			clearTimeout(timer);
			timer = setTimeout(function () { save().catch(function () {}); }, 1200);
		}
		function label(name) {
			var input = form.querySelector('[name="' + name + '"]') || form.querySelector('[data-blkrm-rows="' + name + '"]');
			var box = input && input.closest('.field');
			var l = box && box.querySelector('label, legend');
			return l ? l.firstChild.textContent.replace('*', '').trim() : name;
		}
		function missing(n) {
			var data = collect();
			return required[n].filter(function (k) {
				if (k === 'types') { return !data.types.length; }
				if (k === 'deliverables') { return !data.deliverables.some(function (d) { return d.item.trim(); }); }
				return !String(data[k]).trim();
			});
		}
		function showError(keys) {
			errBox.textContent = fmt(t.stillNeeded || 'Still needed: %s.', keys.map(label).join(', '));
			errBox.hidden = false;
		}
		function go(n) {
			step = n;
			errBox.hidden = true;
			$all('[data-step-panel]', form).forEach(function (p) { p.hidden = Number(p.getAttribute('data-step-panel')) !== n; });
			tabs.forEach(function (tab) {
				var k = Number(tab.getAttribute('data-step-tab'));
				tab.classList.toggle('is-past', k < n);
				tab.classList.toggle('is-current', k === n);
				var b = tab.querySelector('button');
				if (k === n) { b.setAttribute('aria-current', 'step'); } else { b.removeAttribute('aria-current'); }
			});
			backBtn.hidden = n === 1;
			nextBtn.firstChild.textContent = (n === 3 ? nextBtn.getAttribute('data-label-send') : nextBtn.getAttribute('data-label-next')) + ' ';
			var first = form.querySelector('[data-step-panel="' + n + '"] input, [data-step-panel="' + n + '"] textarea');
			if (first && document.activeElement !== document.body) { first.focus({ preventScroll: true }); }
			form.scrollIntoView({ behavior: 'smooth', block: 'start' });
		}

		tabs.forEach(function (tab) {
			tab.querySelector('button').addEventListener('click', function () { go(Number(tab.getAttribute('data-step-tab'))); if (dirty) { save().catch(function () {}); } });
		});
		backBtn.addEventListener('click', function () { go(step - 1); });
		form.addEventListener('input', function () { errBox.hidden = true; later(); });
		form.addEventListener('change', function (e) {
			var box = e.target.closest('[data-blkrm-type]');
			if (box && box.checked) {
				// "Not sure yet" only stands on its own.
				$all('[data-blkrm-type]', form).forEach(function (c) {
					if (c !== box && (box.value === 'unsure' || c.value === 'unsure')) { c.checked = false; }
				});
			}
			later();
		});
		form.addEventListener('click', function (e) {
			var add = e.target.closest('[data-blkrm-row-add]');
			if (add) {
				var list = add.parentNode.querySelector('.rows');
				var src = list.querySelector('[data-row]:last-of-type');
				var row = src.cloneNode(true);
				$all('input', row).forEach(function (i) { i.value = ''; });
				list.appendChild(row);
				row.querySelector('input').focus();
				return;
			}
			var rm = e.target.closest('[data-blkrm-row-remove]');
			if (rm) {
				var r = rm.closest('[data-row]');
				if (r.parentNode.querySelectorAll('[data-row]').length > 1) { r.remove(); } else { $all('input', r).forEach(function (i) { i.value = ''; }); }
				later();
				return;
			}
			var fileRm = e.target.closest('[data-blkrm-request-file-remove]');
			if (fileRm && window.confirm(t.removeFile || 'Remove this file?')) {
				fileRm.disabled = true;
				api('DELETE', 'requests/' + id + '/files/' + fileRm.getAttribute('data-blkrm-request-file-remove'))
					.then(function () { fileRm.closest('li').remove(); })
					.catch(function (err) { fileRm.disabled = false; toast(err.message, true); });
			}
		});
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var gaps = missing(step);
			if (gaps.length) { showError(gaps); return; }
			if (step < 3) {
				go(step + 1);
				save().catch(function () {});
				return;
			}
			if (uploader && uploader.querySelector('.upload__status:not(.is-done):not(.is-error)')) {
				toast(t.waitUploads || 'Wait for the uploads to finish.', true);
				return;
			}
			busy(form, true);
			save().then(function () {
				return api('POST', 'requests/' + id + '/submit', {});
			}).then(function () {
				window.location.assign(window.location.pathname + '?sent=' + id);
			}).catch(function (err) {
				busy(form, false);
				var keys = err.data && err.data.data && err.data.data.missing;
				if (keys && keys.length) {
					for (var n = 1; n <= 3; n++) {
						if (required[n].some(function (k) { return keys.indexOf(k) !== -1; })) { go(n); break; }
					}
					showError(keys);
					return;
				}
				toast(err.message, true);
			});
		});
		if (uploader) { uploader.blkrmTarget = save; }
		window.addEventListener('beforeunload', function () { if (dirty) { save().catch(function () {}); } });
	}

	document.addEventListener('click', function (e) {
		var discard = e.target.closest('[data-blkrm-request-discard]');
		if (discard) {
			if (!window.confirm(t.delDraft || 'Discard this draft?')) { return; }
			discard.disabled = true;
			api('DELETE', 'requests/' + discard.getAttribute('data-blkrm-request-discard'))
				.then(function () { window.location.assign(window.location.pathname + '?new=1'); })
				.catch(function (err) { discard.disabled = false; toast(err.message, true); });
			return;
		}
		// Staff: open one of the compose boxes under a request.
		var open = e.target.closest('[data-blkrm-compose]');
		if (open) {
			var li = open.closest('[data-request]');
			li.querySelector('[data-blkrm-rq-acts]').hidden = true;
			var box = li.querySelector('form[data-mode="' + open.getAttribute('data-blkrm-compose') + '"]');
			box.hidden = false;
			box.querySelector('textarea[name="message"]').focus();
			return;
		}
		var cancel = e.target.closest('[data-blkrm-compose-cancel]');
		if (cancel) {
			var item = cancel.closest('[data-request]');
			$all('form[data-mode]', item).forEach(function (f) { f.hidden = true; });
			item.querySelector('[data-blkrm-rq-acts]').hidden = false;
		}
	});

	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (!form.matches('[data-blkrm-decide-request]')) { return; }
		e.preventDefault();
		var msg = form.elements.message;
		var hint = form.querySelector('[data-hint]');
		if (msg.hasAttribute('data-required') && !msg.value.trim()) {
			hint.textContent = t.needMsg || 'Add a message first.';
			hint.classList.add('is-error');
			msg.focus();
			return;
		}
		var mode = form.getAttribute('data-mode');
		var rid = form.getAttribute('data-blkrm-decide-request');
		var body = { action: mode, message: msg.value };
		if (mode === 'accept') {
			body.name = form.elements.name.value;
			var types = $all('[name="types"]:checked', form).map(function (c) { return c.value; });
			if (types.length) { body.types = types; }
			body.due_date = form.elements.due_date.value;
			body.scope = form.elements.scope.value;
		}
		busy(form, true);
		api('POST', 'requests/' + rid + '/decide', body)
			.then(function () { window.location.assign(window.location.pathname + '?open=' + rid); })
			.catch(function (err) { busy(form, false); toast(err.message, true); });
	});

	/* ---------- Resources ---------- */
	document.addEventListener('click', function (e) {
		var chip = e.target.closest('[data-blkrm-res-filter]');
		if (chip) {
			var kind = chip.getAttribute('data-blkrm-res-filter');
			$all('[data-blkrm-res-filter]').forEach(function (c) { c.setAttribute('aria-pressed', c === chip ? 'true' : 'false'); });
			$all('[data-blkrm-shelf]').forEach(function (shelf) {
				var shown = 0;
				$all('[data-kind]', shelf).forEach(function (card) {
					var on = kind === 'all' || card.getAttribute('data-kind') === kind;
					card.hidden = !on;
					if (on) { shown++; }
				});
				var empty = shelf.querySelector('[data-blkrm-shelf-empty]');
				if (empty && shelf.querySelector('[data-kind]')) { empty.hidden = shown > 0; }
			});
			return;
		}
		var toggle = e.target.closest('[data-blkrm-toggle]');
		if (toggle) {
			var target = document.querySelector(toggle.getAttribute('data-blkrm-toggle'));
			target.hidden = !target.hidden;
			toggle.setAttribute('aria-expanded', target.hidden ? 'false' : 'true');
			if (!target.hidden) { var f = target.querySelector('input, select, textarea'); if (f) { f.focus(); } }
			return;
		}
		var del = e.target.closest('[data-blkrm-resource-delete]');
		if (del) {
			if (!window.confirm(t.delRes || 'Delete this resource?')) { return; }
			del.disabled = true;
			api('DELETE', 'resources/' + del.getAttribute('data-blkrm-resource-delete'))
				.then(reload).catch(function (err) { del.disabled = false; toast(err.message, true); });
		}
	});

	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (!form.matches('[data-blkrm-resource-form]')) { return; }
		e.preventDefault();
		var rid = Number(form.getAttribute('data-blkrm-resource-form'));
		var el = form.elements;
		busy(form, true);
		api('POST', rid ? 'resources/' + rid : 'resources', {
			title: el.title.value,
			kind: el.kind.value,
			description: el.description.value,
			format: el.format.value,
			url: el.url.value,
			meta: el.meta.value,
			org_id: Number(el.org_id.value),
			published: el.published.checked
		}).then(reload).catch(function (err) { busy(form, false); toast(err.message, true); });
	});

	/* ---------- New / edit project (staff) ---------- */
	document.addEventListener('submit', function (e) {
		var form = e.target.closest('[data-blkrm-project-form]');
		if (!form) { return; }
		e.preventDefault();
		var el = form.elements;
		var err = form.querySelector('[data-blkrm-form-error]');
		var show = function (msg, field) {
			err.textContent = msg;
			err.hidden = false;
			if (field) { field.focus(); }
		};
		err.hidden = true;
		if (!el.name.value.trim()) { show(t.needProjectName || 'Give the project a name.', el.name); return; }
		if (!el.org_id.value) { show(t.needClient || 'Choose a client.', el.org_id); return; }
		if (el.start_date.value && el.due_date.value && el.due_date.value < el.start_date.value) { show(t.dueBeforeStart || 'The due date is before the start date.', el.due_date); return; }
		var types = Array.prototype.filter.call(form.querySelectorAll('input[name="types"]'), function (c) { return c.checked; })
			.map(function (c) { return c.value; });
		var id = Number(form.getAttribute('data-id'));
		busy(form, true);
		api('POST', id ? 'projects/' + id : 'projects', {
			name: el.name.value.trim(),
			org_id: Number(el.org_id.value),
			types: types,
			stage: el.stage.value,
			lead_user_id: Number(el.lead_user_id.value),
			start_date: el.start_date.value,
			due_date: el.due_date.value,
			scope: el.scope.value,
			description: el.description.value
		}).then(function (res) {
			window.location.href = res.url;
		}).catch(function (e2) { busy(form, false); show(e2.message); });
	});


	/* ---------- Bell (notifications) ---------- */
	function initBell(root) {
		var btn = root.querySelector('[data-blkrm-bell-btn]');
		var panel = root.querySelector('.bell__panel');
		var list = root.querySelector('[data-blkrm-bell-list]');
		var n = root.querySelector('[data-blkrm-bell-n]');
		var allBtn = root.querySelector('[data-blkrm-bell-all]');

		function count(c) {
			n.hidden = !c;
			n.firstChild.nodeValue = String(Math.min(99, c));
		}

		function row(item) {
			var li = document.createElement('li');
			li.className = 'bell__item' + (item.read ? '' : ' is-unread');
			var a = document.createElement('a');
			a.className = 'bell__link';
			a.href = item.url || '#';
			a.setAttribute('data-id', item.id);
			var text = document.createElement('span');
			text.className = 'bell__text';
			var who = document.createElement('strong');
			who.textContent = item.actor || '';
			text.appendChild(who);
			text.appendChild(document.createTextNode(' ' + item.text));
			a.appendChild(text);
			var meta = document.createElement('span');
			meta.className = 'bell__meta';
			meta.textContent = [item.project, item.ago].filter(Boolean).join(' · ');
			a.appendChild(meta);
			li.appendChild(a);
			return li;
		}

		function load() {
			return api('GET', 'notifications').then(function (data) {
				list.textContent = '';
				if (!data.items.length) {
					var li = document.createElement('li');
					li.className = 'bell__empty muted small';
					li.textContent = t.noNotes || 'You’re all caught up.';
					list.appendChild(li);
				}
				data.items.forEach(function (it) { list.appendChild(row(it)); });
				count(data.unread);
				allBtn.hidden = !data.unread;
			}).catch(function () {});
		}

		function open(on) {
			panel.hidden = !on;
			btn.setAttribute('aria-expanded', on ? 'true' : 'false');
			if (on) {
				panel.style.setProperty('--bell-top', Math.round(btn.getBoundingClientRect().bottom + 8) + 'px');
				load();
			}
		}

		btn.addEventListener('click', function () { open(panel.hidden); });
		document.addEventListener('click', function (e) {
			if (!panel.hidden && !root.contains(e.target)) { open(false); }
		});
		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' && !panel.hidden) { open(false); btn.focus(); }
		});
		allBtn.addEventListener('click', function () {
			api('POST', 'notifications/read').then(function () {
				$all('.bell__item.is-unread', list).forEach(function (li) { li.classList.remove('is-unread'); });
				count(0);
				allBtn.hidden = true;
			}).catch(function (err) { toast(err.message, true); });
		});
		list.addEventListener('click', function (e) {
			var a = e.target.closest('.bell__link');
			if (!a) { return; }
			var li = a.parentNode;
			if (!li.classList.contains('is-unread')) { return; }
			e.preventDefault();
			var go = function () {
				var here = window.location.href.split('#')[0];
				var there = a.href.split('#')[0];
				window.location.href = a.href;
				if (here === there) { window.location.reload(); } // Same page, new tab: reload so it opens.
			};
			api('POST', 'notifications/' + a.getAttribute('data-id') + '/read').then(go, go);
		});

		function refresh() {
			if (document.visibilityState === 'hidden' || !panel.hidden) { return; }
			api('GET', 'notifications').then(function (data) { count(data.unread); }).catch(function () {});
		}
		// Keep the count fresh while the page is open.
		setInterval(refresh, 60000);
		document.addEventListener('blkrm:notes-changed', refresh);
	}

	/* ---------- Settings: email choices ---------- */
	function initEmailPrefs(form) {
		var status = document.querySelector('[data-blkrm-prefs-status]');
		form.addEventListener('change', function () {
			var body = {};
			$all('input[type="checkbox"]', form).forEach(function (c) { body[c.name] = c.checked; });
			if (status) { status.textContent = t.saving || 'Saving…'; }
			api('POST', 'me/notifications', body).then(function () {
				if (status) { status.textContent = t.prefsSaved || 'Saved'; }
			}).catch(function (err) {
				if (status) { status.textContent = ''; }
				toast(err.message, true);
			});
		});
	}

	document.addEventListener('DOMContentLoaded', function () {
		Array.prototype.forEach.call(document.querySelectorAll('[data-blkrm-uploader]'), initUploader);
		$all('[data-blkrm-board]').forEach(initBoard);
		$all('[data-blkrm-tabs]').forEach(initTabs);
		$all('[data-blkrm-cal]').forEach(initCalendar);
		$all('[data-blkrm-todo-add]').forEach(syncAddForm);
		$all('[data-blkrm-request-form]').forEach(initRequestForm);
		$all('[data-blkrm-bell]').forEach(initBell);
		$all('[data-blkrm-email-prefs]').forEach(initEmailPrefs);
	});
})();
