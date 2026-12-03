/* ZA-ONE AI Alt Text — "Alt text" screen: try one, generate for all, waiting for your check, the key check. */
(function () {
	'use strict';
	var U = window.zaatUI, D = U.D, T = U.T, $1 = U.$1, el = U.el, fmt = U.fmt, pl = U.pl, msgOf = U.msgOf;

	// --- Try one image ---
	var tryBtn = $1('.zaat-try-btn');
	if (tryBtn) {
		tryBtn.addEventListener('click', function () {
			if (tryBtn.disabled || U.isBusy(tryBtn)) { return; }
			var out = $1('.zaat-try-result'), alert = $1('.zaat-try-alert'), id = parseInt($1('.zaat-try').getAttribute('data-id'), 10);
			U.busy(tryBtn, true); out.textContent = T.working; alert.textContent = '';
			U.post('generate', { id: id, force: false }).then(function (r) {
				out.textContent = '';
				out.appendChild(el('p', 'zaat-ok', r.status === 'decorative' ? T.decoDone : T.done));
				var text = out.appendChild(el('div')), act = out.appendChild(el('div', 'zaat-try-actions'));
				U.actions(text, act, { id: id, name: r.row.name, alt: r.alt, status: r.status, can_undo: r.row.can_undo, visible_text: r.visible_text }, {
					deco: true,
					onState: function (st) { if (st === 'missing') { U.busy(tryBtn, false); } }
				});
				var step = tryBtn.closest('.zaat-step-try');
				if (step) { step.classList.add('is-done'); }
				if (r.status === 'ai') { U.reviewRow(r.row, true); }
				U.stats();
				var f = $1('.zaat-confirm, .zaat-undo', act) || $1('textarea', text);
				if (f) { f.focus(); }
				if ($1('#zaat-scope')) { $1('#zaat-scope').dispatchEvent(new Event('change')); }
			}, function (e) {
				out.textContent = ''; U.busy(tryBtn, false);
				alert.textContent = msgOf(e);
			});
		});
	}

	// --- Generate for all ---
	var bulk = $1('.zaat-bulk');
	if (bulk) {
		var run = $1('.zaat-run', bulk), pause = $1('.zaat-pause', bulk), stop = $1('.zaat-stop', bulk);
		var plan = $1('#zaat-plan'), scope = $1('#zaat-scope'), table = $1('.zaat-bulk-table', bulk), tbody = $1('tbody', table);
		var wrap = $1('.zaat-progress-wrap', bulk), bar = $1('.zaat-progress', bulk), ptext = $1('.zaat-progress-text', bulk), keep = $1('.zaat-keep-open', bulk);
		var say = $1('.zaat-bulk-msg', bulk), alert = $1('.zaat-bulk-alert', bulk), limitLink = $1('.zaat-limit-link', bulk);
		var queue = null, left = parseInt(plan.getAttribute('data-left'), 10), state = 'idle';
		var setPlan = function (total) {
			var n = Math.min(total, left);
			plan.textContent = !total ? T.none : (left <= 0 ? T.limitZero : fmt(pl(total > left ? 'planOver' : 'plan', total), total, left));
			if (limitLink) { limitLink.hidden = left > 0; }
			run.textContent = fmt(pl('run', n || total), n || total);
			run.disabled = !D.hasKey || n < 1;
			run.setAttribute('aria-disabled', run.disabled ? 'true' : 'false');
			return n;
		};
		var load = function () {
			var items = [];
			var page = function (offset) {
				return U.get('queue?scope=' + encodeURIComponent(scope.value) + '&offset=' + offset).then(function (r) {
					items = items.concat(r.items);
					left = r.remaining;
					return r.items.length === 100 && items.length < r.total ? page(offset + 100) : items;
				});
			};
			return page(0);
		};
		scope.addEventListener('change', function () {
			if (state !== 'idle') { return; }
			queue = null; plan.textContent = T.loading; run.disabled = true;
			load().then(function (items) { queue = items; setPlan(items.length); }, function (e) { plan.textContent = msgOf(e); });
		});

		var addRow = function (it) {
			var tr = el('tr'), th = tr.appendChild(el('td', 'zaat-col-thumb'));
			tr.setAttribute('data-id', it.id);
			if (it.thumb) { U.thumb(th, it, 48); }
			['zaat-col-name', 'zaat-col-result', 'zaat-col-text', 'zaat-col-actions'].forEach(function (c, i) { tr.appendChild(el('td', c, [it.name, T.stWait, '', ''][i])); });
			return tbody.appendChild(tr);
		};
		var result = function (tr, st) {
			var map = { ai: ['ok', T.stOk], decorative: ['deco', T.stDeco], failed: ['fail', T.stFail], skip: ['skip', T.stSkip], has: ['ok', T.labels.has], missing: ['wait', T.labels.missing] };
			var m = map[st] || map.ai;
			tr.children[2].textContent = m[1]; tr.children[2].className = 'zaat-col-result is-' + m[0];
		};
		var fill = function (tr, it, r, reason) {
			result(tr, r.status);
			U.actions(tr.children[3], tr.children[4], { id: it.id, name: it.name, alt: r.alt, status: r.status, can_undo: r.row ? r.row.can_undo : false, visible_text: r.visible_text, reason: reason }, {
				deco: true, tr: tr,
				onResult: function (x) { result(tr, x.status); },
				onState: function (st) { result(tr, st); }
			});
		};
		var progress = function (done, total, t0) {
			var pct = total ? Math.round(done / total * 100) : 0;
			bar.setAttribute('aria-valuenow', pct); bar.setAttribute('aria-valuetext', fmt(pl('progress', total), done, total));
			bar.firstElementChild.style.width = pct + '%';
			var per = done ? (Date.now() - t0) / done : 6000, mins = Math.round(per * (total - done) / 60000);
			ptext.textContent = fmt(pl('progress', total), done, total) + (done < total ? ' · ' + (mins >= 1 ? fmt(T.left, mins) : T.leftLess) : '');
		};
		// 20 seconds before the same image is sent again; "Stop" ends the wait.
		var waitRetry = function () {
			return new Promise(function (res) {
				var s = 20;
				var tick = function () {
					if (state === 'stopping') { return res(false); }
					if (s <= 0) { say.textContent = ''; return res(true); }
					say.textContent = fmt(pl('retrying', s), s); s--;
					setTimeout(tick, 1000);
				};
				tick();
			});
		};
		var one = function (it, tr) {
			tr.children[2].textContent = T.stNow;
			var send = function (again) {
				return U.post('generate', { id: it.id, force: false }).catch(function (e) {
					if (e && e.data && e.data.retry && !again) {
						return waitRetry().then(function (go) { if (!go) { throw { code: 'zaat_stopped' }; } return send(true); });
					}
					throw e;
				});
			};
			return send(false);
		};
		var end = function (count, done, total, reason, error) {
			state = 'idle'; pause.hidden = true; stop.hidden = true; keep.hidden = true; U.busy(run, false);
			say.textContent = '';
			say.appendChild(el('strong', '', reason ? fmt(pl('stoppedAt', total), done, total) : T.finished));
			say.appendChild(document.createTextNode(' ' + fmt(T.summary, count.ok, count.deco, count.fail, count.skip)));
			var ul = say.appendChild(el('ul', 'zaat-why'));
			Object.keys(count.why).forEach(function (k) { ul.appendChild(el('li', '', fmt(T.why, count.why[k], k))); });
			if (reason && !error) { say.appendChild(el('p', '', reason)); }
			alert.textContent = error ? reason : '';
			if (count.ok) { say.appendChild(el('p', 'zaat-next', T.next)); say.appendChild(el('p', 'description', T.blockNote)); }
			say.focus();
			queue = null; U.stats();
			load().then(function (items) { queue = items; setPlan(items.length); }, function () {});
		};
		var loop = function (list, i, count, t0) {
			progress(i, list.length, t0);
			if (state === 'stopping') { return end(count, i, list.length, T.stopped, false); }
			if (i >= list.length) { return end(count, i, list.length, '', false); }
			if (state === 'pausing') {
				state = 'paused'; pause.textContent = T.resume; say.textContent = T.paused;
				bulk.zaatResume = function () { loop(list, i, count, t0); };
				return;
			}
			var it = list[i], tr = tbody.querySelector('tr[data-id="' + it.id + '"]') || addRow(it);
			one(it, tr).then(function (r) {
				count[r.status === 'decorative' ? 'deco' : 'ok']++; fill(tr, it, r);
				if (r.status === 'ai') { U.reviewRow(r.row, true); }
				loop(list, i + 1, count, t0);
			}, function (e) {
				var m = msgOf(e), code = e && e.code;
				if (code === 'zaat_stopped') { result(tr, 'missing'); return loop(list, i, count, t0); }
				count.why[m] = (count.why[m] || 0) + 1;
				if (code === 'zaat_exists' || code === 'zaat_busy_item' || code === 'zaat_unsupported') {
					count.skip++; result(tr, 'skip'); tr.children[3].textContent = m;
					return loop(list, i + 1, count, t0);
				}
				count.fail++; fill(tr, it, { status: 'failed', alt: '' }, m);
				if (e && e.data && e.data.stop) { progress(i + 1, list.length, t0); return end(count, i + 1, list.length, m, true); }
				loop(list, i + 1, count, t0);
			});
		};
		run.addEventListener('click', function () {
			if (run.disabled || state !== 'idle') { return; }
			var go = function (items) {
				var list = items.slice(0, Math.max(0, left));
				if (!list.length) { setPlan(items.length); return; }
				state = 'running'; U.busy(run, true); pause.hidden = stop.hidden = wrap.hidden = table.hidden = keep.hidden = false;
				pause.textContent = T.pause; alert.textContent = ''; say.textContent = ''; tbody.textContent = '';
				list.forEach(addRow);
				pause.focus();
				loop(list, 0, { ok: 0, deco: 0, fail: 0, skip: 0, why: {} }, Date.now());
			};
			if (queue) { go(queue); } else { plan.textContent = T.loading; load().then(function (items) { setPlan(items.length); go(items); }, function (e) { plan.textContent = msgOf(e); }); }
		});
		pause.addEventListener('click', function () {
			if (state === 'running') { state = 'pausing'; say.textContent = T.pausing; } else if (state === 'paused') {
				state = 'running'; pause.textContent = T.pause; say.textContent = '';
				bulk.zaatResume();
			}
		});
		stop.addEventListener('click', function () {
			if (state === 'paused') { state = 'stopping'; bulk.zaatResume(); } else if (state !== 'idle') { state = 'stopping'; say.textContent = T.pausing; }
		});
	}

	// --- Waiting for your check ---
	var rv = $1('.zaat-review-table');
	if (rv) {
		JSON.parse(rv.getAttribute('data-rows') || '[]').forEach(function (r) { U.reviewRow(r, false); });
	}
	var all = $1('.zaat-confirm-all');
	if (all) {
		all.addEventListener('click', function () {
			if (U.isBusy(all)) { return; }
			var rows = [].slice.call(document.querySelectorAll('.zaat-review-table tbody tr:not(.is-checked)')), n = 0;
			U.busy(all, true);
			rows.reduce(function (p, tr) {
				return p.then(function () {
					return tr.zaatConfirm ? tr.zaatConfirm().then(function (ok) { if (ok) { n++; } }) : null;
				});
			}, Promise.resolve()).then(function () { $1('.zaat-review-msg').textContent = fmt(pl('allChecked', n), n); U.busy(all, false); U.stats(); });
		});
	}

	// --- Settings: checks while typing, "Check the key" ---
	[['.zaat-key', '#zaat-key-msg', T.keyShape, function (v) { return v !== '' && !/^sk-ant-[A-Za-z0-9_-]+$/.test(v.trim()); }],
		['.zaat-limit', '#zaat-limit-msg', T.limitRange, function (v) { return !/^\d+$/.test(v) || Number(v) < 1 || Number(v) > 5000; }]].forEach(function (c) {
		var f = $1(c[0]), m = $1(c[1]);
		if (f) { f.addEventListener('input', function () { var bad = c[3](f.value); f.classList.toggle('zaat-invalid', bad); m.textContent = bad ? c[2] : ''; }); }
	});
	// Coming from step 1 ("Enter the API key"): straight into the key field.
	var keyInput = $1('#zaat-key-input');
	if (location.hash === '#zaat-key' && keyInput && !keyInput.disabled) {
		var focusKey = function () { keyInput.focus(); };
		focusKey();
		window.addEventListener('load', function () { setTimeout(focusKey, 0); });
	}
	var check = $1('.zaat-check-key');
	if (check) {
		check.addEventListener('click', function () {
			if (U.isBusy(check)) { return; }
			var out = $1('.zaat-key-result');
			U.busy(check, true); out.textContent = T.checking;
			U.post('check-key', {}).then(function (r) {
				out.textContent = '';
				out.appendChild(el('span', 'zaat-key-state ' + (r.ok ? 'is-ok' : 'is-bad'), r.message));
			}, function (e) { out.textContent = msgOf(e); }).then(function () { U.busy(check, false); });
		});
	}
}());
