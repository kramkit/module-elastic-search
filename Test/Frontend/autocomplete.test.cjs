'use strict';

const assert = require('node:assert/strict');
const {test} = require('node:test');
const {setTimeout: delay} = require('node:timers/promises');
const {
    safeUrl, highlightParts, orderedSections, queryProblem, exactProductId,
    SearchHistory, AccountHistoryClient, LatestRequest, Autocomplete
} = require('../../view/frontend/web/js/autocomplete.js');

test('accepts safe store URLs and limits cross-origin access to explicitly allowed images', () => {
    const base = 'https://store.example/fr/';
    assert.equal(safeUrl('bags', base).href, 'https://store.example/fr/bags');
    assert.equal(safeUrl('/fr/bags', base).href, 'https://store.example/fr/bags');
    assert.equal(safeUrl('https://cdn.example/image.jpg', base, false).hostname, 'cdn.example');

    for (const invalid of ['', ' ', 'javascript:alert(1)', 'data:text/html,test',
        'https://store.example@unrelated.example/', 'https://name@store.example/', '//unrelated.example/bags']) {
        assert.equal(safeUrl(invalid, base), null);
    }
});

test('highlights Unicode and literal query text without evaluating markup or regular expression syntax', () => {
    assert.deepEqual(highlightParts('BOLSO [XL] · café', 'bolso [XL] CAFÉ'), [
        {text: 'BOLSO', match: true},
        {text: ' ', match: false},
        {text: '[XL]', match: true},
        {text: ' · ', match: false},
        {text: 'café', match: true}
    ]);
    assert.deepEqual(highlightParts('<img> c++', 'c++ html'), [
        {text: '<img> ', match: false},
        {text: 'c++', match: true}
    ]);
    assert.deepEqual(highlightParts('Tokyo', ''), [{text: 'Tokyo', match: false}]);
});

test('remembers searches after opt-in and deletes stored searches on opt-out', () => {
    const rows = new Map();
    const storage = {
        getItem: key => rows.get(key) ?? null,
        setItem: (key, value) => rows.set(key, value),
        removeItem: key => rows.delete(key)
    };
    const history = new SearchHistory(storage, 'search-en');
    history.remember('private');
    assert.deepEqual([...rows], []);
    history.write([]);
    for (const query of ['one', 'two', 'three', 'four', 'five', 'six', 'three']) {
        history.remember(query);
    }
    assert.deepEqual(history.read(), ['three', 'six', 'five', 'four', 'two']);
    assert.equal(new SearchHistory(storage, 'search-fr').read(), null);
    history.write(null);
    history.remember('private');
    assert.deepEqual([...rows], []);
});

test('recovers when storage is denied or does not contain usable history', () => {
    const denied = new SearchHistory({
        getItem() { throw new Error('Storage disabled'); },
        setItem() { throw new Error('Storage disabled'); }
    }, 'search');
    assert.equal(denied.read(), null);
    assert.doesNotThrow(() => denied.write([]));
    const malformed = new SearchHistory({getItem: () => 'invalid'}, 'search');
    assert.equal(malformed.read(), null);
});

test('debounces queued queries', async () => {
    const requests = new LatestRequest();
    const calls = [];
    const request = async address => {
        calls.push(address);
        return address;
    };
    requests.schedule('a', 100, request, () => {}, assert.fail);
    await new Promise(resolve => requests.schedule('abc', 0, request, resolve, assert.fail));
    assert.deepEqual(calls, ['abc']);
    requests.cancel();
});

test('cancels the previous request and ignores its stale response even if its transport completes', async () => {
    const requests = new LatestRequest();
    const results = [];
    let completeFirst;
    let firstSignal;
    let firstStarted;
    const started = new Promise(resolve => { firstStarted = resolve; });
    requests.schedule('old', 0, (address, signal) => {
        firstSignal = signal;
        return new Promise(resolve => {
            completeFirst = resolve;
            firstStarted();
        });
    }, value => results.push(value), assert.fail);
    await started;

    await new Promise(resolve => requests.schedule('new', 0, async address => address, value => {
        results.push(value);
        resolve();
    }, assert.fail));
    assert.equal(firstSignal.aborted, true);
    completeFirst('old');
    await delay(0);
    assert.deepEqual(results, ['new']);
});

test('reports genuine failures and cancels work when the panel closes', async () => {
    const requests = new LatestRequest();
    await new Promise(resolve => requests.schedule('error', 0, async () => {
        throw new Error('Request failed');
    }, assert.fail, resolve));

    let begin;
    const started = new Promise(resolve => { begin = resolve; });
    requests.schedule('close', 0, async (address, signal) => {
        begin();
        return new Promise((resolve, reject) => {
            signal.addEventListener('abort', () => reject(new Error('Closed')), {once: true});
        });
    }, assert.fail, assert.fail);
    await started;
    requests.cancel();
    await delay(0);
});

test('moves through options with the arrow keys and activates only the selected option', () => {
    const input = {
        attributes: {},
        setAttribute(name, value) { this.attributes[name] = value; },
        removeAttribute(name) { delete this.attributes[name]; }
    };
    const widget = Object.create(Autocomplete.prototype);
    const clicked = [];
    widget.input = input;
    widget.panel = {hidden: false};
    widget.active = -1;
    widget.options = [0, 1, 2].map(index => ({
        id: 'option-' + index,
        setAttribute(name, value) { this[name] = value; },
        scrollIntoView() {},
        click() { clicked.push(index); }
    }));

    function press(key) {
        let prevented = false;
        widget.handleKeys({key, target: input, preventDefault() { prevented = true; }});
        return prevented;
    }

    assert.equal(press('Enter'), false);
    assert.equal(press('ArrowDown'), true);
    assert.equal(input.attributes['aria-activedescendant'], 'option-0');
    assert.equal(widget.options[0]['aria-selected'], 'true');
    assert.equal(press('ArrowUp'), true);
    assert.equal(widget.options[0]['aria-selected'], 'false');
    assert.equal(input.attributes['aria-activedescendant'], 'option-2');
    assert.equal(press('Enter'), true);
    assert.deepEqual(clicked, [2]);
    assert.equal(press('Tab'), false);
    assert.equal(input.attributes['aria-activedescendant'], undefined);
});

test('ignores keyboard selection during input composition', () => {
    const widget = Object.create(Autocomplete.prototype);
    widget.handleKeys({key: 'Enter', isComposing: true, preventDefault: assert.fail});
});

test('orders custom sections, honors title overrides and keeps legacy products and categories', () => {
    const result = {
        products: [{id: 20}],
        categories: [{name: 'Kitchen', url: '/kitchen'}],
        suggestions: [{name: 'Kettle', url: '/results?q=kettle'}],
        sections: [
            {key: 'stores', title: 'Shops', links: [{name: 'France', url: 'https://store.example.fr/'}]},
            {key: 'brands', title: 'Brands', links: []},
            {key: 'unknown', title: 'Unknown', links: []}
        ]
    };
    const sections = orderedSections(result, 'kettle', 'stores, unknown, categories, stores,products',
        'stores=Boutiques\r\nunknown=None\nproducts=Matches = products');
    assert.deepEqual(sections.slice(0, 3).map(section => section.key), ['stores', 'categories', 'products']);
    assert.equal(sections[0].title, 'Boutiques');
    assert.equal(sections[1].links[0].url, '/kitchen');
    assert.equal(sections[2].title, 'Matches = products');
    assert.deepEqual(sections[2].products, [{id: 20}]);
    assert.equal(sections.find(section => section.key === 'suggestions').links[0].name, 'Kettle');
    assert.equal(sections.find(section => section.key === 'unknown'), undefined);
});

test('uses first-click legacy suggestions only when the server omits its dedicated sections', () => {
    const legacy = {suggestions: [{name: 'Kettle'}]};
    const sections = orderedSections(legacy, '', '', '');
    assert.deepEqual(sections.find(section => section.key === 'popular').links, [{name: 'Kettle'}]);
    const result = {...legacy, sections: [{key: 'suggestions', links: [{name: 'Mugs'}]}]};
    const canonical = orderedSections(result, '', '', '');
    assert.deepEqual(canonical.find(section => section.key === 'popular').links, []);
    assert.deepEqual(canonical.find(section => section.key === 'suggestions').links, [{name: 'Mugs'}]);
});

test('rejects disallowed search characters and counts Unicode code points against the configured limit', () => {
    for (const character of ['{', '}', '<', '>', '|']) {
        assert.equal(queryProblem('café' + character, 8), 'characters');
    }
    assert.equal(queryProblem('咖啡𠮷', 3), '');
    assert.equal(queryProblem('咖啡𠮷', 2), 'maxSearch');
    assert.equal(queryProblem('c++ [XL]', 8), '');
});

test('sends viewed IDs for empty queries only after separate product-history consent', () => {
    const storage = new Map();
    const existing = new SearchHistory({
        getItem: key => storage.get(key) ?? null,
        setItem: (key, value) => storage.set(key, value),
        removeItem: key => storage.delete(key)
    }, 'searches-1');
    existing.write(['coffee']);
    const widget = Object.create(Autocomplete.prototype);
    widget.suggestUrl = new URL('https://store.example/suggest');
    widget.input = {name: 'q'};
    widget.viewed = new SearchHistory(existing.storage, 'viewed-1', value => Number.isSafeInteger(value) && value > 0);
    widget.viewed.remember(123);
    assert.equal(widget.suggestionRequest('').searchParams.has('viewed'), false);
    widget.viewed.write([]);
    for (const id of [456, 123, 123, -1, '321']) {
        widget.viewed.remember(id);
    }
    assert.equal(widget.suggestionRequest('').searchParams.get('viewed'), '123,456');
    const typed = widget.suggestionRequest('coffee');
    assert.equal(typed.searchParams.get('q'), 'coffee');
    assert.equal(typed.searchParams.has('viewed'), false);
    widget.viewed.write(null);
    assert.equal(widget.suggestionRequest('').searchParams.has('viewed'), false);
    assert.deepEqual(existing.read(), ['coffee']);
});

test('external store links carry no attribution request or referrer', () => {
    const original = globalThis.document;
    const listeners = {};
    globalThis.document = {
        createElement() {
            return {addEventListener: (type, listener) => { listeners[type] = listener; }};
        }
    };
    try {
        const widget = Object.create(Autocomplete.prototype);
        widget.base = 'https://store.example/results?q=coffee';
        widget.option = node => node;
        widget.rememberQuery = assert.fail;
        widget.track = assert.fail;
        const store = widget.link(new URL('https://store.example.fr/'), 'page', 'coffee');
        listeners.click({type: 'click'});
        listeners.auxclick({type: 'auxclick', button: 1});
        assert.equal(store.href, 'https://store.example.fr/');
        assert.equal(store.referrerPolicy, 'no-referrer');
    } finally {
        globalThis.document = original;
    }
});

test('only an unambiguous exact product reference can be synced as search history', () => {
    const products = [
        {id: 42, name: 'Café Kit', sku: 'CAF-001'},
        {id: 17, name: 'Bolso', sku: 'BL-101'}
    ];
    assert.equal(exactProductId(' CAFE\u0301 KIT ', products), 42);
    assert.equal(exactProductId('bl-101', products), 17);
    assert.equal(exactProductId('Café', products), null);
    assert.equal(exactProductId('shopper@example.test', products), null);
    assert.equal(exactProductId('Bolso', [...products, {id: 8, name: 'Bolso'}]), null);
});

test('account activity uses a separate device flag, a server grant, and no search text', async t => {
    const storage = new Map([['kk-search-history-2', '["coffee"]']]);
    const requests = [];
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        const values = Object.fromEntries(options.body);
        requests.push({url, options, values});
        if (values.action === 'record' && requests.length > 2) {
            return {status: 401};
        }
        return {ok: true, json: async () => ({enabled: true, grant: 'session-grant'})};
    });
    const previousWindow = globalThis.window;
    const previousDocument = globalThis.document;
    globalThis.window = {
        localStorage: {
            getItem: key => storage.get(key) ?? null,
            setItem: (key, value) => storage.set(key, value),
            removeItem: key => storage.delete(key)
        }
    };
    globalThis.document = {cookie: 'form_key=abcdefghijklmnop'};
    try {
        const client = new AccountHistoryClient(new URL('https://store.example/history'), '2');
        assert.equal(client.deviceEnabled(), false);
        await client.record('search', 12);
        assert.equal(requests.length, 0);
        await client.request('enable');
        assert.equal(client.deviceEnabled(), true);
        assert.equal(storage.get('kk-search-account-2'), '1');
        await client.record('search', 12, true);
        assert.deepEqual(requests[1].values, {
            action: 'record', kind: 'search', id: '12', grant: 'session-grant', form_key: 'abcdefghijklmnop'
        });
        assert.equal(requests[1].options.credentials, 'same-origin');
        assert.equal(requests[1].options.redirect, 'error');
        assert.equal(requests[1].options.keepalive, true);
        assert.equal(requests[1].options.method, 'POST');
        await client.record('view', 12);
        assert.equal(client.deviceEnabled(), false);
        await client.record('view', 12);
        assert.equal(requests.length, 3);
        assert.equal(storage.get('kk-search-history-2'), '["coffee"]');
        storage.set('kk-search-account-2', '1');
        const disabled = Object.create(Autocomplete.prototype);
        disabled.root = {dataset: {accountHistory: '0', store: '2'}};
        disabled.configureAccount();
        assert.equal(storage.has('kk-search-account-2'), false);
        assert.equal(requests.length, 3);
    } finally {
        globalThis.window = previousWindow;
        globalThis.document = previousDocument;
    }
});

test('reserves mobile space for the keyboard and fixed privacy controls', () => {
    const styles = new Map();
    const panel = {
        style: {setProperty: (key, value) => styles.set(key, value)},
        getBoundingClientRect: () => ({top: 110})
    };
    const position = () => Autocomplete.prototype.positionPanel.call({root: {dataset: {}}, panel});
    const button = {hidden: false, getBoundingClientRect: () => ({top: 585, height: 45})};
    const originalWindow = global.window;
    const originalDocument = global.document;
    try {
        global.window = {innerWidth: 375, innerHeight: 650, visualViewport: {height: 650}};
        global.document = {getElementById: id => id === 'kk-privacy' ? button : null};
        position();
        assert.equal(styles.get('--kk-panel-height'), '463px');
        window.visualViewport.height = 380;
        position();
        assert.equal(styles.get('--kk-panel-height'), '258px');
        window.visualViewport.height = 650;
        button.hidden = true;
        position();
        assert.equal(styles.get('--kk-panel-height'), '528px');
    } finally {
        global.window = originalWindow;
        global.document = originalDocument;
    }
});
