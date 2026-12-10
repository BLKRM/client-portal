/**
 * BLKRM Portal: project Messages tab.
 *
 * - Loads the newest messages when the tab opens (and marks them read),
 *   "Load earlier messages" pages back, and it refreshes every 30 seconds
 *   while the tab is visible.
 * - Composer: Enter sends, Shift+Enter adds a line, "@" suggests people on
 *   the project, attachments upload with the normal resumable uploader into
 *   the project's "Messages" folder and are linked when the message is sent.
 * - Delete your own messages (BLKRM can delete any).
 */
(function () {
	'use strict';

	var root = document.querySelector('[data-blkrm-messages]');
	if (!root || !window.BLKRM_UI) { return; }

	var ui = window.BLKRM_UI;
	var cfg = window.BLKRM_PORTAL || {};
	var t = cfg.i18n || {};
	var pid = root.getAttribute('data-blkrm-messages');
	var scroller = root.querySelector('[data-blkrm-chat-scroll]');
	var list = root.querySelector('[data-blkrm-chat-list]');
	var empty = root.querySelector('[data-blkrm-chat-empty]');
	var moreBtn = root.querySelector('[data-blkrm-chat-more]');
	var form = root.querySelector('[data-blkrm-chat-form]');
	var body = root.querySelector('[data-blkrm-chat-body]');
	var menu = root.querySelector('[data-blkrm-chat-mention]');
	var fileInput = root.querySelector('[data-blkrm-chat-input]');
	var fileList = root.querySelector('[data-blkrm-chat-files]');
	var sendBtn = root.querySelector('[data-blkrm-chat-send]');
	var panel = document.getElementById('panel-messages');
	var badge = document.querySelector('[data-blkrm-msg-badge]');

	var messages = [];   // oldest first
	var people = [];
	var meName = '';
	var mentions = {};   // id → name, picked from the menu
	var uploads = [];    // Upload objects for this draft
	var loaded = false;
	var busy = false;
	var timer = null;

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (text !== undefined && text !== null) { e.textContent = text; }
		return e;
	}

	function initials(name) {
		return String(name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(function (w) { return w.charAt(0).toUpperCase(); }).join('');
	}

	// Body text with @Name for mentioned people highlighted; plain text only.
	function renderBody(m, target) {
		var names = [];
		(m.mentions || []).forEach(function (id) {
			var p = people.filter(function (x) { return x.id === id; })[0];
			if (p) { names.push('@' + p.name); }
			if (id === Number(root.getAttribute('data-me'))) { names.push('@' + meName); }
		});
		names = names.filter(function (n) { return n.length > 1; }).sort(function (a, b) { return b.length - a.length; });
		var text = m.body || '';
		if (!names.length) { target.textContent = text; return; }
		var esc = names.map(function (n) { return n.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); });
		var re = new RegExp('(' + esc.join('|') + ')', 'g');
		text.split(re).forEach(function (part) {
			if (names.indexOf(part) !== -1) {
				target.appendChild(el('span', 'chat__at', part));
			} else if (part) {
				target.appendChild(document.createTextNode(part));
			}
		});
	}

	function dayKey(iso) {
		var d = new Date(iso);
		return d.getFullYear() + '-' + d.getMonth() + '-' + d.getDate();
	}

	function dayLabel(iso) {
		var d = new Date(iso);
		if (dayKey(iso) === dayKey(new Date().toISOString())) { return t.today || 'Today'; }
		return d.toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric' });
	}

	function item(m, prev, firstUnread) {
		var li = el('li', 'chat__msg' + (m.mine ? ' is-mine' : '') + (m.staff ? ' is-staff' : '') + (m.deleted ? ' is-deleted' : ''));
		li.id = 'msg-' + m.id;
		var frag = document.createDocumentFragment();
		if (!prev || dayKey(prev.created_at) !== dayKey(m.created_at)) {
			var day = el('li', 'chat__day');
			day.appendChild(el('span', '', dayLabel(m.created_at)));
			frag.appendChild(day);
		}
		if (firstUnread) {
			var line = el('li', 'chat__new');
			line.appendChild(el('span', '', t.newMsgs || 'New messages'));
			frag.appendChild(line);
		}
		var grouped = prev && !prev.deleted && !m.deleted && prev.author_id === m.author_id && dayKey(prev.created_at) === dayKey(m.created_at) &&
			(new Date(m.created_at) - new Date(prev.created_at)) < 5 * 60 * 1000 && !firstUnread;
		if (grouped) { li.classList.add('is-grouped'); }

		var av = el('span', 'avatar avatar--sm chat__av' + (m.staff ? ' is-staff' : ''), initials(m.author));
		av.setAttribute('aria-hidden', 'true');
		li.appendChild(av);
		var main = el('div', 'chat__main');
		var head = el('div', 'chat__head');
		head.appendChild(el('span', 'chat__who', m.deleted ? '' : (m.mine ? (t.you || 'You') : m.author)));
		if (m.staff && !m.mine) { head.appendChild(el('span', 'chip chip--xs', t.blkrm || 'BLKRM')); }
		var time = el('time', 'chat__time muted small', m.when);
		time.setAttribute('datetime', m.created_at);
		head.appendChild(time);
		if (m.can_delete) {
			var del = el('button', 'link small chat__del', t.delete || 'Delete');
			del.type = 'button';
			del.setAttribute('data-del', m.id);
			head.appendChild(del);
		}
		main.appendChild(head);
		if (m.deleted) {
			main.appendChild(el('p', 'chat__body muted', t.msgDeleted || 'Message deleted'));
		} else {
			if (m.body) {
				var p = el('p', 'chat__body');
				renderBody(m, p);
				main.appendChild(p);
			}
			if (m.files && m.files.length) {
				var files = el('ul', 'chat__att');
				m.files.forEach(function (f) {
					var fl = el('li');
					var b = el('button', 'chat__file');
					b.type = 'button';
					b.setAttribute('data-blkrm-download', f.id);
					b.appendChild(el('span', 'chat__fname', f.name));
					b.appendChild(el('span', 'muted small', f.size));
					fl.appendChild(b);
					files.appendChild(fl);
				});
				main.appendChild(files);
			}
		}
		li.appendChild(main);
		frag.appendChild(li);
		return frag;
	}

	function render(keepScroll) {
		var lastRead = loaded ? 0 : Number(root.getAttribute('data-last-read') || 0);
		var fromBottom = scroller.scrollHeight - scroller.scrollTop;
		var atBottom = fromBottom - scroller.clientHeight < 60;
		list.textContent = '';
		var firstUnreadShown = false;
		messages.forEach(function (m, i) {
			var unread = lastRead && !m.mine && m.id > lastRead && !firstUnreadShown;
			if (unread) { firstUnreadShown = true; }
			list.appendChild(item(m, messages[i - 1], unread));
		});
		empty.hidden = messages.length > 0;
		if (keepScroll === 'older') {
			scroller.scrollTop = scroller.scrollHeight - fromBottom;
		} else if (keepScroll !== 'stay' || atBottom) {
			scroller.scrollTop = scroller.scrollHeight;
		}
	}

	function merge(data) {
		people = data.people || people;
		meName = data.me || meName;
		var byId = {};
		messages.forEach(function (m) { byId[m.id] = m; });
		(data.messages || []).forEach(function (m) { byId[m.id] = m; });
		messages = Object.keys(byId).map(function (k) { return byId[k]; }).sort(function (a, b) { return a.id - b.id; });
	}

	function load(mode) {
		if (busy) { return Promise.resolve(); }
		busy = true;
		var before = mode === 'older' && messages.length ? messages[0].id : 0;
		return ui.api('GET', 'projects/' + pid + '/messages' + (before ? '?before_id=' + before : '')).then(function (data) {
			if (!loaded) {
				root.setAttribute('data-last-read', data.last_read || 0);
				document.dispatchEvent(new CustomEvent('blkrm:notes-changed'));
			}
			merge(data);
			if (mode === 'older' || !loaded) { moreBtn.hidden = !data.more; }
			render(mode === 'older' ? 'older' : (loaded ? 'stay' : 'bottom'));
			loaded = true;
			if (badge) { badge.remove(); badge = null; }
		}).catch(function (err) {
			if (!loaded) { ui.toast(err.message, true); }
		}).then(function () { busy = false; });
	}

	function visible() { return panel && !panel.hidden && document.visibilityState !== 'hidden'; }

	function poll() {
		clearTimeout(timer);
		timer = setTimeout(function () {
			(visible() ? load('poll') : Promise.resolve()).then(poll);
		}, 30000);
	}

	function start() {
		if (!loaded) { load('first').then(poll); }
	}

	// Open on first view of the tab (directly, via #messages, or a click).
	// (After portal.js has set up the tabs, so a hidden tab stays unread.)
	document.addEventListener('DOMContentLoaded', function () {
		if (visible()) { start(); }
		if (panel && window.MutationObserver) {
			new MutationObserver(function () { if (visible()) { start(); } }).observe(panel, { attributes: true, attributeFilter: ['hidden'] });
		}
	});

	moreBtn.addEventListener('click', function () { load('older'); });

	list.addEventListener('click', function (e) {
		var del = e.target.closest('[data-del]');
		if (!del) { return; }
		if (!window.confirm(t.delMsg || 'Delete this message?')) { return; }
		ui.api('DELETE', 'messages/' + del.getAttribute('data-del')).then(function () {
			messages.forEach(function (m) {
				if (String(m.id) === del.getAttribute('data-del')) {
					m.deleted = true; m.body = ''; m.files = []; m.can_delete = false;
				}
			});
			render('stay');
		}).catch(function (err) { ui.toast(err.message, true); });
	});

	if (!form) { return; } // Preview: read-only.

	/* ---------- @mentions ---------- */
	var active = -1;
	var matches = [];

	function mentionQuery() {
		var pos = body.selectionStart;
		var before = body.value.slice(0, pos);
		var m = before.match(/(^|\s)@([^\s@]{0,30}(?: [^\s@]{0,30})?)$/);
		return m ? { start: pos - m[2].length - 1, text: m[2].toLowerCase() } : null;
	}

	function closeMenu() { menu.hidden = true; menu.textContent = ''; active = -1; matches = []; body.removeAttribute('aria-activedescendant'); }

	function openMenu() {
		var q = mentionQuery();
		if (!q) { closeMenu(); return; }
		matches = people.filter(function (p) {
			var n = p.name.toLowerCase();
			return !q.text || n.indexOf(q.text) === 0 || n.split(/\s+/).some(function (w) { return w.indexOf(q.text) === 0; });
		}).slice(0, 6);
		if (!matches.length) { closeMenu(); return; }
		menu.textContent = '';
		matches.forEach(function (p, i) {
			var li = el('li', 'chat__opt' + (i === 0 ? ' is-active' : ''));
			li.id = 'mention-' + p.id;
			li.setAttribute('role', 'option');
			li.setAttribute('data-i', i);
			li.appendChild(el('span', 'avatar avatar--xs', initials(p.name)));
			li.appendChild(el('span', '', p.name));
			if (p.staff) { li.appendChild(el('span', 'chip chip--xs', t.blkrm || 'BLKRM')); }
			menu.appendChild(li);
		});
		active = 0;
		body.setAttribute('aria-activedescendant', 'mention-' + matches[0].id);
		menu.hidden = false;
	}

	function pick(i) {
		var p = matches[i];
		var q = mentionQuery();
		if (!p || !q) { return; }
		var after = body.value.slice(body.selectionStart);
		body.value = body.value.slice(0, q.start) + '@' + p.name + ' ' + after;
		var caret = q.start + p.name.length + 2;
		body.setSelectionRange(caret, caret);
		mentions[p.id] = p.name;
		closeMenu();
		body.focus();
	}

	function highlight(i) {
		active = (i + matches.length) % matches.length;
		Array.prototype.forEach.call(menu.children, function (li, j) { li.classList.toggle('is-active', j === active); });
		body.setAttribute('aria-activedescendant', 'mention-' + matches[active].id);
	}

	body.setAttribute('aria-autocomplete', 'list');
	body.addEventListener('input', openMenu);
	body.addEventListener('blur', function () { setTimeout(closeMenu, 150); });
	menu.addEventListener('mousedown', function (e) {
		var li = e.target.closest('[data-i]');
		if (li) { e.preventDefault(); pick(Number(li.getAttribute('data-i'))); }
	});
	body.addEventListener('keydown', function (e) {
		if (!menu.hidden) {
			if (e.key === 'ArrowDown') { e.preventDefault(); highlight(active + 1); return; }
			if (e.key === 'ArrowUp') { e.preventDefault(); highlight(active - 1); return; }
			if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); pick(active); return; }
			if (e.key === 'Escape') { e.preventDefault(); closeMenu(); return; }
		}
		if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
			e.preventDefault();
			form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', { cancelable: true }));
		}
	});

	/* ---------- Attachments ---------- */
	fileInput.addEventListener('change', function () {
		Array.prototype.forEach.call(fileInput.files, function (file) {
			var up = new ui.Upload(file, { key: 'project_id', id: pid }, fileList, form, { folder: 'Messages' });
			uploads.push(up);
			up.el.querySelector('.upload__name').textContent = file.name;
			up.start();
			var rm = el('button', 'link small chat__rm', t.remove || 'Remove');
			rm.type = 'button';
			rm.hidden = true;
			up.el.querySelector('.upload__row').appendChild(rm);
			rm.addEventListener('click', function () {
				uploads = uploads.filter(function (u) { return u !== up; });
				up.el.remove();
			});
			up.rmBtn = rm;
		});
		fileInput.value = '';
	});

	document.addEventListener('blkrm:uploaded', function (e) {
		if (!e.detail || e.detail.root !== form || !e.detail.upload) { return; }
		if (e.detail.upload.rmBtn) { e.detail.upload.rmBtn.hidden = false; }
	});

	/* ---------- Send ---------- */
	form.addEventListener('submit', function (e) {
		e.preventDefault();
		var live = uploads.filter(function (u) { return !u.cancelled && !u.failed && u.el.isConnected; });
		if (live.some(function (u) { return !u.result; })) {
			ui.toast(t.waitUploads || 'Wait for the uploads to finish, then send.', true);
			return;
		}
		var text = body.value.trim();
		var fileIds = live.map(function (u) { return u.result.file_id; }).filter(Boolean);
		if (!text && !fileIds.length) {
			ui.toast(t.needMessage || 'Write a message or attach a file.', true);
			body.focus();
			return;
		}
		var ids = Object.keys(mentions).map(Number).filter(function (id) { return text.indexOf('@' + mentions[id]) !== -1; });
		sendBtn.disabled = true;
		ui.api('POST', 'projects/' + pid + '/messages', { body: text, mentions: ids, file_ids: fileIds }).then(function (data) {
			body.value = '';
			mentions = {};
			uploads = [];
			fileList.textContent = '';
			merge(data);
			moreBtn.hidden = moreBtn.hidden && !data.more;
			render('bottom');
			body.focus();
		}).catch(function (err) {
			ui.toast(err.message, true);
		}).then(function () { sendBtn.disabled = false; });
	});
}());
