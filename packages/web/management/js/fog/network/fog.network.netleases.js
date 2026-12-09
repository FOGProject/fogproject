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
    reserveLabel = String($('#reservations').data('reserveLabel') || ''),
    // Printed by the server beside the permission flag (#leaseTools): the
    // Create host button shows only for a user who holds host.create.
    $tools = $('#leaseTools'),
    canCreateHost = $tools.data('canCreateHost') === 1,
    createLabel = String($tools.data('createLabel') || ''),
    importedLabel = String($tools.data('importedLabel') || ''),
    tableNode = $('#dataTable').get(0);

  // "Only leases with no FOG host": a row whose host id is empty and whose
  // host is not merely hidden from this user ("Not in your sites"). Scoped
  // to this table by node identity -- ext.search is global.
  $.fn.dataTable.ext.search.push(function(settings, data, dataIndex, row) {
    if (settings.nTable !== tableNode || !$('#leaseNoHost').is(':checked')) {
      return true;
    }
    return (parseInt(row.hostID, 10) || 0) < 1 && !row.hostHidden;
  });
  $('#leaseNoHost').on('change', function() {
    $('#dataTable').DataTable().draw();
  });

  $('#dataTable').registerTable(function() {}, {
    order: [[0, 'asc'], [1, 'asc'], [2, 'asc']],
    rowId: 'id',
    ajax: {
      url: '../management/index.php?node=network&sub=getnetleases',
      type: 'get'
    },
    columns: [
      {
        // The source name of an imported lease, with an "imported" badge.
        data: 'server',
        render: function(d, t, row) {
          if (t !== 'display') {
            return d;
          }
          var text = $.escapeHtml(d === null ? '' : String(d));
          if (row.engine === 'import') {
            text += ' <span class="badge text-bg-info">' +
              $.escapeHtml(importedLabel) + '</span>';
          }
          return text;
        }
      },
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
          // No Reserve button on an imported lease: a reservation is FOG's
          // own DHCP server's, not the external server's.
          if (t !== 'display' || !canEdit || d.engine === 'import') {
            return '';
          }
          return '<button type="button" class="btn btn-secondary btn-sm ' +
            'lease-reserve">' + $.escapeHtml(reserveLabel) + '</button>';
        }
      },
      // Create host: a lease with no FOG host opens the host create page
      // with the name and MAC filled in. Both go through encodeURIComponent,
      // and the form escapes them when it prints them.
      {
        data: null,
        orderable: false,
        render: function(d, t) {
          if (t !== 'display' || !canCreateHost) {
            return '';
          }
          if ((parseInt(d.hostID, 10) || 0) > 0 || d.hostHidden) {
            return '';
          }
          // The first label of a name: the host name field takes no dots.
          var name = String(d.hostname === null ? '' : d.hostname)
              .split('.')[0],
            mac = String(d.familyCode === 'v4' ? d.client : '');
          // A host needs a MAC. A v6 lease holds a DUID, and a lease can
          // hold neither.
          if (mac === '') {
            return '';
          }
          return '<a class="btn btn-secondary btn-sm lease-create-host" ' +
            'href="../management/index.php?node=host&sub=add&host=' +
            encodeURIComponent(name) + '&mac=' + encodeURIComponent(mac) +
            '">' + $.escapeHtml(createLabel) + '</a>';
        }
      }
    ]
  });
})(jQuery);
