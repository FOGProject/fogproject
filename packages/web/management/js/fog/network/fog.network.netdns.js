(function($) {
  // The names added on the DNS Names page (#2313). Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention, so nothing registers this
  // file.
  //
  // The names come from sub=getnetdnsnames as plain text, and the script
  // escapes them. The same answer has the HTML of the recent requests, which
  // the server escaped. Add and Remove post to sub=netdns, and the server
  // checks the permission, the CSRF token and the name again. A post is a
  // request: the root daemon applies it.
  var url = '../management/index.php?node=network&sub=netdns',
    GRID = '#netdnsNamesTable',
    addModal = $('#netdnsAddModal'),
    addForm = $('#netdns-add-form'),
    addSend = $('#netdnsAddSend'),
    nameField = $('#netdns-name'),
    nameReason = addModal.find('.invalid-feedback[data-field="name"]'),
    removeModal = $('#netdnsRemoveModal'),
    removeBtn = $('#netdnsRemove'),
    removeConfirm = $('#netdnsRemoveConfirm'),
    // The name that the open Remove dialog asks for.
    removeName = '',
    requestsBox = $('#netdns-requests'),
    // The HTML of the recent requests: the newest answer, and the one that is
    // on the page. DataTables changes the page, so the page does not say.
    newestRequests,
    shownRequests,
    table;

  // A viewer, and a server whose certificate FOG does not issue, get no table.
  if (!$(GRID).length) {
    return;
  }

  function ticked() {
    return table.rows({selected: true}).data().toArray();
  }
  // The server takes one request at a time, so Remove takes one row.
  function syncButtons() {
    removeBtn.prop('disabled', ticked().length !== 1);
    fogSyncActionBox(table);
  }
  // Shows the reasons that have no field of their own; none hides the box.
  function showReasons(box, reasons) {
    box.toggleClass('d-none', !reasons.length).text(reasons.join(' '));
  }
  function clearAdd() {
    nameField.removeClass('is-invalid');
    nameReason.text('');
    showReasons($('#netdns-add-error'), []);
  }

  // The same answer leaves the table alone, so that a search in it stays.
  function showRequests() {
    var old = requestsBox.find('#netdnsRequestsTable');
    if (newestRequests === shownRequests) {
      return;
    }
    if (old.length && $.fn.dataTable.isDataTable(old[0])) {
      // destroy() throws while the saved layout of the table still loads.
      if (!old.DataTable().ready()) {
        old.off('init.dt.netdns').one('init.dt.netdns', function() {
          setTimeout(showRequests, 0);
        });
        return;
      }
      old.DataTable().destroy();
    }
    shownRequests = newestRequests;
    requestsBox.html(shownRequests);
    fogStartLists(requestsBox);
  }

  $(GRID).on('xhr.dt', function(e, settings, answer) {
    if (answer) {
      newestRequests = answer.requests;
      showRequests();
    }
  });
  table = $(GRID).registerTable(syncButtons, {
    serverSide: false,
    rowId: 'id',
    ajax: {
      url: '../management/index.php?node=network&sub=getnetdnsnames',
      type: 'get'
    },
    columns: [{
      data: 'name',
      type: 'string',
      render: function(d, t) {
        if (t === 'sort' || t === 'type') {
          return d;
        }
        return t === 'display' ? '<code>' + $.escapeHtml(d) + '</code>' : $.escapeHtml(d);
      }
    }]
  });

  $('#netdnsAdd').on('click', function(e) {
    e.preventDefault();
    clearAdd();
    addForm[0].reset();
    addModal.modal('show');
  });
  // Add is the submit button of the form, so Enter in the field comes here
  // too. While the button is off, neither one sends a second post.
  addForm.on('submit', function(e) {
    e.preventDefault();
    if (addSend.prop('disabled')) {
      return;
    }
    clearAdd();
    addSend.prop('disabled', true);
    $.apiCall('post', url, addForm.serialize(), function(err, data) {
      addSend.prop('disabled', false);
      if (!err) {
        $.hideModal(addModal);
        table.ajax.reload(null, false);
        return;
      }
      // apiCall has already shown the server's message.
      var other = [];
      $.each((data && data.errors) || {}, function(field, text) {
        if (field === 'name') {
          nameField.addClass('is-invalid');
          nameReason.text(String(text));
          return;
        }
        other.push(String(text));
      });
      showReasons($('#netdns-add-error'), other);
    });
  });

  // The dialog keeps the name that was ticked when it opened.
  removeBtn.on('click', function(e) {
    e.preventDefault();
    removeName = ticked()[0].name;
    $('#netdns-remove-name').text(removeName);
    showReasons($('#netdns-remove-error'), []);
    removeModal.modal('show');
  });
  removeConfirm.on('click', function(e) {
    e.preventDefault();
    removeConfirm.prop('disabled', true);
    $.apiCall('post', url, {action: 'remove', name: removeName}, function(err, data) {
      removeConfirm.prop('disabled', false);
      if (!err) {
        $.hideModal(removeModal);
        table.ajax.reload(null, false);
        return;
      }
      showReasons($('#netdns-remove-error'), $.map((data && data.errors) || {}, String));
    });
  });
})(jQuery);
