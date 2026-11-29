(function($) {
    // The boot menu order page: ?node=ipxe&sub=order (#2200).
    //
    // Page::_setJavascripts() loads this file by name for that sub. The PHP
    // writes the rows into data-rows and the text into data-i18n, so the grid
    // holds exactly what IpxeManagement::order() sorted, and a row's position
    // is the number the grid shows.
    //
    // The grid is NOT paged. Drag and drop works on the rows on screen, so a
    // paged grid could not move a row past the page edge.
    var grid = $('#ipxe-order-grid'),
        saveBtn = $('#ipxe-order-save'),
        rows = grid.data('rows') || [],
        i18n = grid.data('i18n') || {},
        dt;

    // Moves a row one place for a user who cannot drag: the row swaps
    // positions with its neighbor, which is what a drop does.
    function moveRow(r, step) {
        var all = dt.rows({order: 'applied'}).data().toArray(),
            at = $.inArray(r, all),
            to = at + step,
            tmp;
        if (at < 0 || to < 0 || to >= all.length) {
            return;
        }
        tmp = r.pos;
        r.pos = all[to].pos;
        all[to].pos = tmp;
        dt.rows().invalidate().draw(false);
    }

    dt = grid.DataTable({
        data: rows,
        columns: [
            {
                data: null,
                defaultContent: '',
                className: 'ipxe-handle',
                width: '8em',
                render: function(d, type) {
                    if (type !== 'display') {
                        return '';
                    }
                    return '<i class="fas fa-grip-vertical text-muted me-1" title="'
                        + $.escapeHtml(i18n.dragTitle) + '"></i>'
                        + '<button type="button" class="btn btn-sm btn-link p-0 '
                        + 'ipxe-up" title="' + $.escapeHtml(i18n.moveUp) + '">'
                        + '<i class="fas fa-arrow-up"></i></button>'
                        + ' <button type="button" class="btn btn-sm btn-link p-0 '
                        + 'ipxe-down" title="' + $.escapeHtml(i18n.moveDown) + '">'
                        + '<i class="fas fa-arrow-down"></i></button>';
                }
            },
            {data: 'pos'},
            {
                data: 'name',
                render: function(d, type) {
                    return type === 'display' ? $.escapeHtml(d) : d;
                }
            },
            {
                data: 'description',
                render: function(d, type) {
                    return type === 'display' ? $.escapeHtml(d) : d;
                }
            },
            {data: 'order'}
        ],
        // Rows sit in the order of their position and in no other: RowReorder
        // writes the new position into 'pos' and redraws, so the grid has to
        // sort on it. No column is orderable, so no header click can fight it.
        orderFixed: [[1, 'asc']],
        columnDefs: [{orderable: false, targets: '_all'}],
        // No default order on top of orderFixed: it would sort column 0 too.
        order: [],
        // Nothing is user-sortable, so no header should show a sort arrow.
        // DataTables has no option to hide the arrow orderFixed draws, so
        // drop the empty spans that carry it.
        initComplete: function() {
            $(this.api().table().header()).find('.dt-column-order').remove();
        },
        paging: false,
        info: false,
        searching: false,
        dom: 't',
        autoWidth: false,
        language: {emptyTable: i18n.empty},
        rowReorder: {
            dataSrc: 'pos',
            selector: 'td.ipxe-handle',
            // The up and down buttons live in the handle cell. RowReorder
            // tests the clicked element itself, and a click on a button lands
            // on its <i> icon, so the icon is excluded too, or the mousedown
            // starts a drag and the button never moves the row.
            excludedChildren: 'a, a *, button, button *',
            update: true
        }
    });

    grid.on('click', '.ipxe-up', function() {
        moveRow(dt.row($(this).closest('tr')).data(), -1);
    });
    grid.on('click', '.ipxe-down', function() {
        moveRow(dt.row($(this).closest('tr')).data(), 1);
    });

    saveBtn.on('click', function(e) {
        e.preventDefault();
        var ids = $.map(
            dt.rows({order: 'applied'}).data().toArray(),
            function(r) {
                return r.id;
            }
        );
        saveBtn.prop('disabled', true);
        // The POST goes through $.apiCall(), so bootstrap-csrf.js adds the
        // CSRF token as it does for every other FOG POST.
        $.apiCall(
            'POST',
            '../management/index.php?node=' + Common.node + '&sub=order',
            {ids: ids},
            function(err) {
                saveBtn.prop('disabled', false);
                if (err) {
                    return;
                }
                // The server numbered the items 1 to N in this order, so the
                // Display Order column now equals the position.
                dt.rows().every(function() {
                    var r = this.data();
                    r.order = r.pos;
                });
                dt.rows().invalidate().draw(false);
            }
        );
    });
})(jQuery);
