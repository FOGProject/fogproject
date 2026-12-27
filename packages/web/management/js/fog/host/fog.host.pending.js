(function($) {
    // Approve
    var approveSelected = $('#approve'),
        approveModal = $('#approveModal'),
        confirmApprove = $('#confirmApproveModal'),
        cancelApprove = $('#cancelApprovalModal'),
        // Form to work with.
        pendingForm = $('#host-pending-form'),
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
        order: [
            [0, 'asc']
        ],
        columns: [
            {data: 'name'},
            {data: 'primac'},
            {data: 'description'}
        ],
        rowId: 'id',
        columnDefs: [
            {
                responsivePriority: -1,
                render: function (data, type, row) {
                    return '<a href="../management/index.php?node=host&sub=edit&id=' + row.id + '">' + data + '</a>';
                },
                targets: 0
            },
            {
                responsivePriority: 0,
                render: function (data, type, row) {
                    if (type !== 'display') {
                        return data;
                    }
                    return (data || '') + macVendorIcon(row.primac_vendor);
                },
                targets: 1
            }
        ],
        url: '../management/index.php?node='
            + Common.node
            + '&sub=getPendingList'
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
})(jQuery);
