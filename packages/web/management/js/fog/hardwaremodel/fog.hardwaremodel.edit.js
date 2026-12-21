/**
 * The Hardware Model edit page (#2651): General, Rules and Hosts tabs.
 *
 * The rules and the hosts are client-side grids over one JSON list each. A
 * rule is added and removed through its own sub: the server refuses a short
 * wildcard pattern, an unknown source and a rule that exists, and the
 * refusal shows as the toast message. Every value from the server is
 * escaped before it goes into markup.
 */
$(function() {
  var base = '../management/index.php?node=' + Common.node + '&sub=',
    rulesRoot = $('#hardwaremodel-rules'),
    hostsRoot = $('#hardwaremodel-hosts');

  // ---------------------------------------------------------------
  // GENERAL TAB
  $.registerGeneralTab({
    nameInputSel: '#hardwaremodel',
    formSel: '#hardwaremodel-general-form'
  });

  function e(value) {
    return $.escapeHtml(value === null || value === undefined ? '' : String(value));
  }

  function text(root, key) {
    return root.attr('data-' + key) || '';
  }

  // ---------------------------------------------------------------
  // RULES TAB
  if (rulesRoot.length) {
    var modelID = rulesRoot.attr('data-model'),
      addBtn = $('#hardwaremodel-rule-add'),
      // The shared grid setup, like every other tab grid. No selection: each
      // row carries its own Remove button.
      rulesTable = $('#hardwaremodel-rules-table').registerTable(null, {
        columns: [
          {data: 'manufacturer', render: function(d) { return e(d); }},
          {
            data: 'source',
            render: function(d) { return e(text(rulesRoot, 'source-' + d) || d); }
          },
          {
            data: 'mode',
            render: function(d) { return e(text(rulesRoot, 'mode-' + d) || d); }
          },
          {data: 'pattern', render: function(d) { return e(d); }},
          {
            data: 'id',
            orderable: false,
            // Responsive folds the other columns first, so Remove stays in
            // the row.
            responsivePriority: 1,
            // A fixed width: the grid's own width pass does not see button
            // width and the cell clip rule would cut it off (#3204).
            className: 'fog-row-action text-nowrap',
            width: '8rem',
            render: function(d) {
              return '<button type="button" class="btn btn-sm btn-danger '
                + 'hardwaremodel-rule-remove" data-id="' + (parseInt(d, 10) || 0)
                + '">' + e(text(rulesRoot, 'remove')) + '</button>';
            }
          }
        ],
        order: [[0, 'asc']],
        rowId: 'id',
        select: false,
        processing: true,
        serverSide: false,
        ajax: {
          url: base + 'getRuleList&id=' + encodeURIComponent(modelID),
          type: 'get'
        }
      });

      // Scroller sizes the body from a row height it measures before the rows
      // exist, so a grid with button rows ends up shorter than its rows and
      // the last row is cut off (#3204). Measure again once the first rows
      // are drawn. The grid is client-side, so the redraw costs no request.
      rulesTable.one('xhr.dt', function() {
        rulesTable.one('draw.dt', function() {
          setTimeout(function() {
            rulesTable.scroller.measure();
          }, 0);
        });
      });

    addBtn.on('click', function(ev) {
      ev.preventDefault();
      addBtn.prop('disabled', true);
      $.apiCall('post', base + 'addrule', {
        modelID: modelID,
        manufacturerID: $('#hwm-rule-manufacturer').val(),
        source: $('#hwm-rule-source').val(),
        mode: $('#hwm-rule-mode').val(),
        pattern: $('#hwm-rule-pattern').val()
      }, function(err) {
        addBtn.prop('disabled', false);
        if (err) {
          return;
        }
        $('#hwm-rule-pattern').val('');
        rulesTable.ajax.reload(null, false);
      });
    });

    $('#hardwaremodel-rules-table').on('click', '.hardwaremodel-rule-remove', function() {
      var btn = $(this),
        ruleID = btn.attr('data-id');
      bootbox.confirm(text(rulesRoot, 'confirm-remove-rule'), function(ok) {
        if (!ok) {
          return;
        }
        btn.prop('disabled', true);
        $.apiCall('post', base + 'deleterule', {ruleID: ruleID}, function(err) {
          if (err) {
            btn.prop('disabled', false);
            return;
          }
          rulesTable.ajax.reload(null, false);
        });
      });
    });
  }

  // ---------------------------------------------------------------
  // HOSTS TAB
  if (hostsRoot.length) {
    // The shared grid setup, like every other tab grid. Read only.
    $('#hardwaremodel-hosts-table').registerTable(null, {
      columns: [
        {
          data: 'name',
          render: function(d, type, row) {
            return type === 'display'
              ? '<a href="?node=host&sub=edit&id=' + (parseInt(row.id, 10) || 0)
                + '">' + e(d) + '</a>'
              : d;
          }
        },
        {
          data: 'manual',
          render: function(d) {
            return e(text(hostsRoot, parseInt(d, 10) === 1 ? 'by-person' : 'by-rule'));
          }
        }
      ],
      order: [[0, 'asc']],
      rowId: 'id',
      select: false,
      processing: true,
      serverSide: false,
      ajax: {
        url: base + 'getModelHosts&id=' + encodeURIComponent(hostsRoot.attr('data-model')),
        type: 'get'
      }
    });
  }
});
