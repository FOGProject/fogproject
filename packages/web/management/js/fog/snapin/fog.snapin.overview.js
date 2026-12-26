/**
 * Snapins -> Overview.
 *
 * The left list comes from ?node=snapin&sub=getOverviewSnapins. A click loads
 * that snapin's summary (?node=snapin&sub=overviewPane&id=N) into the right
 * pane, and the pane fills itself from ?node=snapin&sub=getOverview&id=N.
 * The shape of fog.image.overview.js. All text comes from PHP (data-i18n),
 * so it is translated there. The list, the pane load and the stacked chart
 * are shared (fog.overview.js); this file keeps the pane code and the poll.
 */
(function($) {
    var ROOT = '#snapins-overview',
        PANE_POLL_MS = 10000,
        // The stacking order and colors of the chart: the outcome keys of
        // SnapinManagement::overviewActivity(). The theme's own colors, so
        // the bars look as they did when the chart drew with bg-* classes.
        KIND_COLORS = {
            success: 'var(--bs-success)',
            failed: 'var(--bs-danger)'
        };

    // ---------------------------------------------------------------
    // SUMMARY PANE

    function renderGroups(d, i18n) {
        var rows = '';
        $.each(d.groups || [], function(i, g) {
            rows += '<tr><td>' + $.escapeHtml(g.name)
                + (g.primary ? ' <span class="badge text-bg-secondary">'
                    + $.escapeHtml(i18n.primary || '') + '</span>' : '')
                + '</td><td>' + $.escapeHtml(g.master) + '</td></tr>';
        });
        if (rows === '') {
            rows = '<tr><td colspan="2" class="text-muted">'
                + $.escapeHtml(i18n.noGroups || '') + '</td></tr>';
        }
        $('#snapin-overview-groups tbody').html(rows);
    }

    var runsTable = null;

    function renderRuns(i18n, id) {
        if (runsTable) {
            $.fogOverview.reloadGrid(runsTable);
            return;
        }
        runsTable = $.fogOverview.registerGrid('#snapin-overview-runs', 'snapin', 'getOverviewRunsGrid', id, {
            order: [[1, 'desc']],
            columns: [
                {data: 'host', render: function(data, type, row) {
                    if (type !== 'display') {
                        return data;
                    }
                    var text = $.escapeHtml(data || '');
                    return row.hostExists
                        ? '<a href="?node=host&sub=edit&id=' + parseInt(row.hostExists, 10) + '">' + text + '</a>'
                        : text;
                }},
                $.escapedColumn('completed'),
                $.escapedColumn('code'),
                {data: 'result', render: function(data, type, row) {
                    return type === 'display'
                        ? '<span class="badge ' + (Number(row.code) === 0 ? 'text-bg-success' : 'text-bg-danger')
                            + '">' + $.escapeHtml(data) + '</span>'
                        : data;
                }}
            ],
            language: {emptyTable: i18n.noRecent || ''}
        });
    }

    function renderSnapinOverview(d) {
        var i18n = $('#snapin-overview-card').data('i18n') || {};
        // The count opens the list of those hosts (needs host.view).
        $.overviewListCount('#snapin-overview-tile-hosts', d.hosts, {
            url: '../management/index.php?node=snapin&sub=getOverviewHosts&id='
                + encodeURIComponent($('#snapin-overview-card').data('snapin-id')),
            href: function(row) {
                return '?node=host&sub=edit&id=' + encodeURIComponent(row.id);
            },
            perm: 'host'
        });
        // The look-back is a year, so say so: a dash would read as "never".
        $.fogOverview.setTile(
            'snapin-overview-tile-last',
            d.lastRun || i18n.noRun || ''
        );
        $.fogOverview.setTile(
            'snapin-overview-tile-failure',
            d.failureRate === null || d.failureRate === undefined
                ? (i18n.noRate || '')
                : d.failureRate + '%'
        );
        $.fogOverview.renderStackedChart(
            '#snapin-overview-chart',
            '#snapin-overview-legend',
            d.kinds || [],
            KIND_COLORS,
            i18n
        );
        renderGroups(d, i18n);
        $.itemSwitchState('#snapin-overview', d, i18n);
        renderRuns(i18n, $('#snapin-overview-card').data('snapin-id'));
    }

    function loadSnapinOverview() {
        // doPageLoad() clears the interval, but a request in flight can land
        // after the page is gone. Poll only the snapin whose pane is shown.
        var card = document.querySelector('#snapin-overview-card');
        if (!card) {
            return;
        }
        var id = parseInt(card.getAttribute('data-snapin-id'), 10);
        $.ajax({
            url: '../management/index.php?node=snapin&sub=getOverview&id=' + id,
            dataType: 'json',
            data: {overviewGrid: 1},
            success: function(d) {
                // Dropped when the user has moved to another snapin.
                if (id === overview.selectedId()) {
                    renderSnapinOverview(d);
                }
            }
        });
    }

    // The list, the search, the selection and the pane load are shared
    // (fog.overview.js). This page fills the pane and polls it.
    var overview = $.fogOverview({
        root: ROOT,
        beforePane: function() {
            var table = runsTable;
            runsTable = null;
            if (table) {
                $.fogOverview.destroyGrid(table);
            }
        },
        onPane: function() {
            loadSnapinOverview();
        }
    });
    // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
    setInterval(loadSnapinOverview, PANE_POLL_MS);

    // Enable, Disable, Replicate on and Replicate off (#3843). Delegated, since
    // the pane is replaced when another snapin is selected.
    $(ROOT).on('click', '.item-switch', function(e) {
        e.preventDefault();
        var card = document.querySelector('#snapin-overview-card');
        if (!card) {
            return;
        }
        $.itemSwitch(
            $(this),
            [parseInt(card.getAttribute('data-snapin-id'), 10)],
            loadSnapinOverview
        );
    });
})(jQuery);
