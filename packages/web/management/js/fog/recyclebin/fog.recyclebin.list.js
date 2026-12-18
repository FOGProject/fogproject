(function($) {
  var filter = $('#recycleBinType'),
    restore = $('#recycleBinRestore'),
    purge = $('#recycleBinPurge'),
    page = '../management/index.php?node=',
    table;

  function setActions(row) {
    restore.prop('disabled', !row || !row.restore);
    purge.prop('disabled', !row || !row.purge);
  }

  function endpoint(row, action) {
    return row.node === 'ipxe'
      ? page + 'ipxe&sub=recentlydeleted' + action
      : page + 'recyclebin&sub=recyclebin' + action;
  }

  function reload() {
    setActions(null);
    table.ajax.reload(null, false);
  }

  table = $('#dataTable').registerTable(function(selected) {
    setActions(selected.count() === 1 ? selected.data()[0] : null);
  }, {
    select: {style: 'single'},
    order: [[2, 'desc']],
    rowId: 'id',
    ajax: {
      url: page + 'recyclebin&sub=recyclebinlist',
      type: 'post',
      data: function(data) {
        data.type = filter.val();
      }
    },
    columns: [
      $.escapedColumn('type'),
      $.escapedColumn('name'),
      $.escapedColumn('deletedAt'),
      $.escapedColumn('deletedBy'),
      $.escapedColumn('retention')
    ]
  });

  filter.on('change', reload);
  restore.on('click', function() {
    var row = table.row({selected: true}).data();
    if (row && row.restore) {
      setActions(null);
      $.apiCall('post', endpoint(row, 'restore'), {remitems: [row.id]}, reload);
    }
  });
  purge.on('click', function() {
    var row = table.row({selected: true}).data();
    if (row && row.purge) {
      $.deleteSelected(table, reload, {
        url: endpoint(row, 'purge'),
        modal: '#recycleBinPurgeModal',
        confirmSel: '#confirmRecycleBinPurge',
        noun: 'item'
      });
    }
  });
})(jQuery);
