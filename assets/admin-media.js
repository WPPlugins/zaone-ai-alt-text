/* ZA-ONE AI Alt Text — media details (modal and edit screen), list of media, automatic on upload. */
(function ($) {
	'use strict';
	var U = window.zaatUI, D = U.D, T = U.T, call = U.post, msgOf = U.msgOf, el = U.el;
	var btn = function (cls, text, link) { return U.btn(cls, text, !link); };

	// ---------------------------------------------------------------
	// The button under the alternative text field
	// ---------------------------------------------------------------
	function attach(setting, field, id, opts) {
		if (!field || !id || setting.getAttribute('data-zaat')) { return; }
		setting.setAttribute('data-zaat', '1');
		var box = el('div', 'zaat-ui');
		var gen = btn('zaat-gen', '');
		var reason = el('span', 'zaat-reason');
		var band = el('div', 'zaat-band');
		var err = el('div', 'zaat-err');
		band.setAttribute('role', 'status');
		err.setAttribute('role', 'alert');
		box.appendChild(gen);
		box.appendChild(reason);
		box.appendChild(band);
		box.appendChild(err);
		setting.parentNode.insertBefore(box, setting.nextSibling);

		var label = function () { gen.textContent = String(field.value).trim() ? T.regenerate : T.generate; };
		var set = function (v) {
			field.value = v;
			if (opts.model) { opts.model.set('alt', v, { silent: true }); }
			label();
		};
		label();
		if (!D.hasKey) {
			gen.disabled = true;
			gen.setAttribute('aria-disabled', 'true');
			reason.textContent = T.noKey;
			if (D.settings) {
				var a = el('a', '', T.openSettings);
				a.href = D.settings;
				reason.appendChild(document.createTextNode(' '));
				reason.appendChild(a);
			}
			return;
		}
		var clear = function () { band.textContent = ''; band.className = 'zaat-band'; };
		field.addEventListener('input', function () { clear(); label(); });

		var showBand = function (r) {
			clear();
			err.textContent = '';
			band.className = 'zaat-band is-shown';
			band.appendChild(el('span', '', r.status === 'decorative' ? T.decoDone : T.done));
			var u = btn('zaat-undo', T.undo, true);
			u.addEventListener('click', function () {
				if (U.isBusy(u)) { return; }
				U.busy(u, true);
				call('undo', { id: id }).then(function (res) {
					set(res.alt);
					clear();
					band.className = 'zaat-band is-shown';
					band.textContent = T.undone;
					gen.focus();
				}, function (e) { U.busy(u, false); err.textContent = msgOf(e); });
			});
			band.appendChild(document.createTextNode(' '));
			band.appendChild(u);
			if (r.status !== 'decorative') {
				var d = btn('zaat-deco', T.markDeco, true);
				d.addEventListener('click', function () {
					if (U.isBusy(d)) { return; }
					U.busy(d, true);
					call('decorative', { id: id }).then(function () {
						set('');
						showBand({ status: 'decorative' });
						var nu = band.querySelector('.zaat-undo');
						if (nu) { nu.focus(); }
					}, function (e) { U.busy(d, false); err.textContent = msgOf(e); });
				});
				band.appendChild(document.createTextNode(' '));
				band.appendChild(d);
			}
			if (r.visible_text) { band.appendChild(el('span', 'zaat-visible', U.visible(r.visible_text))); }
			if (opts.editScreen) { band.appendChild(el('span', 'zaat-note', T.editNote)); }
		};

		gen.addEventListener('click', function () {
			if (gen.disabled || U.isBusy(gen)) { return; }
			U.busy(gen, true);
			clear();
			err.textContent = '';
			box.classList.add('is-busy');
			gen.textContent = T.working;
			field.setAttribute('aria-busy', 'true');
			call('generate', { id: id, force: true }).then(function (r) {
				set(r.alt);
				showBand(r);
			}, function (e) {
				err.textContent = msgOf(e);
				label();
			}).then(function () {
				U.busy(gen, false);
				box.classList.remove('is-busy');
				field.removeAttribute('aria-busy');
				label();
			});
		});
	}

	// The media modal: find the view of each "Attachment details" (for its id and model).
	if (window.wp && wp.media && wp.media.view && wp.media.view.Attachment && wp.media.view.Attachment.Details) {
		var proto = wp.media.view.Attachment.Details.prototype, render = proto.render;
		proto.render = function () {
			var r = render.apply(this, arguments);
			this.el.zaatView = this;
			return r;
		};
	}
	function scan() {
		document.querySelectorAll('.attachment-details .setting[data-setting="alt"]:not([data-zaat])').forEach(function (s) {
			var host = s.closest('.attachment-details'), view = host && host.zaatView;
			if (view && view.model && view.model.get('type') === 'image' && /^(jpeg|png|gif|webp|avif)$/.test(view.model.get('subtype'))) {
				attach(s, s.querySelector('textarea, input'), view.model.get('id'), { model: view.model });
			}
		});
		var alt = document.getElementById('attachment_alt'), post = document.getElementById('post_ID');
		if (alt && post) {
			attach(alt, alt, parseInt(post.value, 10), { editScreen: true });
		}
	}
	var timer = 0;
	new MutationObserver(function () {
		clearTimeout(timer);
		timer = setTimeout(scan, 60);
	}).observe(document.body, { childList: true, subtree: true });
	$(scan);

	// ---------------------------------------------------------------
	// List of media: the column and the row action
	// ---------------------------------------------------------------
	function badge(col, row) {
		col.textContent = '';
		var b = el('span', 'zaat-badge zaat-badge-' + row.display);
		b.appendChild(el('span', 'zaat-dot'));
		b.lastChild.setAttribute('aria-hidden', 'true');
		b.appendChild(document.createTextNode(T.labels[row.display]));
		col.appendChild(b);
		if (row.alt) { col.appendChild(el('span', 'zaat-col-alt', row.alt)); }
	}
	$(document).on('click', '.zaat-row-generate', function (ev) {
		ev.preventDefault();
		var b = this, id = parseInt(b.getAttribute('data-id'), 10);
		var col = document.querySelector('.zaat-col[data-id="' + id + '"]');
		var out = b.parentNode.querySelector('.zaat-row-out') || el('span', 'zaat-row-out');
		out.setAttribute('role', 'status');
		b.parentNode.appendChild(out);
		if (b.getAttribute('aria-disabled') === 'true') { out.textContent = ' ' + T.noKey; return; }
		if (b.getAttribute('data-busy')) { return; }
		b.setAttribute('data-busy', '1');
		out.textContent = ' ' + T.working;
		call('generate', { id: id, force: false }).then(function (r) {
			if (col) { badge(col, r.row); }
			out.textContent = ' ' + (r.status === 'decorative' ? T.decoDone : T.done) + ' ';
			if (r.row.can_undo) {
				var u = btn('zaat-undo', T.undo, true);
				u.addEventListener('click', function () {
					if (u.getAttribute('data-busy')) { return; }
					u.setAttribute('data-busy', '1');
					call('undo', { id: id }).then(function (res) {
						if (col) { badge(col, res.row); }
						out.textContent = ' ' + T.undone;
					}, function (e) { u.removeAttribute('data-busy'); out.textContent = ' ' + msgOf(e); });
				});
				out.appendChild(u);
				u.focus();
			}
			b.hidden = true;
		}, function (e) {
			b.removeAttribute('data-busy');
			out.setAttribute('role', 'alert');
			out.textContent = ' ' + msgOf(e);
		});
	});

	// ---------------------------------------------------------------
	// Automatic on upload (the uploader of wp-admin)
	// ---------------------------------------------------------------
	function mark(id, text, cls) {
		document.querySelectorAll('.attachment[data-id="' + id + '"] .attachment-preview').forEach(function (p) {
			var s = p.querySelector('.zaat-up') || el('span', 'zaat-up');
			s.className = 'zaat-up ' + (cls || '');
			s.textContent = text;
			p.appendChild(s);
		});
	}
	function auto(att) {
		if (att.zaatDone) { return; }
		att.zaatDone = true;
		var id = att.get('id');
		mark(id, T.autoWorking, 'is-busy');
		call('generate', { id: id, force: false }).then(function (r) {
			att.set('alt', r.alt, { silent: true });
			mark(id, r.status === 'decorative' ? T.labels.decorative : T.autoDone, 'is-done');
		}, function (e) {
			if (e && (e.code === 'zaat_exists' || e.code === 'zaat_busy_item')) {
				mark(id, e.code === 'zaat_exists' ? T.autoDone : T.autoWorking, e.code === 'zaat_exists' ? 'is-done' : 'is-busy');
				return;
			}
			mark(id, T.autoFailed, 'is-failed');
		});
	}
	if (D.auto && D.hasKey && window.wp && wp.Uploader && wp.Uploader.queue) {
		wp.Uploader.queue.on('add', function (att) {
			// WordPress 7.2 ends some uploads with set({ uploading: false }, { silent: true }) then a model fetch; 'sync' catches those.
			att.on('change:uploading sync', function () {
				if (!att.get('uploading') && att.get('id') && att.get('type') === 'image') {
					setTimeout(function () { auto(att); }, 50);
				}
			});
		});
	}
}(jQuery));
