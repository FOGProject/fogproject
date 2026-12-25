/**
 * Software -> Overview.
 *
 * The left list comes from ?node=software&sub=getOverviewSoftware. A click
 * loads that entry's summary (?node=software&sub=overviewPane&id=N) into the
 * right pane, and the pane fills itself from
 * ?node=software&sub=getOverview&id=N. The shape of fog.image.overview.js.
 * All text comes from PHP (data-i18n, and the labels in the JSON), so it is
 * translated there. The list and the pane load are shared (fog.overview.js);
 * this file keeps the pane code and the poll.
 */
(function($) {
    var ROOT = '#software-overview',
        PANE_POLL_MS = 10000,
        // The tone the server sends for a status: a Bootstrap color.
        TONES = {
            success: 'text-bg-success',
            warning: 'text-bg-warning',
            danger: 'text-bg-danger',
            secondary: 'text-bg-secondary'
        };

    // ---------------------------------------------------------------
    // SUMMARY PANE

    function renderVersions(versions, i18n) {
        var rows = $.map(versions || [], function(v) {
            return '<tr><td>' + $.escapeHtml(v.version) + '</td><td>'
                + (parseInt(v.count, 10) || 0) + '</td></tr>';
        }).join('');
        if (rows === '') {
            rows = '<tr><td colspan="2" class="text-muted">'
                + $.escapeHtml(i18n.noVersions || '') + '</td></tr>';
        }
        $('#software-overview-versions tbody').html(rows);
    }

    var hostsTable = null;

    function renderHosts(i18n, id) {
        if (hostsTable) {
            $.fogOverview.reloadGrid(hostsTable);
            return;
        }
        hostsTable = $.fogOverview.registerGrid('#software-overview-hosts', 'software', 'getOverviewHostGrid', id, {
            order: [[1, 'asc']],
            columns: [
                {data: 'name', render: function(data, type, row) {
                    return type === 'display'
                        ? '<a href="?node=host&sub=edit&id=' + parseInt(row.id, 10) + '">'
                            + $.escapeHtml(data) + '</a>'
                        : data;
                }},
                {data: 'status', render: function(data, type, row) {
                    return type === 'display'
                        ? '<span class="badge ' + (TONES[row.tone] || TONES.secondary) + '">'
                            + $.escapeHtml(data) + '</span>'
                        : data;
                }},
                $.escapedColumn('version'),
                $.escapedColumn('code'),
                {data: 'checked', render: function(data, type, row) {
                    return type === 'display' ? $.escapeHtml(data || (row.code === null ? '' : i18n.never || '')) : data;
                }}
            ],
            language: {emptyTable: i18n.noHosts || ''}
        });
    }

    function renderSoftwareOverview(d) {
        var i18n = $('#software-overview-card').data('i18n') || {};
        // Each count opens the hosts it counts: every targeted host, or the
        // ones in that status bucket. The pane list below is capped; this is not.
        var listUrl = '../management/index.php?node=software&sub=getOverviewHosts&id='
                + encodeURIComponent($('#software-overview-card').data('software-id')),
            hostHref = function(row) {
                return '?node=host&sub=edit&id=' + encodeURIComponent(row.id);
            };
        $.overviewListCount('#software-overview-tile-targeted', d.targeted, {
            url: listUrl,
            perm: 'host',
            href: hostHref
        });
        $.each(d.buckets || {}, function(key, count) {
            $.overviewListCount('#software-overview-tile-' + key, count, {
                url: listUrl,
                perm: 'host',
                filter: function(row) { return row.bucket === key; },
                href: hostHref
            });
        });
        renderVersions(d.versions, i18n);
        renderHosts(i18n, $('#software-overview-card').data('software-id'));
    }

    function loadSoftwareOverview() {
        // doPageLoad() clears the interval, but a request in flight can land
        // after the page is gone. Poll only the entry whose pane is shown.
        var card = document.querySelector('#software-overview-card');
        if (!card) {
            return;
        }
        var id = parseInt(card.getAttribute('data-software-id'), 10);
        $.ajax({
            url: '../management/index.php?node=software&sub=getOverview&id=' + id,
            dataType: 'json',
            data: {overviewGrid: 1},
            success: function(d) {
                // Dropped when the user has moved to another entry.
                if (id === overview.selectedId()) {
                    renderSoftwareOverview(d);
                }
            }
        });
    }

    // The list, the search, the selection and the pane load are shared
    // (fog.overview.js). This page fills the pane and polls it.
    var overview = $.fogOverview({
        root: ROOT,
        beforePane: function() {
            var table = hostsTable;
            hostsTable = null;
            if (table) {
                $.fogOverview.destroyGrid(table);
            }
        },
        onPane: function() {
            loadSoftwareOverview();
        }
    });
    // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
    setInterval(loadSoftwareOverview, PANE_POLL_MS);
})(jQuery);
