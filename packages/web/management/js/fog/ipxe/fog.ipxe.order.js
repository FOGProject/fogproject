(function($) {
    // The boot menu order page: ?node=ipxe&sub=order (#2200, #2254).
    //
    // Page::_setJavascripts() loads this file by name for that sub. The PHP
    // writes the rows into data-rows and the text into data-i18n, so the grid
    // holds exactly what IpxeManagement::order() sorted.
    //
    // The rows are a tree: each row names its parent (0 is the top level), and
    // the grid shows it depth first, a child under its parent and indented.
    // A row's `pos` is its place in that listing, 1 to N. It is the sort key
    // while the user moves rows, and the number the save posts as the order.
    // The server checks every parent (PXEMenuOptions::save()), so this script
    // only keeps the tree a tree: it never makes a loop or a parent that is
    // not a submenu.
    //
    // The grid is NOT paged. Drag and drop works on the rows on screen, so a
    // paged grid could not move a row past the page edge.
    // Only stops a walk up the parents that a loop in bad data would keep
    // going. The server caps real depth lower (PXEMenuOptions::MAX_DEPTH).
    var MAX_WALK = 40,
        grid = $('#ipxe-order-grid'),
        saveBtn = $('#ipxe-order-save'),
        rows = grid.data('rows') || [],
        i18n = grid.data('i18n') || {},
        byId = {},
        dt;

    $.each(rows, function(i, r) {
        byId[r.id] = r;
    });
    // A parent that is no row, or is no submenu, is the top level here. The
    // server holds the same view of it, so the save posts what the page shows.
    $.each(rows, function(i, r) {
        if (!r.parent || !byId[r.parent] || !byId[r.parent].submenu) {
            r.parent = 0;
        }
    });

    // The rows whose parent is pid, in position order.
    function children(pid) {
        return $.grep(rows, function(r) {
            return r.parent === pid;
        }).sort(function(a, b) {
            return a.pos - b.pos;
        });
    }

    // The row and every row under it.
    function subtree(r) {
        var out = [r];
        $.each(children(r.id), function(i, c) {
            out = out.concat(subtree(c));
        });
        return out;
    }

    // Numbers every row 1 to N, depth first, from the parents and from the
    // sibling order the positions hold now. A row a loop in the data left
    // unreachable goes last, so no row drops out of the save.
    function flatten() {
        var n = 0,
            seen = {};
        function walk(pid) {
            $.each(children(pid), function(i, r) {
                if (seen[r.id]) {
                    return;
                }
                seen[r.id] = true;
                r.pos = ++n;
                walk(r.id);
            });
        }
        walk(0);
        $.each(rows, function(i, r) {
            if (!seen[r.id]) {
                r.pos = ++n;
            }
        });
    }

    function depthOf(r) {
        var d = 0;
        while (r.parent && byId[r.parent] && d < MAX_WALK) {
            r = byId[r.parent];
            d++;
        }
        return d;
    }

    function redraw() {
        flatten();
        dt.rows().invalidate().draw(false);
    }

    // Moves a row one place among its siblings for a user who cannot drag:
    // the two swap positions, which is what a drop does.
    function moveRow(r, step) {
        var sib = children(r.parent),
            at = $.inArray(r, sib),
            to = at + step,
            tmp;
        if (at < 0 || to < 0 || to >= sib.length) {
            return;
        }
        tmp = r.pos;
        r.pos = sib[to].pos;
        sib[to].pos = tmp;
        redraw();
    }

    // Moves a row into the submenu just above it, as its last item.
    function moveIn(r) {
        var sib = children(r.parent),
            at = $.inArray(r, sib),
            above = at > 0 ? sib[at - 1] : null;
        if (!above || !above.submenu) {
            return;
        }
        r.parent = above.id;
        r.pos = rows.length + 1;
        redraw();
    }

    // Moves a row out of its submenu, to sit just after that submenu.
    function moveOut(r) {
        var up = byId[r.parent];
        if (!up) {
            return;
        }
        r.parent = up.parent;
        r.pos = up.pos + 0.5;
        redraw();
    }

    // A drop. The row (with everything under it) lands where the user let go.
    // The row now above it decides the level: under a submenu it is the
    // submenu's first item, under any other row it joins that row's level, and
    // at the very top it is top level.
    function dropRow(r, to) {
        var all = $.map(rows, function(x) { return x; }).sort(function(a, b) {
                return a.pos - b.pos;
            }),
            from = $.inArray(r, all),
            block = subtree(r),
            above;
        if (from < 0 || to < 0 || to >= all.length || to === from
            || $.inArray(all[to], block) >= 0) {
            return;
        }
        // Moving down, the row goes after the row it was dropped on. Moving
        // up, it goes before it, so it sits under the row before that one.
        above = to > from ? all[to] : (to > 0 ? all[to - 1] : null);
        if (!above) {
            r.parent = 0;
            r.pos = 0;
        } else if (above.submenu) {
            r.parent = above.id;
            r.pos = above.pos + 0.5;
        } else {
            r.parent = above.parent;
            r.pos = above.pos + 0.5;
        }
        redraw();
    }

    flatten();

    dt = grid.DataTable({
        data: rows,
        columns: [
            {
                data: null,
                defaultContent: '',
                className: 'ipxe-handle',
                width: '11em',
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
                        + '<i class="fas fa-arrow-down"></i></button>'
                        + ' <button type="button" class="btn btn-sm btn-link p-0 '
                        + 'ipxe-out" title="' + $.escapeHtml(i18n.moveOut) + '">'
                        + '<i class="fas fa-arrow-left"></i></button>'
                        + ' <button type="button" class="btn btn-sm btn-link p-0 '
                        + 'ipxe-in" title="' + $.escapeHtml(i18n.moveIn) + '">'
                        + '<i class="fas fa-arrow-right"></i></button>';
                }
            },
            {data: 'pos'},
            {
                data: 'name',
                render: function(d, type, row) {
                    if (type !== 'display') {
                        return d;
                    }
                    // The name is escaped. The indent is a number.
                    return '<span style="padding-left:' + (depthOf(row) * 1.5)
                        + 'em">'
                        + (row.submenu ? '<i class="fas fa-folder me-1"></i>' : '')
                        + $.escapeHtml(d) + '</span>';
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
        // Rows sit in the order of their position and in no other: the script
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
            // The buttons live in the handle cell. RowReorder tests the
            // clicked element itself, and a click on a button lands on its
            // <i> icon, so the icon is excluded too, or the mousedown starts
            // a drag and the button never moves the row.
            excludedChildren: 'a, a *, button, button *',
            // RowReorder only reports the drop. dropRow() works out the
            // parent, so the plain position swap it would write is not wanted.
            update: false
        }
    });

    dt.on('row-reorder', function(e, diff, edit) {
        var node = edit.triggerRow.node(),
            r = edit.triggerRow.data(),
            to = -1;
        $.each(diff, function(i, d) {
            if (d.node === node) {
                to = d.newPosition;
            }
        });
        if (to >= 0) {
            dropRow(r, to);
        }
    });

    grid.on('click', '.ipxe-up', function() {
        moveRow(dt.row($(this).closest('tr')).data(), -1);
    });
    grid.on('click', '.ipxe-down', function() {
        moveRow(dt.row($(this).closest('tr')).data(), 1);
    });
    grid.on('click', '.ipxe-in', function() {
        moveIn(dt.row($(this).closest('tr')).data());
    });
    grid.on('click', '.ipxe-out', function() {
        moveOut(dt.row($(this).closest('tr')).data());
    });

    saveBtn.on('click', function(e) {
        e.preventDefault();
        var sorted = dt.rows({order: 'applied'}).data().toArray(),
            ids = $.map(sorted, function(r) {
                return r.id;
            }),
            parents = {};
        $.each(sorted, function(i, r) {
            parents[r.id] = r.parent;
        });
        saveBtn.prop('disabled', true);
        // The POST goes through $.apiCall(), so bootstrap-csrf.js adds the
        // CSRF token as it does for every other FOG POST. A refusal comes
        // back as the model's message and apiCall() shows it; the server
        // wrote nothing, so the page keeps the tree for the user to fix.
        $.apiCall(
            'POST',
            '../management/index.php?node=' + Common.node + '&sub=order',
            {ids: ids, parents: parents},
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
