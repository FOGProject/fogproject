(function($) {
  // The Boot PINs list (node=bootpins). Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention, so nothing registers this
  // file. Driven by registerTable() like the API token grid, and for the same
  // reason: the rows come from sub=bootpinlist, not from sub=list.
  //
  // CLIENT-SIDE (no serverSide flag): the endpoint returns every visible row
  // once. The number of PINs is bounded by how many an administrator has
  // requested, and an expired one is swept a day after it expires.
  var table,
    revokeBtn = $('#deleteSelected');

  function disableButtons(disable) {
    revokeBtn.prop('disabled', disable);
  }
  disableButtons(true);

  table = $('#dataTable').registerTable(function(selected) {
    disableButtons(selected.count() === 0);
  }, {
    order: [[3, 'desc']],
    rowId: 'id',
    ajax: {
      url: '../management/index.php?node=' + Common.node + '&sub=bootpinlist',
      type: 'post'
    },
    // Every column is plain text, and the session name and the requester's
    // name are typed by people. escapedColumn() escapes at the renderer
    // (fog.common.js), so none of them reaches the page as markup.
    columns: [
      $.escapedColumn('scope'),
      $.escapedColumn('target'),
      $.escapedColumn('requestedBy'),
      $.escapedColumn('createdTime'),
      $.escapedColumn('expires'),
      $.escapedColumn('state'),
      // Unattended or Interactive for an image PIN, blank for a session PIN.
      $.escapedColumn('mode'),
      // Reveal PIN. A button only when the server says canReveal (an active
      // image PIN with a copy, for a user who holds bootpin.reveal), labeled
      // with the server's text; otherwise that text is the server's own
      // note. Both are escaped, and the id is cast to a number, so nothing
      // typed reaches the markup.
      {
        data: 'reveal',
        orderable: false,
        render: function(d, t, row) {
          if (t !== 'display') {
            return d;
          }
          if (row.canReveal) {
            return '<button type="button" class="btn btn-secondary btn-sm ' +
              'bootpin-reveal" data-id="' + (parseInt(row.id, 10) || 0) +
              '">' + $.escapeHtml(d === null ? '' : String(d)) + '</button>';
          }
          return $.escapeHtml(d === null ? '' : String(d));
        }
      }
    ]
  });

  // The modal exists only for a user who may reveal, as the button does.
  var revealModal = $('#bootpinRevealModal');
  // The PIN is shown in the modal and nowhere else, and closing the modal
  // clears it: not in localStorage, not in a data attribute.
  $('#dataTable').on('click', '.bootpin-reveal', function(e) {
    e.preventDefault();
    var btn = $(this);
    btn.prop('disabled', true);
    $.apiCall(
      'post',
      '../management/index.php?node=' + Common.node + '&sub=bootpinreveal',
      {pinid: btn.data('id')},
      function(err, data) {
        btn.prop('disabled', false);
        // apiCall has already shown the server's message on an error.
        if (err || !data || !data.pin) {
          return;
        }
        $('#bootpinRevealValue').val(data.pin);
        revealModal.modal('show');
      }
    );
  });
  // Select the PIN on click so it can be copied. Bound here and not as an
  // inline onclick: the Content Security Policy blocks inline handlers.
  revealModal.on('click', '#bootpinRevealValue', function() {
    this.select();
  });
  revealModal.on('hidden.bs.modal', function() {
    $('#bootpinRevealValue').val('');
  });

  revokeBtn.on('click', function() {
    disableButtons(true);
    $.deleteSelected(table, function(err) {
      // The grid is fed by ajax, so pull the rows again rather than
      // redrawing a cache that still holds the revoked ones.
      table.ajax.reload(null, false);
      if (err) {
        disableButtons(false);
      }
    }, {
      node: Common.node,
      url: '../management/index.php?node=' + Common.node
        + '&sub=bootpinrevoke',
      modal: '#bootpinRevokeModal',
      confirmSel: '#confirmBootPinRevoke',
      noun: 'boot PIN'
    });
  });
})(jQuery);
