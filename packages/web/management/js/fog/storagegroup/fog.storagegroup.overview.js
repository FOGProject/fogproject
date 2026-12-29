/**
 * Storage Groups -> Overview.
 *
 * The left list comes from ?node=storagegroup&sub=getOverviewStoragegroups. A
 * click loads that group's summary (?node=storagegroup&sub=overviewPane&id=N)
 * into the right pane, and the pane fills itself from
 * ?node=storagegroup&sub=getOverview&id=N. The shape of fog.snapin.overview.js.
 * All text comes from PHP (data-i18n), so it is translated there. The list,
 * the pane load and the stacked chart are shared (fog.overview.js); this file
 * keeps the pane code and the poll.
 *
 * The disk of a node needs a call to the node itself (the Dashboard's disk
 * route, on the home node). It is asked ONCE per node when a pane opens, never
 * in the poll, and kept here so the poll's redraw of the table does not lose it.
 */
(function($) {
    var ROOT = '#storagegroups-overview',
        PANE_POLL_MS = 10000,
        // The disk text of each node of the open pane, by node id.
        disk = {},
        // True once the disk calls of the open pane have started.
        diskAsked = false;

    // ---------------------------------------------------------------
    // SUMMARY PANE

    // The derived-state counts of one node (#2429), for example
    // "12 Verified · 1 Failed". The server sends only labels and counts, and
    // omits a zero count. A node with none shows a dash.
    function integritySummary(list) {
        var parts = [];
        $.each(list || [], function(i, s) {
            parts.push(
                (parseInt(s.count, 10) || 0) + ' ' + $.escapeHtml(s.label)
            );
        });
        return parts.length ? parts.join(' &middot; ') : '—';
    }

    // The archived generations of one node (#2331), for example
    // "Archive: 3 kept, 12.40 GiB; 1 waiting", with the store statistics
    // when the node has them (S6). The server sends the whole line,
    // translated. A node with no archive row sends null and shows nothing.
    function archiveSummary(a) {
        if (!a) {
            return '';
        }
        return '<div class="small text-muted">'
            + $.escapeHtml(String(a.text || '')) + '</div>';
    }

    function renderNodes(d, i18n) {
        var rows = '';
        $.each(d.nodes || [], function(i, n) {
            var id = parseInt(n.id, 10) || 0;
            rows += '<tr><td><a href="?node=storagenode&sub=edit&id=' + id + '">'
                + $.escapeHtml(n.name) + '</a></td><td>'
                + $.escapeHtml(n.master ? i18n.master : i18n.member)
                + '</td><td>' + $.escapeHtml(n.enabled ? i18n.yes : i18n.no)
                + '</td><td>' + (parseInt(n.used, 10) || 0) + ' + '
                + (parseInt(n.queued, 10) || 0) + ' / '
                + (parseInt(n.max, 10) || 0) + '</td><td data-disk-id="' + id
                + '">' + $.escapeHtml(disk[id] || '') + '</td><td>'
                + integritySummary(n.integrity)
                + archiveSummary(n.archive) + '</td></tr>';
        });
        if (rows === '') {
            rows = '<tr><td colspan="6" class="text-muted">'
                + $.escapeHtml(i18n.noNodes || '') + '</td></tr>';
        }
        $('#storagegroup-overview-nodes tbody').html(rows);
    }

    function setDisk(id, text) {
        disk[id] = text;
        $('#storagegroup-overview-nodes td[data-disk-id="' + id + '"]')
            .text(text);
    }

    // One call per node, once per pane open. A node that is down, or an
    // answer for a group the user has left, shows no number.
    function loadDisks(d, i18n, groupID) {
        $.each(d.nodes || [], function(i, n) {
            var id = parseInt(n.id, 10) || 0;
            $.ajax({
                url: '../management/index.php?node=home&sub=diskusage&id=' + id,
                dataType: 'json',
                success: function(r) {
                    if (groupID !== overview.selectedId()) {
                        return;
                    }
                    if (r.error) {
                        setDisk(id, i18n.diskUnavailable || '');
                        return;
                    }
                    var free = parseInt(r.free, 10) || 0,
                        used = parseInt(r.used, 10) || 0;
                    setDisk(
                        id,
                        String(i18n.diskFree || '')
                            .replace('%s', $.fogOverview.humanBytes(free))
                            .replace('%s', $.fogOverview.humanBytes(free + used))
                    );
                },
                error: function() {
                    if (groupID === overview.selectedId()) {
                        setDisk(id, i18n.diskUnavailable || '');
                    }
                }
            });
        });
    }

    function renderStoragegroupOverview(d, groupID) {
        var i18n = $('#storagegroup-overview-card').data('i18n') || {};
        // Each count opens the list it counts. The enabled nodes come from
        // this pane's own data; the images and snapins from their endpoint.
        $.overviewListCount(
            '#storagegroup-overview-tile-nodes',
            parseInt(d.nodesEnabled, 10) || 0,
            {
                rows: function(json) { return json.nodes; },
                filter: function(row) { return row.enabled; },
                perm: 'storagenode',
                url: '../management/index.php?node=storagegroup&sub=getOverview&id='
                    + encodeURIComponent(groupID),
                href: function(row) {
                    return '?node=storagenode&sub=edit&id=' + encodeURIComponent(row.id);
                },
                suffix: ' / ' + (parseInt(d.nodesTotal, 10) || 0)
            }
        );
        $.each({images: 'image', snapins: 'snapin'}, function(key, kind) {
            $.overviewListCount('#storagegroup-overview-tile-' + key, d[key], {
                url: '../management/index.php?node=storagegroup&sub=getOverviewAssigned&id='
                    + encodeURIComponent(groupID) + '&kind=' + kind,
                href: function(row) {
                    return '?node=' + kind + '&sub=edit&id=' + encodeURIComponent(row.id);
                },
                perm: kind
            });
        });
        $.fogOverview.renderStackedChart(
            '#storagegroup-overview-chart',
            '#storagegroup-overview-legend',
            d.kinds || [],
            $.fogOverview.IMAGING_KIND_COLORS,
            i18n
        );
        renderNodes(d, i18n);
        if (!diskAsked) {
            diskAsked = true;
            loadDisks(d, i18n, groupID);
        }
    }

    function loadStoragegroupOverview() {
        // doPageLoad() clears the interval, but a request in flight can land
        // after the page is gone. Poll only the group whose pane is shown.
        var card = document.querySelector('#storagegroup-overview-card');
        if (!card) {
            return;
        }
        var id = parseInt(card.getAttribute('data-storagegroup-id'), 10);
        $.ajax({
            url: '../management/index.php?node=storagegroup&sub=getOverview&id=' + id,
            dataType: 'json',
            success: function(d) {
                // Dropped when the user has moved to another group.
                if (id === overview.selectedId()) {
                    renderStoragegroupOverview(d, id);
                }
            }
        });
    }

    // The list, the search, the selection and the pane load are shared
    // (fog.overview.js). This page fills the pane and polls it.
    var overview = $.fogOverview({
        root: ROOT,
        beforePane: function() {
            // A new pane starts with no disk numbers and asks again.
            disk = {};
            diskAsked = false;
        },
        onPane: function() {
            loadStoragegroupOverview();
        }
    });
    // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
    setInterval(loadStoragegroupOverview, PANE_POLL_MS);
})(jQuery);
