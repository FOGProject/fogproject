(function($) {
  // Network reservations (#2267 phase 4b). Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention on the Reservations page.
  // Page::__construct() also loads it on the DHCP Leases page, because the
  // Reserve button on a lease row opens the reservation form there. Every
  // handler below is a no-op on a page that lacks its elements.
  //
  // The rows come from sub=getnetreservations as plain text, and column()
  // escapes them; only the FOG host is HTML, escaped by the server. The
  // buttons below the table act on the ticked rows. Every write goes to
  // sub=netreservations, and the server checks the permission, the CSRF token
  // and every value again.
  var url = '../management/index.php?node=network&sub=netreservations',
    wrap = $('#reservations'),
    modal = $('#reservationModal'),
    delModal = $('#reservationDeleteModal'),
    delList = $('#reservationDeleteList'),
    delConfirm = $('#reservationDeleteConfirm'),
    deleteBtn = $('#reservationDelete'),
    editBtn = $('#reservationEdit'),
    enableBtn = $('#reservationEnable'),
    disableBtn = $('#reservationDisable'),
    // The rows that Delete in the dialog asks for.
    toDelete = [],
    deleteRun = null,
    // Whether the posts for some rows are still going out.
    busy = false,
    // null on the DHCP Leases page, which has no Reservations table.
    table = null;

  function clearErrors() {
    modal.find('.is-invalid').removeClass('is-invalid');
    modal.find('.invalid-feedback').text('');
  }
  function openForm(action, row) {
    clearErrors();
    $('#reservation-action').val(action);
    $('#reservation-id').val(row.id || 0);
    $('#reservation-family').val(row.family || 'v4');
    $('#reservation-client').val(row.client || '');
    $('#reservation-address').val(row.address || '');
    $('#reservation-hostname').val(row.hostname || '');
    // Only Reserve on a lease sets the note: its address was moved out of
    // the ISC pool (NetworkReservations::suggestV4()).
    $('#reservation-address-note').toggleClass('d-none', !row.addressMoved);
    modal.modal('show');
  }

  $('#reservationAdd').on('click', function(e) {
    e.preventDefault();
    openForm('add', {});
  });

  // A column of plain text. opts: sort is the key of the row that holds the
  // sort value, empty is the text of an empty value, code puts it in <code>.
  // lh-1: the line box of a <code> makes the row a fraction of a pixel higher,
  // and infinite scroll, which counts whole pixels, then cuts the last row off.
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
        return opts.code && t === 'display' ? '<code class="lh-1">' + text + '</code>' : text;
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
  // The place in the list, the search text and the ticks stay. The DHCP Leases
  // page has no reservations to load, so it loads again as a whole.
  function reloadRows() {
    if (table) {
      table.ajax.reload(function() {
        // The widths are fixed after the first draw. Measure again, so that a
        // new value does not break inside a word.
        fogReleaseColWidths(table.table().node());
        table.columns.adjust();
      }, false);
      return;
    }
    $.reloadKeepingToasts();
  }

  if ($('#reservationsTable').length) {
    table = $('#reservationsTable').registerTable(syncButtons, {
      select: wrap.data('can-edit') === 1 ? undefined : false,
      serverSide: false,
      responsive: false,
      rowId: 'id',
      order: [],
      ajax: {
        url: '../management/index.php?node=network&sub=getnetreservations',
        type: 'get'
      },
      columns: [
        column('family'),
        column('client', {code: true}),
        column('address', {sort: 'addressSort'}),
        column('network'),
        column('hostname'),
        {data: 'host', type: 'html'},
        column('enabledText'),
        column('state'),
        // A long message must not make the list wider than its card, or it is
        // not cut and has no text on hover. The same limit as in Task Logs.
        $.extend(column('message', {empty: ''}), {
          createdCell: function(td) {
            td.style.maxWidth = '30rem';
          }
        })
      ]
    });
  }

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
  // Reserve selected, below the lease grid on the DHCP Leases page: the add
  // form, filled from the selected lease. The row is read from the lease grid
  // at click time, so this file shares no variable with
  // fog.network.netleases.js. The FOG host's name wins over the name the
  // client chose for itself. The server checks every value, so a name it
  // refuses shows as a field error.
  $('#leaseReserve').on('click', function(e) {
    e.preventDefault();
    var row = $('#dataTable').DataTable().row({selected: true}).data();
    if (!row) {
      return;
    }
    openForm('add', {
      family: row.familyCode,
      client: row.reserveClient,
      // On ISC DHCP a lease address is in the pool, which ISC refuses for a
      // reservation; the server sends a free address outside it instead.
      address: row.reserveAddress || row.address,
      addressMoved: !!row.reserveAddress && row.reserveAddress !== row.address,
      hostname: row.hostID > 0 && row.hostName ? row.hostName : row.hostname
    });
  });
  // Reserve a group (#2267 slice 4). The preview is a POST that writes
  // nothing. Every cell is built with .text(): the host name, the MAC, the
  // address, the hostname and the message come from the server and from the
  // DHCP clients, and none of them is ever parsed as HTML. The commit sends
  // only the group and the MACs the user saw as "will add", each with the
  // address it showed; the server validates each of them again.
  var groupModal = $('#reservationGroupModal'),
    groupTable = $('#reservationGroupTable'),
    groupAdd = $('#reservationGroupAdd'),
    groupLabels = $('#reservationGroupLabels'),
    // MAC => the address the preview showed. The commit skips a row whose
    // address is no longer this one.
    groupPicks = {};

  function groupReset() {
    groupPicks = {};
    groupTable.addClass('d-none').find('tbody').empty();
    $('#reservationGroupEmpty').addClass('d-none');
    groupAdd.prop('disabled', true).text(groupLabels.data('reserve'));
  }
  function groupShow(data) {
    var body = groupTable.find('tbody');
    groupReset();
    $.each(data.rows || [], function(i, row) {
      var verdict = String(row.verdict),
        tr = $('<tr/>');
      tr.append($('<td/>').text(String(row.host)));
      tr.append($('<td/>').append($('<code/>').text(String(row.mac))));
      tr.append($('<td/>').text(String(row.lease)));
      tr.append($('<td/>').text(String(row.address)));
      tr.append($('<td/>').text(String(row.hostname)));
      // The verdict and the server's message are separate cells: a label
      // and a sentence are never joined here.
      tr.append($('<td/>').text(String(groupLabels.data(verdict) || verdict)));
      tr.append($('<td/>').text(String(row.message)));
      body.append(tr);
      if (verdict === 'add') {
        groupPicks[String(row.mac)] = String(row.address);
      }
    });
    if (!(data.rows || []).length) {
      $('#reservationGroupEmpty').removeClass('d-none');
      return;
    }
    groupTable.removeClass('d-none');
    var count = Object.keys(groupPicks).length;
    if (count) {
      groupAdd.prop('disabled', false)
        .text(String(groupLabels.data('reserveN')).replace('%d', count));
    }
  }
  $('#reservationGroup').on('click', function(e) {
    e.preventDefault();
    $('#reservation-group').val('');
    groupReset();
    groupModal.modal('show');
  });
  $('#reservation-group').on('change', function() {
    var group = $(this).val();
    groupReset();
    if (!group) {
      return;
    }
    // $.ajax, not $.apiCall: a preview has no message to show as a toast.
    $.ajax({
      type: 'post',
      url: url,
      cache: false,
      data: {action: 'grouppreview', group: group},
      success: function(data) {
        // A reply for a group the user has since left is dropped.
        if ($('#reservation-group').val() === group) {
          groupShow(data);
        }
      },
      error: function(jqXHR) {
        $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
      }
    });
  });
  groupAdd.on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    btn.prop('disabled', true);
    $.apiCall('post', url, {
      action: 'groupadd',
      group: $('#reservation-group').val(),
      picks: groupPicks
    }, function(err) {
      if (!err) {
        $.hideModal(groupModal);
        reloadRows();
        return;
      }
      btn.prop('disabled', false);
    });
  });
  $('#reservationSave').on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    clearErrors();
    btn.prop('disabled', true);
    $.apiCall('post', url, $('#reservation-form').serialize(), function(err, data) {
      btn.prop('disabled', false);
      if (!err) {
        $.hideModal(modal);
        reloadRows();
        return;
      }
      // apiCall has already shown the server's message. The fields get theirs.
      var errors = (data && data.errors) || {};
      $.each(errors, function(field, text) {
        $('#reservation-' + field).addClass('is-invalid');
        modal.find('.invalid-feedback[data-field="' + field + '"]')
          .text(String(text));
      });
    });
  });
})(jQuery);
