/**
 * Copies WebP des images existantes (section Médias) : état, conversion
 * pendant que l'écran est ouvert, suppression des copies.
 */
(() => {
	'use strict';

	const admin = window.celerisAdmin;
	const t = (window.celerisImages || {}).i18n;
	const box = document.querySelector('[data-webp]');
	if (!admin || !t || !box) {
		return;
	}

	const toggle = document.querySelector('input[data-setting="image_webp_existing"]');
	const state = box.querySelector('[data-webp-state]');
	const server = box.querySelector('[data-webp-server]');
	const runButton = box.querySelector('[data-webp-run]');
	const deleteButton = box.querySelector('[data-webp-delete]');
	let running = false;

	const fmt = (text, ...values) => {
		let index = 0;
		return text.replace(/%(\d+\$)?[sd]/g, (match, position) => String(values[position ? parseInt(position, 10) - 1 : index++] ?? ''));
	};
	const size = (bytes) => bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' Mo' : Math.round(bytes / 1024) + ' Ko';
	const number = (value) => Number(value).toLocaleString(document.documentElement.lang || undefined);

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

	async function api(path, method = 'GET') {
		const response = await restFetch(path, {
			method,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': admin.nonce },
		});
		const data = await response.json().catch(() => null);
		if (!response.ok || !data) {
			throw new Error((data && data.message) || t.error);
		}
		return data;
	}

	function render(status) {
		box.hidden = !status.enabled && status.converted === 0;
		runButton.hidden = !status.enabled || status.converted + status.skipped >= status.total;
		deleteButton.hidden = status.converted === 0;

		if (!status.supported) {
			state.textContent = t.unsupported;
			server.textContent = '';
			return;
		}
		if (status.total === 0) {
			state.textContent = t.noImage;
		} else {
			let text = fmt(t.state, number(status.converted), number(status.total), size(Math.max(0, status.original_bytes - status.copy_bytes)));
			if (status.skipped > 0) {
				text += ' ' + fmt(t.skipped, number(status.skipped));
			}
			if (running) {
				text += ' ' + t.running;
			}
			state.textContent = text;
		}

		if (status.server === null) {
			return;
		}
		const check = status.server || {};
		if (!check.tested) {
			server.textContent = status.enabled ? t.notChecked : '';
		} else {
			server.textContent = check.ok ? t.serverOk : fmt(t.serverKo, check.webp_type || '?', check.jpeg_type || '?');
		}
		server.classList.toggle('cel-ko', !!check.tested && !check.ok);
	}

	async function refresh() {
		try {
			render(await api('/webp'));
		} catch (error) {
			state.textContent = error.message;
		}
	}

	async function run() {
		if (running) {
			return;
		}
		running = true;
		runButton.disabled = true;
		try {
			// Lots de 12 secondes tant que l'écran est ouvert et qu'il reste des images.
			let status;
			do {
				status = await api('/webp/run', 'POST');
				if (!status.batch.finished) {
					render(status);
				}
			} while (!status.batch.finished && document.body.contains(box));
			running = false;
			render(status);
			state.textContent += ' ' + t.finished;
		} catch (error) {
			state.textContent = error.message;
		} finally {
			running = false;
			runButton.disabled = false;
		}
	}

	runButton.addEventListener('click', run);
	deleteButton.addEventListener('click', async () => {
		if (!window.confirm(t.confirmDelete)) {
			return;
		}
		try {
			render(await api('/webp/delete', 'POST'));
		} catch (error) {
			state.textContent = error.message;
		}
	});

	// État lu à l'ouverture, puis après chaque enregistrement du réglage.
	refresh();
	if (toggle) {
		toggle.addEventListener('change', () => setTimeout(refresh, 4000));
	}
})();
