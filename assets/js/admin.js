/* Membrayn Audience Manager: form builder. Vanilla JS, no build step.
   All DOM is created with textContent / attributes, never innerHTML. */
(function () {
	'use strict';

	var A = window.MAM_ADMIN;
	var root = document.getElementById('mam-builder');
	if (!A || !root) { return; }

	var form = A.form;
	var sel = -1;
	var tab = 'fields';
	var dirty = false;

	var TYPES = [
		['text', 'Text'], ['email', 'Email'], ['phone', 'Phone'], ['number', 'Number'], ['url', 'URL'],
		['textarea', 'Paragraph'], ['select', 'Dropdown'], ['radio', 'Radio buttons'], ['checkbox', 'Checkboxes'],
		['date', 'Date'], ['time', 'Time'], ['hidden', 'Hidden'], ['html', 'HTML / content'],
		['consent', 'Consent checkbox'], ['file', 'File upload'], ['step', 'Step break']
	];
	var OPT_TYPES = ['select', 'radio', 'checkbox'];
	var OPS = [['is', 'is'], ['isnot', 'is not'], ['contains', 'contains'], ['notcontains', 'does not contain'], ['empty', 'is empty'], ['notempty', 'is not empty']];
	var WIDTHS = [[100, 'Full width'], [66, '2/3'], [50, 'Half'], [33, '1/3'], [25, '1/4']];

	/* ---------------- helpers ---------------- */

	function h(tag, attrs) {
		var e = document.createElement(tag);
		var late = null;
		attrs = attrs || {};
		Object.keys(attrs).forEach(function (k) {
			var v = attrs[k];
			if (v == null || v === false) { return; }
			if (k === 'class') { e.className = v; }
			else if (k === 'text') { e.textContent = v; }
			else if (k === 'value') { late = v; }
			else if (k === 'checked') { e.checked = !!v; }
			else if (k.slice(0, 2) === 'on') { e.addEventListener(k.slice(2), v); }
			else { e.setAttribute(k, v === true ? '' : v); }
		});
		for (var i = 2; i < arguments.length; i++) { add(e, arguments[i]); }
		if (late !== null) { e.value = late; }
		return e;
	}
	function add(parent, c) {
		if (c == null || c === false) { return; }
		if (Array.isArray(c)) { c.forEach(function (x) { add(parent, x); }); return; }
		parent.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
	}
	function rand() { return Math.random().toString(36).slice(2, 8).replace(/[^a-z0-9]/g, 'x'); }
	function slug(s) { return String(s || '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, ''); }
	function typeLabel(t) { for (var i = 0; i < TYPES.length; i++) { if (TYPES[i][0] === t) { return TYPES[i][1]; } } return t; }
	function mark() {
		dirty = true;
		status('Unsaved changes');
	}
	function status(text, cls) {
		var s = document.getElementById('mam-status');
		if (s) { s.textContent = text; s.className = 'mam-status ' + (cls || ''); }
	}
	function uniqueKey(base, except) {
		var key = base || 'field';
		var n = 2;
		var root0 = key;
		function used(k) { return form.fields.some(function (f) { return f !== except && f.key === k; }); }
		while (used(key)) { key = root0 + '_' + n++; }
		return key;
	}
	function newField(type) {
		var label = type === 'step' ? 'Step' : typeLabel(type);
		var f = {
			id: 'f_' + rand(), type: type, label: label, key: '', required: false, placeholder: '', help: '',
			default: '', width: 100, options: [], multiple: false, content: '', logic: null, _ak: true
		};
		f.key = uniqueKey(slug(label) || 'field', f);
		if (OPT_TYPES.indexOf(type) > -1) { f.options = ['Option 1', 'Option 2', 'Option 3']; }
		if (type === 'html') { f.content = '<p>Your content here.</p>'; f.label = 'Content'; f.key = uniqueKey('content', f); }
		if (type === 'consent') { f.label = 'Consent'; f.key = uniqueKey('consent', f); f.required = true; f.content = 'I agree that my details may be stored and used to respond to my request.'; }
		if (type === 'email') { f.key = uniqueKey('email', f); }
		if (type === 'file') { f.extensions = 'jpg,jpeg,png,pdf,doc,docx'; f.max_mb = 5; }
		return f;
	}
	function insert(f, at) {
		form.fields.splice(at, 0, f);
		sel = at;
		mark(); renderCanvas(); renderInspector();
	}

	/* ---------------- input builders ---------------- */

	function field(label, control, hint) {
		return h('div', { class: 'mam-fld' }, h('label', null, h('span', { class: 'mam-fld-l', text: label }), control), hint ? h('p', { class: 'description', text: hint }) : null);
	}
	function txt(label, obj, prop, opts) {
		opts = opts || {};
		var el = h(opts.area ? 'textarea' : 'input', {
			type: opts.area ? null : (opts.type || 'text'), rows: opts.area ? (opts.rows || 3) : null,
			class: 'widefat', value: obj[prop] == null ? '' : obj[prop], placeholder: opts.placeholder || null,
			oninput: function (e) {
				obj[prop] = e.target.value;
				if (opts.after) { opts.after(e.target.value); }
				mark();
				if (!opts.quiet) { renderCanvas(); }
			}
		});
		return field(label, el, opts.hint);
	}
	function chk(label, obj, prop, after) {
		return h('div', { class: 'mam-fld' }, h('label', { class: 'mam-chk' },
			h('input', { type: 'checkbox', checked: !!obj[prop], onchange: function (e) { obj[prop] = e.target.checked; mark(); if (after) { after(); } else { renderCanvas(); } } }),
			' ' + label));
	}
	function select(label, obj, prop, options, after, numeric) {
		var el = h('select', {
			class: 'widefat',
			onchange: function (e) { obj[prop] = numeric ? parseInt(e.target.value, 10) : e.target.value; mark(); if (after) { after(); } else { renderCanvas(); } }
		}, options.map(function (o) { return h('option', { value: o[0], text: o[1] }); }));
		el.value = String(obj[prop]);
		return field(label, el);
	}

	/* Conditional logic editor, shared by fields and notifications. */
	function logicEditor(holder, owner) {
		var box = h('div', { class: 'mam-logic' });
		function sources() {
			return form.fields.filter(function (f) { return f !== owner && f.type !== 'step' && f.type !== 'html'; });
		}
		function draw() {
			box.textContent = '';
			var src = sources();
			box.appendChild(h('label', { class: 'mam-chk' },
				h('input', {
					type: 'checkbox', checked: !!holder.logic, disabled: !src.length,
					onchange: function (e) {
						holder.logic = e.target.checked ? { match: 'all', rules: [{ field: src[0].id, op: 'is', value: '' }] } : null;
						mark(); draw();
					}
				}), ' Conditional logic', !src.length ? h('span', { class: 'description', text: ' (add other fields first)' }) : null));
			if (!holder.logic) { return; }
			var lg = holder.logic;
			box.appendChild(h('div', { class: 'mam-logic-row' }, 'Show when ',
				h('select', { onchange: function (e) { lg.match = e.target.value; mark(); } },
					h('option', { value: 'all', text: 'all', selected: lg.match === 'all' ? '' : null }),
					h('option', { value: 'any', text: 'any', selected: lg.match === 'any' ? '' : null })),
				' of these match:'));
			lg.rules.forEach(function (r, i) {
				var fsel = h('select', { onchange: function (e) { r.field = e.target.value; mark(); } },
					src.map(function (f) { return h('option', { value: f.id, text: f.label || f.key }); }));
				fsel.value = r.field;
				var osel = h('select', { onchange: function (e) { r.op = e.target.value; mark(); draw(); } },
					OPS.map(function (o) { return h('option', { value: o[0], text: o[1] }); }));
				osel.value = r.op;
				var needs = r.op !== 'empty' && r.op !== 'notempty';
				box.appendChild(h('div', { class: 'mam-rule' }, fsel, osel,
					needs ? h('input', { type: 'text', value: r.value, placeholder: 'value', oninput: function (e) { r.value = e.target.value; mark(); } }) : null,
					h('button', { type: 'button', class: 'button-link mam-danger', 'aria-label': 'Remove rule', text: '✕', onclick: function () { lg.rules.splice(i, 1); if (!lg.rules.length) { holder.logic = null; } mark(); draw(); } })));
			});
			box.appendChild(h('button', { type: 'button', class: 'button button-small', text: 'Add rule', onclick: function () { lg.rules.push({ field: src[0].id, op: 'is', value: '' }); mark(); draw(); } }));
		}
		draw();
		return box;
	}

	/* ---------------- fields tab ---------------- */

	var elCanvas, elInspector;

	function renderFieldsTab(panel) {
		var palette = h('div', { class: 'mam-palette' }, h('h3', { text: 'Add field' }),
			h('p', { class: 'description', text: 'Drag onto the form, or click to add.' }),
			TYPES.map(function (t) {
				return h('button', {
					type: 'button', class: 'mam-pal-item', draggable: 'true', text: t[1],
					onclick: function () { insert(newField(t[0]), form.fields.length); },
					ondragstart: function (e) { e.dataTransfer.setData('text/plain', 'new:' + t[0]); e.dataTransfer.effectAllowed = 'copy'; }
				});
			}));
		elCanvas = h('div', { class: 'mam-canvas' });
		elInspector = h('div', { class: 'mam-inspector' });
		panel.appendChild(h('div', { class: 'mam-fields-layout' }, palette, elCanvas, elInspector));
		renderCanvas();
		renderInspector();
	}

	function onDrop(e, index) {
		e.preventDefault();
		e.stopPropagation();
		e.currentTarget.classList.remove('is-over');
		var d = e.dataTransfer.getData('text/plain');
		if (!d) { return; }
		var at = form.fields.length;
		if (index != null) {
			var box = e.currentTarget.getBoundingClientRect();
			at = index + ((e.clientY - box.top) > box.height / 2 ? 1 : 0);
		}
		if (d.indexOf('new:') === 0) {
			insert(newField(d.slice(4)), at);
		} else if (d.indexOf('move:') === 0) {
			var from = parseInt(d.slice(5), 10);
			if (isNaN(from) || !form.fields[from]) { return; }
			var f = form.fields.splice(from, 1)[0];
			if (from < at) { at--; }
			form.fields.splice(at, 0, f);
			sel = at;
			mark(); renderCanvas(); renderInspector();
		}
	}

	function move(i, dir) {
		var j = i + dir;
		if (j < 0 || j >= form.fields.length) { return; }
		var f = form.fields.splice(i, 1)[0];
		form.fields.splice(j, 0, f);
		sel = j;
		mark(); renderCanvas(); renderInspector();
	}

	function renderCanvas() {
		if (!elCanvas) { return; }
		elCanvas.textContent = '';
		if (!form.fields.length) {
			elCanvas.appendChild(h('div', { class: 'mam-drop-hint', text: 'Drag a field here, or click a field type to add it.' }));
		}
		form.fields.forEach(function (f, i) {
			var card = h('div', {
				class: 'mam-card-field' + (i === sel ? ' is-selected' : '') + (f.type === 'step' ? ' is-step' : ''),
				draggable: 'true', tabindex: '0', role: 'button',
				onclick: function () { sel = i; renderCanvas(); renderInspector(); },
				onkeydown: function (e) { if (e.key === 'Enter' || e.key === ' ') { if (e.target === e.currentTarget) { e.preventDefault(); sel = i; renderCanvas(); renderInspector(); } } },
				ondragstart: function (e) { e.dataTransfer.setData('text/plain', 'move:' + i); e.dataTransfer.effectAllowed = 'move'; },
				ondragover: function (e) { e.preventDefault(); e.currentTarget.classList.add('is-over'); },
				ondragleave: function (e) { e.currentTarget.classList.remove('is-over'); },
				ondrop: function (e) { onDrop(e, i); }
			},
				h('div', { class: 'mam-cf-main' },
					h('strong', { text: (f.type === 'step' ? 'Step: ' : '') + (f.label || '(no label)') }),
					f.required ? h('span', { class: 'mam-req', text: ' *' }) : null,
					h('div', { class: 'mam-cf-meta' },
						h('span', { class: 'mam-tag', text: typeLabel(f.type) }),
						f.type !== 'step' && f.width !== 100 ? h('span', { class: 'mam-tag', text: WIDTHS.filter(function (w) { return w[0] === f.width; }).map(function (w) { return w[1]; })[0] || '' }) : null,
						f.logic ? h('span', { class: 'mam-tag mam-tag-logic', text: 'conditional' }) : null)),
				h('div', { class: 'mam-cf-actions' },
					h('button', { type: 'button', class: 'button-link', 'aria-label': 'Move up', text: '↑', onclick: function (e) { e.stopPropagation(); move(i, -1); } }),
					h('button', { type: 'button', class: 'button-link', 'aria-label': 'Move down', text: '↓', onclick: function (e) { e.stopPropagation(); move(i, 1); } }),
					h('button', { type: 'button', class: 'button-link', 'aria-label': 'Duplicate', text: '⧉', onclick: function (e) {
						e.stopPropagation();
						var c = JSON.parse(JSON.stringify(f));
						c.id = 'f_' + rand(); c._ak = true; c.label = f.label + ' copy'; c.key = uniqueKey(slug(c.label), null);
						insert(c, i + 1);
					} }),
					h('button', { type: 'button', class: 'button-link mam-danger', 'aria-label': 'Delete', text: '✕', onclick: function (e) {
						e.stopPropagation();
						form.fields.splice(i, 1);
						if (sel >= form.fields.length) { sel = form.fields.length - 1; }
						mark(); renderCanvas(); renderInspector();
					} })));
			elCanvas.appendChild(card);
		});
		elCanvas.ondragover = function (e) { e.preventDefault(); };
		elCanvas.ondrop = function (e) { onDrop(e, null); };
	}

	function renderInspector() {
		if (!elInspector) { return; }
		elInspector.textContent = '';
		var f = form.fields[sel];
		if (!f) {
			elInspector.appendChild(h('p', { class: 'description', text: 'Select a field to edit its settings.' }));
			return;
		}
		elInspector.appendChild(h('h3', { text: typeLabel(f.type) + ' settings' }));
		var keyInput;
		elInspector.appendChild(txt(f.type === 'html' ? 'Name (internal)' : 'Label', f, 'label', {
			after: function (v) { if (f._ak) { f.key = uniqueKey(slug(v) || 'field', f); if (keyInput) { keyInput.value = f.key; } } }
		}));
		if (f.type === 'step') { return; }
		var keyFld = txt('Field key', f, 'key', { quiet: true, hint: 'Used in emails as {' + (f.key || 'key') + '} and in CSV exports.', after: function () { f._ak = false; f.key = slug(f.key); } });
		keyInput = keyFld.querySelector('input');
		elInspector.appendChild(keyFld);

		if (f.type === 'html' || f.type === 'consent') {
			elInspector.appendChild(txt(f.type === 'consent' ? 'Consent text (basic HTML allowed)' : 'Content (basic HTML allowed)', f, 'content', { area: true, rows: 5, quiet: true }));
		}
		if (['text', 'email', 'phone', 'number', 'url', 'textarea', 'select'].indexOf(f.type) > -1) {
			elInspector.appendChild(txt('Placeholder', f, 'placeholder', { quiet: true }));
		}
		if (OPT_TYPES.indexOf(f.type) > -1) {
			var ta = h('textarea', {
				class: 'widefat', rows: 5, value: f.options.join('\n'),
				oninput: function (e) { f.options = e.target.value.split('\n').map(function (s) { return s.trim(); }).filter(Boolean); mark(); }
			});
			elInspector.appendChild(field('Options (one per line)', ta));
			if (f.type === 'select') { elInspector.appendChild(chk('Allow multiple selections', f, 'multiple', function () { }));}
		}
		if (f.type === 'file') {
			elInspector.appendChild(txt('Allowed extensions', f, 'extensions', { quiet: true, hint: 'Comma-separated, for example jpg,png,pdf. Executable and web file types are always blocked.' }));
			elInspector.appendChild(field('Maximum size (MB, up to 25)', h('input', { type: 'number', min: 1, max: 25, class: 'small-text', value: f.max_mb || 5, oninput: function (e) { f.max_mb = parseInt(e.target.value, 10) || 5; mark(); } })));
		}
		if (['html', 'consent', 'file'].indexOf(f.type) === -1) {
			elInspector.appendChild(txt(f.type === 'hidden' ? 'Value' : 'Default value', f, 'default', { quiet: true }));
		}
		if (f.type !== 'html' && f.type !== 'hidden') {
			elInspector.appendChild(txt('Help text', f, 'help', { quiet: true }));
			elInspector.appendChild(chk('Required', f, 'required'));
		}
		if (f.type !== 'hidden') {
			elInspector.appendChild(select('Width', f, 'width', WIDTHS, null, true));
		}
		elInspector.appendChild(logicEditor(f, f));
	}

	/* ---------------- settings tab ---------------- */

	function renderSettingsTab(panel) {
		var s = form.settings;
		panel.appendChild(h('div', { class: 'mam-pane' },
			h('h3', { text: 'Submit button' }),
			txt('Button label', s, 'submit_label', { quiet: true }),
			h('h3', { text: 'After submission' }),
			select('Confirmation type', s, 'confirmation_type', [['message', 'Show a message'], ['redirect', 'Redirect to a page']], function () { panel.textContent = ''; renderSettingsTab(panel); }),
			s.confirmation_type === 'redirect'
				? txt('Redirect URL', s, 'redirect_url', { type: 'url', quiet: true, placeholder: 'https://example.com/thank-you' })
				: txt('Confirmation message', s, 'confirmation_message', { area: true, rows: 4, quiet: true, hint: 'Basic HTML allowed. Use {field_key} to include a submitted value.' }),
			h('h3', { text: 'WhatsApp' }),
			chk('Show a "Send details on WhatsApp" button after submission', s, 'whatsapp_enabled', function () { panel.textContent = ''; renderSettingsTab(panel); }),
			s.whatsapp_enabled
				? txt('Prefilled message', s, 'whatsapp_text', { area: true, rows: 4, quiet: true, hint: 'Use {field_key} tags. The visitor reviews and sends it themselves. Set the WhatsApp number in Settings.' })
				: null,
			h('h3', { text: 'Spam protection' }),
			h('p', { class: 'description', text: 'A honeypot and timing check are always on.' }),
			select('CAPTCHA', s, 'captcha', [['none', 'Off']].concat(A.captchas || []), function () { panel.textContent = ''; renderSettingsTab(panel); }),
			s.captcha !== 'none' && !(A.captchaReady || {})[s.captcha]
				? h('p', { class: 'notice notice-warning inline' }, h('span', { text: 'Keys for this provider are not saved, so the check is skipped. ' }), h('a', { href: A.settingsUrl, text: 'Add keys in Settings' }))
				: null,
			h('h3', { text: 'Status' }),
			select('Form status', form, 'status', [['active', 'Active (visible on site)'], ['draft', 'Draft (hidden)']], function () { })));
	}

	/* ---------------- notifications tab ---------------- */

	function renderNotificationsTab(panel) {
		var list = form.settings.notifications;
		var keys = form.fields.filter(function (f) { return f.type !== 'step' && f.type !== 'html'; }).map(function (f) { return '{' + f.key + '}'; });
		panel.appendChild(h('div', { class: 'mam-pane' },
			h('p', { class: 'description', text: 'Available tags: {all_fields} {form_title} {entry_id} {entry_url} {site_name} ' + keys.join(' ') }),
			list.map(function (n, i) {
				return h('div', { class: 'mam-note' },
					h('div', { class: 'mam-note-head' },
						h('strong', { text: n.name || 'Notification' }),
						h('button', { type: 'button', class: 'button-link mam-danger', text: 'Remove', onclick: function () { list.splice(i, 1); mark(); panel.textContent = ''; renderNotificationsTab(panel); } })),
					chk('Enabled', n, 'enabled', function () { }),
					txt('Name', n, 'name', { quiet: true }),
					txt('To', n, 'to', { quiet: true, hint: 'Comma-separated addresses or tags such as {email}.' }),
					txt('Reply-To', n, 'reply_to', { quiet: true }),
					txt('Subject', n, 'subject', { quiet: true }),
					txt('Message', n, 'message', { area: true, rows: 6, quiet: true }),
					logicEditor(n, null));
			}),
			h('p', null, h('button', { type: 'button', class: 'button', text: 'Add notification', onclick: function () {
				list.push({ id: 'n_' + rand(), name: 'New notification', enabled: 1, to: '', reply_to: '', subject: 'New submission: {form_title}', message: '{all_fields}', logic: null });
				mark(); panel.textContent = ''; renderNotificationsTab(panel);
			} }))));
	}

	/* ---------------- style tab ---------------- */

	function renderStyleTab(panel) {
		var st = form.settings.style;
		function color(label, prop) {
			return field(label, h('input', { type: 'color', value: st[prop], oninput: function (e) { st[prop] = e.target.value; mark(); } }));
		}
		function num(label, prop, min, max) {
			return field(label, h('input', { type: 'number', min: min, max: max, value: st[prop], oninput: function (e) { st[prop] = parseInt(e.target.value, 10) || 0; mark(); } }));
		}
		panel.appendChild(h('div', { class: 'mam-pane' },
			h('h3', { text: 'Colours and type' }),
			h('div', { class: 'mam-grid2' }, color('Primary / button', 'primary'), color('Button text', 'button_text'), color('Text', 'text'), color('Background', 'background'), color('Field border', 'border'),
				num('Corner radius (px)', 'radius', 0, 40), num('Font size (px)', 'font_size', 12, 24)),
			h('h3', { text: 'Custom CSS' }),
			txt('CSS', form.settings, 'custom_css', { area: true, rows: 8, quiet: true, hint: 'Scope your rules with .mam-form-' + form.id + ' to affect only this form.' })));
	}

	/* ---------------- shell ---------------- */

	function render() {
		root.textContent = '';
		var shortcode = '[membrayn_form id="' + form.id + '"]';
		root.appendChild(h('div', { class: 'mam-topbar' },
			h('a', { href: A.listUrl, class: 'button-link', text: '← Forms' }),
			h('input', { type: 'text', class: 'mam-title', value: form.title, 'aria-label': 'Form title', oninput: function (e) { form.title = e.target.value; mark(); } }),
			h('code', { class: 'mam-shortcode', title: 'Click to copy', text: shortcode, onclick: function () { if (navigator.clipboard) { navigator.clipboard.writeText(shortcode); status('Shortcode copied', 'ok'); } } }),
			h('span', { id: 'mam-status', class: 'mam-status' }),
			h('button', { type: 'button', class: 'button', text: 'Preview', onclick: function () { save(function () { window.open(A.previewUrl, '_blank'); }); } }),
			h('button', { type: 'button', class: 'button button-primary', text: 'Save', onclick: function () { save(); } })));

		var tabs = [['fields', 'Fields'], ['settings', 'Settings'], ['notifications', 'Notifications'], ['style', 'Style']];
		root.appendChild(h('nav', { class: 'nav-tab-wrapper mam-tabs' }, tabs.map(function (t) {
			return h('a', { href: '#', class: 'nav-tab' + (tab === t[0] ? ' nav-tab-active' : ''), text: t[1], onclick: function (e) { e.preventDefault(); tab = t[0]; render(); } });
		})));
		var panel = h('div', { class: 'mam-panel' });
		root.appendChild(panel);
		if (tab === 'fields') { renderFieldsTab(panel); }
		if (tab === 'settings') { renderSettingsTab(panel); }
		if (tab === 'notifications') { renderNotificationsTab(panel); }
		if (tab === 'style') { renderStyleTab(panel); }
		if (dirty) { status('Unsaved changes'); }
	}

	function save(done) {
		status('Saving…');
		fetch(A.rest + 'admin/forms/' + form.id, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': A.nonce },
			credentials: 'same-origin',
			body: JSON.stringify({ title: form.title, status: form.status, fields: form.fields, settings: form.settings })
		}).then(function (r) {
			return r.json().then(function (d) { return { ok: r.ok, d: d }; });
		}).then(function (res) {
			if (!res.ok) { throw new Error(res.d && res.d.message ? res.d.message : 'Save failed'); }
			form.fields = res.d.fields;
			form.settings = res.d.settings;
			form.title = res.d.title;
			form.status = res.d.status;
			dirty = false;
			render();
			status('Saved', 'ok');
			if (done) { done(); }
		}).catch(function (err) {
			status('Not saved: ' + err.message, 'err');
		});
	}

	window.addEventListener('beforeunload', function (e) {
		if (dirty) { e.preventDefault(); e.returnValue = ''; }
	});

	render();
})();
