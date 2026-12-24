/**
 * Hosts with an inventory and no hardware model (#2651).
 *
 * Create rule from selected opens the rule dialog for the selected host, with
 * the manufacturer of the host chosen
 * when the catalog knows its manufacturer string, the source set to the
 * system product, and the pattern filled from that source of the host. The
 * administrator chooses the model. Assign model to selected sets one model on
 * every selected host. The server refuses a bad rule and answers
 * with the reason. Every value from the server is escaped before it goes
 * into markup.
 */
(function($) {
  var root = $('#hardwaremodel-unassigned'),
    modal = $('#hardwaremodel-unassigned-modal'),
    commit = $('#hardwaremodel-unassigned-commit'),
    applyBtn = $('#hardwaremodel-apply'),
    createBtn = $('#hardwaremodel-create-rule'),
    assignBtn = $('#hardwaremodel-assign'),
    assignModal = $('#hardwaremodel-assign-modal'),
    assignCommit = $('#hardwaremodel-assign-commit'),
    base = '../management/index.php?node=' + Common.node + '&sub=',
    row = null;

  if (!root.length) {
    return;
  }

  function t(key) {
    return root.attr('data-' + key) || '';
  }

  function e(value) {
    return $.escapeHtml(value === null || value === undefined ? '' : String(value));
  }

  // The shared grid setup, like every other list: Refresh, infinite scroll,
  // column visibility and a saved layout. One row at a time: Create rule
  // from selected sits below the rows and reads the selected host.
  createBtn.prop('disabled', true);
  assignBtn.prop('disabled', true);
  var table = $('#hardwaremodel-unassigned-table').registerTable(function(selected) {
    createBtn.prop('disabled', selected.count() !== 1);
    assignBtn.prop('disabled', selected.count() < 1);
  }, {
    columns: [
      {
        data: 'name',
        render: function(d, type, r) {
          return type === 'display'
            ? '<a href="?node=host&sub=edit&id=' + (parseInt(r.id, 10) || 0)
              + '">' + e(d) + '</a>'
            : d;
        }
      },
      {data: 'sysman', render: function(d) { return e(d); }},
      {data: 'sysproduct', render: function(d) { return e(d); }},
      {data: 'sysversion', render: function(d) { return e(d); }},
      {data: 'mbproductname', render: function(d) { return e(d); }},
      // The matcher computes the reason for the rows of one page, so the
      // server can neither order nor search by it.
      {
        data: 'reason',
        orderable: false,
        searchable: false,
        render: function(d) { return e(d); }
      }
    ],
    order: [[0, 'asc']],
    rowId: 'id',
    // Several hosts: Assign model to selected takes them all. Create rule
    // from selected still needs exactly one.
    select: {style: 'multi+shift'},
    processing: true,
    // The server counts, searches, orders and cuts the page (#3203).
    serverSide: true,
    ajax: {
      url: base + 'getUnassignedList',
      type: 'post'
    }
  });

  // A reload can drop the selection without calling onSelect (a host that
  // got a model leaves the list), so the button is set from what is still
  // selected.
  function reload() {
    table.ajax.reload(function() {
      var n = table.rows({selected: true}).count();
      createBtn.prop('disabled', n !== 1);
      assignBtn.prop('disabled', n < 1);
    }, false);
  }

  // The dialog is filled from the selected row.
  createBtn.on('click', function(ev) {
    ev.preventDefault();
    row = table.rows({selected: true}).data()[0];
    if (!row) {
      return;
    }
    $('#hwm-new-model').val('');
    $('#hwm-new-manufacturer').val(row.manufacturerID ? String(row.manufacturerID) : '');
    $('#hwm-new-source').val('sysproduct');
    $('#hwm-new-mode').val('exact');
    $('#hwm-new-pattern').val(row.sysproduct || '');
    showWarning();
    modal.modal('show');
  });

  // The pattern follows the source until the administrator types a pattern.
  $('#hwm-new-source').on('change', function() {
    if (row) {
      $('#hwm-new-pattern').val(row[$(this).val()] || '');
    }
  });
  // After the handler above, so it reads the pattern that handler set.
  var showWarning = $.registerPlaceholderWarning('hwm-new');

  commit.on('click', function(ev) {
    ev.preventDefault();
    if (!$('#hwm-new-model').val()) {
      $.notify('Error', t('pick-model'), 'error');
      return;
    }
    if (!$('#hwm-new-manufacturer').val()) {
      $.notify('Error', t('pick-maker'), 'error');
      return;
    }
    commit.prop('disabled', true);
    $.apiCall('post', base + 'addrule', {
      modelID: $('#hwm-new-model').val(),
      manufacturerID: $('#hwm-new-manufacturer').val(),
      source: $('#hwm-new-source').val(),
      mode: $('#hwm-new-mode').val(),
      pattern: $('#hwm-new-pattern').val()
    }, function(err) {
      commit.prop('disabled', false);
      if (err) {
        return;
      }
      $.hideModal(modal);
      reload();
    });
  });

  // Assign model to selected (#3205): the host sub that Host Management's
  // Set hardware model uses, so the permission and the site scope are the
  // ones of a Host edit. One refused id refuses all of them.
  assignBtn.on('click', function(ev) {
    ev.preventDefault();
    $('#hwm-assign-choice').val('');
    assignModal.modal('show');
  });

  assignCommit.on('click', function(ev) {
    ev.preventDefault();
    var choice = $('#hwm-assign-choice').val(),
      hosts = $.getSelectedIds(table);
    if (!choice) {
      $.notify('Error', t('pick-model'), 'error');
      return;
    }
    if (!hosts.length) {
      return;
    }
    assignCommit.prop('disabled', true);
    $.apiCall('post', '../management/index.php?node=host&sub=setHardwareModel', {
      hosts: hosts,
      hardwaremodel: choice
    }, function(err) {
      assignCommit.prop('disabled', false);
      if (err) {
        return;
      }
      $.hideModal(assignModal);
      reload();
    });
  });

  applyBtn.on('click', function(ev) {
    ev.preventDefault();
    bootbox.confirm(t('confirm-apply'), function(ok) {
      if (!ok) {
        return;
      }
      applyBtn.prop('disabled', true);
      $.apiCall('post', base + 'applyrules', {}, function(err) {
        applyBtn.prop('disabled', false);
        if (!err) {
          reload();
        }
      });
    });
  });
})(jQuery);
