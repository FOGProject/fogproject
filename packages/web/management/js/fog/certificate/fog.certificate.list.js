/**
 * The Client Certificates list (#4440).
 *
 * A client-side grid over one JSON list, so it is read again after a create
 * and after a delete. The subject comes from an uploaded file and the name
 * from a person, so every column escapes its text.
 */
(function($) {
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
      $.escapedColumn('kind'),
      $.escapedColumn('subject'),
      {
        data: 'ends',
        render: function(d, type, row) {
          if (type === 'sort' || type === 'type') {
            return row.endsOrder;
          }
          if (type !== 'display') {
            return (d + ' ' + row.endLabel).trim();
          }
          return $.escapeHtml(d) + (row.endLabel
            ? ' <span class="badge '
              + (row.endState === 'ended' ? 'text-bg-danger' : 'text-bg-warning')
              + '">' + $.escapeHtml(row.endLabel) + '</span>'
            : '');
        }
      }
    ],
    rowId: 'id',
    url: '../management/index.php?node=' + Common.node + '&sub=getList',
    type: 'get',
    serverSide: false,
    reloadAfterCreate: true,
    reloadAfterDelete: true,
    noun: 'certificate'
  });

  // Bound after registerListPage(), which clears the handlers of the dialog.
  $('#createnewModal').on('hidden.bs.modal', function() {
    $(this).find('input[type="file"]').val('');
  });
})(jQuery);
