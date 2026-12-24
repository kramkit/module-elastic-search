define(['mage/translate'], function (translate) {
    'use strict';

    function parse(text) {
        const entries = new Map();
        const errors = [];
        text.split(/\r\n?|\n/).forEach((raw, index) => {
            const line = raw.trim();
            if (!line) {
                return;
            }
            const match = /^([a-z][a-z0-9_]{0,62}):([1-9]|[1-4][0-9]|50):(match|phrase|prefix|exact|all|any|suffix|contains|fuzzy)$/.exec(line);
            if (!match || entries.has(match[1]) || entries.size >= 16) {
                errors.push(index + 1);
            } else {
                entries.set(match[1], {weight: match[2], mode: match[3]});
            }
        });
        return {entries, errors};
    }

    function node(tag, label = '') {
        const element = document.createElement(tag);
        element.textContent = label;
        return element;
    }

    function init(config, root) {
        const source = document.getElementById(config.id);
        if (!source || root.children.length) {
            return;
        }

        const field = node('select');
        const weight = node('input');
        weight.type = 'number';
        weight.min = '1';
        weight.max = '50';
        const mode = node('select');
        for (const [value, label] of [
            ['match', translate('Words')], ['prefix', translate('Complete last word')],
            ['all', translate('All words')], ['any', translate('Any word')],
            ['suffix', translate('Ends with')], ['contains', translate('Contains')],
            ['fuzzy', translate('Spelling tolerance')], ['phrase', translate('Ordered phrase')], ['exact', translate('Exact keyword')]
        ]) {
            mode.add(new Option(label, value));
        }
        const controls = node('div');
        const actions = node('div');
        const save = node('button');
        const remove = node('button', translate('Remove'));
        const status = node('span');
        status.setAttribute('role', 'status');
        save.type = remove.type = 'button';
        save.className = 'action-secondary';
        remove.className = 'action-tertiary';
        for (const [control, caption] of [
            [field, translate('Searchable field')], [weight, translate('Weight')], [mode, translate('Match by')]
        ]) {
            const label = node('label', caption);
            label.append(control);
            controls.append(label);
        }
        actions.append(save, remove, status);
        root.append(controls, actions);
        let state;

        function update() {
            const item = state.entries.get(field.value);
            const locked = source.disabled || source.readOnly;
            const invalid = state.errors.length > 0;
            const full = !item && state.entries.size >= 16;
            field.disabled = locked;
            mode.disabled = weight.disabled = locked || !field.value || invalid || full;
            remove.disabled = locked || !item || invalid;
            save.disabled = weight.disabled || !/^(?:[1-9]|[1-4][0-9]|50)$/.test(weight.value);
            save.textContent = item ? translate('Update field') : translate('Add field');
            if (invalid) {
                status.textContent = translate('Check the format, duplicates or field limit on lines %1.')
                    .replace('%1', state.errors.join(', '));
            } else if (full) {
                status.textContent = translate('Remove a field to add another.');
            } else {
                status.textContent = translate('%1 of 16 fields').replace('%1', state.entries.size);
            }
        }

        function select() {
            const item = state.entries.get(field.value);
            weight.value = item?.weight || '5';
            mode.value = item?.mode || 'match';
            update();
        }

        function refresh() {
            const selected = field.value;
            state = parse(source.value);
            field.replaceChildren();
            const keys = new Set([...state.entries.keys(), ...Object.keys(config.fields)]);
            for (const code of keys) {
                const name = Object.hasOwn(config.fields, code) ? config.fields[code] : code;
                field.add(new Option(name === code ? code : name + ' · ' + code, code));
            }
            if (keys.has(selected)) {
                field.value = selected;
            }
            select();
        }

        function commit(deleting) {
            if (source.disabled || source.readOnly || (deleting ? remove : save).disabled) {
                return;
            }
            if (deleting) {
                state.entries.delete(field.value);
            } else {
                state.entries.set(field.value, {weight: weight.value, mode: mode.value});
            }
            source.value = Array.from(state.entries, ([key, item]) =>
                [key, item.weight, item.mode].join(':')).join('\n');
            source.dispatchEvent(new Event('input', {bubbles: true}));
            source.dispatchEvent(new Event('change', {bubbles: true}));
            status.textContent = translate('List updated. Use Save Config to apply it.');
        }

        field.addEventListener('change', select);
        weight.addEventListener('input', update);
        weight.addEventListener('keydown', event => {
            if (event.key === 'Enter') {
                event.preventDefault();
                commit(false);
            }
        });
        save.addEventListener('click', () => commit(false));
        remove.addEventListener('click', () => commit(true));
        source.addEventListener('input', refresh);
        source.addEventListener('change', refresh);
        new MutationObserver(update).observe(source, {attributes: true, attributeFilter: ['disabled', 'readonly']});
        refresh();
    }

    init.parse = parse;
    return init;
});
