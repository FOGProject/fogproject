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
        $.hideModal(delModal);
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
  // Reserve selected, below the lease grid on the DHCP Leases page: the add
  // form, filled from the selected lease. The row is read from the lease grid
  // at click time, so this file shares no variable with
  // fog.network.netleases.js. The FOG host's name wins over the name the
  // client chose for itself. The server checks every value, so a name it
  // refuses shows as a field error.
  $('#leaseReserve').on('click', function(e) {
    e.preventDefault();
    var row = $('#dataTable').DataTable().row({selected: true}).data();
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
  // Reserve a group (#2267 slice 4). The preview is a POST that writes
  // nothing. Every cell is built with .text(): the host name, the MAC, the
  // address, the hostname and the message come from the server and from the
  // DHCP clients, and none of them is ever parsed as HTML. The commit sends
  // only the group and the MACs the user saw as "will add", each with the
  // address it showed; the server validates each of them again.
  var groupModal = $('#reservationGroupModal'),
    groupTable = $('#reservationGroupTable'),
    groupAdd = $('#reservationGroupAdd'),
    groupLabels = $('#reservationGroupLabels'),
    // MAC => the address the preview showed. The commit skips a row whose
    // address is no longer this one.
    groupPicks = {};

  function groupReset() {
    groupPicks = {};
    groupTable.addClass('d-none').find('tbody').empty();
    $('#reservationGroupEmpty').addClass('d-none');
    groupAdd.prop('disabled', true).text(groupLabels.data('reserve'));
  }
  function groupShow(data) {
    var body = groupTable.find('tbody');
    groupReset();
    $.each(data.rows || [], function(i, row) {
      var verdict = String(row.verdict),
        tr = $('<tr/>');
      tr.append($('<td/>').text(String(row.host)));
      tr.append($('<td/>').append($('<code/>').text(String(row.mac))));
      tr.append($('<td/>').text(String(row.lease)));
      tr.append($('<td/>').text(String(row.address)));
      tr.append($('<td/>').text(String(row.hostname)));
      // The verdict and the server's message are separate cells: a label
      // and a sentence are never joined here.
      tr.append($('<td/>').text(String(groupLabels.data(verdict) || verdict)));
      tr.append($('<td/>').text(String(row.message)));
      body.append(tr);
      if (verdict === 'add') {
        groupPicks[String(row.mac)] = String(row.address);
      }
    });
    if (!(data.rows || []).length) {
      $('#reservationGroupEmpty').removeClass('d-none');
      return;
    }
    groupTable.removeClass('d-none');
    var count = Object.keys(groupPicks).length;
    if (count) {
      groupAdd.prop('disabled', false)
        .text(String(groupLabels.data('reserveN')).replace('%d', count));
    }
  }
  $('#reservationGroup').on('click', function(e) {
    e.preventDefault();
    $('#reservation-group').val('');
    groupReset();
    groupModal.modal('show');
  });
  $('#reservation-group').on('change', function() {
    var group = $(this).val();
    groupReset();
    if (!group) {
      return;
    }
    // $.ajax, not $.apiCall: a preview has no message to show as a toast.
    $.ajax({
      type: 'post',
      url: url,
      cache: false,
      data: {action: 'grouppreview', group: group},
      success: function(data) {
        // A reply for a group the user has since left is dropped.
        if ($('#reservation-group').val() === group) {
          groupShow(data);
        }
      },
      error: function(jqXHR) {
        $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
      }
    });
  });
  groupAdd.on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    btn.prop('disabled', true);
    $.apiCall('post', url, {
      action: 'groupadd',
      group: $('#reservation-group').val(),
      picks: groupPicks
    }, function(err) {
      if (!err) {
        $.hideModal(groupModal);
        window.location.reload();
        return;
      }
      btn.prop('disabled', false);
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
        $.hideModal(modal);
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
