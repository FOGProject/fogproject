/**
 * The Storage Sync list (#2322): the built-in items and the items an
 * administrator added (#2336). The grid does not select, so there is no
 * delete selected. An item is created from the menu and deleted from its
 * own page.
 */
(function($) {
    var yes = '<span class="badge text-bg-success"><i class="fas fa-circle-check"></i></span>',
        no = '<span class="badge text-bg-danger"><i class="fas fa-circle-xmark"></i></span>';

    function flag(field) {
        return function(data, type, row) {
            if (type !== 'display') {
                return data;
            }
            return row[field] > 0 ? yes : no;
        };
    }

    $('#dataTable').registerTable(null, {
        order: [
            [0, 'asc']
        ],
        columns: [
            {data: 'mainlink'},
            {data: 'path'},
            {data: 'kind'},
            {data: 'isEnabled'},
            {data: 'toReplicate'},
            {data: 'primarygroup'},
            {data: 'othergroups'}
        ],
        rowId: 'id',
        columnDefs: [
            {responsivePriority: -1, targets: 0},
            {render: flag('isEnabled'), targets: 3},
            {render: flag('toReplicate'), targets: 4},
            // Built by the page, not a column of the table.
            {orderable: false, targets: [2, 5, 6]}
        ],
        processing: true,
        serverSide: true,
        ajax: {
            url: '../management/index.php?node=' + Common.node + '&sub=list',
            type: 'post'
        }
    });
})(jQuery);
