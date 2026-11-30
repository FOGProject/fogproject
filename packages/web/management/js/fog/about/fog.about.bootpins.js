(function($) {
  // The Boot PINs list under FOG Configuration. Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention, so nothing registers this
  // file. Driven by registerTable() like the API token grid, and for the same
  // reason: the rows come from sub=bootpinlist, not from sub=list.
  //
  // CLIENT-SIDE (no serverSide flag): the endpoint returns every visible row
  // once. The number of PINs is bounded by how many an administrator has
  // requested, and an expired one is swept a day after it expires.
  var table,
    revokeBtn = $('#deleteSelected');

  function disableButtons(disable) {
    revokeBtn.prop('disabled', disable);
  }
  disableButtons(true);

  table = $('#dataTable').registerTable(function(selected) {
    disableButtons(selected.count() === 0);
  }, {
    order: [[3, 'desc']],
    rowId: 'id',
    ajax: {
      url: '../management/index.php?node=about&sub=bootpinlist',
      type: 'post'
    },
    // Every column is plain text, and the session name and the requester's
    // name are typed by people. escapedColumn() escapes at the renderer
    // (fog.common.js), so none of them reaches the page as markup.
    columns: [
      $.escapedColumn('scope'),
      $.escapedColumn('target'),
      $.escapedColumn('requestedBy'),
      $.escapedColumn('createdTime'),
      $.escapedColumn('expires'),
      $.escapedColumn('state')
    ]
  });

  revokeBtn.on('click', function() {
    disableButtons(true);
    $.deleteSelected(table, function(err) {
      // The grid is fed by ajax, so pull the rows again rather than
      // redrawing a cache that still holds the revoked ones.
      table.ajax.reload(null, false);
      if (err) {
        disableButtons(false);
      }
    }, {
      node: 'about',
      url: '../management/index.php?node=about&sub=bootpinrevoke',
      modal: '#bootpinRevokeModal',
      confirmSel: '#confirmBootPinRevoke',
      noun: 'boot PIN'
    });
  });
})(jQuery);
