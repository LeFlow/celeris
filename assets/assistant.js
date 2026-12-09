/**
 * Assistant de compatibilité de Celeris (section Compatibilité).
 *
 * Chaque page est affichée dans un cadre de cet écran, comme pour un visiteur
 * non connecté et sans aucun geste : sans retardement des scripts (référence),
 * puis avec. Les éléments visibles du haut de page (position, taille,
 * visibilité) et les erreurs JavaScript sont comparés. En cas de différence,
 * les scripts retardés responsables sont cherchés par élimination (moitiés,
 * puis quarts…) ; le résultat est proposé comme recette du site.
 *
 * Le serveur prépare chaque page (mode sonde, src/Recipes/Assistant.php) :
 * jamais mise en cache, scripts retardés repérés par un mot-clé.
 */
(() => {
	'use strict';

	const admin = window.celerisAdmin;
	const t = (window.celerisAssistant || {}).i18n;
	const root = document.querySelector('[data-assistant]');
	if (!admin || !t || !root) {
		return;
	}

	const $ = (selector) => root.querySelector(selector);
	const runButton = $('[data-assistant-run]');
	const stopButton = $('[data-assistant-stop]');
	const status = $('[data-assistant-status]');
	const stage = $('[data-assistant-stage]');
	const result = $('[data-assistant-result]');
	const progress = $('[data-assistant-progress]');
	const bar = $('[data-assistant-bar]');
	const estimate = $('[data-assistant-estimate]');

	/** Écrans comparés : ordinateur, puis mobile (mise en page étroite). */
	const VIEWPORTS = [
		{ name: 'desktop', width: 1350, height: 900 },
		{ name: 'mobile', width: 390, height: 844 },
	];
	/** Hauteur comparée : un écran et demi depuis le haut de la page. */
	const DEPTH = 1.5;
	/** Attente après le chargement, le temps que les scripts non retardés agissent (ms). */
	const SETTLE = 2500;
	/** Délai maximal de chargement d'une page (ms). */
	const LOAD_TIMEOUT = 45000;
	/** Part maximale de la zone comparée qui peut différer (bruit de mesure). */
	const MAX_DIFFERENCE = 0.002;
	/** Écart toléré sur la position et la taille d'un élément (px). */
	const TOLERANCE = 8;
	/** Nombre maximal de pages par analyse. */
	const MAX_PAGES = 20;
	/** Durée moyenne de l'analyse d'une page, pour l'estimation affichée (secondes). */
	const SECONDS_PER_PAGE = 60;

	const SKIP = new Set(['SCRIPT', 'STYLE', 'NOSCRIPT', 'LINK', 'META', 'TEMPLATE', 'BR', 'TITLE', 'HEAD']);
	const MEDIA = new Set(['IMG', 'svg', 'SVG', 'VIDEO', 'CANVAS', 'IFRAME', 'INPUT', 'BUTTON', 'SELECT', 'TEXTAREA', 'PICTURE']);

	let session = null;
	let stopped = false;
	let found = new Set();
	let keywords = new Map();
	let pages = [];

	const fmt = (text, ...values) => {
		let index = 0;
		return text.replace(/%(\d+\$)?[sd]/g, (match, position) => String(values[position ? parseInt(position, 10) - 1 : index++] ?? ''));
	};
	const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

	class Stopped extends Error {}

	// Repli si le serveur n'envoie pas /wp-json/ à WordPress (voir api() dans admin.js).
	let restBase = admin.restUrl;
	async function restFetch(path, options) {
		const address = (base) => base + (base === admin.restUrl ? path : path.replace('?', '&'));
		let response = await fetch(address(restBase), options);
		if (response.status === 404 && restBase !== admin.restFallback && admin.restFallback) {
			const data = await response.clone().json().catch(() => null);
			if (data === null) {
				restBase = admin.restFallback;
				response = await fetch(address(restBase), options);
			}
		}
		return response;
	}

	async function api(path, body) {
		const response = await restFetch(path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': admin.nonce, 'Content-Type': 'application/json' },
			body: JSON.stringify(body || {}),
		});
		const data = await response.json().catch(() => null);
		if (!response.ok || !data) {
			throw new Error((data && data.message) || t.error);
		}
		return data;
	}

	/* ------------------------------------------------------------------ */
	/* Chargement d'une page en mode sonde                                 */
	/* ------------------------------------------------------------------ */

	function probeUrl(url, mode, keep) {
		const address = new URL(url, window.location.href);
		address.searchParams.set(session.param, session.token);
		address.searchParams.set(session.paramMode, mode);
		if (keep.length > 0) {
			address.searchParams.set(session.paramKeep, keep.join(','));
		}
		if (session.bare) {
			address.searchParams.set(session.paramBare, '1');
		}
		return address.toString();
	}

	/**
	 * Affiche la page dans un cadre (réduit à l'écran, à sa taille réelle pour
	 * la page) puis relève son état, sans aucun geste.
	 */
	function capture(url, viewport, mode, keep) {
		if (stopped) {
			return Promise.reject(new Stopped());
		}

		const scale = 260 / viewport.height;
		const box = document.createElement('div');
		box.className = 'cel-assistant-frame';
		box.style.width = Math.round(viewport.width * scale) + 'px';
		box.style.height = Math.round(viewport.height * scale) + 'px';

		const frame = document.createElement('iframe');
		frame.width = String(viewport.width);
		frame.height = String(viewport.height);
		frame.style.transform = 'scale(' + scale + ')';
		frame.setAttribute('aria-hidden', 'true');
		frame.tabIndex = -1;
		box.appendChild(frame);
		stage.replaceChildren(box);

		return new Promise((resolve, reject) => {
			const timer = setTimeout(() => reject(new Error(t.timeout)), LOAD_TIMEOUT);

			frame.addEventListener('load', async () => {
				clearTimeout(timer);
				let doc = null;
				try {
					doc = frame.contentDocument;
				} catch (e) {
					doc = null;
				}
				if (!doc || !doc.body) {
					reject(new Error(t.noFrame));
					return;
				}
				const win = frame.contentWindow;
				if (!win.__celerisProbe || win.__celerisProbe.mode !== mode) {
					reject(new Error(t.noProbe));
					return;
				}
				try {
					await Promise.race([doc.fonts ? doc.fonts.ready : Promise.resolve(), wait(3000)]);
				} catch (e) {
					// Polices indisponibles : la comparaison reste possible.
				}
				await wait(SETTLE);
				if (stopped) {
					reject(new Stopped());
					return;
				}
				try {
					resolve(snapshot(doc, win));
				} catch (error) {
					reject(error);
				}
			}, { once: true });

			frame.src = probeUrl(url, mode, keep);
		});
	}

	/** Chemin stable d'un élément dans la page (balise et rang parmi ses semblables). */
	function pathOf(element, body) {
		const parts = [];
		let node = element;
		while (node && node !== body) {
			let rank = 1;
			let sibling = node;
			while ((sibling = sibling.previousElementSibling)) {
				if (sibling.tagName === node.tagName) {
					rank++;
				}
			}
			parts.push(node.tagName.toLowerCase() + ':' + rank);
			node = node.parentElement;
		}
		return parts.reverse().join('>');
	}

	/** Description lisible d'un élément (balise, identifiant ou classe, début du texte). */
	function describe(element) {
		let label = element.tagName.toLowerCase();
		if (element.id) {
			label += '#' + element.id;
		} else if (typeof element.className === 'string' && element.className.trim() !== '') {
			label += '.' + element.className.trim().split(/\s+/)[0];
		}
		const text = (element.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 40);
		return text ? label + ' « ' + text + ' »' : label;
	}

	/** Éléments de contenu du haut de la page (textes, images, fonds, champs) et leur état. */
	function snapshot(doc, win) {
		const width = win.innerWidth;
		const limit = win.innerHeight * DEPTH;
		const opacity = new Map();
		const opacityOf = (element) => {
			if (!element || element === doc.documentElement) {
				return 1;
			}
			if (!opacity.has(element)) {
				const own = parseFloat(win.getComputedStyle(element).opacity);
				opacity.set(element, (isNaN(own) ? 1 : own) * opacityOf(element.parentElement));
			}
			return opacity.get(element);
		};

		const items = new Map();
		for (const element of doc.body.getElementsByTagName('*')) {
			if (SKIP.has(element.tagName) || (element.ownerSVGElement && element.tagName.toLowerCase() !== 'svg')) {
				continue;
			}
			const rect = element.getBoundingClientRect();
			if (rect.bottom <= 0 || rect.top >= limit || rect.right <= 0 || rect.left >= width) {
				continue;
			}
			const style = win.getComputedStyle(element);
			const hasText = Array.from(element.childNodes).some((node) => node.nodeType === 3 && node.textContent.trim() !== '');
			const hasBackground = style.backgroundImage && style.backgroundImage !== 'none';
			if (!hasText && !hasBackground && !MEDIA.has(element.tagName)) {
				continue;
			}
			const visible = style.display !== 'none' && style.visibility !== 'hidden' && rect.width > 1 && rect.height > 1 && opacityOf(element) > 0.05;
			items.set(pathOf(element, doc.body), {
				visible,
				x: Math.round(rect.left),
				y: Math.round(rect.top),
				w: Math.round(rect.width),
				h: Math.round(rect.height),
				label: describe(element),
			});
		}

		const scripts = new Map();
		for (const script of doc.querySelectorAll('script[data-celeris-probe]')) {
			scripts.set(script.getAttribute('data-celeris-probe'), script.getAttribute('data-celeris-probe-keyword') || '');
		}

		return {
			items,
			scripts,
			errors: Array.from(new Set((win.__celerisProbe.errors || []).map(String))),
			area: width * limit,
			width,
			limit,
		};
	}

	/** Différences entre la référence et une page testée (éléments instables ignorés). */
	function compare(reference, test, ignored) {
		const differences = [];
		let area = 0;
		const add = (kind, item) => {
			const w = Math.max(0, Math.min(item.x + item.w, reference.width) - Math.max(item.x, 0));
			const h = Math.max(0, Math.min(item.y + item.h, reference.limit) - Math.max(item.y, 0));
			area += Math.max(w * h, 100);
			differences.push({ kind, label: item.label });
		};

		for (const [path, before] of reference.items) {
			if (ignored.paths.has(path)) {
				continue;
			}
			const after = test.items.get(path);
			if (before.visible && (!after || !after.visible)) {
				add('hidden', before);
			} else if (!before.visible && after && after.visible) {
				add('shown', after);
			} else if (before.visible && after && (Math.abs(before.x - after.x) > TOLERANCE || Math.abs(before.y - after.y) > TOLERANCE || Math.abs(before.w - after.w) > TOLERANCE || Math.abs(before.h - after.h) > TOLERANCE)) {
				add('moved', before);
			}
		}
		for (const [path, after] of test.items) {
			if (after.visible && !reference.items.has(path) && !ignored.paths.has(path)) {
				add('shown', after);
			}
		}

		const errors = test.errors.filter((error) => !reference.errors.includes(error) && !ignored.errors.has(error));
		const score = area / reference.area;

		return { ok: score < MAX_DIFFERENCE && errors.length === 0, score, differences, errors };
	}

	/** Chemins et erreurs qui diffèrent d'un chargement à l'autre sans changer de réglage. */
	function unstable(reference, other, ignored) {
		const result = compare(reference, other, { paths: new Set(), errors: new Set() });
		for (const [path, before] of reference.items) {
			const after = other.items.get(path);
			if (!after || after.visible !== before.visible || Math.abs(before.x - after.x) > TOLERANCE || Math.abs(before.y - after.y) > TOLERANCE || Math.abs(before.w - after.w) > TOLERANCE || Math.abs(before.h - after.h) > TOLERANCE) {
				ignored.paths.add(path);
			}
		}
		for (const path of other.items.keys()) {
			if (!reference.items.has(path)) {
				ignored.paths.add(path);
			}
		}
		result.errors.forEach((error) => ignored.errors.add(error));
	}

	/**
	 * Plus petit groupe de scripts à garder non retardés pour que la page
	 * s'affiche comme la référence. Les scripts sont pris dans l'ordre de la
	 * page : on cherche par dichotomie le plus court début de liste qui suffit ;
	 * son dernier script est nécessaire, les suivants ne le sont pas. On
	 * recommence sur ceux qui le précèdent, ce script gardé, jusqu'à ce que
	 * les scripts trouvés suffisent seuls. Environ log2(n) essais par script trouvé.
	 *
	 * @param {string[]} candidates Scripts retardés, dans l'ordre de la page ;
	 *                              les garder tous suffit (vérifié avant).
	 */
	async function minimize(candidates, passes) {
		const needed = [];
		let remaining = candidates.slice();

		while (remaining.length > 0 && !(await passes(needed))) {
			let low = 0;
			let high = remaining.length - 1;
			while (low < high) {
				const middle = Math.floor((low + high) / 2);
				if (await passes(needed.concat(remaining.slice(0, middle + 1)))) {
					high = middle;
				} else {
					low = middle + 1;
				}
			}
			needed.push(remaining[low]);
			remaining = remaining.slice(0, low);
		}

		return needed;
	}

	/* ------------------------------------------------------------------ */
	/* Analyse                                                             */
	/* ------------------------------------------------------------------ */

	function describeResult(comparison) {
		const lines = [];
		const seen = new Set();
		for (const difference of comparison.differences) {
			const line = fmt(t[difference.kind], difference.label);
			if (!seen.has(line)) {
				seen.add(line);
				lines.push(line);
			}
		}
		comparison.errors.forEach((error) => lines.push(fmt(t.jsError, error)));
		return lines;
	}

	async function analyzePage(url, index, total, found, keywords) {
		const page = { url, status: 'ok', details: [], keywords: [] };

		for (const [position, viewport] of VIEWPORTS.entries()) {
			const device = t[viewport.name];
			const step = (text) => {
				status.textContent = fmt(t.progress, index + 1, total, device, text);
			};
			setProgress((index + position / VIEWPORTS.length) / total);

			step(t.stepRef);
			const reference = await capture(url, viewport, 'ref', []);
			const ignored = { paths: new Set(), errors: new Set() };
			unstable(reference, await capture(url, viewport, 'ref', []), ignored);

			step(t.stepDelay);
			const base = Array.from(found);
			const delayed = await capture(url, viewport, 'delay', base);
			const candidates = Array.from(delayed.scripts.keys());
			delayed.scripts.forEach((keyword, hash) => keywords.set(hash, keyword));

			if (candidates.length === 0) {
				page.details.push(device + ' : ' + t.pageNoScript);
				continue;
			}

			let first = compare(reference, delayed, ignored);
			if (first.ok) {
				page.details.push(device + ' : ' + t.pageOk);
				continue;
			}

			// Tous les scripts gardés : ce qui diffère encore ne vient pas du retardement.
			const all = await capture(url, viewport, 'delay', base.concat(candidates));
			unstable(reference, all, ignored);
			first = compare(reference, delayed, ignored);
			if (first.ok) {
				page.details.push(device + ' : ' + t.pageUnsolved);
				continue;
			}

			// Même ensemble de scripts gardés : résultat déjà connu.
			let tests = 0;
			const known = new Map([['', false], [candidates.slice().sort().join(','), true]]);
			const kept = await minimize(candidates, async (subset) => {
				const key = subset.slice().sort().join(',');
				if (!known.has(key)) {
					tests++;
					step(fmt(t.stepSearch, tests));
					known.set(key, compare(reference, await capture(url, viewport, 'delay', base.concat(subset)), ignored).ok);
				}
				return known.get(key);
			});

			page.status = 'found';
			const lines = describeResult(first);
			page.details.push(device + ' : ' + fmt(t.differences, lines.length));
			lines.slice(0, 6).forEach((line) => page.details.push('• ' + line));
			if (lines.length > 6) {
				page.details.push('• …');
			}
			kept.forEach((hash) => {
				found.add(hash);
				const keyword = keywords.get(hash);
				if (keyword && !page.keywords.includes(keyword)) {
					page.keywords.push(keyword);
				}
			});
		}

		return page;
	}

	function setProgress(fraction) {
		progress.hidden = false;
		bar.style.width = Math.round(Math.min(1, Math.max(0, fraction)) * 100) + '%';
	}

	/** Pages cochées puis adresses saisies, sans doublon, 20 au plus. */
	function urlsToAnalyze() {
		const home = new URL(session ? session.home : window.location.origin);
		const urls = [];
		const notes = [];
		const labels = new Map();
		root.querySelectorAll('[data-assistant-page]:checked').forEach((box) => {
			const address = new URL(box.value, home);
			// Même contrôle que les adresses saisies : le jeton d'analyse est transmis dans l'adresse.
			if (address.host !== home.host || address.username !== '' || address.password !== '') {
				notes.push(fmt(t.foreign, box.value));
				return;
			}
			address.hash = '';
			// Même protocole que le site : le jeton d'analyse ne part jamais en clair (http).
			address.protocol = home.protocol;
			if (!urls.includes(address.toString())) {
				urls.push(address.toString());
				labels.set(address.toString(), box.dataset.label || '');
			}
		});
		for (const line of $('[data-assistant-urls]').value.split(/\r?\n/)) {
			const value = line.trim();
			if (value === '') {
				continue;
			}
			let address;
			try {
				address = new URL(value, home);
			} catch (e) {
				notes.push(fmt(t.foreign, value));
				continue;
			}
			if (address.host !== home.host || address.username !== '' || address.password !== '') {
				notes.push(fmt(t.foreign, value));
				continue;
			}
			address.hash = '';
			address.protocol = home.protocol;
			if (!urls.includes(address.toString())) {
				urls.push(address.toString());
			}
		}
		if (urls.length > MAX_PAGES) {
			notes.push(fmt(t.tooMany, MAX_PAGES));
		}
		return { urls: urls.slice(0, MAX_PAGES), notes, labels };
	}

	/** Nombre de pages choisies et durée estimée. */
	function updateEstimate() {
		if (!estimate) {
			return;
		}
		const count = Math.min(MAX_PAGES, urlsToAnalyze().urls.length);
		estimate.textContent = count === 0 ? t.noUrl : fmt(t.estimate, count, Math.max(1, Math.round(count * SECONDS_PER_PAGE / 60)));
	}

	function element(tag, className, text) {
		const node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (text !== undefined) {
			node.textContent = text;
		}
		return node;
	}

	function showResult(pages, keywords, notes) {
		result.replaceChildren();
		result.hidden = false;

		notes.forEach((note) => result.appendChild(element('p', 'description', note)));

		for (const page of pages) {
			const details = element('details', 'cel-assistant-page is-' + page.status);
			details.open = page.status !== 'ok';
			const summary = element('summary');
			const icon = { ok: 'yes-alt', found: 'warning', error: 'dismiss' }[page.status] || 'yes-alt';
			summary.appendChild(element('span', 'dashicons dashicons-' + icon));
			summary.appendChild(element('strong', '', page.label || new URL(page.url).pathname));
			summary.appendChild(element('span', 'cel-assistant-verdict', ' — ' + ({
				ok: t.verdictOk,
				found: fmt(t.verdictFound, page.keywords.length),
				error: t.verdictError,
			}[page.status] || '')));
			details.appendChild(summary);
			details.appendChild(element('p', 'cel-assistant-url', page.url));
			page.details.forEach((line) => details.appendChild(element('p', line.startsWith('• ') ? 'description cel-assistant-diff' : 'description', line)));
			if (page.keywords.length > 0) {
				const chips = element('p', 'cel-chips');
				chips.appendChild(element('span', '', t.pageFound));
				page.keywords.forEach((keyword) => chips.appendChild(element('code', '', keyword)));
				details.appendChild(chips);
			}
			result.appendChild(details);
		}

		const analyzed = pages.filter((page) => page.status !== 'error');
		if (analyzed.length === 0) {
			return;
		}

		if (keywords.length === 0) {
			// Rien à garder hors du retardement : rien à enregistrer.
			result.appendChild(element('p', 'cel-assistant-summary', t.nothing));
			// Toutes les pages identiques avec les recettes activées : elles sont notées comme contrôlées sur ce site.
			if (analyzed.every((page) => page.status === 'ok')) {
				api('/assistant/checked', { bare: session.bare }).catch(() => {});
			}
			return;
		}

		const chips = element('p', 'cel-chips cel-assistant-summary');
		chips.appendChild(element('span', '', t.proposal));
		keywords.forEach((keyword) => chips.appendChild(element('code', '', keyword)));
		result.appendChild(chips);
		result.appendChild(element('p', 'description', t.nextSteps));

		const save = element('button', 'button button-primary', t.save);
		save.type = 'button';
		save.addEventListener('click', async () => {
			save.disabled = true;
			try {
				await api('/assistant/save', { keywords, report: { pages }, bare: session.bare });
				window.location.hash = 'compat';
				window.location.reload();
			} catch (error) {
				status.textContent = error.message;
				save.disabled = false;
			}
		});
		result.appendChild(element('p')).appendChild(save);
	}

	async function run() {
		stopped = false;
		runButton.disabled = true;
		stopButton.hidden = false;
		result.hidden = true;
		stage.hidden = false;

		try {
			session = await api('/assistant/start');
			session.bare = !!(root.querySelector('[data-assistant-bare]') || {}).checked;
			const { urls, notes, labels } = urlsToAnalyze();
			if (urls.length === 0) {
				status.textContent = t.noUrl;
				return;
			}

			found = new Set();
			keywords = new Map();
			pages = [];
			setProgress(0);

			for (let index = 0; index < urls.length; index++) {
				try {
					const page = await analyzePage(urls[index], index, urls.length, found, keywords);
					page.label = labels.get(urls[index]) || '';
					pages.push(page);
				} catch (error) {
					if (error instanceof Stopped) {
						throw error;
					}
					pages.push({ url: urls[index], label: labels.get(urls[index]) || '', status: 'error', details: [fmt(t.pageError, error.message)], keywords: [] });
				}
			}

			setProgress(1);
			status.textContent = t.done;
			showResult(pages, Array.from(found).map((hash) => keywords.get(hash)).filter(Boolean), notes);
		} catch (error) {
			if (error instanceof Stopped) {
				// Pages déjà analysées : leur résultat reste utilisable.
				status.textContent = t.stopped;
				if (pages.length > 0) {
					showResult(pages, Array.from(found).map((hash) => keywords.get(hash)).filter(Boolean), []);
				}
			} else {
				status.textContent = error.message;
			}
		} finally {
			// Plus aucune page à charger : le jeton d'analyse est retiré, quelle que soit l'issue.
			if (session) {
				api('/assistant/end').catch(() => {});
			}
			progress.hidden = true;
			runButton.disabled = false;
			stopButton.hidden = true;
			stage.hidden = true;
			stage.replaceChildren();
		}
	}

	runButton.addEventListener('click', run);
	root.addEventListener('change', updateEstimate);
	root.addEventListener('input', updateEstimate);
	updateEstimate();
	stopButton.addEventListener('click', () => {
		stopped = true;
	});

	const deleteButton = document.querySelector('[data-assistant-delete]');
	if (deleteButton) {
		deleteButton.addEventListener('click', async () => {
			if (!window.confirm(t.confirmDelete)) {
				return;
			}
			try {
				await api('/assistant/delete');
				window.location.hash = 'compat';
				window.location.reload();
			} catch (error) {
				window.alert(error.message);
			}
		});
	}

	// Ajouts conservés des recettes retirées du catalogue.
	const keptButton = document.querySelector('[data-kept-delete]');
	if (keptButton) {
		keptButton.addEventListener('click', async () => {
			if (!window.confirm(t.confirmDeleteKept)) {
				return;
			}
			try {
				await api('/recipes/kept/delete');
				window.location.hash = 'compat';
				window.location.reload();
			} catch (error) {
				window.alert(error.message);
			}
		});
	}
})();
