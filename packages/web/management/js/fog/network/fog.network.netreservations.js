(function($) {
  // Network reservations (#2267 phase 4b). Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention on the Reservations page.
  // Page::__construct() also loads it on the DHCP Leases page, because the
  // Reserve button on a lease row opens the reservation form there. Every
  // handler below is a no-op on a page that lacks its elements.
  //
  // The Reservations card's rows are printed by the server and escaped there;
  // the buttons carry the row in data attributes, which jQuery reads as text.
  // Every write goes to sub=netreservations, and the server checks the
  // permission, the CSRF token and every value again.
  var url = '../management/index.php?node=network&sub=netreservations',
    modal = $('#reservationModal'),
    delModal = $('#reservationDeleteModal'),
    deleteId = 0;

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
    // Only Reserve on a lease sets the note: its address was moved out of
    // the ISC pool (NetworkReservations::suggestV4()).
    $('#reservation-address-note').toggleClass('d-none', !row.addressMoved);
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
  // Reserve, from a lease row on the DHCP Leases page: the add form, filled
  // from the lease. The row is read from the lease grid at click time, so
  // this file shares no variable with fog.network.netleases.js. The FOG
  // host's name wins over the name the client chose for itself. The server
  // checks every value, so a name it refuses shows as a field error.
  $('#dataTable').on('click', '.lease-reserve', function(e) {
    e.preventDefault();
    var row = $('#dataTable').DataTable().row($(this).closest('tr')).data();
    if (!row) {
      return;
    }
    openForm('add', {
      family: row.familyCode,
      client: row.reserveClient,
      // On ISC DHCP a lease address is in the pool, which ISC refuses for a
      // reservation; the server sends a free address outside it instead.
      address: row.reserveAddress || row.address,
      addressMoved: !!row.reserveAddress && row.reserveAddress !== row.address,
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
