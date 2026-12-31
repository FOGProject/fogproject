(function($) {
  // The DHCP Leases list under Network. Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention, so nothing registers this
  // file. Driven by registerTable() like the Boot PINs grid, because the rows
  // come from sub=getnetleases, not from sub=list.
  //
  // Reserve selected and Create host from selected sit below the rows, and a
  // lease holds no button (rule R2). The grid selects one lease, because the
  // reservation form and the host create page each take one. The Reserve
  // click is handled in fog.network.netreservations.js, which Page loads on
  // this page too; it reads the selected row from this grid.
  //
  // CLIENT-SIDE (no serverSide flag): the endpoint returns every lease once,
  // up to a cap it applies itself.
  //
  // EVERY COLUMN IS ESCAPED. A hostname is chosen by the DHCP client, so it
  // is hostile text. escapedColumn() escapes at the renderer (fog.common.js),
  // and the one column that builds markup, the host link, escapes the host
  // name and casts the id to a number.
  // The buttons exist only for a user who may reserve (#leaseReserve) or
  // create a host (#leaseCreateHost); the server leaves out the others.
  var reserveBtn = $('#leaseReserve'),
    createHostBtn = $('#leaseCreateHost'),
    importedLabel = String($('#leaseTools').data('importedLabel') || ''),
    tableNode = $('#dataTable').get(0);

  // The host create page, name and MAC filled in, for a lease with no FOG
  // host. Both values go through encodeURIComponent, and the form escapes
  // them when it prints them. Null when this lease cannot make a host: it
  // has a host already (or one hidden from this user), or it has no MAC. A
  // v6 lease holds a DUID, and a lease can hold neither.
  function createHostUrl(row) {
    if (!row || (parseInt(row.hostID, 10) || 0) > 0 || row.hostHidden) {
      return null;
    }
    // The first label of a name: the host name field takes no dots.
    var name = String(row.hostname === null ? '' : row.hostname)
        .split('.')[0],
      mac = String(row.familyCode === 'v4' ? row.client : '');
    if (mac === '') {
      return null;
    }
    return '../management/index.php?node=host&sub=add&host=' +
      encodeURIComponent(name) + '&mac=' + encodeURIComponent(mac);
  }

  function onSelect(selected) {
    var row = selected.count() === 1 ? selected.data()[0] : null;
    // No Reserve on an imported lease: a reservation is FOG's own DHCP
    // server's, not the external server's.
    reserveBtn.prop('disabled', !row || row.engine === 'import');
    createHostBtn.prop('disabled', createHostUrl(row) === null);
  }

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

  var table = $('#dataTable').registerTable(onSelect, {
    select: {style: 'single'},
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
      }
    ]
  });
  // A refresh or a filter redraws the rows and can drop the selection.
  table.on('draw', function() {
    onSelect(table.rows({selected: true}));
  });
  createHostBtn.on('click', function() {
    var url = createHostUrl(table.row({selected: true}).data());
    if (url !== null) {
      window.location.assign(url);
    }
  });
})(jQuery);
