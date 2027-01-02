(function($) {
    // ---------------------------------------------------------------
    // GENERAL TAB
    $.registerGeneralTab({
        nameInputSel: '#bundle',
        formSel: '#bundle-general-form'
    });

    // ---------------------------------------------------------------
    // SOFTWARE TAB
    // One grid: the software this bundle holds in run order, with the
    // per-item Action. The shared helper draws, edits and saves it, the way
    // it does for the group Software tab. Adds go through Bundle::addItems().
    var bundleSoftwareTable = $.registerSoftwareGrid({
        slug: 'bundle-software',
        node: Common.node,
        id: Common.id
    });

    // ---------------------------------------------------------------
    // SNAPINS TAB
    // allowAdd is false when the server locked the add: a grantor of this
    // bundle is outside the user's sites. Remove and order stay live.
    var bundleSnapinOrder = $.registerOrderList({
        list: '#bundle-snapin-order-list',
        save: '#bundle-snapin-order-save',
        sub: 'getSnapinOrderList',
        field: 'snapinorder',
        empty: 'No snapins are in this bundle.'
    });
    var bundleSnapinsTable = $.registerAssociationTab({
        slug: 'bundle-snapin',
        item: 'snapin',
        sub: 'getSnapinsList',
        allowAdd: $('#bundle-snapin-send').attr('data-add-locked') !== '1',
        afterCommit: bundleSnapinOrder.load
    });
    // wirePackTypes matches the snapin ADD page, since this modal renders the
    // same _addFields() form. The create button is absent on a locked add.
    $.registerCreateAndAssociate('bundle-snapin', bundleSnapinsTable, {
        onForm: function(form) {
            form.initSnapinCommandUI({wirePackTypes: true});
        }
    });

    // ---------------------------------------------------------------
    // PRINTERS TAB
    var bundlePrinterOrder = $.registerOrderList({
        list: '#bundle-printer-order-list',
        save: '#bundle-printer-order-save',
        sub: 'getPrinterOrderList',
        field: 'printerorder',
        empty: 'No printers are in this bundle.'
    });
    var bundlePrintersTable = $.registerAssociationTab({
        slug: 'bundle-printer',
        item: 'printer',
        sub: 'getPrintersList',
        allowAdd: $('#bundle-printer-send').attr('data-add-locked') !== '1',
        afterCommit: bundlePrinterOrder.load
    });
    // The printer create form hides all but the selected type section, and
    // that JS lives on the printer pages, which do not load here.
    // node:'printer' because Common.node is 'bundle' here.
    $.registerCreateAndAssociate('bundle-printer', bundlePrintersTable, {
        onForm: function(form) {
            form.initPrinterFormUI({node: 'printer'});
        },
        validate: ':input:visible'
    });

    // ---------------------------------------------------------------
    // CLIENT CERTIFICATES TAB (#4440). No order. An add asks first: the
    // bundle then needs certificate.edit to be granted.
    if ($('#bundle-certificate-table').length) {
        var bundleCertificatesTable = $.registerAssociationTab({
            slug: 'bundle-certificate',
            item: 'certificate',
            sub: 'getCertificatesList',
            allowAdd: $('#bundle-certificate-send').attr('data-add-locked') !== '1',
            confirmAdd: '#bundle-certificate-dialog'
        });
        $.registerCreateAndAssociate('bundle-certificate', bundleCertificatesTable);
    }

    // Enable searching
    if (Common.search && Common.search.length > 0) {
        bundleSnapinsTable.search(Common.search).draw();
        bundlePrintersTable.search(Common.search).draw();
        if (bundleSoftwareTable) {
            bundleSoftwareTable.search(Common.search).draw();
        }
    }
})(jQuery);
