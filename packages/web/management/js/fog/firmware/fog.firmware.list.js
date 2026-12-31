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

  function componentHistoryLink(row, label) {
    var host = parseInt(row.hostID, 10) || 0,
      component = String(row.deviceID || '');
    if (!host || !/^[0-9a-f]{40}$/.test(component)) {
      return '';
    }
    return '<a href="?node=firmware&historyHost=' + host + '&historyDevice='
      + component + '#firmware-tab-history">' + $.escapeHtml(label) + '</a>';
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
    fogSyncActionBox(table);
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
    byHost = $('#firmware-by-host'),
    texts = $('#firmware-by-host-texts').data() || {},
    devicesModal = $('#firmware-by-host-modal'),
    devicesBox = $('#firmware-by-host-devices'),
    // Goes up when the devices dialog opens and when it closes.
    opening = 0,
    // The shared grid setup, like every other list: Refresh, infinite scroll,
    // column visibility and a saved layout. The shared column search
    // sends its filters with the paged request.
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
        {
          data: 'status',
          searchable: false,
          orderable: false,
          render: function(d, t, row) {
            return t === 'display'
              ? $.escapeHtml(d || '') + ' · ' + componentHistoryLink(row, texts.history)
              : d;
          }
        },
        escaped('date'),
        escaped('policy')
      ],
      order: [[0, 'asc']],
      select: false,
      processing: true,
      serverSide: true,
      // Both lists of this card keep their start height. The releases card
      // above them takes the window, so they would get the smallest box.
      scrollFixed: true,
      ajax: readFrom('getHostDeviceList')
    }),
    byHostTable;

  // Where a table of the Host devices card reads its rows. The checkbox above
  // the tabs acts on both tables.
  function readFrom(sub) {
    return {
      url: base + sub,
      type: 'post',
      data: function(request) {
        request.offeredOnly = offeredOnly.is(':checked');
      }
    };
  }

  // The title of the devices dialog, and the name of the button that opens it.
  function devicesOf(host) {
    return String(texts.devicesof || '').replace('%s', function() {
      return host === null ? '' : String(host);
    });
  }

  // The By host table: one row per host. The host cell of a host with
  // reported devices holds the button that opens them in a dialog. Its classes
  // add no height: infinite scroll needs one height for all rows.
  function byHostCell(d, t, row) {
    var link = hostLink.render(d, t, row);
    if (t !== 'display' || !(row.devices > 0)) {
      return link;
    }
    return '<button type="button" class="btn btn-sm btn-link p-0 border-0 lh-1'
      + ' align-top me-2 firmware-by-host-open" aria-haspopup="dialog" aria-label="'
      + $.escapeHtml(devicesOf(d))
      + '"><i class="fas fa-list" aria-hidden="true"></i></button>' + link;
  }

  // Never shown and always empty: the search box and the Filter button find a
  // host by one of its devices through these columns.
  function searchOnly(field) {
    return {
      data: field,
      visible: false,
      orderable: false,
      className: 'noVis',
      defaultContent: ''
    };
  }

  // The search box skips the two counts, or a search for "2" would list each
  // host with two devices.
  byHost.on('preXhr.dt', function(e, settings, request) {
    $.each(request.columns || [], function(i, column) {
      if (column.data === 'devices' || column.data === 'updates') {
        column.globalSearch = false;
      }
    });
  });

  byHostTable = byHost.registerTable(null, {
    // The same order as the headers that FirmwareManagement::index() draws.
    columns: [
      {data: 'host', className: 'noVis', render: byHostCell},
      escaped('manufacturer'),
      escaped('model'),
      escaped('hardwareModel'),
      // Hidden at first. Column Visibility shows it.
      $.extend(escaped('biosVendor'), {visible: false}),
      escaped('biosVersion'),
      escaped('biosDate'),
      escaped('devices'),
      {
        data: 'updates',
        render: function(d, t, row) {
          return t === 'display' ? $.escapeHtml(row.updatesText) : d;
        }
      },
      escaped('date'),
      escaped('policy'),
      searchOnly('device'),
      searchOnly('vendor'),
      searchOnly('installed'),
      searchOnly('offered')
    ],
    order: [[0, 'asc']],
    select: false,
    processing: true,
    serverSide: true,
    // A narrow screen scrolls the table sideways, and no row opens below itself.
    responsive: false,
    scrollFixed: true,
    ajax: readFrom('getHostFirmwareList')
  });

  // The devices of one host, one row per device and offered release. Every
  // cell escapes: the text comes from a machine on the network.
  function devicesHtml(rows) {
    var html = '<table class="table table-sm mb-0"><thead><tr>';
    if (!rows.length) {
      return $.escapeHtml(texts.none);
    }
    $.each(['device', 'vendor', 'installed', 'offered', 'decision', 'status', 'reported', 'history'], function(i, key) {
      html += '<th>' + $.escapeHtml(texts[key]) + '</th>';
    });
    html += '</tr></thead><tbody>';
    $.each(rows, function(i, row) {
      html += '<tr>';
      $.each([
        row.device,
        row.vendor,
        row.installed,
        row.offered,
        row.decision,
        row.status,
        row.date__display || row.date
      ], function(j, value) {
        html += '<td>' + $.escapeHtml(value) + '</td>';
      });
      html += '<td>' + componentHistoryLink(row, texts.history) + '</td></tr>';
    });
    return html + '</tbody></table>';
  }

  byHost.on('click', '.firmware-by-host-open', function() {
    var row = byHostTable.row($(this).closest('tr')).data(),
      mine = ++opening;
    // An answer counts only for the newest opening, and only while the dialog
    // has not closed since.
    function show(html) {
      if (mine === opening) {
        devicesBox.html(html);
      }
    }
    function failed() {
      show('<span class="text-danger">' + $.escapeHtml(texts.failed) + '</span>');
    }
    $('#firmware-by-host-title').text(devicesOf(row.host));
    devicesBox.text(texts.loading || '');
    devicesModal.modal('show');
    $.ajax({
      url: base + 'getHostDeviceList',
      type: 'post',
      dataType: 'json',
      data: {hostID: row.hostID}
    }).done(function(res) {
      if (!res || !Array.isArray(res.data)) {
        failed();
        return;
      }
      show(devicesHtml(res.data));
    }).fail(failed);
  });
  devicesModal.on('hide.bs.modal', function() {
    opening++;
  });

  offeredOnly.on('change', function() {
    deviceTable.draw();
    byHostTable.draw();
  });

  var historyParams = new URLSearchParams(window.location.search);
  $('#firmware-update-history').registerTable(null, {
    columns: [
      escaped('host'),
      escaped('component'),
      escaped('previousVersion'),
      escaped('targetVersion'),
      escaped('checkedVersion'),
      escaped('result'),
      escaped('reason'),
      escaped('observedAt'),
      {
        data: 'task',
        render: function(d, t) {
          var id = parseInt(d, 10) || 0;
          return t === 'display' && id
            ? '<a href="?node=task&firmwareTask=' + id + '#logs">' + id + '</a>'
            : (d || '');
        }
      }
    ],
    order: [[7, 'desc']],
    serverSide: true,
    processing: true,
    select: false,
    ajax: {
      url: base + 'getFirmwareHistory',
      type: 'post',
      data: function(request) {
        ['historyHost', 'historyDevice'].forEach(function(key) {
          if (historyParams.has(key)) {
            request[key] = historyParams.get(key);
          }
        });
      }
    }
  });
  if (window.location.hash === '#firmware-tab-history') {
    $('[data-bs-toggle="tab"][href="#firmware-tab-history"]').tab('show');
  }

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
