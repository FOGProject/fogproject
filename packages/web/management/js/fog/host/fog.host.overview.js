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

    function renderOffline(data, t) {
        var body = $('#host-overview-offline tbody'),
            more = $('#host-overview-offline-more'),
            rows = data.offlineHosts || [];
        if (!data.pingActive) {
            body.html('');
            more.text('');
            return;
        }
        if (!rows.length) {
            body.html(
                '<tr><td colspan="3" class="text-muted">'
                + $.escapeHtml(t.noOffline || '') + '</td></tr>'
            );
        } else {
            body.html($.map(rows, function(r) {
                return '<tr>'
                    + '<td><a href="?node=host&sub=edit&id=' + parseInt(r.id, 10) + '">'
                    + $.escapeHtml(r.name) + '</a></td>'
                    + '<td>' + $.escapeHtml(r.ip) + '</td>'
                    + '<td>' + $.escapeHtml(r.lastseen || t.never || '') + '</td>'
                    + '</tr>';
            }).join(''));
        }
        more.text(
            data.offlineMore > 0
                ? String(t.more || '').replace('%d', parseInt(data.offlineMore, 10))
                : ''
        );
    }

    function render(data) {
        var t = i18n();
        data = data || {};
        setTile('hosts', data.hosts || 0);
        listTile('online', data.pingActive ? data.online : '—', 'getOverviewPingHosts&state=online');
        listTile('offline', data.pingActive ? data.offline : '—', 'getOverviewPingHosts&state=offline');
        setTile('disk', data.diskIssues || 0);
        setTile('pending', data.pending || 0);
        setTile('tasks', data.tasks || 0);
        listTile('agents', (data.agents && data.agents.total) || 0, 'getOverviewAgentHosts');
        $('#host-overview-ping-off').toggleClass('d-none', !!data.pingActive);
        renderOffline(data, t);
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
            table = $('#host-overview-agent-hosts').registerTable(null, {
                data: [],
                // Classic paging: Scroller sizes from a visible container,
                // and this card fills in after the page draws.
                scroller: false,
                select: false,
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
                            // Sort by padded parts: a string sort puts
                            // 0.4.10 below 0.4.9.
                            if (type === 'sort') {
                                // Only the numeric head of a part is padded,
                                // so '9-rc1' stays below '10'.
                                return String(data).split('.').map(function(n) {
                                    return n.replace(/^\d+/, function(d) {
                                        return ('00000' + d).slice(-5);
                                    });
                                }).join('.');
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
        fetchAgentHosts(table);
        return table;
    }

    // Fills the agent table. The card's Refresh calls it again.
    function fetchAgentHosts(table, done) {
        $.ajax({
            url: '../management/index.php?node=host&sub=getOverviewAgentHosts',
            dataType: 'json',
            complete: done,
            success: function(res) {
                // The user may have left the page while this was in flight.
                if (!document.querySelector('#host-overview-agent-hosts')) {
                    return;
                }
                // registerTable() builds after the saved state loads, so the
                // rows go in through ready().
                table.ready(function() {
                    table.clear().rows.add((res && res.data) || []).draw(false);
                });
            }
        });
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

    load();
    var agentTable = agentHostsTable();
    refreshButton('#host-overview-offline-refresh', [load]);
    // The headline above the table comes from getOverview, so the agent
    // card's Refresh runs both requests.
    refreshButton('#host-overview-agents-refresh', [
        load,
        function(done) {
            fetchAgentHosts(agentTable, done);
        }
    ]);
    // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
    setInterval(load, POLL_MS);
})(jQuery);
