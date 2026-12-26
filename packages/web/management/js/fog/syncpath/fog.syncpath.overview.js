/**
 * Storage Sync -> Overview.
 *
 * The left list comes from ?node=syncpath&sub=getOverviewSyncItems. A click
 * loads that item's summary (?node=syncpath&sub=overviewPane&item=N&kind=K)
 * into the right pane, and the pane fills itself from
 * ?node=syncpath&sub=getOverview&item=N&kind=K. The type, group and node
 * filters are shared (fog.overview.js); they go with every request as
 * itemtype=, group= and storagenode=. All text comes from PHP, in data-
 * attributes, so it is translated there.
 *
 * Each change goes to the page of the item (#3844): Enabled and Replicate to
 * its sub=itemswitch, and a storage group to its sub=edit, as its own Storage
 * Groups tab sends it. A new sync item goes to node=syncpath&sub=add.
 *
 * The service records a state once for each cycle, so the pane refreshes every
 * 10 minutes. A faster poll would only add load.
 */
(function($) {
    var ROOT = '#syncpath-overview',
        PANE_POLL_MS = 600000,
        GROUP = '#syncpath-overview-filter-group',
        NODE = '#syncpath-overview-filter-storagenode',
        // The badge of each state. A copy that has started is not a problem.
        STATE_CLASS = {
            insync: 'text-bg-success',
            copying: 'text-bg-info',
            running: 'text-bg-info',
            pending: 'text-bg-secondary',
            offline: 'text-bg-danger',
            failed: 'text-bg-danger',
            refused: 'text-bg-warning'
        };

    // ---------------------------------------------------------------
    // FILTERS: a node belongs to one group.

    // Hides the node options of other groups, and clears a node that does not
    // fit the chosen group.
    function fitNodes() {
        var group = String($(GROUP).val() || '0'),
            node = $(NODE);
        node.find('option[data-group]').each(function() {
            var show = group === '0' || $(this).attr('data-group') === group;
            $(this).prop('hidden', !show).prop('disabled', !show);
        });
        if (node.val() !== '0' && node.find('option:selected').prop('disabled')) {
            node.val('0');
        }
    }

    // The group of the chosen node, when no group is chosen.
    function groupFromNode() {
        var option = $(NODE).find('option:selected'),
            group = option.attr('data-group');
        if ($(NODE).val() !== '0' && String($(GROUP).val()) === '0' && group) {
            $(GROUP).val(group);
        }
    }

    // A change handler on the select itself runs before the shared script's
    // handler on the root, so the shared script reads the fitted values.
    $(GROUP).on('change', fitNodes);
    $(NODE).on('change', function() {
        groupFromNode();
        fitNodes();
    });

    // ---------------------------------------------------------------
    // SUMMARY PANE

    function stateCell(row, i18n) {
        if (!row.state) {
            return '<span class="text-muted">'
                + $.escapeHtml(i18n.notChecked || '') + '</span>';
        }
        var label = (i18n.states || {})[row.state] || row.state;
        if (row.state === 'copying') {
            label = String(i18n.copyStarted || '').replace('%s', row.lastChange);
        }
        return '<span class="badge ' + (STATE_CLASS[row.state] || 'text-bg-secondary')
            + '">' + $.escapeHtml(label) + '</span>';
    }

    // FOG records no copy state for an image. Its rows have the integrity.
    function integrityCell(row) {
        var integrity = row.integrity || {};
        return '<span class="badge text-bg-' + $.escapeHtml(integrity.color || 'secondary')
            + '">' + $.escapeHtml(integrity.label) + '</span>';
    }

    function renderNodes(d, i18n, isImage) {
        var rows = '';
        $.each(d.rows || [], function(i, r) {
            var id = parseInt(r.id, 10) || 0;
            rows += '<tr><td><a href="?node=storagenode&sub=edit&id=' + id + '">'
                + $.escapeHtml(r.name) + '</a></td><td>'
                + $.escapeHtml(r.group) + '</td><td>'
                + $.escapeHtml(r.master ? i18n.master : i18n.member) + '</td><td>'
                + (isImage
                    ? integrityCell(r)
                    : stateCell(r, i18n) + '</td><td>'
                        + $.escapeHtml(r.lastCheck) + '</td><td>'
                        + $.escapeHtml(r.message))
                + '</td></tr>';
        });
        if (rows === '') {
            rows = '<tr><td colspan="' + (isImage ? 4 : 6) + '" class="text-muted">'
                + $.escapeHtml(i18n.noRows || '') + '</td></tr>';
        }
        $('#syncpath-overview-nodes tbody').html(rows);
    }

    function renderSyncOverview(d) {
        var i18n = $('#syncpath-overview-card').data('i18n') || {};
        if ($('#syncpath-overview-card').attr('data-kind') === 'image') {
            renderNodes(d, i18n, true);
            return;
        }
        $('#syncpath-overview-cycle').text(
            d.cycle
                ? String(i18n.cycle || '').replace('%s', d.cycle)
                : (i18n.noCycle || '')
        );
        // Each count opens the nodes it counts, from the same getOverview
        // request the pane uses (the item, kind and filters it was loaded with).
        var card = document.querySelector('#syncpath-overview-card'),
            listOpts = {
                url: '../management/index.php?node=syncpath&sub=getOverview&' + $.param(
                    $.extend(
                        {
                            item: parseInt(card.getAttribute('data-item-id'), 10),
                            kind: overview.selectedKind() || card.getAttribute('data-kind')
                        },
                        overview.filters()
                    )
                ),
                rows: function(json) { return json.rows; },
                perm: 'storagenode',
                href: function(row) {
                    return '?node=storagenode&sub=edit&id=' + encodeURIComponent(row.id);
                }
            };
        $.overviewListCount(
            '#syncpath-overview-tile-insync',
            parseInt(d.insync, 10) || 0,
            $.extend({}, listOpts, {
                filter: function(row) { return row.state === 'insync'; },
                suffix: ' / ' + (parseInt(d.total, 10) || 0)
            })
        );
        $.overviewListCount(
            '#syncpath-overview-tile-problems',
            parseInt(d.problems, 10) || 0,
            $.extend({}, listOpts, {
                filter: function(row) {
                    return row.state === 'failed' || row.state === 'offline'
                        || row.state === 'refused';
                }
            })
        );
        $.fogOverview.setTile('syncpath-overview-tile-lastcopy', d.lastCopy || '—');
        renderNodes(d, i18n, false);
    }

    function loadSyncOverview() {
        // doPageLoad() clears the interval, but a request in flight can land
        // after the page is gone. Poll only the item whose pane is shown.
        var card = document.querySelector('#syncpath-overview-card');
        if (!card) {
            return;
        }
        var id = parseInt(card.getAttribute('data-item-id'), 10),
            kind = overview.selectedKind() || card.getAttribute('data-kind');
        $.ajax({
            url: '../management/index.php?node=syncpath&sub=getOverview',
            data: $.extend({item: id, kind: kind}, overview.filters()),
            dataType: 'json',
            success: function(d) {
                // Dropped when the user has moved to another item.
                if (id === overview.selectedId()
                    && kind === (overview.selectedKind() || card.getAttribute('data-kind'))) {
                    renderSyncOverview(d);
                }
            }
        });
    }

    // The list, the search, the filters, the selection and the pane load are
    // shared (fog.overview.js). This page fills the pane and polls it.
    var overview = $.fogOverview({
        root: ROOT,
        onPane: function() {
            loadSyncOverview();
        }
    });
    fitNodes();
    // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
    setInterval(loadSyncOverview, PANE_POLL_MS);

    // ---------------------------------------------------------------
    // CHANGES (#3844)

    // Enabled and Replicate of the open item. Delegated, since the pane is
    // replaced when another item is selected. The reload also runs after a
    // refusal: the item can be gone.
    $(ROOT).on('click', '.item-switch', function(e) {
        e.preventDefault();
        var card = document.querySelector('#syncpath-overview-settings');
        if (!card) {
            return;
        }
        $.itemSwitch(
            $(this),
            [parseInt(card.getAttribute('data-item-id'), 10)],
            overview.reload
        );
    });

    // Call it before a request that changes an item. The function it returns
    // opens that item. When the user selected another item while the request
    // ran, it keeps that one open and only loads the list and the pane again.
    function openerFor() {
        var shownId = overview.selectedId(),
            shownKind = overview.selectedKind();
        return function(id, kind) {
            if (shownId === overview.selectedId()
                && shownKind === overview.selectedKind()) {
                overview.select(id, kind);
                // select() can have cleared the group filter.
                fitNodes();
            } else {
                overview.reload();
            }
        };
    }

    // Create New Storage Sync Item: the dialog of the list page. While it is
    // open the user cannot select, so the selection of that moment counts.
    var openCreated;
    $('#createnew').on('click', function() {
        openCreated = openerFor();
    });
    $.registerCreateModal(function(data) {
        openCreated(parseInt(data.id, 10), 'syncpath');
    });

    // Add image or snapin, and Add to a storage group: one dialog.
    var addModal = $('#syncpath-addgroup-modal'),
        addKind = $('#syncpath-addgroup-kind'),
        addItem = $('#syncpath-addgroup-item'),
        addGroup = $('#syncpath-addgroup-group'),
        addError = $('#syncpath-addgroup-error'),
        addSend = $('#syncpath-addgroup-send'),
        // The Overview list of each kind: its sub and the key of its rows.
        ITEM_LISTS = {
            image: {sub: 'getOverviewImages', key: 'images'},
            snapin: {sub: 'getOverviewSnapins', key: 'snapins'}
        },
        // Counts the times the dialog opened. An answer for an older one does
        // not close the dialog or write in it.
        addTurn = 0;

    function openAddModal(kind, id, name) {
        addTurn++;
        addKind.val(kind).trigger('change');
        if (id) {
            // new Option() sets the name as text.
            addItem.append(new Option(name, id, true, true)).trigger('change');
        }
        addGroup.val('').trigger('change');
        addError.text('');
        addSend.prop('disabled', false);
        addModal.modal('show');
    }

    if (addModal.length) {
        addItem.select2({
            width: '100%',
            // In the dialog, or the list opens behind it.
            dropdownParent: addModal,
            ajax: {
                delay: 250,
                url: function() {
                    var kind = addKind.val();
                    return '../management/index.php?node=' + kind
                        + '&sub=' + ITEM_LISTS[kind].sub;
                },
                data: function(params) {
                    return {search: params.term || ''};
                },
                dataType: 'json',
                processResults: function(data) {
                    // The other type, when it changed while the search ran.
                    var list = ITEM_LISTS[addKind.val()] || {};
                    return {
                        results: $.map(data[list.key] || [], function(item) {
                            return {id: item.id, text: item.name};
                        })
                    };
                }
            }
        });
        // An item belongs to one type. Without a type there is no list.
        addKind.on('change', function() {
            addItem.empty().prop('disabled', !ITEM_LISTS[addKind.val()])
                .trigger('change');
        });
        $('#syncpath-overview-additem').on('click', function(e) {
            e.preventDefault();
            openAddModal(addKind.find('option[value!=""]').first().val());
        });
        // Delegated: the button is in the pane.
        $(ROOT).on('click', '#syncpath-overview-addgroup', function(e) {
            e.preventDefault();
            var card = $('#syncpath-overview-settings');
            openAddModal(
                card.attr('data-kind'),
                parseInt(card.attr('data-item-id'), 10),
                card.attr('data-name')
            );
        });
        addSend.on('click', function(e) {
            e.preventDefault();
            var kind = addKind.val(),
                id = parseInt(addItem.val(), 10) || 0,
                group = parseInt(addGroup.val(), 10) || 0,
                turn = addTurn,
                open = openerFor();
            if (!ITEM_LISTS[kind] || !id || !group) {
                addError.text(addError.attr('data-required'));
                return;
            }
            addError.text('');
            addSend.prop('disabled', true);
            $.apiCall(
                'post',
                '../management/index.php?node=' + kind + '&sub=edit&id=' + id
                    + '&tab=' + kind + '-storagegroup',
                {confirmadd: 1, additems: [group]},
                function(err, data) {
                    var current = turn === addTurn;
                    if (current) {
                        addSend.prop('disabled', false);
                    }
                    if (err) {
                        // The dialog stays open with the reason.
                        if (current) {
                            addError.text((data && data.error) || '');
                        }
                        // The item is gone, so the list is old.
                        if (err.status === 404) {
                            overview.reload();
                        }
                        return;
                    }
                    if (current) {
                        $.hideModal(addModal);
                    }
                    open(id, kind);
                }
            );
        });
    }

    var operations = $('#syncpath-operations-pane');
    if (!operations.length) {
        return;
    }

    var snapshot = null,
        pending = false,
        i18n = operations.data('i18n'),
        feedback = operations.find('[role="status"]'),
        body = operations.find('tbody'),
        search = $('#syncpath-operations-search'),
        operationType = $('#syncpath-operations-type'),
        statusFilter = $('#syncpath-operations-status');

    function renderOperations() {
        if (!snapshot) {
            return;
        }
        var term = search.val().trim().toLocaleLowerCase(),
            operation = operationType.val(),
            status = statusFilter.val(),
            fragment = document.createDocumentFragment();
        snapshot.rows.forEach(function(row) {
            var metadata = i18n.operations[row.operation],
                matches = [row.source, row.configuredSource, row.sourceGroup, row.destination, row.group, row.image, row.targetImage].some(function(value) {
                    return String(value || '').toLocaleLowerCase().indexOf(term) !== -1;
                });
            if (!metadata || !matches || (operation && row.operation !== operation)
                || (status && row.operation + ':' + row.status !== status)) {
                return;
            }
            var tr = document.createElement('tr'),
                source = [row.source, row.sourceGroup].filter(Boolean),
                destination = [row.destination].filter(Boolean),
                image = [row.image, row.targetImage].filter(Boolean).join(' → '),
                // Raw stored text, set through textContent below, never as HTML.
                details = [row.sourceError, row.message].filter(Boolean);
            if (row.group && row.group !== row.destination) {
                destination.push(row.group);
            }
            if (row.configuredSource) {
                source.push(i18n.configuredSource.replace('%s', function() {
                    return row.configuredSource;
                }));
            }
            if (row.configuredPool) {
                destination.push(i18n.configuredPool.replace('%s', function() {
                    return row.configuredPool;
                }));
            }
            if (row.recordedAt) {
                details.unshift(i18n.recordedAt.replace('%s', function() {
                    return row.recordedAt;
                }));
            }
            if (row.enabled === false) {
                (source.length ? source : destination).push(i18n.disabled);
            }
            if (row.unreachableSince) {
                source.push(i18n.unreachable.replace('%s', function() {
                    return row.unreachableSince;
                }));
            }
            var values = [
                metadata.label, source.join(' · '), destination.join(' · '), image,
                row.sourceGeneration, row.targetGeneration, metadata.states[row.status],
                row.requested, row.automatic, row.lastAttempt, row.lastSuccess, details.join(' ')
            ];
            values.forEach(function(value) {
                if (typeof value === 'boolean') {
                    value = value ? i18n.yes : i18n.no;
                }
                tr.insertCell().textContent = value == null || value === '' ? '—' : value;
            });
            fragment.appendChild(tr);
        });
        var message = !snapshot.rows.length ? i18n.empty
            : (fragment.childNodes.length ? '' : i18n.noMatches);
        feedback.text([message, snapshot.truncated ? i18n.truncated : ''].filter(Boolean).join(' '));
        body.empty().append(fragment);
    }

    function updateStatusOptions() {
        var selected = operationType.val(),
            previous = statusFilter.val();
        statusFilter.find('option').slice(1).remove();
        Object.keys(i18n.operations).forEach(function(operation) {
            if (selected && operation !== selected) {
                return;
            }
            var metadata = i18n.operations[operation];
            Object.keys(metadata.states).forEach(function(status) {
                var label = metadata.states[status];
                statusFilter.append(new Option(selected ? label : metadata.label + ' · ' + label,
                    operation + ':' + status));
            });
        });
        statusFilter.val(previous);
        if (statusFilter.val() === null) {
            statusFilter.val('');
        }
    }

    function loadOperations() {
        if (pending || !document.contains(operations[0]) || !operations.hasClass('active')) {
            return;
        }
        pending = true;
        if (!snapshot) {
            feedback.text(i18n.loading);
        }
        $.ajax({
            url: '../management/index.php?node=syncpath&sub=getOverviewBackgroundOperations',
            dataType: 'json',
            timeout: 15000
        }).done(function(data) {
            snapshot = data;
            renderOperations();
        }).fail(function() {
            snapshot = null;
            body.empty();
            feedback.text(i18n.loadFail);
        }).always(function() {
            pending = false;
        });
    }

    updateStatusOptions();
    search.on('input', renderOperations);
    statusFilter.on('change', renderOperations);
    operationType.on('change', function() {
        updateStatusOptions();
        renderOperations();
    });
    $('#syncpath-operations-tab').on('shown.bs.tab', loadOperations);
    setInterval(loadOperations, 60000);
})(jQuery);
