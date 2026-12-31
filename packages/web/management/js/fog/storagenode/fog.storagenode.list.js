(function($) {
    var jscolors = $('.fog-jscolor');
    if ($(jscolors).length !== 0) {
        $(jscolors).each((index, element) => {
            // The picker reads the field. An empty color stays empty (#3544).
            new jscolor(element, {'required': false});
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
        ],
        // The node is 'storagenode' (#4518).
        noun: 'storage node'
    });
})(jQuery);
