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
})(jQuery);
