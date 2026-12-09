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
    deleteBtn = $('#deleteSelected'),
    base = '../management/index.php?node=' + Common.node + '&sub=';

  if (!form.length) {
    return;
  }

  // Every column escapes: DataTables writes cell data as HTML.
  function escaped(field) {
    return {
      data: field,
      render: function(d, t) {
        return t === 'display' ? $.escapeHtml(d === null ? '' : String(d)) : d;
      }
    };
  }

  function onSelect(selected) {
    deleteBtn.prop('disabled', selected.count() === 0);
  }

  deleteBtn.prop('disabled', true);

  var table = $('#dataTable').registerTable(onSelect, {
    order: [[0, 'asc']],
    columns: [
      escaped('name'),
      escaped('variable'),
      escaped('user'),
      escaped('date')
    ],
    rowId: 'name',
    processing: true,
    serverSide: false,
    ajax: {
      url: base + 'getSecretList',
      type: 'get'
    }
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
  // The standard flow: $.deleteSelected opens the confirm modal, and posts
  // the selected row ids (the names) to deletesecret only after the user
  // confirms.
  deleteBtn.on('click', function(e) {
    e.preventDefault();
    deleteBtn.prop('disabled', true);
    $.deleteSelected(table, function(err) {
      // The rows still exist and are selected when the delete did not run.
      if (err) {
        deleteBtn.prop('disabled', false);
        return;
      }
      table.ajax.reload(null, false);
    }, {url: base + 'deletesecret', noun: 'secret'});
  });
  form.on('submit', function(e) {
    e.preventDefault();
  });
})(jQuery);
