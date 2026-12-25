(function($) {
  // The Boot PINs list (node=bootpins). Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention, so nothing registers this
  // file. Driven by $.registerListPage() with its own row url, because the
  // rows come from sub=bootpinlist, not from sub=list.
  //
  // CLIENT-SIDE (serverSide:false): the endpoint returns every visible row
  // once. The number of PINs is bounded by how many an administrator has
  // requested, and an expired one is swept a day after it expires.
  //
  // Reveal PIN is a button below the rows, beside Revoke selected (rule R2: no
  // button sits in a row). It acts on one selected PIN and is live only when
  // the server says that PIN can be shown (canReveal).
  var revealBtn = $('#bootpinReveal');

  function onSelect(selected) {
    var row = selected.count() === 1 ? selected.data()[0] : null;
    revealBtn.prop('disabled', !row || !row.canReveal);
  }
  var table = $.registerListPage({
    onSelect: onSelect,
    order: [[3, 'desc']],
    rowId: 'id',
    url: '../management/index.php?node=' + Common.node + '&sub=bootpinlist',
    serverSide: false,
    createModal: false,
    // The grid is fed by ajax, so pull the rows again rather than redrawing
    // a cache that still holds the revoked ones.
    reloadAfterDelete: true,
    deleteOpts: {
      node: Common.node,
      url: '../management/index.php?node=' + Common.node
        + '&sub=bootpinrevoke',
      modal: '#bootpinRevokeModal',
      confirmSel: '#confirmBootPinRevoke',
      noun: 'boot PIN'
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
      // Whether the PIN can be shown again, or why not. The text is the
      // server's own; the Reveal PIN button below the rows acts on it.
      $.escapedColumn('reveal')
    ]
  });

  // The modal exists only for a user who may reveal, as the button does.
  var revealModal = $('#bootpinRevealModal');
  // The PIN is shown in the modal and nowhere else, and closing the modal
  // clears it: not in localStorage, not in a data attribute.
  revealBtn.on('click', function(e) {
    e.preventDefault();
    var btn = $(this),
      row = table.row({selected: true}).data();
    if (!row || !row.canReveal) {
      return;
    }
    btn.prop('disabled', true);
    $.apiCall(
      'post',
      '../management/index.php?node=' + Common.node + '&sub=bootpinreveal',
      {pinid: parseInt(row.id, 10) || 0},
      function(err, data) {
        // Live again only while the selected PIN can still be shown.
        onSelect(table.rows({selected: true}));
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
})(jQuery);
