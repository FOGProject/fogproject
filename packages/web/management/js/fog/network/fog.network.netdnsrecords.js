(function($) {
  // Network DNS records (#2267). Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention on the DNS Records page.
  //
  // The card's rows are printed by the server and escaped there; the buttons
  // carry the row in data attributes, which jQuery reads as text. Every write
  // goes to sub=netdnsrecords, and the server checks the permission, the CSRF
  // token and every value again.
  var url = '../management/index.php?node=network&sub=netdnsrecords',
    wrap = $('#dnsrecords'),
    modal = $('#dnsRecordModal'),
    delModal = $('#dnsRecordDeleteModal'),
    deleteId = 0;

  function clearErrors() {
    modal.find('.is-invalid').removeClass('is-invalid');
    modal.find('.invalid-feedback').text('');
  }
  // The labels follow the type: a host has a name and two addresses, an alias
  // has an alias and a target, a forwarder has a domain and a DNS server. The
  // IPv6 address row has its own rule: only a host has one.
  function applyType() {
    var type = $('#dnsrecord-type').val();
    $('#dnsrecord-label-name').text(wrap.data('label-name-' + type));
    $('#dnsrecord-label-value').text(wrap.data('label-value-' + type));
  }
  function openForm(action, row) {
    clearErrors();
    $('#dnsrecord-action').val(action);
    $('#dnsrecord-id').val(row.id || 0);
    $('#dnsrecord-type').val(row.type || 'host');
    $('#dnsrecord-name').val(row.name || '');
    $('#dnsrecord-value').val(row.value || '');
    $('#dnsrecord-value6').val(row.value6 || '');
    // change runs applyType() and the fields' rules.
    $('#dnsrecord-type').trigger('change');
    modal.modal('show');
  }

  $('#dnsrecord-type').on('change', applyType);
  $('#dnsRecordAdd').on('click', function(e) {
    e.preventDefault();
    openForm('add', {});
  });
  // Edit, delete and enable or disable, from the table.
  $('#dnsRecordsTable').on('click', '.dnsrecord-edit', function(e) {
    e.preventDefault();
    var tr = $(this).closest('tr');
    openForm('edit', {
      id: tr.data('id'),
      type: tr.data('type'),
      name: tr.data('name'),
      value: tr.data('value'),
      value6: tr.data('value6')
    });
  });
  $('#dnsRecordsTable').on('click', '.dnsrecord-delete', function(e) {
    e.preventDefault();
    deleteId = $(this).closest('tr').data('id');
    delModal.modal('show');
  });
  $('#dnsRecordDeleteConfirm').on('click', function(e) {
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
  $('#dnsRecordsTable').on('click', '.dnsrecord-toggle', function(e) {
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
  $('#dnsRecordSave').on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    clearErrors();
    btn.prop('disabled', true);
    $.apiCall('post', url, $('#dnsrecord-form').serialize(), function(err, data) {
      btn.prop('disabled', false);
      if (!err) {
        $.hideModal(modal);
        window.location.reload();
        return;
      }
      // apiCall has already shown the server's message. The fields get theirs.
      var errors = (data && data.errors) || {};
      $.each(errors, function(field, text) {
        $('#dnsrecord-' + field).addClass('is-invalid');
        modal.find('.invalid-feedback[data-field="' + field + '"]')
          .text(String(text));
      });
    });
  });
})(jQuery);
