(() => {
    'use strict';

    const boot = window.__SHARE__ || {};
    const basePath = (boot.basePath || '').replace(/\/$/, '');
    let csrf = boot.csrf || '';
    let list = [];

    const status = document.getElementById('share-status');
    const errorBox = document.getElementById('share-error');
    const linkBox = document.getElementById('share-link');
    const listNode = document.getElementById('share-list');
    const form = document.getElementById('invite-form');

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function showError(message) {
        errorBox.textContent = message || '';
        errorBox.hidden = !message;
    }

    function showLink(message) {
        linkBox.textContent = message || '';
        linkBox.hidden = !message;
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
        if (!value) return '—';
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) return '—';
        return date.toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric' });
    }

    function formatDateTime(value) {
        if (!value) return '—';
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) return '—';
        return date.toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    }

    const STATUS_LABELS = {
        pending: 'Invitation en attente',
        expired: 'Invitation expirée',
        active: 'Accès actif',
    };

    function render() {
        listNode.replaceChildren();
        if (!list.length) {
            const empty = el('li', 'muted', 'Aucun lecteur pour le moment.');
            listNode.append(empty);
            return;
        }

        for (const entry of list) {
            const item = el('li', 'account share-entry');
            const head = el('div', 'account-head');
            head.append(el('strong', null, entry.display_name || entry.email || 'Sans nom'));
            head.append(el('span', 'badge ' + (entry.status === 'active' ? 'ok' : 'warn'), STATUS_LABELS[entry.status] || entry.status));
            item.append(head);

            const meta = el('p', 'muted');
            const parts = [entry.email || ''];
            if (entry.kind === 'access') {
                parts.push('Accès depuis le ' + formatDate(entry.accepted_at || entry.invited_at));
                parts.push('Dernière consultation : ' + (entry.last_access_at ? formatDateTime(entry.last_access_at) : 'jamais'));
            } else {
                parts.push('Invité le ' + formatDate(entry.invited_at));
                parts.push('Expire le ' + formatDateTime(entry.expires_at));
            }
            meta.textContent = parts.join(' · ');
            item.append(meta);

            const actions = el('div', 'share-actions');
            if (entry.kind === 'invitation') {
                const resend = el('button', 'ghost', 'Renvoyer');
                resend.type = 'button';
                resend.addEventListener('click', () => act('/api/share/resend', { id: entry.invitation_id }, 'Invitation renvoyée.'));
                const cancel = el('button', 'danger', 'Annuler');
                cancel.type = 'button';
                cancel.addEventListener('click', () => {
                    if (!window.confirm('Annuler l\'invitation de ' + (entry.email || '') + ' ?')) return;
                    act('/api/share/cancel', { id: entry.invitation_id }, 'Invitation annulée.');
                });
                actions.append(resend, cancel);
            } else {
                const revoke = el('button', 'danger', 'Retirer l\'accès');
                revoke.type = 'button';
                revoke.addEventListener('click', () => {
                    if (!window.confirm('Retirer l\'accès de ' + (entry.display_name || entry.email || '') + ' ? Cette personne ne pourra plus consulter la collection.')) return;
                    act('/api/share/revoke', { user_id: entry.user_id }, 'Accès retiré.');
                });
                actions.append(revoke);
            }
            item.append(actions);
            listNode.append(item);
        }
    }

    function act(path, body, message) {
        showError('');
        showLink('');
        status.textContent = 'Traitement…';
        api(path, { method: 'POST', body }).then((data) => {
            if (data.list) {
                list = data.list;
                render();
            }
            status.textContent = message;
            if (!data.sent && data.link) {
                showLink('E-mail non envoyé. Lien à transmettre : ' + data.link);
            }
        }).catch((error) => {
            status.textContent = '';
            showError(error.message);
        });
    }

    function load() {
        status.textContent = 'Chargement…';
        api('/api/share').then((data) => {
            list = data.list || [];
            render();
            status.textContent = data.mail_configured ? '' : 'L\'envoi d\'e-mails n\'est pas encore configuré sur ce serveur : les liens d\'invitation vous seront affichés pour les transmettre vous-même.';
        }).catch((error) => {
            status.textContent = '';
            showError(error.message);
        });
    }

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        showError('');
        showLink('');
        const name = document.getElementById('invite-name').value.trim();
        const email = document.getElementById('invite-email').value.trim();
        if (!name || !email) {
            showError('Indiquez le nom et l\'adresse e-mail.');
            return;
        }
        status.textContent = 'Envoi…';
        api('/api/share/invite', { method: 'POST', body: { name, email } }).then((data) => {
            if (data.list) {
                list = data.list;
                render();
            }
            form.reset();
            const result = data.result || {};
            if (result.case === 'already') {
                showError(result.message || 'Cette adresse a déjà accès à la collection.');
                status.textContent = '';
            } else if (data.sent) {
                status.textContent = result.message || 'Invitation envoyée.';
            } else if (data.link) {
                status.textContent = result.message || 'Invitation enregistrée.';
                showLink('E-mail non envoyé. Lien à transmettre : ' + data.link);
            } else {
                status.textContent = result.message || 'Invitation enregistrée.';
            }
        }).catch((error) => {
            status.textContent = '';
            showError(error.message);
        });
    });

    load();
})();
