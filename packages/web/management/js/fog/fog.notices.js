/**
 * The notices above every page (#3974).
 *
 * The page shell has one empty container, #fog-notices, for a signed-in user.
 * This file fills it after a full page load. The Dashboard's own script calls
 * $.fogLoadNotices(true) each time the Dashboard opens, which checks again. A
 * link that opens another page leaves the container in place.
 *
 * The most serious notice is open. The others wait behind one button.
 *
 * The close button of a notice opens a menu: hide it for a week, or for good.
 * The choice goes to the user's preferences, and the server leaves the notice
 * out from then on (FOG\Util\Notices). The notice goes away only after the
 * choice is stored.
 */
(function($) {
  'use strict';

  var BAR = '#fog-notices',
    URL = '../management/index.php?node=home&sub=notices',
    WEEK = 7 * 24 * 60 * 60;

  var notices = [],
    expanded = false,
    // The server's clock minus the clock of this browser, in seconds.
    skew = 0,
    // The number of the newest request. An older answer is dropped.
    newest = 0,
    // What was hidden after the newest request started: its answer may still
    // hold those notices.
    justHidden = {};

  function now() {
    return Math.floor(Date.now() / 1000);
  }

  function load(fresh) {
    if (!$(BAR).length) {
      return;
    }
    var mine = ++newest;
    justHidden = {};
    $.ajax({
      url: URL + (fresh ? '&fresh=1' : ''),
      dataType: 'json',
      // Its own beforeSend keeps this request out of $.xhrPool, so a click on
      // a link does not abort it: the container outlives the page content.
      beforeSend: function() {},
      success: function(data) {
        if (mine !== newest || !data || !Array.isArray(data.notices)) {
          return;
        }
        skew = data.now - now();
        expanded = false;
        notices = data.notices.filter(function(notice) {
          return justHidden[notice.key] !== notice.stamp;
        });
        draw();
      }
    });
  }

  function hide(notice, until, forGood) {
    var value = JSON.stringify({stamp: notice.stamp, until: until});
    fogPrefStore('notice.' + notice.key, value, function(err) {
      if (err) {
        $.notifyFromAPI(err.responseJSON, err);
        return;
      }
      justHidden[notice.key] = notice.stamp;
      notices = notices.filter(function(other) {
        return other.key !== notice.key || other.stamp !== notice.stamp;
      });
      draw();
      if (forGood) {
        $.notify($(BAR).data('hidden'), $(BAR).data('again'), 'success');
      }
    });
  }

  function menuItem(label, onClick) {
    return $('<button type="button" class="dropdown-item"></button>')
      .text(label)
      .on('click', onClick);
  }

  // The line of names: a link for each, and the text after them.
  function nameLine(notice) {
    var line = $('<div></div>');
    notice.names.forEach(function(name, at) {
      line.append(at ? ', ' : '').append(
        $('<a class="callout-link fw-bold"></a>').attr('href', name.url).text(name.text)
      );
    });
    if (notice.more) {
      // A text node: .append() reads a string with markup as HTML.
      line.append(document.createTextNode(' ' + notice.more));
    }
    return line;
  }

  // Every text goes in as text: a plugin may add a notice.
  function build(notice) {
    var bar = $(BAR),
      body = $('<div class="flex-grow-1 text-break"></div>')
        .append($('<h4></h4>').text(notice.title))
        .append(notice.names && notice.names.length ? nameLine(notice) : null)
        .append($('<span></span>').text(notice.text)),
      menu = $('<div class="dropdown-menu dropdown-menu-end"></div>')
        .append(menuItem(bar.data('week'), function() {
          hide(notice, now() + skew + WEEK, false);
        }))
        .append(menuItem(bar.data('forever'), function() {
          hide(notice, null, true);
        })),
      close = $('<button type="button" class="btn-close" data-bs-toggle="dropdown" aria-expanded="false"></button>')
        .attr('aria-label', bar.data('close'));
    if (notice.link) {
      body.append(' ').append(
        $('<a class="callout-link"></a>').attr('href', notice.link.url).text(notice.link.text)
      );
    }
    return $('<div class="callout d-flex gap-3"></div>')
      .addClass('callout-' + notice.level)
      .append(body)
      .append($('<div class="dropdown"></div>').append(close).append(menu));
  }

  function draw() {
    var bar = $(BAR).empty(),
      shown = expanded ? notices : notices.slice(0, 1),
      waiting = notices.length - shown.length;
    if (!notices.length) {
      return;
    }
    var inner = $('<div class="pt-3 px-2"></div>').appendTo(bar);
    shown.forEach(function(notice) {
      inner.append(build(notice));
    });
    if (waiting) {
      $('<button type="button" class="btn btn-sm btn-outline-secondary"></button>')
        .text(String(bar.data('more')).replace('%d', waiting))
        .on('click', function() {
          expanded = true;
          draw();
        })
        .appendTo(inner);
    }
  }

  $.fogLoadNotices = load;

  // The Dashboard's script runs before this and has sent its own request.
  $(function() {
    if (!newest) {
      load(false);
    }
  });
})(jQuery);
