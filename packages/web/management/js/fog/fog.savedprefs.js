/**
 * "Saved for you" in the Preferences dialog (#3975).
 *
 * The dialog is in the page shell. Each time it opens, this file reads what
 * FOG remembers for the user from ?node=home&sub=savedprefs, and draws one
 * row for each choice. It reads the list again after each delete, so the
 * dialog shows what the server still holds.
 *
 * After a reset no table stores its layout until the page loads again
 * (fogLayoutsReset), and the page loads again when the dialog closes.
 */
(function($) {
  'use strict';

  var MODAL = '#prefsModal',
    LIST = '#savedPrefsList',
    URL = '../management/index.php?node=home&sub=savedprefs',
    // The controls of the dialog that a deleted key puts back.
    CONTROLS = {
      'display.language': '#langSelect',
      'display.timezone': '#tzSelect',
      'display.timeformat': '#timeFormatSelect'
    };

  var busy = false,
    // The number of the newest request. An older answer is dropped.
    newest = 0;

  function text(name) {
    return $('#savedPrefs').data(name);
  }

  function say(message, failed) {
    $(LIST).empty().append(
      $('<p></p>').addClass(failed ? 'text-danger' : 'text-body-secondary').text(message)
    );
    $('#savedPrefsReset').addClass('d-none');
  }

  function askAll(open) {
    $('#savedPrefsConfirm').toggleClass('d-none', !open);
    $('#savedPrefsReset').toggle(!open);
  }

  // Its own beforeSend keeps this request out of $.xhrPool: the dialog
  // outlives the page content.
  function read(done, failed) {
    $.ajax({
      url: URL,
      dataType: 'json',
      global: false,
      beforeSend: function() {},
      success: done,
      error: failed
    });
  }

  function load() {
    var mine = ++newest;
    read(function(saved) {
      if (mine === newest) {
        draw(saved);
      }
    }, function() {
      if (mine === newest) {
        say(text('failed'), true);
      }
    });
  }

  function button(label, onClick) {
    return $('<button type="button" class="btn btn-sm flex-shrink-0"></button>')
      .text(label)
      .on('click', onClick);
  }

  // Every text goes in with .text(): a key can hold anything.
  function row(group, entry, id) {
    var notice = group.id === 'notices';
    return $('<li class="list-group-item d-flex align-items-center gap-2"></li>')
      .append($('<div class="flex-grow-1 text-break"></div>')
        .append($('<div></div>').attr('id', id).text(entry.name))
        .append(entry.note ? $('<div class="small text-body-secondary"></div>').text(entry.note) : ''))
      .append(button(group.button, function() {
        if (notice) {
          remove(entry.keys, $.fogLoadNotices);
        } else {
          reset(function(aGroup, aRow) {
            return aGroup.id === group.id && aRow.id === entry.id;
          });
        }
      })
        .addClass(notice ? 'btn-success' : 'btn-warning')
        .attr({id: id + '-button', 'aria-labelledby': id + '-button ' + id}));
  }

  function draw(saved) {
    if (saved.empty) {
      say(text('empty'));
      return;
    }
    var list = $(LIST).empty();
    saved.groups.forEach(function(group) {
      var rows = $('<ul class="list-group mb-3"></ul>'),
        title = $('<div class="d-flex align-items-center gap-2 mb-1"></div>')
          .append($('<div class="flex-grow-1 fw-semibold"></div>').text(group.title));
      if (group.id === 'tables') {
        title.append(button(text('all'), function() {
          reset(function(aGroup) {
            return aGroup.id === group.id;
          }, true);
        }).addClass('btn-warning'));
      }
      group.rows.forEach(function(entry, at) {
        rows.append(row(group, entry, 'savedpref-' + group.id + '-' + at));
      });
      list.append(title, rows);
    });
    $('#savedPrefsReset').removeClass('d-none');
  }

  function setBusy(on) {
    busy = on;
    if (on) {
      // A list still on its way would draw buttons that work.
      newest++;
    }
    // Save loads the page again, and that would drop the deletes that wait.
    $('#savedPrefs button, #tzSave').prop('disabled', on);
  }

  function closed() {
    if (window.fogLayoutsReset && !busy) {
      $.reloadKeepingToasts();
    }
  }

  /**
   * Deletes keys, one request for each and one at a time. A delete that fails
   * does not stop the others; the first error shows.
   *
   * @param {Array}    keys the preference keys
   * @param {function} then runs after the last answer
   *
   * @return {void}
   */
  function remove(keys, then) {
    var failed = null;
    setBusy(true);
    (function next(at) {
      if (at < keys.length) {
        fogPrefDelete(keys[at], function(err) {
          failed = failed || err;
          if (!err && CONTROLS[keys[at]]) {
            $(CONTROLS[keys[at]]).val('');
          } else if (!err && keys[at] === 'display.theme') {
            fogApplyTheme('');
          }
          next(at + 1);
        });
        return;
      }
      if (failed) {
        $.notifyFromAPI(failed.responseJSON, failed);
      }
      then();
      setBusy(false);
      askAll(false);
      if (!$(MODAL).hasClass('show')) {
        closed();
        return;
      }
      // The button that was clicked goes away with its row.
      $('#savedPrefsTitle')[0].focus({preventScroll: true});
      load();
    })(0);
  }

  function forgetLayouts() {
    try {
      Object.keys(window.localStorage).forEach(function(key) {
        if (key.indexOf('dt.') === 0) {
          window.localStorage.removeItem(key);
        }
      });
    } catch (e) {}
  }

  /**
   * Resets preferences. From here on, no table stores its layout.
   *
   * A table can store its layout after the list was drawn. So the last write
   * lands first, and the keys come from a list that is read after it.
   *
   * @param {function} picks   receives a group and one of its rows, and says
   *                           whether to reset that row; null resets every
   *                           preference, also one that no row shows
   * @param {boolean}  layouts also remove every layout kept in this browser
   *
   * @return {void}
   */
  function reset(picks, layouts) {
    window.fogLayoutsReset = true;
    setBusy(true);
    fogPrefSettled(function() {
      read(function(saved) {
        var keys = picks ? [] : saved.keys;
        saved.groups.forEach(function(group) {
          group.rows.forEach(function(entry) {
            if (picks && picks(group, entry)) {
              keys = keys.concat(entry.keys);
            }
          });
        });
        remove(keys, layouts ? forgetLayouts : function() {});
      }, function(xhr) {
        setBusy(false);
        askAll(false);
        $.notifyFromAPI(xhr.responseJSON, xhr);
        if (!$(MODAL).hasClass('show')) {
          closed();
          return;
        }
        load();
      });
    });
  }

  $(function() {
    $(MODAL)
      .on('show.bs.modal', function() {
        if (busy) {
          return;
        }
        askAll(false);
        say(text('loading'));
        load();
      })
      .on('hidden.bs.modal', closed);
    $('#savedPrefsReset').on('click', function() {
      askAll(true);
      $('#savedPrefsCancel').trigger('focus');
    });
    $('#savedPrefsCancel').on('click', function() {
      askAll(false);
      $('#savedPrefsReset').trigger('focus');
    });
    $('#savedPrefsConfirmed').on('click', function() {
      reset(null, true);
    });
  });
})(jQuery);
