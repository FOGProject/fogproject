/**
 * The Manufacturers and Aliases page (#2651).
 *
 * One client-side grid. A manufacturer is added from the form, renamed and
 * given an alias from one small dialog, and deleted. A delete the server
 * refuses (a rule still names the manufacturer, 409) shows the server's
 * message as the toast. Every value from the server is escaped before it
 * goes into markup.
 */
(function($) {
  var root = $('#hardwaremanufacturer-list'),
    nameInput = $('#hardwaremanufacturer-name'),
    addBtn = $('#hardwaremanufacturer-add'),
    modal = $('#hardwaremanufacturer-text-modal'),
    modalTitle = $('#hardwaremanufacturer-text-title'),
    modalInput = $('#hardwaremanufacturer-text'),
    modalBtn = $('#hardwaremanufacturer-text-commit'),
    base = '../management/index.php?node=' + Common.node + '&sub=',
    action = null;

  if (!root.length) {
    return;
  }

  function t(key) {
    return root.attr('data-' + key) || '';
  }

  function e(value) {
    return $.escapeHtml(value === null || value === undefined ? '' : String(value));
  }

  // The shared grid setup, like every other list: Refresh, infinite scroll,
  // column visibility and a saved layout. No selection: each row carries its
  // own action buttons.
  var table = $('#hardwaremanufacturer-table').registerTable(null, {
    columns: [
      {data: 'name', render: function(d) { return e(d); }},
      {
        data: 'aliases',
        orderable: false,
        render: function(list) {
          if (!list || !list.length) {
            return '<span class="text-muted">' + e(t('aliases-none')) + '</span>';
          }
          return $.map(list, function(a) {
            return '<span class="badge text-bg-secondary me-1">' + e(a.alias)
              + ' <a href="#" class="text-reset hardwaremanufacturer-alias-remove" '
              + 'title="' + e(t('remove')) + '" data-id="' + (parseInt(a.id, 10) || 0)
              + '"><i class="fas fa-xmark"></i></a></span>';
          }).join('');
        }
      },
      {data: 'rules'},
      {
        data: 'id',
        orderable: false,
        // Responsive folds the other columns first, so the actions stay in
        // the row.
        responsivePriority: 1,
        // The grid's own width pass does not see button width, and the cell
        // clip rule cut the buttons off (#3204). The column gets a fixed
        // width that holds the three buttons on one line. The row stays one
        // line high: a scrolling grid needs a uniform row height.
        className: 'fog-row-action text-nowrap',
        width: '16rem',
        render: function(d, type, row) {
          var id = parseInt(d, 10) || 0;
          return '<button type="button" class="btn btn-sm btn-danger me-1 '
            + 'hardwaremanufacturer-delete" data-id="' + id + '">'
            + e(t('remove')) + '</button>'
            + '<button type="button" class="btn btn-sm btn-secondary me-1 '
            + 'hardwaremanufacturer-rename" data-id="' + id + '" data-name="'
            + e(row.name) + '">' + e(t('rename')) + '</button>'
            + '<button type="button" class="btn btn-sm btn-secondary '
            + 'hardwaremanufacturer-alias" data-id="' + id + '">'
            + e(t('add-alias')) + '</button>';
        }
      }
    ],
    order: [[0, 'asc']],
    rowId: 'id',
    select: false,
    processing: true,
    serverSide: false,
    ajax: {
      url: base + 'getManufacturerList',
      type: 'get'
    }
  });

  // Scroller sizes the body from a row height it measures before the rows
  // exist, so a grid with button rows ends up shorter than its rows and the
  // last row is cut off (#3204). Measure again once the first rows are drawn.
  // The grid is client-side, so the redraw costs no request.
  table.one('xhr.dt', function() {
    table.one('draw.dt', function() {
      setTimeout(function() {
        table.scroller.measure();
      }, 0);
    });
  });

  function post(sub, data, done) {
    $.apiCall('post', base + sub, data, function(err) {
      if (!err) {
        table.ajax.reload(null, false);
      }
      if (done) {
        done(err);
      }
    });
  }

  addBtn.on('click', function(ev) {
    ev.preventDefault();
    addBtn.prop('disabled', true);
    post('addmanufacturer', {name: nameInput.val()}, function(err) {
      addBtn.prop('disabled', false);
      if (!err) {
        nameInput.val('');
      }
    });
  });

  // The dialog serves two actions. `action` holds which one, and the id it
  // acts on.
  $('#hardwaremanufacturer-table').on('click', '.hardwaremanufacturer-rename', function() {
    action = {sub: 'editmanufacturer', field: 'name', id: $(this).attr('data-id')};
    modalTitle.text(t('modal-rename'));
    modalInput.val($(this).attr('data-name'));
    modal.modal('show');
  });
  $('#hardwaremanufacturer-table').on('click', '.hardwaremanufacturer-alias', function() {
    action = {sub: 'addalias', field: 'alias', id: $(this).attr('data-id')};
    modalTitle.text(t('modal-alias'));
    modalInput.val('');
    modal.modal('show');
  });
  modalBtn.on('click', function(ev) {
    ev.preventDefault();
    if (!action) {
      return;
    }
    var data = {manufacturerID: action.id};
    data[action.field] = modalInput.val();
    modalBtn.prop('disabled', true);
    post(action.sub, data, function(err) {
      modalBtn.prop('disabled', false);
      if (!err) {
        $.hideModal(modal);
      }
    });
  });

  $('#hardwaremanufacturer-table').on('click', '.hardwaremanufacturer-delete', function() {
    var id = $(this).attr('data-id');
    bootbox.confirm(t('confirm-remove-maker'), function(ok) {
      if (ok) {
        post('deletemanufacturer', {manufacturerID: id});
      }
    });
  });
  $('#hardwaremanufacturer-table').on('click', '.hardwaremanufacturer-alias-remove', function(ev) {
    ev.preventDefault();
    var id = $(this).attr('data-id');
    bootbox.confirm(t('confirm-remove-alias'), function(ok) {
      if (ok) {
        post('deletealias', {aliasID: id});
      }
    });
  });
})(jQuery);
