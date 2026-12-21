/**
 * Hosts with an inventory and no hardware model (#2651).
 *
 * Create rule from selected opens the rule dialog for the selected host, with
 * the manufacturer of the host chosen
 * when the catalog knows its manufacturer string, the source set to the
 * system product, and the pattern filled from that source of the host. The
 * administrator chooses the model. The server refuses a bad rule and answers
 * with the reason. Every value from the server is escaped before it goes
 * into markup.
 */
(function($) {
  var root = $('#hardwaremodel-unassigned'),
    modal = $('#hardwaremodel-unassigned-modal'),
    commit = $('#hardwaremodel-unassigned-commit'),
    applyBtn = $('#hardwaremodel-apply'),
    createBtn = $('#hardwaremodel-create-rule'),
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
  var table = $('#hardwaremodel-unassigned-table').registerTable(function(selected) {
    createBtn.prop('disabled', selected.count() !== 1);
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
    select: {style: 'single'},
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
      createBtn.prop('disabled', table.rows({selected: true}).count() !== 1);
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
    modal.modal('show');
  });

  // The pattern follows the source until the administrator types a pattern.
  $('#hwm-new-source').on('change', function() {
    if (row) {
      $('#hwm-new-pattern').val(row[$(this).val()] || '');
    }
  });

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
