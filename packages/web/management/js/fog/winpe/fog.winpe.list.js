/**
 * The WinPE Boot Media list (#2914).
 *
 * A client-side grid over one JSON list, so it is read again after a create
 * and after a delete. The name and the description are plain text an
 * administrator typed, so every column escapes it.
 */
(function($) {
  var root = $('#winpe-list'),
    base = '../management/index.php?node=' + Common.node + '&sub=';

  if (!root.length) {
    return;
  }

  $.registerListPage({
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
    url: base + 'getWinpeList',
    type: 'get',
    serverSide: false,
    reloadAfterCreate: true,
    reloadAfterDelete: true,
    // A row is a set of files, and "boot medias" is not a word (#4518).
    noun: 'boot media set'
  });

  // Bound after registerListPage(), which clears the handlers of the dialog.
  $('#createnewModal').on('hidden.bs.modal', function() {
    $(this).find('input[type="file"]').val('');
  });
})(jQuery);
