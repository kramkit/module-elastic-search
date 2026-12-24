/* Standalone, opt-in headless search component. */
(() => {
    'use strict';
    if (customElements.get('kramkit-search')) return;

    const query = 'query($q:String!){kramkitSearch(query:$q){products{name url image price rating rating_source}' +
        ' categories{name url} pages{name url} suggestions{name url} sections{title links{name url}' +
        ' products{name url image price rating rating_source}}}}';

    function node(tag, className = '', text = '') {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = text;
        return element;
    }

    class KramkitSearch extends HTMLElement {
        connectedCallback() {
            if (this.shadowRoot) return;
            const root = this.attachShadow({mode: 'open'});
            const style = node('style');
            style.textContent = `
                :host { display:block; position:relative; font:inherit; --ink:#17213a; --wash:#edf5f2 }
                * { box-sizing:border-box }
                form { display:flex; padding:4px; background:white; border:1px solid #aebdbb; border-radius:14px }
                form:focus-within { border-color:#146153; box-shadow:0 0 0 3px #14615324 }
                input,button { min-height:42px; font:inherit; border:0; border-radius:10px }
                input { min-width:0; flex:1; padding-inline:12px; color:var(--ink); background:transparent }
                button { cursor:pointer; padding-inline:18px; background:#146153; font-weight:650; color:white }
                .panel { position:absolute; inset-inline:0; top:calc(100% + 6px); z-index:20; padding:6px;
                    background:white; color:var(--ink); max-height:min(65dvh,34rem); overflow:auto;
                    border:1px solid #d6e0e0; border-radius:14px; box-shadow:0 14px 40px #192e3d24 }
                ul { list-style:none; padding:0; margin:0 }
                a { display:flex; gap:12px; align-items:center; padding:10px; color:inherit; min-height:44px;
                    border-radius:9px; text-decoration:none; overflow-wrap:anywhere; font-weight:550 }
                a:hover,a:focus-visible { background:var(--wash); outline-offset:-2px }
                .badge,img { flex:none; width:42px; height:42px; object-fit:contain; border-radius:8px }
                .badge { display:grid; place-items:center; background:#e6eeef; color:#28565a; font-weight:bold }
                .price { margin-inline-start:auto; white-space:nowrap; font-variant-numeric:tabular-nums }
                small { display:block; color:#4d5f64; font-weight:400; margin-block-start:3px }
                .heading { padding:12px 10px 4px; color:#456260; font-size:.8em; letter-spacing:.03em }
                .status:not(:empty) { padding:12px }
                @media(max-width:480px) { .panel { max-height:48dvh } a { font-size:.925em; gap:8px } }
            `;
            const form = node('form');
            form.method = 'get';
            form.action = this.safeUrl(this.getAttribute('search-url') || '/catalogsearch/result/') || '/catalogsearch/result/';
            form.setAttribute('role', 'search');
            this.input = node('input');
            Object.assign(this.input, {
                type: 'search', name: 'q', autocomplete: 'off', maxLength: 128,
                placeholder: this.text('placeholder', 'Search the store')
            });
            this.input.setAttribute('aria-label', this.input.placeholder);
            this.input.setAttribute('aria-controls', 'results');
            this.input.setAttribute('aria-expanded', 'false');
            const button = node('button', '', this.text('submit', 'Search'));
            button.type = 'submit';
            form.append(this.input, button);
            this.panel = node('div', 'panel');
            this.panel.id = 'results';
            this.panel.hidden = true;
            this.status = node('div', 'status');
            this.status.setAttribute('role', 'status');
            this.list = node('ul');
            this.panel.append(this.status, this.list);
            root.append(style, form, this.panel);
            this.sequence = 0;
            this.input.addEventListener('compositionstart', () => this.close());
            this.input.addEventListener('compositionend', () => this.schedule());
            this.input.addEventListener('input', event => { if (!event.isComposing) this.schedule(); });
            root.addEventListener('keydown', event => this.handleKeys(event));
            root.addEventListener('focusout', event => {
                if (!root.contains(event.relatedTarget)) this.close();
            });
        }

        disconnectedCallback() { this.close(); }

        text(name, fallback) { return this.getAttribute('text-' + name) || fallback; }

        safeUrl(value) {
            if (typeof value !== 'string' || !value.trim()) return '';
            try {
                const url = new URL(value, document.baseURI);
                return url.origin === location.origin && /^https?:$/.test(url.protocol)
                    && !url.username && !url.password ? url.href : '';
            } catch (_) {
                return '';
            }
        }

        handleKeys(event) {
            if (event.isComposing || this.panel.hidden) return;
            if (event.key === 'Escape') {
                event.preventDefault();
                this.close();
                this.input.focus();
                return;
            }
            if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
            const links = Array.from(this.list.querySelectorAll('a'));
            if (!links.length) return;
            const index = links.indexOf(this.shadowRoot.activeElement);
            event.preventDefault();
            if (event.key === 'ArrowUp') {
                (index > 0 ? links[index - 1] : index === 0 ? this.input : links.at(-1)).focus();
            } else {
                (links[index + 1] || this.input).focus();
            }
        }

        close() {
            clearTimeout(this.timer);
            this.controller?.abort();
            this.sequence++;
            this.panel.hidden = true;
            this.input.setAttribute('aria-expanded', 'false');
        }

        schedule() {
            this.close();
            const phrase = this.input.value.trim();
            this.list.replaceChildren();
            if (!phrase) return;
            const delay = Math.min(2000, Math.max(100, Number(this.getAttribute('delay')) || 300));
            this.timer = setTimeout(() => this.search(phrase), delay);
        }

        async search(phrase) {
            const endpoint = this.safeUrl(this.getAttribute('graphql-url') || '/graphql');
            const sequence = ++this.sequence;
            const controller = new AbortController();
            this.controller = controller;
            const timeout = setTimeout(() => controller.abort(), 8000);
            this.panel.hidden = false;
            this.input.setAttribute('aria-expanded', 'true');
            this.status.textContent = this.text('loading', 'Searching…');
            try {
                if (!endpoint) throw new Error();
                const headers = {'Content-Type': 'application/json'};
                const store = this.getAttribute('store');
                if (store && /^[a-zA-Z0-9_]+$/.test(store)) headers.Store = store;
                const response = await fetch(endpoint, {
                    method: 'POST', headers, credentials: 'same-origin', redirect: 'error',
                    signal: controller.signal, body: JSON.stringify({query, variables: {q: phrase}})
                });
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (sequence !== this.sequence) return;
                if (data.errors || !data.data?.kramkitSearch) throw new Error();
                this.render(data.data.kramkitSearch);
            } catch (_) {
                if (sequence === this.sequence) {
                    this.status.textContent = this.text('error', 'Suggestions are unavailable.');
                }
            } finally {
                clearTimeout(timeout);
            }
        }

        render(result) {
            const seen = new Set();
            this.list.replaceChildren();
            const group = (title, items, products = false) => {
                let first = true;
                for (const item of items || []) {
                    const url = this.safeUrl(item?.url);
                    if (!url || seen.has(url) || typeof item.name !== 'string' || !item.name.trim()) continue;
                    if (first && title) {
                        this.list.append(node('li', 'heading', title));
                        first = false;
                    }
                    seen.add(url);
                    const row = node('li');
                    const link = node('a');
                    link.href = url;
                    const label = node('span', '', item.name);
                    label.dir = 'auto';
                    if (products) {
                        const src = this.safeUrl(item.image);
                        const badge = node('span', 'badge', Array.from(item.name.trim())[0].toLocaleUpperCase());
                        badge.setAttribute('aria-hidden', 'true');
                        if (src) {
                            const image = node('img');
                            image.alt = '';
                            image.referrerPolicy = 'no-referrer';
                            image.addEventListener('error', () => image.replaceWith(badge), {once: true});
                            image.src = src;
                            link.append(image);
                        } else {
                            link.append(badge);
                        }
                        if (item.rating > 0 && item.rating <= 100) {
                            label.append(node('small', '', '★ ' + (item.rating / 20).toFixed(1)
                                + (item.rating_source ? ' · ' + item.rating_source : '')));
                        }
                    }
                    link.append(label);
                    if (products && item.price) link.append(node('span', 'price', item.price));
                    row.append(link);
                    this.list.append(row);
                }
            };
            group(this.text('products', 'Products'), result.products, true);
            group(this.text('categories', 'Categories'), result.categories);
            group(this.text('pages', 'Pages'), result.pages);
            group(this.text('suggestions', 'Suggested searches'), result.suggestions);
            for (const section of result.sections || []) {
                group(section.title, section.links);
                group(section.title, section.products, true);
            }
            this.status.textContent = seen.size ? '' : this.text('empty', 'No suggestions.');
        }
    }

    customElements.define('kramkit-search', KramkitSearch);
})();
