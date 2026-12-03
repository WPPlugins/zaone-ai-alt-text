/* ZA-ONE AI Alt Text — "Generate with AI" in the settings of the Image block (no build step). */
(function (wp) {
	'use strict';
	var D = window.zaatData || {}, T = D.i18n || {};
	var el = wp.element.createElement, useState = wp.element.useState;
	var be = wp.blockEditor || wp.editor, C = wp.components;
	if (!be || !be.InspectorControls || !C || !wp.hooks || !wp.compose) { return; }
	// WordPress 6.9+ shows the alternative text in the "content" group of the inspector: go right below it there.
	var useFills = C.__experimentalUseSlotFills || C.useSlotFills;
	var useSelect = wp.data && wp.data.useSelect;
	var vis = function (t) { return T.visible.replace('%s', function () { return t; }); };

	function Panel(props) {
		var a = props.attributes, id = a.id;
		var st = useState({ busy: false, msg: '', err: '', prev: null, deco: false, visible: '' }), s = st[0], set = st[1];
		var both = useState(true), apply = both[0], setApply = both[1];
		var fills = useFills ? useFills('InspectorControlsContent') : null;
		// The text the media library already has (no AI needed to put it into the block).
		var media = useSelect ? useSelect(function (select) { return id && select('core') ? select('core').getMedia(id, { context: 'view' }) : null; }, [id]) : null;
		var lib = media && media.alt_text ? String(media.alt_text) : '';
		var kids = [];

		if (!id) {
			kids.push(el('p', { className: 'components-base-control__help', key: 'h' }, T.blockOnlyLibrary));
		} else {
			var call = function (path, data) { return wp.apiFetch({ path: '/zaone-alt/v1/' + path, method: 'POST', data: data }); };
			var run = function () {
				var before = a.alt || '';
				set({ busy: true, msg: '', err: '', prev: null });
				call('generate', { id: id, force: true, apply: apply ? 'both' : 'attribute' }).then(function (r) {
					props.setAttributes({ alt: r.alt });
					set({ busy: false, msg: r.status === 'decorative' || (r.decorative && !r.alt) ? T.decoDone : T.done, err: '', prev: { alt: before, media: apply }, visible: r.visible_text });
				}, function (e) {
					set({ busy: false, msg: '', err: e && e.message ? e.message : T.error, prev: null });
				});
			};
			var undo = function () {
				var p = s.prev;
				var done = function () { props.setAttributes({ alt: p.alt }); set({ busy: false, msg: T.undone, err: '', prev: null }); };
				if (p.media) {
					call('undo', { id: id }).then(done, function (e) { set({ busy: false, msg: '', err: e && e.message ? e.message : T.error, prev: p }); });
				} else {
					done();
				}
			};
			var useLib = lib && !a.alt;
			if (useLib) {
				kids.push(el('p', { className: 'components-base-control__help', key: 'l' }, T.libraryHas.replace('%s', function () { return lib; })));
				kids.push(el(C.Button, { key: 'u', variant: 'primary', onClick: function () {
					props.setAttributes({ alt: lib });
					set({ busy: false, msg: T.libraryDone, err: '', prev: { alt: '', media: false }, visible: '' });
				} }, T.useLibrary));
				kids.push(' ');
			}
			kids.push(el(C.Button, {
				key: 'b',
				variant: useLib ? 'tertiary' : 'secondary',
				isBusy: s.busy,
				disabled: s.busy || !D.hasKey,
				accessibleWhenDisabled: true,
				'aria-disabled': !D.hasKey || s.busy,
				onClick: run
			}, s.busy ? T.working : (a.alt ? T.regenerate : T.generate)));
			if (!D.hasKey) {
				kids.push(el('p', { className: 'zaat-reason', key: 'r' }, T.noKey));
			}
			kids.push(el(C.CheckboxControl, {
				key: 'c',
				label: T.blockBoth,
				help: T.blockBothHelp,
				checked: apply,
				onChange: setApply
			}));
			if (s.msg) {
				kids.push(el('div', { className: 'zaat-band is-shown', role: 'status', key: 'm' },
					s.msg, ' ',
					s.prev ? el(C.Button, { variant: 'link', onClick: undo }, T.undo) : null,
					s.visible ? el('span', { className: 'zaat-visible' }, vis(s.visible)) : null));
			}
			if (s.err) {
				kids.push(el('div', { className: 'zaat-err', role: 'alert', key: 'e' }, s.err));
			}
		}
		return el(be.InspectorControls, fills && fills.length ? { group: 'content' } : null,
			el(C.PanelBody, { title: T.blockPanel, initialOpen: true, className: 'zaat-block-panel' }, kids));
	}

	var withButton = wp.compose.createHigherOrderComponent(function (BlockEdit) {
		return function (props) {
			if (props.name !== 'core/image' || !props.isSelected) {
				return el(BlockEdit, props);
			}
			return el(wp.element.Fragment, null, el(BlockEdit, props), el(Panel, props));
		};
	}, 'zaatImageButton');
	wp.hooks.addFilter('editor.BlockEdit', 'zaone-ai-alt-text/image', withButton);
}(window.wp));
