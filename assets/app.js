/* Mes vinyles — interface (JavaScript natif, aucune dépendance). */
(() => {
    'use strict';

    const boot = window.__APP__ || {};
    const basePath = boot.basePath || '';
    const account = boot.user || {};
    let csrf = boot.csrf || '';
    const collectionInfo = boot.collection && typeof boot.collection === 'object' ? boot.collection : {};
    const collections = Array.isArray(boot.collections) ? boot.collections : [];
    const readOnly = collectionInfo.read_only === true || collectionInfo.can_write === false;
    const collectionId = String(collectionInfo.id || '');

    // Préférences d'affichage : le stockage local prime, sinon celles de la collection.
    const serverDisplay = (boot.settings && boot.settings.display) || {};
    const initialSort = localStorage.getItem('vinyle.sort') || sortForUi(serverDisplay.sort) || 'artist';
    // Sens naturel de chaque tri : artiste et titre croissants, ajout et valeur (du plus
    // récent au plus ancien, du plus cher au moins cher) décroissants.
    const naturalDir = { artist: 1, title: 1, year: 1, added: -1, value: -1 };
    const storedSortDir = localStorage.getItem('vinyle.sortDir')
        || (initialSort === 'value' ? localStorage.getItem('vinyle.valueDir') : '')
        || serverDisplay.sort_dir
        || '';

    const state = {
        albums: [],
        counters: { total: 0, validated: 0, pending: 0 },
        meta: null,
        settings: boot.settings || null,
        query: '',
        sort: initialSort,
        sortDir: storedSortDir === 'asc' ? 1 : storedSortDir === 'desc' ? -1 : (naturalDir[initialSort] || 1),
        view: localStorage.getItem('vinyle.view') || serverDisplay.view || 'grid',
        pendingOnly: false,
        owner: '',
        unvaluedOnly: false,
        coverSize: Number(localStorage.getItem('vinyle.coverSize')) || Number(serverDisplay.cover_size) || 150,
        selecting: false,
        selected: new Set(),
        importId: null,
        busy: false,
    };

    const collator = new Intl.Collator('fr', { sensitivity: 'base', numeric: true });
    const money = new Intl.NumberFormat('fr-FR', {
        style: 'currency', currency: 'USD', maximumFractionDigits: 5,
    });
    const number = new Intl.NumberFormat('fr-FR');
    const dateFormat = new Intl.DateTimeFormat('fr-FR', { dateStyle: 'medium' });

    // --- Utilitaires --------------------------------------------------------

    const $ = (selector, root = document) => root.querySelector(selector);

    function esc(value) {
        return String(value ?? '').replace(/[&<>"']/g, (c) => (
            { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
        ));
    }

    function normalize(value) {
        return String(value ?? '')
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLowerCase()
            .replace(/\s+/g, ' ')
            .trim();
    }

    function coverUrl(album, kind = 'cover') {
        const name = album.media ? album.media[kind] : null;
        if (!name) return '';
        const folder = kind === 'thumb' ? 'thumbs' : 'covers';
        return `${basePath}/media/${folder}/${encodeURIComponent(name)}`;
    }

    function formatDate(value) {
        const date = value ? new Date(value) : null;
        return date && !Number.isNaN(date.getTime()) ? dateFormat.format(date) : '—';
    }

    const euro = new Intl.NumberFormat('fr-FR', {
        style: 'currency', currency: 'EUR', maximumFractionDigits: 2,
    });

    function valueOf(album) {
        // Un lecteur ne voit jamais la valorisation de la collection.
        if (readOnly) return null;
        const value = Number(album && album.market ? album.market.value_eur : NaN);
        return Number.isFinite(value) && value > 0 ? value : null;
    }

    function euroText(value) {
        return euro.format(value);
    }

    function owners() {
        const names = new Map();
        const configured = state.settings && Array.isArray(state.settings.owners) ? state.settings.owners : [];
        configured.forEach((value) => {
            const name = String(value || '').trim();
            if (name) names.set(normalize(name), name);
        });
        state.albums.forEach((album) => {
            const name = String(album.owner || '').trim();
            if (name) names.set(normalize(name), name);
        });
        return [...names.values()].sort((a, b) => collator.compare(a, b));
    }

    function findAlbum(id) {
        return state.albums.find((item) => item.id === id) || null;
    }

    async function request(path, options = {}) {
        const { method = 'GET', form = null, body = null } = options;
        const headers = { 'Accept': 'application/json' };
        if (method !== 'GET') headers['X-CSRF-Token'] = csrf;

        let payload;
        if (form) {
            payload = form;
        } else if (body !== null) {
            headers['Content-Type'] = 'application/json';
            payload = JSON.stringify(body);
        }

        const response = await fetch(basePath + path, {
            method, headers, body: payload, credentials: 'same-origin',
        });

        const raw = await response.text();
        let data = null;
        try { data = raw ? JSON.parse(raw) : null; } catch { data = null; }

        if (response.status === 401) {
            purgePrivate();
            window.location.href = basePath + '/login';
            throw new Error('Session expirée.');
        }
        if (!response.ok) {
            throw new Error((data && data.error) || `Erreur ${response.status}`);
        }
        return data;
    }

    // --- Rendu de la collection ---------------------------------------------

    function visibleAlbums() {
        const needle = normalize(state.query);
        let albums = state.albums;

        if (needle) {
            albums = albums.filter((album) => normalize(`${album.artist} ${album.album}`).includes(needle));
        }
        if (state.pendingOnly) {
            albums = albums.filter((album) => album.status !== 'validated');
        }
        if (state.owner) {
            const needle = normalize(state.owner);
            albums = albums.filter((album) => normalize(album.owner || '') === needle);
        }
        if (state.unvaluedOnly) {
            albums = albums.filter((album) => valueOf(album) === null);
        }

        return [...albums].sort(compareAlbums);
    }

    // Comparaison unique pour tous les tris : la direction s'inverse au second clic
    // sur le tri actif. Une valeur absente (année 0, album non valorisé) reste en fin
    // de liste quel que soit le sens.
    function compareAlbums(a, b) {
        const dir = state.sortDir < 0 ? -1 : 1;

        if (state.sort === 'title') {
            return dir * (collator.compare(a.album || '', b.album || '') || collator.compare(a.artist || '', b.artist || ''));
        }
        if (state.sort === 'year') {
            const left = Number(a.year) || 0;
            const right = Number(b.year) || 0;
            if (left === right) return collator.compare(a.artist || '', b.artist || '');
            if (left === 0) return 1;
            if (right === 0) return -1;
            return dir * (left - right);
        }
        if (state.sort === 'added') {
            return dir * String(a.added_at || '').localeCompare(String(b.added_at || ''));
        }
        if (state.sort === 'value') {
            const left = valueOf(a);
            const right = valueOf(b);
            if (left === null && right === null) return collator.compare(a.artist || '', b.artist || '');
            if (left === null) return 1;
            if (right === null) return -1;
            return dir * (left - right);
        }
        return dir * (collator.compare(a.artist || '', b.artist || '') || collator.compare(a.album || '', b.album || ''));
    }

    function card(album) {
        const pending = album.status !== 'validated';
        const image = coverUrl(album, 'thumb');
        const year = album.year ? `<span class="year">${esc(album.year)}</span>` : '';
        const speed = album.speed === '45T' ? '<span class="speed">45T</span>' : '';
        const value = valueOf(album);
        const owner = String(album.owner || '').trim();
        const selected = state.selected.has(album.id);

        return `<button type="button" class="album${selected ? ' is-selected' : ''}" data-id="${esc(album.id)}" aria-pressed="${selected}">
            <figure class="cover">
                ${image ? `<img src="${esc(image)}" alt="" loading="lazy" decoding="async">` : ''}
                <span class="tick" aria-hidden="true"></span>
                ${pending ? '<span class="flag" title="À valider"></span>' : ''}
            </figure>
            <span class="meta">
                <span class="artist">${esc(album.artist || 'Artiste inconnu')}</span>
                <span class="title">${esc(album.album || 'Titre à compléter')}</span>
                ${state.view === 'list' ? year : ''}
                ${speed}
                ${owner ? `<span class="owner">${esc(owner)}</span>` : ''}
                ${value !== null ? `<span class="value">${esc(euroText(value))}</span>` : ''}
            </span>
        </button>`;
    }

    // Synthèse des vinyles correspondant aux filtres : calcul strictement local,
    // aucune requête ni valorisation déclenchée par un changement de filtre.
    function renderSummary(albums) {
        const node = $('#summary');
        if (albums.length === 0) {
            node.hidden = true;
            node.textContent = '';
            return;
        }

        const values = albums.map(valueOf).filter((value) => value !== null);
        const parts = [`<span>${number.format(albums.length)} vinyle${albums.length > 1 ? 's' : ''}</span>`];
        if (!readOnly) {
            if (values.length === 0) {
                parts.push('<span>aucun valorisé</span>');
            } else {
                const sum = values.reduce((acc, value) => acc + value, 0);
                parts.push(`<span>${number.format(values.length)} valorisé${values.length > 1 ? 's' : ''}</span>`);
                parts.push(`<strong>${esc(euroText(sum))}</strong>`);
                if (values.length < albums.length) {
                    parts.push('<span class="partial">valorisation partielle</span>');
                }
            }
        }

        node.hidden = false;
        node.innerHTML = parts.join('');
    }

    function render() {
        const grid = $('#grid');

        // Un filtre devenu sans objet (plus rien à valider, plus rien à valoriser)
        // est levé : sinon la grille reste vide alors que son bouton a disparu.
        const pending = state.albums.filter((album) => album.status !== 'validated').length;
        const valued = state.albums.filter((album) => valueOf(album) !== null).length;
        const unvalued = state.albums.length - valued;
        if (pending === 0) state.pendingOnly = false;
        if (unvalued === 0) state.unvaluedOnly = false;
        if (readOnly) {
            state.unvaluedOnly = false;
            // La valorisation n'est pas exposée en lecture seule : le tri par valeur
            // retombe sur l'artiste dans son sens naturel.
            if (state.sort === 'value') {
                state.sort = 'artist';
                state.sortDir = naturalDir.artist;
            }
        }

        const albums = visibleAlbums();

        grid.className = state.view === 'list' ? 'grid list' : 'grid';
        grid.innerHTML = albums.map(card).join('');

        const empty = $('#empty');
        if (albums.length === 0) {
            empty.hidden = false;
            empty.textContent = state.albums.length === 0
                ? (readOnly ? 'Cette collection est vide.' : 'La collection est vide. Commencez par ajouter des vinyles.')
                : 'Aucun album ne correspond à cette recherche.';
        } else {
            empty.hidden = true;
        }

        const total = state.counters.total || state.albums.length;
        $('#count').textContent = total === 1 ? '1 vinyle' : `${number.format(total)} vinyles`;

        // Tris : un seul actif, flèche de sens sur celui-là.
        const valueButton = $('#sort-value');
        valueButton.hidden = valued === 0 || readOnly;
        document.querySelectorAll('.sorts-group button[data-sort]').forEach((button) => {
            const active = button.dataset.sort === state.sort;
            button.classList.toggle('is-active', active);
            button.setAttribute('aria-pressed', String(active));
            const arrow = button.querySelector('.dir');
            if (arrow) {
                arrow.hidden = !active;
                arrow.textContent = state.sortDir < 0 ? '↓' : '↑';
            }
            button.title = active
                ? (state.sortDir < 0 ? 'Tri décroissant — cliquer pour inverser' : 'Tri croissant — cliquer pour inverser')
                : '';
        });

        // Filtres : état actif visible (aria-pressed) et croix de retrait.
        const chip = $('#filter-pending');
        chip.hidden = pending === 0 && !state.pendingOnly;
        chip.classList.toggle('is-active', state.pendingOnly);
        chip.setAttribute('aria-pressed', String(state.pendingOnly));
        chip.querySelector('.txt').textContent = `${pending} à valider`;
        chip.title = state.pendingOnly ? 'Retirer le filtre' : 'Afficher seulement les vinyles à valider';

        const unvaluedChip = $('#filter-unvalued');
        unvaluedChip.hidden = (valued === 0 || unvalued === 0 || readOnly) && !state.unvaluedOnly;
        unvaluedChip.classList.toggle('is-active', state.unvaluedOnly);
        unvaluedChip.setAttribute('aria-pressed', String(state.unvaluedOnly));
        unvaluedChip.querySelector('.txt').textContent = `Non valorisés · ${number.format(unvalued)}`;
        unvaluedChip.title = state.unvaluedOnly ? 'Retirer le filtre' : 'Afficher seulement les vinyles non valorisés';

        // Pas de filtre disponible : le groupe et son séparateur disparaissent.
        const filters = document.querySelector('.sorts-group.filters');
        if (filters) filters.hidden = chip.hidden && unvaluedChip.hidden;

        renderOwners();
        applyCoverSize();
        renderSummary(albums);

        document.body.classList.toggle('is-list', state.view === 'list');
        document.body.classList.toggle('is-selecting', state.selecting);
        $('#view-icon').innerHTML = state.view === 'list'
            ? '<path d="M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z"/>'
            : '<path d="M4 6h16M4 12h16M4 18h16"/>';

        renderSelection();
    }

    function renderOwners() {
        const select = $('#filter-owner');
        const names = owners();
        select.hidden = names.length === 0;
        if (names.length === 0) {
            state.owner = '';
            return;
        }
        const current = state.owner;
        select.innerHTML = ['<option value="">Tous les propriétaires</option>']
            .concat(names.map((name) => `<option value="${esc(name)}">${esc(name)}</option>`))
            .join('');
        select.value = names.includes(current) ? current : '';
        if (select.value !== current) state.owner = select.value;
    }

    function applyCoverSize() {
        const grid = $('#grid');
        grid.style.setProperty('--cover-size', `${state.coverSize}px`);
        grid.dataset.dense = state.coverSize <= 130 ? '1' : '0';
        const slider = $('#cover-size');
        if (slider.value !== String(state.coverSize)) slider.value = String(state.coverSize);
    }

    async function loadCollection() {
        const data = await request('/api/collection');
        state.albums = data.albums || [];
        state.counters = data.counters || state.counters;
        render();
    }

    // --- Fiche album --------------------------------------------------------

    const sheet = $('#sheet');

    function openSheet(html) {
        sheet.innerHTML = html;
        if (!sheet.open) sheet.showModal();
        sheet.scrollTop = 0;
    }

    function closeSheet() {
        if (sheet.open) sheet.close();
    }

    function diagnosticRows(analysis) {
        if (!analysis) return '<p class="muted">Aucune analyse enregistrée.</p>';
        const rows = [
            ['Fournisseur', `${analysis.provider || '—'} · ${analysis.model || '—'}`],
            ['Résolution', `${analysis.resolution || '—'} (${analysis.sent_width || '?'}×${analysis.sent_height || '?'})`],
            ['Poids envoyé', `${number.format(analysis.sent_bytes || 0)} octets`],
            ['Temps API', `${number.format(analysis.latency_ms || 0)} ms`],
            ['Temps total', `${number.format(analysis.total_ms || 0)} ms`],
            ['Tokens entrée', number.format(analysis.prompt_tokens || 0)],
            ['dont cache', number.format(analysis.cache_hit_tokens || 0)],
            ['Tokens sortie', number.format(analysis.completion_tokens || 0)],
            ['Coût estimé', money.format(analysis.cost_usd || 0)],
            ['Tarif', analysis.rate === 'peak' ? 'heures pleines' : 'heures creuses'],
            ['Note du modèle', analysis.notes || '—'],
        ];
        return `<dl>${rows.map(([key, value]) => `<dt>${esc(key)}</dt><dd>${esc(value)}</dd>`).join('')}</dl>`;
    }

    function openAlbum(id) {
        const album = state.albums.find((item) => item.id === id);
        if (!album) return;

        const cover = coverUrl(album, 'cover') || coverUrl(album, 'thumb');
        const genres = [...(album.genres || []), ...(album.styles || [])].filter(Boolean).join(' · ');
        const pending = album.status !== 'validated';
        const value = valueOf(album);
        const market = album.market || {};

        openSheet(`
            <div class="sheet-head">
                <h2>Fiche</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body">
                ${cover ? `<img class="cover-lg" src="${esc(cover)}" alt="">` : ''}
                <h3 class="album-title">${esc(album.album || 'Titre à compléter')}</h3>
                <p class="album-artist">${esc(album.artist || 'Artiste inconnu')}</p>
                <p class="muted">${[album.year || null, album.speed || '33T', genres || null].filter(Boolean).map(esc).join(' · ') || 'Année et genres inconnus'}</p>
                ${album.owner ? `<p class="muted">${esc(album.owner)}</p>` : ''}
                ${pending ? '<p class="alert">Résultat à vérifier avant validation.</p>' : ''}
                <div class="actions">
                    ${readOnly ? '' : `<button type="button" class="primary" data-action="edit">Modifier</button>
                    ${pending ? '<button type="button" class="ghost" data-action="validate">Valider</button>' : ''}
                    <button type="button" class="ghost" data-action="delete">Supprimer</button>`}
                </div>
                ${readOnly ? '' : `<details>
                    <summary>Valorisation</summary>
                    <p>${value !== null
                        ? `${esc(euroText(market.low_eur ?? value))} – ${esc(euroText(market.high_eur ?? value))} · moyenne ${esc(euroText(value))}`
                        : 'Non valorisé'}</p>
                    <form class="stack" id="market-form">
                        <label>Valeur basse (€)<input type="number" name="low" min="0" step="0.01" inputmode="decimal" value="${esc(market.low_eur ?? '')}"></label>
                        <label>Valeur haute (€)<input type="number" name="high" min="0" step="0.01" inputmode="decimal" value="${esc(market.high_eur ?? '')}"></label>
                        <div class="actions">
                            <button type="submit" class="ghost">Enregistrer</button>
                            <span class="muted" id="market-state"></span>
                        </div>
                    </form>
                    ${market.checked_at ? `<p class="muted">Estimé le ${esc(formatDate(market.checked_at))}${market.source ? ` · ${esc(market.source)}` : ''}</p>` : ''}
                </details>`}
                <details>
                    <summary>Informations</summary>
                    <dl>
                        <dt>Type</dt><dd>${esc(album.speed || '33T')}</dd>
                        <dt>Propriétaire</dt><dd>${esc(album.owner || '—')}</dd>
                        <dt>Rangement</dt><dd>${esc(album.category || '—')}</dd>
                        <dt>Commentaire</dt><dd>${esc(album.comment || '—')}</dd>
                        <dt>Ajouté le</dt><dd>${esc(formatDate(album.added_at))}</dd>
                        <dt>MusicBrainz</dt><dd>${esc(album.musicbrainz_id || '—')}</dd>
                    </dl>
                </details>
                ${readOnly ? '' : `<details>
                    <summary>Diagnostic</summary>
                    ${diagnosticRows(album.analysis)}
                </details>`}
            </div>
        `);

        sheet.querySelector('[data-close]').addEventListener('click', closeSheet);
        if (readOnly) return;
        sheet.querySelector('[data-action="edit"]').addEventListener('click', () => openEditor(album));
        const validate = sheet.querySelector('[data-action="validate"]');
        if (validate) validate.addEventListener('click', () => validateAlbum(album));
        sheet.querySelector('[data-action="delete"]').addEventListener('click', () => deleteAlbum(album));

        const marketForm = sheet.querySelector('#market-form');
        marketForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            const data = new FormData(marketForm);
            const low = String(data.get('low') || '').trim();
            const high = String(data.get('high') || '').trim();
            const stateNode = sheet.querySelector('#market-state');
            if (low === '' || high === '') {
                stateNode.textContent = 'Deux valeurs sont nécessaires.';
                return;
            }
            try {
                const result = await request(`/api/albums/${encodeURIComponent(album.id)}`, {
                    method: 'PATCH',
                    body: {
                        market: {
                            low_eur: Number(low),
                            high_eur: Number(high),
                            source: 'manuel',
                            checked_at: new Date().toISOString(),
                        },
                    },
                });
                const index = state.albums.findIndex((item) => item.id === album.id);
                if (index !== -1) state.albums[index] = result.album;
                render();
                openAlbum(album.id);
            } catch (error) {
                stateNode.textContent = error.message;
            }
        });
    }

    function openEditor(album) {
        const cover = coverUrl(album, 'thumb');
        openSheet(`
            <div class="sheet-head">
                <h2>Modifier</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body">
                ${cover ? `<img class="cover-lg" src="${esc(cover)}" alt="">` : ''}
                <form class="stack" id="album-form">
                    <label>Artiste<input type="text" name="artist" value="${esc(album.artist || '')}" required></label>
                    <div class="field">
                        <label for="edit-album">Album</label>
                        <div class="field-row">
                            <input type="text" id="edit-album" name="album" value="${esc(album.album || '')}">
                            <button type="button" class="icon" id="find-albums" title="Rechercher les albums" aria-label="Rechercher les albums" disabled>
                                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="M16.2 16.2 20.5 20.5"/></svg>
                            </button>
                        </div>
                    </div>
                    <label>Année<input type="number" name="year" min="1900" max="2100" inputmode="numeric" value="${esc(album.year || '')}"></label>
                    <label>Type<select name="speed">
                        <option value="33T"${album.speed === '45T' ? '' : ' selected'}>33T</option>
                        <option value="45T"${album.speed === '45T' ? ' selected' : ''}>45T</option>
                    </select></label>
                    <label>Genres et styles<input type="text" name="genres" value="${esc([...(album.genres || []), ...(album.styles || [])].join(', '))}" placeholder="rock, pop, jazz…"></label>
                    <label>Propriétaire<input type="text" name="owner" list="owner-list" value="${esc(album.owner || '')}" placeholder="Facultatif" autocomplete="off"></label>
                    <datalist id="owner-list">${owners().map((name) => `<option value="${esc(name)}"></option>`).join('')}</datalist>
                    <label>Rangement<input type="text" name="category" value="${esc(album.category || '')}" placeholder="Facultatif"></label>
                    <label>Commentaire<textarea name="comment" placeholder="Facultatif">${esc(album.comment || '')}</textarea></label>
                    <input type="hidden" name="musicbrainz_id" value="${esc(album.musicbrainz_id || '')}">
                    <p class="muted" id="form-error" hidden></p>
                    <div class="actions">
                        <button type="submit" class="primary">Enregistrer</button>
                        <button type="button" class="ghost" data-close>Annuler</button>
                    </div>
                </form>
            </div>
        `);

        sheet.querySelectorAll('[data-close]').forEach((button) => button.addEventListener('click', closeSheet));
        const form = sheet.querySelector('#album-form');
        const artistInput = form.querySelector('[name="artist"]');
        const albumInput = form.querySelector('[name="album"]');
        const yearInput = form.querySelector('[name="year"]');
        const genreInput = form.querySelector('[name="genres"]');
        const mbidInput = form.querySelector('[name="musicbrainz_id"]');
        const findButton = form.querySelector('#find-albums');

        // Les styles déjà enregistrés restent des styles : la saisie unique
        // « genres, styles » les répartit à l'enregistrement.
        const knownStyles = new Set((album.styles || []).map((value) => normalize(value)));

        const syncFind = () => {
            findButton.disabled = artistInput.value.trim() === '';
        };
        artistInput.addEventListener('input', syncFind);
        syncFind();

        findButton.addEventListener('click', () => {
            openDiscography(artistInput.value.trim(), (pick) => {
                if (pick.artist) artistInput.value = pick.artist;
                if (pick.title) albumInput.value = pick.title;
                if (pick.year) yearInput.value = String(pick.year);
                if (pick.musicbrainz_id && mbidInput.value.trim() === '') {
                    mbidInput.value = pick.musicbrainz_id;
                }

                const tokens = String(genreInput.value || '')
                    .split(',')
                    .map((value) => value.trim())
                    .filter(Boolean);
                const seen = new Set(tokens.map((value) => normalize(value)));

                // Fusion et non remplacement : les genres déjà saisis sont conservés.
                const merge = (values, asStyle) => (values || []).forEach((value) => {
                    const key = normalize(value);
                    if (key === '' || seen.has(key)) return;
                    seen.add(key);
                    if (asStyle) knownStyles.add(key);
                    tokens.push(value);
                });
                merge(pick.genres, false);
                merge(pick.styles, true);

                genreInput.value = tokens.join(', ');
                syncFind();
            });
        });

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const data = new FormData(form);
            const genres = [];
            const styles = [];
            String(data.get('genres') || '')
                .split(',')
                .map((value) => value.trim())
                .filter(Boolean)
                .forEach((token) => {
                    const key = normalize(token);
                    if (genres.some((value) => normalize(value) === key)) return;
                    if (styles.some((value) => normalize(value) === key)) return;
                    (knownStyles.has(key) ? styles : genres).push(token);
                });
            const year = String(data.get('year') || '').trim();

            const patch = {
                artist: String(data.get('artist') || '').trim(),
                album: String(data.get('album') || '').trim(),
                year: year === '' ? null : Number(year),
                speed: String(data.get('speed') || '33T'),
                genres,
                styles,
                musicbrainz_id: String(data.get('musicbrainz_id') || '').trim(),
                owner: String(data.get('owner') || '').trim(),
                category: String(data.get('category') || '').trim(),
                comment: String(data.get('comment') || '').trim(),
            };

            try {
                const result = await request(`/api/albums/${encodeURIComponent(album.id)}`, { method: 'PATCH', body: patch });
                const index = state.albums.findIndex((item) => item.id === album.id);
                if (index !== -1) state.albums[index] = result.album;
                render();
                openAlbum(album.id);
            } catch (error) {
                const target = $('#form-error');
                target.hidden = false;
                target.textContent = error.message;
            }
        });
    }

    // --- Discographie (MusicBrainz, appelé depuis le serveur) ----------------

    let picker = null;

    function pickerElement() {
        if (picker) return picker;

        picker = document.createElement('dialog');
        picker.className = 'sheet picker';
        picker.innerHTML = `
            <div class="sheet-head">
                <h2 id="picker-title">Albums</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body" id="picker-body"></div>
        `;
        document.body.appendChild(picker);
        picker.querySelector('.sheet-head [data-close]').addEventListener('click', closePicker);
        picker.addEventListener('cancel', (event) => {
            event.preventDefault();
            closePicker();
        });
        picker.addEventListener('click', (event) => {
            if (event.target === picker) closePicker();
        });

        return picker;
    }

    function closePicker() {
        if (picker && picker.open) picker.close();
    }

    function showPicker(title, html) {
        const element = pickerElement();
        element.querySelector('#picker-title').textContent = title;
        element.querySelector('#picker-body').innerHTML = html;
        if (!element.open) element.showModal();
        element.scrollTop = 0;
    }

    function showPickerRetry(title, message, retry) {
        showPicker(title, `
            <p class="alert">${esc(message)}</p>
            <div class="actions">
                <button type="button" class="ghost" id="picker-retry">Réessayer</button>
                <button type="button" class="ghost" data-close>Fermer</button>
            </div>
        `);
        const body = pickerElement().querySelector('#picker-body');
        body.querySelector('#picker-retry').addEventListener('click', retry);
        body.querySelectorAll('[data-close]').forEach((button) => button.addEventListener('click', closePicker));
    }

    async function readJson(path) {
        const response = await fetch(basePath + path, {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin',
        });
        const raw = await response.text();
        let data = null;
        try { data = raw ? JSON.parse(raw) : null; } catch { data = null; }

        if (response.status === 401) {
            window.location.href = basePath + '/login';
        }

        return { ok: response.ok, status: response.status, data };
    }

    function discographyError(status, data) {
        const reason = data ? data.reason : null;
        if (reason === 'busy') return 'MusicBrainz est momentanément indisponible. Réessayez dans quelques secondes.';
        if (reason === 'not_found') return 'Artiste introuvable sur MusicBrainz.';
        if (status === 504) return 'La recherche a dépassé le temps imparti. Réessayez.';
        return (data && data.error) || 'Recherche indisponible pour le moment.';
    }

    async function openDiscography(name, onPick) {
        const query = String(name || '').trim();
        if (query === '') return;

        showPicker('Albums', '<p class="muted">Recherche de l\'artiste…</p>');
        const response = await readJson(`/api/artists/search?name=${encodeURIComponent(query)}`);
        if (!response.ok) {
            showPickerRetry('Albums', discographyError(response.status, response.data), () => openDiscography(query, onPick));
            return;
        }

        const data = response.data || {};
        const artists = Array.isArray(data.artists) ? data.artists : [];
        if (artists.length === 0) {
            showPickerRetry('Albums', `Aucun artiste trouvé pour « ${query} ».`, () => openDiscography(query, onPick));
            return;
        }
        if (data.best) {
            await loadDiscography(String(data.best), query, onPick);
            return;
        }

        showPicker('Quel artiste ?', `
            <ul class="disc-list">
                ${artists.map((artist, index) => `
                    <li>
                        <button type="button" class="disc-item" data-artist="${index}">
                            <span class="disc-text">
                                <strong>${esc(artist.name || 'Artiste')}</strong>
                                <span>${esc([artist.type, artist.country, artist.disambiguation].filter(Boolean).join(' · ') || '—')}</span>
                            </span>
                        </button>
                    </li>
                `).join('')}
            </ul>
        `);

        const body = pickerElement().querySelector('#picker-body');
        body.querySelectorAll('[data-artist]').forEach((button) => button.addEventListener('click', () => {
            const artist = artists[Number(button.dataset.artist)];
            if (artist) loadDiscography(String(artist.id), String(artist.name || query), onPick);
        }));
    }

    async function loadDiscography(artistId, name, onPick) {
        showPicker('Albums', '<p class="muted">Chargement de la discographie…</p>');
        const response = await readJson(
            `/api/artists/${encodeURIComponent(artistId)}/albums?name=${encodeURIComponent(name)}`,
        );
        if (!response.ok) {
            showPickerRetry('Albums', discographyError(response.status, response.data), () => loadDiscography(artistId, name, onPick));
            return;
        }

        renderAlbums(response.data || {}, onPick);
    }

    function genreLine(album) {
        const seen = new Set();
        const values = [];
        [...(album.genres || []), ...(album.styles || [])].forEach((value) => {
            const key = normalize(value);
            if (key === '' || seen.has(key)) return;
            seen.add(key);
            values.push(value);
        });
        return values.slice(0, 4).join(', ');
    }

    function renderAlbums(data, onPick) {
        const albums = Array.isArray(data.albums) ? data.albums : [];
        const artistName = (data.artist && data.artist.name) || '';
        // Le filtre vinyle n'est proposé coché que si la détection est fiable.
        const vinylDefault = albums.some((album) => album.vinyl) && data.vinyl_complete !== false;

        const notes = [];
        if (data.partial) notes.push('Liste peut-être incomplète (source momentanément limitée).');
        if (data.vinyl_complete === false) notes.push('Détection des éditions vinyle incomplète : décochez le filtre pour tout voir.');

        showPicker(artistName ? `Albums de ${artistName}` : 'Albums', `
            <input type="search" id="disc-filter" placeholder="Filtrer par titre" autocomplete="off">
            <label class="toggle">
                <input type="checkbox" id="disc-vinyl" ${vinylDefault ? 'checked' : ''}>
                Vinyles seulement
            </label>
            <p class="muted" id="disc-count"></p>
            <ul class="disc-list" id="disc-list"></ul>
            ${notes.length ? `<p class="muted disc-note">${esc(notes.join(' '))}</p>` : ''}
        `);

        const body = pickerElement().querySelector('#picker-body');
        const filter = body.querySelector('#disc-filter');
        const vinylOnly = body.querySelector('#disc-vinyl');
        const list = body.querySelector('#disc-list');
        const count = body.querySelector('#disc-count');
        let shown = [];

        const paint = () => {
            const query = normalize(filter.value);
            shown = albums.filter((album) => {
                if (vinylOnly.checked && !album.vinyl) return false;
                return query === '' || normalize(album.title).includes(query);
            });

            count.textContent = shown.length === albums.length
                ? `${number.format(shown.length)} album${shown.length > 1 ? 's' : ''}`
                : `${number.format(shown.length)} sur ${number.format(albums.length)} albums`;

            if (shown.length === 0) {
                list.innerHTML = '<li class="muted">Aucun album ne correspond.</li>';
                return;
            }

            list.innerHTML = shown.map((album, index) => {
                const meta = [album.year || null, album.type || null, album.vinyl ? 'vinyle' : null]
                    .filter(Boolean)
                    .join(' · ');
                const genres = genreLine(album);
                return `
                    <li>
                        <button type="button" class="disc-item" data-album="${index}">
                            <span class="disc-cover">${album.cover ? `<img src="${esc(album.cover)}" alt="" loading="lazy">` : ''}</span>
                            <span class="disc-text">
                                <strong>${esc(album.title || 'Sans titre')}</strong>
                                <span>${esc(meta || '—')}</span>
                                ${genres ? `<span>${esc(genres)}</span>` : ''}
                            </span>
                        </button>
                    </li>
                `;
            }).join('');

            // Cover Art Archive ne répond pas toujours : on laisse le cadre vide.
            list.querySelectorAll('img').forEach((image) => image.addEventListener('error', () => image.remove()));
        };

        filter.addEventListener('input', paint);
        vinylOnly.addEventListener('change', paint);
        list.addEventListener('click', (event) => {
            const button = event.target.closest('[data-album]');
            if (!button) return;
            const album = shown[Number(button.dataset.album)];
            if (!album) return;

            closePicker();
            onPick({
                artist: artistName,
                title: album.title || '',
                year: album.year || null,
                genres: album.genres || [],
                styles: album.styles || [],
                musicbrainz_id: album.id || '',
            });
        });

        paint();
    }

    async function validateAlbum(album) {
        try {
            const result = await request(`/api/albums/${encodeURIComponent(album.id)}`, {
                method: 'PATCH', body: { status: 'validated' },
            });
            const index = state.albums.findIndex((item) => item.id === album.id);
            if (index !== -1) state.albums[index] = result.album;
            recalcCounters();
            render();
            closeSheet();
        } catch (error) {
            window.alert(error.message);
        }
    }

    async function deleteAlbum(album) {
        if (!window.confirm(`Supprimer « ${album.album || 'cet album'} » de la collection ?`)) return;
        try {
            await request(`/api/albums/${encodeURIComponent(album.id)}`, { method: 'DELETE' });
            state.albums = state.albums.filter((item) => item.id !== album.id);
            recalcCounters();
            render();
            closeSheet();
        } catch (error) {
            window.alert(error.message);
        }
    }

    function recalcCounters() {
        const pending = state.albums.filter((album) => album.status !== 'validated').length;
        state.counters = {
            total: state.albums.length,
            pending,
            validated: state.albums.length - pending,
        };
    }

    // --- Import -------------------------------------------------------------

    const importer = $('#importer');
    const queue = new Map();
    const previews = new Set();
    let progress = { total: 0, done: 0 };
    let uploadFailures = 0;

    function releasePreviews() {
        previews.forEach((entry) => {
            if (!entry.dataset.preview) return;
            URL.revokeObjectURL(entry.dataset.preview);
            delete entry.dataset.preview;
        });
        previews.clear();
    }

    function importerMarkup() {
        const isMock = state.meta && state.meta.provider === 'mock';
        const presets = (state.meta && state.meta.presets) || [];
        const current = (state.meta && state.meta.default_resolution) || 'p1024';

        return `
            <div class="sheet-head">
                <h2>Ajouter des vinyles</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body">
                ${isMock ? '<p class="alert">Mode simulé : aucune clé API valide, les résultats ne sont pas réels.</p>' : ''}
                <div class="choices">
                    <button type="button" data-source="camera">Prendre une photo</button>
                    <button type="button" data-source="picker">Choisir des photos</button>
                </div>
                <form class="stack" style="margin-top:14px">
                    <label>Qualité d'envoi
                        <select id="resolution">
                            ${presets.map((preset) => `<option value="${esc(preset.name)}" ${preset.name === current ? 'selected' : ''}>${esc(preset.label)}</option>`).join('')}
                        </select>
                    </label>
                    <label>Propriétaire (facultatif)
                        <input type="text" id="import-owner" list="import-owner-list" autocomplete="off"
                            placeholder="Appliqué à tous les vinyles de cet import">
                        <datalist id="import-owner-list">
                            ${owners().map((name) => `<option value="${esc(name)}"></option>`).join('')}
                        </datalist>
                    </label>
                </form>
                <div class="progress" id="progress" hidden><span></span></div>
                <p class="muted" id="import-status"></p>
                <ul class="queue" id="queue"></ul>
                <div class="actions">
                    <button type="button" class="primary" id="finish" hidden>Terminer</button>
                </div>
            </div>
        `;
    }

    function openImporter(importId) {
        state.importId = importId;
        releasePreviews();
        queue.clear();
        progress = { total: 0, done: 0 };
        uploadFailures = 0;
        importer.innerHTML = importerMarkup();
        if (!importer.open) importer.showModal();

        importer.querySelector('[data-close]').addEventListener('click', () => {
            releasePreviews();
            importer.close();
            loadCollection().catch(() => {});
        });
        importer.querySelector('[data-source="camera"]').addEventListener('click', () => $('#file-camera').click());
        importer.querySelector('[data-source="picker"]').addEventListener('click', () => $('#file-picker').click());
        importer.querySelector('#finish').addEventListener('click', finishImport);
    }

    function queueItem(file, albumId) {
        const list = importer.querySelector('#queue');
        const url = URL.createObjectURL(file);
        const entry = document.createElement('li');
        entry.dataset.album = albumId || '';
        entry.dataset.preview = url;
        previews.add(entry);
        entry.innerHTML = `
            <img src="${url}" alt="">
            <span class="label">
                <span class="artist">${esc(file.name)}</span>
                <small class="detail"></small>
                <span class="warn" hidden></span>
            </span>
            <span class="state">envoi…</span>
        `;
        list.appendChild(entry);
        return entry;
    }

    function setStatus(text) {
        const node = importer.querySelector('#import-status');
        if (node) node.textContent = text;
    }

    function paintProgress() {
        const bar = importer.querySelector('#progress');
        if (!bar) return;
        bar.hidden = progress.total === 0;
        const ratio = progress.total === 0 ? 0 : Math.min(1, progress.done / progress.total);
        bar.querySelector('span').style.width = `${Math.round(ratio * 100)}%`;
        setStatus(progress.total === 0 ? '' : `${progress.done}/${progress.total} identifiées`);
    }

    function updateItem(album, item) {
        const entry = album ? queue.get(album.id) : null;
        if (!entry) return;

        const detail = entry.querySelector('.detail');
        const status = entry.querySelector('.state');
        const warn = entry.querySelector('.warn');

        if (item && item.status === 'error') {
            status.textContent = 'échec';
            detail.textContent = item.error || 'Reconnaissance impossible';
            warn.hidden = true;
            return;
        }
        if (album) {
            const img = entry.querySelector('img');
            const cover = coverUrl(album, 'thumb');
            if (cover) {
                if (entry.dataset.preview) {
                    URL.revokeObjectURL(entry.dataset.preview);
                    delete entry.dataset.preview;
                    previews.delete(entry);
                }
                img.src = cover;
            }
            detail.textContent = [album.artist, album.album, album.year].filter(Boolean).join(' · ') || 'À compléter';
            status.textContent = 'à valider';
        }
        if (item && item.duplicate_of) {
            warn.hidden = false;
            warn.textContent = `Déjà dans la collection : ${item.duplicate_of.artist} — ${item.duplicate_of.album}`;
        }
    }

    async function prepareFiles(files, fromCamera) {
        const cropper = window.VinyleCrop;
        // Le recadrage n'est proposé qu'à la prise de vue ou pour une photo unique choisie.
        if (!cropper || files.length === 0 || (!fromCamera && files.length > 1)) return files;

        const prepared = [];
        for (const file of files) {
            let outcome;
            try {
                outcome = await cropper.open(file);
            } catch (error) {
                console.error(error);
                outcome = { action: 'original', file };
            }
            if (outcome.action === 'cancel') continue;
            if (outcome.action === 'retake') {
                $(fromCamera ? '#file-camera' : '#file-picker').click();
                return null;
            }
            prepared.push(outcome.action === 'crop' && outcome.file ? outcome.file : file);
        }
        return prepared;
    }

    async function handleFiles(fileList) {
        const files = Array.from(fileList || []);
        if (files.length === 0) return;

        if (!state.importId) {
            try {
                const created = await request('/api/imports', { method: 'POST' });
                state.importId = created.import.id;
            } catch (error) {
                setStatus(error.message);
                return;
            }
        }

        const importId = state.importId;
        const resolution = importer.querySelector('#resolution')?.value || null;
        progress.total += files.length;
        paintProgress();

        for (const file of files) {
            const entry = queueItem(file, null);
            try {
                const form = new FormData();
                form.append('photo', file);
                const result = await request(`/api/imports/${encodeURIComponent(importId)}/photos`, {
                    method: 'POST', form,
                });
                entry.dataset.album = result.album.id;
                queue.set(result.album.id, entry);
                entry.querySelector('.state').textContent = 'en attente';
                entry.querySelector('.detail').textContent = 'Photo enregistrée';
            } catch (error) {
                entry.querySelector('.state').textContent = 'refusée';
                entry.querySelector('.detail').textContent = error.message;
                uploadFailures += 1;
                progress.done += 1;
                paintProgress();
            }
        }

        await analyzePending(importId, resolution);
    }

    async function analyzePending(importId, resolution) {
        if (state.busy) return;
        state.busy = true;
        const finish = importer.querySelector('#finish');
        if (finish) finish.disabled = true;

        try {
            for (;;) {
                const result = await request(`/api/imports/${encodeURIComponent(importId)}/next`, {
                    method: 'POST', body: { resolution },
                });

                if (result.idle) break;

                const album = result.album;
                if (album) {
                    const entry = queue.get(album.id);
                    if (entry) entry.querySelector('.state').textContent = 'analyse…';
                    updateItem(album, result.item);

                    const index = state.albums.findIndex((item) => item.id === album.id);
                    if (index === -1) state.albums.unshift(album);
                    else state.albums[index] = album;
                    recalcCounters();
                    render();
                }

                if (result.progress) {
                    progress.total = Math.max(progress.total, result.progress.total + uploadFailures);
                    progress.done = result.progress.done + result.progress.error + uploadFailures;
                    paintProgress();
                }
            }
        } catch (error) {
            setStatus(error.message);
        } finally {
            state.busy = false;
            if (finish) finish.disabled = false;
            paintProgress();

            if (progress.total > 0) {
                const finishButton = importer.querySelector('#finish');
                if (finishButton) finishButton.hidden = false;
                setStatus(`${progress.done}/${progress.total} identifiées — vérifiez puis validez.`);
            }
            await loadCollection().catch(() => {});
        }
    }

    async function finishImport() {
        const ownerInput = importer.querySelector('#import-owner');
        const owner = String(ownerInput ? ownerInput.value : '').trim();
        if (owner && state.importId) {
            try {
                const detail = await request(`/api/imports/${encodeURIComponent(state.importId)}`);
                const ids = ((detail.import && detail.import.items) || []).map((item) => item.album_id).filter(Boolean);
                if (ids.length > 0) {
                    const applied = await request('/api/albums/owner', { method: 'POST', body: { ids, owner } });
                    mergeAlbums(applied.albums || []);
                }
            } catch { /* le propriétaire reste modifiable dans la fiche */ }
        }
        if (state.importId) {
            try {
                await request(`/api/imports/${encodeURIComponent(state.importId)}/close`, { method: 'POST' });
            } catch { /* l'import reste reprenable */ }
        }
        state.importId = null;
        importer.close();
        await loadCollection().catch(() => {});
    }

    // --- Reprise d'un import interrompu -------------------------------------

    function renderResume(imports) {
        const node = $('#resume');
        if (readOnly) {
            node.hidden = true;
            return;
        }
        const open = (imports || []).filter((item) => item.progress && item.progress.remaining > 0);
        if (open.length === 0) {
            node.hidden = true;
            return;
        }

        const remaining = open.reduce((sum, item) => sum + item.progress.remaining, 0);
        node.hidden = false;
        node.innerHTML = `<span>Import interrompu · ${remaining} photo${remaining > 1 ? 's' : ''} à identifier</span>
            <button type="button" class="ghost" id="resume-import">Reprendre</button>`;
        $('#resume-import').addEventListener('click', () => {
            openImporter(open[0].id);
            analyzePending(open[0].id, null).catch(() => {});
        });
    }

    // --- Sélection ----------------------------------------------------------

    function selectedIds() {
        return [...state.selected].filter((id) => findAlbum(id) !== null);
    }

    function selectionSummary(ids) {
        if (ids.length === 0 || readOnly) return '';
        const values = ids.map(findAlbum).map(valueOf).filter((value) => value !== null);
        if (values.length === 0) return 'Aucun vinyle valorisé';
        const total = values.reduce((sum, value) => sum + value, 0);
        if (values.length === ids.length) return euroText(total);
        return `${euroText(total)} · ${values.length}/${ids.length} valorisés`;
    }

    function renderSelection() {
        const ids = selectedIds();
        const bar = $('#selection');
        const visible = state.selecting && ids.length > 0;
        bar.hidden = !visible;
        document.body.classList.toggle('has-selection', visible);

        const toggle = $('#toggle-select');
        toggle.setAttribute('aria-pressed', state.selecting ? 'true' : 'false');
        toggle.textContent = state.selecting ? 'Annuler' : 'Sélectionner';

        $('#selection-count').textContent = ids.length === 1 ? '1 vinyle' : `${ids.length} vinyles`;
        $('#selection-value').textContent = selectionSummary(ids);
        $('#assign-owner').disabled = ids.length === 0;
    }

    function toggleSelected(id) {
        if (state.selected.has(id)) {
            state.selected.delete(id);
        } else {
            state.selected.add(id);
        }
        render();
    }

    function setSelecting(on) {
        if (readOnly) return;
        state.selecting = on;
        if (!on) state.selected.clear();
        render();
    }

    function mergeAlbums(albums) {
        (albums || []).forEach((album) => {
            const index = state.albums.findIndex((item) => item.id === album.id);
            if (index !== -1) {
                state.albums[index] = album;
            } else {
                state.albums.push(album);
            }
        });
        recalcCounters();
    }

    // --- Affectation d'un type de disque ---------------------------------------

    function openSpeedAssign() {
        const ids = selectedIds();
        if (ids.length === 0) return;

        openSheet(`
            <div class="sheet-head">
                <h2>Type de disque</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body">
                <p class="muted">${ids.length === 1 ? '1 vinyle sélectionné' : `${ids.length} vinyles sélectionnés`}</p>
                <form class="stack" id="speed-form">
                    <label>Type<select name="speed">
                        <option value="33T" selected>33T</option>
                        <option value="45T">45T</option>
                    </select></label>
                    <p class="alert" id="speed-error" hidden></p>
                    <div class="actions">
                        <button type="submit" class="primary">Appliquer</button>
                        <button type="button" class="ghost" data-close>Annuler</button>
                    </div>
                </form>
            </div>
        `);

        sheet.querySelector('[data-close]').addEventListener('click', closeSheet);
        sheet.querySelector('#speed-form').addEventListener('submit', async (event) => {
            event.preventDefault();
            const speed = String(new FormData(event.target).get('speed') || '33T');
            try {
                const result = await request('/api/albums/speed', {
                    method: 'POST', body: { ids, speed },
                });
                mergeAlbums(result.albums);
                render();
                closeSheet();
            } catch (error) {
                const target = sheet.querySelector('#speed-error');
                target.hidden = false;
                target.textContent = error.message;
            }
        });
    }

    // --- Affectation d'un propriétaire ---------------------------------------

    function openOwnerAssign() {
        const ids = selectedIds();
        if (ids.length === 0) return;

        openSheet(`
            <div class="sheet-head">
                <h2>Propriétaire</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body">
                <p class="muted">${ids.length === 1 ? '1 vinyle sélectionné' : `${ids.length} vinyles sélectionnés`}</p>
                <form class="stack" id="owner-form">
                    <label>Nom<input type="text" name="owner" list="owner-options" autocomplete="off"
                                    placeholder="Nom, ou vide pour retirer" maxlength="60"></label>
                    <datalist id="owner-options">
                        ${owners().map((name) => `<option value="${esc(name)}"></option>`).join('')}
                    </datalist>
                    <p class="alert" id="owner-error" hidden></p>
                    <div class="actions">
                        <button type="submit" class="primary">Appliquer</button>
                        <button type="button" class="ghost" data-close>Annuler</button>
                    </div>
                </form>
            </div>
        `);

        sheet.querySelector('[data-close]').addEventListener('click', closeSheet);
        sheet.querySelector('#owner-form').addEventListener('submit', async (event) => {
            event.preventDefault();
            const value = String(new FormData(event.target).get('owner') || '').trim();
            try {
                const result = await request('/api/albums/owner', {
                    method: 'POST', body: { ids, owner: value },
                });
                mergeAlbums(result.albums);
                render();
                closeSheet();
            } catch (error) {
                const target = sheet.querySelector('#owner-error');
                target.hidden = false;
                target.textContent = error.message;
            }
        });
    }

    // --- Valorisation -------------------------------------------------------

    const VALUE_CHUNK = 24;

    function openValuation() {
        const ids = selectedIds();
        if (ids.length === 0) return;

        const valued = ids.filter((id) => valueOf(findAlbum(id)) !== null).length;
        const detail = ids.length === 1 ? '1 vinyle sélectionné' : `${ids.length} vinyles sélectionnés`;

        openSheet(`
            <div class="sheet-head">
                <h2>Valoriser</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body">
                <p class="muted">${esc(detail)}${valued > 0 ? ` · ${valued} déjà valorisé${valued > 1 ? 's' : ''}` : ''}</p>
                <label class="check"><input type="checkbox" id="skip-valued" checked> Ignorer les vinyles déjà valorisés</label>
                <p class="muted">Estimation indicative pour des éditions courantes, d'après l'artiste et le titre.
                   Aucune photo n'est transmise et aucune valorisation n'est lancée sans confirmation.</p>
                <div class="progress" id="value-progress" hidden><span></span></div>
                <p class="muted" id="value-status"></p>
                <p class="alert" id="value-error" hidden></p>
                <div class="actions">
                    <button type="button" class="primary" id="start-value">Lancer l'estimation</button>
                    <button type="button" class="ghost" data-close>Annuler</button>
                </div>
            </div>
        `);

        const bar = sheet.querySelector('#value-progress');
        const status = sheet.querySelector('#value-status');
        const error = sheet.querySelector('#value-error');
        const start = sheet.querySelector('#start-value');
        const cancel = sheet.querySelector('.actions [data-close]');

        sheet.querySelectorAll('[data-close]').forEach((button) => button.addEventListener('click', closeSheet));

        start.addEventListener('click', async () => {
            const skip = sheet.querySelector('#skip-valued').checked;
            start.disabled = true;
            error.hidden = true;
            status.textContent = 'Estimation en cours…';

            let priced = 0;
            let ignored = 0;
            let cost = 0;
            bar.hidden = false;

            try {
                for (let index = 0; index < ids.length; index += VALUE_CHUNK) {
                    const slice = ids.slice(index, index + VALUE_CHUNK);
                    const result = await request('/api/valuation', {
                        method: 'POST', body: { ids: slice, skip_valued: skip },
                    });

                    const updated = result.albums || [];
                    mergeAlbums(updated);
                    priced += updated.length;
                    ignored += (result.ignored || []).length;
                    cost += Number(result.metrics && result.metrics.cost_usd ? result.metrics.cost_usd : 0);

                    const done = Math.min(ids.length, index + slice.length);
                    bar.querySelector('span').style.width = `${Math.round((done / ids.length) * 100)}%`;
                    status.textContent = `${done}/${ids.length} traités…`;
                    render();
                }

                bar.hidden = true;
                const parts = [`${priced} valorisé${priced > 1 ? 's' : ''}`];
                if (ignored > 0) parts.push(`${ignored} ignoré${ignored > 1 ? 's' : ''}`);
                if (cost > 0) parts.push(`${money.format(cost)} de tokens`);
                status.textContent = parts.join(' · ');
                cancel.textContent = 'Fermer';
                start.hidden = true;
            } catch (failure) {
                bar.hidden = true;
                error.hidden = false;
                error.textContent = failure.message;
                status.textContent = '';
                start.disabled = false;
            }
        });
    }

    // --- Revalorisation de toute la collection (administration) -------------

    const REVALUE_CHUNK = 40;

    function openRevaluation() {
        const total = state.albums.length;
        if (total === 0) return;
        const valued = state.albums.filter((album) => valueOf(album) !== null).length;
        const detail = total === 1 ? '1 vinyle' : `${number.format(total)} vinyles`;
        const already = valued > 0
            ? ` · ${number.format(valued)} déjà valorisé${valued > 1 ? 's' : ''}, estimations remplacées`
            : '';

        openSheet(`
            <div class="sheet-head">
                <h2>Revaloriser la collection</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body">
                <p class="muted">Toute la collection, quels que soient les filtres et la sélection · ${esc(detail + already)}.</p>
                <p class="muted">Seuls l'artiste et le titre sont transmis, sans photo. Les anciennes estimations
                   sont conservées si la nouvelle estimation d'un vinyle échoue.</p>
                <div class="progress" id="revalue-progress" hidden><span></span></div>
                <p class="muted" id="revalue-status"></p>
                <p class="alert" id="revalue-error" hidden></p>
                <div class="actions">
                    <button type="button" class="primary" id="start-revalue">Lancer la revalorisation</button>
                    <button type="button" class="ghost" data-close>Annuler</button>
                </div>
            </div>
        `);

        const bar = sheet.querySelector('#revalue-progress');
        const status = sheet.querySelector('#revalue-status');
        const error = sheet.querySelector('#revalue-error');
        const start = sheet.querySelector('#start-revalue');
        const cancel = sheet.querySelector('.actions [data-close]');

        sheet.querySelectorAll('[data-close]').forEach((button) => button.addEventListener('click', closeSheet));

        start.addEventListener('click', async () => {
            start.disabled = true;
            error.hidden = true;
            bar.hidden = false;
            status.textContent = 'Revalorisation en cours…';

            let offset = 0;
            let priced = 0;
            let ignored = 0;
            let cost = 0;

            try {
                for (;;) {
                    const result = await request('/api/valuation', {
                        method: 'POST',
                        body: { scope: 'collection', offset, limit: REVALUE_CHUNK },
                    });

                    const updated = result.albums || [];
                    mergeAlbums(updated);
                    priced += updated.length;
                    ignored += (result.ignored || []).length;
                    cost += Number(result.metrics && result.metrics.cost_usd ? result.metrics.cost_usd : 0);

                    const remaining = Number(result.remaining || 0);
                    const done = Math.max(0, total - remaining);
                    bar.querySelector('span').style.width = `${Math.round((done / total) * 100)}%`;
                    status.textContent = `${number.format(Math.min(done, total))}/${number.format(total)} traités…`;
                    render();

                    if (remaining <= 0) break;
                    offset += REVALUE_CHUNK;
                }

                await loadCollection().catch(() => {});
                bar.hidden = true;
                const parts = [`${number.format(priced)} revalorisé${priced > 1 ? 's' : ''}`];
                if (ignored > 0) parts.push(`${number.format(ignored)} sans estimation`);
                if (cost > 0) parts.push(`${money.format(cost)} de tokens`);
                status.textContent = parts.join(' · ');
                cancel.textContent = 'Fermer';
                start.hidden = true;
            } catch (failure) {
                bar.hidden = true;
                error.hidden = false;
                error.textContent = failure.message;
                status.textContent = '';
                start.disabled = false;
            }
        });
    }

    // --- Menu ---------------------------------------------------------------

    /** Efface les données privées du navigateur avant de quitter la session. */
    function purgePrivate() {
        state.albums = [];
        state.selected = new Set();
        state.importId = null;
        state.meta = null;
        state.settings = null;
        try {
            Object.keys(localStorage)
                .filter((key) => key.startsWith('vinyle.'))
                .forEach((key) => localStorage.removeItem(key));
            sessionStorage.clear();
        } catch { /* stockage indisponible */ }
    }

    function logout() {
        if (state.busy) return;
        state.busy = true;
        purgePrivate();
        const form = document.createElement('form');
        form.method = 'post';
        form.action = basePath + '/logout';
        const token = document.createElement('input');
        token.type = 'hidden';
        token.name = '_csrf';
        token.value = csrf;
        form.appendChild(token);
        document.body.appendChild(form);
        form.submit();
    }

    function openMenu() {
        const ids = selectedIds();
        const hint = ids.length === 0
            ? 'Aucune sélection'
            : (ids.length === 1 ? '1 vinyle' : `${ids.length} vinyles`);
        const aiOff = state.meta && state.meta.available === false;
        const disabled = ids.length === 0 || aiOff ? ' disabled' : '';
        const empty = ids.length === 0 ? ' disabled' : '';
        const aiHint = aiOff ? 'IA désactivée' : null;
        const name = account.display_name || account.login || '';
        const admin = account.is_admin
            ? `<li><a href="${basePath}/admin">Administration des comptes</a></li>`
            : '';
        const writeItems = readOnly ? '' : `
                    <li><button type="button" id="menu-select">${state.selecting ? 'Quitter la sélection' : 'Sélectionner des vinyles'}</button></li>
                    <li><button type="button" id="menu-value"${disabled}>Valoriser la sélection<span class="hint">${esc(aiHint || hint)}</span></button></li>
                    <li><button type="button" id="menu-owner"${disabled}>Affecter un propriétaire<span class="hint">${esc(hint)}</span></button></li>
                    <li><button type="button" id="menu-speed"${empty}>Définir le type (33T / 45T)<span class="hint">${esc(hint)}</span></button></li>
                    <li><button type="button" id="menu-revalue"${aiOff ? ' disabled' : ''}>Revaloriser la collection<span class="hint">${esc(aiHint || (state.albums.length === 1 ? '1 vinyle' : `${number.format(state.albums.length)} vinyles`))}</span></button></li>
                    <li><button type="button" id="menu-diagnostic">Réglages et diagnostic</button></li>
                    <li><button type="button" id="menu-customize">Personnaliser ma collection</button></li>
                    <li><button type="button" id="menu-backup">Exporter, sauvegarder, restaurer</button></li>
                    <li><a href="${basePath}/share">Partager ma collection</a></li>`;
        const readOnlyNote = readOnly
            ? '<li class="menu-note muted">Lecture seule : consultation de la collection uniquement.</li>'
            : '';

        openSheet(`
            <div class="sheet-head">
                <h2>Menu</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body">
                <p class="menu-account muted">${esc(name)}</p>
                <ul class="menu">
                    ${readOnlyNote}
                    ${writeItems}
                    <li><button type="button" id="menu-account">Mon compte</button></li>
                    ${admin}
                    <li><a href="${basePath}/password">Changer mon mot de passe</a></li>
                    <li><button type="button" id="menu-logout" class="danger">Se déconnecter</button></li>
                </ul>
            </div>
        `);

        sheet.querySelector('[data-close]').addEventListener('click', closeSheet);
        const on = (selector, handler) => {
            const node = sheet.querySelector(selector);
            if (node) node.addEventListener('click', handler);
        };
        on('#menu-select', () => {
            setSelecting(!state.selecting);
            if (state.selecting) closeSheet();
        });
        on('#menu-value', openValuation);
        on('#menu-owner', openOwnerAssign);
        on('#menu-speed', openSpeedAssign);
        on('#menu-revalue', openRevaluation);
        on('#menu-diagnostic', openDiagnostic);
        on('#menu-account', openAccount);
        on('#menu-customize', openCustomize);
        on('#menu-backup', openBackupPanel);
        on('#menu-logout', logout);
    }

    // --- Réglages et diagnostic ---------------------------------------------

    function usageList(usage) {
        const categories = (usage && usage.categories) || {};
        const blocks = ['recognition', 'valuation'].map((key) => categories[key]).filter(Boolean);
        if (blocks.length === 0) return '<p class="muted">Aucune consommation enregistrée.</p>';

        const rows = blocks.map((block) => {
            const label = `<dt>${esc(block.label || block.key || '—')}</dt>`;
            if (!block.requests) return `${label}<dd class="muted">Aucun appel</dd>`;
            const last = block.last_cost_usd > 0 ? money.format(block.last_cost_usd) : '—';
            return `${label}<dd>${number.format(block.requests)} requête${block.requests > 1 ? 's' : ''} · `
                + `${number.format(block.prompt_tokens || 0)} tokens entrée · ${number.format(block.completion_tokens || 0)} sortie<br>`
                + `dernier appel ${last} · cumulé ${money.format(block.cost_usd || 0)}</dd>`;
        });

        const total = usage.total;
        if (total) {
            rows.push(`<dt>Total général</dt><dd>${number.format(total.requests || 0)} requêtes · `
                + `${number.format(total.prompt_tokens || 0)} entrée · ${number.format(total.completion_tokens || 0)} sortie<br>`
                + `${money.format(total.cost_usd || 0)} cumulés</dd>`);
        }
        return `<dl>${rows.join('')}</dl>`;
    }

    function openDiagnostic() {
        const meta = state.meta || {};
        const analyses = state.albums.map((album) => album.analysis).filter(Boolean);
        const values = state.albums.map(valueOf).filter((value) => value !== null);
        const worth = values.reduce((sum, value) => sum + value, 0);

        openSheet(`
            <div class="sheet-head">
                <h2>Réglages et diagnostic</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body">
                <dl>
                    <dt>Reconnaissance</dt><dd>${esc(meta.provider || '—')} · ${esc(meta.model || '—')}</dd>
                    <dt>Valorisation</dt><dd>${esc(meta.valuation ? meta.valuation.model : 'modèle courant')}</dd>
                    <dt>Qualité par défaut</dt><dd>${esc(meta.default_resolution || '—')}</dd>
                    <dt>Analyses</dt><dd>${number.format(analyses.length)}</dd>
                </dl>

                <h3 class="section">Consommation</h3>
                <div id="usage"><p class="muted">Chargement…</p></div>

                <h3 class="section">Collection</h3>
                <dl>
                    <dt>Vinyles valorisés</dt><dd>${number.format(values.length)} / ${number.format(state.albums.length)}</dd>
                    <dt>Valeur cumulée</dt><dd>${values.length === 0 ? '—' : euroText(worth)}</dd>
                </dl>

                <div class="actions">
                    <a class="ghost link-button" role="button" href="${basePath}/api/export.csv">Exporter en CSV</a>
                    <a class="ghost link-button" role="button" href="${basePath}/api/backup">Sauvegarder</a>
                </div>
                <p class="muted" style="margin-top:14px">Journal limité aux 500 derniers appels facturés.</p>
                <p class="muted">${esc(meta.pricing ? meta.pricing.note : '')}</p>
            </div>
        `);

        sheet.querySelector('[data-close]').addEventListener('click', closeSheet);

        const slot = () => sheet.querySelector('#usage');
        request('/api/usage')
            .then((usage) => {
                const node = slot();
                if (!node) return;
                node.innerHTML = usageList(usage);
            })
            .catch((failure) => {
                const node = slot();
                if (node) node.innerHTML = `<p class="muted">${esc(failure.message)}</p>`;
            });
    }

    // --- Préférences d'affichage partagées avec le serveur ------------------

    let displayTimer = null;

    function saveDisplay(patch) {
        if (!state.settings) {
            state.settings = { owners: [], categories: [], styles: [], display: {} };
        }
        const display = Object.assign({}, state.settings.display || {}, patch);
        // Ancien réglage propre au tri par valeur, remplacé par `sort_dir`.
        delete display.value_dir;
        state.settings.display = display;
        // Un lecteur ne peut pas enregistrer de préférences côté serveur : le stockage local suffit.
        if (readOnly) return;
        clearTimeout(displayTimer);
        displayTimer = setTimeout(() => {
            request('/api/settings', { method: 'PATCH', body: { display } })
                .then((data) => {
                    if (data && data.settings) state.settings = data.settings;
                })
                .catch((error) => console.warn(error));
        }, 500);
    }

    function sortForServer(sort) {
        return sort === 'title' ? 'album' : sort;
    }

    function sortForUi(sort) {
        return sort === 'album' ? 'title' : sort;
    }

    // --- Formats -----------------------------------------------------------

    function formatBytes(bytes) {
        const value = Number(bytes) || 0;
        if (value < 1024) return `${number.format(value)} o`;
        if (value < 1024 * 1024) return `${(value / 1024).toLocaleString('fr-FR', { maximumFractionDigits: 1 })} Ko`;
        if (value < 1024 * 1024 * 1024) return `${(value / (1024 * 1024)).toLocaleString('fr-FR', { maximumFractionDigits: 1 })} Mo`;
        return `${(value / (1024 * 1024 * 1024)).toLocaleString('fr-FR', { maximumFractionDigits: 2 })} Go`;
    }

    function euroFine(value) {
        const amount = Number(value) || 0;
        if (amount > 0 && amount < 0.01) return `${amount.toLocaleString('fr-FR', { maximumFractionDigits: 5 })} €`;
        return amount.toLocaleString('fr-FR', { style: 'currency', currency: 'EUR', maximumFractionDigits: 4 });
    }

    function monthLabel(key) {
        const match = /^(\d{4})-(\d{2})$/.exec(String(key || ''));
        return match ? `${match[2]}/${match[1]}` : (key || '—');
    }

    // --- Quotas et consommation --------------------------------------------

    function quotaValue(dimension, value) {
        const amount = Number(value) || 0;
        if (dimension.unit === 'Mo') return `${number.format(amount)} Mo`;
        if (dimension.unit === '€') return euroFine(amount);
        return number.format(amount);
    }

    function meterHtml(dimension) {
        const limited = dimension.limit !== null && Number(dimension.limit) > 0;
        const classes = ['meter'];
        if (dimension.reached) classes.push('is-reached');
        else if (dimension.near) classes.push('is-near');
        const percent = dimension.percent === null || dimension.percent === undefined ? 0 : Math.min(100, Math.max(0, Number(dimension.percent)));
        const value = limited
            ? `${quotaValue(dimension, dimension.used)} / ${quotaValue(dimension, dimension.limit)}`
            : `${quotaValue(dimension, dimension.used)} · illimité`;
        return `<div class="${classes.join(' ')}">
            <div class="meter-head">
                <span class="meter-label">${esc(dimension.label || '')}</span>
                <span class="meter-value">${esc(value)}</span>
            </div>
            <div class="meter-bar"><span style="width:${percent}%"></span></div>
        </div>`;
    }

    function metersHtml(quota) {
        if (!quota || !quota.dimensions) return '';
        return ['recognitions', 'valuations', 'budget', 'storage']
            .map((key) => quota.dimensions[key])
            .filter(Boolean)
            .map(meterHtml)
            .join('');
    }

    function quotaNotices(quota) {
        if (!quota) return '';
        const notes = [];
        const ai = quota.ai || {};
        if (ai.recognition === false) notes.push('La reconnaissance des pochettes est désactivée pour ce compte.');
        if (ai.valuation === false) notes.push('La valorisation est désactivée pour ce compte.');
        const dimensions = quota.dimensions || {};
        Object.keys(dimensions).forEach((key) => {
            const dimension = dimensions[key];
            if (dimension && dimension.reached) notes.push(`Quota atteint : ${String(dimension.label || key).toLowerCase()}.`);
        });
        if (quota.unlimited) notes.push('Aucune limite de consommation n’est configurée pour ce compte.');
        return notes.map((text) => `<p class="field-hint">${esc(text)}</p>`).join('');
    }

    function usageBlockHtml(usage) {
        const categories = (usage && usage.categories) || {};
        const blocks = ['recognition', 'valuation'].map((key) => categories[key]).filter(Boolean);
        if (blocks.length === 0) return '<p class="muted">Aucune consommation enregistrée.</p>';
        const plural = (value, word) => `${number.format(value)} ${word}${Number(value) > 1 ? 's' : ''}`;
        const rows = blocks.map((block) => {
            const label = `<dt>${esc(block.label || block.key || '—')}</dt>`;
            if (!Number(block.requests)) return `${label}<dd class="muted">Aucun appel</dd>`;
            return `${label}<dd>${plural(block.requests, 'appel')} · ${plural(block.albums || 0, 'album')}`
                + `${Number(block.failed) ? ` · ${number.format(block.failed)} échec${Number(block.failed) > 1 ? 's' : ''}` : ''}<br>`
                + `${number.format(block.prompt_tokens || 0)} tokens entrée · ${number.format(block.completion_tokens || 0)} sortie<br>`
                + `Coût estimé ${euroFine(block.cost_eur || 0)}</dd>`;
        });
        const total = usage.total;
        if (total && Number(total.requests)) {
            rows.push(`<dt>Total</dt><dd>${plural(total.requests, 'appel')} · ${plural(total.albums || 0, 'album')}<br>`
                + `${number.format(total.prompt_tokens || 0)} entrée · ${number.format(total.completion_tokens || 0)} sortie<br>`
                + `Coût estimé ${euroFine(total.cost_eur || 0)}</dd>`);
        }
        return `<dl>${rows.join('')}</dl>`;
    }

    function usageHistoryHtml(report) {
        const history = (report && report.history) || [];
        if (history.length === 0) return '';
        const rows = history.map((entry) => `<dt>${esc(monthLabel(entry.label))}</dt>`
            + `<dd>${number.format(entry.requests || 0)} appel${Number(entry.requests) > 1 ? 's' : ''} · `
            + `${number.format(entry.albums || 0)} album${Number(entry.albums) > 1 ? 's' : ''} · `
            + `${euroFine(entry.cost_eur || 0)}</dd>`).join('');
        return `<details><summary>Historique mensuel</summary><dl>${rows}</dl></details>`;
    }

    function monthOptions(report) {
        const current = (report && report.month) || '';
        const keys = [];
        if (current) keys.push(current);
        ((report && report.history) || []).forEach((entry) => {
            const key = String(entry.label || '');
            if (/^\d{4}-\d{2}$/.test(key) && !keys.includes(key)) keys.push(key);
        });
        return keys.map((key) => `<option value="${esc(key)}"${key === current ? ' selected' : ''}>${esc(monthLabel(key))}</option>`).join('');
    }

    function usageReportHtml(report) {
        if (!report) return '';
        return `<p class="field-label">Mois de ${esc(monthLabel(report.month))}</p>${usageBlockHtml(report.month_summary)}`
            + `<p class="field-label">Depuis la création du compte</p>${usageBlockHtml(report.all_time)}`
            + usageHistoryHtml(report)
            + (report.estimate_note ? `<p class="muted">${esc(report.estimate_note)}</p>` : '');
    }

    // --- Mon compte --------------------------------------------------------

    function openAccount() {
        openSheet(`
            <div class="sheet-head">
                <h2>Mon compte</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body" id="account-body"><p class="muted">Chargement…</p></div>
        `);
        sheet.querySelector('[data-close]').addEventListener('click', closeSheet);
        Promise.all([request('/api/account'), request('/api/account/identity')])
            .then(([data, identityData]) => {
                const body = sheet.querySelector('#account-body');
                if (!body) return;
                const refresh = (identity) => {
                    const current = sheet.querySelector('#account-body');
                    if (current) renderAccount(current, data.account, identity, refresh);
                };
                refresh(identityData.identity || null);
            })
            .catch((failure) => {
                const body = sheet.querySelector('#account-body');
                if (body) body.innerHTML = `<p class="muted">${esc(failure.message)}</p>`;
            });
    }

    function emailSectionHtml(identity) {
        if (!identity) return '';
        const email = identity.email || '';
        const status = email === ''
            ? "Aucune adresse enregistrée. Elle est nécessaire pour réinitialiser votre mot de passe."
            : (identity.email_verified ? 'Adresse vérifiée.' : 'Adresse non vérifiée : confirmez-la depuis l’e-mail reçu.');
        return `
            <h3 class="section">Adresse e-mail</h3>
            <form id="email-form" class="admin-form">
                <label class="field">Adresse e-mail
                    <input id="account-email" type="email" maxlength="190" autocomplete="email" value="${esc(email)}">
                </label>
                <p class="field-hint">${esc(status)}</p>
                <div class="actions">
                    <button type="submit" class="ghost">Enregistrer l’adresse</button>
                    ${email !== '' && !identity.email_verified ? '<button type="button" id="email-resend" class="ghost">Renvoyer la vérification</button>' : ''}
                </div>
                <p id="email-message" class="field-hint" hidden></p>
            </form>
        `;
    }

    function wireEmailSection(body, refresh) {
        const form = body.querySelector('#email-form');
        if (!form) return;
        const message = body.querySelector('#email-message');
        const show = (text) => {
            if (!message) return;
            message.hidden = false;
            message.textContent = text;
        };
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const input = body.querySelector('#account-email');
            const email = input.value.trim();
            if (email === '') {
                show('Adresse e-mail requise.');
                return;
            }
            try {
                const data = await request('/api/account/email', { method: 'POST', body: { email } });
                if (refresh) refresh(data.identity || null);
                const fresh = sheet.querySelector('#account-body');
                const freshMessage = fresh && fresh.querySelector('#email-message');
                if (freshMessage) {
                    freshMessage.hidden = false;
                    freshMessage.textContent = data.sent
                        ? 'Un e-mail de vérification a été envoyé.'
                        : 'Adresse enregistrée, mais l’envoi d’e-mail n’est pas disponible pour le moment.';
                }
            } catch (failure) {
                show(failure.message);
            }
        });
        const resend = body.querySelector('#email-resend');
        if (resend) {
            resend.addEventListener('click', async () => {
                try {
                    const data = await request('/api/account/email/resend', { method: 'POST', body: {} });
                    if (refresh) refresh(data.identity || null);
                    const fresh = sheet.querySelector('#account-body');
                    const freshMessage = fresh && fresh.querySelector('#email-message');
                    if (freshMessage) {
                        freshMessage.hidden = false;
                        freshMessage.textContent = data.sent
                            ? 'Un nouvel e-mail de vérification a été envoyé.'
                            : 'L’envoi d’e-mail n’est pas disponible pour le moment.';
                    }
                } catch (failure) {
                    show(failure.message);
                }
            });
        }
    }

    function renderAccount(body, summary, identity, refresh) {
        const user = summary.user || {};
        const collection = summary.collection || {};
        const albums = summary.albums || {};
        const storage = summary.storage || {};
        const quota = summary.quota || {};
        const usage = summary.usage || {};
        const created = user.created_at ? formatDate(user.created_at) : '—';
        const lastLogin = user.last_login_at ? formatDate(user.last_login_at) : 'jamais';
        const roleLabel = readOnly
            ? 'Lecteur (lecture seule)'
            : (user.role === 'admin' ? 'Administrateur du site' : 'Gestionnaire de collection');

        if (readOnly) {
            body.innerHTML = `
                <dl class="account-info">
                    <dt>Identifiant</dt><dd>${esc(user.login || '—')}</dd>
                    <dt>Rôle</dt><dd>${esc(roleLabel)}</dd>
                    <dt>Collection</dt><dd>${esc(collection.name || collectionInfo.name || '—')}</dd>
                    <dt>Vinyles</dt><dd>${number.format(state.albums.length)}</dd>
                    <dt>Compte créé le</dt><dd>${esc(created)}</dd>
                    <dt>Dernière connexion</dt><dd>${esc(lastLogin)}</dd>
                </dl>
                ${emailSectionHtml(identity)}
                <h3 class="section">Mes préférences</h3>
                <form id="account-form" class="admin-form">
                    <label class="field">Nom affiché
                        <input id="account-name" type="text" maxlength="80" value="${esc(user.display_name || '')}" required>
                    </label>
                    <div class="actions">
                        <button type="submit" class="primary">Enregistrer</button>
                        <a class="ghost link-button" role="button" href="${basePath}/password">Changer mon mot de passe</a>
                    </div>
                    <p id="account-message" class="field-hint" hidden></p>
                </form>
                <p class="muted">Les statistiques de consommation et les quotas sont réservés au gestionnaire de la collection.</p>
            `;
        } else {
            const presets = (state.meta && state.meta.presets) || [];
            const resolution = (user.preferences && user.preferences.resolution) || (state.meta && state.meta.default_resolution) || '';
            const resolutionOptions = presets.map((preset) => `<option value="${esc(preset.name)}"${preset.name === resolution ? ' selected' : ''}>${esc(preset.label || preset.name)}</option>`).join('');

            body.innerHTML = `
                <dl class="account-info">
                    <dt>Identifiant</dt><dd>${esc(user.login || '—')}</dd>
                    <dt>Rôle</dt><dd>${esc(roleLabel)}</dd>
                    <dt>Collection</dt><dd>${esc(collection.name || 'Ma collection')}</dd>
                    <dt>Vinyles</dt><dd>${number.format((albums.total || state.albums.length || 0))}${Number(albums.pending) ? ` · ${number.format(albums.pending)} à valider` : ''}</dd>
                    <dt>Stockage utilisé</dt><dd>${formatBytes(storage.bytes || 0)} · ${number.format(storage.files || 0)} fichier${Number(storage.files) > 1 ? 's' : ''}</dd>
                    <dt>Compte créé le</dt><dd>${esc(created)}</dd>
                    <dt>Dernière connexion</dt><dd>${esc(lastLogin)}</dd>
                </dl>
                ${emailSectionHtml(identity)}

                <h3 class="section">Quotas</h3>
                <div id="account-quotas" class="meters">${metersHtml(quota)}</div>
                <div id="account-quota-notes">${quotaNotices(quota)}</div>

                <h3 class="section">Consommation des API</h3>
                <label class="field">Mois
                    <select id="account-month">${monthOptions(usage)}</select>
                </label>
                <div id="account-usage">${usageReportHtml(usage)}</div>

                <h3 class="section">Mes préférences</h3>
                <form id="account-form" class="admin-form">
                    <label class="field">Nom affiché
                        <input id="account-name" type="text" maxlength="80" value="${esc(user.display_name || '')}" required>
                    </label>
                    <label class="field">Résolution de reconnaissance
                        <select id="account-resolution">${resolutionOptions}</select>
                    </label>
                    <p class="field-hint">Cette résolution est la valeur proposée par défaut lors d’un import.</p>
                    <div class="actions">
                        <button type="submit" class="primary">Enregistrer</button>
                        <a class="ghost link-button" role="button" href="${basePath}/password">Changer mon mot de passe</a>
                    </div>
                    <p id="account-message" class="field-hint" hidden></p>
                </form>
            `;

            const monthSelect = body.querySelector('#account-month');
            monthSelect.addEventListener('change', async () => {
                const message = body.querySelector('#account-message');
                try {
                    const data = await request(`/api/account/usage?month=${encodeURIComponent(monthSelect.value)}`);
                    body.querySelector('#account-usage').innerHTML = usageReportHtml(data.usage);
                    body.querySelector('#account-quotas').innerHTML = metersHtml(data.quota);
                    body.querySelector('#account-quota-notes').innerHTML = quotaNotices(data.quota);
                    if (message) message.hidden = true;
                } catch (failure) {
                    if (message) {
                        message.hidden = false;
                        message.textContent = failure.message;
                    }
                }
            });
        }

        wireEmailSection(body, refresh);

        body.querySelector('#account-form').addEventListener('submit', async (event) => {
            event.preventDefault();
            if (state.busy) return;
            state.busy = true;
            const message = body.querySelector('#account-message');
            try {
                const payload = { display_name: body.querySelector('#account-name').value.trim() };
                const resolutionSelect = body.querySelector('#account-resolution');
                if (resolutionSelect) payload.preferences = { resolution: resolutionSelect.value };
                const data = await request('/api/account', { method: 'PATCH', body: payload });
                account.display_name = data.account.user.display_name;
                if (message) {
                    message.hidden = false;
                    message.textContent = 'Préférences enregistrées.';
                }
            } catch (failure) {
                if (message) {
                    message.hidden = false;
                    message.textContent = failure.message;
                }
            } finally {
                state.busy = false;
            }
        });
    }

    // --- Personnalisation de la collection ---------------------------------

    const LIST_KINDS = {
        owner: { key: 'owners', label: 'Propriétaires', add: 'Ajouter un propriétaire', unit: 'propriétaire' },
        category: { key: 'categories', label: 'Catégories d’intercalaires', add: 'Ajouter une catégorie', unit: 'catégorie' },
        style: { key: 'styles', label: 'Styles musicaux', add: 'Ajouter un style', unit: 'style' },
    };

    function settingList(kind) {
        const key = LIST_KINDS[kind].key;
        const settings = state.settings || {};
        return Array.isArray(settings[key]) ? settings[key] : [];
    }

    function openCustomize() {
        if (readOnly) return;
        openSheet(`
            <div class="sheet-head">
                <h2>Personnaliser ma collection</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body" id="customize-body"><p class="muted">Chargement…</p></div>
        `);
        sheet.querySelector('[data-close]').addEventListener('click', closeSheet);
        request('/api/settings')
            .then((data) => {
                if (data && data.settings) state.settings = data.settings;
                renderCustomize();
            })
            .catch((failure) => {
                const body = sheet.querySelector('#customize-body');
                if (body) body.innerHTML = `<p class="muted">${esc(failure.message)}</p>`;
            });
    }

    function customizeMessage(text) {
        const node = sheet.querySelector('#customize-message');
        if (!node) return;
        node.hidden = !text;
        node.textContent = text || '';
    }

    function renderCustomize() {
        const body = sheet.querySelector('#customize-body');
        if (!body) return;
        const previous = body.querySelector('#customize-message');
        const kept = previous && !previous.hidden ? previous.textContent : '';
        const blocks = Object.keys(LIST_KINDS).map((kind) => {
            const names = settingList(kind);
            const labels = LIST_KINDS[kind];
            const rows = names.length === 0
                ? '<li class="muted">Aucune valeur enregistrée.</li>'
                : names.map((name) => `<li class="settings-item"><span>${esc(name)}</span>`
                    + `<button type="button" class="ghost" data-remove="${kind}" data-name="${esc(name)}" aria-label="Supprimer ${esc(name)}">Supprimer</button></li>`).join('');
            return `<section class="settings-block">
                <h3 class="section">${esc(labels.label)}</h3>
                <ul class="settings-list">${rows}</ul>
                <form class="settings-add" data-add="${kind}">
                    <div class="field-row">
                        <input type="text" name="value" maxlength="60" placeholder="${esc(labels.add)}" aria-label="${esc(labels.add)}">
                        <button type="submit" class="primary">Ajouter</button>
                    </div>
                </form>
                <div class="settings-reassign" data-reassign="${kind}" hidden></div>
            </section>`;
        }).join('');

        body.innerHTML = `<p id="customize-message" class="alert" hidden></p>${blocks}
            <p class="field-hint">La vue, le tri et la taille des pochettes sont enregistrés automatiquement depuis l’écran principal.</p>`;

        const message = body.querySelector('#customize-message');
        if (kept) {
            message.hidden = false;
            message.textContent = kept;
        }

        body.querySelectorAll('form[data-add]').forEach((form) => {
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                const kind = form.dataset.add;
                const input = form.querySelector('input[name="value"]');
                const value = input.value.trim();
                if (value === '') return;
                const existing = settingList(kind);
                if (existing.some((name) => normalize(name) === normalize(value))) {
                    customizeMessage('Cette valeur existe déjà.');
                    return;
                }
                try {
                    const key = LIST_KINDS[kind].key;
                    const data = await request('/api/settings', {
                        method: 'PATCH',
                        body: { [key]: existing.concat([value]) },
                    });
                    if (data && data.settings) state.settings = data.settings;
                    customizeMessage('');
                    renderCustomize();
                    render();
                } catch (failure) {
                    customizeMessage(failure.message);
                }
            });
        });

        body.querySelectorAll('button[data-remove]').forEach((button) => {
            button.addEventListener('click', () => prepareRemove(body, button.dataset.remove, button.dataset.name));
        });
    }

    function prepareRemove(body, kind, name) {
        customizeMessage('');
        const block = body.querySelector(`.settings-reassign[data-reassign="${kind}"]`);
        if (!block) return;
        block.hidden = true;
        block.innerHTML = '';

        if (kind === 'style') {
            dropSetting(body, kind, name, null);
            return;
        }

        const field = kind === 'owner' ? 'owner' : 'category';
        const used = state.albums.filter((album) => normalize(album[field] || '') === normalize(name)).length;
        const targets = settingList(kind).filter((value) => normalize(value) !== normalize(name));
        if (used === 0) {
            dropSetting(body, kind, name, null);
            return;
        }
        if (targets.length === 0) {
            customizeMessage(`${number.format(used)} album${used > 1 ? 's utilisent' : ' utilise'} cette valeur : ajoutez d’abord une autre ${LIST_KINDS[kind].unit} pour pouvoir les réaffecter.`);
            return;
        }

        block.hidden = false;
        block.innerHTML = `<p class="field-label">${number.format(used)} album${used > 1 ? 's utilisent' : ' utilise'} « ${esc(name)} ». Réaffecter vers :</p>
            <div class="field-row">
                <select data-reassign-select>${targets.map((value) => `<option value="${esc(value)}">${esc(value)}</option>`).join('')}</select>
                <button type="button" class="primary" data-reassign-confirm>Réaffecter et supprimer</button>
                <button type="button" class="ghost" data-reassign-cancel>Annuler</button>
            </div>`;
        block.querySelector('[data-reassign-confirm]').addEventListener('click', () => {
            const select = block.querySelector('[data-reassign-select]');
            dropSetting(body, kind, name, select.value);
        });
        block.querySelector('[data-reassign-cancel]').addEventListener('click', () => {
            block.hidden = true;
            block.innerHTML = '';
        });
    }

    async function dropSetting(body, kind, name, reassign) {
        if (readOnly) return;
        try {
            if (kind === 'style') {
                const key = LIST_KINDS[kind].key;
                const values = settingList(kind).filter((value) => normalize(value) !== normalize(name));
                const data = await request('/api/settings', { method: 'PATCH', body: { [key]: values } });
                if (data && data.settings) state.settings = data.settings;
            } else {
                const data = await request(`/api/settings/${kind}/remove`, {
                    method: 'POST',
                    body: { name, reassign: reassign || null },
                });
                if (data && data.settings) state.settings = data.settings;
            }
            customizeMessage('');
            renderCustomize();
            render();
            if (reassign && state.albums.length > 0) await loadCollection();
        } catch (failure) {
            customizeMessage(failure.message);
        }
    }

    // --- Exports, sauvegarde et restauration -------------------------------

    function openBackupPanel() {
        if (readOnly) return;
        openSheet(`
            <div class="sheet-head">
                <h2>Exporter, sauvegarder, restaurer</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body">
                <h3 class="section">Exporter ma collection</h3>
                <p class="muted">Les fichiers sont générés à la demande et ne contiennent aucune clé ni donnée d’un autre compte.</p>
                <p class="actions">
                    <a class="ghost link-button" role="button" href="${basePath}/api/export.csv">Inventaire CSV</a>
                    <a class="ghost link-button" role="button" href="${basePath}/api/export.json">Données JSON</a>
                </p>
                <label class="toggle"><input type="checkbox" id="backup-originals" checked> Inclure les photographies originales</label>
                <p class="field-hint">Sans les originales, la sauvegarde ZIP reste légère mais ne conserve que les pochettes recadrées et les miniatures.</p>
                <p class="actions">
                    <a class="primary link-button" role="button" id="backup-zip" href="${basePath}/api/backup?originals=1">Télécharger la sauvegarde ZIP</a>
                </p>
                <p class="muted" id="backup-size"></p>

                <h3 class="section">Restaurer une sauvegarde</h3>
                <p class="muted">La restauration remplace entièrement le contenu de votre collection. Une sauvegarde de sécurité est créée avant toute modification.</p>
                <label class="field">Archive ZIP
                    <input type="file" id="restore-file" accept=".zip,application/zip,application/x-zip-compressed">
                </label>
                <p class="actions">
                    <button type="button" class="primary" id="restore-check">Analyser l’archive</button>
                </p>
                <div id="restore-report"></div>
                <p id="restore-message" class="field-hint" hidden></p>
            </div>
        `);

        const originals = sheet.querySelector('#backup-originals');
        const zip = sheet.querySelector('#backup-zip');
        const weight = sheet.querySelector('#backup-size');
        const updateZip = () => {
            const include = originals.checked ? '1' : '0';
            zip.setAttribute('href', `${basePath}/api/backup?originals=${include}`);
            weight.textContent = include === '1'
                ? 'Inclut les originales : archive plus lourde, sauvegarde complète.'
                : 'Pochettes recadrées et miniatures uniquement.';
        };
        originals.addEventListener('change', updateZip);
        updateZip();

        let restoreToken = null;
        const reportNode = sheet.querySelector('#restore-report');
        const messageNode = sheet.querySelector('#restore-message');
        const say = (text) => {
            messageNode.hidden = !text;
            messageNode.textContent = text || '';
        };

        sheet.querySelector('#restore-check').addEventListener('click', async () => {
            const input = sheet.querySelector('#restore-file');
            const file = input.files && input.files[0];
            if (!file) {
                say('Choisissez d’abord une archive ZIP.');
                return;
            }
            say('');
            reportNode.innerHTML = '<p class="muted">Analyse de l’archive…</p>';
            const form = new FormData();
            form.append('archive', file);
            try {
                const data = await request('/api/restore/check', { method: 'POST', form });
                renderRestoreReport(reportNode, data.report || {});
                restoreToken = (data.report && data.report.token) || null;
                bindRestoreApply(reportNode, () => restoreToken, say);
            } catch (failure) {
                reportNode.innerHTML = '';
                say(failure.message);
            }
        });

        sheet.querySelector('[data-close]').addEventListener('click', closeSheet);
    }

    function renderRestoreReport(node, report) {
        const media = report.media || {};
        const bytes = report.media_bytes || {};
        const count = Number(report.album_count) || 0;
        const consequences = (report.consequences || []).map((line) => `<li>${esc(line)}</li>`).join('');
        node.innerHTML = `
            <dl class="account-info">
                <dt>Format</dt><dd>${esc(String(report.format || 'ZIP') + ' · version ' + String(report.version || '—'))}</dd>
                <dt>Collection</dt><dd>${esc(report.collection_name || '—')}</dd>
                <dt>Exportée le</dt><dd>${esc(report.exported_at ? formatDate(report.exported_at) : '—')}</dd>
                <dt>Albums</dt><dd>${number.format(count)}</dd>
                <dt>Images</dt><dd>${number.format(media.originals || 0)} originales (${formatBytes(bytes.originals || 0)}) · ${number.format(media.covers || 0)} pochettes · ${number.format(media.thumbs || 0)} miniatures</dd>
            </dl>
            <p class="field-label">Conséquences du remplacement</p>
            <ul class="restore-consequences">${consequences}</ul>
            <label class="field-label" for="restore-confirm">Saisissez RESTAURER pour confirmer</label>
            <div class="field-row">
                <input type="text" id="restore-confirm" autocomplete="off" autocapitalize="characters" placeholder="RESTAURER">
                <button type="button" class="primary" id="restore-apply" disabled>Remplacer ma collection</button>
            </div>
        `;
    }

    function bindRestoreApply(node, token, say) {
        const field = node.querySelector('#restore-confirm');
        const button = node.querySelector('#restore-apply');
        field.addEventListener('input', () => {
            button.disabled = field.value.trim().toUpperCase() !== 'RESTAURER';
        });
        button.addEventListener('click', async () => {
            const tokenValue = token();
            if (!tokenValue || button.disabled) return;
            button.disabled = true;
            say('Restauration en cours…');
            try {
                const data = await request('/api/restore/apply', {
                    method: 'POST',
                    body: { token: tokenValue, confirm: field.value.trim().toUpperCase() },
                });
                const result = data.result || {};
                const media = result.media || {};
                node.innerHTML = `<p class="alert">Collection restaurée : ${number.format(result.albums || 0)} album${Number(result.albums) > 1 ? 's' : ''}, `
                    + `${number.format(media.covers || 0)} pochette${Number(media.covers) > 1 ? 's' : ''}, ${number.format(media.thumbs || 0)} miniature${Number(media.thumbs) > 1 ? 's' : ''}.`
                    + `${result.backup ? ` Sauvegarde de sécurité : ${esc(String(result.backup))}.` : ''}</p>`;
                say('');
                state.importId = null;
                await loadCollection();
            } catch (failure) {
                say(failure.message);
                button.disabled = false;
            }
        });
    }

    // --- Démarrage ----------------------------------------------------------

    function wire() {
        $('#search').addEventListener('input', (event) => {
            state.query = event.target.value;
            $('#clear-search').hidden = state.query === '';
            render();
        });

        $('#clear-search').addEventListener('click', () => {
            $('#search').value = '';
            state.query = '';
            $('#clear-search').hidden = true;
            render();
        });

        document.querySelectorAll('.sorts-group button[data-sort]').forEach((button) => {
            button.addEventListener('click', () => {
                const sort = button.dataset.sort;
                if (state.sort === sort) {
                    // Second clic sur le tri actif : on inverse le sens.
                    state.sortDir = state.sortDir < 0 ? 1 : -1;
                } else {
                    state.sort = sort;
                    state.sortDir = naturalDir[sort] || 1;
                }
                const dir = state.sortDir < 0 ? 'desc' : 'asc';
                localStorage.setItem('vinyle.sort', state.sort);
                localStorage.setItem('vinyle.sortDir', dir);
                saveDisplay({ sort: sortForServer(state.sort), sort_dir: dir });
                render();
            });
        });

        document.querySelectorAll('.sorts-group button[data-filter]').forEach((button) => {
            button.addEventListener('click', () => {
                if (button.dataset.filter === 'pending') {
                    state.pendingOnly = !state.pendingOnly;
                } else if (button.dataset.filter === 'unvalued') {
                    state.unvaluedOnly = !state.unvaluedOnly;
                }
                render();
            });
        });

        $('#filter-owner').addEventListener('change', (event) => {
            state.owner = event.target.value;
            render();
        });

        $('#cover-size').addEventListener('input', (event) => {
            state.coverSize = Number(event.target.value) || 150;
            localStorage.setItem('vinyle.coverSize', String(state.coverSize));
            applyCoverSize();
            saveDisplay({ cover_size: state.coverSize });
        });

        $('#toggle-select').addEventListener('click', () => setSelecting(!state.selecting));

        $('#end-selection').addEventListener('click', () => setSelecting(false));
        $('#assign-owner').addEventListener('click', openOwnerAssign);

        $('#toggle-view').addEventListener('click', () => {
            state.view = state.view === 'list' ? 'grid' : 'list';
            localStorage.setItem('vinyle.view', state.view);
            saveDisplay({ view: state.view });
            render();
        });

        $('#add').addEventListener('click', () => {
            if (state.importId) {
                openImporter(state.importId);
            } else {
                openImporter(null);
            }
        });

        $('#open-menu').addEventListener('click', openMenu);

        $('#grid').addEventListener('click', (event) => {
            const card = event.target.closest('.album');
            if (!card) return;
            if (state.selecting) {
                toggleSelected(card.dataset.id);
            } else {
                openAlbum(card.dataset.id);
            }
        });

        ['#file-camera', '#file-picker'].forEach((selector) => {
            $(selector).addEventListener('change', async (event) => {
                // Copier la sélection avant de vider l'input : le FileList est vidé avec lui.
                const files = Array.from(event.target.files || []);
                event.target.value = '';
                const prepared = await prepareFiles(files, selector === '#file-camera');
                if (prepared) await handleFiles(prepared);
            });
        });

        sheet.addEventListener('click', (event) => {
            if (event.target === sheet) closeSheet();
        });
        importer.addEventListener('click', (event) => {
            if (event.target === importer) importer.close();
        });
    }

    function initCollection() {
        if (readOnly) {
            document.body.classList.add('is-readonly');
            const badge = $('#readonly-badge');
            if (badge) badge.hidden = false;
            ['#add', '#toggle-select'].forEach((selector) => {
                const node = $(selector);
                if (node) node.hidden = true;
            });
        }
        const bar = $('#collection-bar');
        const select = $('#collection-switch');
        if (!bar || !select || collections.length <= 1) return;
        select.innerHTML = collections.map((item) => {
            const role = item.role === 'manager' ? 'Gestionnaire' : 'Lecture seule';
            const manager = item.manager ? ` — ${esc(item.manager)}` : '';
            return `<option value="${esc(item.id)}"${item.id === collectionId ? ' selected' : ''}>${esc(item.name)}${manager} (${role})</option>`;
        }).join('');
        bar.hidden = false;
        select.addEventListener('change', async () => {
            const target = select.value;
            if (!target || target === collectionId) return;
            select.disabled = true;
            try {
                await request('/api/collection/select', { method: 'POST', body: { id: target } });
                purgePrivate();
                window.location.reload();
            } catch (failure) {
                select.disabled = false;
                select.value = collectionId;
                window.alert(failure.message);
            }
        });
    }

    async function bootApp() {
        wire();
        initCollection();
        // Le navigateur peut restaurer le champ de recherche sans émettre d'événement
        // (retour arrière, rechargement) : on repart de la valeur réellement affichée.
        const search = $('#search');
        if (search.value !== '') {
            state.query = search.value;
            $('#clear-search').hidden = false;
        }
        render();
        try {
            const meta = await request('/api/meta');
            state.meta = meta;
            csrf = meta.csrf || csrf;
            renderResume(meta.imports);
            const open = (meta.imports || []).find((item) => item.progress && item.progress.remaining > 0);
            if (open) state.importId = open.id;
        } catch (error) {
            console.error(error);
        }
        await loadCollection().catch((error) => {
            $('#empty').hidden = false;
            $('#empty').textContent = error.message;
        });
    }

    // Pas de restitution d'un écran privé depuis le cache de l'historique (retour arrière).
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) window.location.reload();
    });

    document.addEventListener('DOMContentLoaded', bootApp);
})();
