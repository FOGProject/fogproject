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

    // The Snapins card (#2336): the snapins the service copies since #2386.
    // Read-only, so no select. The page renders the card only for a user who
    // holds snapin.view. The table has its own id, so its saved layout is
    // its own and not the sync items grid's.
    if ($('#syncpath-snapins').length) {
        $('#syncpath-snapins').registerTable(null, {
            order: [
                [0, 'asc']
            ],
            columns: [
                {data: 'mainlink'},
                {data: 'file'},
                {data: 'isEnabled'},
                {data: 'toReplicate'},
                {data: 'primarygroup'},
                {data: 'othergroups'}
            ],
            rowId: 'id',
            columnDefs: [
                {responsivePriority: -1, targets: 0},
                {render: flag('isEnabled'), targets: 2},
                {render: flag('toReplicate'), targets: 3},
                // Built by the page, not a column of the table.
                {orderable: false, targets: [4, 5]}
            ],
            processing: true,
            serverSide: true,
            ajax: {
                url: '../management/index.php?node=' + Common.node +
                    '&sub=getSnapinList',
                type: 'post'
            }
        });
    }
})(jQuery);
