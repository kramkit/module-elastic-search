const {test} = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const source = fs.readFileSync(require('node:path').join(__dirname, '../../view/frontend/web/js/search-element.js'), 'utf8');
test('registers once and rejects external and executable URLs', () => {
    let registered, count = 0;
    const context = {HTMLElement: class {}, customElements: {get: () => registered, define: (_, value) => {registered = value; count++;}}, document: {baseURI: 'https://store.example/'}, location: {origin: 'https://store.example'}, URL};
    vm.runInNewContext(source, context); vm.runInNewContext(source, context);
    assert.equal(count, 1);
    const element = new registered();
    assert.equal(element.safeUrl('/product'), 'https://store.example/product');
    assert.equal(element.safeUrl('https://other.example/'), '');
    assert.equal(element.safeUrl('javascript:alert(1)'), '');
    assert.equal(element.safeUrl(''), '');
    assert.equal(element.safeUrl(undefined), '');
    assert.equal(element.safeUrl('https://user@store.example/product'), '');
});
