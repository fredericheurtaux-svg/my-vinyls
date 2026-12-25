(() => {
    'use strict';

    const boot = window.__ADMIN__ || {};
    const basePath = (boot.basePath || '').replace(/\/$/, '');
    let csrf = boot.csrf || '';
    let users = [];
    let overview = null;
    const openDetails = new Set();

    const status = document.getElementById('admin-status');
    const errorBox = document.getElementById('admin-error');
    const secret = document.getElementById('secret');
    const list = document.getElementById('accounts');
    const form = document.getElementById('create-account');
    const overviewTotals = document.getElementById('overview-totals');
    const overviewAlerts = document.getElementById('overview-alerts');

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function listOf(value) {
        if (Array.isArray(value)) return value;
        return value && typeof value === 'object' ? Object.values(value) : [];
    }

    function showError(message) {
        errorBox.textContent = message || '';
        errorBox.hidden = !message;
    }

    function showSecret(message) {
        secret.textContent = message || '';
        secret.hidden = !message;
    }

    function api(path, options = {}) {
        const init = {
            method: options.method || 'GET',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        };
        if (options.body !== undefined) {
            init.headers['Content-Type'] = 'application/json';
            init.headers['X-CSRF-Token'] = csrf;
            init.body = JSON.stringify(options.body);
        } else if (init.method !== 'GET') {
            init.headers['X-CSRF-Token'] = csrf;
        }
        return fetch(basePath + path, init).then(async (response) => {
            let data = {};
            try { data = await response.json(); } catch { /* réponse vide */ }
            if (response.status === 401) {
                window.location.href = basePath + '/login';
                throw new Error('Session expirée.');
            }
            if (!response.ok) {
                throw new Error(data.error || 'Une erreur est survenue.');
            }
            if (data.csrf) csrf = data.csrf;
            return data;
        });
    }

    function formatDate(value, withTime = false) {
        if (!value) return 'jamais';
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) return '—';
        const options = { day: '2-digit', month: '2-digit', year: 'numeric' };
        if (withTime) {
            options.hour = '2-digit';
            options.minute = '2-digit';
        }
        return date.toLocaleDateString('fr-FR', options);
    }

    function fmtNumber(value, digits = 0) {
        const number = Number(value) || 0;
        return number.toLocaleString('fr-FR', { minimumFractionDigits: digits, maximumFractionDigits: digits });
    }

    function fmtEuro(value) {
        const number = Number(value) || 0;
        const digits = number > 0 && number < 0.01 ? 4 : 2;
        return number.toLocaleString('fr-FR', { minimumFractionDigits: digits, maximumFractionDigits: digits }) + ' €';
    }

    function fmtBytes(bytes) {
        const value = Number(bytes) || 0;
        if (value < 1024) return value + ' o';
        const units = ['Ko', 'Mo', 'Go', 'To'];
        let size = value / 1024;
        let index = 0;
        while (size >= 1024 && index < units.length - 1) {
            size /= 1024;
            index += 1;
        }
        return size.toLocaleString('fr-FR', { maximumFractionDigits: size >= 100 ? 0 : 1 }) + ' ' + units[index];
    }

    function fmtTokens(bucket) {
        const prompt = Number(bucket.prompt_tokens) || 0;
        const completion = Number(bucket.completion_tokens) || 0;
        return fmtNumber(prompt) + ' + ' + fmtNumber(completion) + ' tokens';
    }

    function quotaValue(dim, value) {
        if (value === null || value === undefined) return '—';
        if (dim.currency) return fmtEuro(value);
        const amount = Number(value) || 0;
        const text = Number.isInteger(amount) ? fmtNumber(amount, 0) : fmtNumber(amount, amount < 1 ? 2 : 1);
        return dim.unit === 'Mo' ? text + ' Mo' : text;
    }

    function meter(dim) {
        const unlimited = dim.limit === null || dim.limit === undefined;
        const className = 'meter' + (dim.reached ? ' is-reached' : (dim.near ? ' is-near' : ''));
        const box = el('div', className);
        const head = el('div', 'meter-head');
        head.appendChild(el('span', 'meter-label', dim.label));
        const both = quotaValue(dim, dim.used) + ' / ' + (unlimited ? 'illimité' : quotaValue(dim, dim.limit));
        head.appendChild(el('span', 'meter-value', both));
        box.appendChild(head);
        if (!unlimited) {
            const bar = el('div', 'meter-bar');
            const fill = el('span');
            fill.style.width = Math.max(0, Math.min(100, Number(dim.percent) || 0)) + '%';
            bar.appendChild(fill);
            box.appendChild(bar);
        }
        return box;
    }

    function consumptionLine(label, bucket) {
        const parts = [];
        parts.push(fmtNumber(bucket.requests) + (Number(bucket.requests) > 1 ? ' appels API' : ' appel API'));
        parts.push(fmtNumber(bucket.albums) + (Number(bucket.albums) > 1 ? ' albums' : ' album'));
        parts.push(fmtTokens(bucket));
        parts.push('coût estimé ' + fmtEuro(bucket.cost_eur));
        return label + ' : ' + parts.join(' · ');
    }

    function describe(user) {
        const parts = [];
        parts.push(user.role === 'admin' ? 'Administrateur' : 'Gestionnaire');
        parts.push('Collection : ' + (user.collection_name || '—'));
        if (user.email) parts.push('E-mail : ' + user.email + (user.email_verified ? ' (vérifiée)' : ' (non vérifiée)'));
        else parts.push('Aucune adresse e-mail');
        parts.push('Créé le ' + formatDate(user.created_at));
        parts.push('Dernière connexion : ' + formatDate(user.last_login_at, true));
        if (user.must_change_password) parts.push('Mot de passe temporaire à changer');
        return parts.join(' · ');
    }

    function button(label, action, id, extra = {}) {
        const node = el('button', extra.className || '', label);
        node.type = 'button';
        node.dataset.action = action;
        node.dataset.id = id;
        if (extra.disabled) node.disabled = true;
        return node;
    }

    function field(labelText, input, hint) {
        const wrap = el('label', 'field');
        wrap.appendChild(el('span', 'field-label', labelText));
        wrap.appendChild(input);
        if (hint) wrap.appendChild(el('span', 'field-hint muted', hint));
        return wrap;
    }

    function numberInput(name, value, step) {
        const input = document.createElement('input');
        input.type = 'number';
        input.name = name;
        input.min = '0';
        input.step = step || '1';
        input.placeholder = 'illimité';
        input.inputMode = step ? 'decimal' : 'numeric';
        if (value !== null && value !== undefined) input.value = String(value);
        return input;
    }

    function checkInput(name, label, checked) {
        const wrap = el('label', 'check');
        const input = document.createElement('input');
        input.type = 'checkbox';
        input.name = name;
        input.checked = Boolean(checked);
        wrap.append(input, el('span', '', label));
        return { wrap, input };
    }

    function quotaForm(user) {
        const limits = (user.quota && user.quota.limits) || {};
        const formNode = document.createElement('form');
        formNode.dataset.form = 'quotas';
        formNode.dataset.id = user.id;
        formNode.className = 'admin-form';

        const grid = el('div', 'field-grid');
        const recognition = numberInput('recognition_per_month', limits.recognition_per_month);
        const valuation = numberInput('valuation_albums_per_month', limits.valuation_albums_per_month);
        const budget = numberInput('budget_eur_per_month', limits.budget_eur_per_month, '0.01');
        const storage = numberInput('storage_mb', limits.storage_mb);
        grid.append(
            field('Reconnaissances / mois', recognition),
            field('Albums valorisés / mois', valuation),
            field('Budget mensuel (€)', budget),
            field('Stockage (Mo)', storage),
        );
        formNode.appendChild(grid);
        formNode.appendChild(el('p', 'field-hint muted', 'Laisser vide pour « illimité ».'));

        const aiRecognition = checkInput('ai_recognition', 'Autoriser la reconnaissance IA', limits.ai_recognition);
        const aiValuation = checkInput('ai_valuation', 'Autoriser la valorisation IA', limits.ai_valuation);
        const unlimited = checkInput('unlimited', 'Aucune limite (illimité)', limits.unlimited);
        const checks = el('div', 'checks');
        checks.append(aiRecognition.wrap, aiValuation.wrap, unlimited.wrap);
        formNode.appendChild(checks);

        const actions = el('div', 'account-actions');
        const save = el('button', 'primary', 'Enregistrer les quotas');
        save.type = 'submit';
        actions.append(save, button('Rétablir les valeurs par défaut', 'quota-reset', user.id, { className: 'ghost' }));
        formNode.appendChild(actions);

        return formNode;
    }

    function profileForm(user) {
        const formNode = document.createElement('form');
        formNode.dataset.form = 'profile';
        formNode.dataset.id = user.id;
        formNode.className = 'admin-form';

        const name = document.createElement('input');
        name.type = 'text';
        name.name = 'display_name';
        name.maxLength = 80;
        name.value = user.display_name || '';

        const collection = document.createElement('input');
        collection.type = 'text';
        collection.name = 'collection_name';
        collection.maxLength = 80;
        collection.value = user.collection_name || '';

        const grid = el('div', 'field-grid');
        grid.append(field('Nom affiché', name), field('Nom de la collection', collection));
        formNode.appendChild(grid);

        const actions = el('div', 'account-actions');
        const save = el('button', 'primary', 'Enregistrer le profil');
        save.type = 'submit';
        actions.append(save);
        formNode.appendChild(actions);

        return formNode;
    }

    function detailsFor(user) {
        const details = document.createElement('details');
        details.className = 'account-details';
        details.dataset.details = user.id;
        if (openDetails.has(user.id)) details.open = true;
        details.appendChild(el('summary', '', 'Quotas, consommation et profil'));
        details.appendChild(el('h3', '', 'Quotas du compte'));
        details.appendChild(quotaForm(user));
        details.appendChild(el('h3', '', 'Profil et collection'));
        details.appendChild(profileForm(user));
        return details;
    }

    function renderAccount(user) {
        const item = el('li', 'account' + (user.active ? '' : ' is-off'));

        const head = el('div', 'account-head');
        head.appendChild(el('strong', '', user.display_name || user.login));
        head.appendChild(el('span', 'muted', '@' + user.login + (user.is_self ? ' (vous)' : '')));
        item.appendChild(head);

        const badges = el('div', 'account-badges');
        badges.append(
            el('span', 'badge' + (user.active ? ' is-on' : ''), user.active ? 'Actif' : 'Désactivé'),
            el('span', 'badge' + (user.ai_enabled ? ' is-on' : ''), user.ai_enabled ? 'IA activée' : 'IA désactivée'),
        );
        if (user.quota && user.quota.unlimited) badges.appendChild(el('span', 'badge is-on', 'Sans limite'));
        item.appendChild(badges);

        item.appendChild(el('span', 'muted', describe(user)));

        const stats = [];
        if (user.albums !== undefined) stats.push(fmtNumber(user.albums) + (Number(user.albums) > 1 ? ' vinyles' : ' vinyle'));
        if (user.storage) stats.push('Stockage : ' + fmtNumber(user.storage.used_mb, 1) + ' Mo');
        if (stats.length) item.appendChild(el('span', 'account-line', stats.join(' · ')));

        const consumption = user.consumption;
        if (consumption) {
            const monthKey = consumption.month_key || '';
            item.appendChild(el('span', 'account-line muted', consumptionLine('Ce mois (' + monthKey + ')', consumption.month)));
            item.appendChild(el('span', 'account-line muted', consumptionLine('Depuis la création', consumption.all_time)));
        }

        if (user.quota) {
            const dimensions = listOf(user.quota.dimensions);
            if (dimensions.length) {
                const meters = el('div', 'meters');
                dimensions.forEach((dim) => meters.appendChild(meter(dim)));
                item.appendChild(meters);
            }
        }

        const actions = el('div', 'account-actions');
        if (!user.is_self) {
            actions.appendChild(button(user.active ? 'Désactiver' : 'Activer', 'active', user.id, { className: user.active ? 'ghost' : 'primary' }));
            actions.appendChild(button('Nouveau mot de passe temporaire', 'password', user.id, { className: 'ghost' }));
        }
        actions.appendChild(button(user.ai_enabled ? 'Désactiver l\'IA' : 'Activer l\'IA', 'ai', user.id, { className: 'ghost' }));
        item.appendChild(actions);

        item.appendChild(detailsFor(user));
        return item;
    }

    function render() {
        list.textContent = '';
        users.forEach((user) => list.appendChild(renderAccount(user)));
    }

    function statCard(label, value, hint) {
        const card = el('div', 'stat-card');
        card.appendChild(el('span', 'stat-label', label));
        card.appendChild(el('strong', 'stat-value', value));
        if (hint) card.appendChild(el('span', 'stat-hint muted', hint));
        return card;
    }

    function renderOverview() {
        if (!overviewTotals || !overviewAlerts) return;
        overviewTotals.textContent = '';
        overviewAlerts.textContent = '';
        if (!overview) {
            overviewTotals.appendChild(el('p', 'muted', 'Statistiques indisponibles.'));
            return;
        }

        const totals = overview.totals || {};
        const month = totals.month || {};
        const allTime = totals.all_time || {};
        overviewTotals.append(
            statCard('Comptes actifs', fmtNumber(totals.active) + ' / ' + fmtNumber(totals.accounts), fmtNumber(totals.disabled) + ' désactivé' + (Number(totals.disabled) > 1 ? 's' : '')),
            statCard('Vinyles', fmtNumber(totals.albums), 'Toutes collections'),
            statCard('Stockage global', fmtBytes(totals.storage_bytes), fmtNumber(totals.storage_mb, 1) + ' Mo'),
            statCard('Coût IA du mois', fmtEuro(month.cost_eur), (totals.month_key || '') + ' · ' + fmtNumber(month.requests) + ' appel' + (Number(month.requests) > 1 ? 's' : '')),
            statCard('Coût IA cumulé', fmtEuro(allTime.cost_eur), fmtNumber(allTime.requests) + ' appel' + (Number(allTime.requests) > 1 ? 's' : '')),
            statCard('Albums traités (mois)', fmtNumber(month.albums), 'Reconnaissance et valorisation'),
        );

        const alerts = Array.isArray(overview.alerts) ? overview.alerts : [];
        if (!alerts.length) {
            overviewAlerts.appendChild(el('li', 'muted', 'Aucun quota proche de la limite.'));
            return;
        }
        alerts.forEach((alert) => {
            const item = el('li', 'alert-item');
            item.appendChild(el('span', 'alert-who', (alert.display_name || alert.login) + ' (@' + alert.login + ')'));
            item.appendChild(meter({
                label: alert.label,
                unit: alert.unit,
                used: alert.used,
                limit: alert.limit,
                percent: alert.percent,
                reached: alert.reached,
                near: !alert.reached,
                currency: alert.dimension === 'budget',
            }));
            overviewAlerts.appendChild(item);
        });
    }

    function loadOverview() {
        api('/api/admin/overview').then((data) => {
            overview = data;
            renderOverview();
        }).catch(() => {
            overview = null;
            renderOverview();
        });
    }

    function load() {
        status.textContent = 'Chargement des comptes…';
        api('/api/admin/overview').then((data) => {
            overview = data;
            users = Array.isArray(data.accounts) ? data.accounts : [];
            status.textContent = users.length + (users.length > 1 ? ' comptes' : ' compte');
            render();
            renderOverview();
        }).catch((error) => {
            status.textContent = '';
            showError(error.message);
            renderOverview();
        });
    }

    function replaceUser(updated) {
        if (!updated || !updated.id) return;
        users = users.map((user) => {
            if (user.id !== updated.id) return user;
            return Object.assign({}, user, updated, {
                collection_name: updated.collection_name || user.collection_name,
                is_self: user.is_self,
            });
        });
        render();
    }

    function act(action, id) {
        const target = users.find((user) => user.id === id);
        if (!target) return;
        showError('');
        showSecret('');

        if (action === 'active') {
            const next = !target.active;
            if (!next && !window.confirm('Désactiver le compte de ' + (target.display_name || target.login) + ' ? Sa session sera immédiatement fermée.')) return;
            status.textContent = 'Mise à jour…';
            api('/api/admin/users/' + encodeURIComponent(id) + '/active', { method: 'POST', body: { active: next } })
                .then((data) => { replaceUser(data.user); status.textContent = next ? 'Compte activé.' : 'Compte désactivé.'; loadOverview(); })
                .catch((error) => { status.textContent = ''; showError(error.message); });
            return;
        }

        if (action === 'ai') {
            const next = !target.ai_enabled;
            status.textContent = 'Mise à jour…';
            api('/api/admin/users/' + encodeURIComponent(id) + '/ai', { method: 'POST', body: { enabled: next } })
                .then((data) => { replaceUser(data.user); status.textContent = next ? 'Fonctionnalités IA activées.' : 'Fonctionnalités IA désactivées.'; loadOverview(); })
                .catch((error) => { status.textContent = ''; showError(error.message); });
            return;
        }

        if (action === 'quota-reset') {
            if (!window.confirm('Rétablir les quotas par défaut de ' + (target.display_name || target.login) + ' ?')) return;
            status.textContent = 'Mise à jour…';
            api('/api/admin/users/' + encodeURIComponent(id) + '/quotas', { method: 'POST', body: { reset: true } })
                .then((data) => { replaceUser(data.user); status.textContent = 'Quotas réinitialisés.'; loadOverview(); })
                .catch((error) => { status.textContent = ''; showError(error.message); });
            return;
        }

        if (action === 'password') {
            if (!window.confirm('Générer un nouveau mot de passe temporaire pour ' + (target.display_name || target.login) + ' ? Son mot de passe actuel ne fonctionnera plus et sa session sera fermée.')) return;
            status.textContent = 'Génération…';
            api('/api/admin/users/' + encodeURIComponent(id) + '/password', { method: 'POST', body: {} })
                .then((data) => {
                    replaceUser(data.user);
                    status.textContent = '';
                    showSecret('Mot de passe temporaire de ' + (target.login) + ' : ' + data.password + ' — à communiquer maintenant, il ne sera plus affiché.');
                })
                .catch((error) => { status.textContent = ''; showError(error.message); });
        }
    }

    function numberOrNull(raw) {
        const value = String(raw || '').trim().replace(',', '.');
        if (value === '') return null;
        const number = Number(value);
        return Number.isFinite(number) ? number : null;
    }

    function submitQuotas(formNode, id) {
        const body = {
            quotas: {
                recognition_per_month: numberOrNull(formNode.elements.recognition_per_month.value),
                valuation_albums_per_month: numberOrNull(formNode.elements.valuation_albums_per_month.value),
                budget_eur_per_month: numberOrNull(formNode.elements.budget_eur_per_month.value),
                storage_mb: numberOrNull(formNode.elements.storage_mb.value),
                ai_recognition: formNode.elements.ai_recognition.checked,
                ai_valuation: formNode.elements.ai_valuation.checked,
                unlimited: formNode.elements.unlimited.checked,
            },
        };
        status.textContent = 'Enregistrement…';
        api('/api/admin/users/' + encodeURIComponent(id) + '/quotas', { method: 'POST', body })
            .then((data) => { replaceUser(data.user); status.textContent = 'Quotas enregistrés.'; loadOverview(); })
            .catch((error) => { status.textContent = ''; showError(error.message); });
    }

    function submitProfile(formNode, id) {
        const body = {
            display_name: formNode.elements.display_name.value.trim(),
            collection_name: formNode.elements.collection_name.value.trim(),
        };
        status.textContent = 'Enregistrement…';
        api('/api/admin/users/' + encodeURIComponent(id), { method: 'PATCH', body })
            .then((data) => { replaceUser(data.user); status.textContent = 'Profil enregistré.'; loadOverview(); })
            .catch((error) => { status.textContent = ''; showError(error.message); });
    }

    if (list) {
        list.addEventListener('click', (event) => {
            const trigger = event.target.closest('button[data-action]');
            if (trigger) act(trigger.dataset.action, trigger.dataset.id);
        });
        list.addEventListener('submit', (event) => {
            const formNode = event.target.closest('form[data-form]');
            if (!formNode) return;
            event.preventDefault();
            showError('');
            showSecret('');
            if (formNode.dataset.form === 'quotas') submitQuotas(formNode, formNode.dataset.id);
            if (formNode.dataset.form === 'profile') submitProfile(formNode, formNode.dataset.id);
        });
        list.addEventListener('toggle', (event) => {
            const details = event.target;
            if (!details || !details.dataset || !details.dataset.details) return;
            if (details.open) openDetails.add(details.dataset.details);
            else openDetails.delete(details.dataset.details);
        }, true);
    }

    if (form) {
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            showError('');
            showSecret('');
            const body = {
                login: form.elements.login.value.trim(),
                display_name: form.elements.display_name.value.trim(),
                role: form.elements.role.value,
                collection: form.elements.collection.value.trim(),
            };
            status.textContent = 'Création…';
            api('/api/admin/users', { method: 'POST', body })
                .then((data) => {
                    if (data.user) {
                        data.user.collection_name = data.user.collection_name || body.collection;
                        users = users.concat([data.user]);
                        render();
                        status.textContent = 'Compte créé.';
                        showSecret('Mot de passe temporaire de ' + data.user.login + ' : ' + data.password + ' — à communiquer maintenant, il ne sera plus affiché.');
                        form.reset();
                        loadOverview();
                    }
                })
                .catch((error) => { status.textContent = ''; showError(error.message); });
        });
    }

    load();
})();
