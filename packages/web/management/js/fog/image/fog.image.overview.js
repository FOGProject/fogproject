/**
 * Images -> Overview (#2399).
 *
 * The left list comes from ?node=image&sub=getOverviewImages. A click loads
 * that image's summary (?node=image&sub=overviewPane&id=N) into the right
 * pane, and the pane fills itself from ?node=image&sub=getOverview&id=N.
 * The shape of fog.group.overview.js. All text comes from PHP (data-i18n),
 * so it is translated there. The list, the pane load and the stacked chart
 * are shared (fog.overview.js); this file keeps the pane code and the poll.
 */
(function($) {
    var ROOT = '#images-overview',
        PANE_POLL_MS = 10000,
        // The stacking order and colors of the chart: ImagingStats::KINDS.
        KIND_CLASS = {
            deploy: 'bg-primary',
            capture: 'bg-success',
            multicast: 'bg-info',
            other: 'bg-secondary'
        };

    // ---------------------------------------------------------------
    // SUMMARY PANE

    function renderNodes(d, i18n) {
        var rows = '';
        $.each(d.groups || [], function(i, g) {
            var name = $.escapeHtml(g.name)
                + (g.primary ? ' <span class="badge text-bg-secondary">'
                    + $.escapeHtml(i18n.primary || '') + '</span>' : '');
            if (!g.nodes.length) {
                rows += '<tr><td>' + name + '</td><td colspan="4"></td></tr>';
                return;
            }
            $.each(g.nodes, function(j, n) {
                rows += '<tr><td>' + (j === 0 ? name : '') + '</td><td>'
                    + $.escapeHtml(n.name) + '</td><td>'
                    + $.escapeHtml(n.master ? i18n.master : i18n.replica)
                    + '</td><td>'
                    + $.escapeHtml(n.enabled ? i18n.enabled : i18n.disabled)
                    + '</td><td>' + $.escapeHtml(d.size) + '</td></tr>';
            });
        });
        if (rows === '') {
            rows = '<tr><td colspan="5" class="text-muted">'
                + $.escapeHtml(i18n.noNodes || '') + '</td></tr>';
        }
        $('#image-overview-nodes tbody').html(rows);
        $('#image-overview-replicate').text(
            d.replicate ? i18n.replicateOn : i18n.replicateOff
        );
    }

    function renderImageOverview(d) {
        var i18n = $('#image-overview-card').data('i18n') || {};
        $.fogOverview.setTile('image-overview-tile-hosts', d.hosts);
        // The look-back is a year, so say so: a dash would read as "never".
        $.fogOverview.setTile(
            'image-overview-tile-capture',
            d.lastCapture || i18n.noRun || ''
        );
        $.fogOverview.setTile(
            'image-overview-tile-deploy',
            d.lastDeploy || i18n.noRun || ''
        );
        $.fogOverview.renderStackedChart(
            '#image-overview-chart',
            '#image-overview-legend',
            d.kinds || [],
            KIND_CLASS,
            i18n
        );
        renderNodes(d, i18n);
    }

    function loadImageOverview() {
        // doPageLoad() clears the interval, but a request in flight can land
        // after the page is gone. Poll only the image whose pane is shown.
        var card = document.querySelector('#image-overview-card');
        if (!card) {
            return;
        }
        var id = parseInt(card.getAttribute('data-image-id'), 10);
        $.ajax({
            url: '../management/index.php?node=image&sub=getOverview&id=' + id,
            dataType: 'json',
            success: function(d) {
                // Dropped when the user has moved to another image.
                if (id === overview.selectedId()) {
                    renderImageOverview(d);
                }
            }
        });
    }

    // The list, the search, the selection and the pane load are shared
    // (fog.overview.js). This page fills the pane and polls it.
    var overview = $.fogOverview({
        root: ROOT,
        onPane: function() {
            loadImageOverview();
        }
    });
    // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
    setInterval(loadImageOverview, PANE_POLL_MS);
})(jQuery);
