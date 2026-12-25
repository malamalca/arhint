// Capture the original controls before Materialize creates any autocomplete markup.
function invoiceRowFactory(table) {
    const template = table.querySelector('tbody > tr').cloneNode(true);
    let next = 0;
    for (const field of table.querySelectorAll('[name]')) {
        const match = field.name.match(/^invoices_(?:items|taxes)\[(\d+)\]/);
        if (match) next = Math.max(next, Number(match[1]) + 1);
    }
    return function () {
        const row = template.cloneNode(true);
        const index = next++;
        for (const field of row.querySelectorAll('[name]')) {
            field.name = field.name.replace(/^(invoices_(?:items|taxes))\[\d+\]/, '$1[' + index + ']');
        }
        for (const element of row.querySelectorAll('[id], [for]')) {
            for (const attr of ['id', 'for']) {
                const value = element.getAttribute(attr);
                if (value) element.setAttribute(attr, value.replace(
                    /^(invoice-invoices-(?:items|taxes)-)\d+-/, (_, prefix) => prefix + index + '-'
                ));
            }
        }
        return row;
    };
}
