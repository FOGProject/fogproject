/**
 * Hosts -> Overview (#2375).
 *
 * Fills the placeholders HostManagement::overview() renders from
 * ?node=host&sub=getOverview, and refreshes them while the page is open.
 * All text comes from PHP (data-i18n), so it is translated there.
 */
(function($) {
    var ROOT = '#host-overview',
        POLL_MS = 30000;

    function i18n() {
        return $(ROOT).data('i18n') || {};
    }

    // A tile's number, wrapped in the link the server wrote for it, if any.
    // A count is grouped as renderStatTiles() writes it (12,345), so the
    // first refresh does not change how the number looks.
    function setTile(key, value) {
        var el = $('#host-overview-tile-' + key),
            href = $('#host-overview-links').data(key),
            text = $.escapeHtml(
                typeof value === 'number' ? value.toLocaleString('en-US') : String(value)
            );
        el.html(href && value > 0 ? '<a href="' + $.escapeHtml(href) + '">' + text + '</a>' : text);
    }

    // A tile whose count opens the list of hosts it counts. Not setTile():
    // that rewrites the cell with .html() on every poll and would destroy
    // the button. The text is grouped as setTile() writes it; a dash stays
    // plain text.
    function listTile(key, value, url) {
        $.overviewListCount('#host-overview-tile-' + key, typeof value === 'number' ? value : 0, {
            url: '../management/index.php?node=host&sub=' + url,
            href: function(row) {
                return '?node=host&sub=edit&id=' + encodeURIComponent(row.id);
            },
            text: typeof value === 'number' ? value.toLocaleString('en-US') : String(value)
        });
    }

    function offlineHostsTable() {
        var t = i18n();
        return $.fogOverview.registerGrid('#host-overview-offline', 'host', 'getOverviewOfflineGrid', null, {
            order: [[2, 'desc'], [0, 'asc']],
            columns: [
                {data: 'name', render: function(data, type, row) {
                    return type === 'display'
                        ? '<a href="?node=host&sub=edit&id=' + parseInt(row.id, 10) + '">'
                            + $.escapeHtml(data) + '</a>'
                        : data;
                }},
                $.escapedColumn('ip'),
                {data: 'lastseen', render: function(data, type) {
                    return type === 'display' ? $.escapeHtml(data || t.never || '') : data;
                }}
            ],
            language: {emptyTable: t.noOffline || ''}
        });
    }

    function render(data) {
        var t = i18n(),
            offline = $('#host-overview-offline').closest('.card-body'),
            wasHidden = offline.hasClass('d-none');
        data = data || {};
        setTile('hosts', data.hosts || 0);
        listTile('online', data.pingActive ? data.online : '—', 'getOverviewPingHosts&state=online');
        listTile('offline', data.pingActive ? data.offline : '—', 'getOverviewPingHosts&state=offline');
        setTile('disk', data.diskIssues || 0);
        setTile('pending', data.pending || 0);
        setTile('tasks', data.tasks || 0);
        listTile('agents', (data.agents && data.agents.total) || 0, 'getOverviewAgentHosts');
        $('#host-overview-ping-off').toggleClass('d-none', !!data.pingActive);
        offline.toggleClass('d-none', !data.pingActive);
        // A list that was built or drawn while hidden has no widths yet.
        if (wasHidden && data.pingActive) {
            fogAdjustAllTables();
        }
        $.fogAgentHeadline(
            $('#host-overview-agent-headline'),
            data.agents || {},
            {onTarget: t.onTarget || ''}
        );
    }

    // One row per enrolled host (#2385). Filled when the page opens and on
    // the card's Refresh: the list is the whole fleet, too much to fetch on
    // every poll. The
    // name opens the host; the version opens the host list filtered to it
    // (fog.host.list.js reads ?agentVersion=); refused and cannot open the
    // hosts in that state, as the old summary did.
    function agentHostsTable() {
        var t = i18n(),
            table = $.fogOverview.registerGrid('#host-overview-agent-hosts', 'host', 'getOverviewAgentGrid', null, {
                order: [[0, 'asc']],
                columns: [
                    {data: 'name'},
                    {data: 'version'},
                    {data: 'state'}
                ],
                columnDefs: [
                    {
                        targets: 0,
                        render: function(data, type, row) {
                            if (type !== 'display') {
                                return data;
                            }
                            return '<a href="?node=host&sub=edit&id='
                                + parseInt(row.id, 10) + '">'
                                + $.escapeHtml(data) + '</a>';
                        }
                    },
                    {
                        targets: 1,
                        render: function(data, type) {
                            if (data === '') {
                                return type === 'display'
                                    ? '<span class="text-muted">'
                                        + $.escapeHtml(t.unknown || '') + '</span>'
                                    : '';
                            }
                            if (type !== 'display') {
                                return data;
                            }
                            return $.fogAgentVersionLink(data, $.escapeHtml(data));
                        }
                    },
                    {
                        targets: 2,
                        render: function(data, type) {
                            if (type !== 'display' || !data) {
                                return data;
                            }
                            var text = $.escapeHtml(data);
                            return $.fogAgentStateClass[data]
                                ? $.fogAgentStateLink(data, text) : text;
                        }
                    }
                ],
                rowId: 'id',
                language: {emptyTable: t.noAgents || ''}
            });
        return table;
    }

    function load(done) {
        // doPageLoad() clears intervals, but a request in flight can land
        // after the page is gone, so end quietly when the page is not here.
        if (!document.querySelector(ROOT)) {
            return;
        }
        Pace.ignore(function() {
            $.ajax({
                url: '../management/index.php?node=host&sub=getOverview',
                dataType: 'json',
                data: {overviewGrid: 1},
                complete: done,
                success: render
            });
        });
    }

    // A card's Refresh button (HostManagement::overview()). The button is
    // disabled and its icon spins until every request it started is done,
    // so a click that returns the same data still shows that it ran.
    function refreshButton(sel, fetches) {
        $(sel).on('click', function() {
            var btn = $(this),
                left = fetches.length,
                done = function() {
                    if (--left === 0) {
                        btn.prop('disabled', false).find('i').removeClass('fa-spin');
                    }
                };
            btn.prop('disabled', true).find('i').addClass('fa-spin');
            $.each(fetches, function(i, fetch) {
                fetch(done);
            });
        });
    }

    var offlineTable = offlineHostsTable(),
        agentTable = agentHostsTable();
    load();
    refreshButton('#host-overview-offline-refresh', [
        load, function(done) { $.fogOverview.reloadGrid(offlineTable, done); }
    ]);
    refreshButton('#host-overview-agents-refresh', [
        load, function(done) { $.fogOverview.reloadGrid(agentTable, done); }
    ]);
    // doPageLoad() clears intervals.
    setInterval(function() {
        load();
        $.fogOverview.reloadGrid(offlineTable);
    }, POLL_MS);
})(jQuery);
