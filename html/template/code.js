'use strict';

(function () {
	const DATA = JSON.parse(document.getElementById('app-data').textContent);
	const routers = DATA.routers || {};
	const config = DATA.config || {};
	const DEBUG = Boolean(config.debug);
	const CONCURRENCY = 6; // recherches de favicon simultanées

	const main = document.getElementById('main');
	const refreshButton = document.getElementById('refresh');
	const progress = document.getElementById('progress');
	const search = document.getElementById('search');
	const noResults = document.createElement('p');
	const cardsById = new Map(); // un routeur peut apparaître dans plusieurs catégories
	let busy = false;

	/* ---------- utilitaires ---------- */

	function el(tag, className, text) {
		const node = document.createElement(tag);
		if (className) node.className = className;
		if (text !== undefined && text !== null) node.textContent = text;
		return node;
	}

	function hashHue(text) {
		let hash = 0;
		for (const char of text) hash = (hash * 31 + char.codePointAt(0)) >>> 0;
		return hash % 360;
	}

	// couleur de texte lisible (noir ou blanc) sur un fond #rgb / #rrggbb
	function readableOn(color) {
		const match = /^#?([\da-f]{3}|[\da-f]{6})$/i.exec(color || '');
		if (!match) return '#ffffff';
		const hex = match[1].length === 3 ? match[1].replace(/./g, '$&$&') : match[1];
		const [r, g, b] = [0, 2, 4]
			.map((i) => parseInt(hex.slice(i, i + 2), 16) / 255)
			.map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
		return 0.2126 * r + 0.7152 * g + 0.0722 * b > 0.179 ? '#111111' : '#ffffff';
	}

	// texte comparable : minuscules, sans accents
	function normalize(text) {
		return String(text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
	}

	function displayUrl(url) {
		try {
			const parsed = new URL(url);
			return (parsed.host + parsed.pathname).replace(/\/$/, '');
		} catch (error) {
			return url || '';
		}
	}

	/* ---------- cartes ---------- */

	function setIcon(card, src) {
		const holder = card.querySelector('.card__icon');
		const img = el('img');
		img.alt = '';
		img.decoding = 'async';
		// on ne remplace l'initiale qu'une fois l'image chargée (pas d'icône cassée)
		img.addEventListener('load', () => {
			holder.querySelectorAll('img').forEach((old) => old.remove());
			holder.append(img);
			holder.classList.add('has-image');
		});
		img.src = src;
	}

	function createCard(id, router) {
		const linkable = Boolean(router.up && router.url);
		const card = el(linkable ? 'a' : 'div', 'card');
		card.dataset.router = id;
		card.dataset.search = normalize(`${router.name} ${displayUrl(router.url)}`);
		if (linkable) {
			card.href = router.url;
			card.title = router.url;
		} else {
			card.classList.add('card--down');
			card.title = 'Aucun service disponible pour cette route';
			card.append(el('span', 'card__badge', 'Hors ligne'));
		}

		const icon = el('span', 'card__icon');
		const monogram = el('span', 'card__monogram', (router.name || '?').charAt(0).toUpperCase());
		monogram.style.setProperty('--hue', hashHue(router.name || id));
		monogram.setAttribute('aria-hidden', 'true');
		icon.append(monogram);
		card.append(icon, el('span', 'card__name', router.name));
		if (router.favicon) setIcon(card, router.favicon);

		if (!cardsById.has(id)) cardsById.set(id, []);
		cardsById.get(id).push(card);
		return card;
	}

	/* ---------- catégories ---------- */

	function createCategory(name, category, ids) {
		const section = el('section', 'category');
		if (category.color) {
			section.style.setProperty('--accent', category.color);
			section.style.setProperty('--on-accent', readableOn(category.color));
		}
		section.style.setProperty('--count', String(Math.max(ids.length, 1)));

		const header = el('header', 'category__header');
		const badge = el('span', 'category__icon');
		badge.setAttribute('aria-hidden', 'true');
		if (category.icon) badge.append(el('i', category.icon));
		else badge.classList.add('category__icon--dot');
		const count = el('span', 'category__count', String(ids.length));
		count.title = `${ids.length} service(s)`;
		header.append(badge, el('h2', 'category__title', name), count);
		section.append(header);
		if (category.description) section.append(el('p', 'category__desc', category.description));

		const grid = el('div', 'cards');
		ids.forEach((id) => grid.append(createCard(id, routers[id])));
		if (!ids.length) grid.append(el('p', 'cards__empty', 'Aucun service disponible'));
		section.append(grid);
		return section;
	}

	function buildPage() {
		(DATA.errors || []).forEach((message) => main.append(el('p', 'alert', message)));
		noResults.className = 'empty';
		noResults.textContent = 'Aucun service ne correspond à la recherche.';
		noResults.hidden = true;
		main.append(noResults);
		const ids = Object.keys(routers);
		if (!ids.length) {
			main.append(el('p', 'empty', 'Aucun service à afficher.'));
			return;
		}
		if (!config.enableCategories) {
			const grid = el('div', 'cards cards--flat');
			ids.forEach((id) => grid.append(createCard(id, routers[id])));
			main.append(grid);
			return;
		}

		const categories = config.categories || {};
		const wrapper = el('div', 'categories');
		const classified = new Set();
		Object.entries(categories.categories || {}).forEach(([name, category]) => {
			const members = (category.routers || []).filter((id) => id in routers);
			members.forEach((id) => classified.add(id));
			if (members.length || category.showIfNoRouter !== false) {
				wrapper.append(createCategory(name, category, members));
			}
		});
		const unclassified = categories.unclassified || {};
		const others = ids.filter((id) => !classified.has(id));
		if (others.length || unclassified.showIfNoRouter !== false) {
			wrapper.append(createCategory(unclassified.name || 'Autres', unclassified, others));
		}
		main.append(wrapper);
	}

	/* ---------- recherche ---------- */

	// masque les cartes qui ne contiennent pas tous les mots saisis, et les catégories vides
	function applyFilter() {
		const terms = normalize(search.value).split(/\s+/).filter(Boolean);
		let visible = 0;
		main.querySelectorAll('.card').forEach((card) => {
			card.hidden = !terms.every((term) => card.dataset.search.includes(term));
			if (!card.hidden) visible++;
		});
		main.querySelectorAll('.category').forEach((section) => {
			const cards = section.querySelectorAll('.card');
			const shown = section.querySelectorAll('.card:not([hidden])').length;
			section.hidden = terms.length > 0 && shown === 0;
			// le panneau se redimensionne sur les cartes affichées
			section.style.setProperty('--count', String(Math.max(terms.length ? shown : cards.length, 1)));
			section.querySelector('.category__count').textContent = terms.length ? `${shown}/${cards.length}` : String(cards.length);
		});
		noResults.hidden = !(terms.length && visible === 0);
	}

	search.addEventListener('input', applyFilter);
	search.addEventListener('keydown', (event) => {
		if (event.key === 'Escape') {
			search.value = '';
			applyFilter();
			search.blur();
		} else if (event.key === 'Enter') {
			// ouvre le premier service affiché (Ctrl/Cmd + Entrée : nouvel onglet)
			const first = main.querySelector('a.card:not([hidden])');
			if (!first) return;
			if (event.ctrlKey || event.metaKey) window.open(first.href, '_blank', 'noopener');
			else window.location.href = first.href;
		}
	});
	document.addEventListener('keydown', (event) => {
		const typing = event.target instanceof HTMLElement && event.target.matches('input, textarea, select, [contenteditable]');
		if (event.key === '/' && !typing && !event.ctrlKey && !event.metaKey && !event.altKey) {
			event.preventDefault();
			search.focus();
		}
	});

	/* ---------- favicons ---------- */

	function setBusy(state, done, total) {
		busy = state;
		refreshButton.disabled = state;
		refreshButton.classList.toggle('is-busy', state);
		progress.hidden = !state;
		progress.textContent = state ? `Icônes ${done}/${total}` : '';
	}

	// interroge favicon.php pour chaque routeur, CONCURRENCY requêtes à la fois
	async function fetchFavicons(ids, force) {
		if (busy || !ids.length) return;
		let next = 0;
		let done = 0;
		setBusy(true, done, ids.length);

		async function worker() {
			while (next < ids.length) {
				const id = ids[next++];
				const cards = cardsById.get(id) || [];
				cards.forEach((card) => card.classList.add('is-loading'));
				try {
					const response = await fetch(`favicon.php?router=${encodeURIComponent(id)}${force ? '&force=1' : ''}`, { cache: 'no-store' });
					if (!response.ok) throw new Error(`HTTP ${response.status}`);
					const json = await response.json();
					if (DEBUG) console.log('favicon', id, json);
					if (json.favicon) cards.forEach((card) => setIcon(card, json.favicon));
				} catch (error) {
					console.error(`favicon ${id} :`, error);
				} finally {
					cards.forEach((card) => card.classList.remove('is-loading'));
					setBusy(true, ++done, ids.length);
				}
			}
		}

		await Promise.all(Array.from({ length: Math.min(CONCURRENCY, ids.length) }, worker));
		setBusy(false);
	}

	refreshButton.addEventListener('click', () => {
		fetchFavicons(Object.keys(routers).filter((id) => routers[id].up), true);
	});

	if (DEBUG) console.log('routers', routers);
	buildPage();
	// recherche pré-remplie depuis l'URL (?q=...), utilisable comme moteur de recherche du navigateur
	const initialQuery = new URLSearchParams(window.location.search).get('q');
	if (initialQuery) {
		search.value = initialQuery;
		applyFilter();
	}
	fetchFavicons(Object.keys(routers).filter((id) => routers[id].faviconPending), false);
})();
