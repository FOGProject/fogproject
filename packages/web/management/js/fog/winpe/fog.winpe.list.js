/**
 * The WinPE Boot Media list (#2914).
 *
 * A client-side grid over one JSON list. The name and the description are
 * plain text an administrator typed, so every column escapes it.
 */
(function($) {
  var root = $('#winpe-list'),
    base = '../management/index.php?node=' + Common.node + '&sub=';

  if (!root.length) {
    return;
  }

  $('#dataTable').registerTable(null, {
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
      $.escapedColumn('status')
    ],
    rowId: 'id',
    processing: true,
    serverSide: false,
    select: false,
    ajax: {
      url: base + 'getWinpeList',
      type: 'get'
    }
  });
})(jQuery);
