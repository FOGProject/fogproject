/**
 * Groups -> Overview (#2379).
 *
 * The left list comes from ?node=group&sub=getOverviewGroups. A click loads
 * that group's summary (?node=group&sub=overviewPane&id=N) into the right
 * pane, and the pane fills itself from ?node=group&sub=getOverview&id=N.
 * The pane code moved here from fog.group.edit.js with the Overview tab.
 * All text comes from PHP (data-i18n), so it is translated there.
 */
(function($) {
    var ROOT = '#groups-overview',
        PANE_POLL_MS = 10000,
        SEARCH_DEBOUNCE_MS = 250;

    var selectedId = parseInt($(ROOT).data('selected'), 10) || 0,
        pageI18n = $(ROOT).data('i18n') || {},
        searchTimer = null,
        // A response for a group the user has since left is dropped.
        paneSeq = 0;

    // ---------------------------------------------------------------
    // GROUP LIST

    function renderList(data) {
        var list = $('#groups-overview-list'),
            groups = (data && data.groups) || [];
        if (!groups.length) {
            list.html('<p class="text-muted small mb-0">'
                + $.escapeHtml(pageI18n.noGroups || '') + '</p>');
        } else {
            list.html($.map(groups, function(g) {
                var id = parseInt(g.id, 10);
                return '<a href="?node=group&sub=overview&id=' + id + '" '
                    + 'class="list-group-item list-group-item-action d-flex '
                    + 'justify-content-between align-items-center'
                    + (id === selectedId ? ' active' : '') + '" '
                    + 'data-id="' + id + '">'
                    + '<span class="text-truncate">' + $.escapeHtml(g.name) + '</span>'
                    + '<span class="badge text-bg-secondary rounded-pill">'
                    + (parseInt(g.members, 10) || 0) + '</span></a>';
            }).join(''));
        }
        $('#groups-overview-more').text(
            data && data.more
                ? String(pageI18n.more || '').replace('%d', groups.length)
                : ''
        );
    }

    function loadList() {
        $.ajax({
            url: '../management/index.php?node=group&sub=getOverviewGroups',
            data: {search: $('#groups-overview-search').val() || ''},
            dataType: 'json',
            success: renderList
        });
    }

    $('#groups-overview-search').on('input', function() {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(loadList, SEARCH_DEBOUNCE_MS);
    });

    // A plain click selects in place. A modified click (new tab) follows the
    // link, which opens the page with that group selected.
    $('#groups-overview-list').on('click', 'a[data-id]', function(e) {
        if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) {
            return;
        }
        e.preventDefault();
        selectGroup(parseInt($(this).data('id'), 10));
    });

    function selectGroup(id) {
        if (!id) {
            return;
        }
        selectedId = id;
        $('#groups-overview-list a[data-id]').each(function() {
            $(this).toggleClass('active', parseInt($(this).data('id'), 10) === id);
        });
        // The URL names the group, so a reload or a shared link opens it.
        if (window.history && window.history.replaceState) {
            window.history.replaceState(
                null,
                '',
                '?node=group&sub=overview&id=' + id
            );
        }
        loadPane(id);
    }

    // ---------------------------------------------------------------
    // SUMMARY PANE

    var overviewTable = null,
        overviewPowerBtn = null;

    // The old pane's DataTable is destroyed before its markup goes, so a
    // group switch does not leave an instance and its listeners behind.
    function dropPaneTable() {
        if (overviewTable) {
            overviewTable.destroy();
            overviewTable = null;
        }
    }

    function loadPane(id) {
        var seq = ++paneSeq,
            pane = $('#groups-overview-pane');
        $.ajax({
            url: '../management/index.php?node=group&sub=overviewPane&id=' + id,
            dataType: 'html',
            success: function(html) {
                if (seq !== paneSeq) {
                    return;
                }
                dropPaneTable();
                pane.html(html);
                loadGroupOverview();
            },
            error: function() {
                if (seq !== paneSeq) {
                    return;
                }
                dropPaneTable();
                pane.html('<p class="text-danger">'
                    + $.escapeHtml(pageI18n.loadFail || '') + '</p>');
            }
        });
    }

    // The striped progress bar of the Active Tasks list, copied from
    // fog.task.list.js on purpose: a group-side copy avoids a dependency
    // between two page scripts. The value is already an integer.
    function overviewProgressBar(pct) {
        var value = parseInt(pct, 10) || 0;
        return '<div class="progress progress-md active">'
            + '<div class="progress-bar progress-bar-success progress-bar-striped" role="progressbar" aria-valuenow="'
            + value
            + '" aria-valuemin="0" aria-valuemax="100" style="width:'
            + value
            + '%">'
            + value
            + '%'
            + '</div>'
            + '</div>';
    }

    // Sets a tile's number and its warning color. The tile is a card that
    // renderStatTiles() draws, so the color is the card's own class.
    function overviewTile(id, text, warn) {
        var tile = $('#' + id);
        tile.text(text);
        tile.closest('.card')
            .toggleClass('card-danger', !!warn)
            .toggleClass('card-primary', !warn);
    }

    // The hosts table. Client-side: the rows come with the JSON. Built once
    // per pane; refreshes replace the rows and keep the sort, search and page.
    function overviewHostsTable(i18n) {
        if (overviewTable) {
            return overviewTable;
        }
        var pingBadge = {
            online: 'text-bg-success',
            offline: 'text-bg-danger',
            unknown: 'text-bg-secondary'
        };
        overviewTable = $('#group-overview-hosts').registerTable(null, {
            data: [],
            // Classic paging: the pane is filled after the page loads, and
            // a short member list does not need Scroller.
            scroller: false,
            // The grid is not a selection list.
            select: false,
            columns: [
                {data: 'name'},
                {data: 'mac'},
                {data: 'ip'},
                {data: 'ping'},
                {data: 'image'},
                {data: 'task'},
                {data: 'deployed'},
                {data: 'disk'}
            ],
            columnDefs: [
                {
                    targets: 0,
                    render: function(data, type, row) {
                        if (type !== 'display') {
                            return data;
                        }
                        return '<a href="../management/index.php?node=host'
                            + '&sub=edit&id=' + parseInt(row.id, 10) + '">'
                            + $.escapeHtml(data) + '</a>';
                    }
                },
                {
                    targets: 3,
                    render: function(data, type) {
                        // Ping off: nothing to show, so a dash.
                        if (data === 'off') {
                            return type === 'display'
                                ? '<span class="text-muted">&mdash;</span>' : '';
                        }
                        var label = String(i18n[data] || data);
                        if (type !== 'display') {
                            return label;
                        }
                        return '<span class="badge ' + pingBadge[data] + '">'
                            + $.escapeHtml(label) + '</span>';
                    }
                },
                {
                    targets: 5,
                    render: function(data, type) {
                        if (!data) {
                            return type === 'display'
                                ? '<span class="text-muted">&mdash;</span>' : '';
                        }
                        var text = data.type + ' ('
                            + String(i18n[data.state] || data.state) + ')';
                        if (type !== 'display') {
                            return text;
                        }
                        var html = $.escapeHtml(text);
                        // Only a running imaging task has a percent.
                        if (data.progress !== null && data.progress !== undefined) {
                            html += overviewProgressBar(data.progress);
                        }
                        return html;
                    }
                },
                {
                    targets: 6,
                    render: function(data, type) {
                        if (data) {
                            return $.escapeHtml(data);
                        }
                        return type === 'display'
                            ? '<span class="text-muted">&mdash;</span>' : '';
                    }
                },
                {
                    // Disk health (#2354): the worst result of the host's
                    // latest report, linked to its Disk Health tab. No
                    // report yet is an empty cell.
                    targets: 7,
                    render: function(data, type, row) {
                        var badge = {
                                failing: ['text-bg-danger', i18n.diskFailing],
                                hot: ['text-bg-warning', i18n.diskHot],
                                passed: ['text-bg-success', i18n.diskPassed],
                                unknown: ['text-bg-secondary', i18n.diskUnknown]
                            }[data];
                        if (!badge) {
                            return '';
                        }
                        if (type !== 'display') {
                            return String(badge[1] || '');
                        }
                        return '<a href="../management/index.php?node=host'
                            + '&sub=edit&id=' + parseInt(row.id, 10)
                            + '#host-diskhealth"><span class="badge '
                            + badge[0] + '">'
                            + $.escapeHtml(String(badge[1] || ''))
                            + '</span></a>';
                    }
                }
            ],
            rowId: 'id',
            language: {emptyTable: i18n.noHosts || ''}
        });
        return overviewTable;
    }

    function renderGroupOverview(d) {
        // The text comes from PHP (data-i18n), so it is translated there.
        var i18n = $('#group-overview-card').data('i18n') || {},
            fmt = function(key, n) {
                return String(i18n[key] || '').replace('%d', n);
            },
            gap = $('#group-overview-gap'),
            none = '<span class="text-muted">' + $.escapeHtml(i18n.none || '')
                + '</span>';
        // 1. Tiles. With no expected count, show the member count alone.
        var members = String(d.members);
        if (d.expected > 0) {
            members += ' / ' + d.expected;
        }
        overviewTile('group-overview-tile-members', members, d.missing > 0);
        overviewTile(
            'group-overview-tile-online',
            d.pingActive ? d.online : '—',
            false
        );
        overviewTile(
            'group-overview-tile-offline',
            d.pingActive ? d.offline : '—',
            d.pingActive && d.offline > 0
        );
        overviewTile('group-overview-tile-tasks', d.queued + d.running, false);
        // Members whose current disk health is failing or hot (#2354).
        overviewTile(
            'group-overview-tile-disk',
            d.diskIssues || 0,
            d.diskIssues > 0
        );
        $('#group-overview-ping-off').toggleClass('d-none', !!d.pingActive);

        // Site badge (#2400). One element, reset on every poll, so a
        // refresh never stacks a second badge. The server sends siteCount
        // to a user with no site boundary and outsideSites to a limited
        // one, never both.
        var sites = $('#group-overview-sites')
            .removeClass('text-bg-info text-bg-warning d-none').text('');
        if (d.outsideSites === true) {
            sites.addClass('text-bg-warning')
                .text(String(i18n.outsideSites || ''));
        } else if (parseInt(d.siteCount, 10) > 1) {
            sites.addClass('text-bg-info')
                .text(fmt('sites', parseInt(d.siteCount, 10)));
        } else {
            sites.addClass('d-none');
        }

        // 2. Details. One image, or a warning when the hosts differ.
        var image = $('#group-overview-image');
        if (d.mixedImages) {
            image.html('<span class="text-warning">'
                + $.escapeHtml(fmt('mixed', d.images.length)) + '</span>');
        } else if (d.images.length > 0) {
            image.text(d.images[0].name);
        } else {
            image.html(none);
        }
        if (d.expected > 0) {
            $('#group-overview-expected').text(d.expected);
        } else {
            $('#group-overview-expected').text(i18n.notSet || '');
        }
        // text-bg-* pins the text color too, which the theme needs.
        gap.removeClass('text-bg-warning').text('');
        if (d.missing > 0) {
            gap.addClass('text-bg-warning').text(fmt('missing', d.missing));
        } else if (d.over > 0) {
            gap.addClass('text-bg-warning').text(fmt('over', d.over));
        }
        var profiles = '';
        $.each(d.profiles, function(i, p) {
            profiles += '<div><a href="../management/index.php?node=regprofile'
                + '&sub=edit&id=' + parseInt(p.id, 10) + '">'
                + $.escapeHtml(p.name) + '</a> <small class="text-muted">'
                + $.escapeHtml(p.mask) + '</small></div>';
        });
        $('#group-overview-profiles').html(profiles || none);

        // 4. Hosts. clear().rows.add().draw(false) keeps the user's sort,
        // search and page. registerTable() loads the saved table state from
        // the server, so DataTables builds the table after registerTable()
        // returns. A draw before that throws (there is no tbody yet), so the
        // rows go in through ready(), which waits for the build.
        var hostsTable = overviewHostsTable(i18n);
        hostsTable.ready(function() {
            hostsTable.clear().rows.add(d.hosts).draw(false);
        });

        // 5. Recent tasks.
        var recent = '';
        $.each(d.recent, function(i, r) {
            recent += '<tr><td>' + $.escapeHtml(r.time) + '</td><td>'
                + $.escapeHtml(r.host) + '</td><td>' + $.escapeHtml(r.type)
                + '</td><td>' + $.escapeHtml(r.image) + '</td><td>'
                + $.escapeHtml(String(i18n[r.state] || r.state))
                + '</td></tr>';
        });
        if (recent === '') {
            recent = '<tr><td colspan="5" class="text-muted">'
                + $.escapeHtml(i18n.noDeploys || '') + '</td></tr>';
        }
        $('#group-overview-recent tbody').html(recent);

        // 6. Agent versions of the members.
        $.fogRenderAgentVersions(
            $('#group-overview-agents'),
            $('#group-overview-agent-headline'),
            d.agents || {},
            {
                onTarget: i18n.onTarget || '',
                noAgents: i18n.noAgents || '',
                unknown: i18n.unknownVersion || ''
            }
        );
    }

    // Restart all and Shutdown all. They post to the Power Management tab's
    // own immediate action (pmaddod=1), after a confirmation with the count.
    // Delegated: the pane's buttons are replaced on every group change.
    $(ROOT).on('click', '#group-overview-card .group-overview-power', function(e) {
        e.preventDefault();
        var i18n = $('#group-overview-card').data('i18n') || {},
            key = $(this).data('action') === 'shutdown'
                ? 'shutdownConfirm' : 'restartConfirm';
        overviewPowerBtn = $(this);
        // The action reaches every member, so the count is the server's
        // full member count, not the scoped count of the tiles.
        $('#group-overview-power-text').text(
            String(i18n[key] || '').replace(
                '%d',
                parseInt($('#group-overview-card').data('action-count'), 10) || 0
            )
        );
        // The modal type colors its footer buttons (fog-default-ui.scss):
        // danger for Shutdown, warning for Restart.
        $('#group-overview-power-modal')
            .removeClass('modal-danger modal-warning')
            .addClass(key === 'shutdownConfirm'
                ? 'modal-danger' : 'modal-warning')
            .modal('show');
    });
    $(ROOT).on('click', '#group-overview-power-go', function(e) {
        e.preventDefault();
        var btn = overviewPowerBtn;
        // Taken before the request so a second click has nothing to send.
        overviewPowerBtn = null;
        $('#group-overview-power-modal').modal('hide');
        if (!btn) {
            return;
        }
        // The cron fields stay empty: an immediate action has no schedule.
        $.apiCall(
            'post',
            btn.data('url'),
            {pmaddod: 1, action: btn.data('action')}
        );
    });

    function loadGroupOverview() {
        // doPageLoad() clears the interval, but a request in flight can land
        // after the page is gone. Poll only the group whose pane is shown.
        var card = document.querySelector('#group-overview-card');
        if (!card) {
            return;
        }
        var id = parseInt(card.getAttribute('data-group-id'), 10);
        $.ajax({
            url: '../management/index.php?node=group&sub=getOverview&id=' + id,
            dataType: 'json',
            success: function(d) {
                // Dropped when the user has moved to another group.
                if (id === selectedId) {
                    renderGroupOverview(d);
                }
            }
        });
    }

    loadList();
    if (selectedId) {
        loadPane(selectedId);
    }
    // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
    setInterval(loadGroupOverview, PANE_POLL_MS);
})(jQuery);
