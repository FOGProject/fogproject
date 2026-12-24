(function($) {
    // Deploy, Multi-Cast and Queue Task on the ticked groups. The server draws
    // them disabled (GroupManagement::queueTaskActions()), and only for a user
    // who may start them.
    var queueTask = $('#queueTask'),
        queueTaskModal = $('#queueTaskModal'),
        quickTasks = $('.btn-actionbox .quicktask');

    var table = $.registerListPage({
        onSelect: function(selected) {
            quickTasks.add(queueTask).prop('disabled', selected.count() === 0);
        },
        order: [
            [0, 'asc']
        ],
        columns: [
            {data: 'mainlink'},
            {data: 'members'},
            {data: 'grants'}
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
                // Not sortable. The counts behind this column are primed one
                // page at a time rather than selected, so the server has no
                // expression to ORDER BY and a header click would re-request
                // the page and hand back the same order -- which reads as
                // the grid being broken. See the group arm of
                // Route::_gridColumns() for why it is not folded into the
                // list query instead.
                orderable: false,
                // Kept through the responsive collapse: "does this group
                // push software" is the question the column exists for, and
                // it does not stop mattering on a narrow window.
                responsivePriority: 1,
                render: function(data, type, row) {
                    // Display only. Sort, search and the CSV export get the
                    // server's plain comma-joined text back untouched --
                    // markup baked into the value is the GH-1446 failure,
                    // where registerExportTable() escapes each cell and the
                    // badges land in the CSV as literal '<span class="...'.
                    if (type !== 'display') {
                        return data;
                    }
                    var list = row.grants_list || [];
                    if (!list.length) {
                        return '';
                    }
                    // Escaped with the same helper every other JS-rendered
                    // cell uses. These strings are composed server-side
                    // because they are translated, not because they are
                    // trusted.
                    // text-bg-secondary, not bg-secondary: it pins the
                    // text color as well as the background, both
                    // !important, so the badge reads the same in either
                    // theme. See the host list's group chips for the rule
                    // in fog-default-ui that otherwise wins the color.
                    return $.map(list, function(grant) {
                        return '<span class="badge text-bg-secondary me-1">' +
                            $.escapeHtml(String(grant)) +
                            '</span>';
                    }).join('');
                },
                targets: 2
            }
        ]
    });
    $.registerPeerOriginConfirmation(table);

    // Opens the group task form: the edit page's own for one group, and the
    // same form for the set for two or more. The ids of the set are the ones
    // ticked now, when the form opens.
    function openTaskForm(type, name) {
        var groups = $.getSelectedIds(table);
        if (groups.length < 1) {
            return;
        }
        $.openGroupTaskForm(
            name,
            $.groupTaskFormUrl(groups, type),
            groups.length > 1 ? groups.join(',') : ''
        );
    }

    // A created tasking clears the ticks, as on the host list.
    $('#task-modal').on('fog:groupTasked', function() {
        table.rows({selected: true}).deselect();
    });

    quickTasks.on('click', function(e) {
        e.preventDefault();
        openTaskForm($(this).attr('data-type'), $(this).attr('data-name'));
    });
    queueTask.on('click', function() {
        queueTaskModal.modal('show');
    });
    // The picker closes first, so the two modals never stack.
    $('.queuetaskitem').on('click', function(e) {
        e.preventDefault();
        var type = $(this).attr('data-type'),
            name = $(this).attr('data-name');
        queueTaskModal.one('hidden.bs.modal', function() {
            openTaskForm(type, name);
        });
        $.hideModal(queueTaskModal);
    });
})(jQuery);
