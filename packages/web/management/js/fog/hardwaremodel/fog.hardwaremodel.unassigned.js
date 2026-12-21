/**
 * Hosts with an inventory and no hardware model (#2651).
 *
 * Create rule opens the rule dialog with the manufacturer of the host chosen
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
  // column visibility and a saved layout. No selection: the row action is
  // the Create rule button.
  var table = $('#hardwaremodel-unassigned-table').registerTable(null, {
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
      {data: 'reason', render: function(d) { return e(d); }},
      {
        data: 'id',
        orderable: false,
        // Responsive folds the other columns first, so the action stays in
        // the row.
        responsivePriority: 1,
        // A fixed width: the grid's own width pass does not see button width
        // and the cell clip rule would cut the button off (#3204).
        className: 'fog-row-action text-nowrap',
        width: '9rem',
        render: function(d) {
          return '<button type="button" class="btn btn-sm btn-secondary '
            + 'hardwaremodel-create-rule" data-id="' + (parseInt(d, 10) || 0)
            + '">' + e(t('create-rule')) + '</button>';
        }
      }
    ],
    order: [[0, 'asc']],
    rowId: 'id',
    select: false,
    processing: true,
    serverSide: false,
    ajax: {
      url: base + 'getUnassignedList',
      type: 'get'
    }
  });

  // Scroller sizes the body from a row height it measures before the rows
  // exist, so a grid with button rows ends up shorter than its rows and the
  // last row is cut off (#3204). Measure again once the first rows are drawn.
  // The grid is client-side, so the redraw costs no request.
  table.one('xhr.dt', function() {
    table.one('draw.dt', function() {
      setTimeout(function() {
        table.scroller.measure();
      }, 0);
    });
  });

  // The dialog is filled from the row the button sits in.
  $('#hardwaremodel-unassigned-table').on('click', '.hardwaremodel-create-rule', function() {
    // By row id, not by the <tr>: a button Responsive moved into a child
    // row sits in a <tr> that is not a data row.
    row = table.row('#' + (parseInt($(this).attr('data-id'), 10) || 0)).data();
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
      table.ajax.reload(null, false);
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
          table.ajax.reload(null, false);
        }
      });
    });
  });
})(jQuery);
