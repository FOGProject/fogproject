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

    function overviewTile(id, text) {
        $('#' + id).text(text);
    }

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

    function renderHosts(d, i18n) {
        var hosts = d.hosts || [],
            rows = $.map(hosts, function(h) {
                var id = parseInt(h.id, 10) || 0;
                // A host that never reported has no exit code to show.
                return '<tr><td><a href="?node=host&sub=edit&id=' + id + '">'
                    + $.escapeHtml(h.name) + '</a></td><td>'
                    + '<span class="badge ' + (TONES[h.tone] || TONES.secondary)
                    + '">' + $.escapeHtml(h.label) + '</span></td><td>'
                    + $.escapeHtml(h.version) + '</td><td>'
                    + (h.code === null ? '' : (parseInt(h.code, 10) || 0))
                    + '</td><td>'
                    + $.escapeHtml(h.checked || (h.code === null ? '' : i18n.never || ''))
                    + '</td></tr>';
            }).join('');
        if (rows === '') {
            rows = '<tr><td colspan="5" class="text-muted">'
                + $.escapeHtml(i18n.noHosts || '') + '</td></tr>';
        }
        $('#software-overview-hosts tbody').html(rows);
        $('#software-overview-more').text(
            d.more ? String(i18n.moreHosts || '').replace('%d', hosts.length) : ''
        );
    }

    function renderSoftwareOverview(d) {
        var i18n = $('#software-overview-card').data('i18n') || {};
        overviewTile('software-overview-tile-targeted', d.targeted);
        $.each(d.buckets || {}, function(key, count) {
            overviewTile('software-overview-tile-' + key, count);
        });
        renderVersions(d.versions, i18n);
        renderHosts(d, i18n);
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
        onPane: function() {
            loadSoftwareOverview();
        }
    });
    // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
    setInterval(loadSoftwareOverview, PANE_POLL_MS);
})(jQuery);
