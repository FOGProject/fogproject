(function($) {
  // Network DNS records (#2267). Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention on the DNS Records page.
  //
  // The rows come from sub=getnetdnsrecords as plain text, and column()
  // escapes them. The buttons below the table act on the ticked rows. Every
  // write goes to sub=netdnsrecords, and the server checks the permission, the
  // CSRF token and every value again.
  var url = '../management/index.php?node=network&sub=netdnsrecords',
    wrap = $('#dnsrecords'),
    modal = $('#dnsRecordModal'),
    delModal = $('#dnsRecordDeleteModal'),
    delList = $('#dnsRecordDeleteList'),
    delConfirm = $('#dnsRecordDeleteConfirm'),
    deleteBtn = $('#dnsRecordDelete'),
    editBtn = $('#dnsRecordEdit'),
    enableBtn = $('#dnsRecordEnable'),
    disableBtn = $('#dnsRecordDisable'),
    // The rows that Delete in the dialog asks for.
    toDelete = [],
    deleteRun = null,
    // Whether the posts for some rows are still going out.
    busy = false,
    table;

  function clearErrors() {
    modal.find('.is-invalid').removeClass('is-invalid');
    modal.find('.invalid-feedback').text('');
  }
  // The labels follow the type: a host has a name and two addresses, an alias
  // has an alias and a target, a forwarder has a domain and a DNS server. The
  // IPv6 address row has its own rule: only a host has one.
  function applyType() {
    var type = $('#dnsrecord-type').val();
    $('#dnsrecord-label-name').text(wrap.data('label-name-' + type));
    $('#dnsrecord-label-value').text(wrap.data('label-value-' + type));
  }
  function openForm(action, row) {
    clearErrors();
    $('#dnsrecord-action').val(action);
    $('#dnsrecord-id').val(row.id || 0);
    $('#dnsrecord-type').val(row.type || 'host');
    $('#dnsrecord-name').val(row.name || '');
    $('#dnsrecord-value').val(row.value || '');
    $('#dnsrecord-value6').val(row.value6 || '');
    // change runs applyType() and the fields' rules.
    $('#dnsrecord-type').trigger('change');
    modal.modal('show');
  }

  $('#dnsrecord-type').on('change', applyType);
  $('#dnsRecordAdd').on('click', function(e) {
    e.preventDefault();
    openForm('add', {});
  });

  // A column of plain text. opts: sort is the key of the row that holds the
  // sort value, empty is the text of an empty value, code puts it in <code>.
  function column(field, opts) {
    opts = $.extend({empty: '—'}, opts);
    return {
      data: field,
      type: 'string',
      render: function(d, t, row) {
        if (t === 'sort' || t === 'type') {
          return opts.sort ? row[opts.sort] : d;
        }
        var text = $.escapeHtml(d);
        if (text === '') {
          return opts.empty;
        }
        return opts.code && t === 'display' ? '<code>' + text + '</code>' : text;
      }
    };
  }
  // The ticked rows. With enabled, only the ones in that state.
  function ticked(enabled) {
    return table.rows(function(i, row) {
      return enabled === undefined || row.enabled === enabled;
    }, {selected: true}).data().toArray();
  }
  function syncButtons() {
    var count = ticked().length;
    deleteBtn.prop('disabled', busy || !count);
    editBtn.prop('disabled', count !== 1);
    enableBtn.prop('disabled', busy || !ticked(false).length);
    disableBtn.prop('disabled', busy || !ticked(true).length);
    fogSyncActionBox(table);
  }
  // The page number, the search text and the ticks stay.
  function reloadRows() {
    table.ajax.reload(function() {
      // The widths are fixed after the first draw. Measure again, so that a
      // new value does not break inside a word.
      fogReleaseColWidths(table.table().node());
      table.columns.adjust();
    }, false);
  }

  table = $('#dnsRecordsTable').registerTable(syncButtons, {
    select: wrap.data('can-edit') === 1 ? undefined : false,
    serverSide: false,
    responsive: false,
    scroller: false,
    rowId: 'id',
    order: [],
    ajax: {
      url: '../management/index.php?node=network&sub=getnetdnsrecords',
      type: 'get'
    },
    columns: [
      column('type'),
      column('name', {code: true}),
      column('target', {sort: 'targetSort'}),
      column('enabledText'),
      column('state'),
      column('message', {empty: ''})
    ]
  });

  editBtn.on('click', function(e) {
    e.preventDefault();
    openForm('edit', ticked()[0].edit);
  });

  deleteBtn.on('click', function(e) {
    e.preventDefault();
    // The last request of a run that was canceled can still be open.
    if (busy) {
      return;
    }
    toDelete = ticked();
    delList.empty().append($.map(toDelete, function(row) {
      return $('<li></li>').attr('data-id', row.id).text(row.name);
    }));
    delConfirm.prop('disabled', false);
    delModal.modal('show');
  });
  // A deleted row leaves the list, and a refused one stays with its reason.
  function showDeleted(row, reason) {
    var item = delList.children('[data-id="' + row.id + '"]');
    if (reason === '') {
      item.remove();
      return;
    }
    item.addClass('text-danger')
      .text(row.name + ': ' + (reason || wrap.data('no-answer')));
  }
  delConfirm.on('click', function(e) {
    e.preventDefault();
    busy = true;
    delConfirm.prop('disabled', true);
    syncButtons();
    deleteRun = $.postInTurn(url, toDelete, function(row) {
      return {action: 'delete', id: row.id};
    }, showDeleted, function(refused) {
      busy = false;
      // Delete asks again for these. A row that was not sent has no answer
      // that showed its reason.
      toDelete = $.map(refused, function(item) {
        showDeleted(item.row, item.reason);
        return item.row;
      });
      delConfirm.prop('disabled', false);
      if (!refused.length) {
        $.hideModal(delModal);
      }
      syncButtons();
      reloadRows();
    });
  });
  // Cancel: the rows that are not asked for yet stay.
  delModal.on('hide.bs.modal', function() {
    if (deleteRun) {
      deleteRun.stop();
    }
  });

  // Enable or disable the ticked rows that are in the other state.
  function toggle(enabled) {
    var before = ticked();
    busy = true;
    syncButtons();
    $.postInTurn(url, ticked(!enabled), function(row) {
      return {action: 'toggle', id: row.id, enabled: enabled ? 1 : 0};
    }, $.noop, function(refused) {
      var kept = $.map(refused, function(item) { return item.row.id; }),
        // The rows with no answer: no message of the server named them.
        silent = $.map(refused, function(item) {
          return item.reason === null ? item.row.name : null;
        });
      busy = false;
      if (silent.length) {
        $.notify(silent.join(', '), wrap.data('no-answer'), 'error');
      }
      // A refused row keeps its tick, for another try.
      table.rows($.map(before, function(row) {
        return kept.indexOf(row.id) === -1 ? '#' + row.id : null;
      })).deselect();
      syncButtons();
      reloadRows();
    });
  }
  enableBtn.on('click', function(e) {
    e.preventDefault();
    toggle(true);
  });
  disableBtn.on('click', function(e) {
    e.preventDefault();
    toggle(false);
  });
  $('#dnsRecordSave').on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    clearErrors();
    btn.prop('disabled', true);
    $.apiCall('post', url, $('#dnsrecord-form').serialize(), function(err, data) {
      btn.prop('disabled', false);
      if (!err) {
        $.hideModal(modal);
        reloadRows();
        return;
      }
      // apiCall has already shown the server's message. The fields get theirs.
      var errors = (data && data.errors) || {};
      $.each(errors, function(field, text) {
        $('#dnsrecord-' + field).addClass('is-invalid');
        modal.find('.invalid-feedback[data-field="' + field + '"]')
          .text(String(text));
      });
    });
  });
})(jQuery);
