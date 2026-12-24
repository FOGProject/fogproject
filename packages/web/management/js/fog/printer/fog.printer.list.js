(function($) {
    $.registerListPage({
        order: [
            [0, 'asc']
        ],
        columns: [
            {data: 'mainlink'},
            {data: 'config'},
            {data: 'model'},
            {data: 'port'},
            {data: 'file'},
            {data: 'ip'},
            {data: 'configFile'}
        ],
        rowId: 'id',
        columnDefs: [
            {
                responsivePriority: -1,
                targets: 0
            },
            {
                responsivePriority: 0,
                render: function(data, type, row) {
                    return row.config == 'Local' ? 'TCP/IP' : data;
                },
                targets: 1
            }
        ],
        // The create form hides the fields of the types not chosen, so only
        // the visible inputs are checked and sent.
        processTarget: ':input:visible'
    });
    // Type-section + copy-from-existing wiring, shared with the printer add
    // page and the association-tab create modal. Scoped to the create form so
    // it cannot reach fields outside the modal.
    $('#create-form').initPrinterFormUI();
})(jQuery);
