/**
 * The Hardware Models list (#2651).
 *
 * A client-side grid over one JSON list: the rule count is the rows of the
 * catalog, the host count is inside the host scope of the user. Apply rules
 * now posts once and shows the four counts the server returns.
 */
(function($) {
  var root = $('#hardwaremodel-list'),
    applyBtn = $('#hardwaremodel-apply'),
    base = '../management/index.php?node=' + Common.node + '&sub=';

  if (!root.length) {
    return;
  }

  function t(key) {
    return root.attr('data-' + key) || '';
  }

  // Plain text an administrator typed, so every column escapes it.
  var table = $('#dataTable').registerTable(null, {
    order: [[0, 'asc']],
    columns: [
      {
        data: 'name',
        render: function(d, type, row) {
          return type === 'display'
            ? '<a href="?node=' + Common.node + '&sub=edit&id='
              + (parseInt(row.id, 10) || 0) + '">' + $.escapeHtml(d) + '</a>'
            : d;
        }
      },
      $.escapedColumn('description'),
      {data: 'rules'},
      {data: 'hosts'},
      $.escapedColumn('policy')
    ],
    rowId: 'id',
    processing: true,
    serverSide: false,
    select: false,
    ajax: {
      url: base + 'getModelList',
      type: 'get'
    }
  });

  // One post per click. The server refuses a caller who lacks either
  // permission, and the button is not drawn for one.
  applyBtn.on('click', function(e) {
    e.preventDefault();
    bootbox.confirm(t('confirm-apply'), function(ok) {
      if (!ok) {
        return;
      }
      applyBtn.prop('disabled', true);
      $.apiCall('post', base + 'applyrules', {}, function(err) {
        applyBtn.prop('disabled', false);
        if (err) {
          return;
        }
        table.ajax.reload(null, false);
      });
    });
  });
})(jQuery);
