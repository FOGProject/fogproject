(function($) {
  // The Deleted Menu Items list under iPXE Menu (#2445). Auto-loaded by
  // the js/fog/<node>/fog.<node>.<sub>.js convention, so nothing registers
  // this file. Driven by registerTable() like the Boot PINs grid, and for the
  // same reason: the rows come from sub=recentlydeletedlist, not from
  // sub=list.
  //
  // CLIENT-SIDE (no serverSide flag): the endpoint returns every row once.
  // The bin holds only what was deleted in the retention window.
  var table,
    purgeBtn = $('#recentlyDeletedPurge'),
    restoreBtn = $('#recentlyDeletedRestore');

  function disableButtons(disable) {
    purgeBtn.prop('disabled', disable);
    restoreBtn.prop('disabled', disable);
  }
  disableButtons(true);

  table = $('#dataTable').registerTable(function(selected) {
    disableButtons(selected.count() === 0);
  }, {
    order: [[4, 'desc']],
    rowId: 'id',
    ajax: {
      url: '../management/index.php?node=' + Common.node
        + '&sub=recentlydeletedlist',
      type: 'post'
    },
    // Every column is plain text, and the item name is typed by whoever made
    // the item. escapedColumn() escapes at the renderer (fog.common.js), so
    // none of them reaches the page as markup.
    columns: [
      $.escapedColumn('name'),
      $.escapedColumn('type'),
      $.escapedColumn('objectID'),
      $.escapedColumn('deletedBy'),
      $.escapedColumn('deletedAt'),
      $.escapedColumn('password'),
      $.escapedColumn('networks')
    ]
  });

  restoreBtn.on('click', function() {
    var ids = table.rows({selected: true}).ids().toArray();
    if (ids.length < 1) {
      return;
    }
    disableButtons(true);
    // apiCall shows the server's message for each item, success or refusal.
    $.apiCall(
      'post',
      '../management/index.php?node=' + Common.node
        + '&sub=recentlydeletedrestore',
      {remitems: ids},
      function(err) {
        // Redrawn either way: a restored item has left the bin. On a
        // failure the selection is still live, so the buttons come back
        // through the select handler rather than being forced on here.
        table.ajax.reload(null, false);
        if (err) {
          disableButtons(false);
        }
      }
    );
  });

  purgeBtn.on('click', function() {
    disableButtons(true);
    $.deleteSelected(table, function(err) {
      // The grid is fed by ajax, so pull the rows again rather than
      // redrawing a cache that still holds the removed ones.
      table.ajax.reload(null, false);
      if (err) {
        disableButtons(false);
      }
    }, {
      node: Common.node,
      url: '../management/index.php?node=' + Common.node
        + '&sub=recentlydeletedpurge',
      // Named modal and explicit noun rather than the page-wide #deleteModal
      // and Common.node, which here is 'ipxe'.
      modal: '#recentlyDeletedPurgeModal',
      confirmSel: '#confirmRecentlyDeletedPurge',
      noun: 'item'
    });
  });
})(jQuery);
