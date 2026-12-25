/**
 * The Hardware Manufacturer edit page (#2651): General, Aliases and Rules
 * tabs.
 *
 * Renaming is the General tab. The aliases are a client-side grid over one
 * JSON list: Add alias and Remove selected sit below the rows and post to
 * their own subs (addalias, deletealias), which the server gates as create
 * and delete. The Rules tab is read only. A refusal from the server (an alias
 * that a manufacturer already holds, a manufacturer that rules still name)
 * shows as the toast message. Every value from the server is escaped before it
 * goes into markup.
 */
$(function() {
  var base = '../management/index.php?node=' + Common.node + '&sub=',
    byID = '&id=' + encodeURIComponent(Common.id);

  // ---------------------------------------------------------------
  // GENERAL TAB
  $.registerGeneralTab({
    nameInputSel: '#hardwaremanufacturer',
    formSel: '#hardwaremanufacturer-general-form'
  });

  // ---------------------------------------------------------------
  // ALIASES TAB
  var aliasAddBtn = $('#hardwaremanufacturer-alias-add'),
    aliasRemoveBtn = $('#hardwaremanufacturer-alias-remove'),
    aliasModal = $('#hardwaremanufacturer-alias-modal'),
    aliasInput = $('#hardwaremanufacturer-alias'),
    aliasCommit = $('#hardwaremanufacturer-alias-commit');

  if ($('#hardwaremanufacturer-aliases-table').length) {
    aliasRemoveBtn.prop('disabled', true);
    var aliasTable = $('#hardwaremanufacturer-aliases-table').registerTable(
      function(selected) {
        aliasRemoveBtn.prop('disabled', selected.count() === 0);
      },
      {
        columns: [
          $.escapedColumn('alias')
        ],
        order: [[0, 'asc']],
        rowId: 'id',
        processing: true,
        serverSide: false,
        ajax: {
          url: base + 'getAliasList' + byID,
          type: 'get'
        }
      }
    );

    aliasAddBtn.on('click', function(ev) {
      ev.preventDefault();
      aliasInput.val('');
      aliasModal.modal('show');
    });
    aliasModal.on('shown.bs.modal', function() {
      aliasInput.trigger('focus');
    });
    aliasInput.on('keypress', function(ev) {
      if (ev.which === 13) {
        ev.preventDefault();
        aliasCommit.trigger('click');
      }
    });
    aliasCommit.on('click', function(ev) {
      ev.preventDefault();
      if (aliasCommit.prop('disabled')) {
        return;
      }
      aliasCommit.prop('disabled', true);
      $.apiCall('post', base + 'addalias' + byID, {
        alias: aliasInput.val()
      }, function(err) {
        aliasCommit.prop('disabled', false);
        if (err) {
          return;
        }
        $.hideModal(aliasModal);
        aliasTable.ajax.reload(null, false);
      });
    });

    aliasRemoveBtn.on('click', function() {
      aliasRemoveBtn.prop('disabled', true);
      $.deleteSelected(aliasTable, function(err) {
        // The grid is fed by ajax, so pull the rows again: the redraw
        // $.deleteSelected does keeps the removed ones.
        aliasTable.ajax.reload(null, false);
        // The rows still exist and are selected when the delete failed.
        if (err) {
          aliasRemoveBtn.prop('disabled', false);
        }
      }, {
        url: base + 'deletealias' + byID,
        // Its own modal: the page's #deleteModal deletes the manufacturer.
        modal: '#hardwaremanufacturer-alias-delete-modal',
        confirmSel: '#hardwaremanufacturer-alias-delete-confirm'
      });
    });
  }

  // ---------------------------------------------------------------
  // RULES TAB (read only)
  if ($('#hardwaremanufacturer-rules-table').length) {
    $('#hardwaremanufacturer-rules-table').registerTable(null, {
      columns: [
        {
          data: 'model',
          render: function(d, type, row) {
            return type === 'display'
              ? '<a href="../management/index.php?node=hardwaremodel&sub=edit&id='
                + (parseInt(row.modelID, 10) || 0) + '">' + $.escapeHtml(String(d)) + '</a>'
              : d;
          }
        },
        $.escapedColumn('source'),
        $.escapedColumn('mode'),
        $.escapedColumn('pattern')
      ],
      order: [[0, 'asc']],
      rowId: 'id',
      select: false,
      processing: true,
      serverSide: false,
      ajax: {
        url: base + 'getRuleList' + byID,
        type: 'get'
      }
    });
  }
});
