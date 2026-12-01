(function($) {
  // The DHCP Leases list under Network. Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention, so nothing registers this
  // file. Driven by registerTable() like the Boot PINs grid, because the rows
  // come from sub=getnetleases, not from sub=list.
  //
  // The Reserve button's click is handled in fog.network.netreservations.js,
  // which Page loads on this page too.
  //
  // CLIENT-SIDE (no serverSide flag): the endpoint returns every lease once,
  // up to a cap it applies itself.
  //
  // EVERY COLUMN IS ESCAPED. A hostname is chosen by the DHCP client, so it
  // is hostile text. escapedColumn() escapes at the renderer (fog.common.js),
  // and the one column that builds markup, the host link, escapes the host
  // name and casts the id to a number.
  var canEdit = $('#reservations').data('canEdit') === 1,
    // The translated label, printed by the server beside the permission flag.
    reserveLabel = String($('#reservations').data('reserveLabel') || '');

  $('#dataTable').registerTable(function() {}, {
    order: [[0, 'asc'], [1, 'asc'], [2, 'asc']],
    rowId: 'id',
    ajax: {
      url: '../management/index.php?node=network&sub=getnetleases',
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
      },
      // Reserve. A button only on a page where the server allowed a
      // reservation (data-can-edit on #reservations). The click handler in
      // fog.network.netreservations.js reads the row back from this grid.
      {
        data: null,
        orderable: false,
        render: function(d, t) {
          if (t !== 'display' || !canEdit) {
            return '';
          }
          return '<button type="button" class="btn btn-secondary btn-sm ' +
            'lease-reserve">' + $.escapeHtml(reserveLabel) + '</button>';
        }
      }
    ]
  });
})(jQuery);
