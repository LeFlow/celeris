/**
 * Interface d'administration de Celeris.
 *
 * Navigation entre sections, enregistrement des réglages sans rechargement,
 * actions (vidage, réparation, import / export), liste des pages en cache
 * et diagnostic d'URL. Aucune dépendance externe.
 */
(() => {
	'use strict';

	const cfg = window.celerisAdmin;
	const app = document.getElementById('celeris-app');
	if (!cfg || !app) {
		return;
	}

	const t = cfg.i18n;
	const $ = (selector, root = app) => root.querySelector(selector);
	const $$ = (selector, root = app) => Array.from(root.querySelectorAll(selector));
	const format = (text, value) => text.replace(/%[sd]/, () => String(value));
	const locale = document.documentElement.lang || 'en';

	// Chaîne au pluriel : formes { zero, one, many } préparées par PHP selon la langue.
	const plural = (forms, count) => format(count === 0 ? forms.zero : (count === 1 ? forms.one : forms.many), count);

	let saved = cfg.settings;
	let allPages = null;

	/* ------------------------------------------------------------------ */
	/* Utilitaires : API, notifications, confirmation                      */
	/* ------------------------------------------------------------------ */

	// Adresse de l'API. Serveur qui n'envoie pas /wp-json/ à WordPress (nginx sans règle pour
	// WordPress, réécriture absente) : repli sur index.php?rest_route=, qui fonctionne partout.
	let restBase = cfg.restUrl;

	function restAddress(base, path) {
		return base === cfg.restUrl ? base + path : base + path.replace('?', '&');
	}

	async function api(path, { method = 'GET', body } = {}, retried = false) {
		const headers = { 'X-WP-Nonce': cfg.nonce };
		if (body !== undefined) {
			headers['Content-Type'] = 'application/json';
		}

		let response;
		try {
			response = await fetch(restAddress(restBase, path), {
				method,
				headers,
				credentials: 'same-origin',
				body: body !== undefined ? JSON.stringify(body) : undefined,
			});
		} catch (networkError) {
			// Coupure réseau, serveur injoignable : message compréhensible plutôt que « Failed to fetch ».
			throw new Error(t.networkError);
		}

		let data = null;
		try {
			data = await response.json();
		} catch (e) {
			// Réponse non JSON (erreur PHP, page de maintenance…) : traitée plus bas.
		}

		// 404 sans réponse de WordPress : l'adresse /wp-json/ n'atteint pas WordPress, nouvel essai par index.php.
		if (response.status === 404 && data === null && restBase !== cfg.restFallback && cfg.restFallback) {
			restBase = cfg.restFallback;
			return api(path, { method, body }, retried);
		}

		// Jeton expiré (page ouverte longtemps) : on en demande un neuf et on rejoue la requête une fois.
		if (response.status === 403 && data && data.code === 'rest_cookie_invalid_nonce' && !retried) {
			if (await refreshNonce()) {
				return api(path, { method, body }, true);
			}
			throw new Error(t.sessionExpired);
		}

		if (!response.ok || data === null) {
			const error = new Error((data && data.message) || t.error);
			error.data = data;
			throw error;
		}

		return data;
	}

	async function refreshNonce() {
		try {
			const response = await fetch(cfg.nonceUrl, { credentials: 'same-origin' });
			const nonce = (await response.text()).trim();
			if (response.ok && /^[a-f0-9]{6,}$/i.test(nonce)) {
				cfg.nonce = nonce;
				return true;
			}
		} catch (e) {
			// Session réellement expirée : l'utilisateur doit se reconnecter.
		}
		return false;
	}

	function toast(message, type = 'success') {
		const element = document.createElement('div');
		element.className = 'cel-toast cel-toast-' + type;
		element.setAttribute('role', type === 'error' ? 'alert' : 'status');
		element.textContent = message;
		$('.cel-toasts').append(element);

		setTimeout(() => element.classList.add('is-leaving'), type === 'error' ? 7000 : 3500);
		setTimeout(() => element.remove(), type === 'error' ? 7500 : 4000);
	}

	/**
	 * Boîte de confirmation. Pour une action irréversible (destructive), le
	 * focus va sur « Annuler » : la touche Entrée ne supprime rien par mégarde.
	 */
	function confirmDialog(message, destructive = false) {
		const dialog = $('.cel-dialog');

		if (typeof dialog.showModal !== 'function') {
			return Promise.resolve(window.confirm(message));
		}

		return new Promise((resolve) => {
			$('[data-dialog-message]', dialog).textContent = message;

			const close = (value) => {
				dialog.close();
				resolve(value);
			};

			$('[data-dialog="confirm"]', dialog).onclick = () => close(true);
			$('[data-dialog="cancel"]', dialog).onclick = () => close(false);
			dialog.oncancel = () => resolve(false);

			dialog.showModal();
			$(destructive ? '[data-dialog="cancel"]' : '[data-dialog="confirm"]', dialog).focus();
		});
	}

	async function busy(button, task) {
		if (button) {
			button.disabled = true;
			button.classList.add('is-busy');
		}

		try {
			return await task();
		} catch (error) {
			toast(error.message || t.error, 'error');
			return null;
		} finally {
			if (button) {
				button.disabled = false;
				button.classList.remove('is-busy');
			}
		}
	}

	function formatBytes(bytes) {
		// Unités localisées par le navigateur (Ko / KB…).
		const units = ['byte', 'kilobyte', 'megabyte', 'gigabyte'];
		let value = bytes;
		let unit = 0;

		while (value >= 1024 && unit < units.length - 1) {
			value /= 1024;
			unit++;
		}

		return new Intl.NumberFormat(locale, {
			style: 'unit',
			unit: units[unit],
			unitDisplay: 'short',
			maximumFractionDigits: unit === 0 ? 0 : 1,
		}).format(value);
	}

	function formatAge(timestamp) {
		const seconds = Math.round(timestamp - Date.now() / 1000);
		const rtf = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' });
		const steps = [
			[60, 'second'],
			[3600, 'minute', 60],
			[86400, 'hour', 3600],
			[Infinity, 'day', 86400],
		];

		for (const [limit, unit, divider = 1] of steps) {
			if (Math.abs(seconds) < limit) {
				return rtf.format(Math.round(seconds / divider), unit);
			}
		}

		return '';
	}

	/* ------------------------------------------------------------------ */
	/* Réglages                                                            */
	/* ------------------------------------------------------------------ */

	const fields = $$('[data-setting]');

	// Liste de cases à cocher (data-multi) : valeur = liste triée des cases cochées (non cochées pour data-invert).
	function multiValue(raw) {
		return (Array.isArray(raw) ? raw : []).map(String).sort().join(',');
	}

	function valueOf(field, raw) {
		if (field.hasAttribute('data-multi')) {
			return multiValue(raw);
		}
		if (field.type === 'checkbox') {
			return Boolean(raw);
		}
		if (field.type === 'number') {
			return parseInt(raw || '0', 10) || 0;
		}
		if (field.hasAttribute('data-list')) {
			const lines = Array.isArray(raw) ? raw : String(raw || '').split(/\r?\n/);
			return lines.map((line) => String(line).trim()).filter(Boolean).join('\n');
		}
		return String(raw ?? '');
	}

	function fill(settings) {
		fields.forEach((field) => {
			const value = valueOf(field, settings[field.dataset.setting]);
			if (field.hasAttribute('data-multi')) {
				field.checked = value.split(',').includes(field.value) !== field.hasAttribute('data-invert');
			} else if (field.type === 'checkbox') {
				field.checked = value !== field.hasAttribute('data-invert');
			} else if (field.type === 'radio') {
				field.checked = field.value === value;
			} else {
				field.value = value;
			}
		});

		showErrors({});
		updateDirty();
	}

	// Valeur actuelle d'un champ ; pour un groupe de boutons radio, celle du bouton coché.
	function currentValue(field) {
		if (field.hasAttribute('data-multi')) {
			// data-invert : case cochée = valeur absente de la liste (ex. module actif = absent de compat_disabled).
			return multiValue($$('[data-setting="' + field.dataset.setting + '"]').filter((box) => box.checked !== box.hasAttribute('data-invert')).map((box) => box.value));
		}
		if (field.type === 'checkbox') {
			// data-invert : interrupteur activé = réglage à false.
			return field.checked !== field.hasAttribute('data-invert');
		}
		if (field.type === 'radio') {
			const checked = $('[data-setting="' + field.dataset.setting + '"]:checked');
			return checked ? checked.value : '';
		}
		// Nombre effacé : la valeur enregistrée est conservée (et non 0, qui a souvent un sens fort).
		if (field.type === 'number' && field.value.trim() === '') {
			return valueOf(field, saved[field.dataset.setting]);
		}
		return valueOf(field, field.value);
	}

	/**
	 * Valeurs à envoyer : uniquement les champs modifiés, pour ne pas écraser
	 * un réglage changé entre-temps ailleurs (autre onglet, autre administrateur).
	 */
	function collect() {
		const values = {};

		fields.forEach((field) => {
			const key = field.dataset.setting;
			const value = currentValue(field);

			if (key in values || value === valueOf(field, saved[key])) {
				return;
			}

			values[key] = field.hasAttribute('data-multi') ? value.split(',').filter(Boolean) : value;
		});

		return values;
	}

	function isDirty() {
		return fields.some((field) => currentValue(field) !== valueOf(field, saved[field.dataset.setting]));
	}

	function updateDirty() {
		$('[data-savebar]').hidden = !isDirty();
	}

	function showErrors(errors) {
		$$('[data-error]').forEach((element) => {
			const messages = errors[element.dataset.error] || [];
			element.textContent = messages.join(' ');
			element.hidden = messages.length === 0;
		});
	}

	let saving = false;

	async function save(button) {
		if (saving) {
			return;
		}
		saving = true;

		try {
			await busy(button, async () => {
				const sent = collect();
				const data = await api('/settings', { method: 'POST', body: sent });
				saved = data.settings;

				// Saisie modifiée pendant l'enregistrement : on la garde (elle reste « non enregistrée »).
				if (JSON.stringify(collect()) === '{}' || JSON.stringify(collect()) === JSON.stringify(sent)) {
					fill(saved);
				} else {
					updateDirty();
				}
				showErrors(data.errors || {});
				toast(data.message, Object.keys(data.errors || {}).length ? 'warning' : 'success');
				refreshStatus();
				if (location.hash.slice(1) === 'cache') {
					loadBrowserCache();
				}
			});
		} finally {
			saving = false;
		}
	}

	fields.forEach((field) => {
		field.addEventListener('input', updateDirty);
		field.addEventListener('change', updateDirty);
	});

	window.addEventListener('beforeunload', (event) => {
		if (isDirty()) {
			event.preventDefault();
			event.returnValue = t.confirmLeave;
		}
	});

	document.addEventListener('keydown', (event) => {
		if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's' && isDirty()) {
			event.preventDefault();
			save($('[data-action="save"]'));
		}
	});

	/* ------------------------------------------------------------------ */
	/* Navigation                                                          */
	/* ------------------------------------------------------------------ */

	const sections = $$('[data-section]');

	function show(id) {
		if (!sections.some((section) => section.dataset.section === id)) {
			id = 'dashboard';
		}

		sections.forEach((section) => {
			section.hidden = section.dataset.section !== id;
		});

		$$('[data-nav]').forEach((link) => {
			const active = link.dataset.nav === id;
			link.classList.toggle('is-active', active);
			if (active) {
				link.setAttribute('aria-current', 'page');
			} else {
				link.removeAttribute('aria-current');
			}
		});

		// Sous-menu WordPress : met en évidence l'entrée de la section affichée.
		document.querySelectorAll('#toplevel_page_celeris .wp-submenu a').forEach((link) => {
			const hash = new URL(link.href, location.href).hash.slice(1) || 'dashboard';
			link.parentElement.classList.toggle('current', hash === id);
			link.classList.toggle('current', hash === id);
		});

		if (id === 'pages' && allPages === null) {
			loadPages();
		}

		if (id === 'fonts') {
			loadFonts();
		}

		if (id === 'files') {
			loadAssets();
		}

		if (id === 'maintenance') {
			loadDatabase();
		}

		if (id === 'vitals') {
			loadVitals();
		}

		if (id === 'cache') {
			loadBrowserCache();
		}

		if (id === 'preload') {
			loadPreload();
		} else {
			stopPreloadPolling();
		}
	}

	window.addEventListener('hashchange', () => show(location.hash.slice(1)));

	/* ------------------------------------------------------------------ */
	/* État (tableau de bord et pastille d'en-tête)                        */
	/* ------------------------------------------------------------------ */

	// Textes traduits du bandeau, fournis par PHP dans un <template>.
	const bannerText = {};
	const template = document.getElementById('cel-i18n-banner');
	if (template && template.content) {
		template.content.querySelectorAll('[data-key]').forEach((element) => {
			bannerText[element.dataset.key] = element.textContent;
		});
	}

	function icon(state) {
		const icons = { ok: 'dashicons-yes-alt', ko: 'dashicons-dismiss', warn: 'dashicons-warning', info: 'dashicons-info-outline' };
		const span = document.createElement('span');
		span.className = 'dashicons ' + (icons[state] || icons.info);
		const label = (t.states || {})[state] || '';
		if (label !== '') {
			span.title = label;
			span.setAttribute('role', 'img');
			span.setAttribute('aria-label', label);
		}
		return span;
	}

	function renderStatus(status) {
		const state = !status.healthy ? 'ko' : status.enabled ? 'ok' : 'off';

		const pill = $('[data-status-pill]');
		pill.className = 'cel-pill cel-pill-' + state;
		pill.textContent = bannerText['pill-' + state] || '';

		const banner = $('[data-banner]');
		banner.className = 'cel-banner cel-banner-' + state;
		$('[data-banner-icon]').className = 'dashicons ' + { ok: 'dashicons-yes-alt', off: 'dashicons-controls-pause', ko: 'dashicons-warning' }[state];
		$('[data-banner-title]').textContent = bannerText[state + '-title'] || '';
		$('[data-banner-text]').textContent = bannerText[state + '-text'] || '';

		const list = $('[data-banner-list]');
		list.replaceChildren();
		if (state === 'ko') {
			status.checks.filter((check) => !check.ok).forEach((check) => {
				const item = document.createElement('li');
				item.textContent = check.label + ' — ' + check.help;
				list.append(item);
			});
			if (status.conflicts.length) {
				const item = document.createElement('li');
				item.textContent = status.conflicts.join(', ');
				list.append(item);
			}
		}

		$('[data-banner-repair]').hidden = state !== 'ko';
		$('[data-banner-enable]').hidden = state !== 'off';

		const preload = status.preload;
		$('[data-stat="preload"]').textContent = !preload.enabled
			? t.preloadDisabled
			: preload.running
				? format(t.preloadPercent, preload.percent)
				: preload.finished || t.preloadNever;

		$('[data-stat="pages"]').textContent = new Intl.NumberFormat(locale).format(status.pages);
		$('[data-stat="size"]').textContent = status.size;
		$('[data-stat="last_purge"]').textContent = status.last_purge;

		const checks = $('[data-checks]');
		checks.replaceChildren();
		status.checks.forEach((check) => {
			const item = document.createElement('li');
			item.className = check.ok ? 'is-ok' : 'is-ko';
			item.append(icon(check.ok ? 'ok' : 'ko'), document.createTextNode(' ' + check.label));
			if (check.help) {
				item.title = check.help;
			}
			if (!check.ok && check.key === 'security_headers' && check.help) {
				const help = document.createElement('div');
				help.className = 'cel-check-help';
				help.textContent = check.help;
				item.append(help);
			}
			checks.append(item);
		});

		const integrations = $('[data-integrations]');
		integrations.replaceChildren();
		status.integrations.forEach((label) => {
			const item = document.createElement('li');
			item.className = 'is-ok';
			item.append(icon('ok'), document.createTextNode(' ' + label));
			integrations.append(item);
		});
		$('[data-integrations-empty]').hidden = status.integrations.length > 0;
	}

	async function refreshStatus() {
		try {
			renderStatus(await api('/status'));
		} catch (error) {
			// L'état affiché reste le précédent.
		}
	}

	/* ------------------------------------------------------------------ */
	/* Pages en cache                                                      */
	/* ------------------------------------------------------------------ */

	async function loadPages(button) {
		await busy(button, async () => {
			const data = await api('/pages');
			allPages = data.pages;

			const note = $('[data-pages-note]');
			note.hidden = !data.truncated;
			note.textContent = data.truncated ? t.truncated : '';

			renderPages();
		});
	}

	function renderPages() {
		const body = $('[data-pages-body]');
		const search = $('[data-pages-search]').value.trim().toLowerCase();
		const pages = (allPages || []).filter((page) => !search || page.url.toLowerCase().includes(search));

		body.replaceChildren();
		$('[data-pages-count]').textContent = plural(t.pagesCount, pages.length);

		if (!pages.length) {
			const row = body.insertRow();
			const cell = row.insertCell();
			cell.colSpan = 4;
			cell.className = 'cel-muted';
			cell.textContent = t.noPages;
			return;
		}

		pages.forEach((page) => {
			const row = body.insertRow();

			const link = document.createElement('a');
			link.href = page.url;
			link.target = '_blank';
			link.rel = 'noopener';
			link.textContent = page.url;
			const cell = row.insertCell();
			cell.append(link);
			if (page.mobile) {
				const mobile = document.createElement('span');
				mobile.className = 'cel-badge';
				mobile.textContent = t.mobileCopy;
				cell.append(' ', mobile);
			}

			const age = row.insertCell();
			age.textContent = formatAge(page.modified);
			if (page.expired) {
				const badge = document.createElement('span');
				badge.className = 'cel-badge';
				badge.textContent = t.expired;
				age.append(' ', badge);
			}

			row.insertCell().textContent = formatBytes(page.size);

			const actions = row.insertCell();
			actions.className = 'cel-cell-actions';
			const button = document.createElement('button');
			button.type = 'button';
			button.className = 'button button-small';
			button.textContent = t.clear;
			button.addEventListener('click', () => busy(button, async () => {
				const data = await api('/purge', { method: 'POST', body: { url: page.url } });
				allPages = allPages.filter((item) => item.url !== page.url);
				renderPages();
				renderStatus(data.status);
				toast(data.message);
			}));
			actions.append(button);
		});
	}

	let searchTimer = 0;
	$('[data-pages-search]').addEventListener('input', () => {
		clearTimeout(searchTimer);
		searchTimer = setTimeout(renderPages, 150);
	});

	/* ------------------------------------------------------------------ */
	/* Base de données                                                     */
	/* ------------------------------------------------------------------ */

	function renderDatabase(data) {
		Object.entries(data.counts).forEach(([item, count]) => {
			const badge = $('[data-db-count="' + item + '"]');
			if (!badge) {
				return;
			}
			// Pour l'optimisation des tables, le nombre est un espace disque.
			badge.textContent = item === 'optimize_tables'
				? (count > 0 ? formatBytes(count) : '—')
				: new Intl.NumberFormat(locale).format(count);
			badge.classList.toggle('is-empty', count === 0);
		});

		const parts = [];
		if (data.last_run) {
			parts.push(format(t.dbLastRun, data.last_run));
		}
		$('[data-db-last]').textContent = parts.join(' ');
		$('[data-db-next]').textContent = data.next_run ? format(t.dbNextRun, data.next_run) : '';

		const autoload = data.autoload;
		const total = $('[data-autoload-total]');
		total.textContent = format(t.autoloadTotal, formatBytes(autoload.total)).replace('%d', new Intl.NumberFormat(locale).format(autoload.count));
		total.classList.toggle('is-ko', autoload.total > 800 * 1024);

		const body = $('[data-autoload-body]');
		body.replaceChildren();
		autoload.largest.forEach((option) => {
			const row = body.insertRow();
			const name = document.createElement('code');
			name.textContent = option.name;
			row.insertCell().append(name);
			row.insertCell().textContent = formatBytes(option.size);
		});
	}

	async function loadDatabase(button) {
		await busy(button, async () => {
			renderDatabase(await api('/database'));
		});
	}

	async function cleanDatabase(items, button) {
		if (!items.length) {
			toast(t.dbNothingSelected, 'warning');
			return;
		}
		if (!(await confirmDialog(t.confirmDbClean, true))) {
			return;
		}
		await busy(button, async () => {
			const data = await api('/database/clean', { method: 'POST', body: { items } });
			renderDatabase(data.database);
			toast(data.message);
		});
	}

	/* ------------------------------------------------------------------ */
	/* Copies minifiées des CSS                                            */
	/* ------------------------------------------------------------------ */

	function renderAssets(data) {
		$('[data-assets-stats]').textContent = data.files > 0
			? plural(t.assetsStats, data.files) + ' — ' + formatBytes(data.bytes)
			: t.assetsNone;
	}

	async function loadAssets() {
		try {
			renderAssets(await api('/assets'));
		} catch (error) {
			toast(error.message, 'error');
		}
	}

	/* ------------------------------------------------------------------ */
	/* Préchargement                                                       */
	/* ------------------------------------------------------------------ */

	let preloadTimer = 0;

	function renderPreload(data) {
		const state = $('[data-preload-state]');
		if (!data.enabled) {
			state.textContent = t.preloadStateDisabled;
		} else if (data.syncing) {
			state.textContent = t.preloadStateSyncing;
		} else if (data.running) {
			state.textContent = format(t.preloadStateRunning, data.percent) + (data.speed ? ' ' + format(t.preloadSpeed, data.speed) : '');
		} else if (data.finished) {
			state.textContent = format(t.preloadStateDone, new Date(data.finished * 1000).toLocaleString(locale));
		} else {
			state.textContent = data.automatic ? t.preloadStateIdle : t.preloadStateIdleManual;
		}

		$('[data-preload-private]').hidden = !data.private;
		$('[data-preload-stalled]').hidden = !data.stalled;

		const bar = $('[data-preload-bar]');
		const percent = data.running ? data.percent : (data.counts.total > 0 ? 100 : 0);
		bar.querySelector('span').style.width = percent + '%';
		bar.setAttribute('aria-valuenow', String(percent));
		bar.classList.toggle('is-running', data.running);

		Object.entries(data.counts).forEach(([key, value]) => {
			const counter = $('[data-preload-count="' + key + '"]');
			if (counter) {
				counter.textContent = new Intl.NumberFormat(locale).format(value);
			}
		});

		$('[data-action="preload-start"]').hidden = data.running;
		$('[data-action="preload-start"]').disabled = !data.enabled;
		$('[data-action="preload-stop"]').hidden = !data.running;

		renderPreloadList('failures', data.failures);
		renderPreloadList('excluded', data.excluded || []);
	}

	// Liste repliable d'adresses avec leur raison (pages en échec, pages exclues).
	function renderPreloadList(name, items) {
		const body = $('[data-preload-' + name + '-body]');
		body.replaceChildren();
		items.forEach((item) => {
			const row = body.insertRow();
			const link = document.createElement('a');
			link.href = item.url;
			link.target = '_blank';
			link.rel = 'noopener';
			link.textContent = item.url;
			row.insertCell().append(link);
			row.insertCell().textContent = item.message;
		});
		$('[data-preload-' + name + ']').hidden = items.length === 0;
	}

	async function loadPreload() {
		try {
			const data = await api('/preload');
			renderPreload(data);
			if (data.running) {
				startPreloadPolling();
			}
		} catch (error) {
			toast(error.message, 'error');
		}
	}

	// Pendant que la section est ouverte, chaque appel fait avancer un lot
	// (utile si WP-Cron est désactivé) et rafraîchit la progression.
	// Génération du suivi : une requête lancée par un suivi arrêté ne relance rien.
	let preloadGeneration = 0;

	function startPreloadPolling() {
		if (preloadTimer) {
			return;
		}

		const generation = ++preloadGeneration;
		let failures = 0;

		const tick = async () => {
			try {
				const data = await api('/preload/tick', { method: 'POST', body: {} });
				if (generation !== preloadGeneration) {
					return;
				}
				failures = 0;
				renderPreload(data);
				if (!data.running) {
					stopPreloadPolling();
					refreshStatus();
					return;
				}
			} catch (error) {
				if (generation !== preloadGeneration) {
					return;
				}
				// Erreurs répétées (session expirée, serveur en panne) : on s'arrête et on prévient.
				if (++failures >= 5) {
					stopPreloadPolling();
					toast(error.message || t.error, 'error');
					return;
				}
			}
			// Toutes les 3 s : le serveur limite chaque passage pour respecter la vitesse réglée.
			preloadTimer = setTimeout(tick, 3000);
		};

		preloadTimer = setTimeout(tick, 500);
	}

	function stopPreloadPolling() {
		clearTimeout(preloadTimer);
		preloadTimer = 0;
		++preloadGeneration;
	}

	/* ------------------------------------------------------------------ */
	/* Polices hébergées localement                                        */
	/* ------------------------------------------------------------------ */

	function renderFonts(data) {
		const list = $('[data-fonts-list]');
		list.replaceChildren();

		data.stylesheets.forEach((sheet) => {
			const item = document.createElement('li');
			item.className = 'is-ok';
			const detail = document.createElement('span');
			detail.className = 'cel-muted';
			detail.textContent = ' — ' + plural(t.fontFiles, sheet.files) + ', ' + formatBytes(sheet.size);
			item.append(icon('ok'), document.createTextNode(' ' + sheet.families.join(', ')), detail);
			list.append(item);
		});

		$('[data-fonts-empty]').hidden = data.stylesheets.length > 0;
	}

	async function loadFonts() {
		try {
			renderFonts(await api('/fonts'));
		} catch (error) {
			toast(error.message, 'error');
		}
	}

	/* ------------------------------------------------------------------ */
	/* Diagnostic                                                          */
	/* ------------------------------------------------------------------ */

	async function diagnose(button) {
		const input = $('[data-diagnose-url]');
		const url = input.value.trim();

		if (!url) {
			input.focus();
			return;
		}

		await busy(button, async () => {
			const data = await api('/diagnose', { method: 'POST', body: { url } });
			const result = $('[data-diagnose-result]');
			result.hidden = false;

			const verdict = $('[data-diagnose-verdict]');
			const state = { cached: 'ok', excluded: 'ko', unknown: 'warn', error: 'ko' }[data.verdict] || 'info';
			verdict.className = 'cel-verdict cel-verdict-' + state;
			verdict.replaceChildren(icon(state), document.createTextNode(' ' + (t.verdicts[data.verdict] || '')));

			renderChecks($('[data-diagnose-checks]'), data.checks);
		});
	}

	// Lignes de diagnostic { state, label, detail } : texte seulement, jamais de HTML.
	function renderChecks(list, checks) {
		list.replaceChildren();
		checks.forEach((check) => {
			const item = document.createElement('li');
			item.className = 'is-' + check.state;

			const title = document.createElement('strong');
			title.textContent = check.label;
			const detail = document.createElement('span');
			detail.textContent = check.detail;

			item.append(icon(check.state), title, detail);
			list.append(item);
		});
	}

	async function environment(button) {
		await busy(button, async () => {
			const data = await api('/environment');
			$('[data-environment-result]').hidden = false;
			renderChecks($('[data-environment-checks]'), data.checks);
			$('[data-environment-date]').textContent = format(t.environmentDate, new Date(data.measured * 1000).toLocaleString(locale));
		});
	}

	$('[data-diagnose-url]').addEventListener('keydown', (event) => {
		if (event.key === 'Enter') {
			event.preventDefault();
			diagnose($('[data-action="diagnose"]'));
		}
	});

	/* ------------------------------------------------------------------ */
	/* Actions                                                             */
	/* ------------------------------------------------------------------ */

	const actions = {
		save: (button) => save(button),

		revert: () => fill(saved),

		'purge-all': async (button) => {
			if (!(await confirmDialog(t.confirmPurgeAll, true))) {
				return;
			}
			await busy(button, async () => {
				const data = await api('/purge', { method: 'POST', body: {} });
				renderStatus(data.status);
				allPages = null;
				if (!$('[data-section="pages"]').hidden) {
					loadPages();
				}
				toast(data.message);
			});
		},

		'purge-url': async (button) => {
			const input = $('[data-quick-url]');
			if (!input.value.trim()) {
				input.focus();
				return;
			}
			await busy(button, async () => {
				const data = await api('/purge', { method: 'POST', body: { url: input.value.trim() } });
				renderStatus(data.status);
				allPages = null;
				toast(data.message);
			});
		},

		'diagnose-quick': () => {
			const input = $('[data-quick-url]');
			if (!input.value.trim()) {
				input.focus();
				return;
			}
			$('[data-diagnose-url]').value = input.value.trim();
			location.hash = 'diagnostic';
			diagnose($('[data-action="diagnose"]'));
		},

		diagnose: (button) => diagnose(button),
		environment: (button) => environment(button),

		'pages-refresh': (button) => loadPages(button),

		repair: async (button) => {
			await busy(button, async () => {
				try {
					const data = await api('/repair', { method: 'POST', body: {} });
					renderStatus(data.status);
					toast(data.message);
				} catch (error) {
					if (error.data && error.data.status) {
						renderStatus(error.data.status);
					}
					throw error;
				}
			});
		},

		reset: async (button) => {
			if (!(await confirmDialog(t.confirmReset, true))) {
				return;
			}
			await busy(button, async () => {
				const data = await api('/settings/reset', { method: 'POST', body: {} });
				saved = data.settings;
				fill(saved);
				refreshStatus();
				toast(data.message);
			});
		},

		export: async (button) => {
			await busy(button, async () => {
				const data = await api('/settings/export');
				const blob = new Blob([JSON.stringify(data.data, null, 2)], { type: 'application/json' });
				const link = document.createElement('a');
				link.href = URL.createObjectURL(blob);
				link.download = data.filename;
				document.body.append(link);
				link.click();
				link.remove();
				setTimeout(() => URL.revokeObjectURL(link.href), 1000);
			});
		},

		import: async () => {
			if (await confirmDialog(t.confirmImport)) {
				$('[data-import-file]').click();
			}
		},

		'import-rocket-apply': async (button) => {
			if (!rocketFile) {
				return;
			}
			await busy(button, async () => {
				const data = await api('/settings/import-rocket', { method: 'POST', body: { settings: rocketFile, apply: true } });
				rocketFile = null;
				saved = data.settings;
				fill(saved);
				refreshStatus();
				renderRocketReport(data.report);
				toast(data.message);
			});
		},

		'browser-cache-check': async (button) => {
			if (isDirty()) {
				toast(t.checkUnsaved, 'warning');
				return;
			}
			await busy(button, () => loadBrowserCache(true));
		},

		'nginx-check': (button) => {
			// Le contrôle porte sur les réglages enregistrés (fichier témoin, cookies exclus…).
			if (isDirty()) {
				toast(t.checkUnsaved, 'warning');
				return;
			}
			return busy(button, async () => {
				const list = $('[data-nginx-check]');
				list.hidden = false;
				const checks = await api('/nginx/check', { method: 'POST', body: {} });
				renderChecks(list, Array.isArray(checks) ? checks : [checks]);
			});
		},
		'import-rocket-cancel': () => {
			rocketFile = null;
			$('[data-import-report]').hidden = true;
		},

		'vitals-refresh': (button) => busy(button, async () => renderVitals(await api('/vitals'))),

		'vitals-clear': async (button) => {
			if (!(await confirmDialog(t.confirmVitalsClear, true))) {
				return;
			}
			await busy(button, async () => {
				const data = await api('/vitals/clear', { method: 'POST', body: {} });
				renderVitals(data.vitals);
				toast(data.message);
			});
		},

		'db-refresh': (button) => loadDatabase(button),

		'db-clean': (button) => cleanDatabase($$('[data-db-select]:checked').map((box) => box.value), button),

		'db-clean-one': (button) => cleanDatabase([button.dataset.item], button),

		'assets-clear': async (button) => {
			if (!(await confirmDialog(t.confirmAssetsClear, true))) {
				return;
			}
			await busy(button, async () => {
				const data = await api('/assets/clear', { method: 'POST', body: {} });
				renderAssets(data.assets);
				refreshStatus();
				toast(data.message);
			});
		},

		'preload-start': async (button) => {
			await busy(button, async () => {
				const data = await api('/preload/start', { method: 'POST', body: {} });
				renderPreload(data.preload);
				startPreloadPolling();
				toast(data.message);
			});
		},

		'preload-stop': async (button) => {
			await busy(button, async () => {
				stopPreloadPolling();
				const data = await api('/preload/stop', { method: 'POST', body: {} });
				renderPreload(data.preload);
				refreshStatus();
				toast(data.message);
			});
		},

		'preload-retry': async (button) => {
			await busy(button, async () => {
				const data = await api('/preload/retry', { method: 'POST', body: {} });
				renderPreload(data.preload);
				startPreloadPolling();
				toast(data.message);
			});
		},

		'fonts-clear': async (button) => {
			if (!(await confirmDialog(t.confirmFontsClear, true))) {
				return;
			}
			await busy(button, async () => {
				const data = await api('/fonts/clear', { method: 'POST', body: {} });
				renderFonts(data.fonts);
				refreshStatus();
				toast(data.message);
			});
		},

		copy: async (button) => {
			const source = $('[data-copy-source="' + button.dataset.copy + '"]');
			const text = source.textContent;

			try {
				await navigator.clipboard.writeText(text);
			} catch (error) {
				// Repli pour les contextes non sécurisés (http) : sélection manuelle.
				const range = document.createRange();
				range.selectNodeContents(source);
				const selection = window.getSelection();
				selection.removeAllRanges();
				selection.addRange(range);
				document.execCommand('copy');
			}

			toast(t.copied);
		},
	};

	app.addEventListener('click', (event) => {
		const button = event.target.closest('[data-action]');
		if (!button || !app.contains(button)) {
			return;
		}

		const action = actions[button.dataset.action];
		if (action) {
			event.preventDefault();
			action(button);
		}
	});

	$('[data-import-file]').addEventListener('change', async (event) => {
		const file = event.target.files[0];
		event.target.value = '';
		if (!file) {
			return;
		}

		await busy($('[data-action="import"]'), async () => {
			let content;
			try {
				content = JSON.parse(await file.text());
			} catch (error) {
				throw new Error(t.invalidFile);
			}

			// Export WP Rocket : aperçu d'abord, rien n'est enregistré avant « Appliquer ».
			if (!content || content.format !== 'celeris-settings') {
				const preview = await api('/settings/import-rocket', { method: 'POST', body: { settings: content, apply: false } });
				rocketFile = content;
				renderRocketReport(preview.report);
				toast(preview.message);
				return;
			}

			const data = await api('/settings/import', { method: 'POST', body: content });
			saved = data.settings;
			fill(saved);
			refreshStatus();
			toast(data.message);
		});
	});

	/* ------------------------------------------------------------------ */
	/* Core Web Vitals                                                     */
	/* ------------------------------------------------------------------ */

	// Seuils de Google : [bon jusqu'à, mauvais au-delà] (CLS en millièmes).
	const vitalsThresholds = { lcp: [2500, 4000], inp: [200, 500], cls: [100, 250] };

	function vitalsValue(metric, value) {
		if (value === null || value === undefined) {
			return '—';
		}
		if (metric === 'lcp') {
			return new Intl.NumberFormat(locale, { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(value / 1000) + ' s';
		}
		if (metric === 'cls') {
			return new Intl.NumberFormat(locale, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value / 1000);
		}
		return new Intl.NumberFormat(locale).format(value) + ' ms';
	}

	function vitalsBadge(metric, value) {
		const badge = document.createElement('span');
		badge.textContent = vitalsValue(metric, value);
		if (value !== null && value !== undefined) {
			const [good, poor] = vitalsThresholds[metric];
			badge.className = 'cel-cwv ' + (value <= good ? 'is-good' : (value > poor ? 'is-poor' : 'is-ni'));
		}
		return badge;
	}

	function renderVitals(data) {
		const number = (value) => new Intl.NumberFormat(locale).format(value);
		const state = $('[data-vitals-state]');
		if (!saved.vitals_enabled && !data.total) {
			state.textContent = t.vitalsDisabled;
		} else if (!data.total) {
			state.textContent = t.vitalsEmpty;
		} else {
			state.textContent = format(t.vitalsSummary, number(data.total)) + ' ' + format(t.vitalsToday, number(data.today));
		}

		const site = $('[data-vitals-site]');
		site.replaceChildren();
		[['mobile', t.vitalsMobile], ['desktop', t.vitalsDesktop]].forEach(([device, label]) => {
			const values = data.site[device];
			if (!values) {
				return;
			}
			const card = document.createElement('div');
			card.className = 'cel-vitals-device';
			const title = document.createElement('h4');
			title.textContent = label + ' · ' + format(t.vitalsVisits, number(values.samples));
			card.append(title);
			const list = document.createElement('dl');
			['lcp', 'inp', 'cls'].forEach((metric) => {
				const term = document.createElement('dt');
				term.textContent = metric.toUpperCase();
				const value = document.createElement('dd');
				value.append(vitalsBadge(metric, values[metric]));
				list.append(term, value);
			});
			card.append(list);
			site.append(card);
		});

		const body = $('[data-vitals-pages]');
		body.replaceChildren();
		data.pages.forEach((page) => {
			[['mobile', t.vitalsMobile], ['desktop', t.vitalsDesktop]].forEach(([device, label]) => {
				const values = page.devices[device];
				if (!values) {
					return;
				}
				const row = body.insertRow();
				const cell = row.insertCell();
				cell.textContent = page.path;
				if (page.lcp_src.length) {
					const small = document.createElement('small');
					small.className = 'cel-import-note';
					small.textContent = format(t.vitalsLcpImage, page.lcp_src.join(', '));
					cell.append(document.createElement('br'), small);
				}
				row.insertCell().textContent = label;
				row.insertCell().textContent = number(values.samples || 0);
				['lcp', 'inp', 'cls'].forEach((metric) => row.insertCell().append(vitalsBadge(metric, values[metric])));
			});
		});
		$('[data-vitals-table]').hidden = data.pages.length === 0;
	}

	/* ------------------------------------------------------------------ */
	/* Cache navigateur                                                    */
	/* ------------------------------------------------------------------ */

	function renderBrowserCache(data) {
		const box = $('[data-browser-cache]');
		box.hidden = !data.enabled;
		if (!data.enabled) {
			return;
		}

		const state = $('[data-browser-cache-state]');
		const error = data.files.find((file) => file.error);
		let showRules = false;

		state.parentElement.classList.toggle('is-ok', data.ok);
		state.parentElement.classList.toggle('is-ko', !data.ok);

		if (data.ok) {
			const parts = data.files.map((file) => file.url.split('/').pop() + ' : ' + format(t.browserCacheDays, Math.round(file.max_age / 86400)));
			state.textContent = format(t.browserCacheOk, parts.join(', '));
		} else if (error) {
			state.textContent = format(t.browserCacheError, error.error);
		} else if (data.server === 'apache' && !data.written) {
			state.textContent = t.browserCacheNotWritable;
			showRules = true;
		} else if (data.server === 'apache') {
			state.textContent = t.browserCacheIgnored;
		} else {
			state.textContent = t.browserCacheNginx;
			showRules = true;
		}

		$('[data-browser-cache-rules]').hidden = !showRules;
	}

	async function loadBrowserCache(fresh = false) {
		try {
			renderBrowserCache(await api(fresh ? '/browser-cache/check' : '/browser-cache', fresh ? { method: 'POST', body: {} } : {}));
		} catch (error) {
			toast(error.message, 'error');
		}
	}

	async function loadVitals() {
		try {
			renderVitals(await api('/vitals'));
		} catch (error) {
			toast(error.message, 'error');
		}
	}

	/* ------------------------------------------------------------------ */
	/* Import WP Rocket : rapport                                          */
	/* ------------------------------------------------------------------ */

	let rocketFile = null;

	function cell(row, text, note) {
		const td = row.insertCell();
		td.textContent = text;
		if (note) {
			const small = document.createElement('small');
			small.className = 'cel-import-note';
			small.textContent = note;
			td.append(document.createElement('br'), small);
		}
		return td;
	}

	function renderRocketReport(report) {
		const card = $('[data-import-report]');

		$('[data-import-summary]').textContent = report.applied ? t.rocketApplied : t.rocketPreview;
		$('[data-action="import-rocket-apply"]').hidden = report.applied;

		const imported = $('[data-import-imported]');
		imported.replaceChildren();
		report.imported.forEach((item) => {
			const row = imported.insertRow();
			cell(row, item.label, item.option !== item.label ? item.option : '');
			cell(row, item.setting);
			cell(row, item.value, item.note);
		});
		$('[data-import-imported-title]').textContent = format(t.rocketImportedTitle, report.imported.length);

		const skipped = $('[data-import-skipped]');
		skipped.replaceChildren();
		report.skipped.forEach((item) => {
			const row = skipped.insertRow();
			cell(row, item.label, item.option !== item.label ? item.option : '');
			cell(row, item.reason);
		});
		$('[data-import-skipped-title]').textContent = report.skipped.length
			? format(t.rocketSkippedTitle, report.skipped.length)
			: t.rocketNothingSkipped;
		$('[data-import-skipped-table]').hidden = report.skipped.length === 0;

		const secrets = $('[data-import-secrets]');
		secrets.textContent = format(t.rocketSecrets, report.secrets);
		secrets.hidden = !report.secrets;

		card.hidden = false;
		card.scrollIntoView({ behavior: 'smooth', block: 'start' });
	}

	/* ------------------------------------------------------------------ */
	/* Démarrage                                                           */
	/* ------------------------------------------------------------------ */

	fill(saved);
	const initialStatus = JSON.parse(document.getElementById('celeris-status').textContent);
	renderStatus(initialStatus);
	// Contrôle demandant des requêtes au site (en-têtes de sécurité) : fait après l'affichage.
	if (initialStatus.pending) {
		refreshStatus();
	}

	// Lien « Diagnostiquer cette page » de la barre d'outils.
	const preset = new URLSearchParams(location.search).get('celeris-url');
	if (preset) {
		$('[data-diagnose-url]').value = preset;
		$('[data-quick-url]').value = preset;
	}

	// Le diagnostic n'est pas lancé automatiquement depuis un lien : il est seulement pré-rempli,
	// pour qu'un lien piégé ne puisse pas déclencher de requêtes au nom de l'administrateur.
	show(location.hash.slice(1) || 'dashboard');
})();
