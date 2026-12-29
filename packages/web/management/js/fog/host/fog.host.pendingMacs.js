(function($) {
    // Approve
    var approveSelected = $('#approve'),
        approveAll = $('#approveAll'),
        approveModal = $('#approveModal'),
        confirmApprove = $('#confirmApproveModal'),
        cancelApprove = $('#cancelApprovalModal'),
        // Form to work with.
        pendingForm = $('#mac-pending-form'),
        method = pendingForm.attr('method'),
        action = pendingForm.attr('action');

    // Delete is the standard Delete selected of $.registerListPage; Approve
    // follows the same selection.
    approveSelected.prop('disabled', true);
    var table = $.registerListPage({
        deleteButton: '#delete',
        createModal: false,
        onSelect: function (selected) {
            approveSelected.prop('disabled', selected.count() == 0);
        },
        deleteOpts: {
            url: '../management/index.php?node=' + Common.node + '&sub=' + Common.sub
        },
        order: [
            [0, 'asc']
        ],
        columns: [
            {data: 'hostLink'},
            {data: 'mac'}
        ],
        columnDefs: [
            {
                render: function (data, type, row) {
                    if (type !== 'display') {
                        return data;
                    }
                    return (data || '') + macVendorIcon(row.mac_vendor);
                },
                targets: 1
            }
        ],
        rowId: 'id',
        url: '../management/index.php?node='
            + Common.node
            + '&sub=getPendingMacList'
    });

    approveSelected.on('click', function() {
        approveSelected.prop('disabled', true);
        $('#delete').prop('disabled', true);
        var rows = table.rows({selected: true}),
            toApprove = $.getSelectedIds(table),
            opts = {
                approvepending: 1,
                pending: toApprove
            };
        $.apiCall(method,action,opts,function(err) {
            // On only for the rows that are still ticked.
            var none = !table.rows({selected: true}).count();
            approveSelected.prop('disabled', none);
            $('#delete').prop('disabled', none);
            if (err) {
                return;
            }
            table.draw(false);
            table.rows({selected: true}).deselect();
        });
    });

    // Select All only reaches the page the browser holds. Approve all
    // matching sends the grid's own request, unpaged, and the server
    // approves every row that request matches.
    approveAll.prop('disabled', true);
    table.on('draw', function() {
        approveAll.prop('disabled', table.page.info().recordsDisplay < 1);
    });
    approveAll.on('click', function() {
        approveModal.find('.modal-body').text(
            'Approve all '
            + table.page.info().recordsDisplay
            + ' pending MACs that match the current filter?'
        );
        approveModal.modal('show');
    });
    confirmApprove.on('click', function() {
        var opts = table.ajax.params();
        opts.start = 0;
        opts.length = -1;
        opts.approveall = 1;
        approveAll.prop('disabled', true);
        fogSyncActionBox(table);
        confirmApprove.prop('disabled', true);
        $.apiCall(method,action,opts,function() {
            confirmApprove.prop('disabled', false);
            $.hideModal(approveModal);
            // The draw handler re-enables the button from the new count.
            table.draw(false);
            table.rows({selected: true}).deselect();
        });
    });
})(jQuery);
