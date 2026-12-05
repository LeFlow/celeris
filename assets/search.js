/**
 * Recherche dans l'écran de Celeris (champ de l'en-tête).
 *
 * L'index est construit à partir de l'écran lui-même, au premier usage :
 * titres des sections, titre et description de chaque réglage, sous-titres
 * des cartes (avec le texte qui les suit). Rien n'est envoyé au serveur.
 * Recherche sans accents ni majuscules ; tous les mots doivent être trouvés.
 */
(() => {
	'use strict';

	const app = document.getElementById('celeris-app');
	const input = app && app.querySelector('[data-search]');
	const list = app && app.querySelector('[data-search-results]');
	const t = (window.celerisSearch || {}).i18n || {};
	if (!input || !list) {
		return;
	}

	const MAX_RESULTS = 8;

	/**
	 * Équivalences courantes (termes anglais ou techniques → mots de l'écran).
	 * Ajoutées à la recherche, sans remplacer le mot saisi.
	 */
	const SYNONYMS = {
		lazyload: 'chargement differe', lazy: 'chargement differe', defer: 'differer', delay: 'retarder', minify: 'minifier',
		preload: 'precharg', rucss: 'css inutilise', unused: 'inutilise', font: 'police', fonts: 'polices',
		image: 'image', images: 'images', cron: 'planifie', expire: 'duree de vie', ttl: 'duree de vie',
		mobile: 'mobile', recipe: 'recette', recipes: 'recettes', exclusion: 'exclu', cookie: 'cookie',
		purge: 'vider', clear: 'vider', header: 'en-tete', headers: 'en-tetes', database: 'base',
	};

	const normalize = (text) => String(text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/\s+/g, ' ').trim();
	const textOf = (node) => (node ? node.textContent.replace(/\s+/g, ' ').trim() : '');

	let index = null;
	let results = [];
	let active = -1;

	/** Entrées recherchables, lues dans l'écran. */
	function build() {
		const entries = [];

		app.querySelectorAll('[data-section]').forEach((section) => {
			const id = section.dataset.section;
			const sectionTitle = textOf(section.querySelector('.cel-section-title'));
			const navText = textOf(app.querySelector('[data-nav="' + id + '"] small'));

			entries.push({
				section: id,
				sectionTitle,
				title: sectionTitle,
				text: [textOf(section.querySelector('.cel-section-description')), navText].filter((value, position, all) => value && all.indexOf(value) === position).join(' · '),
				target: section,
				isSection: true,
			});

			// Réglages : titre et description.
			section.querySelectorAll('.cel-field').forEach((field) => {
				const title = textOf(field.querySelector('.cel-field-title')) || textOf(field.querySelector('strong'));
				if (!title) {
					return;
				}
				entries.push({
					section: id,
					sectionTitle,
					title,
					text: textOf(field.querySelector('.cel-field-text')).replace(title, ''),
					target: field,
				});
			});

			// Sous-titres des cartes (assistant, modules, recettes…), avec la carte qui suit.
			section.querySelectorAll('.cel-subtitle').forEach((subtitle) => {
				const card = subtitle.nextElementSibling;
				entries.push({
					section: id,
					sectionTitle,
					title: textOf(subtitle),
					text: card && card.classList.contains('cel-card') && !card.querySelector('.cel-field') ? textOf(card).slice(0, 600) : '',
					target: subtitle,
				});
			});
		});

		entries.forEach((entry) => {
			entry.normTitle = normalize(entry.title);
			entry.normSection = normalize(entry.sectionTitle);
			entry.normText = normalize(entry.text);
		});

		return entries;
	}

	/** Mots recherchés : chacun doit être trouvé (lui ou son équivalent). */
	function terms(query) {
		return normalize(query).split(' ').filter((word) => word.length > 0).map((word) => {
			const alternatives = [word];
			if (SYNONYMS[word] && SYNONYMS[word] !== word) {
				alternatives.push(SYNONYMS[word]);
			}
			return alternatives;
		});
	}

	function score(entry, words) {
		let total = 0;
		for (const alternatives of words) {
			let best = 0;
			for (const word of alternatives) {
				if (entry.normTitle.includes(word)) {
					best = Math.max(best, (' ' + entry.normTitle).includes(' ' + word) ? 12 : 8);
				} else if (entry.normSection.includes(word)) {
					best = Math.max(best, 4);
				} else if (entry.normText.includes(word)) {
					best = Math.max(best, (' ' + entry.normText).includes(' ' + word) ? 3 : 2);
				}
			}
			if (best === 0) {
				return 0;
			}
			total += best;
		}
		return total + (entry.isSection ? 1 : 0);
	}

	function search(query) {
		index = index || build();
		const words = terms(query);
		if (words.length === 0) {
			return [];
		}
		return index
			.map((entry) => ({ entry, score: score(entry, words) }))
			.filter((item) => item.score > 0)
			.sort((a, b) => b.score - a.score)
			.slice(0, MAX_RESULTS)
			.map((item) => item.entry);
	}

	/** Extrait du texte autour du premier mot trouvé, mot mis en évidence (sans HTML injecté). */
	function snippet(entry, words) {
		const source = entry.text.trim();
		if (!source) {
			return null;
		}
		const normal = normalize(source);
		let position = -1;
		let length = 0;
		for (const alternatives of words) {
			for (const word of alternatives) {
				const found = normal.indexOf(word);
				if (found !== -1 && (position === -1 || found < position)) {
					position = found;
					length = word.length;
				}
			}
		}
		const node = document.createElement('span');
		node.className = 'cel-search-snippet';
		if (position === -1 || normal.length !== source.length) {
			node.textContent = source.slice(0, 110) + (source.length > 110 ? '…' : '');
			return node;
		}
		const start = Math.max(0, position - 40);
		const end = Math.min(source.length, position + length + 70);
		const mark = document.createElement('mark');
		mark.textContent = source.slice(position, position + length);
		node.append((start > 0 ? '…' : '') + source.slice(start, position), mark, source.slice(position + length, end) + (end < source.length ? '…' : ''));
		return node;
	}

	function render(query) {
		results = search(query);
		active = results.length > 0 ? 0 : -1;
		list.replaceChildren();

		if (query.trim() === '') {
			close();
			return;
		}

		if (results.length === 0) {
			const empty = document.createElement('li');
			empty.className = 'cel-search-empty';
			empty.textContent = (t.noResult || 'No result for “%s”.').replace('%s', query.trim());
			list.appendChild(empty);
		}

		const words = terms(query);
		results.forEach((entry, position) => {
			const item = document.createElement('li');
			item.id = 'cel-search-result-' + position;
			item.className = 'cel-search-result';
			item.setAttribute('role', 'option');

			const path = document.createElement('span');
			path.className = 'cel-search-path';
			path.textContent = entry.isSection ? entry.sectionTitle : entry.sectionTitle + ' › ';
			if (!entry.isSection) {
				const title = document.createElement('strong');
				title.textContent = entry.title;
				path.appendChild(title);
			}
			item.appendChild(path);

			const extract = snippet(entry, words);
			if (extract) {
				item.appendChild(extract);
			}

			item.addEventListener('mousedown', (event) => {
				event.preventDefault();
				open(entry);
			});
			list.appendChild(item);
		});

		list.hidden = false;
		input.setAttribute('aria-expanded', 'true');
		highlight();
	}

	function highlight() {
		Array.from(list.children).forEach((item, position) => {
			const selected = position === active && item.classList.contains('cel-search-result');
			item.classList.toggle('is-active', selected);
			item.setAttribute('aria-selected', selected ? 'true' : 'false');
			if (selected) {
				input.setAttribute('aria-activedescendant', item.id);
				item.scrollIntoView({ block: 'nearest' });
			}
		});
		if (active === -1) {
			input.removeAttribute('aria-activedescendant');
		}
	}

	function close() {
		list.hidden = true;
		input.setAttribute('aria-expanded', 'false');
		input.removeAttribute('aria-activedescendant');
	}

	/** Ouvre la section du résultat et met l'élément en évidence. */
	function open(entry) {
		close();
		input.blur();

		if (location.hash.slice(1) !== entry.section) {
			location.hash = entry.section;
		}

		// Après l'affichage de la section (événement hashchange).
		setTimeout(() => {
			const target = entry.target;
			target.scrollIntoView({ behavior: 'smooth', block: entry.isSection ? 'start' : 'center' });
			if (!entry.isSection) {
				target.classList.remove('cel-search-hit');
				void target.offsetWidth; // relance l'animation
				target.classList.add('cel-search-hit');
				setTimeout(() => target.classList.remove('cel-search-hit'), 2600);
				const control = target.querySelector('input:not([type="hidden"]), select, textarea, button');
				if (control) {
					control.focus({ preventScroll: true });
				}
			}
		}, 60);
	}

	input.addEventListener('input', () => render(input.value));
	input.addEventListener('focus', () => {
		if (input.value.trim() !== '') {
			render(input.value);
		}
	});
	input.addEventListener('blur', () => setTimeout(close, 150));
	input.addEventListener('keydown', (event) => {
		if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
			if (results.length === 0) {
				return;
			}
			event.preventDefault();
			if (list.hidden) {
				render(input.value);
			}
			active = (active + (event.key === 'ArrowDown' ? 1 : -1) + results.length) % results.length;
			highlight();
		} else if (event.key === 'Enter') {
			event.preventDefault();
			if (active >= 0 && results[active]) {
				open(results[active]);
			}
		} else if (event.key === 'Escape') {
			if (!list.hidden) {
				event.preventDefault();
				close();
			} else {
				input.value = '';
			}
		}
	});

	// Raccourcis : « / » (hors champ de saisie) ou Ctrl+K / Cmd+K.
	document.addEventListener('keydown', (event) => {
		const typing = event.target instanceof HTMLElement && (event.target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(event.target.tagName));
		if ((event.key === '/' && !typing && !event.ctrlKey && !event.metaKey && !event.altKey) || ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k')) {
			event.preventDefault();
			input.focus();
			input.select();
		}
	});
})();
