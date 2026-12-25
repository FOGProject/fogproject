/**
 * The FOS Secrets page (#2607).
 *
 * A client-side grid over one JSON list of names. The list never holds a
 * value, and the value box is cleared after every save: a saved value is
 * never shown again. Add secret and Replace value post the name and the value
 * in the request body. Delete selected is the standard one: it asks first.
 */
(function($) {
  var form = $('#fossecret-list-form'),
    nameInput = $('#fossecret-name'),
    valueInput = $('#fossecret-value'),
    addBtn = $('#fossecret-add'),
    replaceBtn = $('#fossecret-replace'),
    base = '../management/index.php?node=' + Common.node + '&sub=';

  if (!form.length) {
    return;
  }

  // Every column escapes: DataTables writes cell data as HTML. The standard
  // list page does the Delete selected wiring: the confirm modal, then a post
  // of the selected row ids (the names) to deletesecret, then a reload of the
  // list.
  var table = $.registerListPage({
    order: [[0, 'asc']],
    columns: [
      $.escapedColumn('name'),
      $.escapedColumn('variable'),
      $.escapedColumn('user'),
      $.escapedColumn('date')
    ],
    rowId: 'name',
    url: base + 'getSecretList',
    type: 'get',
    serverSide: false,
    createModal: false,
    reloadAfterDelete: true,
    deleteOpts: {url: base + 'deletesecret', noun: 'secret'}
  });

  // Posts the name and the value, then clears the value box whatever the
  // answer was, so a value never stays on the page.
  function save(sub, button) {
    button.prop('disabled', true);
    $.apiCall(
      'POST',
      base + sub,
      {name: nameInput.val(), value: valueInput.val()},
      function(err) {
        button.prop('disabled', false);
        valueInput.val('');
        if (!err) {
          table.ajax.reload(null, false);
        }
      }
    );
  }

  addBtn.on('click', function() {
    save('addsecret', addBtn);
  });
  replaceBtn.on('click', function() {
    save('editsecret', replaceBtn);
  });
  form.on('submit', function(e) {
    e.preventDefault();
  });
})(jQuery);
