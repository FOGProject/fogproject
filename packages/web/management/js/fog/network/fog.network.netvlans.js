(function($) {
  // VLANs (#2313). Auto-loaded by the js/fog/<node>/fog.<node>.<sub>.js
  // convention on the VLANs page, and on no other page.
  //
  // The server prints the rows, escaped, and answers the same markup for the
  // poll (?list=1), so this file builds no row. Every write goes to
  // sub=netvlans, and the server checks the permission, the CSRF token and
  // every value again. A write is a request: the root daemon applies it.
  var url = '../management/index.php?node=network&sub=netvlans',
    GRID = '#vlansTable',
    POLL_SECONDS = 3,
    modal = $('#vlanModal'),
    removeModal = $('#vlanRemoveModal'),
    removeId = 0,
    removeName = '',
    pending = $(GRID).attr('data-pending') === '1',
    busy = false,
    ticks = 0;

  function clearErrors() {
    modal.find('.is-invalid').removeClass('is-invalid');
    modal.find('.invalid-feedback').text('');
    $('#vlan-error').addClass('d-none').text('');
  }
  // The grid body is swapped whole by the server's own markup.
  function refresh() {
    if (busy || !document.querySelector(GRID)) {
      return;
    }
    busy = true;
    $.ajax({
      url: url + '&list=1',
      type: 'GET',
      dataType: 'json',
      cache: false,
      // No toast for a poll: the server may be unreachable on purpose.
      global: false,
      success: function(data) {
        $(GRID + ' tbody').html(data.html);
        pending = !!data.pending;
        $('#vlansPollNote').addClass('d-none').text('');
      },
      error: function() {
        $('#vlansPollNote').removeClass('d-none')
          .text($(GRID).attr('data-poll-error') || '');
      },
      complete: function() {
        busy = false;
      }
    });
  }
  // One timer. It counts the seconds left of an awaiting row down, and asks
  // the server every POLL_SECONDS while a row is not finished. doPageLoad()
  // clears a setInterval; the guard ends it too if the grid is gone.
  var timer = setInterval(function() {
    if (!document.querySelector(GRID)) {
      clearInterval(timer);
      return;
    }
    $(GRID + ' .vlan-left').each(function() {
      var left = Math.max(0, parseInt($(this).attr('data-left'), 10) - 1);
      $(this).attr('data-left', left).text(left);
    });
    ticks++;
    if (pending && ticks % POLL_SECONDS === 0) {
      refresh();
    }
  }, 1000);

  $('#vlanAdd').on('click', function(e) {
    e.preventDefault();
    clearErrors();
    $('#vlan-form')[0].reset();
    modal.modal('show');
  });
  $('#vlanSave').on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    clearErrors();
    btn.prop('disabled', true);
    $.apiCall('post', url, $('#vlan-form').serialize(), function(err, data) {
      btn.prop('disabled', false);
      if (!err) {
        modal.modal('hide');
        pending = true;
        refresh();
        return;
      }
      // apiCall has already shown the server's message. The fields get theirs.
      $.each((data && data.errors) || {}, function(field, text) {
        var input = $('#vlan-' + field);
        if (!input.length) {
          // A reason with no field of its own, such as another change.
          $('#vlan-error').removeClass('d-none').text(String(text));
          return;
        }
        input.addClass('is-invalid');
        modal.find('.invalid-feedback[data-field="' + field + '"]')
          .text(String(text));
      });
    });
  });

  $(GRID).on('click', '.vlan-remove', function(e) {
    e.preventDefault();
    var tr = $(this).closest('tr');
    removeId = tr.attr('data-id');
    removeName = tr.attr('data-name');
    $('#vlan-remove-name').text(removeName);
    $('#vlan-typed').val('');
    $('#vlanRemoveConfirm').prop('disabled', true);
    $('#vlan-remove-error').addClass('d-none').text('');
    removeModal.modal('show');
  });
  // Remove stays disabled until the typed name is the interface name. The
  // server compares it again.
  $('#vlan-typed').on('input', function() {
    $('#vlanRemoveConfirm').prop('disabled', $(this).val() !== removeName);
  });
  $('#vlanRemoveConfirm').on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    btn.prop('disabled', true);
    $.apiCall('post', url, {
      action: 'remove',
      id: removeId,
      typed: $('#vlan-typed').val()
    }, function(err, data) {
      if (!err) {
        removeModal.modal('hide');
        pending = true;
        refresh();
        return;
      }
      btn.prop('disabled', $('#vlan-typed').val() !== removeName);
      var texts = [];
      $.each((data && data.errors) || {}, function(field, text) {
        texts.push(String(text));
      });
      if (texts.length) {
        $('#vlan-remove-error').removeClass('d-none').text(texts.join(' '));
      }
    });
  });

  // Confirm is a new request. It reaches the server only if the administrator
  // can still reach it, which is what the server waits for.
  $(GRID).on('click', '.vlan-confirm', function(e) {
    e.preventDefault();
    var btn = $(this);
    btn.prop('disabled', true);
    $.apiCall('post', url, {
      action: 'confirm',
      id: btn.closest('tr').attr('data-id')
    }, function() {
      pending = true;
      refresh();
    });
  });
})(jQuery);
