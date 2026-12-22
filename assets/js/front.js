/* Membrayn Audience Manager: front-end form behaviour. No dependencies. */
(function () {
	'use strict';

	var CFG = window.MAM_FRONT || {};
	var T = CFG.i18n || {};
	var capState = {};
	var CAPTCHAS = {
		turnstile: { g: 'turnstile', src: 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit' },
		recaptcha: { g: 'grecaptcha', src: 'https://www.google.com/recaptcha/api.js?render=explicit' },
		hcaptcha: { g: 'hcaptcha', src: 'https://js.hcaptcha.com/1/api.js?render=explicit' }
	};

	function $(s, r) { return (r || document).querySelector(s); }
	function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }

	/* ---------- Values and logic (mirrors MAM_Logic in PHP) ---------- */

	function getVal(el) {
		var type = el.getAttribute('data-type');
		var inputs = $$('input,select,textarea', el).filter(function (i) { return !i.disabled; });
		if (!inputs.length) { return ''; }
		if (type === 'checkbox') {
			return inputs.filter(function (i) { return i.checked; }).map(function (i) { return i.value; });
		}
		if (type === 'select' && inputs[0].multiple) {
			return $$('option', inputs[0]).filter(function (o) { return o.selected; }).map(function (o) { return o.value; });
		}
		if (type === 'radio') {
			var c = inputs.filter(function (i) { return i.checked; })[0];
			return c ? c.value : '';
		}
		if (type === 'consent') { return inputs[0].checked ? 'yes' : ''; }
		if (type === 'file') { return inputs[0].files && inputs[0].files.length ? inputs[0].files[0].name : ''; }
		return inputs[0].value;
	}

	function ruleOk(r, vals) {
		var v = vals[r.field];
		var arr = Array.isArray(v) ? v.map(String) : [v == null ? '' : String(v)];
		var empty = arr.every(function (x) { return x === ''; });
		var val = r.value == null ? '' : String(r.value);
		var found;
		switch (r.op) {
			case 'empty': return empty;
			case 'notempty': return !empty;
			case 'is': return arr.indexOf(val) > -1;
			case 'isnot': return arr.indexOf(val) === -1;
			case 'contains':
			case 'notcontains':
				found = arr.some(function (x) { return val === '' || x.toLowerCase().indexOf(val.toLowerCase()) > -1; });
				return r.op === 'contains' ? found : !found;
		}
		return false;
	}

	function evaluate(logic, vals) {
		if (!logic || !logic.rules || !logic.rules.length) { return true; }
		var any = logic.match === 'any';
		for (var i = 0; i < logic.rules.length; i++) {
			var ok = ruleOk(logic.rules[i], vals);
			if (any && ok) { return true; }
			if (!any && !ok) { return false; }
		}
		return !any;
	}

	/* ---------- Form controller ---------- */

	function init(form) {
		var wrap = form.closest('.mam-form-wrap');
		var cfg = {};
		try { cfg = JSON.parse(form.getAttribute('data-config') || '{}'); } catch (e) { cfg = {}; }
		var steps = $$('.mam-step', form);
		var nav = $$('.mam-steps-nav li', form);
		var msg = $('.mam-message', form);
		var fields = $$('.mam-field', form);
		var byId = {};
		fields.forEach(function (f) { byId[f.getAttribute('data-field-id')] = f; });
		var cur = 0;
		var started = Date.now();
		var token = '';
		var widget = null;
		var busy = false;

		/* Conditional logic: hidden fields are disabled so they are never validated or sent. */
		function applyLogic() {
			if (!cfg.logic || !cfg.logic.length) { return; }
			var vis = {};
			fields.forEach(function (f) { vis[f.getAttribute('data-field-id')] = true; });
			for (var pass = 0; pass < 3; pass++) {
				var vals = {};
				fields.forEach(function (f) {
					var id = f.getAttribute('data-field-id');
					vals[id] = vis[id] ? getVal(f) : '';
				});
				cfg.logic.forEach(function (item) { vis[item.id] = evaluate(item.logic, vals); });
				// Re-read values after toggling so chained rules settle.
				cfg.logic.forEach(function (item) {
					var el = byId[item.id];
					if (!el) { return; }
					el.hidden = !vis[item.id];
					$$('input,select,textarea', el).forEach(function (i) { i.disabled = !vis[item.id]; });
				});
			}
		}

		function setError(el, text) {
			var box = $('.mam-error', el);
			if (box) { box.textContent = text || ''; }
			el.classList.toggle('mam-invalid', !!text);
			$$('input,select,textarea', el).forEach(function (i) {
				if (text) { i.setAttribute('aria-invalid', 'true'); } else { i.removeAttribute('aria-invalid'); }
			});
		}

		function validateField(el) {
			if (el.hidden) { return true; }
			var type = el.getAttribute('data-type');
			if (type === 'html' || type === 'hidden') { return true; }
			var val = getVal(el);
			var empty = Array.isArray(val) ? !val.length : val === '';
			var err = '';
			if (empty) {
				if (el.hasAttribute('data-required')) { err = T.required; }
			} else if (type === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(val)) {
				err = T.email;
			} else if (type === 'url' && !/^https?:\/\/\S+$/i.test(val)) {
				err = T.url;
			} else if (type === 'number' && isNaN(Number(val))) {
				err = T.number;
			} else if (type === 'phone' && !/^[0-9+\-\s().]{6,20}$/.test(val)) {
				err = T.phone;
			} else if (type === 'file') {
				var fi = $('input[type=file]', el).files[0];
				var maxMb = parseInt(el.getAttribute('data-max-mb') || '5', 10);
				var exts = (el.getAttribute('data-ext') || '').split(',');
				var ext = (val.split('.').pop() || '').toLowerCase();
				if (fi && fi.size > maxMb * 1048576) { err = T.fileSize; }
				else if (exts.indexOf(ext) === -1) { err = T.fileType; }
			}
			setError(el, err);
			return !err;
		}

		function validateStep(i) {
			var ok = true;
			var first = null;
			$$('.mam-field', steps[i]).forEach(function (f) {
				if (!validateField(f)) {
					ok = false;
					if (!first) { first = f; }
				}
			});
			if (first) {
				var inp = $('input,select,textarea', first);
				if (inp) { inp.focus(); }
			}
			return ok;
		}

		function show(i) {
			cur = i;
			steps.forEach(function (s, n) { s.hidden = n !== i; });
			nav.forEach(function (li, n) {
				li.classList.toggle('is-active', n === i);
				li.classList.toggle('is-done', n < i);
			});
			if (steps.length > 1 && wrap.scrollIntoView) {
				wrap.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
			}
		}

		function say(text, kind) {
			msg.textContent = text || '';
			msg.className = 'mam-message' + (kind ? ' mam-' + kind : '');
		}

		/* Events */
		form.addEventListener('input', applyLogic);
		form.addEventListener('change', applyLogic);
		fields.forEach(function (f) {
			f.addEventListener('blur', function () { if (f.classList.contains('mam-invalid')) { validateField(f); } }, true);
		});
		$$('.mam-next', form).forEach(function (b) {
			b.addEventListener('click', function () { if (validateStep(cur)) { show(cur + 1); } });
		});
		$$('.mam-prev', form).forEach(function (b) {
			b.addEventListener('click', function () { show(cur - 1); });
		});

		/* CAPTCHA: Turnstile, reCAPTCHA v2 or hCaptcha share the same render API. */
		var capt = CAPTCHAS[cfg.captcha];
		if (capt && cfg.siteKey) {
			loadCaptcha(capt, function () {
				var box = $('.mam-captcha', form);
				if (box && window[capt.g]) {
					widget = window[capt.g].render(box, {
						sitekey: cfg.siteKey,
						callback: function (t) { token = t; },
						'expired-callback': function () { token = ''; },
						'error-callback': function () { token = ''; }
					});
				}
			});
		}

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			if (busy) { return; }
			say('');
			for (var i = 0; i < steps.length; i++) {
				if (!validateStep(i)) {
					show(i);
					validateStep(i);
					say(T.fix, 'error');
					return;
				}
			}

			var payload = {};
			fields.forEach(function (f) {
				var type = f.getAttribute('data-type');
				if (f.hidden || type === 'html') { return; }
				payload[f.getAttribute('data-key')] = getVal(f);
			});
			var hp = $('input[name="mam_hp"]', form);
			var body = {
				fields: payload,
				mam_hp: hp ? hp.value : '',
				elapsed: Date.now() - started,
				captcha: token,
				url: window.location.href.split('#')[0],
				preview: !!cfg.preview
			};
			var headers = {};
			if (CFG.nonce) { headers['X-WP-Nonce'] = CFG.nonce; }
			var files = [];
			fields.forEach(function (f) {
				if (f.hidden || f.getAttribute('data-type') !== 'file') { return; }
				var inp = $('input[type=file]', f);
				if (inp && !inp.disabled && inp.files && inp.files.length) { files.push([f.getAttribute('data-key'), inp.files[0]]); }
			});
			var reqBody;
			if (files.length) {
				// Files need multipart; the browser sets the boundary header itself.
				reqBody = new FormData();
				reqBody.append('payload', JSON.stringify(body));
				files.forEach(function (x) { reqBody.append('mamfile_' + x[0], x[1], x[1].name); });
			} else {
				headers['Content-Type'] = 'application/json';
				reqBody = JSON.stringify(body);
			}

			var btn = $('.mam-submit', form);
			busy = true;
			if (btn) { btn.disabled = true; }
			say(T.sending, 'info');

			fetch(CFG.rest + 'forms/' + cfg.formId + '/submit', {
				method: 'POST',
				headers: headers,
				credentials: 'same-origin',
				body: reqBody
			}).then(function (res) {
				return res.json().catch(function () { return {}; }).then(function (data) { return { ok: res.ok, data: data }; });
			}).then(function (r) {
				var d = r.data || {};
				if (r.ok && d.success) {
					if (d.type === 'redirect' && d.redirect) {
						window.location.href = d.redirect;
						return;
					}
					var box = document.createElement('div');
					box.className = 'mam-success';
					box.setAttribute('role', 'status');
					box.innerHTML = d.message || ''; // Sanitised server-side with wp_kses_post.
					if (d.preview) {
						var note = document.createElement('p');
						note.className = 'mam-notice';
						note.textContent = T.preview;
						box.appendChild(note);
					}
					if (d.whatsapp && /^https:\/\/wa\.me\//.test(d.whatsapp)) {
						var wa = document.createElement('a');
						wa.className = 'mam-btn mam-wa';
						wa.href = d.whatsapp;
						wa.target = '_blank';
						wa.rel = 'noopener';
						wa.textContent = T.whatsapp || 'Send details on WhatsApp';
						var p = document.createElement('p');
						p.appendChild(wa);
						box.appendChild(p);
					}
					form.replaceWith(box);
					return;
				}
				if (d.errors) {
					var firstStep = -1;
					Object.keys(d.errors).forEach(function (key) {
						var el = $('.mam-field[data-key="' + key + '"]', form);
						if (el) {
							setError(el, d.errors[key]);
							var s = steps.indexOf(el.closest('.mam-step'));
							if (firstStep < 0 || s < firstStep) { firstStep = s; }
						}
					});
					if (firstStep > -1) { show(firstStep); }
				}
				say(d.message || T.error, 'error');
			}).catch(function () {
				say(T.error, 'error');
			}).then(function () {
				busy = false;
				if (btn) { btn.disabled = false; }
				if (widget !== null && capt && window[capt.g]) {
					token = '';
					try { window[capt.g].reset(widget); } catch (err) { /* ignore */ }
				}
			});
		});

		applyLogic();
	}

	/* Load a CAPTCHA script once; queue callbacks until it is ready. */
	function loadCaptcha(c, cb) {
		if (window[c.g] && window[c.g].render) { cb(); return; }
		var st = capState[c.g] || (capState[c.g] = { loading: false, queue: [] });
		st.queue.push(cb);
		if (st.loading) { return; }
		st.loading = true;
		var s = document.createElement('script');
		s.src = c.src;
		s.async = true;
		s.onload = function () {
			// reCAPTCHA exposes render slightly after the script loads.
			var tries = 0;
			(function wait() {
				if (window[c.g] && window[c.g].render) { st.queue.forEach(function (fn) { fn(); }); st.queue = []; }
				else if (tries++ < 50) { setTimeout(wait, 100); }
			})();
		};
		document.head.appendChild(s);
	}

	function boot() {
		$$('.mam-form').forEach(function (f) {
			if (!f.getAttribute('data-mam-ready')) {
				f.setAttribute('data-mam-ready', '1');
				init(f);
			}
		});
	}

	// Elementor renders widgets after page load, so boot again when one is ready.
	window.addEventListener('elementor/frontend/init', function () {
		if (window.elementorFrontend && window.elementorFrontend.hooks) {
			window.elementorFrontend.hooks.addAction('frontend/element_ready/membrayn_form.default', boot);
		}
	});

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
