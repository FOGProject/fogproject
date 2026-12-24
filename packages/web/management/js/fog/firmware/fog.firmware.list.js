/**
 * The Firmware page: approve, exclude or clear firmware releases (#2457).
 *
 * A client-side grid over one JSON list. Each row is one release of one
 * device, keyed by a hash the server made. A post names the keys only: the
 * server reads each group back and copies the CAB name and SHA-256 itself.
 */
(function($) {
  var form = $('#firmware-form'),
    approveBtn = $('#firmware-approve'),
    excludeBtn = $('#firmware-exclude'),
    clearBtn = $('#firmware-clear'),
    fetchBtn = $('#firmware-fetch-approved').prop('disabled', true),
    readiness = $('#firmware-readiness'),
    method = form.attr('method') || 'post',
    base = '../management/index.php?node=' + Common.node + '&sub=';

  if (!form.length) {
    return;
  }

  // Every column escapes: a device name and a version come from a machine on
  // the network, and DataTables writes cell data as HTML.
  function escaped(field) {
    return {
      data: field,
      render: function(d, t) {
        return t === 'display' ? $.escapeHtml(d === null ? '' : String(d)) : d;
      }
    };
  }

  function onSelect(selected) {
    var none = selected.count() === 0;
    approveBtn.prop('disabled', none);
    excludeBtn.prop('disabled', none);
    clearBtn.prop('disabled', none);
  }

  approveBtn.prop('disabled', true);
  excludeBtn.prop('disabled', true);
  clearBtn.prop('disabled', true);

  var table = $('#dataTable').registerTable(onSelect, {
    order: [[0, 'asc']],
    columns: [
      escaped('name'),
      escaped('vendor'),
      escaped('plugin'),
      escaped('version'),
      escaped('cab'),
      escaped('hosts'),
      escaped('state'),
      escaped('user'),
      escaped('date')
    ],
    rowId: 'key',
    processing: true,
    serverSide: false,
    ajax: {
      url: base + 'getFirmwareList',
      type: 'get',
      dataSrc: function(res) {
        readiness.html(res.readiness || '');
        fetchBtn.prop('disabled', res.offline !== false);
        return res.data;
      }
    }
  });

  function send(sub, button) {
    button.prop('disabled', true);
    $.apiCall(method, base + sub, {groups: $.getSelectedIds(table)}, function() {
      table.ajax.reload(null, false);
    });
  }

  // The Host devices table: one row per host device and offered release,
  // filtered in the browser. A second header row holds one text box per
  // column, and the checkbox keeps the rows that have an offered version.
  // Every cell escapes: the device text comes from a machine on the network.
  var devices = $('#firmware-hosts'),
    offeredOnly = $('#firmware-offered-only'),
    hostLink = {
      data: 'host',
      render: function(d, t, row) {
        return t === 'display'
          ? '<a href="?node=host&sub=edit&id=' + (parseInt(row.hostID, 10) || 0)
            + '#host-firmware">' + $.escapeHtml(d === null ? '' : String(d)) + '</a>'
          : d;
      }
    },
    // The shared grid setup, like every other list: Refresh, infinite scroll,
    // column visibility and a saved layout. No column reorder: each filter
    // box below is bound to its column by position, and a dragged column
    // would leave the box filtering the wrong one.
    deviceTable = devices.registerTable(null, {
      columns: [
        hostLink,
        escaped('manufacturer'),
        escaped('model'),
        escaped('hardwareModel'),
        escaped('device'),
        escaped('vendor'),
        escaped('installed'),
        escaped('offered'),
        escaped('decision'),
        escaped('date'),
        escaped('policy')
      ],
      order: [[0, 'asc']],
      colReorder: false,
      select: false,
      processing: true,
      serverSide: false,
      ajax: {
        url: base + 'getHostDeviceList',
        type: 'get'
      },
      initComplete: function() {
        var api = this.api(),
          row = $('<tr class="firmware-filter-row"/>');
        api.columns().every(function(i) {
          var cell = $('<th/>');
          // No click guard: DataTables sorts only from a cell carrying
          // data-dt-column, which this added row does not have.
          $('<input type="text" class="form-control form-control-sm"/>')
            .on('keyup change input', function() {
              api.column(i).search(this.value).draw();
            })
            .appendTo(cell);
          row.append(cell);
        });
        $(api.table().header()).append(row);
      }
    });

  // Keeps only the rows with an offered version when the box is ticked.
  $.fn.dataTable.ext.search.push(function(settings, data) {
    if (settings.nTable !== devices[0] || !offeredOnly.is(':checked')) {
      return true;
    }
    // Column 7 is Offered, after the Hardware model column (#2651).
    return data[7] !== '';
  });
  offeredOnly.on('change', function() {
    deviceTable.draw();
  });

  approveBtn.on('click', function() {
    send('approve', approveBtn);
  });
  excludeBtn.on('click', function() {
    send('exclude', excludeBtn);
  });
  clearBtn.on('click', function() {
    send('clear', clearBtn);
  });
  fetchBtn.on('click', function() {
    fetchBtn.prop('disabled', true);
    $.apiCall('post', base + 'fetchapproved', {}, function() {
      table.ajax.reload(null, false);
    });
  });
})(jQuery);
