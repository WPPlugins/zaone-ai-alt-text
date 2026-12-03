/* ZA-ONE AI Alt Text — helpers shared by admin-media.js and admin-bulk.js (window.zaatUI). */
(function () {
	'use strict';
	var D = window.zaatData || {}, T = D.i18n || {};
	var U = window.zaatUI = { D: D, T: T };
	U.$1 = function (s, root) { return (root || document).querySelector(s); };
	U.el = function (tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text !== undefined) { n.textContent = text; }
		return n;
	};
	// A link-styled button by default; plain = a normal WordPress button.
	U.btn = function (cls, text, plain) {
		var b = U.el('button', (plain ? 'button ' : 'button-link ') + cls, text);
		b.type = 'button';
		return b;
	};
	// "%1$d / %2$d", "%d", "%s" (a function, so "$&" in a text stays as it is).
	U.fmt = function (s) {
		var a = [].slice.call(arguments, 1), i = 0;
		return String(s).replace(/%(\d)\$[ds]|%d|%s/g, function (m, n) { return String(n ? a[n - 1] : a[i++]); });
	};
	U.pl = function (key, n) { var v = T[key]; return Array.isArray(v) ? v[n === 1 ? 0 : 1] : v; };
	U.post = function (path, data) { return wp.apiFetch({ path: '/zaone-alt/v1/' + path, method: 'POST', data: data }); };
	U.get = function (path) { return wp.apiFetch({ path: '/zaone-alt/v1/' + path }); };
	U.msgOf = function (e) { return e && e.message ? e.message : T.error; };
	// Busy without "disabled": the focus stays on the button (keyboard users do not lose their place).
	U.busy = function (b, on) { if (on) { b.setAttribute('aria-disabled', 'true'); } else { b.removeAttribute('aria-disabled'); } };
	U.isBusy = function (b) { return b.getAttribute('aria-disabled') === 'true'; };
	U.visible = function (t) { return U.fmt(T.visible, t); };

	U.stats = function () {
		if (!U.$1('.zaat-card-num')) { return; }
		U.get('stats').then(function (s) {
			document.querySelectorAll('.zaat-card-num').forEach(function (n) { var k = n.getAttribute('data-count'); if (k in s) { n.textContent = Number(s[k]).toLocaleString(); } });
			var sub = U.$1('.zaat-card-sub');
			if (sub) { sub.hidden = !s.cannot; sub.textContent = U.fmt(U.pl('cardCannot', s.cannot), s.cannot); }
		}, function () {});
	};

	// A text field saved with WordPress' own media route when you leave it (counts as checked).
	U.editor = function (id, value, name, msg, onSaved) {
		var t = U.el('textarea', 'zaat-edit'), last = value;
		t.rows = 2; t.value = value; t.setAttribute('aria-label', U.fmt(T.editLabel, name));
		t.addEventListener('blur', function () {
			if (t.value === last) { return; }
			msg.textContent = T.saving;
			wp.apiFetch({ path: '/wp/v2/media/' + id, method: 'POST', data: { alt_text: t.value } }).then(function () {
				last = t.value; msg.textContent = T.saved; U.stats();
				if (onSaved) { onSaved(t.value); }
			}, function (e) { msg.textContent = U.msgOf(e); });
		});
		return t;
	};

	// A thumbnail; pressed, it shows the medium size in a dialog (to compare the text with the image).
	U.thumb = function (td, r, size) {
		var img = U.el('img', 'zaat-thumb');
		img.src = r.thumb; img.alt = ''; img.width = img.height = size || 48;
		if (!r.medium || typeof HTMLDialogElement !== 'function') { td.appendChild(img); return; }
		var b = td.appendChild(U.btn('zaat-zoom', ''));
		b.appendChild(img);
		b.setAttribute('aria-label', U.fmt(T.enlarge, r.name));
		b.addEventListener('click', function () {
			var d = U.$1('#zaat-big') || document.body.appendChild(U.el('dialog', 'zaat-big'));
			d.id = 'zaat-big'; d.textContent = '';
			var big = d.appendChild(U.el('img')); big.src = r.medium; big.alt = '';
			d.appendChild(U.el('p', '', r.name));
			var c = d.appendChild(U.btn('zaat-big-close', T.closeBig, true));
			c.addEventListener('click', function () { d.close(); });
			d.showModal(); c.focus();
		});
	};

	/**
	 * The text and the buttons of one image (rows of "Generate for all" and "Waiting for your check", "Try one").
	 * r: id, name, alt, status ('ai' / 'decorative' / 'failed' / 'missing'), can_undo, visible_text, reason.
	 * o: deco (show "Mark as decorative"), onResult(answer of generate), onState(display), tr (gets zaatConfirm).
	 */
	U.actions = function (text, act, r, o) {
		o = o || {};
		var msg = U.el('span', 'zaat-row-msg'), focusNext = null;
		msg.setAttribute('role', 'status');
		text.textContent = ''; act.textContent = '';
		var redo = function (nr, f) { focusNext = f; U.actions(text, act, nr, o); };
		var add = function (b, fn) { act.appendChild(b).addEventListener('click', function () { if (!U.isBusy(b)) { U.busy(b, true); fn(b); } }); return b; };
		if (r.status === 'failed') { text.appendChild(U.el('p', 'zaat-fail', r.reason)); }
		text.appendChild(U.editor(r.id, r.alt || '', r.name, msg, function (v) {
			var u = U.$1('.zaat-undo', act);
			if (u) { u.remove(); }
			if (o.tr && v) { o.tr.classList.add('is-checked'); }
			if (o.onState) { o.onState(v ? 'has' : 'missing'); }
		}));
		if (r.visible_text) { text.appendChild(U.el('span', 'zaat-visible', U.visible(r.visible_text))); }
		text.appendChild(msg);
		var gen = function (b) {
			msg.textContent = T.working;
			U.post('generate', { id: r.id, force: false }).then(function (x) {
				msg.textContent = '';
				if (o.onResult) { o.onResult(x); }
				if (x.status === 'ai' && U.reviewRow) { U.reviewRow(x.row, true); }
				U.stats();
				redo({ id: r.id, name: r.name, alt: x.alt, status: x.status, can_undo: x.row.can_undo, visible_text: x.visible_text }, '.zaat-confirm, .zaat-undo');
			}, function (e) { U.busy(b, false); msg.textContent = U.msgOf(e); });
		};
		if (r.status === 'failed' || r.status === 'missing') {
			add(U.btn('zaat-again', r.status === 'failed' ? T.again : T.generate, true), gen);
		} else if (r.alt && r.status === 'ai') {
			var c = add(U.btn('zaat-confirm', T.confirm, true), function () { done(); });
			var done = function () {
				U.busy(c, true);
				return U.post('confirm', { id: r.id }).then(function () {
					msg.textContent = T.confirmed;
					var u = U.$1('.zaat-undo', act);
					if (u) { u.remove(); }
					if (o.tr) { o.tr.classList.add('is-checked'); }
					U.stats();
					return true;
				}, function (e) { U.busy(c, false); msg.textContent = U.msgOf(e); return false; });
			};
			if (o.tr) { o.tr.zaatConfirm = function () { return U.isBusy(c) ? Promise.resolve(false) : done(); }; }
		}
		if (r.can_undo && r.status !== 'failed' && r.status !== 'missing') {
			act.appendChild(document.createTextNode(' '));
			add(U.btn('zaat-undo', T.undo), function (b) {
				U.post('undo', { id: r.id }).then(function (x) {
					if (o.onState) { o.onState(x.status); }
					U.stats();
					redo({ id: r.id, name: r.name, alt: x.alt, status: x.alt ? 'has' : 'missing', can_undo: false }, '.zaat-again, .zaat-confirm, textarea');
					msg.textContent = T.undone;
				}, function (e) { U.busy(b, false); msg.textContent = U.msgOf(e); });
			});
		}
		if (o.deco && r.alt && r.status === 'ai') {
			act.appendChild(U.el('br'));
			add(U.btn('zaat-deco', T.markDeco), function (b) {
				U.post('decorative', { id: r.id }).then(function (x) {
					if (o.onState) { o.onState('decorative'); }
					U.stats();
					redo({ id: r.id, name: r.name, alt: '', status: 'decorative', can_undo: true }, '.zaat-undo');
				}, function (e) { U.busy(b, false); msg.textContent = U.msgOf(e); });
			});
		}
		var f = focusNext && (U.$1(focusNext, act) || U.$1(focusNext, text));
		if (f) { f.focus(); }
		return msg;
	};

	// "Waiting for your check": one row (also added right after a text is written, newest on top).
	U.reviewRow = function (r, top) {
		var box = U.$1('.zaat-review');
		if (!box || !r) { return; }
		var tbody = U.$1('.zaat-review-table tbody', box), old = U.$1('tr[data-id="' + r.id + '"]', tbody);
		if (old) { old.remove(); }
		var tr = U.el('tr');
		tr.setAttribute('data-id', r.id);
		var th = tr.appendChild(U.el('td', 'zaat-col-thumb'));
		if (r.thumb) { U.thumb(th, r, 96); }
		var nm = tr.appendChild(U.el('td', 'zaat-col-name'));
		if (r.edit) { var a = nm.appendChild(U.el('a', '', r.name)); a.href = r.edit; } else { nm.textContent = r.name; }
		var text = tr.appendChild(U.el('td', 'zaat-col-text')), act = tr.appendChild(U.el('td', 'zaat-col-actions'));
		U.actions(text, act, { id: r.id, name: r.name, alt: r.alt, status: r.display === 'ai' ? 'ai' : (r.alt ? 'has' : 'missing'), can_undo: r.can_undo, visible_text: r.visible_text }, { tr: tr });
		if (top) { tbody.insertBefore(tr, tbody.firstChild); } else { tbody.appendChild(tr); }
		U.$1('.zaat-empty', box).hidden = true;
		U.$1('.zaat-review-body', box).hidden = false;
	};
}());
