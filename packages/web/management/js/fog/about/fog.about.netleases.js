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
  var canEdit = $('#reservations').data('canEdit') === 1,
    // The translated label, printed by the server beside the permission flag.
    reserveLabel = String($('#reservations').data('reserveLabel') || ''),
    url = '../management/index.php?node=about&sub=netreservations',
    modal = $('#reservationModal'),
    delModal = $('#reservationDeleteModal'),
    deleteId = 0;

  var table = $('#dataTable').registerTable(function() {}, {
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
      },
      // Reserve. A button only on a page where the server allowed a
      // reservation (data-can-edit on #reservations). The row's own values
      // are read back from the table row in the click handler below.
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

  // The Reservations card (#2267 phase 4b). Its rows are printed by the
  // server and escaped there; the buttons carry the row in data attributes,
  // which jQuery reads as text. Every write goes to sub=netreservations, and
  // the server checks the permission, the CSRF token and every value again.
  function clearErrors() {
    modal.find('.is-invalid').removeClass('is-invalid');
    modal.find('.invalid-feedback').text('');
  }
  function openForm(action, row) {
    clearErrors();
    $('#reservation-action').val(action);
    $('#reservation-id').val(row.id || 0);
    $('#reservation-family').val(row.family || 'v4');
    $('#reservation-client').val(row.client || '');
    $('#reservation-address').val(row.address || '');
    $('#reservation-hostname').val(row.hostname || '');
    modal.modal('show');
  }

  $('#reservationAdd').on('click', function(e) {
    e.preventDefault();
    openForm('add', {});
  });
  // Edit, delete and enable or disable, from the Reservations table.
  $('#reservationsTable').on('click', '.reservation-edit', function(e) {
    e.preventDefault();
    var tr = $(this).closest('tr');
    openForm('edit', {
      id: tr.data('id'),
      family: tr.data('family'),
      client: tr.data('client'),
      address: tr.data('address'),
      hostname: tr.data('hostname')
    });
  });
  $('#reservationsTable').on('click', '.reservation-delete', function(e) {
    e.preventDefault();
    deleteId = $(this).closest('tr').data('id');
    delModal.modal('show');
  });
  $('#reservationDeleteConfirm').on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    btn.prop('disabled', true);
    $.apiCall('post', url, {action: 'delete', id: deleteId}, function(err) {
      btn.prop('disabled', false);
      if (!err) {
        delModal.modal('hide');
        window.location.reload();
      }
    });
  });
  $('#reservationsTable').on('click', '.reservation-toggle', function(e) {
    e.preventDefault();
    var tr = $(this).closest('tr');
    $.apiCall('post', url, {
      action: 'toggle',
      id: tr.data('id'),
      enabled: tr.data('enabled') === 1 ? 0 : 1
    }, function(err) {
      if (!err) {
        window.location.reload();
      }
    });
  });
  // Reserve, from a lease row: the add form, filled from the lease. The FOG
  // host's name wins over the name the client chose for itself. The server
  // checks every value, so a name it refuses shows as a field error.
  $('#dataTable').on('click', '.lease-reserve', function(e) {
    e.preventDefault();
    var row = table.row($(this).closest('tr')).data();
    if (!row) {
      return;
    }
    openForm('add', {
      family: row.familyCode,
      client: row.reserveClient,
      address: row.address,
      hostname: row.hostID > 0 && row.hostName ? row.hostName : row.hostname
    });
  });
  $('#reservationSave').on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    clearErrors();
    btn.prop('disabled', true);
    $.apiCall('post', url, $('#reservation-form').serialize(), function(err, data) {
      btn.prop('disabled', false);
      if (!err) {
        modal.modal('hide');
        window.location.reload();
        return;
      }
      // apiCall has already shown the server's message. The fields get theirs.
      var errors = (data && data.errors) || {};
      $.each(errors, function(field, text) {
        $('#reservation-' + field).addClass('is-invalid');
        modal.find('.invalid-feedback[data-field="' + field + '"]')
          .text(String(text));
      });
    });
  });
})(jQuery);
