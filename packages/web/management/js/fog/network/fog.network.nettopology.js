(function($) {
  // The Network Topology page under Network (#2477). Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention, so nothing registers this
  // file. The rows come from sub=getnettopology.
  //
  // SERVER-SIDE. The server applies the filters, the search, the sort and
  // the paging, inside the user's host site boundary. No rowGroup: on a
  // server-side grid it groups within one page only (see the note in
  // fog.agentactivity.list.js). The Switch column leads and the default
  // order is Switch, Port, Host, so the rows of one switch sit together.
  //
  // EVERY COLUMN IS ESCAPED. The switch sends the LLDP text, so it is
  // hostile. The one column that builds markup, the host link, escapes the
  // host name and casts the id to a number.
  var $table = $('#nettopology-table');

  if (!$table.length) {
    return;
  }

  // The filter selects, as the extra fields the server reads.
  function filterValues() {
    var out = {};
    $('.topology-filter').each(function() {
      out[this.name] = $(this).val() || '';
    });
    return out;
  }

  // The Copy and CSV buttons of the report toolbar: both apply
  // fogFormulaSafeExport. Not its Excel button, which skips that guard.
  function reportButton(extend) {
    return reportButtons.filter(function(b) {
      return b && b.extend === extend;
    })[0];
  }

  // Every row the filters and the search match, not just this page. A GET
  // download: nettopologyexport reads the same filter fields, and the
  // search as plain text.
  var csvAllButton = {
    text: '<i class="far fa-file-excel"></i> CSV (All)',
    titleAttr: 'Export every row this page matches, not just this page',
    action: function(e, dt) {
      var params = filterValues();
      params.node = 'network';
      params.sub = 'nettopologyexport';
      params.search = dt.search() || '';
      window.location.href = '../management/index.php?' + $.param(params);
    }
  };

  var table = $table.registerTable(function() {}, {
    order: [[0, 'asc'], [1, 'asc'], [2, 'asc']],
    rowId: 'id',
    processing: true,
    serverSide: true,
    select: false,
    buttons: [
      reportButton('copy'),
      reportButton('csv'),
      csvAllButton,
      reportButton('colvis'),
      {
        name: 'fogRefresh',
        text: '<i class="fas fa-arrows-rotate"></i> Refresh',
        action: function(e, dt) {
          dt.clear().draw();
          dt.ajax.reload();
        }
      }
    ],
    ajax: {
      url: '../management/index.php?node=network&sub=getnettopology',
      type: 'post',
      data: function(d) {
        return $.extend(d, filterValues());
      }
    },
    columns: [
      $.escapedColumn('switch'),
      $.escapedColumn('port'),
      {
        data: 'hostName',
        render: function(d, t, row) {
          if (t !== 'display') {
            return d;
          }
          var id = parseInt(row.hostID, 10) || 0;
          return '<a href="../management/index.php?node=host&sub=edit&id=' +
            id + '">' + $.escapeHtml(d === null ? '' : String(d)) + '</a>';
        }
      },
      $.escapedColumn('interface'),
      $.escapedColumn('mac'),
      $.escapedColumn('portDescr'),
      $.escapedColumn('vlan'),
      $.escapedColumn('speed'),
      $.escapedColumn('duplex'),
      $.escapedColumn('date')
    ]
  });

  // A filter change asks the server again, from the first page.
  $('.topology-filter').on('change', function() {
    table.ajax.reload();
  });
})(jQuery);
