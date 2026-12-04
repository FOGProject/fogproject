/**
 * Images -> Overview (#2399).
 *
 * The left list comes from ?node=image&sub=getOverviewImages. A click loads
 * that image's summary (?node=image&sub=overviewPane&id=N) into the right
 * pane, and the pane fills itself from ?node=image&sub=getOverview&id=N.
 * The shape of fog.group.overview.js. All text comes from PHP (data-i18n),
 * so it is translated there. The list and the pane load are shared
 * (fog.overview.js); this file keeps the pane code and the poll.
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

    function overviewTile(id, text) {
        $('#' + id).text(text);
    }

    // One bar per day, stacked by job kind. Heights are a share of the
    // busiest day. The kinds are the server's, each with the same days.
    function renderChart(kinds, i18n) {
        var days = [],
            peak = 0,
            legend = [];
        $.each(kinds, function(i, k) {
            $.each(k.data, function(j, point) {
                days[j] = days[j] || {date: point[0], parts: [], sum: 0};
                days[j].parts.push({key: k.key, label: k.label, n: point[1]});
                days[j].sum += point[1];
                peak = Math.max(peak, days[j].sum);
            });
            legend.push('<span class="badge ' + (KIND_CLASS[k.key] || 'bg-secondary')
                + '">&nbsp;</span> ' + $.escapeHtml(k.label) + ' '
                + (parseInt(k.total, 10) || 0));
        });
        var chart = $('#image-overview-chart');
        // Pick another image while a tooltip is open, and the old bar goes.
        // Dispose first, or its tooltip stays on the page.
        if ($.fn.tooltip) {
            chart.find('[data-bs-toggle="tooltip"]').tooltip('dispose');
        }
        if (!peak) {
            chart.html('<span class="text-muted">'
                + $.escapeHtml(i18n.noActivity || '') + '</span>');
        } else {
            chart.html($.map(days, function(day) {
                // The hover shows the day, its total, then one line per
                // kind. Each line is escaped here, so the tooltip's HTML
                // carries only the <br> separators.
                var lines = [$.escapeHtml(day.date + ': ' + day.sum)],
                    bars = '';
                $.each(day.parts, function(i, p) {
                    if (!p.n) {
                        return;
                    }
                    lines.push($.escapeHtml(p.label + ': ' + p.n));
                    bars += '<div class="' + (KIND_CLASS[p.key] || 'bg-secondary')
                        + '" style="height:' + Math.round((p.n / peak) * 100)
                        + '%;"></div>';
                });
                // flex-fill: the 30 columns share the width.
                return '<div class="d-flex flex-column justify-content-end flex-fill '
                    + 'h-100" style="margin:0 1px;" data-bs-toggle="tooltip" '
                    + 'data-bs-html="true" title="'
                    + $.escapeHtml(lines.join('<br>')) + '">'
                    + bars + '</div>';
            }).join(''));
            // A native title shows only after a delay. A Bootstrap tooltip
            // shows at once, so the count is there as the mouse moves.
            if ($.fn.tooltip) {
                chart.find('[data-bs-toggle="tooltip"]').tooltip({
                    container: 'body'
                });
            }
        }
        $('#image-overview-legend').html(legend.join(' &nbsp; '));
    }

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
        overviewTile('image-overview-tile-hosts', d.hosts);
        // The look-back is a year, so say so: a dash would read as "never".
        overviewTile(
            'image-overview-tile-capture',
            d.lastCapture || i18n.noRun || ''
        );
        overviewTile(
            'image-overview-tile-deploy',
            d.lastDeploy || i18n.noRun || ''
        );
        renderChart(d.kinds || [], i18n);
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
