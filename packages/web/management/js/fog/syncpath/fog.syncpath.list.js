/**
 * The Storage Sync list (#2322): the built-in items and the items an
 * administrator added (#2336). Add creates an item, then opens the page of
 * the new item, so the admin can pick its storage groups (#4219). There is no
 * delete selected: an item is deleted from its own page.
 *
 * The buttons of each table set Enabled and Replicate of the selected items
 * (#3844). They post to the page of the items, so the page draws them only for
 * a user who may edit the items.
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

    // The switches of one table. The page names the kind on each button.
    function registerSwitches(table, kind) {
        $.registerItemSwitch(table, $('.item-switch[data-node="' + kind + '"]'));
    }

    var table = $.registerListPage({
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
            {className: 'fog-syncpath-name-col', responsivePriority: -1, targets: 0},
            {render: flag('isEnabled'), targets: 3},
            {render: flag('toReplicate'), targets: 4},
            // Built by the page, not a column of the table.
            {orderable: false, targets: [2, 5, 6]}
        ],
        onCreate: function(data) {
            if (!data || !data.id) {
                table.draw(false);
                return;
            }
            $.carryToasts();
            window.location = '../management/index.php?node='
                + Common.node
                + '&sub=edit&id='
                + parseInt(data.id, 10);
        }
    });
    registerSwitches(table, 'syncpath');

    // The Snapins card (#2336) and the Images card (#2336 step 5): the items
    // the service copies since #2386. The page renders each card only for a
    // user who holds snapin.view or image.view. Each table has its own id, so
    // its saved layout is its own and not the sync items grid's.
    function itemTable(kind, selector, fileField, sub, withNewest) {
        if (!$(selector).length) {
            return;
        }
        var columns = [
            {data: 'mainlink'},
            {data: fileField},
            {data: 'isEnabled'},
            {data: 'toReplicate'},
            {data: 'primarygroup'},
            {data: 'othergroups'}
        ];
        // The Images card only (#2961): the group that holds the newest
        // copy, empty when it is the primary group.
        if (withNewest) {
            columns.push({data: 'newestgroup'});
        }
        registerSwitches($(selector).registerTable(null, {
            order: [
                [0, 'asc']
            ],
            columns: columns,
            rowId: 'id',
            columnDefs: [
                {className: 'fog-syncpath-name-col', responsivePriority: -1, targets: 0},
                {render: flag('isEnabled'), targets: 2},
                {render: flag('toReplicate'), targets: 3},
                // Built by the page, not a column of the table.
                {orderable: false, targets: withNewest ? [4, 5, 6] : [4, 5]}
            ],
            processing: true,
            serverSide: true,
            ajax: {
                url: '../management/index.php?node=' + Common.node +
                    '&sub=' + sub,
                type: 'post'
            }
        }), kind);
    }
    itemTable('snapin', '#syncpath-snapins', 'file', 'getSnapinList', false);
    itemTable('image', '#syncpath-images', 'path', 'getImageList', true);
})(jQuery);
