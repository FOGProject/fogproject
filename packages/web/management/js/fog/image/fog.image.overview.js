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
        PANE_POLL_MS = 10000;

    // ---------------------------------------------------------------
    // SUMMARY PANE

    function renderNodes(d, i18n) {
        var rows = '';
        $.each(d.groups || [], function(i, g) {
            var name = $.escapeHtml(g.name)
                + (g.primary ? ' <span class="badge text-bg-secondary">'
                    + $.escapeHtml(i18n.primary || '') + '</span>' : '');
            if (!g.nodes.length) {
                rows += '<tr><td>' + name + '</td><td colspan="5"></td></tr>';
                return;
            }
            $.each(g.nodes, function(j, n) {
                rows += '<tr><td>' + (j === 0 ? name : '') + '</td><td>'
                    + $.escapeHtml(n.name) + '</td><td>'
                    + $.escapeHtml(n.master ? i18n.master : i18n.replica)
                    + '</td><td>'
                    + $.escapeHtml(n.enabled ? i18n.enabled : i18n.disabled)
                    + '</td><td>' + $.escapeHtml(d.size) + '</td><td>'
                    // The state and its label come from PHP, derived the
                    // same way as on the Integrity tab (#2429).
                    + (n.integrity ? '<span class="badge text-bg-'
                        + $.escapeHtml(n.integrity.color) + '">'
                        + $.escapeHtml(n.integrity.label) + '</span>' : '')
                    + '</td></tr>';
            });
        });
        if (rows === '') {
            rows = '<tr><td colspan="6" class="text-muted">'
                + $.escapeHtml(i18n.noNodes || '') + '</td></tr>';
        }
        $('#image-overview-nodes tbody').html(rows);
    }

    function renderImageOverview(d) {
        var i18n = $('#image-overview-card').data('i18n') || {};
        // The count opens the list of those hosts (needs host.view).
        $.overviewListCount('#image-overview-tile-hosts', d.hosts, {
            url: '../management/index.php?node=image&sub=getOverviewHosts&id='
                + encodeURIComponent($('#image-overview-card').data('image-id')),
            href: function(row) {
                return '?node=host&sub=edit&id=' + encodeURIComponent(row.id);
            },
            perm: 'host'
        });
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
            $.fogOverview.IMAGING_KIND_COLORS,
            i18n
        );
        renderNodes(d, i18n);
        $.itemSwitchState('#image-overview', d, i18n);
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

    // Enable, Disable, Replicate on and Replicate off (#3843). Delegated, since
    // the pane is replaced when another image is selected.
    $(ROOT).on('click', '.item-switch', function(e) {
        e.preventDefault();
        var card = document.querySelector('#image-overview-card');
        if (!card) {
            return;
        }
        $.itemSwitch(
            $(this),
            [parseInt(card.getAttribute('data-image-id'), 10)],
            loadImageOverview
        );
    });

    // Verify Image asks every node to check the image again (#2429). The
    // pane is replaced when another image is selected, so the click is
    // delegated from the page root. The service answers on its own
    // schedule: the redraw shows Pending.
    $(ROOT).on('click', '#image-overview-verify', function(e) {
        e.preventDefault();
        var btn = $(this),
            card = document.querySelector('#image-overview-card');
        if (!card) {
            return;
        }
        btn.prop('disabled', true);
        // NOT "id", for the reason the boot PIN request gives in
        // fog.image.edit.js.
        $.apiCall(
            'post',
            '../management/index.php?node=image&sub=verifyimage',
            {imageid: parseInt(card.getAttribute('data-image-id'), 10)},
            function() {
                btn.prop('disabled', false);
                loadImageOverview();
            }
        );
    });
})(jQuery);
