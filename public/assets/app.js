/* Mes vinyles — interface (JavaScript natif, aucune dépendance). */
(() => {
    'use strict';

    const boot = window.__APP__ || {};
    const basePath = boot.basePath || '';
    let csrf = boot.csrf || '';

    const state = {
        albums: [],
        counters: { total: 0, validated: 0, pending: 0 },
        meta: null,
        query: '',
        sort: localStorage.getItem('vinyle.sort') || 'artist',
        view: localStorage.getItem('vinyle.view') || 'grid',
        pendingOnly: false,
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

        const sorted = [...albums];
        if (state.sort === 'title') {
            sorted.sort((a, b) => collator.compare(a.album || '', b.album || '') || collator.compare(a.artist || '', b.artist || ''));
        } else if (state.sort === 'added') {
            sorted.sort((a, b) => String(b.added_at || '').localeCompare(String(a.added_at || '')));
        } else {
            sorted.sort((a, b) => collator.compare(a.artist || '', b.artist || '') || collator.compare(a.album || '', b.album || ''));
        }
        return sorted;
    }

    function card(album) {
        const pending = album.status !== 'validated';
        const image = coverUrl(album, 'thumb');
        const year = album.year ? `<span class="year">${esc(album.year)}</span>` : '';

        return `<button type="button" class="album" data-id="${esc(album.id)}">
            <figure class="cover">
                ${image ? `<img src="${esc(image)}" alt="" loading="lazy" decoding="async">` : ''}
                ${pending ? '<span class="flag" title="À valider"></span>' : ''}
            </figure>
            <span class="meta">
                <span class="artist">${esc(album.artist || 'Artiste inconnu')}</span>
                <span class="title">${esc(album.album || 'Titre à compléter')}</span>
                ${state.view === 'list' ? year : ''}
            </span>
        </button>`;
    }

    function render() {
        const grid = $('#grid');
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

        const pending = state.counters.pending || 0;
        const chip = $('#filter-pending');
        chip.hidden = pending === 0;
        chip.textContent = `${pending} à valider`;
        chip.classList.toggle('is-active', state.pendingOnly);

        document.body.classList.toggle('is-list', state.view === 'list');
        $('#view-icon').innerHTML = state.view === 'list'
            ? '<path d="M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z"/>'
            : '<path d="M4 6h16M4 12h16M4 18h16"/>';

        document.querySelectorAll('.sorts button[data-sort]').forEach((button) => {
            button.classList.toggle('is-active', button.dataset.sort === state.sort);
        });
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
                ${pending ? '<p class="alert">Résultat à vérifier avant validation.</p>' : ''}
                <div class="actions">
                    <button type="button" class="primary" data-action="edit">Modifier</button>
                    ${pending ? '<button type="button" class="ghost" data-action="validate">Valider</button>' : ''}
                    <button type="button" class="ghost" data-action="delete">Supprimer</button>
                </div>
                <details>
                    <summary>Informations</summary>
                    <dl>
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
                    <label>Album<input type="text" name="album" value="${esc(album.album || '')}"></label>
                    <label>Année<input type="number" name="year" min="1900" max="2100" inputmode="numeric" value="${esc(album.year || '')}"></label>
                    <label>Genres et styles<input type="text" name="genres" value="${esc([...(album.genres || []), ...(album.styles || [])].join(', '))}" placeholder="rock, pop, jazz…"></label>
                    <label>Rangement<input type="text" name="category" value="${esc(album.category || '')}" placeholder="Facultatif"></label>
                    <label>Commentaire<textarea name="comment" placeholder="Facultatif">${esc(album.comment || '')}</textarea></label>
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
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const data = new FormData(form);
            const genres = String(data.get('genres') || '')
                .split(',')
                .map((value) => value.trim())
                .filter(Boolean);
            const year = String(data.get('year') || '').trim();

            const patch = {
                artist: String(data.get('artist') || '').trim(),
                album: String(data.get('album') || '').trim(),
                year: year === '' ? null : Number(year),
                genres,
                styles: [],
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
    let progress = { total: 0, done: 0 };
    let uploadFailures = 0;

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
        queue.clear();
        progress = { total: 0, done: 0 };
        uploadFailures = 0;
        importer.innerHTML = importerMarkup();
        if (!importer.open) importer.showModal();

        importer.querySelector('[data-close]').addEventListener('click', () => {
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
            entry.querySelector('img').src = coverUrl(album, 'thumb') || entry.querySelector('img').src;
            detail.textContent = [album.artist, album.album, album.year].filter(Boolean).join(' · ') || 'À compléter';
            status.textContent = 'à valider';
        }
        if (item && item.duplicate_of) {
            warn.hidden = false;
            warn.textContent = `Déjà dans la collection : ${item.duplicate_of.artist} — ${item.duplicate_of.album}`;
        }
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

    // --- Réglages -----------------------------------------------------------

    function openSettings() {
        const meta = state.meta || {};
        const analyses = state.albums.map((album) => album.analysis).filter(Boolean);
        const tokens = analyses.reduce((sum, item) => sum + (item.prompt_tokens || 0) + (item.completion_tokens || 0), 0);
        const cost = analyses.reduce((sum, item) => sum + (item.cost_usd || 0), 0);

        openSheet(`
            <div class="sheet-head">
                <h2>Réglages</h2>
                <button type="button" class="icon" data-close aria-label="Fermer">&times;</button>
            </div>
            <div class="sheet-body">
                <dl>
                    <dt>Reconnaissance</dt><dd>${esc(meta.provider || '—')} · ${esc(meta.model || '—')}</dd>
                    <dt>Qualité par défaut</dt><dd>${esc(meta.default_resolution || '—')}</dd>
                    <dt>Analyses</dt><dd>${number.format(analyses.length)}</dd>
                    <dt>Tokens cumulés</dt><dd>${number.format(tokens)}</dd>
                    <dt>Coût cumulé</dt><dd>${money.format(cost)}</dd>
                </dl>
                <div class="actions">
                    <a class="ghost" role="button" href="${basePath}/api/export.csv" style="min-height:44px;display:inline-flex;align-items:center;padding:0 14px;border-radius:6px;text-decoration:none">Exporter en CSV</a>
                    <a class="ghost" role="button" href="${basePath}/api/backup" style="min-height:44px;display:inline-flex;align-items:center;padding:0 14px;border-radius:6px;text-decoration:none">Sauvegarder</a>
                </div>
                <p class="muted" style="margin-top:14px">${esc(meta.pricing ? meta.pricing.note : '')}</p>
                <div class="actions">
                    <a class="ghost" role="button" href="${basePath}/logout" style="min-height:44px;display:inline-flex;align-items:center;padding:0 14px;border-radius:6px;text-decoration:none;color:var(--danger)">Se déconnecter</a>
                </div>
            </div>
        `);

        sheet.querySelector('[data-close]').addEventListener('click', closeSheet);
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
                if (button.dataset.sort === 'pending') {
                    state.pendingOnly = !state.pendingOnly;
                } else {
                    state.sort = button.dataset.sort;
                    localStorage.setItem('vinyle.sort', state.sort);
                }
                render();
            });
        });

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

        $('#open-settings').addEventListener('click', openSettings);

        $('#grid').addEventListener('click', (event) => {
            const card = event.target.closest('.album');
            if (card) openAlbum(card.dataset.id);
        });

        ['#file-camera', '#file-picker'].forEach((selector) => {
            $(selector).addEventListener('change', async (event) => {
                // Copier la sélection avant de vider l'input : le FileList est vidé avec lui.
                const files = Array.from(event.target.files || []);
                event.target.value = '';
                await handleFiles(files);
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

    document.addEventListener('DOMContentLoaded', bootApp);
})();
