'use strict';

const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

let parse;
vm.runInNewContext(fs.readFileSync(require.resolve('../../view/adminhtml/web/js/weights.js'), 'utf8'), {
    define(dependencies, factory) {
        parse = factory(label => label).parse;
    }
});

test('parses custom fields, CRLF and all ranking modes in configured order', () => {
    const {entries, errors} = parse('name:8:prefix\r\nsku:50:exact\n\n maker_value:1:match \nsubtitle:20:phrase');
    assert.equal(errors.length, 0);
    assert.deepEqual([...entries.keys()], ['name', 'sku', 'maker_value', 'subtitle']);
    assert.equal(entries.get('sku').weight, '50');
    assert.equal(entries.get('name').mode, 'prefix');
});

test('flags every malformed or duplicate line without changing the original weight', () => {
    const {entries, errors} = parse('name:2:match\nname:3:prefix\nsku:0:exact\nx:51:phrase\n*bad:8:match\na:4:unknown');
    assert.deepEqual([...errors], [2, 3, 4, 5, 6]);
    assert.equal(entries.get('name').weight, '2');
});

test('the editor enforces the query engine limit of sixteen weighted fields', () => {
    const {entries, errors} = parse(Array.from({length: 17}, (_, i) => 'title_' + i + ':10:phrase').join('\n'));
    assert.equal(entries.size, 16);
    assert.deepEqual([...errors], [17]);
});
