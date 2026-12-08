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
      type: 'get'
    }
  });

  function send(sub, button) {
    button.prop('disabled', true);
    $.apiCall(method, base + sub, {groups: $.getSelectedIds(table)}, function() {
      table.ajax.reload(null, false);
    });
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
})(jQuery);
