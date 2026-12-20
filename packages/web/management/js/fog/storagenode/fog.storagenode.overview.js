/**
 * Storage Nodes -> Overview.
 *
 * The left list comes from ?node=storagenode&sub=getOverviewStoragenodes. A
 * click loads that node's summary (?node=storagenode&sub=overviewPane&id=N)
 * into the right pane, and the pane fills itself from
 * ?node=storagenode&sub=getOverview&id=N. The shape of
 * fog.storagegroup.overview.js. All text comes from PHP (data-i18n), so it is
 * translated there. The list, the pane load and the stacked chart are shared
 * (fog.overview.js); this file keeps the pane code and the poll.
 *
 * The node's disk and version need a call to the node itself (the
 * Dashboard's disk and version routes, on the home node). They are asked ONCE
 * when a pane opens, never in the poll.
 */
(function($) {
    var ROOT = '#storagenodes-overview',
        PANE_POLL_MS = 10000,
        // True once the disk and version calls of the open pane have started.
        nodeAsked = false;

    // ---------------------------------------------------------------
    // SUMMARY PANE

    // Disk use and version, once per pane open. A node that is down, or an
    // answer for a node the user has left, shows no number.
    function loadNodeFacts(id, i18n) {
        $.ajax({
            url: '../management/index.php?node=home&sub=diskusage&id=' + id,
            dataType: 'json',
            success: function(r) {
                if (id !== overview.selectedId()) {
                    return;
                }
                if (r.error) {
                    $('#storagenode-overview-disk').text(i18n.unavailable || '');
                    return;
                }
                var free = parseInt(r.free, 10) || 0,
                    used = parseInt(r.used, 10) || 0;
                $('#storagenode-overview-disk').text(
                    String(i18n.diskFree || '')
                        .replace('%s', $.fogOverview.humanBytes(free))
                        .replace('%s', $.fogOverview.humanBytes(free + used))
                );
            },
            error: function() {
                if (id === overview.selectedId()) {
                    $('#storagenode-overview-disk').text(i18n.unavailable || '');
                }
            }
        });
        $.ajax({
            url: '../management/index.php?node=home&sub=nodeversions',
            dataType: 'json',
            success: function(map) {
                if (id !== overview.selectedId()) {
                    return;
                }
                $('#storagenode-overview-version').text(
                    (map && map[id]) || i18n.notReported || ''
                );
            },
            error: function() {
                if (id === overview.selectedId()) {
                    $('#storagenode-overview-version').text(i18n.unavailable || '');
                }
            }
        });
    }

    function renderStoragenodeOverview(d, id) {
        var i18n = $('#storagenode-overview-card').data('i18n') || {};
        // Each count opens one row per slot it counts (needs host.view).
        $.each({used: 'active', queued: 'queued'}, function(key, state) {
            $.overviewListCount('#storagenode-overview-tile-' + key, d[key], {
                url: '../management/index.php?node=storagenode&sub=getOverviewTasks&id='
                    + encodeURIComponent(id) + '&state=' + state,
                href: function(row) {
                    return row.href === 'host'
                        ? '?node=host&sub=edit&id=' + encodeURIComponent(row.id)
                        : '';
                },
                perm: 'host'
            });
        });
        $.fogOverview.setTile('storagenode-overview-tile-max', d.max);
        $.fogOverview.renderStackedChart(
            '#storagenode-overview-chart',
            '#storagenode-overview-legend',
            d.kinds || [],
            $.fogOverview.IMAGING_KIND_COLORS,
            i18n
        );
        if (!nodeAsked) {
            nodeAsked = true;
            loadNodeFacts(id, i18n);
        }
    }

    function loadStoragenodeOverview() {
        // doPageLoad() clears the interval, but a request in flight can land
        // after the page is gone. Poll only the node whose pane is shown.
        var card = document.querySelector('#storagenode-overview-card');
        if (!card) {
            return;
        }
        var id = parseInt(card.getAttribute('data-storagenode-id'), 10);
        $.ajax({
            url: '../management/index.php?node=storagenode&sub=getOverview&id=' + id,
            dataType: 'json',
            success: function(d) {
                // Dropped when the user has moved to another node.
                if (id === overview.selectedId()) {
                    renderStoragenodeOverview(d, id);
                }
            }
        });
    }

    // The list, the search, the selection and the pane load are shared
    // (fog.overview.js). This page fills the pane and polls it.
    var overview = $.fogOverview({
        root: ROOT,
        beforePane: function() {
            // A new pane asks the node again.
            nodeAsked = false;
        },
        onPane: function() {
            loadStoragenodeOverview();
        }
    });
    // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
    setInterval(loadStoragenodeOverview, PANE_POLL_MS);
})(jQuery);
