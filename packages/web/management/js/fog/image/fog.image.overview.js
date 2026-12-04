/**
 * Images -> Overview (#2399).
 *
 * The left list comes from ?node=image&sub=getOverviewImages. A click loads
 * that image's summary (?node=image&sub=overviewPane&id=N) into the right
 * pane, and the pane fills itself from ?node=image&sub=getOverview&id=N.
 * The shape of fog.group.overview.js. All text comes from PHP (data-i18n),
 * so it is translated there.
 */
(function($) {
    var ROOT = '#images-overview',
        PANE_POLL_MS = 10000,
        SEARCH_DEBOUNCE_MS = 250,
        // The stacking order and colors of the chart: ImagingStats::KINDS.
        KIND_CLASS = {
            deploy: 'bg-primary',
            capture: 'bg-success',
            multicast: 'bg-info',
            other: 'bg-secondary'
        };

    var selectedId = parseInt($(ROOT).data('selected'), 10) || 0,
        pageI18n = $(ROOT).data('i18n') || {},
        searchTimer = null,
        // A response for an image the user has since left is dropped.
        paneSeq = 0;

    // ---------------------------------------------------------------
    // IMAGE LIST

    function renderList(data) {
        var list = $('#images-overview-list'),
            images = (data && data.images) || [];
        if (!images.length) {
            list.html('<p class="text-muted small mb-0">'
                + $.escapeHtml(pageI18n.noImages || '') + '</p>');
        } else {
            list.html($.map(images, function(img) {
                var id = parseInt(img.id, 10);
                return '<a href="?node=image&sub=overview&id=' + id + '" '
                    + 'class="list-group-item list-group-item-action d-flex '
                    + 'justify-content-between align-items-center'
                    + (id === selectedId ? ' active' : '') + '" '
                    + 'data-id="' + id + '">'
                    + '<span class="text-truncate">' + $.escapeHtml(img.name) + '</span>'
                    + '<span class="badge text-bg-secondary rounded-pill">'
                    + (parseInt(img.hosts, 10) || 0) + '</span></a>';
            }).join(''));
        }
        $('#images-overview-more').text(
            data && data.more
                ? String(pageI18n.more || '').replace('%d', images.length)
                : ''
        );
    }

    function loadList() {
        $.ajax({
            url: '../management/index.php?node=image&sub=getOverviewImages',
            data: {search: $('#images-overview-search').val() || ''},
            dataType: 'json',
            success: renderList
        });
    }

    $('#images-overview-search').on('input', function() {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(loadList, SEARCH_DEBOUNCE_MS);
    });

    // A plain click selects in place. A modified click (new tab) follows the
    // link, which opens the page with that image selected.
    $('#images-overview-list').on('click', 'a[data-id]', function(e) {
        if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) {
            return;
        }
        e.preventDefault();
        selectImage(parseInt($(this).data('id'), 10));
    });

    function selectImage(id) {
        if (!id) {
            return;
        }
        selectedId = id;
        $('#images-overview-list a[data-id]').each(function() {
            $(this).toggleClass('active', parseInt($(this).data('id'), 10) === id);
        });
        // The URL names the image, so a reload or a shared link opens it.
        if (window.history && window.history.replaceState) {
            window.history.replaceState(
                null,
                '',
                '?node=image&sub=overview&id=' + id
            );
        }
        loadPane(id);
    }

    // ---------------------------------------------------------------
    // SUMMARY PANE

    function loadPane(id) {
        var seq = ++paneSeq,
            pane = $('#images-overview-pane');
        $.ajax({
            url: '../management/index.php?node=image&sub=overviewPane&id=' + id,
            dataType: 'html',
            success: function(html) {
                if (seq !== paneSeq) {
                    return;
                }
                pane.html(html);
                loadImageOverview();
            },
            error: function() {
                if (seq !== paneSeq) {
                    return;
                }
                pane.html('<p class="text-danger">'
                    + $.escapeHtml(pageI18n.loadFail || '') + '</p>');
            }
        });
    }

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
                if (id === selectedId) {
                    renderImageOverview(d);
                }
            }
        });
    }

    loadList();
    if (selectedId) {
        loadPane(selectedId);
    }
    // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
    setInterval(loadImageOverview, PANE_POLL_MS);
})(jQuery);
