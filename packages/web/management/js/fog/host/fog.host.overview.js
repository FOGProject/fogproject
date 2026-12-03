/**
 * Hosts -> Overview (#2375).
 *
 * Fills the placeholders HostManagement::overview() renders from
 * ?node=host&sub=getOverview, and refreshes them while the page is open.
 * All text comes from PHP (data-i18n), so it is translated there.
 */
(function($) {
    var ROOT = '#host-overview',
        POLL_MS = 30000;

    function i18n() {
        return $(ROOT).data('i18n') || {};
    }

    // A tile's number, wrapped in the link the server wrote for it, if any.
    // A count is grouped as renderStatTiles() writes it (12,345), so the
    // first refresh does not change how the number looks.
    function setTile(key, value) {
        var el = $('#host-overview-tile-' + key),
            href = $('#host-overview-links').data(key),
            text = $.escapeHtml(
                typeof value === 'number' ? value.toLocaleString('en-US') : String(value)
            );
        el.html(href ? '<a href="' + $.escapeHtml(href) + '">' + text + '</a>' : text);
    }

    function renderOffline(data, t) {
        var body = $('#host-overview-offline tbody'),
            more = $('#host-overview-offline-more'),
            rows = data.offlineHosts || [];
        if (!data.pingActive) {
            body.html('');
            more.text('');
            return;
        }
        if (!rows.length) {
            body.html(
                '<tr><td colspan="3" class="text-muted">'
                + $.escapeHtml(t.noOffline || '') + '</td></tr>'
            );
        } else {
            body.html($.map(rows, function(r) {
                return '<tr>'
                    + '<td><a href="?node=host&sub=edit&id=' + parseInt(r.id, 10) + '">'
                    + $.escapeHtml(r.name) + '</a></td>'
                    + '<td>' + $.escapeHtml(r.ip) + '</td>'
                    + '<td>' + $.escapeHtml(r.lastping || t.never || '') + '</td>'
                    + '</tr>';
            }).join(''));
        }
        more.text(
            data.offlineMore > 0
                ? String(t.more || '').replace('%d', parseInt(data.offlineMore, 10))
                : ''
        );
    }

    function render(data) {
        var t = i18n();
        data = data || {};
        setTile('hosts', data.hosts || 0);
        setTile('online', data.pingActive ? data.online : '—');
        setTile('offline', data.pingActive ? data.offline : '—');
        setTile('disk', data.diskIssues || 0);
        setTile('pending', data.pending || 0);
        setTile('tasks', data.tasks || 0);
        setTile('agents', (data.agents && data.agents.total) || 0);
        $('#host-overview-ping-off').toggleClass('d-none', !!data.pingActive);
        renderOffline(data, t);
        $.fogRenderAgentVersions(
            $('#host-overview-agents'),
            $('#host-overview-agent-headline'),
            data.agents || {},
            {onTarget: t.onTarget || '', noAgents: t.noAgents || '', unknown: t.unknown || ''}
        );
    }

    function load() {
        // doPageLoad() clears intervals, but a request in flight can land
        // after the page is gone, so end quietly when the page is not here.
        if (!document.querySelector(ROOT)) {
            return;
        }
        Pace.ignore(function() {
            $.ajax({
                url: '../management/index.php?node=host&sub=getOverview',
                dataType: 'json',
                success: render
            });
        });
    }

    load();
    // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
    setInterval(load, POLL_MS);
})(jQuery);
