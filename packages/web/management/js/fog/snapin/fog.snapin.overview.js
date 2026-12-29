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

    function renderRuns(d, i18n) {
        var rows = '';
        $.each(d.runs || [], function(i, r) {
            // No host id (the run's job is gone): an empty cell. A host id
            // with no name (the host is deleted): its id, without a link.
            var host = '';
            if (r.hostID !== null && r.hostID !== undefined) {
                host = r.host
                    ? '<a href="?node=host&sub=edit&id=' + (parseInt(r.hostID, 10) || 0)
                        + '">' + $.escapeHtml(r.host) + '</a>'
                    : $.escapeHtml('#' + r.hostID);
            }
            rows += '<tr><td>' + host + '</td><td>' + $.escapeHtml(r.completed)
                + '</td><td>' + $.escapeHtml(String(r.code)) + '</td><td>'
                + '<span class="badge ' + (r.ok ? 'text-bg-success' : 'text-bg-danger')
                + '">' + $.escapeHtml(r.ok ? i18n.success : i18n.failed)
                + '</span></td></tr>';
        });
        if (rows === '') {
            rows = '<tr><td colspan="4" class="text-muted">'
                + $.escapeHtml(i18n.noRecent || '') + '</td></tr>';
        }
        $('#snapin-overview-runs tbody').html(rows);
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
        renderRuns(d, i18n);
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
        onPane: function() {
            loadSnapinOverview();
        }
    });
    // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
    setInterval(loadSnapinOverview, PANE_POLL_MS);
})(jQuery);
