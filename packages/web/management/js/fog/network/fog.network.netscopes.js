(function($) {
  // DHCP scopes (#2313). Auto-loaded by the js/fog/<node>/fog.<node>.<sub>.js
  // convention on the DHCP Scopes page, and on no other page.
  //
  // The rows come from sub=getnetscopes as plain text, and column() escapes
  // them; the storage nodes, the boot files and the state are HTML, escaped by
  // the server. The buttons below the table act on the ticked rows. Every
  // write goes to sub=netscopes, and the server checks the permission, the
  // CSRF token and every value again.
  var url = '../management/index.php?node=network&sub=netscopes',
    wrap = $('#scopes'),
    modal = $('#scopeModal'),
    delModal = $('#scopeDeleteModal'),
    delList = $('#scopeDeleteList'),
    delConfirm = $('#scopeDeleteConfirm'),
    deleteBtn = $('#scopeDelete'),
    editBtn = $('#scopeEdit'),
    enableBtn = $('#scopeEnable'),
    disableBtn = $('#scopeDisable'),
    // The rows that Delete in the dialog asks for.
    toDelete = [],
    deleteRun = null,
    canEdit = wrap.data('can-edit') === 1,
    // Whether the posts for some rows are still going out.
    busy = false,
    table,
    fields = ['name', 'description', 'family', 'vlan', 'kind', 'interface',
      'network', 'prefix', 'rangeStart', 'rangeEnd', 'router', 'dns',
      'leaseTime', 'regProfileID', 'storageNodeIDs', 'bootFiles',
      'storageGroupID'];

  function clearErrors() {
    modal.find('.is-invalid').removeClass('is-invalid');
    modal.find('.invalid-feedback').text('');
    $('#scope-error').addClass('d-none').text('');
  }
  // The interface select is for the Direct kind only, and its row's rule
  // hides it. A Relay scope sends an empty interface, which the server
  // requires.
  function showKind() {
    if ($('#scope-kind').val() !== 'direct') {
      $('#scope-interface').val('');
    }
  }
  // An IPv6 scope is a /64, so the prefix is not typed. A site with no network
  // leaves the network and the range empty, and then the prefix is empty too:
  // the server refuses one without the other (#3688). A site-only form has no
  // range fields.
  function showPrefix() {
    var none = true;
    if ($('#scope-family').val() !== 'v6') {
      return;
    }
    $('#scope-network, #scope-rangeStart, #scope-rangeEnd').each(function() {
      none = none && $(this).val() === '';
    });
    $('#scope-prefix').val(none ? '' : '64');
  }
  // An IPv6 scope is a /64 with no router field (the row's rule hides it),
  // and its interface must hold an IPv6 address. An IPv4 scope keeps its own
  // fields. The server checks every value again.
  function showFamily() {
    var v6 = $('#scope-family').val() === 'v6',
      iface = $('#scope-interface');
    $('#scope-prefix').prop('readonly', v6);
    if (v6) {
      $('#scope-router').val('');
    }
    showPrefix();
    iface.find('option[data-v4]').each(function() {
      var opt = $(this),
        ok = opt.attr(v6 ? 'data-v6' : 'data-v4') === '1';
      opt.prop('hidden', !ok).prop('disabled', !ok);
      if (!ok && opt.is(':selected')) {
        iface.val('');
      }
    });
  }
  function openForm(action, row) {
    clearErrors();
    $('#scope-action').val(action);
    $('#scope-id').val(row.id || 0);
    $.each(fields, function(i, field) {
      if (field === 'storageNodeIDs') {
        // A multi-select: the row holds the explicit ids as a comma list, and
        // an empty list selects nothing (automatic). The form posts
        // storageNodeIDs[] with serialize().
        $('#scope-' + field).val(row[field] ? row[field].split(',') : []);
        return;
      }
      if (field === 'bootFiles') {
        // A checkbox: the row holds 1 or 0. An unchecked box is left out of
        // serialize(), which the server reads as off.
        $('#scope-bootFiles').prop('checked', row.bootFiles === '1');
        return;
      }
      $('#scope-' + field).val(row[field] || '');
    });
    if (!row.kind) {
      $('#scope-kind').val('relay');
    }
    if (!row.family) {
      $('#scope-family').val('v4');
    }
    // change runs showFamily(), showKind() and the rows' rules.
    $('#scope-family, #scope-kind').trigger('change');
    modal.modal('show');
  }

  $('#scope-kind').on('change', showKind);
  $('#scope-family').on('change', showFamily);
  $('#scope-network, #scope-rangeStart, #scope-rangeEnd')
    .on('input change', showPrefix);
  $('#scopeAdd').on('click', function(e) {
    e.preventDefault();
    openForm('add', {});
  });

  // A column of plain text or of a number. opts: type is the DataTables type,
  // sort is the key of the row that holds the sort value.
  function column(field, opts) {
    opts = $.extend({type: 'string'}, opts);
    return {
      data: field,
      type: opts.type,
      render: function(d, t, row) {
        if (t === 'sort' || t === 'type') {
          return opts.sort ? row[opts.sort] : d;
        }
        return $.escapeHtml(d) || '—';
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

  table = $('#scopesTable').registerTable(syncButtons, {
    select: canEdit ? undefined : false,
    serverSide: false,
    responsive: false,
    scroller: false,
    rowId: 'id',
    createdRow: function(tr, row) {
      if (canEdit && row.primary) {
        tr.title = wrap.attr('data-primary-hint');
      }
    },
    order: [],
    ajax: {
      url: '../management/index.php?node=network&sub=getnetscopes',
      type: 'get'
    },
    columns: [
      column('name'),
      column('vlan', {type: 'num'}),
      column('kind'),
      column('family'),
      column('interface'),
      column('subnet', {sort: 'subnetSort'}),
      column('range', {sort: 'rangeSort'}),
      column('router', {sort: 'routerSort'}),
      column('regProfile'),
      {
        // Empty when the nodes that the scope names are off or deleted.
        data: 'siteNodes',
        type: 'html',
        render: function(d) { return d === '' ? '—' : d; }
      },
      {data: 'bootFiles', type: 'html'},
      column('menuEntries', {type: 'num'}),
      column('hosts', {type: 'num', sort: 'hostsSort'}),
      column('leases', {type: 'num', sort: 'leasesSort'}),
      column('pool', {type: 'num', sort: 'poolSort'}),
      column('tasks', {type: 'num', sort: 'tasksSort'}),
      {data: 'state', type: 'html'},
      column('enabledText')
    ]
  });
  // The primary network is set on the Network Settings page, so its rows are
  // never ticked, also after Select All.
  table.on('select.dt', function() {
    table.rows(function(i, row) {
      return !!row.primary;
    }, {selected: true}).deselect();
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
  $('#scopeSave').on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    clearErrors();
    btn.prop('disabled', true);
    $.apiCall('post', url, $('#scope-form').serialize(), function(err, data) {
      btn.prop('disabled', false);
      if (!err) {
        $.hideModal(modal);
        reloadRows();
        return;
      }
      // apiCall has already shown the server's message. The fields get theirs.
      var errors = (data && data.errors) || {};
      $.each(errors, function(field, text) {
        var input = $('#scope-' + field);
        if (!input.length) {
          // A reason with no field of its own, such as too many scopes.
          $('#scope-error').removeClass('d-none').text(String(text));
          return;
        }
        input.addClass('is-invalid');
        modal.find('.invalid-feedback[data-field="' + field + '"]')
          .text(String(text));
      });
    });
  });
})(jQuery);
