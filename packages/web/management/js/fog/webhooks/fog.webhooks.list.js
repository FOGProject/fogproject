(function($) {
  // The Webhooks page (node `webhooks`, under API in the sidebar). Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention, so nothing registers this
  // file. Driven by $.registerListPage() like the API token grid, with its
  // own row url: the rows come from sub=webhooklist, not from sub=list.
  //
  // CLIENT-SIDE (serverSide:false): the endpoint returns every visible row
  // once. The number of webhook endpoints on a server is small.
  //
  // The signing secret is shown in #webhookSecretModal and nowhere else. It
  // is not kept in a variable, a data attribute or localStorage, and
  // closing the modal clears the field: the server cannot show it again and
  // neither can this page.
  var table,
    deliveries = null,
    deliveriesFor = 0,
    createBtn = $('#webhookCreate'),
    createModal = $('#webhookCreateModal'),
    editModal = $('#webhookEditModal'),
    rotateModal = $('#webhookRotateModal'),
    deliveriesModal = $('#webhookDeliveriesModal'),
    secretModal = $('#webhookSecretModal'),
    secretField = $('#webhook-secret-value'),
    texts = $('#webhook-texts').data(),
    base = '../management/index.php?node=' + Common.node + '&sub=',
    editID = 0,
    rotateID = 0;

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

  table = $.registerListPage({
    order: [[0, 'asc']],
    rowId: 'id',
    url: base + 'webhooklist',
    serverSide: false,
    createModal: false,
    // The grid is fed by ajax, so pull the rows again rather than redrawing
    // a cache that still holds the deleted ones.
    reloadAfterDelete: true,
    deleteOpts: {
      node: Common.node,
      url: base + 'webhookdelete',
      modal: '#webhookDeleteModal',
      confirmSel: '#confirmWebhookDelete',
      noun: 'webhook'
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
      // Responsive folds the column with the highest responsivePriority
      // first, and a column with no value gets 10000. Every column sets one,
      // as Active Tasks does (forum 18357). Actions is 1 so Deliveries, Edit,
      // Rotate and Test send stay on screen at 1280 px. The URL is the
      // longest text and folds first. Kept order: Actions, Name, Enabled,
      // Paused, Dead, Events, URL.
      {responsivePriority: 2, targets: 0},
      {responsivePriority: 10, targets: 1},
      {responsivePriority: 6, targets: 2},
      {responsivePriority: 5, targets: 5},
      {
        // Enabled: the check and cross pair of the user list.
        responsivePriority: 3,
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
        responsivePriority: 4,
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
        // Priority 1: the last column to fold (see the note above).
        responsivePriority: 1,
        // The grid cells are nowrap with an ellipsis, which clipped the four
        // buttons to "Edit ..." at 1280 px. text-wrap lets them wrap onto a
        // second line inside the cell instead.
        className: 'text-wrap',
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
        {error: String(texts.urlrequired || ''), title: String(texts.webhookfailed || '')},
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
        {msg: String(texts.copyfailed || ''), title: String(texts.webhook || '')},
        false
      );
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(value).then(function() {
        $.notifyFromAPI(
          {msg: String(texts.copied || ''), title: String(texts.webhook || '')},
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

  // The delivery log of one endpoint, with Redeliver selected under the rows.
  // Built when the modal opens and destroyed when it closes, so it always
  // asks for the endpoint the button named.
  //
  // A viewer who holds webhook.edit gets a leading checkbox column and the
  // Redeliver selected button (the server draws both, so the button being on
  // the page says the column is there). A row click opens the attempts, so a
  // row is picked at its first cell only. Redeliver applies to a dead or a
  // delivered delivery; the button is live when every selected one is.
  var redeliverBtn = $('#webhookRedeliverSelected');

  function redeliverable(row) {
    return 'dead' === row.state || 'delivered' === row.state;
  }
  function onDeliverySelect(selected) {
    var ok = selected.count() > 0;
    selected.data().each(function(row) {
      if (!redeliverable(row)) {
        ok = false;
      }
    });
    redeliverBtn.prop('disabled', !ok);
  }
  deliveriesModal.on('shown.bs.modal', function() {
    var withEdit = redeliverBtn.length > 0,
      // Every column index below moves right by one for the checkbox column.
      lead = withEdit ? 1 : 0,
      columns = withEdit ? [{
        data: null,
        orderable: false,
        searchable: false,
        defaultContent: '',
        className: 'select-checkbox'
      }] : [];
    columns.push(
      $.escapedColumn('eventId'),
      $.escapedColumn('type'),
      $.escapedColumn('state'),
      {data: 'attemptCount'},
      $.escapedColumn('nextAttempt'),
      $.escapedColumn('lastStatus'),
      $.escapedColumn('lastDurationMs')
    );
    // The snippet column exists only for a viewer who holds webhook.edit.
    if (withEdit) {
      columns.push($.escapedColumn('lastResponse'));
    }
    // registerTable(), like every other grid, for the shared toolbar, the
    // saved column layout and the escaping of cell data. The column set
    // varies with the viewer's permission and the targets below are
    // positions, so the columns stay put.
    redeliverBtn.prop('disabled', true);
    deliveries = $('#webhookDeliveriesTable').registerTable(
      withEdit ? onDeliverySelect : null,
      {
        order: [[lead, 'desc']],
        rowId: 'id',
        select: withEdit ? {style: 'multi', selector: 'td:first-child'} : false,
        // A row opens its attempts as a child row. Responsive owns that child
        // slot and Scroller assumes one row height, so both stay off here.
        responsive: false,
        scroller: false,
        colReorder: false,
        stateSave: false,
        ajax: {
          url: base + 'webhookdeliveries',
          type: 'post',
          data: function(d) { d.webhookid = deliveriesFor; }
        },
        columns: columns,
        // Responsive folds the highest responsivePriority first. Kept order:
        // State, Last Status, Type, Event, Attempts, Next Attempt, Duration,
        // Last Response.
        columnDefs: [
          {responsivePriority: 1, targets: 2 + lead},
          {responsivePriority: 2, targets: 5 + lead},
          {responsivePriority: 3, targets: 1 + lead},
          {responsivePriority: 4, targets: 0 + lead},
          {responsivePriority: 5, targets: 3 + lead},
          {responsivePriority: 6, targets: 4 + lead},
          {responsivePriority: 7, targets: 6 + lead},
          {responsivePriority: 8, targets: withEdit ? 7 + lead : []}
        ]
      }
    );
  });
  deliveriesModal.on('hidden.bs.modal', function() {
    if (deliveries) {
      deliveries.destroy();
      $('#webhookDeliveriesTable tbody').empty();
      deliveries = null;
    }
  });
  // Every attempt of one delivery, as the child row of the delivery log
  // (ADR 0051 Decision 2). Every value comes from the endpoint or the
  // sender, so each one is escaped. The response column exists only when the
  // server sent a response key, which it does for webhook.edit alone.
  function attemptsHtml(row) {
    var list = row.attempts || [],
      // The error and response keys are sent for webhook.edit alone: a guard
      // reason can name an internal address.
      withResponse = list.length > 0 && list[0].hasOwnProperty('response'),
      html;
    if (list.length < 1) {
      return '<p class="mb-0">' + $.escapeHtml(String(texts.noattempts || '')) + '</p>';
    }
    html = '<table class="table table-sm mb-0"><thead><tr><th>'
      + $.escapeHtml(String(texts.timecol || '')) + '</th><th>'
      + $.escapeHtml(String(texts.statuscol || '')) + '</th><th>'
      + $.escapeHtml(String(texts.durationcol || '')) + '</th>'
      + (withResponse ? '<th>' + $.escapeHtml(String(texts.errorcol || '')) + '</th><th>'
        + $.escapeHtml(String(texts.responsecol || '')) + '</th>' : '')
      + '</tr></thead><tbody>';
    $.each(list, function(i, a) {
      html += '<tr><td>' + $.escapeHtml(String(a.time)) + '</td><td>'
        + $.escapeHtml(String(a.status)) + '</td><td>'
        + $.escapeHtml(String(a.durationMs)) + '</td>'
        + (withResponse ? '<td>' + $.escapeHtml(String(a.error)) + '</td><td>'
          + $.escapeHtml(String(a.response === null ? '' : a.response)) + '</td>' : '')
        + '</tr>';
    });
    return html + '</tbody></table>';
  }
  $('#webhookDeliveriesTable tbody').on('click', 'tr', function(e) {
    var tr = $(this),
      row;
    // The checkbox cell picks the row for Redeliver selected, and only that.
    if (!deliveries || $(e.target).closest('td.select-checkbox').length > 0) {
      return;
    }
    row = deliveries.row(tr);
    if (!row.data()) {
      return;
    }
    if (row.child.isShown()) {
      row.child.hide();
      tr.removeClass('shown');
      return;
    }
    row.child(attemptsHtml(row.data())).show();
    tr.addClass('shown');
  });
  redeliverBtn.on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    if (!deliveries) {
      return;
    }
    btn.prop('disabled', true);
    // One request for every selected delivery. The server takes only
    // deliveries of this endpoint, so another endpoint's id is a 404.
    $.apiCall(
      'post',
      base + 'webhookredeliver',
      {webhookid: deliveriesFor, remitems: $.getSelectedIds(deliveries)},
      function() {
        if (!deliveries) {
          return;
        }
        // A refusal keeps the selection and reloads nothing, so re-read the
        // selection to give the button back; a success reloads the rows.
        onDeliverySelect(deliveries.rows({selected: true}));
        deliveries.ajax.reload(null, false);
      }
    );
  });
})(jQuery);
