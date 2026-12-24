/* Mes vinyles — interface (JavaScript natif, aucune dépendance). */
(() => {
    'use strict';

    const boot = window.__APP__ || {};
    const basePath = boot.basePath || '';
    const account = boot.user || {};
    let csrf = boot.csrf || '';

    const state = {
        albums: [],
        counters: { total: 0, validated: 0, pending: 0 },
        meta: null,
        query: '',
        sort: localStorage.getItem('vinyle.sort') || 'artist',
        valueDir: localStorage.getItem('vinyle.valueDir') === 'asc' ? 1 : -1,
        view: localStorage.getItem('vinyle.view') || 'grid',
        pendingOnly: false,
        owner: '',
        unvaluedOnly: false,
        coverSize: Number(localStorage.getItem('vinyle.coverSize')) || 150,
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
        const value = Number(album && album.market ? album.market.value_eur : NaN);
        return Number.isFinite(value) && value > 0 ? value : null;
    }

    function euroText(value) {
        return euro.format(value);
    }

    function owners() {
        const names = new Map();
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

        const sorted = [...albums];
        if (state.sort === 'title') {
            sorted.sort((a, b) => collator.compare(a.album || '', b.album || '') || collator.compare(a.artist || '', b.artist || ''));
        } else if (state.sort === 'added') {
            sorted.sort((a, b) => String(b.added_at || '').localeCompare(String(a.added_at || '')));
        } else if (state.sort === 'value') {
            sorted.sort((a, b) => {
                const left = valueOf(a);
                const right = valueOf(b);
                if (left === null && right === null) return collator.compare(a.artist || '', b.artist || '');
                if (left === null) return 1;
                if (right === null) return -1;
                return state.valueDir * (left - right);
            });
        } else {
            sorted.sort((a, b) => collator.compare(a.artist || '', b.artist || '') || collator.compare(a.album || '', b.album || ''));
        }
        return sorted;
    }

    function card(album) {
        const pending = album.status !== 'validated';
        const image = coverUrl(album, 'thumb');
        const year = album.year ? `<span class="year">${esc(album.year)}</span>` : '';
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

        const albums = visibleAlbums();

        grid.className = state.view === 'list' ? 'grid list' : 'grid';
        grid.innerHTML = albums.map(card).join('');

        const empty = $('#empty');
        if (albums.length === 0) {
            empty.hidden = false;
            empty.textContent = state.albums.length === 0
                ? 'La collection est vide. Commencez par ajouter des vinyles.'
                : 'Aucun album ne correspond à cette recherche.';
        } else {
            empty.hidden = true;
        }

        const total = state.counters.total || state.albums.length;
        $('#count').textContent = total === 1 ? '1 vinyle' : `${number.format(total)} vinyles`;

        const chip = $('#filter-pending');
        chip.hidden = pending === 0;
        chip.textContent = `${pending} à valider`;
        chip.classList.toggle('is-active', state.pendingOnly);

        const valueChip = $('#filter-value');
        valueChip.hidden = valued === 0;
        valueChip.classList.toggle('is-active', state.sort === 'value');
        $('#value-dir').textContent = state.valueDir < 0 ? '↓' : '↑';

        const unvaluedChip = $('#filter-unvalued');
        unvaluedChip.hidden = valued === 0 || unvalued === 0;
        unvaluedChip.textContent = `Non valorisés · ${number.format(unvalued)}`;
        unvaluedChip.classList.toggle('is-active', state.unvaluedOnly);

        renderOwners();
        applyCoverSize();
        renderSummary(albums);

        document.body.classList.toggle('is-list', state.view === 'list');
        document.body.classList.toggle('is-selecting', state.selecting);
        $('#view-icon').innerHTML = state.view === 'list'
            ? '<path d="M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z"/>'
            : '<path d="M4 6h16M4 12h16M4 18h16"/>';

        document.querySelectorAll('.sorts button[data-sort]').forEach((button) => {
            button.classList.toggle('is-active', button.dataset.sort === state.sort);
        });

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
                <p class="muted">${[album.year || null, genres || null].filter(Boolean).map(esc).join(' · ') || 'Année et genres inconnus'}</p>
                ${album.owner ? `<p class="muted">${esc(album.owner)}</p>` : ''}
                ${pending ? '<p class="alert">Résultat à vérifier avant validation.</p>' : ''}
                <div class="actions">
                    <button type="button" class="primary" data-action="edit">Modifier</button>
                    ${pending ? '<button type="button" class="ghost" data-action="validate">Valider</button>' : ''}
                    <button type="button" class="ghost" data-action="delete">Supprimer</button>
                </div>
                <details>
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
                </details>
                <details>
                    <summary>Informations</summary>
                    <dl>
                        <dt>Propriétaire</dt><dd>${esc(album.owner || '—')}</dd>
                        <dt>Rangement</dt><dd>${esc(album.category || '—')}</dd>
                        <dt>Commentaire</dt><dd>${esc(album.comment || '—')}</dd>
                        <dt>Ajouté le</dt><dd>${esc(formatDate(album.added_at))}</dd>
                        <dt>MusicBrainz</dt><dd>${esc(album.musicbrainz_id || '—')}</dd>
                    </dl>
                </details>
                <details>
                    <summary>Diagnostic</summary>
                    ${diagnosticRows(album.analysis)}
                </details>
            </div>
        `);

        sheet.querySelector('[data-close]').addEventListener('click', closeSheet);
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
        if (ids.length === 0) return '';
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
        const aiHint = aiOff ? 'IA désactivée' : null;
        const name = account.display_name || account.login || '';
        const admin = account.is_admin
            ? `<li><a href="${basePath}/admin">Administration des comptes</a></li>`
            : '';

        openSheet(`
            <div class="sheet-head">
                <h2>Menu</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body">
                <p class="menu-account muted">${esc(name)}</p>
                <ul class="menu">
                    <li><button type="button" id="menu-select">${state.selecting ? 'Quitter la sélection' : 'Sélectionner des vinyles'}</button></li>
                    <li><button type="button" id="menu-value"${disabled}>Valoriser la sélection<span class="hint">${esc(aiHint || hint)}</span></button></li>
                    <li><button type="button" id="menu-owner"${disabled}>Affecter un propriétaire<span class="hint">${esc(hint)}</span></button></li>
                    <li><button type="button" id="menu-revalue"${aiOff ? ' disabled' : ''}>Revaloriser la collection<span class="hint">${esc(aiHint || (state.albums.length === 1 ? '1 vinyle' : `${number.format(state.albums.length)} vinyles`))}</span></button></li>
                    <li><button type="button" id="menu-diagnostic">Réglages et diagnostic</button></li>
                    <li><a href="${basePath}/api/export.csv">Exporter en CSV</a></li>
                    <li><a href="${basePath}/api/backup">Sauvegarder la collection</a></li>
                    ${admin}
                    <li><a href="${basePath}/password">Changer mon mot de passe</a></li>
                    <li><button type="button" id="menu-logout" class="danger">Se déconnecter</button></li>
                </ul>
            </div>
        `);

        sheet.querySelector('[data-close]').addEventListener('click', closeSheet);
        sheet.querySelector('#menu-select').addEventListener('click', () => {
            setSelecting(!state.selecting);
            if (state.selecting) closeSheet();
        });
        sheet.querySelector('#menu-value').addEventListener('click', openValuation);
        sheet.querySelector('#menu-owner').addEventListener('click', openOwnerAssign);
        sheet.querySelector('#menu-revalue').addEventListener('click', openRevaluation);
        sheet.querySelector('#menu-diagnostic').addEventListener('click', openDiagnostic);
        sheet.querySelector('#menu-logout').addEventListener('click', logout);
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
                    <a class="ghost" role="button" href="${basePath}/api/export.csv" style="min-height:44px;display:inline-flex;align-items:center;padding:0 14px;border-radius:6px;text-decoration:none">Exporter en CSV</a>
                    <a class="ghost" role="button" href="${basePath}/api/backup" style="min-height:44px;display:inline-flex;align-items:center;padding:0 14px;border-radius:6px;text-decoration:none">Sauvegarder</a>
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

        document.querySelectorAll('.sorts button[data-sort]').forEach((button) => {
            button.addEventListener('click', () => {
                const sort = button.dataset.sort;
                if (sort === 'pending') {
                    state.pendingOnly = !state.pendingOnly;
                } else if (sort === 'unvalued') {
                    state.unvaluedOnly = !state.unvaluedOnly;
                } else if (sort === 'value' && state.sort === 'value') {
                    state.valueDir = state.valueDir < 0 ? 1 : -1;
                    localStorage.setItem('vinyle.valueDir', state.valueDir < 0 ? 'desc' : 'asc');
                } else {
                    state.sort = sort;
                    localStorage.setItem('vinyle.sort', state.sort);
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
        });

        $('#toggle-select').addEventListener('click', () => setSelecting(!state.selecting));

        $('#end-selection').addEventListener('click', () => setSelecting(false));
        $('#assign-owner').addEventListener('click', openOwnerAssign);

        $('#toggle-view').addEventListener('click', () => {
            state.view = state.view === 'list' ? 'grid' : 'list';
            localStorage.setItem('vinyle.view', state.view);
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

    async function bootApp() {
        wire();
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
