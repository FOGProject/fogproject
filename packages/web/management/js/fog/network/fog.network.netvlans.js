(function($) {
  // VLANs (#2313). Auto-loaded by the js/fog/<node>/fog.<node>.<sub>.js
  // convention on the VLANs page, and on no other page.
  //
  // The rows come from sub=netvlans&list=1 as plain text, and column()
  // escapes them. The table loads them once, and again on Refresh. The poll
  // asks for the same list by itself. Every write goes to sub=netvlans, and
  // the server checks the permission, the CSRF token and every value again. A
  // write is a request: the root daemon applies it.
  var url = '../management/index.php?node=network&sub=netvlans',
    GRID = '#vlansTable',
    POLL_SECONDS = 3,
    POLL_TIMEOUT = 10000,
    modal = $('#vlanModal'),
    removeModal = $('#vlanRemoveModal'),
    removeBtn = $('#vlanRemove'),
    removeId = 0,
    removeName = '',
    // The line above the table for the change that waits for Confirm.
    line = $('#vlansWaiting'),
    confirmBtn = $('#vlanConfirm'),
    note = $('#vlansPollNote'),
    // The row of that change in the last good answer, or null.
    waiting = null,
    // Confirm is off while its post runs, and after a success until the next
    // good answer, which takes the line away.
    posting = false,
    confirmed = false,
    pending = false,
    // Whether a poll is open. Also until the first load of the table ends:
    // DataTables adds the rows of that load to the rows that are there.
    busy = true,
    poll = null,
    ticks = 0,
    // When the last good answer arrived. The seconds left count from here.
    arrived = 0,
    // Each request for the list has a number. An answer below newest is older
    // than what the page shows, or was asked for before the last change.
    asked = 0,
    newest = 0,
    tableAsk = 0,
    timer,
    table;

  // A user without network.vlan gets no table.
  if (!$(GRID).length) {
    return;
  }

  function secondsLeft(row) {
    return Math.max(0, row.left - Math.floor((Date.now() - arrived) / 1000));
  }
  // Writes a text only when it is another one, so that a screen reader does
  // not read the same line out again.
  function write(element, text) {
    if (element.text() !== text) {
      element.text(text);
    }
  }
  function showLine() {
    line.toggleClass('d-none', !waiting);
    write($('#vlansWaitingText'), waiting
      ? line.attr('data-' + waiting.action).replace('%s', function() { return waiting.name; })
      : '');
    write($('#vlansWaitingLeft'), waiting
      ? line.attr('data-left').replace('%d', secondsLeft(waiting))
      : '');
    confirmBtn.prop('disabled', posting || confirmed);
  }
  // Takes the state of the page from an answer of the list; null is a request
  // that failed. Returns whether the answer is good and not an old one.
  function take(ask, answer) {
    if (ask < newest) {
      pending = true;
      return false;
    }
    if (!answer || !answer.data) {
      pending = true;
      note.removeClass('d-none').text(line.attr('data-poll-error'));
      return false;
    }
    newest = ask;
    arrived = Date.now();
    pending = !!answer.pending;
    waiting = answer.data.filter(function(row) { return row.mayConfirm; })[0] || null;
    confirmed = false;
    note.addClass('d-none').text('');
    showLine();
    return true;
  }

  // A column of plain text. An empty value is a dash.
  function column(field, opts) {
    opts = opts || {};
    return {
      data: field,
      type: opts.type || 'string',
      render: function(d, t, row) {
        if (t === 'sort' || t === 'type') {
          return opts.sort ? row[opts.sort] : d;
        }
        return $.escapeHtml(d) || '—';
      }
    };
  }
  function ticked() {
    return table.rows({selected: true}).data().toArray();
  }
  // The server takes one change at a time, so Remove takes one row.
  function syncButtons() {
    var rows = ticked();
    removeBtn.prop('disabled', rows.length !== 1 || !rows[0].mayRemove);
    fogSyncActionBox(table);
  }
  // The new rows of a poll. The ticks, the page, the sort and the search stay.
  function fill(rows) {
    var ids = table.rows({selected: true}).ids(true).toArray();
    table.clear();
    table.rows.add(rows);
    table.rows(ids).select();
    table.draw(false);
    // The widths are fixed after the first draw. Measure again, so that a
    // new value does not break inside a word.
    fogReleaseColWidths(table.table().node());
    table.columns.adjust();
  }

  // The first load of the table and its Refresh.
  $(GRID).on('preXhr.dt', function() {
    asked++;
    tableAsk = asked;
  }).on('xhr.dt', function(e, settings, answer) {
    take(tableAsk, answer);
  }).one('xhr.dt', function() {
    busy = false;
  });
  table = $(GRID).registerTable(syncButtons, {
    serverSide: false,
    responsive: false,
    scroller: false,
    rowId: 'id',
    order: [],
    ajax: {
      url: url + '&list=1',
      type: 'get'
    },
    columns: [
      column('name'),
      column('parent'),
      column('vid', {type: 'num'}),
      column('address', {sort: 'addressSort'}),
      column('state'),
      column('message'),
      {
        data: 'left',
        type: 'num',
        render: function(d, t, row) {
          if (t === 'sort' || t === 'type') {
            return d;
          }
          if (d === null) {
            return '—';
          }
          // A search looks at the number and not at the markup.
          return t === 'display' ? '<span class="vlan-left">' + secondsLeft(row) + '</span>' : secondsLeft(row);
        }
      }
    ]
  });

  function refresh() {
    if (busy || !document.querySelector(GRID)) {
      return;
    }
    var ask = ++asked;
    busy = true;
    poll = $.ajax({
      url: url + '&list=1',
      type: 'GET',
      dataType: 'json',
      cache: false,
      // A change can cut the server off with no error. Without a limit the
      // open poll would then hold up the next ones, and the note.
      timeout: POLL_TIMEOUT,
      // No toast for a poll: the server may be unreachable on purpose.
      global: false,
      success: function(answer) {
        if (take(ask, answer)) {
          fill(answer.data);
        }
      },
      error: function() {
        take(ask, null);
      },
      complete: function() {
        busy = false;
        poll = null;
      }
    });
  }
  // After a change, only a list that is asked for from now on counts.
  function changed() {
    newest = asked + 1;
    pending = true;
    if (poll) {
      poll.abort();
    }
    refresh();
  }
  // One timer. It counts the seconds left down, and asks the server every
  // POLL_SECONDS while a row is not finished. doPageLoad() clears a
  // setInterval; the guard ends it too if the grid is gone.
  timer = setInterval(function() {
    if (!document.querySelector(GRID)) {
      clearInterval(timer);
      return;
    }
    table.rows().every(function() {
      var row = this.data();
      if (row.left !== null) {
        $(this.node()).find('.vlan-left').text(secondsLeft(row));
      }
    });
    showLine();
    ticks++;
    if (pending && ticks % POLL_SECONDS === 0) {
      refresh();
    }
  }, 1000);

  function clearErrors() {
    modal.find('.is-invalid').removeClass('is-invalid');
    modal.find('.invalid-feedback').text('');
    $('#vlan-error').addClass('d-none').text('');
  }
  $('#vlanAdd').on('click', function(e) {
    e.preventDefault();
    clearErrors();
    $('#vlan-form')[0].reset();
    modal.modal('show');
  });
  $('#vlanSave').on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    clearErrors();
    btn.prop('disabled', true);
    $.apiCall('post', url, $('#vlan-form').serialize(), function(err, data) {
      btn.prop('disabled', false);
      if (!err) {
        $.hideModal(modal);
        changed();
        return;
      }
      // apiCall has already shown the server's message. The fields get theirs.
      $.each((data && data.errors) || {}, function(field, text) {
        var input = $('#vlan-' + field);
        if (!input.length) {
          // A reason with no field of its own, such as another change.
          $('#vlan-error').removeClass('d-none').text(String(text));
          return;
        }
        input.addClass('is-invalid');
        modal.find('.invalid-feedback[data-field="' + field + '"]')
          .text(String(text));
      });
    });
  });

  // The dialog keeps the row that was ticked when it opened.
  removeBtn.on('click', function(e) {
    e.preventDefault();
    var row = ticked()[0];
    removeId = row.id;
    removeName = row.name;
    $('#vlan-remove-name').text(removeName);
    $('#vlan-typed').val('');
    $('#vlanRemoveConfirm').prop('disabled', true);
    $('#vlan-remove-error').addClass('d-none').text('');
    removeModal.modal('show');
  });
  // Remove stays disabled until the typed name is the interface name. The
  // server compares it again.
  $('#vlan-typed').on('input', function() {
    $('#vlanRemoveConfirm').prop('disabled', $(this).val() !== removeName);
  });
  $('#vlanRemoveConfirm').on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    btn.prop('disabled', true);
    $.apiCall('post', url, {
      action: 'remove',
      id: removeId,
      typed: $('#vlan-typed').val()
    }, function(err, data) {
      if (!err) {
        $.hideModal(removeModal);
        changed();
        return;
      }
      btn.prop('disabled', $('#vlan-typed').val() !== removeName);
      var texts = [];
      $.each((data && data.errors) || {}, function(field, text) {
        texts.push(String(text));
      });
      if (texts.length) {
        $('#vlan-remove-error').removeClass('d-none').text(texts.join(' '));
      }
    });
  });

  // Confirm is a new request. It reaches the server only if the administrator
  // can still reach it, which is what the server waits for.
  confirmBtn.on('click', function(e) {
    e.preventDefault();
    if (posting || confirmed || !waiting) {
      return;
    }
    posting = true;
    showLine();
    $.apiCall('post', url, {
      action: 'confirm',
      id: waiting.id
    }, function(err) {
      posting = false;
      confirmed = !err;
      showLine();
      changed();
    });
  });
})(jQuery);
