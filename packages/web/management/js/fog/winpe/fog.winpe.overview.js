/**
 * WinPE Boot Media -> Overview (#3842).
 *
 * The left list comes from ?node=winpe&sub=getOverviewMedia. A click loads
 * that media's summary (?node=winpe&sub=overviewPane&id=N) into the right
 * pane. The list, the search, the selection and the pane load are shared
 * (fog.overview.js). This file keeps the pane current from
 * ?node=winpe&sub=getOverview&id=N, which holds the same HTML, escaped by the
 * server. The card "WIM imaging readiness" is setupWimReadiness() in
 * fog.common.js.
 */
(function($) {
    var ROOT = '#winpe-media-overview',
        CARD = '#winpe-overview-card',
        PANE_POLL_MS = 10000;

    // The HTML as the browser writes it, to compare it with the pane.
    function normalized(html) {
        return $('<div>').html(html).html();
    }

    function loadWinpeOverview() {
        // doPageLoad() clears the interval, but a request in flight can land
        // after the page is gone. Poll only the media whose pane is shown.
        var card = document.querySelector(CARD);
        if (!card) {
            return;
        }
        var id = parseInt(card.getAttribute('data-media-id'), 10);

        function draw(html) {
            var shown = $(CARD);
            // Dropped when the user has moved to another media.
            if (id !== overview.selectedId() || !shown.length) {
                return;
            }
            // The same pane stays, so a selected SHA-256 stays selected.
            if (normalized(html) !== shown[0].outerHTML) {
                shown.replaceWith(html);
            }
        }
        $.ajax({
            url: '../management/index.php?node=winpe&sub=getOverview&id=' + id,
            dataType: 'json',
            success: function(d) {
                draw(d.content);
            },
            error: function(xhr) {
                // Deleted while its pane was open. With no card left, the
                // poll stops. After any other error the last pane stays.
                if (xhr.status === 404) {
                    draw('<p class="text-danger">'
                        + $.escapeHtml(($(ROOT).data('i18n') || {}).gone || '')
                        + '</p>');
                }
            }
        });
    }

    var overview = $.fogOverview({root: ROOT});
    // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
    setInterval(loadWinpeOverview, PANE_POLL_MS);
})(jQuery);
