jQuery.fn.InvoiceItemEditor = function (pOptions) {
    var default_options = {
        popupId:    '#div-popup-vats',
        itemsAutocompleteUrl: '',
        vats: {}
    };
    if (!this.length || !this[0].querySelector('tbody > tr')) return;
    const newRow = invoiceRowFactory(this[0]);
    var $this = this;
    var clickedTaxButton = null;
    var options = {};

    this.onTaxButtonClick = function () {
        clickedTaxButton = this;
        popupLinkClick(this, 'popup_vats');

        return false;
    }

    this.selectTax = function () {
        var id = $(this).val();
        var row = $(this).closest('tr');

        if (typeof options.vats[id] != 'undefined') {
            $('input.invoices-item-vat_percent', row).val(options.vats[id].percent);
            $('input.invoices-item-vat_title', row).val(options.vats[id].descript);
        } else {
            $('input.invoices-item-vat_percent', row).val(0);
            $('input.invoices-item-vat_title', row).val('');
        }

        $this.recalculateRow(row);

        $('input.invoices-item-descript', row).focus();

        return false;
    }

    this.onInputsChange = function () {
        var row = $(this).closest('tr');
        $this.recalculateRow(row);
    }

    function rounded(value, factor) {
        return Math.sign(value) * Math.round(Math.abs(value) * factor + 1e-9) / factor;
    }

    this.recalculateRow = this.calculateTotalSum = function () {
        var totalSum = 0;
        var totalLineSum = 0;
        var reverse = $('#invoice-inversed-tax').is(':checked');

        $('#invoice-items-table > tbody:last > tr').each(function () {
            var price = $('input.invoices-item-price', this).val();
            var discount = $('input.invoices-item-discount', this).val();
            var qty = $('input.invoices-item-qty', this).val();
            var tax = parseFloat($('input.invoices-item-vat_percent', this).val());
            if (!tax) {
                tax = 0;
            }

            var gross = rounded(price * qty, 10000);
            var itemTotal = rounded(gross - rounded(gross * discount / 100, 10000), 100);
            var lineTotal = reverse ? itemTotal : itemTotal + rounded(itemTotal * tax / 100, 100);
            $('td.td-invoices-item-total > span', this).text(LilFloatFormat(itemTotal, 2));
            $('td.td-invoices-item-line-total > span', this).text(LilFloatFormat(lineTotal, 2));

            totalSum += itemTotal;
            totalLineSum += lineTotal;
        });
        $('#invoice-items-grand-total').html(LilFloatFormat(totalLineSum, 2));
        $('#invoice-items-total').html(LilFloatFormat(totalSum, 2));
    }

    this.addRow = function () {
        var rowClone = $(newRow());
        $this.clearRow(rowClone);

        $('input.invoices-item-qty', rowClone).each(function () {
            $(this).blur($this.onInputsChange); });
        $('input.invoices-item-price', rowClone).each(function () {
            $(this).blur($this.onInputsChange); });
        $('input.invoices-item-discount', rowClone).each(function () {
            $(this).blur($this.onInputsChange); });

        $('select.invoices-item-vat_id', rowClone).change($this.selectTax);
        $('a.invoices-item-remove', rowClone).click($this.onRemoveButtonClick);
        $('tbody:last', $this).append(rowClone);

        var elem = $('input.invoices-item-descript', rowClone).get(0);

        $this.initDescriptAutocomplete(elem);

        return false;
    }

    // Initializes the autocomplete on the description input and makes sure that
    // the quantity field is always the next tab stop (Materialize autocomplete
    // injects focusable <ul>/<li> elements right after the input).
    this.initDescriptAutocomplete = function (elem) {
        if (!elem) {
            return;
        }

        var autocomplete = M.Autocomplete.init(elem, $this.InvoicesItemAutocomplete(elem));

        elem.addEventListener('keydown', function (e) {
            if (e.key !== 'Tab' || e.shiftKey || e.ctrlKey || e.altKey || e.metaKey) {
                return;
            }

            var qty = $('input.invoices-item-qty', $(elem).closest('tr')).get(0);
            if (!qty) {
                return;
            }

            e.preventDefault();
            if (autocomplete && typeof autocomplete.close === 'function') {
                autocomplete.close();
            }
            qty.focus();
            qty.select();
        });
    }

    this.onRemoveButtonClick = function () {
        var row = $(this).closest('tr');

        if ($('tbody:last > tr', $this).length > 1) {
            $(row).remove(); // we have to remove row so we know how many rows are actually visible
        } else {
            $this.clearRow(row);
        }

        $this.calculateTotalSum();

        return false;
    }

    this.clearRow = function (row) {
        // hidden fields
        $('input.invoices-item-id', row).val('');
        $('select.invoices-item-vat_id', row).val('');
        $('input.invoices-item-vat_percent', row).val('');
        $('input.invoices-item-vat_title', row).val('');
        $('input.invoices-item-item_id', row).val('');

        // visible fields
        $('input.invoices-item-descript', row).val('');
        $('input.invoices-item-qty', row).val('0.00');
        $('input.invoices-item-unit', row).val('');
        $('input.invoices-item-price', row).val('');
        $('input.invoices-item-discount', row).val('0.00');

        // hide link image
        $('img.image-item-check', row).hide();

        $('td.td-invoices-item-total > span', row).html('-');
        $('td.td-invoices-item-line-total > span', row).html('');

        // remove action from delete row button
        $('a.invoices-item-remove', row).attr('href', '#');

        $('.error-message', row).remove();
        $('.error', row).removeClass('error');
        $('.form-error', row).removeClass('form-error');
    }

    // initialization
    options = jQuery().extend(true, {}, default_options, pOptions);

    ////////////////////////////////////////////////////////////////////////////////////////////////
    // AUTOCOMPLETE FUNCTIONALITY FOR ITEM DESCRIPTION
    this.InvoicesItemAutocomplete = function (elem) {
        const row = $(elem).closest("tr");
        return {
            onSearch: (text, autocomplete) => {
                $.get(options.itemsAutocompleteUrl + "?term=" + encodeURIComponent(text)).done(function(data) {
                    if (data.length > 1 || (data.length == 1 && text != data[0].value)) {
                        autocomplete.setMenuItems(data);

                        $('.invoices-item-item_id', row).val('');
                        $('.image-item-check', row).hide();
                    } else {
                        autocomplete.setMenuItems([]);
                    }
                });
            },
            onAutocomplete: (entries) => {
                if (entries.length == 1) {
                    let item = entries[0];

                    $('.invoices-item-item_id', row).val(item.id);
                    $('.image-item-check', row).show();

                    $('.invoices-item-qty', row).val(parseFloat(item.qty));
                    $('.invoices-item-unit', row).val(item.unit);
                    $('.invoices-item-price', row).val(parseFloat(item.price));
                    $('.invoices-item-discount', row).val(parseFloat(item.discount));

                    $('.invoices-item-vat_id', row).val(item.vat.id);
                    $('.invoices-item-vat_title', row).val(item.vat.descript);
                    $('.invoices-item-vat_percent', row).val(parseFloat(item.vat.percent));

                    $this.recalculateRow(row);
                }
            }
        };
    };


    $('input.invoices-item-descript', this).each(function () {
        $this.initDescriptAutocomplete(this);
    });

    $('input.invoices-item-qty', this).blur($this.onInputsChange);
    $('input.invoices-item-price', this).blur($this.onInputsChange);
    $('input.invoices-item-discount', this).blur($this.onInputsChange);
    $('a#add-invoices-item-row', this).click($this.addRow);
    $('a.invoices-item-remove', this).click($this.onRemoveButtonClick);

    $('select.invoices-item-vat_id').change($this.selectTax);
    if ($this.length) {
        $('#invoice-inversed-tax').on('change', $this.calculateTotalSum);
    }
}
