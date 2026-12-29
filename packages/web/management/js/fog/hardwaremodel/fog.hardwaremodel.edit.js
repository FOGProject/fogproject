/**
 * The Hardware Model edit page (#2651): General, Rules, Bundles (#3178),
 * Images (#3584) and Hosts tabs.
 *
 * The rules, the bundles, the images and the hosts are client-side grids over
 * one JSON list each. Rules, bundles and images take several selected rows: Add and Remove
 * selected sit below the rows. Add opens a modal; Remove selected asks to
 * confirm and posts the selected row ids to the sub of its own. Edit selected
 * of the Rules tab opens the same modal, filled from the selected row. The server
 * refuses a short wildcard pattern, an unknown source and a rule that
 * exists, and the refusal shows as the toast message. Every value from the
 * server is escaped before it goes into markup.
 */
$(function() {
  var base = '../management/index.php?node=' + Common.node + '&sub=',
    rulesRoot = $('#hardwaremodel-rules'),
    bundlesRoot = $('#hardwaremodel-bundles'),
    imagesRoot = $('#hardwaremodel-images'),
    hostsRoot = $('#hardwaremodel-hosts'),
    hostsTable = null;

  // ---------------------------------------------------------------
  // GENERAL TAB
  $.registerGeneralTab({
    nameInputSel: '#hardwaremodel',
    formSel: '#hardwaremodel-general-form'
  });
  // A chosen device fills in its GUID and its version format.
  $('#firmware-minimum-device').on('change', function() {
    if (this.value) {
      $('#firmware-minimum-guid').val(this.value);
      $('#firmware-minimum-format').val($(this).find(':selected').data('format'));
    }
  });
  $('#hardwaremodel-minimum-form').on('submit', function(ev) {
    ev.preventDefault();
    var form = $(this), button = form.find('button[type="submit"]');
    if (button.prop('disabled')) {
      return;
    }
    button.prop('disabled', true);
    form.processForm(function(err) {
      button.prop('disabled', false);
      if (!err) {
        $.reloadKeepingToasts();
      }
    });
  });

  function e(value) {
    return $.escapeHtml(value === null || value === undefined ? '' : String(value));
  }

  function text(root, key) {
    return root.attr('data-' + key) || '';
  }

  /**
   * Wire the Add modal and Remove selected of one tab grid.
   *
   * @param {Object} o
   *   prefix  {String} id prefix of the tab's buttons and modals
   *   table   {DataTable} the grid
   *   addSub  {String} the sub the modal's commit posts to
   *   delSub  {String} the sub Remove selected posts the row ids to
   *   fields  {Function} returns the POST body of the commit
   *   reset   {Function} clears the modal's fields before it opens
   *   check   {Function} optional; returns the text that refuses the commit
   *   edit    {Object} optional; wires Edit selected to the same modal:
   *           sub {String} the sub it posts to, title and commit {String} the
   *           words of the modal, key {String} the POST field of the row id,
   *           fill {Function} puts the selected row in the fields
   *   after   {Function} optional; called with the POST body after a good save
   */
  function wireTab(o) {
    var addBtn = $('#' + o.prefix + '-add'),
      editBtn = $('#' + o.prefix + '-edit'),
      removeBtn = $('#' + o.prefix + '-remove'),
      modal = $('#' + o.prefix + '-modal'),
      title = modal.find('.modal-title'),
      commit = $('#' + o.prefix + '-commit'),
      addTitle = title.text(),
      addCommit = commit.text(),
      // The row that the modal edits; null while it adds one.
      editing = null;

    // A reload or Refresh can drop the selection without calling onSelect, so
    // every draw sets the buttons from what is still selected.
    function followSelection() {
      var count = o.table.rows({selected: true}).count();
      removeBtn.prop('disabled', count === 0);
      editBtn.prop('disabled', count !== 1);
    }
    followSelection();
    o.table.on('draw select deselect', followSelection);

    addBtn.on('click', function(ev) {
      ev.preventDefault();
      editing = null;
      title.text(addTitle);
      commit.text(addCommit);
      o.reset();
      modal.modal('show');
    });
    editBtn.on('click', function(ev) {
      ev.preventDefault();
      var rows = o.table.rows({selected: true}).data();
      if (rows.length !== 1) {
        return;
      }
      editing = rows[0];
      title.text(o.edit.title);
      commit.text(o.edit.commit);
      o.edit.fill(editing);
      modal.modal('show');
    });
    commit.on('click', function(ev) {
      ev.preventDefault();
      // One request per click; re-enabled when the request completes.
      if (commit.prop('disabled')) {
        return;
      }
      var refusal = o.check ? o.check() : '';
      if (refusal) {
        $.notify('Error', refusal, 'error');
        return;
      }
      commit.prop('disabled', true);
      var url = base + o.addSub,
        body = o.fields();
      if (editing) {
        url = base + o.edit.sub + '&id=' + encodeURIComponent(Common.id);
        body[o.edit.key] = editing.id;
      }
      $.apiCall('post', url, body, function(err) {
        commit.prop('disabled', false);
        if (err) {
          return;
        }
        $.hideModal(modal);
        o.table.ajax.reload(null, false);
        if (o.after) {
          o.after(body);
        }
      });
    });
    removeBtn.on('click', function() {
      removeBtn.prop('disabled', true);
      $.deleteSelected(o.table, function() {
        // The grid is fed by ajax, so pull the rows again: the redraw
        // $.deleteSelected does keeps the removed ones.
        o.table.ajax.reload(null, false);
      }, {
        url: base + o.delSub + '&id=' + encodeURIComponent(Common.id),
        // Its own modal: the edit page has no #deleteModal.
        modal: '#' + o.prefix + '-delete-modal',
        confirmSel: '#' + o.prefix + '-delete-confirm'
      });
    });
  }

  // ---------------------------------------------------------------
  // RULES TAB
  if (rulesRoot.length) {
    var modelID = rulesRoot.attr('data-model'),
      rulesTable;

    // The shared grid setup, like every other tab grid. Several rows can be
    // selected: Remove selected sits below them.
    rulesTable = $('#hardwaremodel-rules-table').registerTable(
      null,
      {
        columns: [
          {data: 'position'},
          {data: 'manufacturer', render: function(d) { return e(d); }},
          {data: 'text', render: function(d) { return e(d); }}
        ],
        order: [[0, 'asc']],
        rowId: 'id',
        processing: true,
        serverSide: false,
        ajax: {
          url: base + 'getRuleList&id=' + encodeURIComponent(modelID),
          type: 'get'
        }
      }
    );

    var conditions = $.registerRuleConditions('hwm-rule'),
      // What Add rule had chosen before an edit filled the dialog.
      addChoice = null,
      applyRules = $.registerApplyRules(text(rulesRoot, 'confirm-apply'), function() {
        if (hostsTable) {
          hostsTable.ajax.reload(null, false);
        }
      });

    // The manufacturer, and the source and the mode of the first condition. An
    // add starts with one condition and no pattern.
    function choice() {
      var first = conditions.values()[0] || {source: 'sysproduct', mode: 'exact'};
      return {
        manufacturer: $('#hwm-rule-manufacturer').val(),
        conditions: [{source: first.source, mode: first.mode, pattern: ''}]
      };
    }

    function fillRule(rule) {
      $('#hwm-rule-manufacturer').val(rule.manufacturer);
      conditions.fill(rule.conditions);
      $('#hwm-rule-apply').prop('checked', false);
    }

    wireTab({
      prefix: 'hardwaremodel-rule',
      table: rulesTable,
      addSub: 'addrule',
      delSub: 'deleterule',
      reset: function() {
        fillRule(addChoice || choice());
        addChoice = null;
      },
      edit: {
        sub: 'editrule',
        key: 'ruleID',
        title: text(rulesRoot, 'edit-title'),
        commit: text(rulesRoot, 'edit-commit'),
        fill: function(row) {
          addChoice = addChoice || choice();
          fillRule({
            // null is any manufacturer, the value 0 of the select.
            manufacturer: String(row.manufacturerID || 0),
            conditions: row.conditions
          });
        }
      },
      // The save stands when the rules cannot run after it, so the page says
      // both.
      after: function(body) {
        if (!body.apply) {
          return;
        }
        applyRules(function(err) {
          if (err) {
            $.notify('Error', text(rulesRoot, 'apply-failed'), 'error');
          }
        });
      },
      // Any manufacturer has the value 0; only the placeholder is empty.
      check: function() {
        return $('#hwm-rule-manufacturer').val() ? '' : text(rulesRoot, 'pick-maker');
      },
      fields: function() {
        return $.extend({
          modelID: modelID,
          manufacturerID: $('#hwm-rule-manufacturer').val(),
          apply: $('#hwm-rule-apply').prop('checked') ? 1 : 0
        }, conditions.fields());
      }
    });
  }

  // ---------------------------------------------------------------
  // BUNDLES TAB (#3178)
  if (bundlesRoot.length) {
    var bundleModelID = bundlesRoot.attr('data-model'),
      // The server draws the buttons and refuses a write the same way: this
      // only decides whether the rows can be selected.
      canChange = bundlesRoot.attr('data-can-change') === '1',
      bundlesTable;

    bundlesTable = $('#hardwaremodel-bundles-table').registerTable(
      null,
      {
        columns: [
          {data: 'bundle', render: function(d) { return e(d); }},
          {
            data: 'os',
            render: function(d, type, row) {
              return e(row.osID === null ? text(bundlesRoot, 'any-os') : d);
            }
          }
        ],
        order: [[0, 'asc']],
        rowId: 'id',
        select: canChange ? undefined : false,
        processing: true,
        serverSide: false,
        ajax: {
          url: base + 'getbundlelist&id=' + encodeURIComponent(bundleModelID),
          type: 'get'
        }
      }
    );

    // The buttons and modals exist for a caller who may change a grant.
    if (canChange) {
      wireTab({
        prefix: 'hardwaremodel-bundle',
        table: bundlesTable,
        addSub: 'addbundle',
        delSub: 'deletebundle',
        reset: function() {
          $('#hwm-bundle-bundle').val('');
          $('#hwm-bundle-os').val('');
        },
        fields: function() {
          return {
            modelID: bundleModelID,
            bundleID: $('#hwm-bundle-bundle').val(),
            osID: $('#hwm-bundle-os').val()
          };
        }
      });
    }
  }

  // ---------------------------------------------------------------
  // IMAGES TAB (#3584)
  if (imagesRoot.length) {
    var imageModelID = imagesRoot.attr('data-model'),
      // As for bundles: the server draws the buttons and refuses a write.
      canChangeImages = imagesRoot.attr('data-can-change') === '1',
      imagesTable;

    imagesTable = $('#hardwaremodel-images-table').registerTable(
      null,
      {
        columns: [
          {data: 'image', render: function(d) { return e(d); }},
          {
            data: 'enabled',
            render: function(d) {
              return e(text(imagesRoot, parseInt(d, 10) === 1 ? 'yes' : 'no'));
            }
          }
        ],
        order: [[0, 'asc']],
        rowId: 'id',
        select: canChangeImages ? undefined : false,
        processing: true,
        serverSide: false,
        ajax: {
          url: base + 'getImageList&id=' + encodeURIComponent(imageModelID),
          type: 'get'
        }
      }
    );

    if (canChangeImages) {
      wireTab({
        prefix: 'hardwaremodel-image',
        table: imagesTable,
        addSub: 'addimage',
        delSub: 'deleteimage',
        reset: function() {
          $('#hwm-image-image').val('');
        },
        fields: function() {
          return {
            modelID: imageModelID,
            imageID: $('#hwm-image-image').val()
          };
        }
      });
    }
  }

  // ---------------------------------------------------------------
  // HOSTS TAB
  if (hostsRoot.length) {
    // The shared grid setup, like every other tab grid. Read only.
    hostsTable = $('#hardwaremodel-hosts-table').registerTable(null, {
      columns: [
        {
          data: 'name',
          render: function(d, type, row) {
            return type === 'display'
              ? '<a href="?node=host&sub=edit&id=' + (parseInt(row.id, 10) || 0)
                + '">' + e(d) + '</a>'
              : d;
          }
        },
        {
          data: 'manual',
          render: function(d) {
            return e(text(hostsRoot, parseInt(d, 10) === 1 ? 'by-person' : 'by-rule'));
          }
        }
      ],
      order: [[0, 'asc']],
      rowId: 'id',
      select: false,
      processing: true,
      serverSide: false,
      ajax: {
        url: base + 'getModelHosts&id=' + encodeURIComponent(hostsRoot.attr('data-model')),
        type: 'get'
      }
    });
  }
});
