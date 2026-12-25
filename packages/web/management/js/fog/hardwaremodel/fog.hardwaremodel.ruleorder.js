/**
 * The Rule order page (#3829): every hardware model rule, in the order FOG
 * tries them.
 *
 * The page writes the rows into data-rows and the words into data-texts. A
 * row moves by drag, or with its four buttons, which work with the keyboard.
 * Save order posts the ids of all rows. The list is not paged, sorted or
 * searched: a row that is not on the page could not be moved past, and its id
 * would be missing from the save.
 *
 * Only a user who may save gets the button and the Move column.
 */
$(function() {
  var table = $('#hardwaremodel-order-table'),
    saveBtn = $('#hardwaremodel-order-save'),
    status = $('#hardwaremodel-order-status'),
    maySave = saveBtn.length > 0,
    rows = table.data('rows') || [],
    texts = table.data('texts') || {},
    // Each button, its icon, and where it puts the row at index i.
    moves = {
      top: {icon: 'fa-angles-up', to: function() { return 0; }},
      up: {icon: 'fa-arrow-up', to: function(i) { return i - 1; }},
      down: {icon: 'fa-arrow-down', to: function(i) { return i + 1; }},
      bottom: {icon: 'fa-angles-down', to: function() { return rows.length - 1; }}
    },
    columns,
    dt;

  function escaped(field) {
    return {
      data: field,
      render: function(d, type) {
        return type === 'display' ? $.escapeHtml(d) : d;
      }
    };
  }

  function moveCell() {
    var html = '<i class="fas fa-grip-vertical text-muted me-1" title="'
      + $.escapeHtml(texts.drag) + '"></i>';
    $.each(moves, function(move, m) {
      var label = $.escapeHtml(texts[move]);
      html += ' <button type="button" class="btn btn-sm btn-link p-0" data-move="'
        + move + '" title="' + label + '" aria-label="' + label + '">'
        + '<i class="fas ' + m.icon + '" aria-hidden="true"></i></button>';
    });
    return html;
  }

  // Puts a row at an index of the list. False when it cannot go there.
  function moveRow(row, to) {
    var from = $.inArray(row, rows);
    if (from < 0 || to < 0 || to >= rows.length || to === from) {
      return false;
    }
    rows.splice(from, 1);
    rows.splice(to, 0, row);
    $.each(rows, function(i, r) {
      r.position = i + 1;
    });
    dt.rows().invalidate().draw(false);
    return true;
  }

  columns = [{data: 'position'}].concat($.map(
    ['model', 'manufacturer', 'source', 'mode', 'pattern'],
    escaped
  ));
  if (maySave) {
    columns.unshift({
      data: null,
      // The empty sort value looks like a number, which aligns to the right.
      type: 'string',
      className: 'hardwaremodel-order-handle text-nowrap',
      render: function(d, type) {
        return type === 'display' ? moveCell() : '';
      }
    });
  }

  dt = table.DataTable({
    data: rows,
    columns: columns,
    columnDefs: [{orderable: false, targets: '_all'}],
    // moveRow() writes the position and redraws, so the grid sorts on it.
    orderFixed: [[maySave ? 1 : 0, 'asc']],
    order: [],
    // No header sorts, so none shows the arrow that orderFixed draws.
    initComplete: function() {
      $(this.api().table().header()).find('.dt-column-order').remove();
    },
    paging: false,
    info: false,
    searching: false,
    dom: 't',
    autoWidth: false,
    language: {emptyTable: texts.empty},
    rowReorder: maySave ? {
      dataSrc: 'position',
      selector: 'td.hardwaremodel-order-handle',
      // A click on a button lands on its icon, so both are left out. Else the
      // mousedown starts a drag and the button never moves the row.
      excludedChildren: 'button, button *',
      // The drop only reports the place. moveRow() moves the row.
      update: false
    } : false
  });
  if (!maySave) {
    return;
  }

  dt.on('row-reorder', function(ev, diff, edit) {
    $.each(diff, function(i, d) {
      if (d.node === edit.triggerRow.node()) {
        moveRow(edit.triggerRow.data(), d.newPosition);
        return false;
      }
    });
  });

  table.on('click', 'button[data-move]', function() {
    var move = $(this).attr('data-move'),
      tr = dt.row($(this).closest('tr')),
      row = tr.data();
    if (!moveRow(row, moves[move].to($.inArray(row, rows)))) {
      return;
    }
    // The redraw made new buttons. Focus goes to the same one, so the next
    // key press moves the same row again.
    $(tr.node()).find('button[data-move="' + move + '"]').trigger('focus');
    status.text(
      texts.moved.replace('{0}', row.position).replace('{1}', rows.length)
    );
  });

  saveBtn.on('click', function(ev) {
    ev.preventDefault();
    saveBtn.prop('disabled', true);
    // One field: PHP drops the fields past max_input_vars. A refusal shows
    // the words of the server, and the page keeps the order to fix it.
    $.apiCall(
      'post',
      '../management/index.php?node=' + Common.node + '&sub=saveruleorder',
      {ids: $.map(rows, function(r) { return r.id; }).join(',')},
      function() {
        saveBtn.prop('disabled', false);
      }
    );
  });
});
