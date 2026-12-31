/* Concession Inventory page: Stock, Count, Received, Reorder, History.
 * Plain ES5-style JS, no build step. Reads window.CINV = { api, nonce, settings }.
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
	var products = null;   // Square products, loaded when first needed.
	var form = null;       // Item being edited.
	var order = [];        // Section names while they are being moved.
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
		if (n === 1 || !word) return word || '';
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
	function sectionNames() {
		var out = [];
		S.items.forEach(function (i) { if (out.indexOf(i.category) < 0) out.push(i.category); });
		return out;
	}
	function searchBox() { return '<input class="search" type="search" id="q" placeholder="Find an item" aria-label="Find an item" value="' + esc(query) + '">'; }

	function stockRow(i) {
		var meta = i.counted_at ? 'Counted ' + when(i.counted_at) : 'Not counted yet';
		if (i.sold) meta += ', about ' + round(i.sold) + ' sold since' + (i.counted_at ? '' : ' the first delivery');
		if (i.expected != null && i.expected < 0) meta += '. Below zero: was a delivery missed?';
		return '<button class="row" data-act="edit" data-id="' + i.id + '"><span class="info"><span class="name">' + esc(i.name) + '</span>' + (i.low ? '<span class="tag">Low</span>' : '') +
			'<br><span class="meta">' + esc(meta) + '</span></span><span class="amt">' + (i.expected == null ? '–' : amount(i.expected, i)) + '</span></button>';
	}
	function stock() {
		var h = '<div class="tools">' + (S.items.length ? searchBox() : '') + '<button class="btn ghost" data-act="new">Add item</button>' +
			(S.square.connected ? '<button class="btn ghost" data-act="bulk">Add from Square</button>' : '') + '</div>';
		if (!S.items.length) h += '<p class="empty">No items yet. ' + (S.square.connected ? 'Start with “Add from Square” for the food you sell, then add supplies like napkins and trays one at a time.' : 'Add the food and supplies you want to keep track of.') + '</p>';
		if (sectionNames().length > 1) h += '<button class="link move" data-act="sections">Move sections</button>';
		h += sections(S.items, stockRow);
		if (S.items.length && S.untied.length) {
			h += '<h2>Sold in Square but not lowering any item</h2><ul class="list">' + S.untied.map(function (u) {
				return '<li><button class="row" data-act="untied" data-id="' + esc(u.id) + '"><span class="info"><span class="name">' + esc(u.name) + '</span></span><span class="amt"><span class="meta">' + u.qty + ' in 30 days</span></span></button></li>';
			}).join('') + '</ul><p class="lead">Tap one to add it. To use it with an item you already have, open that item instead.</p>';
		}
		return h + '<button class="link" data-act="removed">Show removed items</button>';
	}

	function entryRow(kind) {
		return function (i) {
			var v = drafts[kind].v[i.id] || {}, boxes = '';
			function box(part, label) {
				return '<label>' + esc(label) + '<input type="number" inputmode="decimal" min="0" step="any" data-kind="' + kind + '" data-id="' + i.id + '" data-part="' + part + '" value="' + esc(v[part]) + '" aria-label="' + esc(i.name + ', ' + label) + '"></label>';
			}
			if (i.case_size > 1) boxes = box('c', 'Cases') + box('s', 'Singles');
			else boxes = box('s', unitOf(i) ? plural(2, unitOf(i)) : 'How many');
			return '<div class="row entry" id="e' + i.id + '"><span class="info"><span class="name">' + esc(i.name) + '</span><br><span class="meta">' +
				(kind === 'count' ? (i.expected == null ? 'Not counted yet' : 'Expected ' + esc(fmt(i.expected, i))) : 'Have ' + (i.expected == null ? '–' : esc(fmt(i.expected, i)))) +
				(i.case_size > 1 ? ', ' + i.case_size + ' per case' : '') + '</span><br><span class="gap"></span></span><span class="fields">' + boxes + '</span></div>';
		};
	}
	function entry(kind) {
		if (!S.items.length) return '<p class="empty">Add items on the Stock tab first.</p>';
		return '<p class="lead">' + (kind === 'count' ? 'Type what is there now. Leave an item empty to skip it.' : 'Type what came in and it is added to the stock. Enter deliveries before you count.') + '</p>' +
			'<div class="tools">' + searchBox() + '</div>' + sections(S.items, entryRow(kind)) +
			'<div class="save"><div class="wrap"><input id="note" data-kind="' + kind + '" maxlength="190" aria-label="Note" placeholder="' + (kind === 'count' ? 'Note, like the game' : 'Note, like the store') + '" value="' + esc(drafts[kind].note) + '">' +
			'<button class="btn" id="savebtn" data-busy data-act="save" data-kind="' + kind + '"></button></div></div>';
	}

	function reorder() {
		var low = S.items.filter(function (i) { return i.low; });
		var unset = S.items.filter(function (i) { return i.low_level == null; }).length;
		var h = low.length ? '<div class="tools"><button class="btn ghost" data-act="copy">Copy list</button></div>' + sections(low, function (i) {
			return '<button class="row" data-act="edit" data-id="' + i.id + '"><span class="info"><span class="name">' + esc(i.name) + '</span><br><span class="meta">Low level is ' + esc(fmt(i.low_level, i)) + '</span></span><span class="amt">' + amount(i.expected, i, '', ' left') + '</span></button>';
		}) : '<p class="empty">Nothing is low right now.</p>';
		if (unset) h += '<p class="lead">' + unset + ' ' + plural(unset, 'item') + ' ' + (unset === 1 ? 'has' : 'have') + ' no low level, so ' + (unset === 1 ? 'it' : 'they') + ' will never show here. Tap an item on the Stock tab to set one.</p>';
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
		h += '<header class="top"><div class="wrap"><h1>Concession inventory</h1><a href="' + esc(C.settings) + '">Settings</a></div></header><main class="wrap">';
		if (S.square.connected && S.square.error) h += '<p class="warn">Square sales could not be read, so expected amounts may be too high. ' + esc(S.square.error) + '</p>';
		else if (!S.square.connected && tab === 'stock') h += '<p class="warn">Square is not connected, so sales do not lower the stock. You can connect it in Settings.</p>';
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
		row.querySelector('.gap').innerHTML = n === null ? '' : kind === 'count' ? gap(n, i.expected, i.links.length > 0, i) : 'Makes ' + esc(fmt((i.expected || 0) + n, i));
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
		form = null;
		document.body.style.overflow = '';
		if (opener && document.contains(opener)) opener.focus({ preventScroll: true });
		opener = null;
	}
	function val(id) { var e = document.getElementById(id); return e ? e.value.trim() : ''; }

	function itemSheet(i) {
		form = { id: i.id || 0, links: (i.links || []).map(function (l) { return { variation_id: l.variation_id, name: l.name, per_sale: l.per_sale }; }) };
		var inCases = i.case_size > 1 && i.low_level > 0 && i.low_level % i.case_size === 0;
		var cats = {};
		S.items.forEach(function (x) { if (x.category) cats[x.category] = 1; });
		openSheet('<h3>' + (i.id ? 'Edit item' : 'Add item') + '</h3>' +
			'<label class="f">Name<input id="f-name" maxlength="190" value="' + esc(i.name) + '"></label>' +
			'<label class="f">Section<input id="f-cat" list="cats" maxlength="100" placeholder="Like Food or Supplies" value="' + esc(i.category) + '"></label><datalist id="cats">' + Object.keys(cats).map(function (c) { return '<option value="' + esc(c) + '">'; }).join('') + '</datalist>' +
			'<div class="two"><label class="f">How many in a case<input id="f-case" type="number" inputmode="numeric" min="0" placeholder="No case" value="' + (i.case_size > 1 ? i.case_size : '') + '"></label>' +
			'<label class="f">Counted by<input id="f-unit" maxlength="40" placeholder="each" value="' + esc(i.unit) + '"></label></div>' +
			'<span class="hint">Leave the case box empty if you count it one way, like bags or rolls.</span>' +
			'<div class="two"><label class="f">Low when it reaches<input id="f-low" type="number" inputmode="decimal" min="0" step="any" placeholder="Never" value="' + (i.low_level == null ? '' : inCases ? i.low_level / i.case_size : i.low_level) + '"></label>' +
			'<select id="f-lowunit" aria-label="Low level in"><option value="1">singles</option><option value="case"' + (inCases ? ' selected' : '') + '>cases</option></select></div>' +
			(i.id ? '' : '<label class="f">On hand now, in singles<small>Optional. You can also count it later.</small><input id="f-hand" type="number" inputmode="decimal" min="0" step="any"></label>') +
			(S.square.connected ? '<div class="f">Goes down when these sell in Square<small>Optional. The number is how many of this item one sale uses.</small></div><div id="ties"></div>' : '') +
			'<div class="btns">' + (i.id ? '<button class="btn danger" data-busy data-act="remove" data-id="' + i.id + '">Remove</button>' : '<button class="btn ghost" data-act="close">Cancel</button>') +
			'<button class="btn" data-busy data-act="saveitem">Save</button></div>');
		caseChanged();
		if (S.square.connected) { ties(); loadProducts(ties); }
	}
	function caseChanged() {
		var s = document.getElementById('f-lowunit');
		if (!s) return;
		var has = Number(val('f-case')) > 1;
		s.style.display = has ? '' : 'none';
		if (!has) s.value = '1';
	}
	function loadProducts(then) {
		if (products) return then();
		api('GET', '/products').then(function (d) { products = d; then(); }, function (e) { toast(e.message); });
	}
	function ties() {
		var box = document.getElementById('ties');
		if (!box || !form) return;
		var used = {}, h = '';
		form.links.forEach(function (l, n) {
			used[l.variation_id] = 1;
			var gone = products && !products.some(function (p) { return p.id === l.variation_id; });
			h += '<div class="tie"><span class="info">' + esc(l.name) + (gone ? '<br><span class="meta">No longer sold in Square</span>' : '') + '</span><input type="number" inputmode="decimal" min="0" step="any" data-per="' + n + '" value="' + l.per_sale + '" aria-label="How many one sale of ' + esc(l.name) + ' uses"><button data-act="untie" data-n="' + n + '" aria-label="Remove ' + esc(l.name) + '">✕</button></div>';
		});
		h += products ? '<select id="f-tie" aria-label="Add a Square product"><option value="">Add a Square product…</option>' + products.filter(function (p) { return !used[p.id]; }).map(function (p) { return '<option value="' + esc(p.id) + '">' + esc(p.name) + '</option>'; }).join('') + '</select>' : '<span class="hint">Loading Square products…</span>';
		box.innerHTML = h;
	}
	// "Airheads (3 for $1)" uses 3 per sale.
	function perSale(name) { var m = /\b(\d+)\s+for\s+\$/i.exec(name); return m ? Number(m[1]) || 1 : 1; }

	function saveItem() {
		var size = Math.floor(Number(val('f-case'))) || 0, low = val('f-low');
		var body = {
			name: val('f-name'), category: val('f-cat'), unit: val('f-unit'), case_size: size,
			low_level: low === '' ? null : round(Number(low) * (val('f-lowunit') === 'case' && size > 1 ? size : 1))
		};
		if (!body.name) { toast('Give the item a name.'); document.getElementById('f-name').focus(); return; }
		if (S.square.connected) body.links = form.links;
		if (val('f-hand') !== '') body.on_hand = Number(val('f-hand'));
		var path = '/items' + (form.id ? '/' + form.id : '');
		run(function () { return api('POST', path, body); }, function (d) { S = d; closeSheet(); render(); toast('Saved ' + body.name + '.'); });
	}

	function bulkSheet() {
		openSheet('<h3>Add from Square</h3><p class="hint">Loading Square products…</p>');
		loadProducts(function () {
			var used = {};
			S.items.forEach(function (i) { i.links.forEach(function (l) { used[l.variation_id] = 1; }); });
			var left = products.filter(function (p) { return !used[p.id]; });
			openSheet('<h3>Add from Square</h3><p class="hint">Tick the things you stock as they are sold, like drinks and candy. Each one becomes an item that goes down when it sells. For made food like nachos, add the parts you count instead.</p>' +
				(left.length ? left.map(function (p) {
					var n = perSale(p.name);
					return '<label class="pick"><input type="checkbox" value="' + esc(p.id) + '"><span>' + esc(p.name) + (n > 1 ? ' <span class="meta">uses ' + n + ' per sale</span>' : '') + '</span></label>';
				}).join('') : '<p>Everything in Square is already tied to an item.</p>') +
				'<div class="btns"><button class="btn ghost" data-act="close">Cancel</button><button class="btn" data-busy data-act="addbulk">Add ticked</button></div>');
		});
	}
	function addBulk() {
		var ids = Array.prototype.map.call(sheetEl.querySelectorAll('.pick input:checked'), function (c) { return c.value; });
		if (!ids.length) { toast('Tick at least one.'); return; }
		var list = products.filter(function (p) { return ids.indexOf(p.id) > -1; }).map(function (p) {
			return { name: p.name.replace(/\s*\(\d+\s+for\s+\$[^)]*\)/i, ''), category: p.category || 'Food', links: [{ variation_id: p.id, name: p.name, per_sale: perSale(p.name) }] };
		});
		run(function () { return api('POST', '/items/bulk', { items: list }); }, function (d) { S = d; closeSheet(); render(); toast('Added ' + list.length + ' ' + plural(list.length, 'item') + '. Tap one to set its case size and low level.'); });
	}

	/* One order for every page: Stock, Count, Received, Reorder, saved counts, email. */
	function sectionSheet() {
		order = sectionNames();
		openSheet('<h3>Move sections</h3><p class="hint">Put the ones you count most at the top. Every page and the low-stock email use this order.</p><div id="order"></div>' +
			'<div class="btns"><button class="btn ghost" data-act="close">Cancel</button><button class="btn" data-busy data-act="saveorder">Save</button></div>');
		orderList();
	}
	function orderList() {
		document.getElementById('order').innerHTML = order.map(function (c, n) {
			var name = esc(c || 'Other');
			return '<div class="tie"><span class="info"><b>' + name + '</b></span>' +
				'<button class="arrow" data-act="up" data-id="' + n + '" aria-label="Move ' + name + ' up"' + (n === 0 ? ' disabled' : '') + '>↑</button>' +
				'<button class="arrow" data-act="down" data-id="' + n + '" aria-label="Move ' + name + ' down"' + (n === order.length - 1 ? ' disabled' : '') + '>↓</button></div>';
		}).join('');
	}
	function moveSection(n, by) {
		order.splice(n + by, 0, order.splice(n, 1)[0]);
		orderList();
		// Keep the keyboard on the section that moved.
		var row = document.getElementById('order').children[n + by];
		(row.querySelector('[data-act=' + (by < 0 ? 'up' : 'down') + ']:not([disabled])') || row.querySelector('button:not([disabled])')).focus({ preventScroll: true });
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
		'new': function () { itemSheet({ name: '', category: '', unit: '', case_size: 0, low_level: null }); },
		edit: function (b, id) { itemSheet(item(id)); },
		untied: function (b) {
			var u = S.untied.filter(function (x) { return x.id === b.getAttribute('data-id'); })[0];
			itemSheet({ name: u.name, category: 'Food', unit: '', case_size: 0, low_level: null, links: [{ variation_id: u.id, name: u.name, per_sale: perSale(u.name) }] });
		},
		bulk: bulkSheet,
		sections: sectionSheet,
		up: function (b, n) { moveSection(n, -1); },
		down: function (b, n) { moveSection(n, 1); },
		saveorder: function () { run(function () { return api('POST', '/sections', { order: order }); }, function (d) { S = d; closeSheet(); render(); toast('Order saved.'); }); },
		addbulk: addBulk,
		saveitem: saveItem,
		untie: function (b) { form.links.splice(Number(b.getAttribute('data-n')), 1); ties(); },
		save: function (b) { save(b.getAttribute('data-kind')); },
		remove: function (b, id) { confirmSheet('Remove this item?', 'It leaves the lists, but its history is kept and you can bring it back.', 'Remove', 'doremove', id); },
		doremove: function (b, id) { run(function () { return api('POST', '/items/' + id + '/active', { active: 0 }); }, function (d) { S = d; closeSheet(); render(); toast('Removed.'); }); },
		restore: function (b, id) { run(function () { return api('POST', '/items/' + id + '/active', { active: 1 }); }, function (d) { S = d; closeSheet(); render(); toast('Item is back.'); }); },
		removed: function () {
			run(function () { return api('GET', '/items/removed'); }, function (d) {
				openSheet('<h3>Removed items</h3>' + (d.length ? d.map(function (i) { return '<div class="line"><span class="info"><b>' + esc(i.name) + '</b></span><button class="btn ghost" data-busy data-act="restore" data-id="' + i.id + '">Bring back</button></div>'; }).join('') : '<p>None.</p>') + '<div class="btns"><button class="btn" data-act="close">Done</button></div>');
			});
		},
		batch: function (b, id) { run(function () { return api('GET', '/history/' + id); }, function (d) { batchSheet(d); }); },
		'ask-undo': function (b, id) { confirmSheet('Undo this entry?', 'Its numbers are deleted and the stock is worked out again without them.', 'Undo it', 'undo', id); },
		undo: function (b, id) { run(function () { return api('DELETE', '/history/' + id); }, function (d) { S = d; closeSheet(); loadHistory(); render(); toast('Undone.'); }); },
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
		else if (t.id === 'f-case') caseChanged();
		else if (t.hasAttribute('data-per')) form.links[Number(t.getAttribute('data-per'))].per_sale = Number(t.value) || 0;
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
	document.addEventListener('change', function (e) {
		if (e.target.id !== 'f-tie' || !e.target.value) return;
		var p = products.filter(function (x) { return x.id === e.target.value; })[0];
		form.links.push({ variation_id: p.id, name: p.name, per_sale: perSale(p.name) });
		ties();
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
