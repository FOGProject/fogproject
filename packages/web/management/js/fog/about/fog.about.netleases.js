(function($) {
  // The DHCP Leases list under FOG Configuration. Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention, so nothing registers this
  // file. Driven by registerTable() like the Boot PINs grid, because the rows
  // come from sub=getnetleases, not from sub=list.
  //
  // CLIENT-SIDE (no serverSide flag): the endpoint returns every lease once,
  // up to a cap it applies itself.
  //
  // EVERY COLUMN IS ESCAPED. A hostname is chosen by the DHCP client, so it
  // is hostile text. escapedColumn() escapes at the renderer (fog.common.js),
  // and the one column that builds markup, the host link, escapes the host
  // name and casts the id to a number.
  $('#dataTable').registerTable(function() {}, {
    order: [[0, 'asc'], [1, 'asc'], [2, 'asc']],
    rowId: 'id',
    ajax: {
      url: '../management/index.php?node=about&sub=getnetleases',
      type: 'get'
    },
    columns: [
      $.escapedColumn('server'),
      $.escapedColumn('family'),
      $.escapedColumn('address'),
      $.escapedColumn('client'),
      $.escapedColumn('hostname'),
      $.escapedColumn('expires'),
      {
        data: 'hostName',
        render: function(d, t, row) {
          if (t !== 'display') {
            return d;
          }
          var id = parseInt(row.hostID, 10) || 0;
          if (id < 1) {
            return '<span class="badge text-bg-secondary">' +
              $.escapeHtml(row.hostNote === null ? '' : String(row.hostNote)) +
              '</span>';
          }
          return '<a href="../management/index.php?node=host&sub=edit&id=' +
            id + '">' + $.escapeHtml(d === null ? '' : String(d)) + '</a>';
        }
      }
    ]
  });
})(jQuery);
