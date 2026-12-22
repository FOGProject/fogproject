(function($) {
    var jscolors = $('.jscolor');
    if ($(jscolors).length !== 0) {
        $(jscolors).each((index, element) => {
            let color = $('#graphcolor').val();
            new jscolor(element, {'value': color});
        });
    }

    var enabledBadge = '<span class="badge text-bg-success"><i class="fas fa-circle-check"></i></span>',
        disabledBadge = '<span class="badge text-bg-danger"><i class="fas fa-circle-xmark"></i></span>';

    $.registerListPage({
        order: [
            [0, 'asc']
        ],
        columns: [
            {data: 'mainlink'},
            {data: 'storagegroupLink'},
            {data: 'isEnabled'},
            {data: 'isMaster'},
            {data: 'ip', visible: false},
            {data: 'maxClients'}
        ],
        rowId: 'id',
        columnDefs: [
            {
                responsivePriority: -1,
                targets: 0
            },
            {
                responsivePriority: 0,
                targets: 1
            },
            {
                render: function(data, type, row) {
                    return (data > 0 ? enabledBadge : disabledBadge);
                },
                targets: 2
            },
            {
                render: function(data, type, row) {
                    return (data > 0 ? enabledBadge : disabledBadge);
                },
                targets: 3
            }
        ]
    });
})(jQuery);
