(function($) {
    $.registerListPage({
        order: [
            [0, 'asc']
        ],
        columns: [
            {data: 'mainlink'},
            $.escapedColumn('description'),
            {data: 'softwareCount'},
            {data: 'snapinCount'},
            {data: 'printerCount'},
            {data: 'certificateCount'},
            {data: 'groupCount'},
            {data: 'hostCount'},
            {data: 'modelCount'}
        ],
        rowId: 'id',
        columnDefs: [
            {
                responsivePriority: -1,
                targets: 0
            },
            {
                // The counts are added to the page of rows after the query,
                // so the server cannot sort on them.
                orderable: false,
                targets: [2, 3, 4, 5, 6, 7, 8]
            }
        ]
    });
})(jQuery);
