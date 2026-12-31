/**
 * The Hardware Model edit page (#2651): General, Rules, Bundles (#3178),
 * Images (#3584) and Hosts tabs.
 *
 * The firmware minimums, the rules, the bundles, the images and the hosts are
 * client-side grids over one JSON list each. All but the hosts take several
 * selected rows: Add and Remove selected sit below the rows. Add opens a modal;
 * Remove selected asks to confirm. For the rules, the bundles and the images it
 * posts the selected row ids to the sub of its own. Edit selected of the rules
 * and of the firmware minimums opens the same modal, filled from the selected
 * row. The server refuses a short wildcard pattern, an unknown source and a rule
 * that exists, and the refusal shows as the toast message. Every value from the
 * server is escaped before it goes into markup.
 */
$(function() {
  var base = '../management/index.php?node=' + Common.node + '&sub=',
    rulesRoot = $('#hardwaremodel-rules'),
    bundlesRoot = $('#hardwaremodel-bundles'),
    imagesRoot = $('#hardwaremodel-images'),
    hostsRoot = $('#hardwaremodel-hosts'),
    hostsTable = null;

  var bios = $('#hardwaremodel-bios-profiles');
  if (bios.length) {
    var editor = JSON.parse(new TextDecoder().decode(Uint8Array.from(atob(bios.attr('data-editor')), function(byte) {
        return byte.charCodeAt(0);
      }))),
      biosForm = $('#hardwaremodel-bios-form'),
      observationChoice = $('#bios-profile-observation'),
      profileName = $('#bios-profile-name'),
      modelDefault = $('#bios-profile-default'),
      biosStatus = $('#bios-profile-status'),
      controls = $('#bios-profile-settings'),
      saveProfile = $('#bios-profile-save'),
      renameProfile = $('#bios-profile-rename'),
      deleteProfile = $('#bios-profile-delete'),
      evidence = [],
      activeHead = null,
      selectedObservation = null,
      entries = [];

    function option(select, value, label) {
      $('<option>').val(value).text(label).appendTo(select);
    }

    function sameTarget(a, b) {
      return ['vendor', 'model', 'variant', 'provider'].every(function(key) {
        return a[key] === b[key];
      });
    }

    option(observationChoice, '', editor.labels.snapshot);
    editor.observations.forEach(function(observation) {
      Object.keys(observation.providers).forEach(function(provider) {
        var snapshot = observation.providers[provider];
        evidence.push({id: observation.id, snapshot: snapshot});
        option(observationChoice, evidence.length - 1, [
          snapshot.target.model, snapshot.target.variant, snapshot.target.firmware, provider, observation.observedAt
        ].join(' · '));
      });
    });

    function drawBiosSettings() {
      selectedObservation = observationChoice.val() === '' ? null : evidence[Number(observationChoice.val())];
      entries = [];
      controls.empty();
      biosStatus.empty();
      if (!selectedObservation || (activeHead && !sameTarget(activeHead.profile.target, selectedObservation.snapshot.target))) {
        saveProfile.prop('disabled', true);
        if (selectedObservation) {
          biosStatus.text(editor.labels.incompatible);
        }
        return;
      }
      var desired = activeHead ? activeHead.profile.desired : {},
        missingManaged = new Set(Object.keys(desired));
      selectedObservation.snapshot.settings.forEach(function(field, index) {
        var id = 'bios-profile-field-' + index,
          row = $('<div class="row g-2 align-items-center mb-2">').appendTo(controls),
          label = $('<div class="col-md-5">').appendTo(row),
          mode = $('<select class="form-select">').attr('id', id).appendTo($('<div class="col-md-3">').appendTo(row)),
          valueCell = $('<div class="col-md-4">').appendTo(row),
          known = field.current !== null,
          preset = Object.prototype.hasOwnProperty.call(desired, field.id) ? desired[field.id] : null,
          value;
        $('<label class="form-label mb-0">').attr('for', id).text(field.label || field.id).appendTo(label);
        $('<div class="small text-body-secondary">').text([
          known ? field.current : editor.labels.unknown,
          editor.labels[field.type === 'unsupported' ? 'unsupported' : field.access]
        ].join(' · ')).appendTo(label);
        option(mode, 'unmanaged', editor.labels.unmanaged);
        if (known && field.type === 'enumeration' && field.choices.length) {
          value = $('<select class="form-select">');
          field.choices.forEach(function(choice) { option(value, choice, choice); });
        } else if (known && field.type === 'integer' && field.step > 0) {
          value = $('<input type="number" class="form-control">').attr({min: field.min, max: field.max, step: field.step});
        } else if (known && field.type === 'string' && field.minLength !== null && field.maxLength !== null) {
          value = $('<input type="text" class="form-control">').attr({minlength: field.minLength, maxlength: field.maxLength});
        }
        if (!value) {
          mode.prop('disabled', true);
          return;
        }
        option(mode, 'required', editor.labels.required);
        option(mode, 'optional', editor.labels.optional);
        value.attr('aria-labelledby', id).val(preset ? preset.value : field.current).appendTo(valueCell);
        if (!preset || (value.val() !== null && (!preset.type || preset.type === field.type))) {
          missingManaged.delete(field.id);
        }
        mode.val(preset ? preset.mode : 'unmanaged').prop('disabled', !saveProfile.length);
        mode.on('change', function() {
          value.prop('disabled', !saveProfile.length || mode.val() === 'unmanaged');
        }).trigger('change');
        value.prop('required', true);
        entries.push({field: field, mode: mode, value: value});
      });
      if (missingManaged.size) {
        biosStatus.text(editor.labels.incompatible);
      }
      saveProfile.prop('disabled', missingManaged.size > 0);
    }

    function selectProfile(profile) {
      activeHead = profile;
      renameProfile.add(deleteProfile).prop('disabled', !activeHead);
      profileName.val(activeHead ? activeHead.name : '').prop('readonly', !!activeHead || !saveProfile.length);
      modelDefault.prop('checked', !!(activeHead && activeHead.default));
      if (activeHead) {
        var match = evidence.findIndex(function(item) { return sameTarget(activeHead.profile.target, item.snapshot.target); });
        observationChoice.val(match < 0 ? '' : String(match));
      }
      drawBiosSettings();
    }

    bios.on('click', '.bios-profile-open', function() {
      var id = Number($(this).attr('data-profile'));
      selectProfile(editor.profiles.find(function(profile) { return profile.id === id; }));
    });
    $('#bios-profile-new').on('click', function() { selectProfile(null); });

    function postProfile(action, body, done) {
      $('#bios-profile-id').val(activeHead ? activeHead.id : '');
      $('#bios-profile-action').val(action);
      $('#bios-profile-body').val(JSON.stringify(body));
      biosForm.processForm(function(error) {
        if (error) {
          if (done) { done(); }
        } else {
          window.location.reload();
        }
      });
    }
    renameProfile.on('click', function() {
      if (!activeHead) { return; }
      bootbox.prompt({title: editor.labels.rename, value: activeHead.name, callback: function(name) {
        if (name !== null && name.trim() !== '') { postProfile('rename', {name: name}); }
      }});
    });
    deleteProfile.on('click', function() {
      if (!activeHead) { return; }
      bootbox.confirm(editor.labels.archive, function(ok) {
        if (ok) { postProfile('delete', {}); }
      });
    });
    observationChoice.on('change', drawBiosSettings);
    biosForm.on('submit', function(event) {
      event.preventDefault();
      if (!selectedObservation || saveProfile.prop('disabled')) {
        return;
      }
      var desired = [];
      entries.forEach(function(entry) {
        if (entry.mode.val() !== 'unmanaged') {
          var value = entry.value.val();
          var record = {
            id: entry.field.id,
            mode: entry.mode.val()
          };
          if (entry.field.type === 'integer') {
            record.integerValue = Number(value);
          } else {
            record.textValue = value;
          }
          desired.push(record);
        }
      });
      saveProfile.prop('disabled', true);
      postProfile('save', {
        observation: selectedObservation.id,
        provider: selectedObservation.snapshot.target.provider,
        name: profileName.val(),
        expectedRevision: activeHead ? activeHead.revision : 0,
        default: modelDefault.prop('checked'),
        desired: desired
      }, function() { saveProfile.prop('disabled', false); });
    });
  }

  // ---------------------------------------------------------------
  // GENERAL TAB
  $.registerGeneralTab({
    nameInputSel: '#hardwaremodel',
    formSel: '#hardwaremodel-general-form'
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
  // FIRMWARE MINIMUMS, the card below the General form (#4208). The dialogs are
  // there only for a user who may change a minimum.
  function setupMinimums() {
    var card = $('#hardwaremodel-minimums'),
      form = $('#hardwaremodel-minimum-form'),
      modal = $('#hardwaremodel-minimum-modal'),
      title = modal.find('.modal-title'),
      addTitle = title.text(),
      commit = $('#hardwaremodel-minimum-commit'),
      device = $('#firmware-minimum-device'),
      guid = $('#firmware-minimum-guid'),
      version = $('#firmware-minimum-version'),
      format = $('#firmware-minimum-format'),
      editBtn = $('#hardwaremodel-minimum-edit'),
      removeBtn = $('#hardwaremodel-minimum-remove'),
      removeModal = '#hardwaremodel-minimum-delete-modal',
      versionColumn = $.escapedColumn('version'),
      showVersion = versionColumn.render,
      // The last run of Remove selected, and whether it still runs.
      removal,
      removing = false,
      table;

    // Each number gets the same length, so 1.9.0 comes before 1.10.0 as text.
    versionColumn.type = 'string';
    versionColumn.render = function(d, type) {
      return type === 'sort'
        ? String(d).replace(/\d+/g, function(number) {
          return number.replace(/^0+(?=\d)/, '').padStart(20, '0');
        })
        : showVersion(d, type);
    };

    function followSelection() {
      var count = table.rows({selected: true}).count();
      removeBtn.prop('disabled', removing || count === 0);
      editBtn.prop('disabled', count !== 1);
    }

    table = $('#hardwaremodel-minimums-table').registerTable(followSelection, {
      columns: [
        $.escapedColumn('device'),
        $.escapedColumn('guid'),
        versionColumn,
        $.escapedColumn('versionFormat')
      ],
      order: [[1, 'asc']],
      rowId: 'id',
      language: {emptyTable: text(card, 'empty')},
      select: form.length ? undefined : false,
      processing: true,
      serverSide: false,
      ajax: {
        url: base + 'getMinimumList&id=' + encodeURIComponent(Common.id),
        type: 'get'
      }
    });
    if (!form.length) {
      return;
    }

    // Without a row the dialog adds. The GUID of a row stays: another GUID
    // makes a second minimum and does not change the first one.
    function openDialog(row) {
      form.find('.is-invalid').removeClass('is-invalid').next('span.invalid-feedback').remove();
      title.text(row ? text(card, 'edit-title') : addTitle);
      device.val('').closest('.row').toggleClass('d-none', !!row);
      guid.val(row ? row.guid : '').prop('readonly', !!row);
      version.val(row ? row.version : '');
      format.val(row ? row.versionFormat : '');
      modal.modal('show');
    }
    $('#hardwaremodel-minimum-add').on('click', function() {
      openDialog();
    });
    editBtn.on('click', function() {
      openDialog(table.rows({selected: true}).data()[0]);
    });
    // One GUID of a device is enough. The one that has a minimum comes first,
    // so a second save changes that minimum.
    device.on('change', function() {
      var option = device.find(':selected'),
        guids = option.data('guids'),
        set = table.rows().ids().toArray();
      if (!guids) {
        return;
      }
      guid.val(guids.filter(function(id) {
        return set.indexOf(id) !== -1;
      })[0] || guids[0]);
      format.val(option.data('format'));
    });
    form.on('submit', function(ev) {
      ev.preventDefault();
      commit.prop('disabled', true);
      form.processForm(function(err) {
        commit.prop('disabled', false);
        // A refusal keeps the dialog and the typed text.
        if (err) {
          return;
        }
        $.hideModal(modal);
        table.ajax.reload(null, false);
      });
    });

    // Remove selected is off from the first post until the last answer.
    function setRemoving(on) {
      removing = on;
      followSelection();
      fogSyncActionBox(table);
    }
    function remove(guids) {
      setRemoving(true);
      removal = $.postInTurn(form.attr('action'), guids, function(id) {
        return {firmwareMinimumGuid: id, firmwareMinimumRemove: 1};
      }, $.noop, function(refused) {
        // Null: no message of the server gave a reason.
        if (refused.some(function(item) { return item.reason === null; })) {
          $.notify(card.find('.card-title').text(), text(card, 'no-answer'), 'error');
        }
        $.finishConfirmDelete(removeModal);
        setRemoving(false);
        table.ajax.reload(null, false);
      });
    }
    removeBtn.on('click', function() {
      var guids = $.getSelectedIds(table);
      $.confirmDelete(guids.length, function(closed) {
        // Null is the click on Delete. It also calls when the dialog closes.
        if (closed) {
          return;
        }
        // $.confirmDelete() turned every button of the dialog off. Cancel stops
        // the run, and with the focus in the dialog Esc does too.
        $('#hardwaremodel-minimum-delete-cancel').prop('disabled', false).trigger('focus');
        remove(guids);
      }, {
        modal: removeModal,
        confirmSel: '#hardwaremodel-minimum-delete-confirm'
      });
    });
    $(removeModal).on('hide.bs.modal', function() {
      if (removal) {
        removal.stop();
      }
    });
  }

  if ($('#hardwaremodel-minimums-table').length) {
    setupMinimums();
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
