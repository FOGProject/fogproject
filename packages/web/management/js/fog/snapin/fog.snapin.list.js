(function($) {
    var enabledBadge = '<span class="badge text-bg-success"><i class="fas fa-circle-check"></i></span>',
        disabledBadge = '<span class="badge text-bg-danger"><i class="fas fa-circle-xmark"></i></span>';

    var table = $.registerListPage({
        order: [
            [0, 'asc']
        ],
        columns: [
            {data: 'mainlink'},
            {data: 'protected'},
            {data: 'isEnabled'},
            {data: 'toReplicate'},
            {data: 'packtype'}
        ],
        rowId: 'id',
        columnDefs: [
            {
                responsivePriority: -1,
                targets: 0,
            },
            {
                render: function(data, type, row) {
                    var lock = '<span class="badge text-bg-warning"><i class="fas fa-lock fa-1x"></i></span>';
                    var unlock = '<span class="badge text-bg-danger"><i class="fas fa-unlock fa-fx"></i></span>';
                    if (row.protected > 0) {
                        return lock;
                    } else {
                        return unlock;
                    }
                },
                targets: 1
            },
            {
                render: function(data, type, row) {
                    if (row.isEnabled > 0) {
                        return enabledBadge;
                    } else {
                        return disabledBadge;
                    }
                },
                targets: 2
            },
            {
                render: function(data, type, row) {
                    if (row.toReplicate > 0) {
                        return enabledBadge;
                    } else {
                        return disabledBadge;
                    }
                },
                targets: 3
            },
            {
                responsivePriority: 0,
                render: function(data, type, row) {
                    if (data > 0) {
                        return enabledBadge;
                    } else {
                        return disabledBadge;
                    }
                },
                targets: 4
            }
        ]
    });
    $.registerItemSwitch(table);

    // Shared command-builder UI (fog.common.js), scoped to the create form.
    // wirePackTypes IS set:
    // this modal renders the same _addFields() form the add page does, so it
    // has a "Snapin Pack Template" select, and leaving it unwired meant picking
    // a pack template here silently did nothing to Run With / Run With Args.
    $('#create-form').initSnapinCommandUI({wirePackTypes: true});
})(jQuery);
