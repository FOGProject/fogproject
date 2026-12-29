(function($) {
  // The edit page of one webhook (?node=webhooks&sub=edit&id=N). Auto-loaded
  // by the js/fog/<node>/fog.<node>.<sub>.js convention.
  //
  // Tabs: General (Update, Test send), Secret (Rotate secret) and Deliveries
  // (the log, with Redeliver selected under the rows). Each action posts to
  // the same sub the old row button posted to, so each keeps its own gate:
  // webhookedit, webhooktest, webhookrotate and webhookredeliver, all
  // webhook.edit.
  //
  // The signing secret is shown in #webhookSecretModal and nowhere else. It
  // is not kept in a variable, a data attribute or localStorage, and closing
  // the modal clears the field.
  var webhookID = parseInt(Common.id, 10) || 0,
    deliveries = null,
    card = $('#webhook-general-card'),
    updateBtn = $('#webhook-edit-update'),
    testBtn = $('#webhook-edit-test'),
    rotateModal = $('#webhookRotateModal'),
    secretModal = $('#webhookSecretModal'),
    secretField = $('#webhook-secret-value'),
    redeliverBtn = $('#webhookRedeliverSelected'),
    texts = $('#webhook-texts').data(),
    base = '../management/index.php?node=' + Common.node + '&sub=',
    originalName = '';

  // The checked events of the form.
  function readEvents() {
    return $('#webhook-edit-events .webhook-event:checked')
      .map(function() { return this.value; })
      .get();
  }
  // eventsSent tells the server "none ticked" from "not sent": a form posts
  // no events[] at all when no box is ticked.
  function readForm() {
    var data = {
      url: $.trim($('#webhook-edit-url').val() || ''),
      name: $.trim($('#webhook-edit-name').val() || ''),
      enabled: $('#webhook-edit-enabled').prop('checked') ? 1 : 0,
      apiVersion: $('#webhook-edit-api-version').val(),
      eventsSent: 1
    };
    var events = readEvents();
    if (events.length > 0) {
      data.events = events;
    }
    return data;
  }
  function fillForm(row) {
    var list = row.eventList || [];
    $('#webhook-edit-url').val(row.url);
    $('#webhook-edit-name').val(row.name);
    $('#webhook-edit-enabled').prop('checked', row.enabled > 0);
    $('#webhook-edit-api-version').val(row.apiVersion);
    $('#webhook-edit-events .webhook-event').each(function() {
      $(this).prop('checked', list.indexOf(this.value) !== -1);
    });
  }
  // The row the server drew the page from. The secret is not in it.
  var fill = card.data('fill') || {};
  fillForm(fill);
  originalName = String(fill.name || '');

  // General: Update.
  updateBtn.on('click', function(e) {
    e.preventDefault();
    var data = readForm();
    // Checked here as well as on the server, which is the check that counts.
    if ('' === data.url) {
      $.notifyFromAPI(
        {error: String(texts.urlrequired || ''), title: String(texts.webhookfailed || '')},
        false
      );
      return;
    }
    data.webhookid = webhookID;
    if ($('#webhook-edit-resume').prop('checked')) {
      data.resume = 1;
    }
    updateBtn.prop('disabled', true);
    $.apiCall('post', base + 'webhookedit', data, function(err) {
      updateBtn.prop('disabled', false);
      if (err) {
        return;
      }
      // A resumed endpoint is no longer paused.
      if (data.resume) {
        $('#webhook-edit-resume').prop('checked', false);
        $('#webhook-edit-resume-row').addClass('d-none');
      }
      // Follow a rename in the page title, as the other edit pages do.
      if (data.name !== originalName) {
        fogRenameTitle(originalName, data.name);
        originalName = data.name;
      }
    });
  });

  // General: Test send queues one signed test message.
  testBtn.on('click', function(e) {
    e.preventDefault();
    testBtn.prop('disabled', true);
    $.apiCall('post', base + 'webhooktest', {webhookid: webhookID}, function() {
      testBtn.prop('disabled', false);
    });
  });

  // Secret: Rotate secret asks first, then shows the new secret once.
  $('#webhook-rotate').on('click', function(e) {
    e.preventDefault();
    rotateModal.modal('show');
  });
  $('#confirmWebhookRotate').on('click', function(e) {
    e.preventDefault();
    var btn = $(this);
    btn.prop('disabled', true);
    $.apiCall('post', base + 'webhookrotate', {webhookid: webhookID}, function(err, res) {
      btn.prop('disabled', false);
      if (err || !res || !res.secret) {
        return;
      }
      $.hideModal(rotateModal);
      secretField.val(res.secret);
      secretModal.modal('show');
    });
  });
  // Select the secret on click, and copy it on the button. Bound here and not
  // inline: the Content Security Policy blocks inline handlers. The list page
  // binds the same two handlers for its own copy of the modal: a page loads
  // one script of its own, so each carries them.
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
  // Dismissing the secret clears the field.
  secretModal.on('hidden.bs.modal', function() {
    secretField.val('');
  });

  // Deliveries: the log of this endpoint, with Redeliver selected under the
  // rows. Built the first time the tab is shown: a DataTable made inside a
  // hidden tab pane measures its columns at zero width.
  //
  // A click on a row selects it, as in every list. The arrow in the first cell
  // opens the attempts. Redeliver selected is drawn for a viewer who holds
  // webhook.edit, and this page is that viewer's alone.
  // Redeliver applies to a dead or a delivered delivery; the button is live
  // when every selected one is.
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
  function buildDeliveries() {
    if (deliveries) {
      return;
    }
    // registerTable(), like every other grid, for the shared toolbar and the
    // escaping of cell data. Responsive owns the child-row slot that the
    // attempts use and Scroller assumes one row height, so both stay off.
    deliveries = $('#webhookDeliveriesTable').registerTable(
      onDeliverySelect,
      {
        order: [[1, 'desc']],
        rowId: 'id',
        select: {style: 'multi+shift', selector: 'td:not(.webhook-attempts)'},
        responsive: false,
        scroller: false,
        colReorder: false,
        stateSave: false,
        ajax: {
          url: base + 'webhookdeliveries',
          type: 'post',
          data: function(d) { d.webhookid = webhookID; }
        },
        columns: [
          {
            data: null,
            orderable: false,
            searchable: false,
            defaultContent: '',
            className: 'webhook-attempts noVis',
            render: function() {
              return '<button type="button" class="btn btn-sm btn-link p-0" aria-expanded="false" aria-label="'
                + $.escapeHtml(String(texts.showattempts || ''))
                + '"><i class="fas fa-chevron-right" aria-hidden="true"></i></button>';
            }
          },
          $.escapedColumn('eventId'),
          $.escapedColumn('type'),
          $.escapedColumn('state'),
          {data: 'attemptCount'},
          $.escapedColumn('nextAttempt'),
          $.escapedColumn('lastStatus'),
          $.escapedColumn('lastDurationMs'),
          $.escapedColumn('lastResponse')
        ]
      }
    );
    // Nothing is selected yet. Set after the grid is built: registerTable
    // runs the select callback only on a selection change, so the button
    // would otherwise keep whatever state it had.
    onDeliverySelect(deliveries.rows({selected: true}));
  }
  $('a[href="#webhook-deliveries"]').on('shown.bs.tab', buildDeliveries);

  // Every attempt of one delivery, as the child row of the delivery log
  // (ADR 0051 Decision 2). Every value comes from the endpoint or the
  // sender, so each one is escaped. The response column exists only when the
  // server sent a response key, which it does for webhook.edit alone.
  function attemptsHtml(row) {
    var list = row.attempts || [],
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
  $('#webhookDeliveriesTable tbody').on('click', 'td.webhook-attempts', function() {
    var tr = $(this).closest('tr'),
      row = deliveries.row(tr),
      open = !row.child.isShown();
    // Whole icon names: the icon audit reads the string as it is written.
    $(this).find('button').attr('aria-expanded', open ? 'true' : 'false')
      .find('i').attr('class', open ? 'fas fa-chevron-down' : 'fas fa-chevron-right');
    if (open) {
      row.child(attemptsHtml(row.data())).show();
    } else {
      row.child.hide();
    }
    tr.toggleClass('shown', open);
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
      {webhookid: webhookID, remitems: $.getSelectedIds(deliveries)},
      function() {
        // A refusal keeps the selection and reloads nothing, so re-read the
        // selection to give the button back; a success reloads the rows.
        onDeliverySelect(deliveries.rows({selected: true}));
        deliveries.ajax.reload(null, false);
      }
    );
  });
})(jQuery);
