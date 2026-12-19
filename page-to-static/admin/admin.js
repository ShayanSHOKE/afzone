(function () {
	'use strict';

	var form = document.getElementById('pts-form');
	if (!form) { return; }

	function notice(text) {
		var n = document.createElement('div');
		n.className = 'notice notice-error';
		n.style.margin = '12px 0';
		var p = document.createElement('p');
		p.textContent = text;
		n.appendChild(p);
		form.parentNode.insertBefore(n, form);
	}

	if (!window.PTS) {
		notice('اسکریپت افزونه به‌درستی بارگذاری نشد (تنظیمات AJAX در دسترس نیست). صفحه را با Ctrl+F5 تازه کنید و اگر ادامه داشت، کش سایت یا افزونه‌ی بهینه‌سازی را برای صفحات مدیریت غیرفعال کنید.');
		return;
	}

	var $ = function (id) { return document.getElementById(id); };
	var el = {
		start: $('pts-start'), cancel: $('pts-cancel'), estimate: $('pts-estimate'),
		progress: $('pts-progress'), result: $('pts-result'),
		bar: $('pts-bar'), percent: $('pts-percent'), label: $('pts-label'), elapsed: $('pts-elapsed'), log: $('pts-log'),
		dl: $('pts-dl'), rPages: $('pts-r-pages'), rAssets: $('pts-r-assets'), rForms: $('pts-r-forms'), rErrors: $('pts-r-errors')
	};
	var steps = document.querySelectorAll('.pts-steps li');
	var cancelled = false, timer = null, t0 = 0;

	function fa(n) { return String(n).replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[d]; }); }

	function setStep(n) {
		Array.prototype.forEach.call(steps, function (li) {
			var s = parseInt(li.getAttribute('data-step'), 10);
			li.className = s < n ? 'is-done' : (s === n ? 'is-active' : '');
		});
	}

	// Live estimate of how many pages will be exported.
	function estimate() {
		var sel = $('pts-pages');
		var picked = sel ? sel.selectedOptions.length : 0;
		var n = 0;
		if (picked > 0) {
			n = picked;
		} else {
			Array.prototype.forEach.call(form.querySelectorAll('input[name="types[]"]:checked'), function (c) {
				n += parseInt(c.getAttribute('data-count'), 10) || 0;
			});
		}
		var homeEl = form.querySelector('input[name="include_home"]');
		var total = n + (homeEl && homeEl.checked ? 1 : 0);
		el.estimate.textContent = total > 0
			? 'حدود ' + fa(total) + ' صفحه کپی می‌شود'
			: 'هنوز چیزی انتخاب نکرده‌اید';
		el.start.disabled = total === 0;
	}
	function syncNeeds() {
		Array.prototype.forEach.call(form.querySelectorAll('[data-needs]'), function (box) {
			var cb = form.querySelector('input[name="' + box.getAttribute('data-needs') + '"]');
			box.style.display = (cb && cb.checked) ? '' : 'none';
		});
	}
	form.addEventListener('change', function () { estimate(); syncNeeds(); });
	estimate();
	syncNeeds();

	function line(text) {
		var s = document.createElement('div');
		s.textContent = text;
		if (text.charAt(0) === '\u2713') { s.className = 'ok'; }
		else if (text.charAt(0) === '\u2717') { s.className = 'bad'; }
		el.log.appendChild(s);
		el.log.scrollTop = el.log.scrollHeight;
	}

	function tick() {
		var s = Math.floor((Date.now() - t0) / 1000);
		el.elapsed.textContent = Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
	}

	function progress(d, finished) {
		var total = (d.total || 0) + (d.assets_total || 0);
		var done = (d.done || 0) + (d.assets_done || 0);
		var p = total ? Math.round(done / total * 100) : 0;
		if (!finished && p > 99) { p = 99; }
		el.bar.style.width = p + '%';
		el.percent.textContent = p + '%';
		el.label.textContent = 'صفحه‌ها: ' + fa(d.done) + ' از ' + fa(d.total) + ' — تصویرها و فایل‌ها: ' + fa(d.assets_done) + ' از ' + fa(d.assets_total);
	}

	function busy(on) { el.bar.className = on ? 'pts-fill is-busy' : 'pts-fill'; }

	function stop() {
		clearInterval(timer);
		busy(false);
		el.start.disabled = false;
		el.cancel.style.display = 'none';
		estimate();
	}

	function fail(msg) {
		stop();
		setStep(1);
		var tech = $('pts-tech');
		if (tech) { tech.open = true; }
		el.label.textContent = 'مشکلی پیش آمد: ' + msg;
		el.label.style.color = '#b91c1c';
		line('\u2717 ' + msg);
	}

	// POST to admin-ajax with a timeout; always returns parsed JSON or throws a readable error.
	function send(action, fd, retries) {
		fd = fd || new FormData();
		fd.set('action', action);
		fd.set('_ajax_nonce', PTS.nonce);
		var ctrl = window.AbortController ? new AbortController() : null;
		var to = setTimeout(function () { if (ctrl) { ctrl.abort(); } }, 240000);
		return fetch(PTS.ajax, { method: 'POST', body: fd, credentials: 'same-origin', signal: ctrl ? ctrl.signal : undefined })
			.then(function (r) {
				clearTimeout(to);
				return r.text().then(function (t) {
					try { return JSON.parse(t); }
					catch (e) {
						var snip = t.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 200);
						throw new Error('سرور جواب درستی نداد (کد ' + r.status + '): ' + (snip || 'جواب خالی بود'));
					}
				});
			})
			.catch(function (err) {
				clearTimeout(to);
				if (retries > 0 && !cancelled) {
					line('… ' + (err && err.name === 'AbortError' ? 'timeout' : (err.message || err)) + ' — retry');
					return send(action, fd, retries - 1);
				}
				if (err && err.name === 'AbortError') { throw new Error('سرور بیش از حد معطل کرد و جوابی نداد. ممکن است سرور یا فایروال درخواست را بسته باشد.'); }
				throw err;
			});
	}

	el.cancel.addEventListener('click', function () { cancelled = true; });

	// Server health check
	var diagBtn = $('pts-diag'), diagOut = $('pts-diag-out');
	function diagRow(status, label, detail) {
		var li = document.createElement('li');
		var i = document.createElement('i');
		i.className = 'pts-d-' + status;
		i.textContent = status === 'ok' ? '\u2713' : (status === 'warn' ? '!' : (status === 'bad' ? '\u2717' : 'i'));
		var d = document.createElement('div');
		var b = document.createElement('b');
		b.textContent = label;
		d.appendChild(b);
		if (detail) {
			var sp = document.createElement('span');
			sp.textContent = detail;
			d.appendChild(sp);
		}
		li.appendChild(i);
		li.appendChild(d);
		diagOut.appendChild(li);
	}
	if (diagBtn && diagOut) {
		diagBtn.addEventListener('click', function () {
			diagBtn.disabled = true;
			diagOut.textContent = '';
			diagRow('info', 'در حال بررسی...', '');
			send('pts_diag', new FormData(), 0)
				.then(function (r) {
					diagOut.textContent = '';
					if (!r.success) { diagRow('bad', 'خطا', String(r.data)); return; }
					r.data.rows.forEach(function (x) { diagRow(x.status, x.label, x.detail); });
				})
				.catch(function (err) {
					diagOut.textContent = '';
					diagRow('bad', 'بررسی انجام نشد', err && err.message ? err.message : String(err));
				})
				.then(function () { diagBtn.disabled = false; });
		});
	}

	form.addEventListener('submit', async function (e) {
		e.preventDefault();
		cancelled = false;
		el.start.disabled = true;
		el.cancel.style.display = '';
		el.result.style.display = 'none';
		el.progress.style.display = '';
		el.log.textContent = '';
		el.label.style.color = '';
		el.label.textContent = 'در حال آماده‌سازی...';
		el.bar.style.width = '0%';
		el.percent.textContent = '0%';
		setStep(2);
		busy(true);
		t0 = Date.now();
		clearInterval(timer);
		timer = setInterval(tick, 1000);
		tick();

		try {
			var r = await send('pts_start', new FormData(form), 0);
			if (!r.success) { return fail(r.data); }

			var job = r.data.job;
			line('Pages: ' + r.data.total);

			var finished = false, last = null;
			while (!finished) {
				if (cancelled) {
					stop();
					setStep(1);
					el.label.textContent = 'لغو شد.';
					line('— cancelled —');
					return;
				}
				var fd = new FormData();
				fd.set('job', job);
				busy(true);
				r = await send('pts_step', fd, 2);
				if (!r.success) { return fail(r.data); }
				last = r.data;
				r.data.msgs.forEach(line);
				finished = r.data.finished;
				progress(r.data, false);
			}

			busy(true);
			el.label.textContent = 'در حال ساخت فایل ZIP...';
			var fd2 = new FormData();
			fd2.set('job', job);
			r = await send('pts_finish', fd2, 0);
			if (!r.success) { return fail(r.data); }

			stop();
			setStep(3);
			progress(last, true);
			el.bar.style.width = '100%';
			el.percent.textContent = '100%';
			el.label.textContent = 'تمام شد!';
			el.rPages.textContent = fa(last.total);
			el.rAssets.textContent = fa(r.data.assets);
			el.rForms.textContent = fa(r.data.forms);
			el.rErrors.textContent = fa(r.data.failed);
			el.rErrors.parentNode.className = r.data.failed > 0 ? 'has-errors' : '';
			var ex = $('pts-r-extra');
			if (ex) {
				var bits = [];
				if (r.data.unlinked > 0) { bits.push(fa(r.data.unlinked) + ' لینک به صفحه‌هایی می‌روند که کپی نشدند و هنوز به سایت قبلی وصل‌اند (فهرستشان در فایل export-report.txt است).'); }
				if (r.data.saved > 0) { bits.push('حجم فایل‌ها حدود ' + fa(Math.round(r.data.saved / 1024)) + ' کیلوبایت کمتر شد.'); }
				ex.textContent = bits.join(' · ');
				ex.style.display = bits.length ? '' : 'none';
			}
			var adm = $('pts-r-admin');
			if (adm && r.data.admin_password) {
				$('pts-admin-pass').textContent = r.data.admin_password;
				adm.style.display = '';
			}
			el.dl.href = r.data.url;
			el.result.style.display = '';
			el.result.scrollIntoView({ behavior: 'smooth', block: 'center' });
			window.location.href = r.data.url;
		} catch (err) {
			fail(err && err.message ? err.message : String(err));
		}
	});
})();
