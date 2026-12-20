/**
 * Storage Sync -> Overview.
 *
 * The left list comes from ?node=syncpath&sub=getOverviewSyncItems. A click
 * loads that item's summary (?node=syncpath&sub=overviewPane&item=N&kind=K)
 * into the right pane, and the pane fills itself from
 * ?node=syncpath&sub=getOverview&item=N&kind=K. The group and node filters are
 * shared (fog.overview.js); they go with every request as group= and
 * storagenode=. All text comes from PHP (data-i18n), so it is translated there.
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

    function renderNodes(d, i18n) {
        var rows = '';
        $.each(d.rows || [], function(i, r) {
            var id = parseInt(r.id, 10) || 0;
            rows += '<tr><td><a href="?node=storagenode&sub=edit&id=' + id + '">'
                + $.escapeHtml(r.name) + '</a></td><td>'
                + $.escapeHtml(r.group) + '</td><td>'
                + $.escapeHtml(r.master ? i18n.master : i18n.member) + '</td><td>'
                + stateCell(r, i18n) + '</td><td>'
                + $.escapeHtml(r.lastCheck) + '</td><td>'
                + $.escapeHtml(r.message) + '</td></tr>';
        });
        if (rows === '') {
            rows = '<tr><td colspan="6" class="text-muted">'
                + $.escapeHtml(i18n.noRows || '') + '</td></tr>';
        }
        $('#syncpath-overview-nodes tbody').html(rows);
    }

    function renderSyncOverview(d) {
        var i18n = $('#syncpath-overview-card').data('i18n') || {};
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
        renderNodes(d, i18n);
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

    var remote = $('#syncpath-remote-pane');
    if (!remote.length) {
        return;
    }

    var remoteRows = [],
        remoteLoaded = false,
        remotePending = false,
        remoteI18n = remote.data('i18n'),
        remoteFeedback = remote.find('[role="status"]'),
        remoteBody = remote.find('tbody'),
        remoteSearch = $('#syncpath-remote-search'),
        remoteStatus = $('#syncpath-remote-status');

    function renderRemote() {
        if (!remoteLoaded) {
            return;
        }
        var term = remoteSearch.val().trim().toLocaleLowerCase(),
            status = remoteStatus.val(),
            fragment = document.createDocumentFragment();
        remoteRows.forEach(function(row) {
            var matches = [row.source, row.group, row.image].some(function(value) {
                return value.toLocaleLowerCase().indexOf(term) !== -1;
            });
            if (!matches || (status && row.status !== status)) {
                return;
            }
            var tr = document.createElement('tr'),
                source = [row.source],
                // Raw stored text, set through textContent below, never as HTML.
                details = [row.sourceError, row.message].filter(Boolean).join(' ');
            if (!row.enabled) {
                source.push(remoteI18n.disabled);
            }
            if (row.unreachableSince) {
                source.push(remoteI18n.unreachable.replace('%s', function() {
                    return row.unreachableSince;
                }));
            }
            var values = [
                source.join(' · '), row.group, row.image,
                row.sourceGeneration, row.targetGeneration, remoteI18n.states[row.status],
                row.requested, row.automatic, row.lastAttempt, row.lastSuccess, details
            ];
            values.forEach(function(value) {
                if (typeof value === 'boolean') {
                    value = value ? remoteI18n.yes : remoteI18n.no;
                }
                tr.insertCell().textContent = value == null || value === '' ? '—' : value;
            });
            fragment.appendChild(tr);
        });
        remoteFeedback.text(!remoteRows.length ? remoteI18n.empty
            : (fragment.childNodes.length ? '' : remoteI18n.noMatches));
        remoteBody.empty().append(fragment);
    }

    function loadRemote() {
        if (remotePending || !document.contains(remote[0]) || !remote.hasClass('active')) {
            return;
        }
        remotePending = true;
        if (!remoteLoaded) {
            remoteFeedback.text(remoteI18n.loading);
        }
        $.ajax({
            url: '../management/index.php?node=syncpath&sub=getOverviewRemoteImages',
            dataType: 'json',
            timeout: 15000
        }).done(function(data) {
            remoteRows = data.rows || [];
            remoteLoaded = true;
            renderRemote();
        }).fail(function() {
            remoteRows = [];
            remoteLoaded = false;
            remoteBody.empty();
            remoteFeedback.text(remoteI18n.loadFail);
        }).always(function() {
            remotePending = false;
        });
    }

    remoteSearch.on('input', renderRemote);
    remoteStatus.on('change', renderRemote);
    $('#syncpath-remote-tab').on('shown.bs.tab', loadRemote);
    setInterval(loadRemote, 60000);
})(jQuery);
