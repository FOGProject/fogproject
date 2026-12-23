(function($) {
  // The estate-wide API token pane. Auto-loaded by the js/fog/<node>/
  // fog.<node>.<sub>.js convention, so nothing registers this file.
  //
  // Driven by $.registerListPage() with its own row url: this grid lives at
  // node=apitokens and its rows come from sub=apitokenlist, not sub=list.
  // The page wires Revoke (the standard Delete selected); Enable and Disable
  // follow the same selection and are wired here.
  //
  // CLIENT-SIDE (serverSide:false): the endpoint returns every visible
  // row once and DataTables does the search, sort and paging. See the
  // page class for why that is right here and wrong for the host list.
  var table,
    enableBtn = $('#apitokenEnable'),
    disableBtn = $('#apitokenDisable'),
    issueBtn = $('#issuetoken'),
    issueModal = $('#issueTokenModal'),
    freshModal = $('#freshTokenModal'),
    confirmIssue = $('#confirmIssueToken');

  // The buttons that act on the selection besides Revoke.
  function disableActions(disable) {
    enableBtn.prop('disabled', disable);
    disableBtn.prop('disabled', disable);
  }
  disableActions(true);

  table = $.registerListPage({
    order: [[0, 'asc']],
    rowId: 'id',
    url: '../management/index.php?node=' + Common.node + '&sub=apitokenlist',
    serverSide: false,
    createModal: false,
    onSelect: function(selected) {
      disableActions(selected.count() === 0);
    },
    // The grid is fed by ajax, so pull the rows again rather than redrawing
    // a cache that still holds the revoked ones.
    reloadAfterDelete: true,
    deleteOpts: {
      node: Common.node,
      url: '../management/index.php?node=' + Common.node
        + '&sub=apitokendelete',
      // Named modal and explicit noun rather than the page-wide #deleteModal
      // and Common.node -- which here is 'apitokens', so the confirm button
      // would read "Delete 1 apitokenss".
      modal: '#apitokenDeleteModal',
      confirmSel: '#confirmAPITokenDelete',
      noun: 'API token'
    },
    // A token an OAuth client's secret was exchanged for is read-only: marked
    // here as the user tab marks it, and the server refuses to enable it.
    // Appended to the already escaped name cell (column 1), so the column
    // keeps $.escapedColumn() and sorting sees the plain name.
    tableOpts: {
      createdRow: function(row, data) {
        if (data.oauth) {
          $('td', row).eq(1).append(
            ' <span class="badge text-bg-info">OAuth</span>'
          );
        }
      }
    },
    // DataTables writes cell data as HTML, and apitokenlist sends these
    // values raw: a token name or a user name with markup in it would run
    // as script for every admin who opens this pane. So each text column
    // escapes on display ($.escapedColumn); sort and search keep the raw
    // value. 'enabled' is a 0/1 the badge render below draws.
    columns: [
      $.escapedColumn('userName'),
      $.escapedColumn('name'),
      $.escapedColumn('createdTime'),
      $.escapedColumn('createdBy'),
      $.escapedColumn('lastUsed'),
      {data: 'scopes'},
      $.escapedColumn('expires'),
      {data: 'enabled'}
    ],
    columnDefs: [
      {
        // null is a full-access token: a warning badge, so an
        // administrator can pick the unrestricted ones out of the list.
        // Anything else is the permission list, escaped.
        // scopesLabel is the server's translated text.
        render: function(data, type, row) {
          var label = row.scopesLabel;
          if (type !== 'display') {
            return label;
          }
          if (data === null) {
            return '<span class="badge text-bg-warning">'
              + $.escapeHtml(label) + '</span>';
          }
          return $.escapeHtml(label);
        },
        targets: 5
      },
      {
        // The same check/cross badge pair the user list uses for API?, for
        // the same reason: one of these two values is a thing somebody may
        // want to change, so "good against bad" is the right pairing here
        // (unlike API Only?, where neither value is wrong).
        render: function(data, type, row) {
          if (type !== 'display') {
            // Sorting and filtering get the raw 0/1. Handing them the
            // badge markup would sort the column by '<' every time.
            return data;
          }
          if (data > 0) {
            return '<span class="badge text-bg-success">'
              + '<i class="fas fa-circle-check"></i></span>';
          }
          return '<span class="badge text-bg-danger">'
            + '<i class="fas fa-circle-xmark"></i></span>';
        },
        targets: 7
      }
    ]
  });

  function setEnabled(enabled) {
    var ids = table.rows({selected: true}).ids().toArray();
    if (ids.length < 1) {
      return;
    }
    disableActions(true);
    $('#deleteSelected').prop('disabled', true);
    $.apiCall(
      'post',
      '../management/index.php?node=' + Common.node + '&sub=apitokenenable',
      {remitems: ids, enabled: enabled ? 1 : 0},
      function(err) {
        // Redrawn either way: on success the badges are stale, and on
        // failure the selection is still live, so the buttons come back.
        table.ajax.reload(null, false);
        if (err) {
          disableActions(false);
          $('#deleteSelected').prop('disabled', false);
        }
      }
    );
  }

  enableBtn.on('click', function() { setEnabled(true); });
  disableBtn.on('click', function() { setEnabled(false); });

  // The Custom permission list shows only for the Custom access mode.
  function syncScopeRow() {
    $('#newtokenscopes-row').toggleClass(
      'd-none',
      $('input[name="newtokenmode"]:checked').val() !== 'custom'
    );
  }
  $('input[name="newtokenmode"]').on('change', syncScopeRow);
  // Click-to-select on the one-time token field. It was an inline onclick,
  // which the page's Content-Security-Policy blocks.
  $('#fresh-token-value').on('click', function() { this.select(); });

  issueBtn.on('click', function(e) {
    e.preventDefault();
    $('#fresh-token-value').val('');
    $('#newtokenmode-full').prop('checked', true);
    $.resetScopeMatrix($('#newtokenscopes'));
    $('#newtokenexpires').val('');
    syncScopeRow();
    issueModal.modal('show');
  });

  confirmIssue.on('click', function(e) {
    e.preventDefault();
    var forUser = $('#issuefor').val(),
      name = $.trim($('#newtokenname').val() || '');

    // Checked here as well as on the server. The server refusal is the one
    // that counts -- this form is not the only way to reach that endpoint
    // -- but bouncing an empty name off the server just to render the same
    // sentence is a round trip for nothing.
    if ('' === name) {
      $.notifyFromAPI(
        {
          error: 'Give the token a name saying what it is for.',
          title: 'API Token Failed'
        },
        false
      );
      return;
    }

    confirmIssue.prop('disabled', true);
    $.apiCall(
      'post',
      '../management/index.php?node=' + Common.node + '&sub=issueAPITokenFor',
      {
        issuefor: forUser,
        newtokenname: name,
        newtokenmode: $('input[name="newtokenmode"]:checked').val(),
        newtokenscopes: $.scopeMatrixValues($('#newtokenscopes')),
        newtokenexpires: $('#newtokenexpires').val() || ''
      },
      function(err, data) {
        confirmIssue.prop('disabled', false);
        if (err || !data || !data.token) {
          // The modal stays open on failure, holding what was typed, so a
          // rejected duplicate name can be edited rather than retyped.
          return;
        }
        $.hideModal(issueModal);
        $('#newtokenname').val('');
        // Shown, never stored. Deliberately not written to localStorage, a
        // data attribute, or anywhere else a later render could recover it
        // from -- the server cannot show it again and neither should this.
        $('#fresh-token-value').val(data.token);
        freshModal.modal('show');
      }
    );
  });

  // The grid reloads when the token is DISMISSED, not when it is issued.
  // Reloading at issue time would redraw the table underneath a modal
  // holding a credential, and the row it adds is the one thing on screen
  // the administrator does not need to see yet.
  freshModal.on('hidden.bs.modal', function() {
    $('#fresh-token-value').val('');
    table.ajax.reload(null, false);
  });
})(jQuery);
