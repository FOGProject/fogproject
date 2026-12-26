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

  // The row's type picks its endpoint, not its node: a key sequence shares
  // the ipxe node with the menu items. The menu keeps its own endpoint. The
  // shared one reads the type from the saved entry (#3158), so every other
  // type goes there.
  function endpoint(row, action) {
    if (row.objectType === 'pxemenuoptions') {
      return page + 'ipxe&sub=recentlydeleted' + action;
    }
    return page + 'recyclebin&sub=recyclebin' + action;
  }

  // What a restore left out, so nothing disappears without a word. The
  // server sends the title and every line already translated.
  function restoreNotes(err, data) {
    var notes = [];
    if (!err && data) {
      notes = (data.skipped || []).concat(data.defaultOff || []);
    }
    if (notes.length) {
      // One note per paragraph: the toast body keeps line breaks (pre-line).
      // It stays until it is closed: the notes can be too long for the countdown.
      $.notify(data.notesTitle || '', notes.join('\n\n'), 'warning', true);
    }
    reload();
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
    if (row && row.restore && endpoint(row, 'restore')) {
      setActions(null);
      $.apiCall('post', endpoint(row, 'restore'), {remitems: [row.id]}, restoreNotes);
    }
  });
  purge.on('click', function() {
    var row = table.row({selected: true}).data();
    if (row && row.purge && endpoint(row, 'purge')) {
      $.deleteSelected(table, reload, {
        url: endpoint(row, 'purge'),
        modal: '#recycleBinPurgeModal',
        confirmSel: '#confirmRecycleBinPurge',
        noun: 'item'
      });
    }
  });
})(jQuery);
