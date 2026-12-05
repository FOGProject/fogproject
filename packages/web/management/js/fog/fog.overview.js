/**
 * The list and pane loader shared by the Overview pages (Groups, Images, ...).
 *
 * FOGPageRender::renderOverviewShell() draws the shell: a root div
 * `#<slug>-overview` with the list, search box and pane inside it. The root's
 * data-node, data-list-sub, data-items-key, data-badge-key, data-selected and
 * data-i18n say which page it is. $.fogOverview(opts) does what every
 * Overview page needs: it fills the list, debounces the search, selects on a
 * click, keeps the URL on the selected item and loads the item's summary
 * (?node=<node>&sub=overviewPane&id=N) into the pane.
 *
 * Each page keeps its own pane code and its own poll. It passes onPane(id),
 * called after a pane's HTML is inserted, and uses the returned selectedId()
 * to drop a poll response for an item the user has since left.
 *
 *   var overview = $.fogOverview({
 *       root: '#images-overview',
 *       onPane: function(id) { ... },
 *       beforePane: function() { ... }  // optional
 *   });
 *
 * beforePane() runs before the pane HTML is replaced, on success and on error.
 * All text comes from PHP (data-i18n), so it is translated there.
 */
(function($) {
    var SEARCH_DEBOUNCE_MS = 250;

    $.fogOverview = function(opts) {
        var root = $(opts.root);
        // Not on this page: nothing to load, and no item is selected. Only a
        // page script calls this, but this file loads on every page, so
        // the stub keeps a stray call harmless.
        if (!root.length) {
            return {
                selectedId: function() {
                    return 0;
                }
            };
        }
        var prefix = root.attr('id'),
            node = root.attr('data-node'),
            listSub = root.attr('data-list-sub'),
            itemsKey = root.attr('data-items-key'),
            badgeKey = root.attr('data-badge-key'),
            selectedId = parseInt(root.data('selected'), 10) || 0,
            pageI18n = root.data('i18n') || {},
            searchTimer = null,
            // Only the first list load scrolls to the selected item.
            firstList = true,
            // A response for an item the user has since left is dropped.
            paneSeq = 0;

        // -----------------------------------------------------------
        // LIST

        function renderList(data) {
            var list = $('#' + prefix + '-list'),
                items = (data && data[itemsKey]) || [];
            if (!items.length) {
                list.html('<p class="text-muted small mb-0">'
                    + $.escapeHtml(pageI18n.noItems || '') + '</p>');
            } else {
                list.html($.map(items, function(item) {
                    var id = parseInt(item.id, 10);
                    return '<a href="?node=' + node + '&sub=overview&id=' + id + '" '
                        + 'class="list-group-item list-group-item-action d-flex '
                        + 'justify-content-between align-items-center'
                        + (id === selectedId ? ' active' : '') + '" '
                        + 'data-id="' + id + '">'
                        + '<span class="text-truncate">' + $.escapeHtml(item.name) + '</span>'
                        + '<span class="badge text-bg-secondary rounded-pill">'
                        + (parseInt(item[badgeKey], 10) || 0) + '</span></a>';
                }).join(''));
            }
            // The list scrolls. A page opened with ?id=N can select an item
            // far down it, so the first load brings that item to the middle
            // of the list. A search result starts at the top, so its first
            // matches are in view. Only the list scrolls, not the page.
            var active = firstList && list.find('a.active')[0];
            firstList = false;
            list.scrollTop(active
                ? active.offsetTop - (list.innerHeight() - active.offsetHeight) / 2
                : 0);
            $('#' + prefix + '-more').text(
                data && data.more
                    ? String(pageI18n.more || '').replace('%d', items.length)
                    : ''
            );
        }

        function loadList() {
            $.ajax({
                url: '../management/index.php?node=' + node + '&sub=' + listSub,
                data: {search: $('#' + prefix + '-search').val() || ''},
                dataType: 'json',
                success: renderList
            });
        }

        $('#' + prefix + '-search').on('input', function() {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(loadList, SEARCH_DEBOUNCE_MS);
        });

        // A plain click selects in place. A modified click (new tab) follows
        // the link, which opens the page with that item selected.
        $('#' + prefix + '-list').on('click', 'a[data-id]', function(e) {
            if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) {
                return;
            }
            e.preventDefault();
            selectItem(parseInt($(this).data('id'), 10));
        });

        function selectItem(id) {
            if (!id) {
                return;
            }
            selectedId = id;
            $('#' + prefix + '-list a[data-id]').each(function() {
                $(this).toggleClass('active', parseInt($(this).data('id'), 10) === id);
            });
            // The URL names the item, so a reload or a shared link opens it.
            if (window.history && window.history.replaceState) {
                window.history.replaceState(
                    null,
                    '',
                    '?node=' + node + '&sub=overview&id=' + id
                );
            }
            loadPane(id);
        }

        // -----------------------------------------------------------
        // SUMMARY PANE

        function loadPane(id) {
            var seq = ++paneSeq,
                pane = $('#' + prefix + '-pane');
            // Both answers replace the pane the same way: drop a stale one,
            // let the page tear down the old pane, then swap the markup.
            // Returns false for a stale answer.
            function replacePane(html) {
                if (seq !== paneSeq) {
                    return false;
                }
                if (opts.beforePane) {
                    opts.beforePane();
                }
                pane.html(html);
                return true;
            }
            $.ajax({
                url: '../management/index.php?node=' + node
                    + '&sub=overviewPane&id=' + id,
                dataType: 'html',
                success: function(html) {
                    if (replacePane(html) && opts.onPane) {
                        opts.onPane(id);
                    }
                },
                error: function() {
                    replacePane('<p class="text-danger">'
                        + $.escapeHtml(pageI18n.loadFail || '') + '</p>');
                }
            });
        }

        loadList();
        if (selectedId) {
            loadPane(selectedId);
        }

        return {
            selectedId: function() {
                return selectedId;
            }
        };
    };

    // Sets the text of a stat tile.
    $.fogOverview.setTile = function(id, text) {
        $('#' + id).text(text);
    };

    // The stacking order and colors of the imaging runs chart: the kind keys
    // of ImagingStats::KINDS. The Images, Storage Group and Storage Node
    // Overviews draw the same chart, so they share this map.
    $.fogOverview.IMAGING_KIND_CLASS = {
        deploy: 'bg-primary',
        capture: 'bg-success',
        multicast: 'bg-info',
        other: 'bg-secondary'
    };

    // A byte count in binary units, for example "1.50 GiB". The storage
    // Overview pages show a node's disk with it.
    $.fogOverview.humanBytes = function(v) {
        var units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB', 'EiB'],
            i = 0;
        v = parseFloat(v) || 0;
        while (v >= 1024 && i < units.length - 1) {
            v /= 1024;
            i++;
        }
        return v.toFixed(i ? 2 : 0) + ' ' + units[i];
    };

    // One bar per day, stacked by kind, with a hover tooltip and a legend of
    // totals. Heights are a share of the busiest day. The kinds are the
    // server's: [{key, label, total, data: [[date, count], ...]}], each with
    // the same days. kindClass maps a kind key to the bar's CSS class.
    // i18n.noActivity is shown when no day has a run.
    $.fogOverview.renderStackedChart = function(
        chartSel,
        legendSel,
        kinds,
        kindClass,
        i18n
    ) {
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
            legend.push('<span class="badge ' + (kindClass[k.key] || 'bg-secondary')
                + '">&nbsp;</span> ' + $.escapeHtml(k.label) + ' '
                + (parseInt(k.total, 10) || 0));
        });
        var chart = $(chartSel);
        // Pick another item while a tooltip is open, and the old bar goes.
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
                    bars += '<div class="' + (kindClass[p.key] || 'bg-secondary')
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
        $(legendSel).html(legend.join(' &nbsp; '));
    };
})(jQuery);
