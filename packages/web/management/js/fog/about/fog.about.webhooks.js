(function($) {
  // The Webhooks pane under FOG Configuration. Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention, so nothing registers this
  // file. Driven by registerTable() like the API token grid, and for the same
  // reason: the rows come from sub=webhooklist, not from sub=list.
  //
  // CLIENT-SIDE (no serverSide flag): the endpoint returns every visible row
  // once. The number of webhook endpoints on a server is small.
  //
  // The signing secret is shown in #webhookSecretModal and nowhere else. It
  // is not kept in a variable, a data attribute or localStorage, and
  // closing the modal clears the field: the server cannot show it again and
  // neither can this page.
  var table,
    deliveries = null,
    deliveriesFor = 0,
    deleteBtn = $('#deleteSelected'),
    createBtn = $('#webhookCreate'),
    createModal = $('#webhookCreateModal'),
    editModal = $('#webhookEditModal'),
    rotateModal = $('#webhookRotateModal'),
    deliveriesModal = $('#webhookDeliveriesModal'),
    secretModal = $('#webhookSecretModal'),
    secretField = $('#webhook-secret-value'),
    texts = $('#webhook-texts').data(),
    base = '../management/index.php?node=about&sub=',
    editID = 0,
    rotateID = 0;

  function disableButtons(disable) {
    deleteBtn.prop('disabled', disable);
  }
  disableButtons(true);

  // The checked events of a form, by id prefix.
  function readEvents(prefix) {
    return $('#' + prefix + '-events .webhook-event:checked')
      .map(function() { return this.value; })
      .get();
  }
  // The fields every create and edit request carries. eventsSent tells the
  // server "none ticked" from "not sent": a form posts no events[] at all
  // when no box is ticked.
  function readForm(prefix) {
    var data = {
      url: $.trim($('#' + prefix + '-url').val() || ''),
      name: $.trim($('#' + prefix + '-name').val() || ''),
      enabled: $('#' + prefix + '-enabled').prop('checked') ? 1 : 0,
      eventsSent: 1
    };
    var events = readEvents(prefix);
    if (events.length > 0) {
      data.events = events;
    }
    return data;
  }
  function fillForm(prefix, row) {
    var list = row.eventList || [];
    $('#' + prefix + '-url').val(row.url);
    $('#' + prefix + '-name').val(row.name);
    $('#' + prefix + '-enabled').prop('checked', row.enabled > 0);
    $('#' + prefix + '-events .webhook-event').each(function() {
      $(this).prop('checked', list.indexOf(this.value) !== -1);
    });
  }
  function showSecret(secret) {
    secretField.val(secret);
    secretModal.modal('show');
  }

  table = $('#dataTable').registerTable(function(selected) {
    disableButtons(selected.count() === 0);
  }, {
    order: [[0, 'asc']],
    rowId: 'id',
    ajax: {
      url: base + 'webhooklist',
      type: 'post'
    },
    // The name and the URL are typed by whoever made the endpoint, so each
    // text column escapes on display ($.escapedColumn); sort and search keep
    // the raw value.
    columns: [
      $.escapedColumn('name'),
      $.escapedColumn('url'),
      $.escapedColumn('events'),
      {data: 'enabled'},
      {data: 'paused'},
      {data: 'deadCount'},
      {data: 'id', orderable: false}
    ],
    columnDefs: [
      {
        // Enabled: the check and cross pair of the user list.
        render: function(data, type) {
          if (type !== 'display') {
            return data;
          }
          if (data > 0) {
            return '<span class="badge text-bg-success">'
              + '<i class="fas fa-circle-check"></i></span>';
          }
          return '<span class="badge text-bg-danger">'
            + '<i class="fas fa-circle-xmark"></i></span>';
        },
        targets: 3
      },
      {
        // Paused is set by the sender, so the warning badge is the one that
        // means "look at this"; an endpoint that is not paused shows nothing.
        render: function(data, type) {
          if (type !== 'display') {
            return data;
          }
          if (data > 0) {
            return '<span class="badge text-bg-warning">'
              + $.escapeHtml(String(texts.paused || '')) + '</span>';
          }
          return '';
        },
        targets: 4
      },
      {
        // The row buttons. The id is cast to a number and the labels are the
        // server's own text, escaped, so nothing typed reaches the markup.
        render: function(data, type, row) {
          var id,
            html;
          if (type !== 'display') {
            return '';
          }
          id = parseInt(data, 10) || 0;
          html = '<button type="button" class="btn btn-secondary btn-sm '
            + 'webhook-act" data-act="deliveries" data-id="' + id + '">'
            + $.escapeHtml(String(texts.deliveries || '')) + '</button> ';
          if (row.canEdit) {
            html += '<button type="button" class="btn btn-secondary btn-sm '
              + 'webhook-act" data-act="edit" data-id="' + id + '">'
              + $.escapeHtml(String(texts.edit || '')) + '</button> '
              + '<button type="button" class="btn btn-secondary btn-sm '
              + 'webhook-act" data-act="rotate" data-id="' + id + '">'
              + $.escapeHtml(String(texts.rotate || '')) + '</button> '
              + '<button type="button" class="btn btn-secondary btn-sm '
              + 'webhook-act" data-act="test" data-id="' + id + '">'
              + $.escapeHtml(String(texts.test || '')) + '</button>';
          }
          return html;
        },
        targets: 6
      }
    ]
  });

  // Create. The secret comes back in this answer only.
  createBtn.on('click', function(e) {
    e.preventDefault();
    fillForm('webhook-create', {url: '', name: '', enabled: 1, eventList: []});
    createModal.modal('show');
  });
  $('#confirmWebhookCreate').on('click', function(e) {
    e.preventDefault();
    var btn = $(this),
      data = readForm('webhook-create');
    // Checked here as well as on the server, which is the check that counts.
    if ('' === data.url) {
      $.notifyFromAPI(
        {error: String(texts.urlrequired || ''), title: 'Webhook Failed'},
        false
      );
      return;
    }
    btn.prop('disabled', true);
    $.apiCall('post', base + 'webhookcreate', data, function(err, res) {
      btn.prop('disabled', false);
      // The modal stays open on failure, holding what was typed.
      if (err || !res || !res.secret) {
        return;
      }
      $.hideModal(createModal);
      showSecret(res.secret);
    });
  });

  // The row buttons.
  $('#dataTable').on('click', '.webhook-act', function(e) {
    e.preventDefault();
    var btn = $(this),
      id = parseInt(btn.data('id'), 10) || 0,
      row = table.row('#' + id).data();
    switch (String(btn.data('act'))) {
    case 'deliveries':
      deliveriesFor = id;
      deliveriesModal.modal('show');
      break;
    case 'edit':
      if (!row) {
        return;
      }
      editID = id;
      fillForm('webhook-edit', row);
      // Resume is offered only for a paused endpoint.
      $('#webhook-edit-resume').prop('checked', false);
      $('#webhook-edit-resume-row').toggleClass('d-none', !(row.paused > 0));
      editModal.modal('show');
      break;
    case 'rotate':
      rotateID = id;
      rotateModal.modal('show');
      break;
    case 'test':
      btn.prop('disabled', true);
      $.apiCall('post', base + 'webhooktest', {webhookid: id}, function() {
        btn.prop('disabled', false);
      });
      break;
    }
  });

  $('#confirmWebhookEdit').on('click', function(e) {
    e.preventDefault();
    var btn = $(this),
      data = readForm('webhook-edit');
    data.webhookid = editID;
    if ($('#webhook-edit-resume').prop('checked')) {
      data.resume = 1;
    }
    btn.prop('disabled', true);
    $.apiCall('post', base + 'webhookedit', data, function(err) {
      btn.prop('disabled', false);
      if (err) {
        return;
      }
      $.hideModal(editModal);
      table.ajax.reload(null, false);
    });
  });

  $('#confirmWebhookRotate').on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    btn.prop('disabled', true);
    $.apiCall('post', base + 'webhookrotate', {webhookid: rotateID}, function(err, res) {
      btn.prop('disabled', false);
      if (err || !res || !res.secret) {
        return;
      }
      $.hideModal(rotateModal);
      showSecret(res.secret);
    });
  });

  // Select the secret on click, and copy it on the button. Bound here and not
  // inline: the Content Security Policy blocks inline handlers.
  secretField.on('click', function() { this.select(); });
  $('#webhookCopySecret').on('click', function(e) {
    e.preventDefault();
    var value = String(secretField.val() || '');
    function byHand() {
      secretField.trigger('focus');
      secretField[0].select();
      $.notifyFromAPI(
        {msg: String(texts.copyfailed || ''), title: 'Webhook'},
        false
      );
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(value).then(function() {
        $.notifyFromAPI(
          {msg: String(texts.copied || ''), title: 'Webhook'},
          false
        );
      }, byHand);
      return;
    }
    byHand();
  });
  // The grid reloads when the secret is DISMISSED, and the field is cleared.
  secretModal.on('hidden.bs.modal', function() {
    secretField.val('');
    table.ajax.reload(null, false);
  });

  // The delivery log of one endpoint, with Redeliver. Built when the modal
  // opens and destroyed when it closes, so it always asks for the endpoint
  // the button named.
  deliveriesModal.on('shown.bs.modal', function() {
    var columns = [
      $.escapedColumn('eventId'),
      $.escapedColumn('type'),
      $.escapedColumn('state'),
      {data: 'attempts'},
      $.escapedColumn('nextAttempt'),
      $.escapedColumn('lastStatus'),
      $.escapedColumn('lastDurationMs')
    ];
    // The snippet column exists only for a viewer who holds webhook.edit.
    if ($('#webhookDeliveriesTable thead th').length > 8) {
      columns.push($.escapedColumn('lastResponse'));
    }
    columns.push({
      data: 'id',
      orderable: false,
      // Redeliver is offered for a dead or a delivered delivery.
      render: function(data, type, row) {
        if (type !== 'display') {
          return '';
        }
        if ('dead' !== row.state && 'delivered' !== row.state) {
          return '';
        }
        return '<button type="button" class="btn btn-secondary btn-sm '
          + 'webhook-redeliver" data-id="' + (parseInt(data, 10) || 0) + '">'
          + $.escapeHtml(String(texts.redeliver || '')) + '</button>';
      }
    });
    deliveries = $('#webhookDeliveriesTable').DataTable({
      order: [[0, 'desc']],
      rowId: 'id',
      ajax: {
        url: base + 'webhookdeliveries',
        type: 'post',
        data: function(d) { d.webhookid = deliveriesFor; }
      },
      columns: columns
    });
  });
  deliveriesModal.on('hidden.bs.modal', function() {
    if (deliveries) {
      deliveries.destroy();
      $('#webhookDeliveriesTable tbody').empty();
      deliveries = null;
    }
  });
  $('#webhookDeliveriesTable').on('click', '.webhook-redeliver', function(e) {
    e.preventDefault();
    var btn = $(this);
    btn.prop('disabled', true);
    $.apiCall(
      'post',
      base + 'webhookredeliver',
      {deliveryid: parseInt(btn.data('id'), 10) || 0},
      function() {
        if (deliveries) {
          deliveries.ajax.reload(null, false);
        }
      }
    );
  });

  deleteBtn.on('click', function() {
    disableButtons(true);
    $.deleteSelected(table, function(err) {
      // The grid is fed by ajax, so pull the rows again rather than
      // redrawing a cache that still holds the deleted ones.
      table.ajax.reload(null, false);
      if (err) {
        disableButtons(false);
      }
    }, {
      node: 'about',
      url: base + 'webhookdelete',
      modal: '#webhookDeleteModal',
      confirmSel: '#confirmWebhookDelete',
      noun: 'webhook'
    });
  });
})(jQuery);
