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
 * Optional, all off unless the page asks for them:
 *   - data-id-param on the root names the query parameter that carries the
 *     item (default `id`), used in every link, the replaceState URL and the
 *     pane request.
 *   - Filter selects (select[data-filter-name]) drawn by the shell. Their
 *     non-zero values go with the list and pane requests as `<name>=<value>`,
 *     into the list links and the URL. A change reloads the list and pane.
 *   - An item may carry `kind` (added as &kind= to its link, the URL and the
 *     pane request; selection matches id and kind) and `badgeClass` (one of
 *     text-bg-danger, text-bg-warning, text-bg-secondary; with the badge
 *     value 0 no badge shows).
 * The returned object has selectedId(), selectedKind() and filters(). After the
 * page changed an item, reload() loads the list and the open pane again, and
 * select(id, kind) opens that item and loads the list again. When the item is not
 * in the list, select() first clears the search and the filters that can hide it.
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
    var SEARCH_DEBOUNCE_MS = 250,
        LIST_POLL_MS = 10000;

    $.fogOverview = function(opts) {
        var root = $(opts.root);
        // Not on this page: nothing to load, and no item is selected. Only a
        // page script calls this, but this file loads on every page, so
        // the stub keeps a stray call harmless.
        if (!root.length) {
            return {
                selectedId: function() {
                    return 0;
                },
                selectedKind: function() {
                    return '';
                },
                filters: function() {
                    return {};
                },
                reload: function() {},
                select: function() {}
            };
        }
        var prefix = root.attr('id'),
            node = root.attr('data-node'),
            listSub = root.attr('data-list-sub'),
            itemsKey = root.attr('data-items-key'),
            badgeKey = root.attr('data-badge-key'),
            // The query parameter that carries the selected item. A page whose
            // controller reads `id` itself (Storage Sync) names another.
            idParam = root.attr('data-id-param') || 'id',
            selectedId = parseInt(root.data('selected'), 10) || 0,
            // The selected item's kind, for a list that mixes kinds whose ids
            // overlap. Empty for a page whose items carry no kind.
            selectedKind = '',
            pageI18n = root.data('i18n') || {},
            searchTimer = null,
            // Only the first list load scrolls to the selected item.
            firstList = true,
            // A response for an item the user has since left is dropped.
            paneSeq = 0,
            listSeq = 0,
            // The last list answer drawn. A poll that brings the same answer
            // does not redraw, so the focus and the hover in the list stay.
            lastList = '',
            // The only badge classes an item may ask for.
            BADGE_CLASSES = ['text-bg-danger', 'text-bg-warning', 'text-bg-secondary'];

        // -----------------------------------------------------------
        // FILTERS AND URLS

        // The filter selects the shell drew, if any.
        function filterSelects() {
            return root.find('select[data-filter-name]');
        }

        // The non-zero filter values, {name: value}.
        function filterValues() {
            var out = {};
            filterSelects().each(function() {
                var v = parseInt($(this).val(), 10) || 0;
                if (v) {
                    out[$(this).attr('data-filter-name')] = v;
                }
            });
            return out;
        }

        // "&name=value" for every non-zero filter, and for the kind.
        function extraQuery(kind) {
            var q = '';
            if (kind) {
                q += '&kind=' + encodeURIComponent(kind);
            }
            $.each(filterValues(), function(name, v) {
                q += '&' + encodeURIComponent(name) + '=' + v;
            });
            return q;
        }

        // The page URL that opens an item, with the filters in it.
        function itemUrl(id, kind) {
            return '?node=' + node + '&sub=overview&' + idParam + '=' + id
                + extraQuery(kind);
        }

        // A page opened from a link carries its filters and kind in the URL.
        // The shell draws the selects at "All", so set them from it.
        (function readUrl() {
            var q = new URLSearchParams(window.location.search);
            filterSelects().each(function() {
                var v = q.get($(this).attr('data-filter-name'));
                if (v !== null && $(this).find('option[value="' + (parseInt(v, 10) || 0) + '"]').length) {
                    $(this).val(String(parseInt(v, 10) || 0));
                }
            });
            if (selectedId) {
                // No kind in the URL: the page's default (data-default-kind).
                selectedKind = q.get('kind')
                    || String(root.data('default-kind') || '');
            }
        })();

        // -----------------------------------------------------------
        // LIST

        // refresh: a poll redraw keeps the scroll position.
        function renderList(data, refresh) {
            var list = $('#' + prefix + '-list'),
                keepTop = refresh ? list.scrollTop() : 0,
                items = (data && data[itemsKey]) || [];
            if (!items.length) {
                list.html('<p class="text-muted small mb-0">'
                    + $.escapeHtml(pageI18n.noItems || '') + '</p>');
            } else {
                list.html($.map(items, function(item) {
                    var id = parseInt(item.id, 10),
                        kind = item.kind ? String(item.kind) : '',
                        value = parseInt(item[badgeKey], 10) || 0,
                        hasClass = !!item.badgeClass,
                        badgeClass = $.inArray(item.badgeClass, BADGE_CLASSES) >= 0
                            ? item.badgeClass
                            : 'text-bg-secondary',
                        // An item that asks for a badge class shows no badge
                        // at 0. An item that does not asks for nothing and
                        // keeps its 0.
                        badge = (hasClass && !value)
                            ? ''
                            : '<span class="badge ' + badgeClass
                                + ' rounded-pill">' + value + '</span>';
                    return '<a href="' + itemUrl(id, kind) + '" '
                        + 'class="list-group-item list-group-item-action d-flex '
                        + 'justify-content-between align-items-center'
                        + (id === selectedId && kind === selectedKind ? ' active' : '') + '" '
                        + 'data-id="' + id + '"'
                        + (kind ? ' data-kind="' + $.escapeHtml(kind) + '"' : '') + '>'
                        + '<span class="text-truncate">' + $.escapeHtml(item.name) + '</span>'
                        + badge + '</a>';
                }).join(''));
            }
            // The list scrolls. A page opened with ?id=N can select an item
            // far down it, so the first load brings that item to the middle
            // of the list. A search result starts at the top, so its first
            // matches are in view. Only the list scrolls, not the page.
            var active = firstList && list.find('a.active')[0];
            firstList = false;
            list.scrollTop(refresh
                ? keepTop
                : (active
                    ? active.offsetTop - (list.innerHeight() - active.offsetHeight) / 2
                    : 0));
            $('#' + prefix + '-more').text(
                data && data.more
                    ? String(pageI18n.more || '').replace('%d', items.length)
                    : ''
            );
        }

        function loadList(refresh) {
            var seq = ++listSeq;
            // A search or filter load must draw. A poll can overtake it and
            // drop its answer, so the poll must not skip as "unchanged".
            if (refresh !== true) {
                lastList = '';
            }
            $.ajax({
                url: '../management/index.php?node=' + node + '&sub=' + listSub,
                data: $.extend(
                    {search: $('#' + prefix + '-search').val() || ''},
                    filterValues()
                ),
                dataType: 'json',
                success: function(data) {
                    // Drop an answer a newer request has overtaken.
                    if (seq !== listSeq) {
                        return;
                    }
                    var json = JSON.stringify(data);
                    if (refresh === true && json === lastList) {
                        return;
                    }
                    lastList = json;
                    renderList(data, refresh === true);
                }
            });
        }

        $('#' + prefix + '-search').on('input', function() {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(function() {
                loadList();
            }, SEARCH_DEBOUNCE_MS);
        });

        // A filter change reloads the list and the open pane, and moves the
        // filters into the URL.
        root.on('change', 'select[data-filter-name]', function() {
            loadList();
            if (selectedId) {
                writeUrl();
                loadPane(selectedId);
            }
        });

        // A plain click selects in place. A modified click (new tab) follows
        // the link, which opens the page with that item selected.
        $('#' + prefix + '-list').on('click', 'a[data-id]', function(e) {
            if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) {
                return;
            }
            e.preventDefault();
            selectItem(
                parseInt($(this).data('id'), 10),
                $(this).attr('data-kind') || ''
            );
        });

        // The URL names the item and the filters, so a reload or a shared
        // link opens the same view.
        function writeUrl() {
            if (window.history && window.history.replaceState) {
                window.history.replaceState(
                    null,
                    '',
                    itemUrl(selectedId, selectedKind) + window.location.hash
                );
            }
        }

        function selectItem(id, kind) {
            if (!id) {
                return;
            }
            selectedId = id;
            selectedKind = kind || '';
            $('#' + prefix + '-list a[data-id]').each(function() {
                $(this).toggleClass(
                    'active',
                    parseInt($(this).data('id'), 10) === id
                        && ($(this).attr('data-kind') || '') === selectedKind
                );
            });
            writeUrl();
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
                    + '&sub=overviewPane&' + idParam + '=' + id
                    + extraQuery(selectedKind),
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

        // Keep the list's badges current. The redraw uses the same search and
        // filters and keeps the scroll position and the selection. A
        // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
        setInterval(function() {
            if (document.hidden) {
                return;
            }
            loadList(true);
        }, LIST_POLL_MS);

        return {
            selectedId: function() {
                return selectedId;
            },
            selectedKind: function() {
                return selectedKind;
            },
            filters: filterValues,
            // loadList(true) keeps the scroll position of the list.
            reload: function() {
                loadList(true);
                if (selectedId) {
                    loadPane(selectedId);
                }
            },
            select: function(id, kind) {
                var shown = $('#' + prefix + '-list a[data-id="' + id + '"]').filter(function() {
                    return ($(this).attr('data-kind') || '') === (kind || '');
                });
                if (!shown.length) {
                    $('#' + prefix + '-search').val('');
                    filterSelects().val('0');
                }
                selectItem(id, kind);
                loadList(true);
            }
        };
    };

    // Sets the text of a stat tile.
    $.fogOverview.setTile = function(id, text) {
        $('#' + id).text(text);
    };

    // The stacking order and colors of the imaging runs chart: the kind keys
    // of ImagingStats::KINDS. The Images, Storage Group and Storage Node
    // Overviews and the Dashboard "Imaging Over the last" chart all read
    // this one map, so the two charts cannot drift apart again (#2503).
    // The hex values are the Dashboard's AdminLTE palette (#2371).
    $.fogOverview.IMAGING_KIND_COLORS = {
        deploy: '#3c8dbc',
        capture: '#00a65a',
        multicast: '#f39c12',
        other: '#999999'
    };

    // The date row under a stacked chart: one cell per day, oldest first,
    // with the bar columns' width and margin so each date sits under its
    // bar. The newest day and every 5th day back from it get a short label
    // ("Dec 7"); the rest stay empty so 30 labels do not overlap. dates are
    // 'Y-m-d' strings. Returns '' for no days.
    $.fogOverview.dateRowHtml = function(dates) {
        if (!dates || !dates.length) {
            return '';
        }
        var last = dates.length - 1;
        return '<div class="d-flex fog-chart-dates">'
            + $.map(dates, function(date, i) {
                var label = '';
                if ((last - i) % 5 === 0) {
                    // A local date. new Date('Y-m-d') reads the string as
                    // UTC, which shows the day before west of UTC.
                    var p = String(date).split('-');
                    label = '<span class="text-nowrap">' + $.escapeHtml(
                        new Date(p[0], p[1] - 1, p[2]).toLocaleDateString(
                            undefined,
                            {month: 'short', day: 'numeric'}
                        )
                    ) + '</span>';
                }
                // The bar columns are flex-fill, but that class is
                // "flex:1 1 auto!important": a cell with a label would
                // start from its text width and shift off its bar. A zero
                // basis keeps every cell the bar's width, and the centered
                // label overflows both sides of its narrow cell evenly.
                return '<div class="d-flex justify-content-center small '
                    + 'text-muted" style="flex:1 1 0;min-width:0;margin:0 1px;">'
                    + label + '</div>';
            }).join('')
            + '</div>';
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
    // the same days. kindColor maps a kind key to a CSS color string for its
    // bar segment and legend badge; a key with no entry uses
    // var(--bs-secondary). i18n.noActivity is shown when no day has a run.
    // A row of dates goes after the chart div, as a sibling: the chart div
    // is a flex row, so a row inside it would be one more column.
    $.fogOverview.renderStackedChart = function(
        chartSel,
        legendSel,
        kinds,
        kindColor,
        i18n
    ) {
        function bg(key) {
            return 'background-color:' + (kindColor[key] || 'var(--bs-secondary)')
                + ';';
        }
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
            legend.push('<span class="badge" style="' + bg(k.key)
                + '">&nbsp;</span> ' + $.escapeHtml(k.label) + ' '
                + (parseInt(k.total, 10) || 0));
        });
        var chart = $(chartSel);
        // Pick another item while a tooltip is open, and the old bar goes.
        // Dispose first, or its tooltip stays on the page.
        if ($.fn.tooltip) {
            chart.find('[data-bs-toggle="tooltip"]').tooltip('dispose');
        }
        // The snapin pane redraws every 10 seconds: drop the old date row
        // first, so there is never more than one, and none with no activity.
        chart.next('.fog-chart-dates').remove();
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
                    bars += '<div style="' + bg(p.key) + 'height:'
                        + Math.round((p.n / peak) * 100) + '%;"></div>';
                });
                // flex-fill: the 30 columns share the width. dateRowHtml()
                // repeats the margin:0 1px, so change both or the dates
                // drift off their bars.
                return '<div class="d-flex flex-column justify-content-end flex-fill '
                    + 'h-100" style="margin:0 1px;" data-bs-toggle="tooltip" '
                    + 'data-bs-html="true" title="'
                    + $.escapeHtml(lines.join('<br>')) + '">'
                    + bars + '</div>';
            }).join(''));
            chart.after($.fogOverview.dateRowHtml($.map(days, function(day) {
                return day.date;
            })));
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
    // Whether DataTables has built the table. ready() is not the test for
    // that: on a server-side grid it stays false when the first request fails.
    function gridIsBuilt(table) {
        return table.settings()[0].bInitialised;
    }
    // Reloads a pane grid. registerTable() builds the table only after the
    // saved layout loads, and a reload before that throws, so wait then.
    $.fogOverview.reloadGrid = function(table, done) {
        // draw('page') sends the same request as ajax.reload(done, false). But
        // that one counts as a new sort, so a list that scrolls went to its top.
        function reload() {
            if (done) {
                table.one('draw', done);
            }
            table.draw('page');
        }
        if (gridIsBuilt(table)) {
            reload();
            return;
        }
        table.ready(reload);
    };
    // Tears down a pane grid before its markup goes. destroy() throws on a
    // table that is not built yet, and an answer that comes after it throws
    // too, so wait for the open request. Replacing the pane removes the event
    // handlers of its nodes: take the grid out of the pane first. The whole
    // wrapper goes, if there is one: DataTables still lays it out.
    $.fogOverview.destroyGrid = function(table) {
        function isBusy() {
            var request = table.settings()[0].jqXHR;
            return !gridIsBuilt(table) || (request && request.readyState !== 4);
        }
        if (!isBusy()) {
            table.destroy();
            return;
        }
        $(table.table().container() || table.table().node()).detach();
        // xhr fires before the rows are drawn, for a failed request too.
        table.on('xhr', function() {
            setTimeout(function() {
                if (!isBusy()) {
                    table.destroy();
                }
            }, 0);
        });
    };
    // A grid inside an Overview pane. The pane owns its lifetime and reloads
    // it with reloadGrid() on its usual refresh. The pane holds several cards
    // and scrolls by itself, so each grid keeps its start height.
    $.fogOverview.registerGrid = function(selector, node, sub, id, options) {
        return $(selector).registerTable(null, $.extend({
            scrollFixed: true,
            scrollHeight: '40vh',
            select: false,
            serverSide: true,
            processing: true,
            ajax: {
                url: '../management/index.php?node=' + node + '&sub=' + sub
                    + (id ? '&id=' + encodeURIComponent(id) : ''),
                type: 'POST'
            }
        }, options));
    };
})(jQuery);
