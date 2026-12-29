(function($) {
  var box = $('#recycleBin'),
    filter = $('#recycleBinType'),
    restore = $('#recycleBinRestore'),
    purge = $('#recycleBinPurge'),
    purgeModal = $('#recycleBinPurgeModal'),
    purgeConfirm = $('#confirmRecycleBinPurge'),
    purgeProgress = $('#recycleBinPurgeProgress'),
    page = '../management/index.php?node=',
    // The rows that the dialog asks about, and the run that deletes them.
    toPurge = [],
    purgeRun = null,
    // Whether the dialog closes, or waits for its fade to close.
    canceled = true,
    // Whether posts are still going out.
    busy = false,
    table;

  // A text of the page, in the user's language.
  function t(key) {
    return box.attr('data-' + key);
  }
  // The text for this number of items: key is 'restore', 'purge' or 'delete'.
  function counted(key, count) {
    return t(key + (count === 1 ? '-one' : '-many')).replace('%d', count);
  }
  function named(row) {
    return row.type + ' ' + row.name;
  }
  // The ticked rows, also the ones that a search or another page hides.
  function ticked() {
    return table.rows({selected: true}).data().toArray();
  }
  // The rows that this user may restore or purge. The server checks it again.
  function allowed(rows, action) {
    return rows.filter(function(row) { return row[action]; });
  }
  function syncButtons() {
    restore.prop('disabled', busy || !allowed(ticked(), 'restore').length);
    purge.prop('disabled', busy || !allowed(ticked(), 'purge').length);
    fogSyncActionBox(table);
  }
  // The search, the page and the ticks stay.
  function reload() {
    table.ajax.reload(null, false);
  }

  // The row's type picks its endpoint, not its node: a key sequence shares
  // the ipxe node with the menu items. The menu keeps its own endpoint. The
  // shared one reads the type from the saved entry (#3158), so every other
  // type goes there.
  function endpoint(row, action) {
    if (row.objectType === 'pxemenuoptions') {
      return page + 'ipxe&sub=recentlydeleted' + action;
    }
    return page + 'recyclebin&sub=recyclebin' + action;
  }

  // What a restore left out, so nothing disappears without a word. The server
  // sends every line already translated.
  function restoreNotes(row, answer) {
    var notes = (answer.skipped || []).concat(answer.defaultOff || []),
      plain;
    // A menu item has its note in the message, after "Restored <name>."
    if (row.objectType === 'pxemenuoptions') {
      plain = t('menu-restored').split('%s').join(row.name);
      if (answer.msg !== plain) {
        notes.push(answer.msg.indexOf(plain) === 0 ? answer.msg.slice(plain.length).trim() : answer.msg);
      }
    }
    return notes.map(function(note) { return row.name + ': ' + note; });
  }

  // Posts for the rows, one after the other: each type has its own permission,
  // and the server reads it from the one ID in the post. One message at the end
  // says what happened to all of them.
  //
  // action is 'restore' or 'purge'. progress is the element that counts. The
  // object it returns has stop(), and done() runs at the end.
  function run(action, rows, progress, done) {
    var failed = {},
      notes = [],
      gone = [],
      stopped = false,
      turn;

    function finish() {
      var lines = rows.filter(function(row) {
        return row.id in failed;
      }).map(function(row) {
        return named(row) + ': ' + failed[row.id];
      }).concat(notes);
      busy = false;
      done();
      $.notify(
        t('title'),
        [counted(action, gone.length)].concat(lines).join('\n'),
        lines.length ? 'warning' : 'success',
        lines.length > 0
      );
      // A refused row keeps its tick, for another try.
      table.rows(gone.map(function(row) { return '#' + row.id; })).deselect();
      syncButtons();
      reload();
    }
    function pass(todo) {
      var again = [],
        before = gone.length,
        answered = 0;
      function count() {
        progress.text(t('progress').replace('%1$d', answered).replace('%2$d', todo.length));
      }
      count();
      turn = $.postInTurn(function(row) {
        return endpoint(row, action);
      }, todo, function(row) {
        return {remitems: [row.id]};
      }, function(row, reason, answer, status) {
        answered++;
        count();
        // A success that cannot be read is no success.
        if (reason === '' && answer && answer.msg) {
          delete failed[row.id];
          gone.push(row);
          if (action === 'restore') {
            notes = notes.concat(restoreNotes(row, answer));
          }
          return;
        }
        failed[row.id] = reason || t('no-answer');
        if (status === 0) {
          stopped = true;
        } else if (action === 'restore' && (status === 400 || status === 409)) {
          again.push(row);
        }
      }, function(refused) {
        // After no answer, also the rows that were not sent.
        refused.forEach(function(item) {
          failed[item.row.id] = item.reason || t('no-answer');
        });
        // A row can need one that came back after it, such as its parent menu.
        if (!stopped && again.length && gone.length > before) {
          pass(again);
          return;
        }
        finish();
      }, true);
    }

    rows.forEach(function(row) {
      if (!row[action]) {
        failed[row.id] = t('not-allowed');
      }
    });
    busy = true;
    syncButtons();
    pass(allowed(rows, action));
    return {
      stop: function() {
        stopped = true;
        turn.stop();
      }
    };
  }

  table = $('#dataTable').registerTable(syncButtons, {
    order: [[2, 'desc']],
    rowId: 'id',
    ajax: {
      url: page + 'recyclebin&sub=recyclebinlist',
      type: 'post',
      data: function(data) {
        data.type = filter.val();
      }
    },
    columns: [
      $.escapedColumn('type'),
      $.escapedColumn('name'),
      $.escapedColumn('deletedAt'),
      $.escapedColumn('deletedBy'),
      $.escapedColumn('retention')
    ],
    // A phone shows the name first: the type alone does not say which item.
    columnDefs: [{responsivePriority: -1, targets: 1}]
  });

  filter.on('change', reload);
  restore.on('click', function() {
    var progress, stop, running, restoreRun;
    if (busy) {
      return;
    }
    progress = $('<span class="me-2" role="status"></span>');
    stop = $('<button type="button" class="btn btn-outline-secondary"></button>').text(t('stop'));
    running = $('<span class="float-start ms-3"></span>').append(progress, stop).insertAfter(restore);
    // Newest deletion first, so each item comes back into the state that it
    // left. The ID counts up, and deletedAt has whole seconds only.
    restoreRun = run('restore', ticked().sort(function(a, b) {
      return b.id - a.id;
    }), progress, function() {
      running.remove();
    });
    stop.on('click', function() {
      stop.prop('disabled', true);
      restoreRun.stop();
    });
  });
  purge.on('click', function() {
    var rows;
    toPurge = ticked();
    rows = allowed(toPurge, 'purge');
    function has(types) {
      return rows.some(function(row) { return types.indexOf(row.objectType) !== -1; });
    }
    $('#recycleBinPurgeList').empty().append(rows.map(function(row) {
      return $('<li></li>').text(named(row));
    }));
    $('#recycleBinPurgeScripts').toggleClass('d-none', !has(['storagegroup']));
    $('#recycleBinPurgeFiles').toggleClass('d-none', !has(['image', 'snapin']));
    purgeProgress.text('');
    purgeConfirm.text(counted('delete', rows.length));
    purgeModal.modal('show');
  });
  purgeConfirm.on('click', function() {
    // The keyboard can start a restore behind the dialog while it fades in.
    if (canceled || busy) {
      return;
    }
    purgeConfirm.prop('disabled', true);
    purgeRun = run('purge', toPurge, purgeProgress, function() {
      purgeRun = null;
      $.hideModal(purgeModal);
    });
  });
  // Cancel: the rows that are not asked for yet stay, and Confirm is off until
  // the dialog opens again.
  function cancel() {
    canceled = true;
    purgeConfirm.prop('disabled', true);
    if (purgeRun) {
      purgeRun.stop();
    }
  }
  purgeModal.on('show.bs.modal', function() {
    canceled = false;
    purgeConfirm.prop('disabled', false);
  }).on('hide.bs.modal', cancel).on('click', function(e) {
    // Bootstrap ignores a close while the dialog fades in, and fires no event.
    // A click beside the dialog counts only for a run: a double click on the
    // button that opens the dialog also lands there.
    if ($(e.target).closest('[data-bs-dismiss="modal"]').length || (e.target === this && purgeRun)) {
      cancel();
      $.hideModal(purgeModal);
    }
  });
  // On the document: the dialog has no focus while it fades in.
  $(document).off('keydown.recyclebin').on('keydown.recyclebin', function(e) {
    if (e.key === 'Escape' && !canceled) {
      cancel();
      $.hideModal(purgeModal);
    }
  });
})(jQuery);
