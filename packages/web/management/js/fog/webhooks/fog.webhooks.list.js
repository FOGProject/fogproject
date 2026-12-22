(function($) {
  // The Webhooks page (node `webhooks`, under API in the sidebar). Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention, so nothing registers this
  // file. Driven by $.registerListPage() like the API token grid, with its
  // own row url: the rows come from sub=webhooklist, not from sub=list.
  //
  // No button sits in a row (rule R2). The name links to the edit page
  // (sub=edit), which holds Update, Test send, Rotate and the deliveries log.
  // A viewer without webhook.edit has no edit page: the name is plain text,
  // and View deliveries below the rows opens the log read only.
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
    deliveriesModal = $('#webhookDeliveriesModal'),
    viewBtn = $('#webhookViewDeliveries'),
    secretModal = $('#webhookSecretModal'),
    secretField = $('#webhook-secret-value'),
    texts = $('#webhook-texts').data(),
    base = '../management/index.php?node=' + Common.node + '&sub=';

  // The checked events of a form, by id prefix.
  function readEvents(prefix) {
    return $('#' + prefix + '-events .webhook-event:checked')
      .map(function() { return this.value; })
      .get();
  }
  // The fields every create request carries. eventsSent tells the server
  // "none ticked" from "not sent": a form posts no events[] at all when no
  // box is ticked.
  function readForm(prefix) {
    var data = {
      url: $.trim($('#' + prefix + '-url').val() || ''),
      name: $.trim($('#' + prefix + '-name').val() || ''),
      enabled: $('#' + prefix + '-enabled').prop('checked') ? 1 : 0,
      apiVersion: $('#' + prefix + '-api-version').val(),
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
    $('#' + prefix + '-api-version').val(row.apiVersion);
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
    // View deliveries acts on exactly one selected row.
    onSelect: function(selected) {
      viewBtn.prop('disabled', selected.count() !== 1);
    },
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
      {
        // The name links to the edit page for a viewer who holds
        // webhook.edit (the server sends canEdit); for anyone else it is
        // plain text. The id is cast to a number and the name is escaped.
        data: 'name',
        render: function(data, type, row) {
          var name;
          if (type !== 'display') {
            return data;
          }
          name = $.escapeHtml(data === null ? '' : String(data));
          if (!row.canEdit) {
            return name;
          }
          return '<a href="' + base + 'edit&id=' + (parseInt(row.id, 10) || 0)
            + '">' + name + '</a>';
        }
      },
      $.escapedColumn('url'),
      $.escapedColumn('events'),
      {data: 'enabled'},
      {data: 'paused'},
      {data: 'deadCount'},
      $.escapedColumn('apiVersion')
    ],
    columnDefs: [
      // Responsive folds the column with the highest responsivePriority
      // first, and a column with no value gets 10000. Every column sets one,
      // as Active Tasks does (forum 18357). The URL is the longest text and
      // folds first. Kept order: Name, Enabled, Paused, Dead, Events, Data
      // format, URL.
      {responsivePriority: 2, targets: 0},
      {responsivePriority: 10, targets: 1},
      {responsivePriority: 6, targets: 2},
      {responsivePriority: 5, targets: 5},
      {responsivePriority: 7, targets: 6},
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
      }
    ]
  });

  // Create. The secret comes back in this answer only.
  createBtn.on('click', function(e) {
    e.preventDefault();
    fillForm('webhook-create', {url: '', name: '', enabled: 1, eventList: [], apiVersion: 'v1'});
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

  // The delivery log of the selected endpoint, read only. It exists only on
  // the page of a viewer without webhook.edit (the server draws the button
  // and the modal for that viewer alone); a holder of webhook.edit reads the
  // log on the edit page. Built when the modal opens and destroyed when it
  // closes, so it always asks for the endpoint the button named.
  viewBtn.prop('disabled', true);
  viewBtn.on('click', function(e) {
    e.preventDefault();
    var selected = table.rows({selected: true});
    if (selected.count() !== 1) {
      return;
    }
    deliveriesFor = parseInt(selected.data()[0].id, 10) || 0;
    deliveriesModal.modal('show');
  });
  deliveriesModal.on('shown.bs.modal', function() {
    // registerTable(), like every other grid, for the shared toolbar, the
    // saved column layout and the escaping of cell data. No select column
    // and no response column: both belong to webhook.edit.
    deliveries = $('#webhookDeliveriesTable').registerTable(
      null,
      {
        order: [[0, 'desc']],
        rowId: 'id',
        select: false,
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
        columns: [
          $.escapedColumn('eventId'),
          $.escapedColumn('type'),
          $.escapedColumn('state'),
          {data: 'attemptCount'},
          $.escapedColumn('nextAttempt'),
          $.escapedColumn('lastStatus'),
          $.escapedColumn('lastDurationMs')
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
  // sender, so each one is escaped. This viewer has no webhook.edit, so the
  // server sends no error or response key.
  function attemptsHtml(row) {
    var list = row.attempts || [],
      html;
    if (list.length < 1) {
      return '<p class="mb-0">' + $.escapeHtml(String(texts.noattempts || '')) + '</p>';
    }
    html = '<table class="table table-sm mb-0"><thead><tr><th>'
      + $.escapeHtml(String(texts.timecol || '')) + '</th><th>'
      + $.escapeHtml(String(texts.statuscol || '')) + '</th><th>'
      + $.escapeHtml(String(texts.durationcol || '')) + '</th>'
      + '</tr></thead><tbody>';
    $.each(list, function(i, a) {
      html += '<tr><td>' + $.escapeHtml(String(a.time)) + '</td><td>'
        + $.escapeHtml(String(a.status)) + '</td><td>'
        + $.escapeHtml(String(a.durationMs)) + '</td></tr>';
    });
    return html + '</tbody></table>';
  }
  $('#webhookDeliveriesTable tbody').on('click', 'tr', function() {
    var tr = $(this),
      row;
    if (!deliveries) {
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
})(jQuery);
