(() => {
    'use strict';

    const boot = window.__ADMIN__ || {};
    const basePath = (boot.basePath || '').replace(/\/$/, '');
    let csrf = boot.csrf || '';
    let users = [];

    const status = document.getElementById('admin-status');
    const errorBox = document.getElementById('admin-error');
    const secret = document.getElementById('secret');
    const list = document.getElementById('accounts');
    const form = document.getElementById('create-account');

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

    function formatDate(value) {
        if (!value) return 'jamais';
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) return '—';
        return date.toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric' });
    }

    function describe(user) {
        const parts = [];
        parts.push(user.role === 'admin' ? 'Administrateur' : 'Gestionnaire');
        parts.push('Collection : ' + (user.collection_name || '—'));
        parts.push('Dernière connexion : ' + formatDate(user.last_login_at));
        if (user.must_change_password) parts.push('Mot de passe temporaire à changer');
        return parts.join(' · ');
    }

    function button(label, action, id, extra = {}) {
        const el = document.createElement('button');
        el.type = 'button';
        el.dataset.action = action;
        el.dataset.id = id;
        el.textContent = label;
        if (extra.className) el.className = extra.className;
        if (extra.disabled) el.disabled = true;
        return el;
    }

    function render() {
        list.textContent = '';
        users.forEach((user) => {
            const item = document.createElement('li');
            item.className = 'account' + (user.active ? '' : ' is-off');

            const head = document.createElement('div');
            head.className = 'account-head';
            const name = document.createElement('strong');
            name.textContent = user.display_name || user.login;
            head.appendChild(name);
            const login = document.createElement('span');
            login.className = 'muted';
            login.textContent = '@' + user.login + (user.is_self ? ' (vous)' : '');
            head.appendChild(login);
            item.appendChild(head);

            const state = document.createElement('span');
            state.className = 'badge' + (user.active ? ' is-on' : '');
            state.textContent = user.active ? 'Actif' : 'Désactivé';
            const ai = document.createElement('span');
            ai.className = 'badge' + (user.ai_enabled ? ' is-on' : '');
            ai.textContent = user.ai_enabled ? 'IA activée' : 'IA désactivée';
            const badges = document.createElement('div');
            badges.className = 'account-badges';
            badges.append(state, ai);
            item.appendChild(badges);

            const meta = document.createElement('span');
            meta.className = 'muted';
            meta.textContent = describe(user);
            item.appendChild(meta);

            const actions = document.createElement('div');
            actions.className = 'account-actions';
            if (!user.is_self) {
                actions.appendChild(button(user.active ? 'Désactiver' : 'Activer', 'active', user.id, { className: user.active ? 'ghost' : 'primary' }));
                actions.appendChild(button('Nouveau mot de passe temporaire', 'password', user.id, { className: 'ghost' }));
            }
            actions.appendChild(button(user.ai_enabled ? 'Désactiver l\'IA' : 'Activer l\'IA', 'ai', user.id, { className: 'ghost' }));
            item.appendChild(actions);

            list.appendChild(item);
        });
    }

    function load() {
        status.textContent = 'Chargement des comptes…';
        api('/api/admin/users').then((data) => {
            users = Array.isArray(data.users) ? data.users : [];
            status.textContent = users.length + (users.length > 1 ? ' comptes' : ' compte');
            render();
        }).catch((error) => {
            status.textContent = '';
            showError(error.message);
        });
    }

    function replaceUser(updated) {
        if (!updated || !updated.id) return;
        users = users.map((user) => {
            if (user.id !== updated.id) return user;
            return Object.assign({}, user, updated, {
                collection_name: user.collection_name,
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
                .then((data) => { replaceUser(data.user); status.textContent = next ? 'Compte activé.' : 'Compte désactivé.'; })
                .catch((error) => { status.textContent = ''; showError(error.message); });
            return;
        }

        if (action === 'ai') {
            const next = !target.ai_enabled;
            status.textContent = 'Mise à jour…';
            api('/api/admin/users/' + encodeURIComponent(id) + '/ai', { method: 'POST', body: { enabled: next } })
                .then((data) => { replaceUser(data.user); status.textContent = next ? 'Fonctionnalités IA activées.' : 'Fonctionnalités IA désactivées.'; })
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

    if (list) {
        list.addEventListener('click', (event) => {
            const trigger = event.target.closest('button[data-action]');
            if (trigger) act(trigger.dataset.action, trigger.dataset.id);
        });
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
                    }
                })
                .catch((error) => { status.textContent = ''; showError(error.message); });
        });
    }

    load();
})();
