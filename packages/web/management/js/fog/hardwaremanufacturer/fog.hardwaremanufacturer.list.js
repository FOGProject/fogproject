/**
 * The Hardware Manufacturers list (#2651).
 *
 * The shared list page: a server-side grid with row selection, Delete
 * selected and Add below the rows. The aliases are plain text, so a search
 * for an alias finds its manufacturer. A delete the server refuses (a rule
 * still names the manufacturer, 409) shows the server's message as the toast.
 */
(function($) {
  $.registerListPage({
    // The rows come from the page's own sub (getList), so the REST list of
    // the class is not touched.
    url: '../management/index.php?node=' + Common.node + '&sub=getList',
    order: [
      [0, 'asc']
    ],
    columns: [
      {data: 'mainlink'},
      $.escapedColumn('aliases'),
      {data: 'aliascount'},
      {data: 'rulecount'}
    ],
    rowId: 'id',
    noun: 'manufacturer',
    columnDefs: [
      {
        responsivePriority: -1,
        targets: 0
      },
      {
        responsivePriority: 0,
        targets: 1
      },
      {
        responsivePriority: 0,
        targets: 2
      },
      {
        responsivePriority: 0,
        targets: 3
      }
    ]
  });
})(jQuery);
