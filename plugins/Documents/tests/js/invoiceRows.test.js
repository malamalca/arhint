const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const context = {};
vm.runInNewContext(fs.readFileSync(require.resolve('../../webroot/js/invoiceRows.js'), 'utf8'), context);

for (const kind of ['items', 'taxes']) {
    test(kind + ' survive remove-first and repeated additions', () => {
        function row(index) {
            const controls = ['id', 'vat_id', kind === 'items' ? 'qty' : 'base'].map(key => ({
                name: 'invoices_' + kind + '[' + index + '][' + key + ']',
                id: 'invoice-invoices-' + kind + '-' + index + '-' + key,
                getAttribute(attr) { return this[attr]; },
                setAttribute(attr, value) { this[attr] = value; }
            }));
            return { cloneNode: () => row(index), querySelectorAll: () => controls };
        }
        const rows = [row(0), row(1)];
        const create = context.invoiceRowFactory({
            querySelector: () => rows[0], querySelectorAll: () => rows.flatMap(r => r.querySelectorAll())
        });
        rows.shift();
        rows.push(create(), create());
        const controls = rows.flatMap(r => r.querySelectorAll());
        const submitted = new URLSearchParams(controls.map((c, i) => [c.name, i]));
        assert.equal(new Set(submitted.keys()).size, 9);
        assert.equal(new Set(controls.map(c => c.id)).size, 9);
        assert.equal(submitted.get('invoices_' + kind + '[1][vat_id]'), '1');
        assert.equal(submitted.get('invoices_' + kind + '[3][vat_id]'), '7');
    });
}
