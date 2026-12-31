/* Concession Inventory page: Stock, Count, Received, Reorder, History.
 * Plain ES5-style JS, no build step. Reads window.CINV = { api, nonce, items }.
 * Items are added and edited in wp-admin (admin-items.php), not here.
 * Numbers typed on Count and Received are kept in localStorage until saved, so
 * a locked phone or a reload doesn't lose them. */
(function () {
	'use strict';
	var C = window.CINV;
	var app = document.getElementById('app');
	var sheetEl = document.getElementById('sheet');
	var TABS = [['stock', 'Stock'], ['count', 'Count'], ['receive', 'Received'], ['reorder', 'Reorder'], ['history', 'History']];
	// Bottom menu icons: 24x24 line drawings.
	var ICONS = {
		stock: '<path d="M12 3l8 4.5v9L12 21l-8-4.5v-9z"/><path d="M4 7.5l8 4.5 8-4.5M12 12v9"/>',
		count: '<path d="M9 4H6.5A1.5 1.5 0 0 0 5 5.5v14A1.5 1.5 0 0 0 6.5 21h11a1.5 1.5 0 0 0 1.5-1.5v-14A1.5 1.5 0 0 0 17.5 4H15"/><rect x="9" y="2.5" width="6" height="3.5" rx="1"/><path d="M8.5 13.5l2.5 2.5 4.5-5"/>',
		receive: '<path d="M2 6h12v11H2zM14 10h4l4 4v3h-8z"/><circle cx="6.5" cy="18" r="2"/><circle cx="17.5" cy="18" r="2"/>',
		reorder: '<path d="M2.5 4H5l2.5 11.5h10.5L20.5 8H6"/><circle cx="9" cy="19.5" r="1.5"/><circle cx="17" cy="19.5" r="1.5"/>',
		history: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.5 2"/>'
	};
	var S = null;          // Last state from the server.
	var tab = 'stock';
	var query = '';
	var hist = null;
	var busy = false;
	var opener = null;

	/* ---------- helpers ---------- */
	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function round(n) { return Math.round(n * 100) / 100; }
	function plural(n, word) {
		if (n === 1 || !word || /[^s]s$/i.test(word)) return word || ''; // "bags" is already plural.
		return word + (/(s|x|ch|sh)$/i.test(word) ? 'es' : 's');
	}
	function unitOf(i) { return /^each$/i.test(i.unit) ? '' : i.unit; }
	// 116, or "3 bags".
	function total(q, i) { q = round(q); return (q + ' ' + plural(q, unitOf(i))).trim(); }
	// "2 cases + 20", or '' when it isn't a full case.
	function cases(q, i) {
		q = round(q);
		if (!(i.case_size > 1) || q < i.case_size) return '';
		var c = Math.floor(q / i.case_size), r = round(q - c * i.case_size);
		return c + ' ' + plural(c, 'case') + (r > 0 ? ' + ' + r : '');
	}
	// "116 (2 cases + 20)". Same rules as cinv_fmt() in mail.php.
	function fmt(q, i) { var c = cases(q, i); return total(q, i) + (c ? ' (' + c + ')' : ''); }
	// Right-hand column: total large, cases small and grey below.
	function amount(q, i, before, after) {
		var c = cases(q, i);
		return (before || '') + esc(total(q, i)) + (after || '') + (c ? '<br><span class="meta">' + esc(c) + '</span>' : '');
	}
	function when(iso, time) {
		if (!iso) return '';
		var d = new Date(iso), o = { month: 'short', day: 'numeric' };
		if (time) { o.weekday = 'short'; o.hour = 'numeric'; o.minute = '2-digit'; }
		return d.toLocaleString('en-US', o);
	}
	// Tied to Square: the gap is giveaways and waste. Not tied: it is simply what got used.
	function gap(counted, expected, tied, i) {
		if (expected == null) return '<span class="meta">First count</span>';
		var g = round(counted - expected);
		if (g === 0) return '<span class="even">Matches</span>';
		if (g > 0) return '<span class="over">' + esc(total(g, i)) + ' over</span>';
		return tied ? '<span class="short">' + esc(total(-g, i)) + ' short</span>' : '<span>' + esc(total(-g, i)) + ' used</span>';
	}
	function toast(msg) {
		var t = document.getElementById('toast');
		t.textContent = msg;
		t.className = 'on';
		clearTimeout(toast.t);
		toast.t = setTimeout(function () { t.className = ''; }, 4500);
	}
	function api(method, path, body) {
		var url = C.api + path;
		if (C.api.indexOf('?') > -1) url = C.api + path.replace('?', '&'); // Sites without pretty links.
		return fetch(url, {
			method: method,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': C.nonce, 'Content-Type': 'application/json' },
			body: body ? JSON.stringify(body) : undefined
		}).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (d) {
				if (r.ok) return d;
				if (r.status === 401 || r.status === 403) throw new Error('You were signed out. Reload this page. What you typed is kept.');
				throw new Error(d.message || 'Something went wrong. Try again.');
			});
		}, function () { throw new Error('No connection. What you typed is kept, so try again in a moment.'); });
	}
	function run(promise, then) {
		if (busy) return;
		busy = true;
		lock(true);
		promise().then(function (d) { busy = false; lock(false); then(d); }, function (e) { busy = false; lock(false); toast(e.message); });
	}
	function lock(on) {
		Array.prototype.forEach.call(document.querySelectorAll('[data-busy]'), function (b) { b.disabled = on; });
		if (!on) updateSave();
	}
	function item(id) { return S.items.filter(function (i) { return i.id === id; })[0]; }

	/* ---------- typed numbers (drafts) ---------- */
	function draft(kind) {
		try { return JSON.parse(localStorage.getItem('cinv-' + kind)) || { v: {}, note: '' }; } catch (e) { return { v: {}, note: '' }; }
	}
	function keep(kind, d) { try { localStorage.setItem('cinv-' + kind, JSON.stringify(d)); } catch (e) { /* Private mode: typing still works. */ } drafts[kind] = d; }
	var drafts = { count: draft('count'), receive: draft('receive') };
	function newKey() { return Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12); }
	// Typed cases + singles -> single units, or null when both boxes are empty.
	function typed(kind, i) {
		var v = drafts[kind].v[i.id];
		if (!v || (!v.c && !v.s)) return null;
		var n = (i.case_size > 1 ? Number(v.c || 0) * i.case_size : 0) + Number(v.s || 0);
		return isFinite(n) && n >= 0 ? round(n) : null;
	}
	function entries(kind) {
		return S.items.map(function (i) { return { item_id: i.id, qty: typed(kind, i) }; })
			.filter(function (e) { return e.qty !== null && (kind === 'count' || e.qty > 0); });
	}

	/* ---------- screens ---------- */
	function sections(items, row) {
		var out = '', last = null;
		items.forEach(function (i) {
			if (i.category !== last) {
				out += (last === null ? '' : '</ul>') + '<h2>' + esc(i.category || 'Other') + '</h2><ul class="list">';
				last = i.category;
			}
			out += '<li data-name="' + esc(i.name.toLowerCase()) + '">' + row(i) + '</li>';
		});
		return out + (items.length ? '</ul>' : '');
	}
	function searchBox() { return '<input class="search" type="search" id="q" placeholder="Find an item" aria-label="Find an item" value="' + esc(query) + '">'; }

	// The line under an item's name.
	function perCase(i) { return i.case_size > 1 ? '<br><span class="meta">' + i.case_size + ' per case</span>' : ''; }
	// Over the count box: "Bags" when the item is counted by the bag.
	function unitLabel(i) {
		var u = plural(2, unitOf(i));
		return u ? u.charAt(0).toUpperCase() + u.slice(1) : i.case_size > 1 ? 'Singles' : 'How many';
	}

	function stockRow(i) {
		return '<div class="row"><span class="info"><span class="name">' + esc(i.name) + '</span>' + (i.low ? '<span class="tag">Low</span>' : '') +
			perCase(i) + (i.expected != null && i.expected < 0 ? '<br><span class="meta">Below zero: was a delivery missed?</span>' : '') + '</span><span class="amt">' + (i.expected == null ? '–' : amount(i.expected, i)) + '</span></div>';
	}
	function stock() {
		if (!S.items.length) return '<p class="empty">No items yet.</p>' + (C.items ? '<div class="tools"><a class="btn" href="' + esc(C.items) + '">Add items in WordPress</a></div>' : '');
		var h = '<div class="tools">' + searchBox() + '</div>';
		h += sections(S.items, stockRow);
		return h;
	}

	function entryRow(kind) {
		return function (i) {
			var v = drafts[kind].v[i.id] || {}, boxes = '';
			function box(part, label) {
				return '<label>' + esc(label) + '<input type="number" inputmode="decimal" min="0" step="any" data-kind="' + kind + '" data-id="' + i.id + '" data-part="' + part + '" value="' + esc(v[part]) + '" aria-label="' + esc(i.name + ', ' + label) + '"></label>';
			}
			boxes = (i.case_size > 1 ? box('c', 'Cases') : '') + box('s', unitLabel(i));
			return '<div class="row entry" id="e' + i.id + '"><span class="info"><span class="name">' + esc(i.name) + '</span>' + perCase(i) + '</span><span class="fields">' + boxes + '</span></div>';
		};
	}
	function entry(kind) {
		if (!S.items.length) return C.items ? '<p class="empty">Add items <a href="' + esc(C.items) + '">in WordPress</a> first.</p>' : '<p class="empty">No items yet.</p>';
		return '<p class="lead">' + (kind === 'count' ? 'Type what is there now. Leave an item empty to skip it.' : 'Type what came in and it is added to the stock. Enter deliveries before you count.') + '</p>' +
			'<div class="tools">' + searchBox() + '</div>' + sections(S.items, entryRow(kind)) +
			'<div class="save"><div class="wrap"><input id="note" data-kind="' + kind + '" maxlength="190" aria-label="Note" placeholder="' + (kind === 'count' ? 'Note, like the game' : 'Note, like the store') + '" value="' + esc(drafts[kind].note) + '">' +
			'<button class="btn" id="savebtn" data-busy data-act="save" data-kind="' + kind + '"></button></div></div>';
	}

	function reorder() {
		var low = S.items.filter(function (i) { return i.low; });
		var unset = S.items.filter(function (i) { return i.low_level == null; }).length;
		var h = low.length ? '<div class="tools"><button class="btn" data-busy data-act="email">Email this list to me</button><button class="btn ghost" data-act="copy">Copy list</button></div>' + sections(low, function (i) {
			return '<div class="row"><span class="info"><span class="name">' + esc(i.name) + '</span><br><span class="meta">Low level is ' + esc(fmt(i.low_level, i)) + '</span></span><span class="amt">' + amount(i.expected, i, '', ' left') + '</span></div>';
		}) : '<p class="empty">Nothing is low right now.</p>';
		if (unset) h += '<p class="lead">' + unset + ' ' + plural(unset, 'item') + ' ' + (unset === 1 ? 'has' : 'have') + ' no low level, so ' + (unset === 1 ? 'it' : 'they') + ' will never show here.</p>';
		return h;
	}

	function history() {
		if (!hist) return '<p class="empty">Loading…</p>';
		if (!hist.length) return '<p class="empty">Saved counts and deliveries show up here.</p>';
		return '<div class="tools"></div><ul class="list">' + hist.map(function (b) {
			return '<li><button class="row" data-act="batch" data-id="' + b.id + '"><span class="info"><span class="name">' + (b.kind === 'count' ? 'Count' : 'Delivery') + '</span>' + (b.note ? ' ' + esc(b.note) : '') +
				'<br><span class="meta">' + esc(when(b.at, true)) + '</span></span><span class="amt meta">' + b.items + ' ' + plural(b.items, 'item') + '</span></button></li>';
		}).join('') + '</ul>';
	}

	function render() {
		var low = S.items.filter(function (i) { return i.low; }).length, h = '';
		h += '<header class="top"><div class="wrap">' + (window.CMBNav ? window.CMBNav.button() : '') + '<h1>Concession inventory</h1></div></header><main class="wrap">';
		if (S.square.connected && S.square.error) h += '<p class="warn">Square sales could not be read, so expected amounts may be too high. ' + esc(S.square.error) + '</p>';
		else if (!S.square.connected && tab === 'stock') h += '<p class="warn">Square is not connected, so sales do not lower the stock.' + (C.items ? ' You can connect it in WordPress under Inventory > Settings.' : '') + '</p>';
		h += { stock: stock, count: function () { return entry('count'); }, receive: function () { return entry('receive'); }, reorder: reorder, history: history }[tab]();
		h += '</main><nav class="tabs" aria-label="Pages"><div class="wrap">' + TABS.map(function (t) {
			return '<button data-act="tab" data-tab="' + t[0] + '"' + (t[0] === tab ? ' aria-current="page"' : '') + '><span class="ico"><svg viewBox="0 0 24 24" aria-hidden="true">' + ICONS[t[0]] + '</svg>' + (t[0] === 'reorder' && low ? '<b>' + low + '<span class="sr"> low</span></b>' : '') + '</span><span>' + t[1] + '</span></button>';
		}).join('') + '</div></nav>';
		app.innerHTML = h;
		if (tab === 'count' || tab === 'receive') S.items.forEach(function (i) { updateEntry(tab, i); });
		updateSave();
		filter();
	}
	function updateEntry(kind, i) {
		var row = document.getElementById('e' + i.id), n = typed(kind, i);
		if (!row) return;
		row.classList.toggle('filled', n !== null);
	}
	function updateSave() {
		var b = document.getElementById('savebtn');
		if (!b) return;
		var n = entries(b.getAttribute('data-kind')).length;
		b.disabled = busy || !n;
		b.textContent = busy ? 'Saving…' : (b.getAttribute('data-kind') === 'count' ? 'Save count' : 'Add to stock') + (n ? ' (' + n + ')' : '');
	}
	function filter() {
		if (!document.getElementById('q')) return;
		var q = query.trim().toLowerCase();
		Array.prototype.forEach.call(app.querySelectorAll('li[data-name]'), function (li) { li.hidden = q !== '' && li.getAttribute('data-name').indexOf(q) < 0; });
		Array.prototype.forEach.call(app.querySelectorAll('.list'), function (ul) {
			if (!ul.querySelector('li[data-name]')) return;
			ul.hidden = !ul.querySelector('li:not([hidden])');
			if (ul.previousElementSibling && ul.previousElementSibling.tagName === 'H2') ul.previousElementSibling.hidden = ul.hidden;
		});
	}
	function go(t) {
		tab = t;
		query = '';
		if (location.hash !== '#' + t) window.history.replaceState(null, '', '#' + t);
		if (t === 'history') loadHistory();
		render();
		window.scrollTo(0, 0);
	}
	function loadHistory() {
		hist = null;
		api('GET', '/history').then(function (d) { hist = d; if (tab === 'history') render(); }, function (e) { toast(e.message); });
	}

	/* ---------- sheets ---------- */
	function openSheet(html) {
		document.getElementById('toast').className = ''; // An old message would cover the sheet.
		if (!sheetEl.innerHTML) opener = document.activeElement;
		sheetEl.innerHTML = '<div class="scrim" data-act="close"></div><div class="sheet" role="dialog" aria-modal="true" tabindex="-1">' + html + '</div>';
		document.body.style.overflow = 'hidden';
		sheetEl.querySelector('.sheet').focus({ preventScroll: true });
	}
	function closeSheet() {
		sheetEl.innerHTML = '';
		document.body.style.overflow = '';
		if (opener && document.contains(opener)) opener.focus({ preventScroll: true });
		opener = null;
	}
	function batchSheet(b, saved) {
		var count = b.kind === 'count', h = '<h3>' + (saved ? 'Saved' : count ? 'Count' : 'Delivery') + '</h3><p class="hint">' + esc(when(b.at, true)) + (b.note ? ', ' + esc(b.note) : '') + '</p>';
		if (saved && count) {
			var low = S.items.filter(function (i) { return i.low; }).length;
			h += '<p>' + (low ? low + ' ' + plural(low, 'item') + ' ' + (low === 1 ? 'is' : 'are') + ' low.' : 'Nothing is low.') +
				(saved.email === 'sent' ? ' The list was emailed to ' + esc(saved.email_to) + '.' : saved.email === 'failed' ? ' <span class="short">The email could not be sent.</span>' : '') + '</p>';
		}
		if (count) h += '<p class="hint">Short means given away, wasted or not rung up.</p>';
		h += b.lines.map(function (l) {
			var m = '';
			if (count) {
				m = 'Counted ' + fmt(l.qty, l) + (l.expected == null ? '' : ', expected ' + fmt(l.expected, l));
				if (l.sold) m += ', ' + l.sold + ' sold';
				if (l.received) m += ', ' + l.received + ' received';
			}
			return '<div class="line"><span class="info"><b>' + esc(l.name) + '</b>' + (m ? '<br><span class="meta">' + esc(m) + '</span>' : '') + '</span><span class="amt">' + (count ? gap(l.qty, l.expected, l.sold != null, l) : amount(l.qty, l, '+ ')) + '</span></div>';
		}).join('');
		h += '<div class="btns">' + (saved ? '' : '<button class="btn danger" data-act="ask-undo" data-id="' + b.id + '">Undo this ' + (count ? 'count' : 'delivery') + '</button>') + '<button class="btn" data-act="close">Done</button></div>';
		openSheet(h);
	}
	function confirmSheet(title, text, label, act, id) {
		openSheet('<h3>' + title + '</h3><p>' + text + '</p><div class="btns"><button class="btn ghost" data-act="close">Cancel</button><button class="btn danger" data-busy data-act="' + act + '" data-id="' + id + '">' + label + '</button></div>');
	}

	function save(kind) {
		var list = entries(kind), d = drafts[kind];
		if (!list.length) return;
		// One key per attempt: a retry after a dropped connection can't save twice,
		// but changing a number afterwards starts a new save.
		var sig = JSON.stringify([list, d.note]);
		if (!d.key || d.sig !== sig) { d.key = newKey(); d.sig = sig; keep(kind, d); }
		run(function () { return api('POST', '/' + kind, { entries: list, note: d.note, key: d.key }); }, function (r) {
			S = r;
			keep(kind, { v: {}, note: '' });
			go('stock');
			batchSheet(r.batch, r);
		});
	}

	/* ---------- events ---------- */
	var acts = {
		tab: function (b) { go(b.getAttribute('data-tab')); },
		close: closeSheet,
		save: function (b) { save(b.getAttribute('data-kind')); },
		batch: function (b, id) { run(function () { return api('GET', '/history/' + id); }, function (d) { batchSheet(d); }); },
		'ask-undo': function (b, id) { confirmSheet('Undo this entry?', 'Its numbers are deleted and the stock is worked out again without them.', 'Undo it', 'undo', id); },
		undo: function (b, id) { run(function () { return api('DELETE', '/history/' + id); }, function (d) { S = d; closeSheet(); loadHistory(); render(); toast('Undone.'); }); },
		email: function () {
			run(function () { return api('POST', '/email-list'); }, function (d) {
				S = d;
				render();
				toast(d.email === 'sent' ? 'List emailed to ' + d.email_to + '.' : 'Nothing is low right now, so no email was sent.');
			});
		},
		copy: function () {
			var text = S.items.filter(function (i) { return i.low; }).map(function (i) { return i.name + ' (' + fmt(i.expected, i) + ' left)'; }).join('\n');
			if (!navigator.clipboard) { toast('Copying needs a secure (https) page.'); return; }
			navigator.clipboard.writeText(text).then(function () { toast('List copied.'); }, function () { toast('Could not copy.'); });
		}
	};
	document.addEventListener('click', function (e) {
		var b = e.target.closest('[data-act]');
		if (b && !b.disabled && S) acts[b.getAttribute('data-act')](b, Number(b.getAttribute('data-id')));
	});
	document.addEventListener('input', function (e) {
		var t = e.target, kind = t.getAttribute('data-kind'), d;
		if (t.id === 'q') { query = t.value; filter(); }
		else if (t.id === 'note') { d = drafts[kind]; d.note = t.value; keep(kind, d); }
		else if (t.hasAttribute('data-part')) {
			d = drafts[kind];
			var id = t.getAttribute('data-id');
			d.v[id] = d.v[id] || {};
			d.v[id][t.getAttribute('data-part')] = t.value;
			keep(kind, d);
			updateEntry(kind, item(Number(id)));
			updateSave();
		}
	});
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && sheetEl.innerHTML) closeSheet(); });
	// Coming back to the page after a game: pick up new sales without losing anything.
	document.addEventListener('visibilitychange', function () {
		if (document.hidden || !S || busy || sheetEl.innerHTML) return;
		var a = document.activeElement;
		api('GET', '/state').then(function (d) {
			if (sheetEl.innerHTML || busy || (a && a.tagName === 'INPUT' && document.activeElement === a)) return;
			S = d;
			render();
		}, function () { /* Offline: keep showing what we have. */ });
	});

	var start = location.hash.slice(1);
	if (TABS.some(function (t) { return t[0] === start; })) tab = start;
	api('GET', '/state').then(function (d) { S = d; if (tab === 'history') loadHistory(); render(); }, function (e) {
		app.innerHTML = '<p class="empty">' + esc(e.message) + '</p>';
	});
}());
