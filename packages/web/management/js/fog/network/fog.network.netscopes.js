(function($) {
  // DHCP scopes (#2313). Auto-loaded by the js/fog/<node>/fog.<node>.<sub>.js
  // convention on the DHCP Scopes page, and on no other page.
  //
  // The rows are printed by the server and escaped there; the buttons read the
  // row from data attributes, which are text. Every write goes to
  // sub=netscopes, and the server checks the permission, the CSRF token and
  // every value again.
  var url = '../management/index.php?node=network&sub=netscopes',
    modal = $('#scopeModal'),
    delModal = $('#scopeDeleteModal'),
    fields = ['name', 'description', 'vlan', 'kind', 'interface', 'network',
      'prefix', 'rangeStart', 'rangeEnd', 'router', 'dns', 'leaseTime',
      'regProfileID'],
    deleteId = 0;

  function clearErrors() {
    modal.find('.is-invalid').removeClass('is-invalid');
    modal.find('.invalid-feedback').text('');
    $('#scope-error').addClass('d-none').text('');
  }
  // The interface select is for the Direct kind only. A Relay scope sends an
  // empty interface, which the server requires.
  function showKind() {
    var direct = $('#scope-kind').val() === 'direct';
    $('#scope-interface-row').toggleClass('d-none', !direct);
    if (!direct) {
      $('#scope-interface').val('');
    }
  }
  function openForm(action, row) {
    clearErrors();
    $('#scope-action').val(action);
    $('#scope-id').val(row.id || 0);
    $.each(fields, function(i, field) {
      $('#scope-' + field).val(row[field] || '');
    });
    if (!row.kind) {
      $('#scope-kind').val('relay');
    }
    showKind();
    modal.modal('show');
  }
  function rowOf(tr) {
    var row = {id: tr.attr('data-id')};
    $.each(fields, function(i, field) {
      row[field] = tr.attr('data-' + field.toLowerCase());
    });
    return row;
  }

  $('#scope-kind').on('change', showKind);
  $('#scopeAdd').on('click', function(e) {
    e.preventDefault();
    openForm('add', {});
  });
  $('#scopesTable').on('click', '.scope-edit', function(e) {
    e.preventDefault();
    openForm('edit', rowOf($(this).closest('tr')));
  });
  $('#scopesTable').on('click', '.scope-delete', function(e) {
    e.preventDefault();
    deleteId = $(this).closest('tr').attr('data-id');
    delModal.modal('show');
  });
  $('#scopeDeleteConfirm').on('click', function(e) {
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
  $('#scopesTable').on('click', '.scope-toggle', function(e) {
    e.preventDefault();
    var tr = $(this).closest('tr');
    $.apiCall('post', url, {
      action: 'toggle',
      id: tr.attr('data-id'),
      enabled: tr.attr('data-enabled') === '1' ? 0 : 1
    }, function(err) {
      if (!err) {
        window.location.reload();
      }
    });
  });
  $('#scopeSave').on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    clearErrors();
    btn.prop('disabled', true);
    $.apiCall('post', url, $('#scope-form').serialize(), function(err, data) {
      btn.prop('disabled', false);
      if (!err) {
        modal.modal('hide');
        window.location.reload();
        return;
      }
      // apiCall has already shown the server's message. The fields get theirs.
      var errors = (data && data.errors) || {};
      $.each(errors, function(field, text) {
        var input = $('#scope-' + field);
        if (!input.length) {
          // A reason with no field of its own, such as too many scopes.
          $('#scope-error').removeClass('d-none').text(String(text));
          return;
        }
        input.addClass('is-invalid');
        modal.find('.invalid-feedback[data-field="' + field + '"]')
          .text(String(text));
      });
    });
  });
})(jQuery);
