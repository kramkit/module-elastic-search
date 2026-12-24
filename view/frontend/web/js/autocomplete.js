(function () {
    'use strict';

    const sectionKeys = [
        'products', 'recent', 'viewed', 'popular', 'suggestions', 'categories', 'pages',
        'brands', 'stores', 'bestsellers', 'featured', 'blog', 'faq', 'landing', 'locations'
    ];

    function orderedSections(result, query, order, titles) {
        const namedSections = new Map(
            (Array.isArray(result.sections) ? result.sections : [])
                .filter(section => section && sectionKeys.includes(section.key))
                .map(section => [section.key, section])
        );
        const customTitles = new Map(titles.split(/\r?\n/u).flatMap(line => {
            const divider = line.indexOf('=');
            const key = line.slice(0, divider).trim();
            const title = line.slice(divider + 1).trim();
            return divider > 0 && sectionKeys.includes(key) && title ? [[key, title]] : [];
        }));
        const legacyKey = query ? 'suggestions' : 'popular';
        const legacy = {
            products: {products: result.products},
            categories: {links: result.categories},
            pages: {links: result.pages},
            [legacyKey]: {links: !query && namedSections.has('suggestions') ? [] : result.suggestions}
        };
        const keys = [...new Set([...order.split(',').map(key => key.trim()), ...sectionKeys])];
        return keys.filter(key => sectionKeys.includes(key)).map(key => {
            const content = namedSections.get(key) ?? legacy[key] ?? {};
            return {
                key,
                title: customTitles.get(key) || (typeof content.title === 'string' ? content.title.trim() : ''),
                products: Array.isArray(content.products) ? content.products : [],
                links: Array.isArray(content.links) ? content.links : []
            };
        });
    }

    function queryProblem(value, maximum) {
        if (/[{}<>|]/u.test(value)) {
            return 'characters';
        }
        return [...value].length > maximum ? 'maxSearch' : '';
    }

    function productId(value) {
        return Number.isSafeInteger(value) && value > 0;
    }

    function exactProductId(query, products) {
        const key = value => value.trim().normalize('NFC').toLowerCase();
        const term = key(query);
        const matches = new Set((Array.isArray(products) ? products : []).filter(product => product && productId(product.id)
            && [product.name, product.sku].some(value => typeof value === 'string' && key(value) === term))
            .map(product => product.id));
        return term && matches.size === 1 ? matches.values().next().value : null;
    }

    function safeUrl(value, base, sameOrigin = true) {
        if (typeof value !== 'string' || value.trim() === '') {
            return null;
        }
        try {
            const url = new URL(value, base);
            const allowed = url.protocol === 'https:' || url.protocol === 'http:';
            return allowed && !url.username && !url.password
                && (!sameOrigin || url.origin === new URL(base).origin) ? url : null;
        } catch {
            return null;
        }
    }

    function highlightParts(text, query) {
        const words = [...new Set(query.trim().split(/\s+/u).filter(Boolean))];
        if (!words.length) {
            return [{text, match: false}];
        }
        const escaped = words.sort((left, right) => right.length - left.length)
            .map(word => word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
        const pattern = new RegExp('(' + escaped.join('|') + ')', 'giu');
        return text.split(pattern).map((part, index) => ({text: part, match: index % 2 === 1}))
            .filter(part => part.text !== '');
    }

    function element(tag, className = '', text = '') {
        const node = document.createElement(tag);
        node.className = className;
        node.textContent = text;
        return node;
    }

    function emphasize(node, text, query) {
        for (const part of highlightParts(text, query)) {
            node.append(part.match ? element('mark', '', part.text) : document.createTextNode(part.text));
        }
    }

    function withValue(message, value) {
        return message.replace('%1', () => String(value));
    }

    function formKey() {
        const cookie = document.cookie.match(/(?:^|;\s*)form_key=([a-zA-Z0-9]+)(?:;|$)/);
        return cookie?.[1] || window.hyva?.getFormKey?.()
            || document.querySelector('input[name="form_key"]')?.value || '';
    }

    function nativePost(url, fields) {
        const form = element('form');
        form.hidden = true;
        form.method = 'post';
        form.action = url.href;
        for (const [name, value] of Object.entries(fields)) {
            const input = element('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            form.append(input);
        }
        document.body.append(form);
        form.submit();
        form.remove();
    }

    class AccountHistoryClient {
        constructor(url, store) {
            this.url = url;
            this.storageKey = AccountHistoryClient.key(store);
            this.revision = 0;
        }

        static key(store) {
            return 'kk-search-account-' + store;
        }

        deviceEnabled() {
            try {
                return window.localStorage.getItem(this.storageKey) === '1';
            } catch {
                return false;
            }
        }

        setDevice(enabled) {
            try {
                if (enabled) {
                    window.localStorage.setItem(this.storageKey, '1');
                } else {
                    window.localStorage.removeItem(this.storageKey);
                }
            } catch {
                // Account history can still be managed without device storage.
            }
        }

        clearGrant() {
            this.grant = null;
            this.revision++;
        }

        async request(action, fields = {}, keepalive = false) {
            const key = formKey();
            if (!key) {
                return {error: true};
            }
            const revision = action === 'record' ? this.revision : ++this.revision;
            const controller = keepalive ? null : new AbortController();
            const timeout = controller ? setTimeout(() => controller.abort(), 10000) : null;
            try {
                const response = await fetch(this.url, {
                    method: 'POST',
                    body: new URLSearchParams({...fields, form_key: key, action}),
                    headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                    credentials: 'same-origin',
                    redirect: 'error',
                    signal: controller?.signal,
                    keepalive
                });
                if ([401, 403, 404].includes(response.status)) {
                    if (revision === this.revision) {
                        this.clearGrant();
                        this.setDevice(false);
                    }
                    return {guest: response.status === 401, error: response.status !== 401};
                }
                if (!response.ok) {
                    return {error: true};
                }
                const result = await response.json();
                if (revision === this.revision) {
                    if (result?.enabled === false) {
                        this.clearGrant();
                        this.setDevice(false);
                    } else if (result?.enabled === true && typeof result.grant === 'string') {
                        this.grant = result.grant;
                        if (action === 'enable') {
                            this.setDevice(true);
                        }
                    }
                }
                return result && typeof result.enabled === 'boolean' ? result : {error: true};
            } catch {
                return {error: true};
            } finally {
                clearTimeout(timeout);
            }
        }

        record(kind, id, keepalive = false) {
            if (this.grant && productId(id)) {
                return this.request('record', {kind, id, grant: this.grant}, keepalive);
            }
            return Promise.resolve({});
        }
    }

    class LatestRequest {
        constructor() {
            this.revision = 0;
        }

        cancel() {
            this.revision++;
            clearTimeout(this.timer);
            this.controller?.abort();
        }

        schedule(url, delay, request, onSuccess, onError) {
            this.cancel();
            const revision = this.revision;
            this.timer = setTimeout(async () => {
                const controller = new AbortController();
                this.controller = controller;
                const timeout = setTimeout(() => controller.abort(), 10000);
                try {
                    const data = await request(url, controller.signal);
                    if (revision === this.revision && !controller.signal.aborted) {
                        onSuccess(data);
                    }
                } catch (error) {
                    if (revision === this.revision) {
                        onError(error);
                    }
                } finally {
                    clearTimeout(timeout);
                    if (this.controller === controller) {
                        this.controller = null;
                    }
                }
            }, delay);
        }
    }

    class SearchHistory {
        constructor(storage, key, valid = query => typeof query === 'string') {
            this.storage = storage;
            this.key = key;
            this.valid = valid;
        }

        read() {
            try {
                const value = JSON.parse(this.storage.getItem(this.key));
                if (Array.isArray(value)) {
                    return value.filter(this.valid).slice(0, 5);
                }
            } catch {
                // Storage may be restricted or unavailable.
            }
            return null;
        }

        write(queries) {
            try {
                if (queries === null) {
                    this.storage.removeItem(this.key);
                } else {
                    this.storage.setItem(this.key, JSON.stringify(queries));
                }
            } catch {
                // Search works without device history.
            }
        }

        remember(query) {
            const stored = this.read();
            if (query && this.valid(query) && stored) {
                this.write([query, ...stored.filter(item => item !== query)].slice(0, 5));
            }
        }
    }

    class Autocomplete {
        constructor(root) {
            this.root = root;
            this.input = root.querySelector('[data-kk-input]');
            this.form = this.input.form;
            this.panel = root.querySelector('[data-kk-panel]');
            this.listbox = root.querySelector('[data-kk-options]');
            this.feedback = root.querySelector('[data-kk-feedback]');
            this.preferences = root.querySelector('[data-kk-preferences]');
            this.live = root.querySelector('[data-kk-live]');
            this.clear = root.querySelector('[data-kk-clear]');
            this.hint = root.querySelector('[data-kk-shortcut]');
            this.base = window.location.href;
            this.suggestUrl = safeUrl(root.dataset.suggest, this.base);
            this.clickUrl = safeUrl(root.dataset.click, this.base);
            this.wishlistUrl = safeUrl(root.dataset.wishlistUrl, this.base);
            this.wishlistsUrl = safeUrl(root.dataset.wishlistsUrl, this.base);
            this.requests = new LatestRequest();
            this.active = -1;
            this.options = [];
            this.current = null;
            this.history = root.dataset.recent === '1' ? this.createHistory('history') : null;
            this.viewed = root.dataset.viewed === '1' ? this.createHistory('viewed', productId) : null;
            this.accountPanel = root.querySelector('[data-kk-account]');
            const accountUrl = safeUrl(root.dataset.accountUrl, this.base);
            if (this.accountPanel && accountUrl) {
                this.account = new AccountHistoryClient(accountUrl, root.dataset.store);
                this.accountOpen = root.querySelector('[data-kk-account-open]');
                this.accountDetail = root.querySelector('[data-kk-account-detail]');
                this.accountLive = root.querySelector('[data-kk-account-live]');
            }
        }

        createHistory(name, valid) {
            try {
                return new SearchHistory(window.localStorage, 'kk-search-' + name + '-' + this.root.dataset.store, valid);
            } catch {
                return null;
            }
        }

        init() {
            if (!this.suggestUrl) {
                return;
            }

            this.input.setAttribute('role', 'combobox');
            this.input.setAttribute('aria-autocomplete', 'list');
            this.input.setAttribute('aria-controls', this.listbox.id);
            this.input.setAttribute('aria-expanded', 'false');
            this.applyAccent();
            this.rememberProductView();
            this.configureAccount();
            this.input.addEventListener('focus', () => {
                if (this.panel.hidden) {
                    this.update();
                }
            });
            this.input.addEventListener('click', () => {
                if (this.panel.hidden) {
                    this.update();
                }
            });
            this.input.addEventListener('input', event => {
                if (!event.isComposing && !this.composing) {
                    this.update();
                }
            });
            this.input.addEventListener('compositionstart', () => {
                this.composing = true;
                this.close();
            });
            this.input.addEventListener('compositionend', () => {
                this.composing = false;
                this.update();
            });
            this.root.addEventListener('keydown', event => this.handleKeys(event));
            this.root.addEventListener('focusout', event => {
                if (!this.root.contains(event.relatedTarget)) {
                    this.close();
                }
            });
            document.addEventListener('pointerdown', event => {
                if (!this.root.contains(event.target)) {
                    this.close();
                }
            });
            this.clear.addEventListener('click', () => {
                this.input.value = '';
                this.input.focus();
                this.update();
            });
            this.form.addEventListener('submit', event => this.submit(event));
            window.addEventListener('pageshow', event => {
                if (event.persisted) {
                    this.rememberProductView();
                    this.close();
                    this.toggleInputActions();
                    this.checkAccountConsent();
                }
            });
            this.configureLayout();
            this.configureMouse();
            this.configureTheme();
            this.toggleInputActions();
        }

        rememberProductView() {
            const marker = document.querySelector('[data-kk-view-product]');
            if (this.viewed && marker) {
                this.viewed.remember(Number(marker.dataset.kkViewProduct));
            }
        }

        configureAccount() {
            if (!this.account) {
                if (this.root.dataset.accountHistory === '0') {
                    try {
                        window.localStorage.removeItem(AccountHistoryClient.key(this.root.dataset.store));
                    } catch {
                        // Disabled account history never requires device storage.
                    }
                }
                return;
            }
            this.accountOpen.addEventListener('click', () => {
                if (!this.accountDetail.hidden) {
                    this.closeAccountDetails();
                } else {
                    this.manageAccount('status');
                }
            });
            const clearPrivateState = () => {
                this.account.clearGrant();
                this.closeAccountDetails();
            };
            document.addEventListener('visibilitychange', () => {
                if (document.visibilityState === 'hidden') {
                    clearPrivateState();
                } else {
                    this.checkAccountConsent();
                }
            });
            window.addEventListener('pagehide', clearPrivateState);
            window.addEventListener('storage', event => {
                if ((event.key === this.account.storageKey && event.newValue !== '1') || event.key === null) {
                    clearPrivateState();
                }
            });
            this.checkAccountConsent();
        }

        async checkAccountConsent() {
            if (!this.account?.deviceEnabled() || document.visibilityState !== 'visible' || this.accountCheck) {
                return;
            }
            this.accountCheck = this.account.request('consent');
            const consent = await this.accountCheck;
            this.accountCheck = null;
            if (consent.enabled && consent.grant === this.account.grant) {
                this.recordAccountView();
            }
        }

        recordAccountView() {
            const id = Number(document.querySelector('[data-kk-view-product]')?.dataset.kkViewProduct);
            if (productId(id) && this.account.grant && !this.accountViewRecorded && document.visibilityState === 'visible') {
                this.accountViewRecorded = true;
                this.account.record('view', id).then(result => {
                    if (result.enabled !== true) {
                        this.accountViewRecorded = false;
                    }
                });
            }
        }

        recordAccountSearch(query) {
            if (this.account?.grant && query === this.current?.requestedQuery) {
                const id = exactProductId(query, this.current.result.products);
                if (id) {
                    this.account.record('search', id, true);
                }
            }
        }

        closeAccountDetails() {
            if (this.account) {
                this.accountAction = (this.accountAction ?? 0) + 1;
                this.accountOpen.setAttribute('aria-expanded', 'false');
                this.accountDetail.replaceChildren();
                this.accountDetail.hidden = true;
                this.accountLive.textContent = '';
            }
        }

        async manageAccount(action) {
            const operation = (this.accountAction ?? 0) + 1;
            this.accountAction = operation;
            this.accountOpen.focus();
            this.accountOpen.setAttribute('aria-expanded', 'true');
            this.accountDetail.hidden = false;
            this.accountDetail.textContent = this.msg('accountLoading');
            this.accountLive.textContent = this.msg('accountLoading');
            const result = await this.account.request(action);
            if (operation !== this.accountAction) {
                return;
            }
            if (result.guest || result.error) {
                const text = this.msg(result.guest ? 'accountSignIn' : 'accountError');
                this.accountDetail.textContent = text;
                this.accountLive.textContent = text;
                return;
            }
            if (action === 'enable' && result.enabled) {
                this.recordAccountView();
            }
            this.renderAccount(result, action);
        }

        renderAccount(result, action) {
            this.accountDetail.replaceChildren();
            const message = {
                enable: 'accountOn',
                clear: 'accountCleared',
                disable: 'accountOff'
            }[action];
            this.accountLive.textContent = message ? this.msg(message) : '';
            const controls = element('div', 'kk-search-account-controls');
            const addButton = (text, command) => {
                const button = element('button', 'kk-search-extra-action', this.msg(text));
                button.type = 'button';
                button.addEventListener('click', () => this.manageAccount(command));
                controls.append(button);
            };
            if (result.enabled) {
                const hasSearches = this.accountLinks(result.searches, 'accountSearches');
                const hasViews = this.accountLinks(result.viewed, 'accountViews');
                if (!hasSearches && !hasViews) {
                    this.accountDetail.append(element('p', '', this.msg('accountEmpty')));
                }
                if (!this.account.deviceEnabled()) {
                    addButton('accountDevice', 'enable');
                }
                addButton('accountClear', 'clear');
                addButton('accountDisable', 'disable');
            } else {
                this.accountDetail.append(element('p', '', this.msg('accountExplain')));
                addButton('accountEnable', 'enable');
            }
            this.accountDetail.append(controls);
        }

        accountLinks(items, label) {
            const valid = Array.isArray(items) ? items.filter(item => item && typeof item.name === 'string'
                && item.name.length && safeUrl(item.url, this.base)).slice(0, 5) : [];
            if (!valid.length) {
                return false;
            }
            const list = element('ul', 'kk-search-account-links');
            list.setAttribute('aria-label', this.msg(label));
            for (const item of valid) {
                const row = element('li');
                const link = element('a', '', item.name);
                link.href = safeUrl(item.url, this.base).href;
                row.append(link);
                list.append(row);
            }
            this.accountDetail.append(element('p', 'kk-search-heading', this.msg(label)), list);
            return true;
        }

        applyAccent() {
            const accent = this.root.dataset.accent;
            if (typeof accent === 'string' && /^#[a-f0-9]{6}$/iu.test(accent)) {
                this.root.style.setProperty('--kk-accent', accent);
            }
        }

        configureLayout() {
            const resize = () => this.positionPanel();
            window.addEventListener('resize', resize);
            window.addEventListener('scroll', resize, {passive: true});
            window.visualViewport?.addEventListener('resize', resize);
            window.visualViewport?.addEventListener('scroll', resize, {passive: true});
        }

        positionPanel() {
            if (this.panel.hidden || typeof window === 'undefined') {
                return;
            }
            const fullscreen = this.root.dataset.layout === 'fullscreen';
            if (!fullscreen && window.innerWidth > 767) {
                return;
            }
            const view = window.visualViewport;
            const bottom = (view?.offsetTop || 0) + (view?.height || window.innerHeight);
            const top = fullscreen ? Math.max(8, this.input.getBoundingClientRect().bottom + 8)
                : this.panel.getBoundingClientRect().top;
            let edge = bottom;
            // Keep the search panel scrollable above the store's fixed privacy controls.
            for (const id of ['kk-privacy', 'kk-choices']) {
                const control = document.getElementById(id);
                if (control && !control.hidden) {
                    const box = control.getBoundingClientRect();
                    if (box.height && box.top > top) {
                        edge = Math.min(edge, box.top);
                    }
                }
            }
            if (fullscreen) {
                this.panel.style.setProperty('--kk-panel-top', top + 'px');
            }
            this.panel.style.setProperty('--kk-panel-height', Math.max(84, edge - top - 12) + 'px');
        }

        configureMouse() {
            if (this.root.dataset.mouse !== '1') {
                return;
            }
            this.listbox.addEventListener('pointermove', event => {
                if (event.pointerType === 'mouse') {
                    const index = this.options.indexOf(event.target.closest?.('[role="option"]'));
                    this.pointerSelection = index >= 0;
                    this.select(index, false);
                }
            });
            this.listbox.addEventListener('pointerleave', () => {
                if (this.pointerSelection) {
                    this.select(-1, false);
                    this.pointerSelection = false;
                }
            });
        }

        configureTheme() {
            const isHyva = this.root.dataset.kkSearch === 'hyva';
            const shortcut = this.root.dataset.shortcut === '1';
            const mac = /Mac|iPad|iPhone|iPod/.test(navigator.platform);
            if (isHyva) {
                window.addEventListener('search-open', () => {
                    // The header can show the form after its current Alpine update.
                    requestAnimationFrame(() => requestAnimationFrame(() => {
                        if (this.input.getClientRects().length) {
                            this.input.focus();
                            this.input.select();
                        } else {
                            this.close();
                        }
                    }));
                });
            }

            if (shortcut) {
                this.hint.textContent = mac ? '⌘ K' : 'Ctrl+K';
                this.input.setAttribute('aria-keyshortcuts', mac ? 'Meta+K' : 'Control+K');
                if (!isHyva) {
                    document.addEventListener('keydown', event => {
                        if (event.key.toLowerCase() === 'k' && (mac ? event.metaKey : event.ctrlKey)
                            && !event.altKey && !event.shiftKey && !event.defaultPrevented) {
                            event.preventDefault();
                            this.input.focus();
                            this.input.select();
                        }
                    });
                }
            }
            if (this.root.dataset.autofocus === '1'
                && window.matchMedia('(min-width: 768px) and (pointer: fine)').matches) {
                requestAnimationFrame(() => {
                    if (document.activeElement === document.body) {
                        if (isHyva && !this.input.getClientRects().length) {
                            document.getElementById('menu-search-icon')?.click();
                        } else {
                            this.input.focus();
                        }
                    }
                });
            }
        }

        msg(key) {
            return this.panel.getAttribute('data-msg-' + key.toLowerCase()) ?? '';
        }

        submit(event) {
            const query = this.query();
            const min = Number(this.root.dataset.nativeMin);
            const problem = queryProblem(query, this.maximum());
            if (problem) {
                event.preventDefault();
                this.input.setCustomValidity(withValue(this.msg(problem), this.maximum()));
                this.input.reportValidity();
                return;
            }
            if (!query || Array.from(query).length < min) {
                event.preventDefault();
                this.input.setCustomValidity(withValue(this.msg('minSearch'), min));
                this.input.reportValidity();
                return;
            }

            this.rememberQuery(query);
            if (query === this.current?.requestedQuery) {
                this.recordAccountSearch(query);
                this.track('results', 0);
            }
            this.close();
        }

        toggleInputActions() {
            this.clear.hidden = this.input.value === '';
            this.hint.hidden = this.root.dataset.shortcut !== '1' || !this.clear.hidden;
        }

        query() {
            return this.input.value.trim();
        }

        maximum() {
            return Number(this.root.dataset.maximum) || 128;
        }

        rememberQuery(query) {
            if (!queryProblem(query, this.maximum())) {
                this.history?.remember(query);
            }
        }

        show() {
            this.panel.hidden = false;
            if (this.account) {
                this.accountPanel.hidden = false;
            }
            this.input.setAttribute('aria-expanded', 'true');
            this.positionPanel();
        }

        close() {
            this.requests.cancel();
            this.current = null;
            this.closeAccountDetails();
            this.panel.hidden = true;
            this.input.setAttribute('aria-expanded', 'false');
            this.select(-1);
            this.live.textContent = '';
        }

        reset() {
            this.select(-1);
            this.options = [];
            this.feedback.replaceChildren();
            this.preferences.replaceChildren();
            this.listbox.replaceChildren();
            this.listbox.removeAttribute('aria-busy');
            delete this.feedback.dataset.kind;
            this.feedback.hidden = true;
            this.preferences.hidden = true;
            this.listbox.hidden = true;
        }

        update() {
            const query = this.query();
            const min = Number(this.root.dataset.min);
            this.input.setCustomValidity('');
            this.closeAccountDetails();
            this.current = null;
            this.requests.cancel();
            this.toggleInputActions();
            this.reset();
            if (!query && this.root.dataset.firstClick === '0') {
                this.close();
                return;
            }
            this.show();

            const problem = queryProblem(query, this.maximum());
            if (problem) {
                this.status(withValue(this.msg(problem), this.maximum()), 'error');
                return;
            }
            if (query && Array.from(query).length < min) {
                this.status(withValue(this.msg('minimum'), min));
                return;
            }

            this.status(this.msg('loading'), 'loading');
            this.listbox.setAttribute('aria-busy', 'true');
            const url = this.suggestionRequest(query);
            this.requests.schedule(url, query ? Number(this.root.dataset.delay) : 0,
                async (address, signal) => {
                    const response = await fetch(address, {
                        signal,
                        credentials: 'same-origin',
                        headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}
                    });
                    if (!response.ok && response.status !== 400 && response.status !== 429) {
                        throw new Error('Suggestion request failed');
                    }
                    const result = await response.json();
                    if (!response.ok && typeof result?.message === 'string') {
                        throw Object.assign(new Error('Suggestion request failed'), {notice: result.message.slice(0, 256)});
                    }
                    if (!response.ok || !result || typeof result.query !== 'string' || !Array.isArray(result.products)) {
                        throw new Error('Invalid suggestion response');
                    }
                    return result;
                },
                result => {
                    if (query === this.query()) {
                        this.current = {requestedQuery: query, result};
                        this.render(query, result);
                    }
                },
                error => {
                    const result = {products: [], total: 0};
                    this.current = {requestedQuery: query, result, error: error?.notice || this.msg('error')};
                    this.render(query, result);
                }
            );
        }

        suggestionRequest(query) {
            const url = new URL(this.suggestUrl);
            url.searchParams.set(this.input.name, query);
            const viewed = !query ? this.viewed?.read() : null;
            if (viewed?.length) {
                url.searchParams.set('viewed', viewed.join(','));
            }
            return url;
        }

        status(message, kind = '') {
            this.feedback.hidden = !message;
            this.feedback.dataset.kind = kind;
            this.feedback.textContent = message;
            this.live.textContent = message;
        }

        group(parent, label, products = false) {
            const section = element('div', products ? 'kk-search-group kk-search-group-products' : 'kk-search-group');
            section.setAttribute('role', 'group');
            section.setAttribute('aria-label', label);
            const heading = element('p', 'kk-search-heading', label);
            heading.setAttribute('aria-hidden', 'true');
            section.append(heading);
            parent.append(section);
            return section;
        }

        option(node, label = '') {
            node.classList.add('kk-search-option');
            node.setAttribute('role', 'option');
            node.setAttribute('aria-selected', 'false');
            node.tabIndex = -1;
            node.id = this.listbox.id + '-' + this.options.length;
            if (label) {
                node.setAttribute('aria-label', label);
            }
            this.options.push(node);
            return node;
        }

        link(url, type, query, id = 0) {
            const link = element('a');
            link.href = url.href;
            const local = url.origin === new URL(this.base).origin;
            if (!local) {
                link.referrerPolicy = 'no-referrer';
            }
            const onActivate = event => {
                if (event.type === 'auxclick' && event.button !== 1) {
                    return;
                }
                if (local) {
                    this.rememberQuery(query);
                    if (type === 'results' || type === 'suggestion') {
                        this.recordAccountSearch(query);
                    }
                    this.track(type, id);
                }
            };
            link.addEventListener('click', onActivate);
            link.addEventListener('auxclick', onActivate);
            return this.option(link);
        }

        resultUrl(query) {
            const url = safeUrl(this.form.action, this.base);
            if (!url) {
                return null;
            }

            const fields = new URLSearchParams(new FormData(this.form));
            fields.set(this.input.name, query);
            url.search = fields.toString();
            return url;
        }

        appendLinkGroup(parent, items, label, type, query, stores, existingGroup) {
            const validItems = items.filter(item => item && typeof item.name === 'string'
                && item.name.length && safeUrl(item.url, this.base, !stores));
            if (!validItems.length) {
                return;
            }

            const group = existingGroup ?? this.group(parent, label);
            for (const item of validItems) {
                const link = this.link(safeUrl(item.url, this.base, !stores), type, type === 'suggestion' ? item.name : query);
                const title = element('span', 'kk-search-link-text');
                title.dir = 'auto';
                emphasize(title, item.name, query);
                link.classList.add('kk-search-link');
                if (item.image) {
                    const tile = this.thumbnail(item.image);
                    tile.classList.add('kk-search-link-image');
                    link.append(tile);
                }
                const detail = element('span', 'kk-search-link-detail');
                detail.append(title);
                if (typeof item.description === 'string' && item.description) {
                    const description = element('span', 'kk-search-description', item.description);
                    description.dir = 'auto';
                    detail.append(description);
                }
                link.append(detail, this.arrow());
                group.append(link);
            }
        }

        arrow() {
            const node = element('span', 'kk-search-arrow', '→');
            node.setAttribute('aria-hidden', 'true');
            return node;
        }

        thumbnail(image, name = '') {
            const tile = element('span', 'kk-search-thumbnail');
            if (name) {
                tile.dataset.initial = Array.from(name.trim())[0]?.toLocaleUpperCase() || '';
            }
            const imageUrl = safeUrl(image, this.base, false);
            if (imageUrl) {
                const imageNode = element('img');
                imageNode.alt = '';
                imageNode.width = 64;
                imageNode.height = 64;
                imageNode.decoding = 'async';
                imageNode.referrerPolicy = 'no-referrer';
                imageNode.src = imageUrl.href;
                imageNode.addEventListener('error', () => imageNode.remove(), {once: true});
                tile.append(imageNode);
            }
            tile.setAttribute('aria-hidden', 'true');
            return tile;
        }

        appendProducts(parent, products, query, label) {
            const validProducts = products.filter(product => product && typeof product.name === 'string'
                && product.name.length && safeUrl(product.url, this.base))
                .slice(0, Number(this.root.dataset.products) || 16);
            if (!validProducts.length) {
                return;
            }

            const group = this.group(parent, label, true);
            for (const product of validProducts) {
                const row = element('div', 'kk-search-product');
                row.setAttribute('role', 'presentation');
                const link = this.link(safeUrl(product.url, this.base), 'product', query, Number(product.id) || 0);
                link.classList.add('kk-search-product-link');

                const detail = element('span', 'kk-search-product-detail');
                const title = element('strong', 'kk-search-product-title');
                title.dir = 'auto';
                emphasize(title, product.name, query);
                detail.append(title);

                if (product.description) {
                    const description = element('span', 'kk-search-description', product.description);
                    description.dir = 'auto';
                    detail.append(description);
                }

                const metadata = element('span', 'kk-search-meta');
                if (this.root.dataset.showSku !== '0' && typeof product.sku === 'string' && product.sku) {
                    const sku = element('span');
                    emphasize(sku, withValue(this.msg('sku'), product.sku), query);
                    metadata.append(sku);
                }
                if (typeof product.rating === 'number' && product.rating > 0) {
                    const rating = element('span', 'kk-search-rating', '★ ' + (product.rating / 20).toFixed(1));
                    rating.setAttribute('aria-label', withValue(this.msg('rating'), product.rating));
                    metadata.append(rating);
                    if (typeof product.rating_source === 'string' && product.rating_source) {
                        metadata.append(element('span', 'kk-search-rating-source', product.rating_source));
                    }
                }
                if (this.root.dataset.showStock !== '0' && typeof product.salable === 'boolean') {
                    metadata.append(element('span', product.salable ? 'kk-search-in-stock' : '',
                        this.msg(product.salable ? 'available' : 'unavailable')));
                }
                if (metadata.childElementCount) {
                    detail.append(metadata);
                }

                link.append(this.thumbnail(product.image, product.name), detail);
                if (product.price) {
                    link.append(element('span', 'kk-search-price', product.price));
                }
                row.append(link);
                const actions = element('div', 'kk-search-product-actions');
                actions.setAttribute('role', 'presentation');
                this.appendCart(actions, link, product, query);
                this.appendWishlist(actions, link, product);
                if (actions.childElementCount) {
                    row.append(actions);
                }
                group.append(row);
            }
            return group;
        }

        appendCart(actions, fallback, product, query) {
            const productId = Number(product.id);
            if (!product.salable || this.root.dataset.cart !== '1'
                || !Number.isSafeInteger(productId) || productId <= 0) {
                return;
            }
            const url = safeUrl(product.cart_url, this.base);
            if (!url) {
                return;
            }

            const button = element('button', 'kk-search-cart', this.msg('cart'));
            button.type = 'button';
            button.addEventListener('click', () => {
                const key = formKey();
                if (!key) {
                    fallback.click();
                    return;
                }

                button.disabled = true;
                this.rememberQuery(query);
                this.track('product', productId, key);
                nativePost(url, {form_key: key, product: productId, qty: 1});
            });
            actions.append(this.option(button, withValue(this.msg('addProduct'), product.name)));
        }

        appendWishlist(actions, fallback, product) {
            const id = Number(product.id);
            if (!this.wishlistUrl || !productId(id)) {
                return;
            }
            const button = element('button', 'kk-search-wishlist', this.msg('wishlist'));
            button.type = 'button';
            button.addEventListener('click', () => {
                const key = formKey();
                if (!key) {
                    fallback.click();
                    return;
                }
                if (!this.wishlistsUrl) {
                    button.disabled = true;
                    nativePost(this.wishlistUrl, {form_key: key, product: id});
                    return;
                }
                this.chooseWishlist(button, id, key);
            });
            actions.append(this.option(button, withValue(this.msg('wishProduct'), product.name)));
        }

        async chooseWishlist(button, product, key) {
            if (button.getAttribute('aria-busy') === 'true') {
                return;
            }
            button.setAttribute('aria-busy', 'true');
            const controller = new AbortController();
            const timer = setTimeout(() => controller.abort(), 8000);
            try {
                const response = await fetch(this.wishlistsUrl, {
                    method: 'POST', credentials: 'same-origin', redirect: 'error',
                    headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                    body: new URLSearchParams({form_key: key}), signal: controller.signal
                });
                if (!button.isConnected || this.panel.hidden) {
                    return;
                }
                if (response.status === 401) {
                    nativePost(this.wishlistUrl, {form_key: key, product});
                    return;
                }
                if (!response.ok) {
                    throw new Error();
                }
                const data = await response.json();
                if (!button.isConnected || this.panel.hidden) {
                    return;
                }
                if (!Array.isArray(data.lists) || data.lists.some(list =>
                    !productId(list?.id) || typeof list.name !== 'string' || !list.name.trim())) {
                    throw new Error();
                }
                if (data.lists.length < 2) {
                    nativePost(this.wishlistUrl, {form_key: key, product});
                    return;
                }
                const dialog = element('dialog', 'kk-search-wishlist-dialog');
                const title = this.msg('chooseList');
                dialog.setAttribute('aria-label', title);
                dialog.append(element('strong', '', title));
                for (const list of data.lists) {
                    const choice = element('button', '', list.name);
                    choice.type = 'button';
                    choice.addEventListener('click', () => {
                        dialog.close();
                        nativePost(this.wishlistUrl, {form_key: key, product, wishlist_id: list.id});
                    });
                    dialog.append(choice);
                }
                const cancel = element('button', 'kk-wishlist-cancel', this.msg('cancel'));
                cancel.type = 'button';
                cancel.addEventListener('click', () => dialog.close());
                dialog.append(cancel);
                dialog.addEventListener('close', () => {
                    dialog.remove();
                    if (button.isConnected && !this.panel.hidden) {
                        button.focus();
                    }
                }, {once: true});
                this.root.append(dialog);
                dialog.showModal();
            } catch {
                if (button.isConnected && !this.panel.hidden) {
                    button.textContent = this.msg('listIssue');
                }
            } finally {
                clearTimeout(timer);
                button.removeAttribute('aria-busy');
            }
        }

        track(type, id, key = '') {
            const token = this.current?.result.token;
            if (!token || !this.clickUrl) {
                return;
            }
            const formKeyValue = key || formKey();
            if (formKeyValue) {
                fetch(this.clickUrl, {
                    method: 'POST',
                    body: new URLSearchParams({form_key: formKeyValue, token, type, id}),
                    credentials: 'same-origin',
                    keepalive: true
                }).catch(() => {});
            }
        }

        appendHistory(parent, title) {
            const queries = this.history?.read() ?? [];
            if (!queries.length) {
                return;
            }

            const group = this.group(parent, title);
            for (const query of queries) {
                const url = this.resultUrl(query);
                if (!url) {
                    continue;
                }
                const row = element('div', 'kk-search-history-row');
                row.setAttribute('role', 'presentation');
                const link = this.link(url, 'suggestion', query);
                link.classList.add('kk-search-link', 'kk-search-recent-link');
                link.dir = 'auto';
                link.textContent = query;
                const remove = element('button', 'kk-search-remove', '×');
                remove.type = 'button';
                remove.addEventListener('click', () => {
                    this.history.write(this.history.read()?.filter(item => item !== query) ?? []);
                    this.refreshHistory();
                });
                row.append(link, this.option(remove, withValue(this.msg('remove'), query)));
                group.append(row);
            }
        }

        refreshHistory() {
            if (document.activeElement !== this.input) {
                // Focus may have entered through Tab or a pointer instead of the combobox.
                this.input.focus();
            }
            if (this.current) {
                this.render(this.current.requestedQuery, this.current.result);
            }
        }

        renderPreferences() {
            for (const [history, name, enable, clear] of [
                [this.history, 'searches', 'enable', 'clear'],
                [this.viewed, 'products', 'enableViewed', 'clearViewed']
            ]) {
                if (!history) {
                    continue;
                }
                const items = history.read();
                const label = element('label', 'kk-search-consent');
                const consent = element('input');
                consent.type = 'checkbox';
                consent.dataset.history = name;
                consent.checked = items !== null;
                consent.addEventListener('change', () => {
                    history.write(consent.checked ? [] : null);
                    this.refreshHistory();
                    this.preferences.querySelector('[data-history="' + name + '"]')?.focus();
                });
                label.append(consent, document.createTextNode(this.msg(enable)));
                this.preferences.append(label);
                if (items?.length) {
                    const button = element('button', 'kk-search-clear-history', this.msg(clear));
                    button.type = 'button';
                    button.addEventListener('click', () => {
                        history.write([]);
                        this.refreshHistory();
                    });
                    this.preferences.append(button);
                }
            }
            this.preferences.hidden = !this.preferences.childElementCount;
        }

        render(query, result) {
            this.reset();
            const sections = orderedSections(result, query, this.root.dataset.order ?? '', this.root.dataset.titles ?? '');
            for (const {key, title, products, links} of sections) {
                const heading = title || this.msg(key === 'suggestions' && query ? 'related' : key);
                if (key === 'recent') {
                    if (!query) {
                        this.appendHistory(this.listbox, heading);
                    }
                    continue;
                }
                if (key === 'viewed') {
                    const ids = query ? [] : this.viewed?.read() ?? [];
                    this.appendProducts(this.listbox, products.filter(item => ids.includes(Number(item?.id))), query, heading);
                    continue;
                }
                const type = key === 'categories' ? 'category'
                    : (['popular', 'suggestions'].includes(key) ? 'suggestion' : 'page');
                const group = this.appendProducts(this.listbox, products, query, heading);
                this.appendLinkGroup(this.listbox, links, heading, type, query, key === 'stores', group);
            }
            if (!query || this.root.dataset.firstClick === '0') {
                this.renderPreferences();
            }

            if (typeof result.banner === 'string' && result.banner.trim()) {
                this.feedback.append(element('div', 'kk-search-banner', result.banner));
                this.feedback.hidden = false;
            }

            const total = Number(result.total) || 0;
            const showCount = this.root.dataset.showCount !== '0';
            const summary = !query ? (this.options.length ? this.msg('title') : this.msg('generic'))
                : (total > 0
                    ? (showCount ? (total === 1 ? this.msg('oneMatch') : withValue(this.msg('matches'), total.toLocaleString())) : '')
                    : withValue(this.msg('empty'), query));
            this.live.textContent = summary;
            if (this.current?.error) {
                this.status(this.current.error, 'error');
            } else if (summary && (query || !this.options.length)) {
                this.feedback.append(element('div', 'kk-search-summary', summary));
                this.feedback.hidden = false;
            }

            if (typeof result.correction === 'string' && result.correction.trim() && result.correction !== query) {
                const url = this.resultUrl(result.correction);
                if (url && !queryProblem(result.correction, this.maximum())) {
                    this.appendAction(this.listbox, url, withValue(this.msg('correction'), result.correction),
                        'suggestion', result.correction);
                }
            }

            const redirect = safeUrl(result.redirect, this.base);
            if (redirect) {
                this.appendAction(this.listbox, redirect, this.msg('redirect'), 'results', query);
            }
            if (query) {
                const results = safeUrl(result.results_url, this.base) || this.resultUrl(query);
                if (results) {
                    this.appendAction(this.listbox, results, this.msg('viewAll'), 'results', query, 'kk-search-all');
                }
            }
            this.listbox.hidden = !this.options.length;
        }

        appendAction(parent, url, label, type, query, className = 'kk-search-secondary') {
            const link = this.link(url, type, query);
            link.classList.add('kk-search-link', className);
            link.append(element('span', 'kk-search-link-text', label), this.arrow());
            parent.append(link);
        }

        select(index, scroll = true) {
            this.options[this.active]?.setAttribute('aria-selected', 'false');
            this.active = index;
            if (index < 0) {
                this.input.removeAttribute('aria-activedescendant');
                return;
            }
            const option = this.options[index];
            option.setAttribute('aria-selected', 'true');
            this.input.setAttribute('aria-activedescendant', option.id);
            if (scroll) {
                option.scrollIntoView({block: 'nearest', inline: 'nearest'});
            }
        }

        handleKeys(event) {
            if (event.isComposing || this.composing || event.keyCode === 229 || event.target?.closest?.('dialog')) {
                return;
            }
            if (event.key === 'Escape' && !this.panel.hidden) {
                event.preventDefault();
                event.stopPropagation();
                if (document.activeElement !== this.input) {
                    this.input.focus();
                }
                this.close();
                return;
            }
            if (event.target !== this.input || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
                return;
            }
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                if (this.panel.hidden && event.key === 'ArrowDown'
                    && (this.query() || this.root.dataset.firstClick !== '0')) {
                    this.update();
                } else if (this.options.length && !this.panel.hidden) {
                    const last = this.options.length - 1;
                    const next = event.key === 'ArrowDown'
                        ? (this.active === last ? 0 : this.active + 1)
                        : (this.active <= 0 ? last : this.active - 1);
                    this.pointerSelection = false;
                    this.select(next);
                } else {
                    return;
                }
                event.preventDefault();
            } else if (event.key === 'Enter' && this.active >= 0 && !this.panel.hidden) {
                event.preventDefault();
                this.options[this.active].click();
            } else if (event.key === 'Tab') {
                this.select(-1);
            }
        }
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {
            safeUrl, highlightParts, orderedSections, queryProblem, exactProductId,
            SearchHistory, AccountHistoryClient, LatestRequest, Autocomplete
        };
    }

    if (typeof document !== 'undefined') {
        const init = () => document.querySelectorAll('[data-kk-search]').forEach(root => new Autocomplete(root).init());
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', init, {once: true});
        } else {
            init();
        }
    }
}());
