(function($) {
  // The network interfaces of a storage node: the page node=hwinfo and the
  // Information tab of a storage node. ServerInfo.php puts the rows in
  // data-rows. The node sent them, so each value is escaped here.
  var nics = $('#hwinfo-nic-table');

  if (!nics.length) {
    return;
  }

  // sortBy: the key of the row that the column sorts by.
  // filterAs: how the Filter button compares the column.
  function column(name, type, sortBy, filterAs, icon) {
    return {
      data: name,
      type: type,
      searchBuilderType: filterAs,
      // The Filter button compares with the plain text. The search of the table
      // decodes its text as HTML, so that text is escaped.
      searchBuilder: {orthogonal: {display: 'filter', search: 'plain'}},
      render: function(value, use, row) {
        if (use === 'display') {
          return $.escapeHtml(value) + (icon ? icon(row) : '');
        }
        if (use === 'filter') {
          return $.escapeHtml(value);
        }
        return use === 'plain' ? value : row[sortBy];
      }
    };
  }

  nics.registerTable(null, {
    data: nics.data('rows'),
    columns: [
      column('name', 'string', 'name', 'string'),
      column('mac', 'string', 'mac', 'string', function(row) {
        return macVendorIcon(row.vendor);
      }),
      column('received', 'num', 'receivedNumber', 'string'),
      column('sent', 'num', 'sentNumber', 'string'),
      column('errors', 'num', 'errorsNumber', 'num'),
      column('dropped', 'num', 'droppedNumber', 'num')
    ],
    // The order that the node sends.
    order: [],
    serverSide: false,
    select: false,
    language: {emptyTable: $.escapeHtml(nics.data('empty'))}
  });
})(jQuery);
