(function($) {
    $.registerListPage({
        order: [
            [0, 'asc']
        ],
        columns: [
            {data: 'mainlink'},
            // Plain text an administrator typed, so it is escaped here.
            $.escapedColumn('slug'),
            $.escapedColumn('mask'),
            {data: 'enabled'}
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
                    var enabled = '<span class="badge text-bg-success"><i class="fas fa-circle-check"></i></span>';
                    var disabled = '<span class="badge text-bg-danger"><i class="fas fa-circle-xmark"></i></span>';
                    return data > 0 ? enabled : disabled;
                },
                targets: 3
            }
        ],
        // The node is 'regprofile' (#4518).
        noun: 'registration profile'
    });
})(jQuery);
