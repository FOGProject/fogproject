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
 * 10 minutes. A faster poll would only add load. While a Sync now of the shown
 * item runs (#3848), the pane refreshes every 5 seconds.
 */
(function($) {
    var ROOT = '#syncpath-overview',
        PANE_POLL_MS = 600000,
        SYNC_NOW_POLL_MS = 5000,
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
        },
        // The badge of each state of a Sync now.
        SYNC_NOW_CLASS = {
            waiting: 'text-bg-secondary',
            copying: 'text-bg-info',
            checking: 'text-bg-info',
            done: 'text-bg-success',
            failed: 'text-bg-danger'
        },
        // The request of the pane that runs now.
        paneRequest = null,
        // The data that the pane shows.
        shown = null,
        // A Sync now of the shown item runs, as far as this page knows.
        syncNowRuns = false;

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

    // Puts the values in the places %s, %1$s and %2$s of a text, in one pass:
    // a name can hold such a place, or "$&".
    function fill(text, first, second) {
        return String(text || '').replace(/%(?:([12])\$)?s/g, function(place, n) {
            return n === '2' ? second : first;
        });
    }

    // The last Sync now of a node. mayStart: this user can start one now.
    function syncNowCell(row, i18n, mayStart) {
        var last = row.syncNow;
        if (!last) {
            return '';
        }
        var lines = [
            last.state === 'waiting' ? fill(i18n.waitsFor, last.source) : '',
            last.message,
            last.lastSign ? fill(i18n.lastSign, last.lastSign) : ''
        ];
        return '<span class="badge ' + (SYNC_NOW_CLASS[last.state] || 'text-bg-secondary')
            + '">' + $.escapeHtml((i18n.syncNow || {})[last.state] || last.state) + '</span> '
            + '<span class="small text-muted">'
            + $.escapeHtml([last.time, last.by].filter(Boolean).join(' · ')) + '</span>'
            + $.map(lines.filter(Boolean), function(line) {
                return '<div class="small">' + $.escapeHtml(line) + '</div>';
            }).join('')
            + (last.state === 'failed' && mayStart
                ? '<button type="button" class="btn btn-secondary btn-sm mt-1'
                    + ' syncpath-syncnow-again" data-node="' + (parseInt(row.id, 10) || 0)
                    + '">' + $.escapeHtml(i18n.tryAgain) + '</button>'
                : '');
    }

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
                        + $.escapeHtml(r.message)
                        + (i18n.syncNow
                            ? '</td><td>' + syncNowCell(r, i18n, !!d.plan)
                            : ''))
                + '</td></tr>';
        });
        if (rows === '') {
            rows = '<tr><td colspan="' + (isImage ? 4 : (i18n.syncNow ? 7 : 6)) + '" class="text-muted">'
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
        $('#syncpath-overview-syncnow').prop('disabled', !d.plan);
    }

    function loadSyncOverview() {
        // doPageLoad() clears the interval, but a request in flight can land
        // after the page is gone. Poll only the item whose pane is shown, and
        // never while a request runs.
        var card = document.querySelector('#syncpath-overview-card');
        if (!card || paneRequest) {
            return;
        }
        var id = parseInt(card.getAttribute('data-item-id'), 10),
            kind = overview.selectedKind() || card.getAttribute('data-kind');
        paneRequest = $.ajax({
            url: '../management/index.php?node=syncpath&sub=getOverview',
            data: $.extend({item: id, kind: kind}, overview.filters()),
            dataType: 'json',
            // Without it, one request that hangs would stop the poll.
            timeout: 30000,
            // No complete option: it would take the place of the one in
            // $.ajaxSetup, which takes the request out of $.xhrPool.
            success: function(d, status, xhr) {
                endPaneRequest(xhr);
                // Dropped when the user has moved to another item.
                if (id === overview.selectedId()
                    && kind === (overview.selectedKind() || card.getAttribute('data-kind'))
                    && document.contains(card)) {
                    syncNowRuns = !!d.active;
                    // The same answer is not drawn again, so a poll does not
                    // take the focus from a button in the table.
                    if (JSON.stringify(d) !== JSON.stringify(shown)) {
                        shown = d;
                        renderSyncOverview(d);
                    }
                    showNewPlan(id);
                }
            },
            error: function(xhr) {
                endPaneRequest(xhr);
                // A refusal (no permission, no session) comes again each time.
                // A network or server error can pass, so the fast poll goes on.
                if (xhr.status > 0 && xhr.status < 500) {
                    syncNowRuns = false;
                }
                // The item is gone, so the list is old and the poll must end.
                if (xhr.status === 404 && document.contains(card)) {
                    overview.reload();
                }
            }
        });
    }

    // Not when a newer request took the place of this one.
    function endPaneRequest(xhr) {
        if (xhr === paneRequest) {
            paneRequest = null;
        }
    }

    // For a request whose answer can be older than what the user knows now.
    function dropPaneRequest() {
        var old = paneRequest;
        paneRequest = null;
        if (old) {
            old.abort();
        }
    }

    function reloadSyncOverview() {
        dropPaneRequest();
        loadSyncOverview();
    }

    // The list, the search, the filters, the selection and the pane load are
    // shared (fog.overview.js). This page fills the pane and polls it.
    var overview = $.fogOverview({
        root: ROOT,
        onPane: function() {
            shown = null;
            syncNowRuns = false;
            reloadSyncOverview();
        }
    });
    fitNodes();
    // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
    setInterval(loadSyncOverview, PANE_POLL_MS);
    setInterval(function() {
        if (syncNowRuns) {
            loadSyncOverview();
        }
    }, SYNC_NOW_POLL_MS);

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
                            addError.text((data && $.apiErrorText(data)) || '');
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

    // ---------------------------------------------------------------
    // SYNC NOW (#3848)

    var syncModal = $('#syncpath-syncnow-modal'),
        syncText = $('#syncpath-syncnow').data('i18n') || {},
        syncBody = $('#syncpath-syncnow-nodes tbody'),
        syncAll = $('#syncpath-syncnow-all'),
        syncError = $('#syncpath-syncnow-error'),
        syncStart = $('#syncpath-syncnow-start'),
        // The item and the plan that the dialog shows. Start sends these, not
        // a newer plan that the user did not see.
        syncItem = 0,
        syncPlan = null,
        syncSending = false,
        // The server refused the plan. The next one is shown.
        syncStale = false,
        // Counts the times the dialog opened, as addTurn does.
        syncTurn = 0;

    // The nodes with a check mark, from the plan.
    function chosenNodes() {
        var ids = syncBody.find('input:checked').map(function() {
            return parseInt(this.value, 10);
        }).get();
        return (syncPlan ? syncPlan.nodes : []).filter(function(node) {
            return ids.indexOf(node.id) !== -1;
        });
    }

    // Start, the check mark in the header, and the nodes whose source is not
    // selected, for the nodes that are selected now.
    function fitSyncNow() {
        var chosen = chosenNodes(),
            boxes = syncBody.find('input'),
            all = chosen.length > 0 && chosen.length === boxes.length;
        syncAll.prop('checked', all)
            .prop('indeterminate', chosen.length > 0 && !all)
            .prop('disabled', !boxes.length);
        syncStart.prop('disabled', syncSending || !chosen.length);
        $('#syncpath-syncnow-follows').html($.map(
            chosen.filter(function(node) {
                return !chosen.some(function(other) {
                    return other.ids.indexOf(node.source) !== -1;
                });
            }),
            function(node) {
                return '<li>' + $.escapeHtml(
                    fill(syncText.follows, node.name, node.sourceName)
                ) + '</li>';
            }
        ).join(''));
    }

    // nodeID: the node that is selected at the start, 0 for none.
    function drawSyncNow(id, plan, nodeID) {
        var i18n = $('#syncpath-overview-card').data('i18n') || {},
            rows = $.map(plan.nodes, function(node) {
                return '<tr><td><input type="checkbox" class="form-check-input" value="'
                    + (parseInt(node.id, 10) || 0) + '" aria-label="'
                    + $.escapeHtml(fill(syncText.selectOne, node.name)) + '"'
                    + (node.ids.indexOf(nodeID) !== -1 ? ' checked' : '') + '></td><td>'
                    + $.escapeHtml(node.name) + '</td><td>'
                    + $.escapeHtml(node.group) + '</td><td>'
                    + $.escapeHtml(node.sourceName) + '</td><td>'
                    + stateCell(node, i18n) + '</td></tr>';
            }).join('');
        syncItem = id;
        syncPlan = plan;
        $('#syncpath-syncnow-name').text(plan.name);
        $('#syncpath-syncnow-path').text(plan.path);
        syncBody.html(rows || '<tr><td colspan="5" class="text-muted">'
            + $.escapeHtml(syncText.noNodes) + '</td></tr>');
        $('#syncpath-syncnow-refused').prop('hidden', !plan.refused.length)
            .find('ul').html($.map(plan.refused, function(node) {
                return '<li>' + $.escapeHtml(node.name) + ': '
                    + $.escapeHtml(node.reason) + '</li>';
            }).join(''));
        $('#syncpath-syncnow-replicate').prop('hidden', !plan.replicate);
        fitSyncNow();
    }

    // After a refusal of the server: the dialog loads again, with no node
    // selected. The reason stays in it.
    function showNewPlan(id) {
        if (syncStale && id === syncItem && shown.plan) {
            syncStale = false;
            drawSyncNow(id, shown.plan, 0);
        }
    }

    function openSyncNow(nodeID) {
        var card = document.querySelector('#syncpath-overview-card');
        if (!card || !shown || !shown.plan) {
            return;
        }
        syncTurn++;
        syncSending = false;
        syncStale = false;
        syncError.text('');
        drawSyncNow(
            parseInt(card.getAttribute('data-item-id'), 10),
            shown.plan,
            nodeID
        );
        syncModal.modal('show');
    }

    // Delegated: both buttons are in the pane. The server draws them only for
    // a user who can start a Sync now, and so the dialog.
    $(ROOT).on('click', '#syncpath-overview-syncnow', function(e) {
        e.preventDefault();
        openSyncNow(0);
    });
    $(ROOT).on('click', '.syncpath-syncnow-again', function(e) {
        e.preventDefault();
        openSyncNow(parseInt($(this).attr('data-node'), 10));
    });
    syncBody.on('change', 'input', fitSyncNow);
    syncAll.on('change', function() {
        syncBody.find('input').prop('checked', this.checked);
        fitSyncNow();
    });
    // fitSyncNow() turns Start off with no node selected and while a request
    // runs, so a click always has something to send.
    syncStart.on('click', function(e) {
        e.preventDefault();
        var turn = syncTurn,
            nodes = {};
        $.each(chosenNodes(), function(i, node) {
            nodes[node.id] = node.source;
        });
        syncError.text('');
        syncSending = true;
        fitSyncNow();
        $.apiCall(
            'post',
            '../management/index.php?node=syncpath&sub=syncnow',
            {item: syncItem, path: syncPlan.path, nodes: nodes},
            function(err, data) {
                var current = turn === syncTurn,
                    changed = !!err && (err.status === 409 || err.status === 404);
                if (current) {
                    syncSending = false;
                }
                if (current && err) {
                    // The dialog stays open with the reason.
                    syncError.text((data && $.apiErrorText(data)) || '');
                    if (changed) {
                        // The plan is old, so nothing of it can be sent again.
                        syncStale = true;
                        syncPlan = null;
                        syncBody.empty();
                    }
                    fitSyncNow();
                }
                if (changed) {
                    // Its answer can have the old plan.
                    dropPaneRequest();
                    overview.reload();
                } else {
                    if (!err) {
                        if (current) {
                            $.hideModal(syncModal);
                        }
                        // Not only from the reload, which can fail.
                        syncNowRuns = true;
                    }
                    // After an error too: the server can have taken the
                    // request before its answer was lost.
                    reloadSyncOverview();
                }
            }
        );
    });

    var operations = $('#syncpath-operations-pane');
    if (!operations.length) {
        return;
    }

    // ---------------------------------------------------------------
    // BACKGROUND OPERATIONS TAB (#4293). The table starts when the tab opens
    // for the first time, because its list is not cheap to read. All text comes
    // from PHP in a data attribute.
    var i18n = operations.data('i18n'),
        feedback = operations.find('[role="status"]'),
        operationsTable = $('#syncpath-operations-table'),
        operationsGrid = null,
        summary = $('#syncpath-operations-summary'),
        summaries = {},
        visibleOperations = Object.keys(i18n.operations),
        // Does a read of the list run?
        reading = false,
        operationType = $('#syncpath-operations-type'),
        statusFilter = $('#syncpath-operations-status');

    // The texts of Source and Destination. One function, because a disabled
    // row says so in its source, or in its destination when it has no source.
    function operationPlaces(row) {
        var source = [row.source, row.sourceGroup].filter(Boolean),
            destination = [row.destination].filter(Boolean);
        if (row.group && row.group !== row.destination) {
            destination.push(row.group);
        }
        if (row.configuredSource) {
            source.push(fill(i18n.configuredSource, row.configuredSource));
        }
        if (row.configuredPool) {
            destination.push(fill(i18n.configuredPool, row.configuredPool));
        }
        if (row.enabled === false) {
            (source.length ? source : destination).push(i18n.disabled);
        }
        if (row.unreachableSince) {
            source.push(fill(i18n.unreachable, row.unreachableSince));
        }
        return {source: source.join(' · '), destination: destination.join(' · ')};
    }

    // A column. text(row) is what the cell says, and sort(row) the sort value
    // when that is not the text. The filter value is escaped too: DataTables
    // decodes a value with a "&" as HTML before it searches.
    function operationColumn(field, text, type, sort) {
        return {
            data: field,
            type: type || 'string',
            render: function(value, kind, row) {
                if (kind === 'sort' || kind === 'type') {
                    return (sort || text)(row);
                }
                return $.escapeHtml(text(row)) || (kind === 'display' ? '—' : '');
            }
        };
    }

    // An empty generation sorts before 0.
    function operationGeneration(field) {
        return operationColumn(field, function(row) {
            return row[field];
        }, 'num', function(row) {
            return row[field] === null ? -1 : row[field];
        });
    }

    function operationYesNo(field) {
        return operationColumn(field, function(row) {
            return row[field] === null ? '' : (row[field] ? i18n.yes : i18n.no);
        });
    }

    // A date sorts by the stored value. An empty one is '', before each date.
    function operationDate(field) {
        return operationColumn(field, function(row) {
            return row[field + '__display'];
        }, 'string', function(row) {
            return row[field] || '';
        });
    }

    // What the table says when it has no row: a key of the text.
    function operationsSay(settings, key) {
        settings.oLanguage.sEmptyTable = $.escapeHtml(i18n[key]);
    }

    function renderSummary() {
        var selected = operationType.val(),
            body = summary.find('tbody').empty();
        Object.keys(summaries).forEach(function(operation) {
            if (!i18n.operations[operation] || (selected && operation !== selected)) {
                return;
            }
            var record = summaries[operation],
                row = $('<tr>').appendTo(body),
                heading = $('<th>', {scope: 'row'}).text(i18n.operations[operation].label).appendTo(row);
            $('<div>', {'class': 'small fw-normal text-body-secondary'})
                .text(i18n.countUnits[operation]).appendTo(heading);
            ['queued', 'running', 'completed', 'failed'].forEach(function(key) {
                var count = record.counts[key];
                $('<td>').text(Number.isInteger(count) ? count : i18n.notAvailable).appendTo(row);
            });
            $('<td>').text(record.nextPlannedCheck || i18n.notAvailable).appendTo(row);
        });
        summary.prop('hidden', !body.children().length);
    }

    function setSummaries(records) {
        summaries = records;
        visibleOperations = Object.keys(records).filter(function(operation) {
            return i18n.operations[operation];
        });
        var selected = operationType.val();
        operationType.find('option').slice(1).remove();
        visibleOperations.forEach(function(operation) {
            operationType.append(new Option(i18n.operations[operation].label, operation));
        });
        operationType.val(visibleOperations.indexOf(selected) === -1 ? '' : selected);
        updateStatusOptions();
        renderSummary();
    }

    function startOperations() {
        // Scoped to this table by node identity: ext.search is global. It reads
        // the data of the row, because infinite scroll draws only some rows.
        $.fn.dataTable.ext.search.push(function(settings, data, dataIndex, row) {
            var operation = operationType.val(),
                status = statusFilter.val();
            if (settings.nTable !== operationsTable[0]) {
                return true;
            }
            return (!operation || row.operation === operation)
                && (!status || row.operation + ':' + row.status === status);
        });
        // Bound first: an answer can come while DataTables starts.
        operationsTable.on('preXhr.dt', function(e, settings) {
            var api = new $.fn.dataTable.Api(settings);
            reading = true;
            if (!api.data().any()) {
                operationsSay(settings, 'loading');
                feedback.text('');
                api.draw(false);
            }
        }).on('xhr.dt', function(e, settings, answer, jqXHR) {
            // A newer read stopped this one.
            if (jqXHR.statusText === 'abort') {
                return true;
            }
            reading = false;
            if (!answer || !Array.isArray(answer.rows) || !answer.summary) {
                operationsSay(settings, 'loadFail');
                feedback.text('');
                setSummaries({});
                new $.fn.dataTable.Api(settings).clear().draw();
                if (answer) {
                    answer.rows = [];
                }
                // DataTables then skips its error report. The list reads again
                // each minute, and a toast for each failure is too much.
                return true;
            }
            // The page has no text for an operation that it did not get.
            setSummaries(answer.summary);
            answer.rows = answer.rows.filter(function(row) {
                return visibleOperations.indexOf(row.operation) !== -1;
            });
            operationsSay(settings, 'empty');
            feedback.text(answer.truncated ? i18n.truncated : '');
        });
        operationsGrid = operationsTable.registerTable(null, {
            order: [],
            select: false,
            serverSide: false,
            language: {
                loadingRecords: $.escapeHtml(i18n.loading),
                zeroRecords: $.escapeHtml(i18n.noMatches)
            },
            ajax: {
                url: '../management/index.php?node=syncpath&sub=getOverviewBackgroundOperations',
                type: 'get',
                timeout: 15000,
                dataSrc: 'rows'
            },
            columns: [
                operationColumn('operation', function(row) {
                    return i18n.operations[row.operation].label;
                }),
                operationColumn('source', function(row) {
                    return operationPlaces(row).source;
                }),
                operationColumn('destination', function(row) {
                    return operationPlaces(row).destination;
                }),
                operationColumn('image', function(row) {
                    return [row.image, row.targetImage].filter(Boolean).join(' → ');
                }),
                operationGeneration('sourceGeneration'),
                operationGeneration('targetGeneration'),
                operationColumn('status', function(row) {
                    return i18n.operations[row.operation].states[row.status];
                }),
                operationYesNo('requested'),
                operationYesNo('automatic'),
                operationDate('lastAttempt'),
                operationDate('lastSuccess'),
                operationColumn('message', function(row) {
                    return [
                        row.recordedAt && fill(i18n.recordedAt, row.recordedAt),
                        row.sourceError,
                        row.message
                    ].filter(Boolean).join(' ');
                })
            ]
        });
    }

    function updateStatusOptions() {
        var selected = operationType.val(),
            previous = statusFilter.val();
        statusFilter.find('option').slice(1).remove();
        visibleOperations.forEach(function(operation) {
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
        if (reading || !document.contains(operations[0]) || !operations.hasClass('active')) {
            return;
        }
        // Not only from preXhr: the saved layout loads before the first read.
        reading = true;
        if (operationsGrid) {
            operationsGrid.ajax.reload(null, false);
        } else {
            startOperations();
        }
    }

    function filterOperations() {
        if (operationsGrid) {
            operationsGrid.draw();
        }
    }

    updateStatusOptions();
    statusFilter.on('change', filterOperations);
    operationType.on('change', function() {
        updateStatusOptions();
        renderSummary();
        filterOperations();
    });
    $('#syncpath-operations-tab').on('shown.bs.tab', loadOperations);
    setInterval(loadOperations, 60000);
})(jQuery);
