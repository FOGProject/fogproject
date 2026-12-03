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

    // 'refused' and 'cannot' are the two update states an admin has to act
    // on, so they get a color and a link to the hosts in that state. 'ok'
    // and 'pending' are the healthy shape of a rollout and stay muted.
    var STATE_CLASS = {refused: 'text-danger', cannot: 'text-warning'},
        STATE_LINKED = {refused: true, cannot: true},
        STATE_ORDER = ['ok', 'pending', 'refused', 'cannot', 'unmanaged'];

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

    function renderAgents(agents, t) {
        var box = $('#host-overview-agents'),
            headline = $('#host-overview-agent-headline'),
            total = parseInt(agents.total, 10) || 0,
            versions = agents.versions || [];
        if (!total || !versions.length) {
            headline.text('');
            box.html(
                '<p class="text-muted mb-0">' + $.escapeHtml(t.noAgents || '') + '</p>'
            );
            return;
        }
        // The headline answers "how far has the rollout got" in one line.
        // There is nothing to measure against when no target is set.
        var onTarget = 0;
        $.each(versions, function(i, row) {
            if (agents.desired && row.version === agents.desired) {
                onTarget = parseInt(row.count, 10) || 0;
            }
        });
        headline.text(
            agents.desired
                ? String(t.onTarget || '')
                    .replace('%1$d', onTarget)
                    .replace('%2$d', total)
                    .replace('%3$s', agents.desired)
                : ''
        );
        var html = '<table class="table table-sm mb-2"><tbody>';
        $.each(versions, function(i, row) {
            var count = parseInt(row.count, 10) || 0,
                pct = Math.round((count / total) * 100),
                isTarget = agents.desired && row.version === agents.desired,
                label = $.escapeHtml(row.version === '' ? (t.unknown || '') : row.version),
                text = isTarget ? '<b>' + label + '</b>' : label;
            // Each known version opens the host list filtered to it
            // (fog.host.list.js reads ?agentVersion=). Unknown is not linked:
            // the list cannot tell an enrolled host with no version yet from a
            // host with no agent at all.
            if (row.version !== '') {
                text = '<a href="?node=host&agentVersion='
                    + $.escapeHtml(encodeURIComponent(row.version)) + '">' + text + '</a>';
            }
            html += '<tr>'
                + '<td class="text-nowrap">' + text + '</td>'
                + '<td class="w-100 align-middle">'
                + '<div class="progress" style="height:6px;">'
                + '<div class="progress-bar" role="progressbar" style="width:' + pct + '%;"></div>'
                + '</div></td>'
                + '<td class="text-end text-nowrap">' + count + '</td>'
                + '</tr>';
        });
        html += '</tbody></table>';
        // The state line answers "is the remainder still working on it, or
        // has it stopped". The state words are the stored values, as the host
        // list's Agent Update State column shows them.
        var states = agents.states || {},
            parts = [];
        $.each(STATE_ORDER, function(i, k) {
            var n = parseInt(states[k], 10) || 0;
            if (!n) {
                return;
            }
            var span = '<span class="' + (STATE_CLASS[k] || 'text-muted') + '">'
                + n + ' ' + k + '</span>';
            if (STATE_LINKED[k]) {
                span = '<a href="?node=host&agentUpdateState=' + k + '">' + span + '</a>';
            }
            parts.push(span);
        });
        box.html(html + '<p class="mb-0 small">' + parts.join(' &middot; ') + '</p>');
    }

    function render(data) {
        var t = i18n();
        data = data || {};
        setTile('hosts', data.hosts || 0);
        setTile('online', data.pingActive ? data.online : '—');
        setTile('offline', data.pingActive ? data.offline : '—');
        setTile('pending', data.pending || 0);
        setTile('tasks', data.tasks || 0);
        setTile('agents', (data.agents && data.agents.total) || 0);
        $('#host-overview-ping-off').toggleClass('d-none', !!data.pingActive);
        renderOffline(data, t);
        renderAgents(data.agents || {}, t);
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
