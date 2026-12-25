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
    fields = ['name', 'description', 'family', 'vlan', 'kind', 'interface',
      'network', 'prefix', 'rangeStart', 'rangeEnd', 'router', 'dns',
      'leaseTime', 'regProfileID', 'storageNodeIDs', 'bootFiles',
      'storageGroupID'],
    deleteId = 0;

  function clearErrors() {
    modal.find('.is-invalid').removeClass('is-invalid');
    modal.find('.invalid-feedback').text('');
    $('#scope-error').addClass('d-none').text('');
  }
  // The interface select is for the Direct kind only, and its row's rule
  // hides it. A Relay scope sends an empty interface, which the server
  // requires.
  function showKind() {
    if ($('#scope-kind').val() !== 'direct') {
      $('#scope-interface').val('');
    }
  }
  // An IPv6 scope is a /64, so the prefix is not typed. A site with no network
  // leaves the network and the range empty, and then the prefix is empty too:
  // the server refuses one without the other (#3688). A site-only form has no
  // range fields.
  function showPrefix() {
    var none = true;
    if ($('#scope-family').val() !== 'v6') {
      return;
    }
    $('#scope-network, #scope-rangeStart, #scope-rangeEnd').each(function() {
      none = none && $(this).val() === '';
    });
    $('#scope-prefix').val(none ? '' : '64');
  }
  // An IPv6 scope is a /64 with no router field (the row's rule hides it),
  // and its interface must hold an IPv6 address. An IPv4 scope keeps its own
  // fields. The server checks every value again.
  function showFamily() {
    var v6 = $('#scope-family').val() === 'v6',
      iface = $('#scope-interface');
    $('#scope-prefix').prop('readonly', v6);
    if (v6) {
      $('#scope-router').val('');
    }
    showPrefix();
    iface.find('option[data-v4]').each(function() {
      var opt = $(this),
        ok = opt.attr(v6 ? 'data-v6' : 'data-v4') === '1';
      opt.prop('hidden', !ok).prop('disabled', !ok);
      if (!ok && opt.is(':selected')) {
        iface.val('');
      }
    });
  }
  function openForm(action, row) {
    clearErrors();
    $('#scope-action').val(action);
    $('#scope-id').val(row.id || 0);
    $.each(fields, function(i, field) {
      if (field === 'storageNodeIDs') {
        // A multi-select: the row holds the explicit ids as a comma list, and
        // an empty list selects nothing (automatic). The form posts
        // storageNodeIDs[] with serialize().
        $('#scope-' + field).val(row[field] ? row[field].split(',') : []);
        return;
      }
      if (field === 'bootFiles') {
        // A checkbox: the row holds 1 or 0. An unchecked box is left out of
        // serialize(), which the server reads as off.
        $('#scope-bootFiles').prop('checked', row.bootFiles === '1');
        return;
      }
      $('#scope-' + field).val(row[field] || '');
    });
    if (!row.kind) {
      $('#scope-kind').val('relay');
    }
    if (!row.family) {
      $('#scope-family').val('v4');
    }
    // change runs showFamily(), showKind() and the rows' rules.
    $('#scope-family, #scope-kind').trigger('change');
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
  $('#scope-family').on('change', showFamily);
  $('#scope-network, #scope-rangeStart, #scope-rangeEnd')
    .on('input change', showPrefix);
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
        $.hideModal(delModal);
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
        $.hideModal(modal);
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
