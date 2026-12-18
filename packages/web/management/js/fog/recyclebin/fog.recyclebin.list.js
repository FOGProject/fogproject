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

  // Each row's node picks its endpoint. A node missing here has no endpoint,
  // so a new type is never routed to the printer handler by default.
  var endpoints = {
    ipxe: function(action) {
      return page + 'ipxe&sub=recentlydeleted' + action;
    },
    printer: function(action) {
      return page + 'recyclebin&sub=recyclebin' + action;
    }
  };

  function endpoint(row, action) {
    return endpoints[row.node] ? endpoints[row.node](action) : null;
  }

  // What a restore left out, so nothing disappears without a word.
  function restoreNotes(err, data) {
    var notes = [];
    if (!err && data) {
      if (data.skipped && data.skipped.length) {
        notes.push('Not restored: ' + data.skipped.join('; '));
      }
      if (data.defaultOff && data.defaultOff.length) {
        notes.push('Restored without the default flag: ' + data.defaultOff.join('; '));
      }
    }
    if (notes.length) {
      $.notify('Restore notes', notes.join('. '), 'warning');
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
