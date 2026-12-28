(function($) {
  // The Deleted Menu Items list under iPXE Menu (#2445). Auto-loaded by
  // the js/fog/<node>/fog.<node>.<sub>.js convention, so nothing registers
  // this file. Driven by $.registerListPage() with its own row url, because
  // the rows come from sub=recentlydeletedlist, not from sub=list. Purge is
  // the page's "delete selected"; Restore follows the same selection.
  //
  // CLIENT-SIDE (serverSide:false): the endpoint returns every row once.
  // The bin holds only what was deleted in the retention window.
  var restoreBtn = $('#recentlyDeletedRestore'),
    purgeBtn = $('#recentlyDeletedPurge');

  var table = $.registerListPage({
    order: [[4, 'desc']],
    rowId: 'id',
    url: '../management/index.php?node=' + Common.node
      + '&sub=recentlydeletedlist',
    serverSide: false,
    createModal: false,
    deleteButton: '#recentlyDeletedPurge',
    // The grid is fed by ajax, so pull the rows again rather than redrawing
    // a cache that still holds the removed ones.
    reloadAfterDelete: true,
    deleteOpts: {
      node: Common.node,
      url: '../management/index.php?node=' + Common.node
        + '&sub=recentlydeletedpurge',
      // Named modal and explicit noun rather than the page-wide #deleteModal
      // and Common.node, which here is 'ipxe'.
      modal: '#recentlyDeletedPurgeModal',
      confirmSel: '#confirmRecentlyDeletedPurge',
      noun: 'item'
    },
    onSelect: function(selected) {
      restoreBtn.prop('disabled', selected.count() === 0);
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
  // Restore starts disabled, as Purge does.
  restoreBtn.prop('disabled', true);

  restoreBtn.on('click', function() {
    var ids = table.rows({selected: true}).ids().toArray();
    if (ids.length < 1) {
      return;
    }
    restoreBtn.prop('disabled', true);
    purgeBtn.prop('disabled', true);
    // apiCall shows the server's message for each item, success or refusal.
    $.apiCall(
      'post',
      '../management/index.php?node=' + Common.node
        + '&sub=recentlydeletedrestore',
      {remitems: ids},
      function(err) {
        // Redrawn either way: a restored item has left the bin. On a
        // failure the selection is still live, so the buttons come back.
        table.ajax.reload(null, false);
        if (err) {
          var none = !table.rows({selected: true}).count();
          restoreBtn.prop('disabled', none);
          purgeBtn.prop('disabled', none);
        }
      }
    );
  });
})(jQuery);
