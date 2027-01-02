(function($) {
  var escapeHtml = function(str) {
    var div = document.createElement('div');
    div.appendChild(document.createTextNode(str));
    return div.innerHTML;
  }
    // ---------------------------------------------------------------
    // GENERAL TAB
    var generalFormBtn = $('#general-send'),
        generalDeleteBtn = $('#general-delete'),
        resetEncryptionBtn = $('#reset-encryption-data'),
        resetEncryptionModal = $('#resetencryptionmodal'),
        resetEncryptionCancelBtn = $('#resetencryptionCancel'),
        resetEncryptionConfirmBtn = $('#resetencryptionConfirm');

    // Input masking and validation checks
    $('#host').inputmask({mask: Common.masks.hostname, repeat: 15});
    $('#mac').inputmask({mask: Common.masks.mac});
    $.initProductKeyField('#key');

    $.registerGeneralTab({
        nameInputSel: '#host',
        formSel: '#host-general-form'
    });

    // Reset encryption confirmation modal.
    resetEncryptionBtn.on('click', function(e) {
        e.preventDefault();
        // Set our general form buttons disabled.
        $(this).prop('disabled', true);
        generalFormBtn.prop('disabled', true);
        generalDeleteBtn.prop('disabled', true);

        // Enable our modal buttons.
        resetEncryptionConfirmBtn.prop('disabled', false);
        resetEncryptionCancelBtn.prop('disabled', false);

        // Display the reset encryption modal
        resetEncryptionModal.modal('show');
    });

    // Modal canceled
    resetEncryptionCancelBtn.on('click', function(e) {
        e.preventDefault();

        // Set our modal buttons disabled.
        $(this).prop('disabled', true);
        resetEncryptionConfirmBtn.prop('disabled', true);

        // Enable our general form buttons.
        generalFormBtn.prop('disabled', false);
        generalDeleteBtn.prop('disabled', false);
        resetEncryptionBtn.prop('disabled', false);

        // Hide the modal
        resetEncryptionModal.modal('hide');
    });

    // Modal Confirmed
    resetEncryptionConfirmBtn.on('click', function(e) {
        e.preventDefault();

        // Set our modal buttons disabled.
        $(this).prop('disabled', true);
        resetEncryptionCancelBtn.prop('disabled', true);

        // Reset our encryption data.
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            opts = {
                id: Common.id
            };
        $.apiCall(method,action,opts,function(err) {
            // Enable our general form buttons.
            generalFormBtn.prop('disabled', false);
            generalDeleteBtn.prop('disabled', false);
            resetEncryptionBtn.prop('disabled', false);
            if (err) {
                return;
            }
            // Hide modal
            $.hideModal(resetEncryptionModal);
        });
    });

    // Remove agent seat. The Remove buttons and the modal exist only for a
    // user who holds host.edit; the strings come from the PHP-rendered
    // data attributes so they stay translated.
    var seatModal = $('#removeseatmodal'),
        seatConfirmBtn = $('#removeseatConfirm'),
        seatOS = '';

    $('#agent-seat-list').on('click', '.agent-seat-remove', function(e) {
        e.preventDefault();
        seatOS = $(this).attr('data-os') || '';
        var body = $('#removeseat-body');
        body.text(String(body.attr('data-template')).replace('%s', $(this).attr('data-name')));
        seatConfirmBtn.prop('disabled', false);
        seatModal.modal('show');
    });

    seatConfirmBtn.on('click', function(e) {
        e.preventDefault();
        $(this).prop('disabled', true);
        $.apiCall(
            'post',
            '../management/index.php?node=host&sub=removeAgentSeat&id=' + Common.id,
            {os: seatOS},
            function(err) {
                $.hideModal(seatModal);
                if (err) {
                    seatConfirmBtn.prop('disabled', false);
                    return;
                }
                // The seat list is rendered by PHP, so reload the page.
                $.reloadKeepingToasts();
            }
        );
    });

    // ---------------------------------------------------------------
    // MAC ADDRESS TAB
    var newmacForm = $('#macaddress-add-form'),
        newMacModal = $('#macaddressModal'),
        newMacAddModalBtn = $('#macaddress-add'),
        newmacAddBtn = $('#newmac-send'),
        newmacField = $('#newMac'),
        macTable = $('#host-macaddresses-table'),
        macImageIgnoreBtn = $('#macaddress-table-update-image'),
        macImageUnignoreBtn = $('#macaddress-table-update-unimage'),
        macClientIgnoreBtn = $('#macaddress-table-update-client'),
        macClientUnignoreBtn = $('#macaddress-table-update-unclient'),
        macPendingBtn = $('#macaddress-table-update-pending'),
        macUnpendingBtn = $('#macaddress-table-update-unpending'),
        macDeleteBtn = $('#macaddress-table-delete');

    disableMacButtons(true);
    newMacAddModalBtn.on('click', function(e) {
        e.preventDefault();
        newMacModal.modal('show');
    });

    newMacModal.registerModal(
        function(e) {
            // Disable the add button initially
            newmacAddBtn.prop('disabled', true);

            // Clear and focus
            newmacField.val('').trigger('focus');

            // Setup the mask and effects of the mask.
            newmacField.inputmask(
                {
                    mask: Common.masks.mac,
                    oncleared: function() {
                        newmacAddBtn.prop('disabled', true);
                    },
                    onincomplete: function() {
                        newmacAddBtn.prop('disabled', true);
                    },
                    oncomplete: function() {
                        newmacAddBtn.prop('disabled', false);
                    }
                }
            );

            // On keypress, if enter submit if able.
            newmacField.on('keypress', function(e) {
                if (e.which == 13 && !newmacAddBtn.prop('disabled')) {
                    newmacAddBtn.trigger('click');
                }
            });
        },
        function(e) {
            newmacField.off('keypress');
            newmacField.val('');
            $('#newMacDesc').val('');
        }
    );

    // Make sure we have masking set for mac add field.
    newmacForm.on('submit', function(e) {
        e.preventDefault();
    });
    newmacAddBtn.on('click', function() {
        $(this).prop('disabled', true);
        newmacForm.processForm(function(err) {
            newmacAddBtn.prop('disabled', false);
            if (err) {
                return;
            }
            newmacField.val('');
            $('#newMacDesc').val('');
            $.hideModal(newMacModal);
            macsTable.draw(false);
            macsTable.rows({selected: true}).deselect();
        });
    });
    function onMacsSelect(selected) {
        var disabled = selected.count() == 0;
        disableMacButtons(disabled);
    }
    function disableMacButtons(disable) {
        macImageIgnoreBtn.prop('disabled', disable);
        macImageUnignoreBtn.prop('disabled', disable);
        macClientIgnoreBtn.prop('disabled', disable);
        macClientUnignoreBtn.prop('disabled', disable);
        macPendingBtn.prop('disabled', disable);
        macUnpendingBtn.prop('disabled', disable);
        macDeleteBtn.prop('disabled', disable);
        if (macsTable) {
            fogSyncActionBox(macsTable);
        }
    }
    // After a request: on only for the rows that are still ticked.
    function resetMacButtons() {
        onMacsSelect(macsTable.rows({selected: true}));
    }
    var macsTable = macTable.registerTable(onMacsSelect, {
        order: [
            [0, 'asc']
        ],
        columns: [
            {data: 'mac'},
            // A per-MAC label, so a real column, not the row tooltip every
            // other grid's description becomes (fogKeptDescriptionColumns).
            {data: 'description', fogKeepColumn: true},
            {data: 'primary'},
            {data: 'imageIgnore'},
            {data: 'clientIgnore'},
            {data: 'pending'}
        ],
        rowId: 'id',
        columnDefs: [
            {
                responsivePriority: -1,
                render: function(data, type, row) {
                    if (type !== 'display') {
                        return data;
                    }
                    return (data || '') + macVendorIcon(row.mac_vendor);
                },
                targets: 0
            },
            {
                responsivePriority: -1,
                // The description is free text (the API and the edit
                // modal write it), so it is escaped for display. It was
                // returned raw, which made it an HTML sink. Other types
                // (sort, search, export) get the plain text.
                render: function(data, type, row) {
                    if (type !== 'display') {
                        return data;
                    }
                    // The pencil opens a form whose Update is locked for a
                    // user who may not edit the host.
                    if ($('#macdesc-send').hasClass('d-none')) {
                        return $.escapeHtml(data);
                    }
                    // The tooltip reuses the modal's own title, which PHP
                    // translated, so this script carries no English.
                    return '<button type="button" class="btn btn-link btn-sm p-0 me-1 macdesc-edit"'
                        + ' title="' + $.escapeHtml($.trim($('#macdescModal .modal-header').text())) + '">'
                        + '<i class="fas fa-pen"></i></button>'
                        + $.escapeHtml(data);
                },
                targets: 1
            },
            {
                render: function(data, type, row) {
                    var checkval = '';
                    if (data > 0) {
                        checkval = ' checked';
                    }
                    // No name attribute, on purpose. Responsive measures
                    // the grid by inserting a copy of it into the page.
                    // A copy of a checked radio in the same named group
                    // unchecks the real one, and the copy is then removed,
                    // so the primary MAC showed as unselected (forums
                    // 18310). onMacsRadioSelect() keeps one radio checked.
                    return '<div class="form-check">'
                        + '<input belongsto="primaryMacs" type="radio" class="primary" id="mac_'
                        + row.id
                        + '" value="'
                        + row.id
                        + '" wasoriginalprimary="'
                        + checkval
                        + '" '
                        + checkval
                        + '/>'
                        + '</div>';
                },
                targets: 2
            },
            {
                render: function(data, type, row) {
                    var checkval = '';
                    if (data > 0) {
                        checkval = ' checked';
                    }
                    return '<div class="form-check">'
                        + '<input type="checkbox" class="imageIgnore" name="imageIgnore[]" id="imageIgnore_'

                        + row.id
                        + '" value="'
                        + row.id
                        + '"'
                        + checkval
                        + '/>'
                        + '</div>';
                },
                targets: 3
            },
            {
                render: function(data, type, row) {
                    var checkval = '';
                    if (data > 0) {
                        checkval = ' checked';
                    }
                    return '<div class="form-check">'
                        + '<input type="checkbox" class="clientIgnore" name="clientIgnore[]" id="clientIgnore_'

                        + row.id
                        + '" value="'
                        + row.id
                        + '"'
                        + checkval
                        + '/>'
                        + '</div>';
                },
                targets: 4
            },
            {
                render: function(data, type, row) {
                    var checkval = '';
                    if (data > 0) {
                        checkval = ' checked';
                    }
                    return '<div class="form-check">'
                        + '<input type="checkbox" class="pending" name="pending[]" id="pending_'

                        + row.id
                        + '" value="'
                        + row.id
                        + '"'
                        + checkval
                        + '/>'
                        + '</div>';
                },
                targets: 5
            }
        ],
        processing: true,
        serverSide: true,
        ajax: {
            url: '../management/index.php?node='+Common.node+'&sub=getMacaddressesList&id='+Common.id,
            type: 'post'
        }
    });

    // Make our Mac addresses editable, but restricted to MAC Address formats.
    macsTable.on('draw',function() {
        Common.iCheck('#host-macaddresses-table input.primary');
        Common.iCheck('#host-macaddresses-table input.imageIgnore');
        Common.iCheck('#host-macaddresses-table input.clientIgnore');
        Common.iCheck('#host-macaddresses-table input.pending');
        $('#host-macaddresses-table input.primary').on('change', onMacsRadioSelect);
        $('#host-macaddresses-table input.imageIgnore').on('change', onMacsCheckboxSelect);
        $('#host-macaddresses-table input.clientIgnore').on('change', onMacsCheckboxSelect);
        $('#host-macaddresses-table input.pending').on('change', onMacsCheckboxSelect);
        // These save on change. The server hides the description Update from a
        // user who may not edit (EDIT_LOCKED_BUTTONS), so the cells lock with it.
        if ($('#macdesc-send').hasClass('d-none')) {
            $('#host-macaddresses-table tbody :input').prop('disabled', true);
        }
    });
    disableMacButtons(true);

    var onMacsRadioSelect = function(event) {
        disableMacButtons(true);
        if($(this).attr('belongsto') === 'primaryMacs') {
            // The radios share no name, so the browser does not clear
            // the previous choice; clear it here.
            $('#host-macaddresses-table input.primary').not(this).prop('checked', false);
            var id = parseInt($(this).val()),
                method = macImageIgnoreBtn.attr('method'),
                action = macImageIgnoreBtn.attr('action'),
                opts = {
                    updateprimary: 1,
                    primary: id
                };
            $.apiCall(method,action,opts,function(err) {
                resetMacButtons();
                if (err) {
                    // The server changed nothing. The other radios were
                    // cleared above, so each one goes back to its last draw.
                    $('#host-macaddresses-table input.primary').each(function() {
                        this.checked = $(this).attr('wasoriginalprimary') === ' checked';
                    });
                    return;
                }
                macsTable.draw(false);
                macsTable.rows({selected: true}).deselect();
            });
        }
    };
    var onMacsCheckboxSelect = function(event) {
        disableMacButtons(true);
        var box = this,
            imageIgnore = [],
            clientIgnore = [],
            pending = [];
        $('.imageIgnore').each(function() {
            if (this.checked) {
                imageIgnore.push(this.value);
            }
        });
        $('.clientIgnore').each(function() {
            if (this.checked) {
                clientIgnore.push(this.value);
            }
        });
        $('.pending').each(function() {
            if (this.checked) {
                pending.push(this.value);
            }
        });
        var id = parseInt($(this).val()),
            method = macImageIgnoreBtn.attr('method'),
            action = macImageIgnoreBtn.attr('action'),
            opts = {
                updatechecks: 1,
                imageIgnore: imageIgnore,
                clientIgnore: clientIgnore,
                pending: pending
            };
        $.apiCall(method,action,opts,function(err) {
            resetMacButtons();
            if (err) {
                // As in $.checkItemUpdate(): the server changed nothing.
                box.checked = !box.checked;
                return;
            }
            macsTable.draw(false);
            macsTable.rows({selected: true}).deselect();
        });
    };

    macDeleteBtn.on('click', function(e) {
        e.preventDefault();
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            opts = {
                toRemove: $.getSelectedIds(macsTable),
                removeMacs: 1
            };
        $.apiCall(method, action, opts, function(err) {
            resetMacButtons();
            if (err) {
                return;
            }
            macsTable.draw(false);
            macsTable.rows({selected: true}).deselect();
        });
    });
    macImageIgnoreBtn.on('click', function(e) {
        e.preventDefault();
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            opts = {
                imageIgnore: $.getSelectedIds(macsTable),
                markimageignore: 1
            };
        $.apiCall(method, action, opts, function(err) {
            resetMacButtons();
            if (err) {
                return;
            }
            macsTable.draw(false);
            macsTable.rows({selected: true}).deselect();
        });
    });
    macImageUnignoreBtn.on('click', function(e) {
        e.preventDefault();
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            opts = {
                imageIgnore: $.getSelectedIds(macsTable),
                markimageunignore: 1
            };
        $.apiCall(method, action, opts, function(err) {
            resetMacButtons();
            if (err) {
                return;
            }
            macsTable.draw(false);
            macsTable.rows({selected: true}).deselect();
        });
    });
    macClientIgnoreBtn.on('click', function(e) {
        e.preventDefault();
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            opts = {
                clientIgnore: $.getSelectedIds(macsTable),
                markclientignore: 1
            };
        $.apiCall(method, action, opts, function(err) {
            resetMacButtons();
            if (err) {
                return;
            }
            macsTable.draw(false);
            macsTable.rows({selected: true}).deselect();
        });
    });
    macClientUnignoreBtn.on('click', function(e) {
        e.preventDefault();
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            opts = {
                clientIgnore: $.getSelectedIds(macsTable),
                markclientunignore: 1
            };
        $.apiCall(method, action, opts, function(err) {
            resetMacButtons();
            if (err) {
                return;
            }
            macsTable.draw(false);
            macsTable.rows({selected: true}).deselect();
        });
    });
    macPendingBtn.on('click', function(e) {
        e.preventDefault();
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            opts = {
                pending: $.getSelectedIds(macsTable),
                markpending: 1
            };
        $.apiCall(method, action, opts, function(err) {
            resetMacButtons();
            if (err) {
                return;
            }
            macsTable.draw(false);
            macsTable.rows({selected: true}).deselect();
        });
    });
    macUnpendingBtn.on('click', function(e) {
        e.preventDefault();
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            opts = {
                pending: $.getSelectedIds(macsTable),
                markunpending: 1
            };
        $.apiCall(method, action, opts, function(err) {
            resetMacButtons();
            if (err) {
                return;
            }
            macsTable.draw(false);
            macsTable.rows({selected: true}).deselect();
        });
    });

    // Edit one MAC's description. Delegated, because the grid redraws its
    // rows. stopPropagation keeps the click from toggling row selection.
    var macDescModal = $('#macdescModal'),
        macDescMac = $('#macdescMac'),
        macDescField = $('#macdescDesc'),
        macDescSendBtn = $('#macdesc-send'),
        macDescHost = $('#macdescHost'),
        macDescId = 0;
    // The host the MAC belongs to. PHP renders this host as the one
    // option; typing searches the rest through /host/names, which returns
    // only hosts in the user's scope. dropdownParent keeps the list inside
    // the modal, or it opens behind it.
    macDescHost.select2({
        width: '100%',
        dropdownParent: macDescModal,
        minimumInputLength: 1,
        ajax: {
            delay: 250,
            url: function(params) {
                // `*` is the route's wildcard. The value is encoded twice:
                // the filter is itself a query string (#3709).
                return '../host/names?filter='
                    + encodeURIComponent(
                        'name='
                        + encodeURIComponent('*' + params.term + '*')
                    );
            },
            dataType: 'json',
            processResults: function(data) {
                // Same envelope handling as the group picker.
                var rows = (data && data.data) ? data.data : data;
                return {
                    results: $.map(rows, function(item) {
                        return {id: item.id, text: item.name};
                    })
                };
            }
        }
    });
    macTable.on('click', '.macdesc-edit', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var row = macsTable.row($(this).closest('tr')).data();
        if (!row) {
            return;
        }
        macDescId = row.id;
        macDescMac.val(row.mac);
        macDescField.val(row.description || '');
        // Start each edit on this host, whatever the last edit picked.
        macDescHost.val(String(Common.id)).trigger('change');
        macDescModal.modal('show');
    });
    // No inline onsubmit: the CSP refuses inline handlers.
    $('#macdesc-form').on('submit', function(e) {
        e.preventDefault();
    });
    macDescModal.on('shown.bs.modal', function() {
        macDescField.trigger('focus');
    });
    macDescField.on('keypress', function(e) {
        // Same guard as the add modal: a second Enter while the request
        // is in flight must not post again.
        if (e.which == 13) {
            e.preventDefault();
            if (!macDescSendBtn.prop('disabled')) {
                macDescSendBtn.trigger('click');
            }
        }
    });
    macDescSendBtn.on('click', function(e) {
        e.preventDefault();
        // The modal's own form carries the endpoint.
        var macDescForm = $('#macdesc-form'),
            method = macDescForm.attr('method'),
            action = macDescForm.attr('action'),
            opts = {
                updatedesc: 1,
                macid: macDescId,
                description: macDescField.val(),
                // The server moves the MAC only when this differs from
                // the host the page is on.
                newHost: macDescHost.val()
            };
        macDescSendBtn.prop('disabled', true);
        $.apiCall(method, action, opts, function(err) {
            macDescSendBtn.prop('disabled', false);
            if (err) {
                return;
            }
            $.hideModal(macDescModal);
            macsTable.draw(false);
        });
    });

    // Setup primary mac watcher.
    $('#host-macaddresses-table input.primary').on('change', onMacsRadioSelect);
    // Setup checkbox watchers.
    $('#host-macaddresses-table input.imageIgnore').on('change', onMacsCheckboxSelect);
    $('#host-macaddresses-table input.clientIgnore').on('change', onMacsCheckboxSelect);
    $('#host-macaddresses-table input.pending').on('change', onMacsCheckboxSelect);

    // ---------------------------------------------------------------
    // TASKING TAB
    var taskTable = $('#host-tasks-table'),
        taskModal = $('#task-modal');
    $.registerTaskTable('#host-tasks-table');

    // Shut down, restart and wake take no options, so there is no form to
    // fetch and no modal to open -- the click IS the action. They post to the
    // same endpoint the Hosts list uses, with a selection of one, so the two
    // surfaces cannot drift into behaving differently.
    taskTable.on('click', '.powertaskitem', function(e) {
        e.preventDefault();
        var action = $(this).attr('data-power'),
            $item = $(this);
        $item.addClass('disabled');
        $.apiCall(
            'post',
            '../management/index.php?node=host&sub=taskPowerMulti',
            {action: action, hosts: [Common.id]},
            function(err) {
                $item.removeClass('disabled');
            }
        );
    });
    taskTable.on('click', '.taskitem', function(e) {
        e.preventDefault();
        var taskName = $(this).text().trim();
        var method = $(this).attr('href');

        // Show Modal loading
        $('.task-name').text('Loading...');
        $('#task-form-holder').html("Loading, please wait...");
        $.setTaskingSend();
        $('#task-modal .modal-dialog').setLoading(true);
        taskModal.modal('show'); // NOTE: If you remove modal loading UI, you will need to put this after the HTML is added.
        // END: Show modal loading

        // Interrupt AJAX if modal closed
        var req;
        taskModal.on('hidden.bs.modal', function() {
            if(req != null){
                req.abort();
            }
        });
        // END: Interrupt AJAX if modal closed

        Pace.track(function() {
            req = $.ajax({
                type: 'get',
                url: method,
                dataType: 'json',
                success: function(data, textStatus, jqXHR) {
                    $('#task-form-holder').html($.parseHTML(data.msg));

                    // Hide modal loading
                    req = null;
                    $('#task-modal .modal-dialog').setLoading(false);
                    $('.task-name').text(taskName);
                    // END: Hide modal loading

                    var hostDeployForm = '#host-deploy-form';
                    $('<input type="hidden" name="reportTaskConflicts" value="1">').appendTo(hostDeployForm);
                    Common.iCheck('#task-form-holder input');
                    $.wireTaskSchedule($(hostDeployForm));

                    $.setTaskingSend(function(e) {
                        e.stopImmediatePropagation();
                        $(hostDeployForm).processForm(function(err) {
                            if (err) {
                                $.taskConflictActions(err, $(hostDeployForm), $('#tasking-send'));
                                return;
                            }
                            $.hideModal(taskModal);
                        });
                    });
                    taskModal.on('hidden.bs.modal', function(e) {
                        $(hostDeployForm).remove();
                        $('#task-form-holder').empty();
                        $.resetTaskRetry($('#tasking-send'));
                    });
                },
                error: function(jqXHR, textStatus, errorThrown) {
                    if(textStatus == 'abort') return; // Do not show error message on abort.
                    req = null;
                    // The modal stays open: see $.taskFormFailed (forum 18314).
                    $.taskFormFailed(jqXHR, taskName);
                }
            });
        });
    });



    // ASSOCIATIONS
    // ---------------------------------------------------------------
    // GROUP ASSOCIATION TAB
    var hostGroupsTable = $.registerAssociationTab({
        slug: 'host-group',
        item: 'group',
        sub: 'getGroupsList'
    });
    // Create-and-associate button/modal on the action row. Inert unless the
    // server rendered them, which it only does for users who can create groups.
    $.registerCreateAndAssociate('host-group', hostGroupsTable);

    // ---------------------------------------------------------------
    // PRINTER TAB
    //
    // Association area — the default-printer selector (below) lists only
    // associated printers, so refresh it on every redraw via onDraw. That fires
    // on the post-save redraw $.checkItemUpdate triggers, which lands after the
    // association commits (no race).
    var hostPrintersTable = $.registerAssociationTab({
        slug: 'host-printer',
        item: 'printer',
        sub: 'getPrintersList',
        onDraw: hostPrinterDefaultSelectorUpdate
    });
    // The printer create form is not inert markup -- it hides every type
    // section but the selected one -- and that JS lives on the printer pages,
    // which do not load here. onForm runs the same initializer against the
    // fetched form; node:'printer' because the helper would otherwise ask
    // ?node=host for getPrinterInfo. validate matches what the printer pages
    // pass, so the hidden sections are not validated.
    $.registerCreateAndAssociate('host-printer', hostPrintersTable, {
        onForm: function(form) {
            form.initPrinterFormUI({node: 'printer'});
        },
        validate: ':input:visible'
    });

    // Default area
    var hostPrinterDefaultUpdateBtn = $('#host-printer-default-send'),
        hostPrinterDefaultSelector = $('#printerselector');
    function hostPrinterDefaultSelectorUpdate() {
        var url = '../management/index.php?node='
            + Common.node
            + '&sub=getHostDefaultPrinters&id='
            + Common.id;
        Pace.ignore(function() {
            hostPrinterDefaultSelector.html('');
            $.get(url, function(data) {
                hostPrinterDefaultSelector.html(data.content);
                hostPrinterDefaultUpdateBtn.prop('disabled', data.disablebtn);
            }, 'json');
        });
    }

    function disablePrinterDefaultButtons(disable) {
        hostPrinterDefaultUpdateBtn.prop('disabled', disable);
    }

    hostPrinterDefaultSelectorUpdate();

    hostPrinterDefaultUpdateBtn.on('click', function(e) {
        e.preventDefault();
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            opts = {
                confirmdefault: 1,
                default: $('#printer option:selected').val()
            };
        $.apiCall(method,action,opts,function(err) {
            disablePrinterDefaultButtons(false);
            if (err) {
                return;
            }
        });
    });

    // Config area
    var hostPrinterConfigBtn = $('#printer-config-send');

    hostPrinterConfigBtn.on('click', function(e) {
        e.preventDefault();
        hostPrinterConfigBtn.prop('disabled', true);
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            opts = {
                confirmlevelup: 1,
                // Read the checked radio itself. The old '.checked input'
                // selector needed iCheck's wrapper div, which left with
                // AdminLTE 4, so it matched nothing and sent no level (#2046).
                level: $('input[name="level"]:checked').val()
            };
        $.apiCall(method,action,opts,function(err) {
            hostPrinterConfigBtn.prop('disabled', false);
            if (err) {
                return;
            }
        });
    });

    // ---------------------------------------------------------------
    // SNAPINS TAB
    // The snapin run-order panel (below) mirrors the associated set, so refresh
    // it after every add/remove/toggle commits via afterCommit.
    var hostSnapinsTable = $.registerAssociationTab({
        slug: 'host-snapin',
        item: 'snapin',
        sub: 'getSnapinsList',
        afterCommit: loadSnapinOrder
    });
    // The snapin create form drives its command builder from JS that normally
    // runs on the snapin pages, which do not load here. wirePackTypes matches
    // the snapin ADD page, since this modal renders the same _addFields() form.
    // The upload is multipart, which needs nothing extra: processForm() posts a
    // FormData built from the form, so the file rides along.
    $.registerCreateAndAssociate('host-snapin', hostSnapinsTable, {
        onForm: function(form) {
            form.initSnapinCommandUI({wirePackTypes: true});
        }
    });

    // ---------------------------------------------------------------
    // SNAPIN RUN ORDER
    var hostSnapinOrderList = $('#host-snapin-order-list'),
        hostSnapinOrderSaveBtn = $('#host-snapin-order-save');

    function updateSnapinOrderPositions() {
        hostSnapinOrderList.children('li').each(function(i) {
            $(this).find('.snapin-order-pos').text((i + 1) + '. ');
        });
    }

    function renderSnapinOrder(items) {
        hostSnapinOrderList.empty();
        if (!items || items.length === 0) {
            hostSnapinOrderList.append(
                $('<li>', {'class': 'list-group-item text-muted'})
                    .text('No snapins associated.')
            );
            hostSnapinOrderSaveBtn.prop('disabled', true);
            return;
        }
        hostSnapinOrderSaveBtn.prop('disabled', false);
        $.each(items, function(i, item) {
            var controls = $('<span>', {'class': 'float-end'})
                .append(
                    $('<button>', {
                        'type': 'button',
                        'class': 'btn btn-sm btn-secondary snapin-order-up',
                        'title': 'Move up'
                    }).append($('<i>', {'class': 'fas fa-arrow-up'})),
                    ' ',
                    $('<button>', {
                        'type': 'button',
                        'class': 'btn btn-sm btn-secondary snapin-order-down',
                        'title': 'Move down'
                    }).append($('<i>', {'class': 'fas fa-arrow-down'}))
                );
            hostSnapinOrderList.append(
                $('<li>', {
                    'class': 'list-group-item',
                    'data-id': item.id
                }).append(
                    $('<span>', {'class': 'snapin-order-pos'}),
                    $('<span>', {'class': 'snapin-order-name'}).text(item.name),
                    controls
                )
            );
        });
        updateSnapinOrderPositions();
    }

    function loadSnapinOrder() {
        $.ajax({
            url: '../management/index.php?node=' + Common.node
                + '&sub=getSnapinOrderList&id=' + Common.id,
            dataType: 'json',
            success: function(data) {
                renderSnapinOrder(data && data.data ? data.data : []);
            }
        });
    }

    hostSnapinOrderList.on('click', '.snapin-order-up', function(e) {
        e.preventDefault();
        var li = $(this).closest('li'),
            prev = li.prev('li');
        if (prev.length) {
            li.insertBefore(prev);
            updateSnapinOrderPositions();
        }
    });

    hostSnapinOrderList.on('click', '.snapin-order-down', function(e) {
        e.preventDefault();
        var li = $(this).closest('li'),
            next = li.next('li');
        if (next.length) {
            li.insertAfter(next);
            updateSnapinOrderPositions();
        }
    });

    hostSnapinOrderSaveBtn.on('click', function(e) {
        e.preventDefault();
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            order = [];
        hostSnapinOrderList.children('li').each(function() {
            var id = $(this).attr('data-id');
            if (id) {
                order.push(id);
            }
        });
        if (order.length === 0) {
            return;
        }
        $.apiCall(method, action, {snapinorder: order});
    });

    loadSnapinOrder();

    // ---------------------------------------------------------------
    // SOFTWARE TAB
    // Software Management Level card. The Exclusive preview shows only while
    // the Exclusive radio is selected.
    var softwareLevelBtn = $('#software-level-send'),
        softwareLevelPreview = $('#software-level-preview');

    $('input[name="softwarelevel"]').on('change', function() {
        softwareLevelPreview.toggleClass(
            'd-none',
            $('input[name="softwarelevel"]:checked').val() !== 'exclusive'
        );
    });

    softwareLevelBtn.on('click', function(e) {
        e.preventDefault();
        // An unsaved grid edit was chosen under the old level. A pending
        // "Stop managing" saved after a switch to Exclusive would uninstall
        // the package the admin chose to leave installed, so the level
        // waits until the grid is saved or undone.
        if (!$('#host-software-dirty').hasClass('d-none')) {
            $.notify(softwareLevelBtn.attr('data-dirty'), '', 'notice');
            return;
        }
        softwareLevelBtn.prop('disabled', true);
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            level = $('input[name="softwarelevel"]:checked').val(),
            opts = {
                confirmlevel: 1,
                softwarelevel: level
            };
        $.apiCall(method, action, opts, function(err) {
            softwareLevelBtn.prop('disabled', false);
            if (err) {
                return;
            }
            // The grid's Remove modal reads the saved level from here.
            $('#host-software-grid').attr('data-software-level', level);
        });
    });

    // One grid: this host's links in run order, then what it inherits. The
    // shared helper draws, edits and saves it.
    var hostSoftwareTable = $.registerSoftwareGrid({
        slug: 'host-software',
        node: Common.node,
        id: Common.id
    });

    // ---------------------------------------------------------------
    // BUNDLES TAB (#2707)
    // Association goes through Host::addBundles(), which stages the grant
    // for save(). The order list mirrors the grants.
    var hostBundleOrder = $.registerOrderList({
        list: '#host-bundle-order-list',
        save: '#host-bundle-order-save',
        sub: 'getBundleOrderList',
        field: 'bundleorder',
        empty: 'No bundles are granted to this host.'
    });
    var hostBundlesTable = $.registerAssociationTab({
        slug: 'host-bundle',
        item: 'bundle',
        sub: 'getBundlesList',
        afterCommit: hostBundleOrder.load
    });
    $.registerCreateAndAssociate('host-bundle', hostBundlesTable);

    // ---------------------------------------------------------------
    // SOFTWARE STATUS TAB (read only)
    var hostSoftwareStatusTable = $('#host-software-status-table').registerTable(null, {
        columns: [
            $.escapedColumn('software'),
            $.escapedColumn('package'),
            $.escapedColumn('desired'),
            $.escapedColumn('installed'),
            $.escapedColumn('status'),
            $.escapedColumn('returnCode'),
            $.escapedColumn('checked'),
            {
                data: 'details',
                render: function(d, t) {
                    var full = d === null ? '' : String(d),
                        clipped = full.length > 200
                            ? full.slice(0, 200) + '…'
                            : full;
                    if (t !== 'display') {
                        return full;
                    }
                    return '<span title="' + $.escapeHtml(full) + '">'
                        + $.escapeHtml(clipped)
                        + '</span>';
                }
            }
        ],
        order: [
            [6, 'desc']
        ],
        rowId: 'id',
        processing: true,
        serverSide: true,
        select: false,
        ajax: {
            url: '../management/index.php?node='
                + Common.node
                + '&sub=getSoftwareStatus&id='
                + Common.id,
            type: 'post'
        }
    });

    // ---------------------------------------------------------------
    // INSTALLED SOFTWARE TAB
    //
    // hsInstallDate/hsFirstSeen/hsLastSeen are nullable and hsPublisher/
    // hsArch can be '' -- $.escapedColumn already turns a null into '',
    // same as every other column here, so no per-column handling is needed.
    // Only a user who may remove software has the dialog.
    var removalModal = $('#installed-software-removal');
    $('#host-installed-software-table').registerTable(null, {
        columns: [
            // OS first: a dual-boot host reports one list per seat, and
            // the column search filters by it.
            $.escapedColumn('os'),
            $.escapedColumn('name'),
            $.escapedColumn('version'),
            $.escapedColumn('publisher'),
            $.escapedColumn('source'),
            $.escapedColumn('arch'),
            $.escapedColumn('installed'),
            $.escapedColumn('firstSeen'),
            $.escapedColumn('lastSeen')
        ],
        // Still by name, now column 1.
        order: [
            [1, 'asc']
        ],
        rowId: 'id',
        processing: true,
        serverSide: true,
        select: removalModal.length ? undefined : false,
        ajax: {
            url: '../management/index.php?node='
                + Common.node
                + '&sub=getInstalledSoftware&id='
                + Common.id,
            type: 'post'
        }
    });

    function setupSoftwareRemoval() {
        var openBtn = $('#installed-software-remove'),
            confirmBtn = $('#installed-software-removal-confirm'),
            countText = $('#installed-software-removal-count'),
            box = $('#installed-software-removal-lines'),
            lineHtml = $('#installed-software-removal-line').html(),
            // One for each row in the dialog: {id, name, element, picker, hint}.
            // A new selection does not change them.
            lines = [],
            // Goes up when the dialog opens or closes. An answer of an earlier
            // one does nothing.
            request = 0,
            // True until each picker has its answer.
            asking = false,
            // True from the click in the dialog until the last answer.
            removing = false,
            run = null,
            actions = $.registerRowActions($('#host-installed-software-table'), [
                {button: openBtn}
            ], function() {
                return removing;
            });

        function isChosen(line) {
            return !!line.picker.val();
        }
        // Shows how many lines Remove sends, and turns it on or off.
        function syncRemoval() {
            var chosen = lines.filter(isChosen).length,
                text = asking ? 'data-reading' : chosen === lines.length ? 'data-all' : 'data-some';
            confirmBtn.prop('disabled', asking || removing || !chosen);
            countText.text(countText.attr(text).replace('%1$d', chosen).replace('%2$d', lines.length));
        }
        function makeLine(row) {
            var element = $(lineHtml),
                pickerID = 'installed-software-removal-package-' + row.id,
                line = {
                    id: row.id,
                    name: row.name + ' (' + row.os + ')',
                    element: element,
                    picker: element.find('select').attr('id', pickerID),
                    hint: element.find('[role="status"]')
                };
            element.find('strong').text(line.name);
            element.find('label').attr('for', pickerID);
            line.picker.on('change', function() {
                showHint(line, '');
                syncRemoval();
            });
            return line;
        }
        function showHint(line, text, isError) {
            line.hint.text(text).toggleClass('text-danger', !!isError);
        }
        function fillPicker(line, choices) {
            var eligible = false;
            choices.forEach(function(choice) {
                var option = new Option(
                    choice.reason ? choice.name + ' — ' + choice.reason : choice.name,
                    choice.id,
                    false,
                    choice.suggested
                );
                option.disabled = !!choice.reason;
                line.picker.append(option);
                eligible = eligible || !choice.reason;
                if (choice.suggested) showHint(line, box.attr('data-suggested'));
            });
            line.picker.prop('disabled', choices.length === 0);
            if (!eligible) showHint(line, box.attr('data-empty'));
        }
        // Asks for the packages of one line, and then of the next one.
        function askFrom(at) {
            var asked = request;
            if (at >= lines.length) {
                asking = false;
                syncRemoval();
                return;
            }
            $.apiCall(
                'get',
                '../management/index.php?node=host&sub=getInstalledSoftwareRemoval&id=' + Common.id,
                {row: lines[at].id},
                function(err, data) {
                    if (asked !== request) return;
                    if (!err) {
                        fillPicker(lines[at], data.choices);
                    } else {
                        // With no answer, the server is not asked again.
                        lines.slice(at, err.status === 0 ? undefined : at + 1).forEach(function(line) {
                            showHint(line, data && data.error && $.apiErrorText(data) || confirmBtn.attr('data-no-answer'), true);
                        });
                    }
                    askFrom(err && err.status === 0 ? lines.length : at + 1);
                },
                undefined,
                // The line shows the reason.
                true
            );
        }

        openBtn.on('click', function() {
            request++;
            lines = actions.rows().data().toArray().map(makeLine);
            box.empty().append(lines.map(function(line) {
                return line.element;
            }));
            asking = true;
            syncRemoval();
            removalModal.modal('show');
            askFrom(0);
        });
        // Closing the dialog stops what is not sent yet.
        removalModal.on('hide.bs.modal', function() {
            request++;
            if (run) {
                run.stop();
            }
        });
        confirmBtn.on('click', function() {
            var asked = request,
                pickers = box.find('select:enabled');
            removing = true;
            pickers.prop('disabled', true);
            syncRemoval();
            actions.sync();
            run = $.postForRows({
                url: '../management/index.php?node=host&sub=removeInstalledSoftware&id=' + Common.id,
                rows: lines.filter(isChosen),
                body: function(line) {
                    return {row: line.id, software: line.picker.val()};
                },
                texts: confirmBtn,
                name: function(line) {
                    return line.name;
                },
                done: function(refused) {
                    removing = false;
                    actions.sync();
                    if (asked !== request) {
                        return;
                    }
                    if (!refused.length) {
                        $.hideModal(removalModal);
                        return;
                    }
                    // Only the refused lines stay, for another try.
                    lines = refused.map(function(item) {
                        showHint(item.row, item.reason, true);
                        return item.row;
                    });
                    box.children().not(lines.map(function(line) {
                        return line.element[0];
                    })).remove();
                    pickers.prop('disabled', false);
                    syncRemoval();
                }
            });
        });
    }
    if (removalModal.length) {
        setupSoftwareRemoval();
    }

    // ---------------------------------------------------------------
    // PERFORMANCE TAB (read only)
    //
    // One row per Performance Test run, newest first. The server formats the
    // rates and the ratio (getPerfTests), so every column only escapes. The
    // empty-state sentence is translated server side and handed over in a
    // hidden element.
    var hostPerfTestTable = $('#host-perftest-table').registerTable(null, {
        columns: [
            $.escapedColumn('date'),
            $.escapedColumn('disk'),
            $.escapedColumn('diskMBps'),
            $.escapedColumn('netMBps'),
            $.escapedColumn('cpuMBps'),
            $.escapedColumn('ratio'),
            $.escapedColumn('format'),
            $.escapedColumn('bottleneck'),
            $.escapedColumn('kernel'),
            $.escapedColumn('init')
        ],
        order: [
            [0, 'desc']
        ],
        rowId: 'id',
        processing: true,
        serverSide: true,
        select: false,
        language: {
            emptyTable: $('#host-perftest-empty').text()
        },
        ajax: {
            url: '../management/index.php?node='
                + Common.node
                + '&sub=getPerfTests&id='
                + Common.id,
            type: 'post'
        }
    });

    // ---------------------------------------------------------------
    // DISK HEALTH TAB (read only)
    //
    // One row per disk per SMART report, newest first. The server turns the
    // result into words and leaves a number the drive did not report empty
    // (getDiskHealth), so every column only escapes. The empty-state
    // sentence is translated server side and handed over in a hidden
    // element.
    var hostDiskHealthTable = $('#host-diskhealth-table').registerTable(null, {
        columns: [
            $.escapedColumn('date'),
            $.escapedColumn('disk'),
            $.escapedColumn('model'),
            $.escapedColumn('serial'),
            $.escapedColumn('result'),
            $.escapedColumn('tempc'),
            $.escapedColumn('wearpct'),
            $.escapedColumn('mediaerrors'),
            $.escapedColumn('reallocated'),
            $.escapedColumn('pending'),
            $.escapedColumn('poweronhours'),
            $.escapedColumn('selftest'),
            $.escapedColumn('source')
        ],
        order: [
            [0, 'desc']
        ],
        rowId: 'id',
        processing: true,
        serverSide: true,
        select: false,
        language: {
            emptyTable: $('#host-diskhealth-empty').text()
        },
        ajax: {
            url: '../management/index.php?node='
                + Common.node
                + '&sub=getDiskHealth&id='
                + Common.id,
            type: 'post'
        }
    });
    // The group Overview's Disk health badge links here with
    // #host-diskhealth. Nothing else on this page opens a tab from the URL
    // hash, so open this one when the page loads with it.
    if (window.location.hash === '#host-diskhealth') {
        $('a[data-bs-toggle="tab"][href="#host-diskhealth"]').tab('show');
    }

    // ---------------------------------------------------------------
    // FIRMWARE TAB (read only)
    //
    // One row per firmware device from the last Firmware Inventory task
    // (#2457). The server turns the updatable flag into words, so every
    // column only escapes. The empty-state sentence is translated server
    // side and handed over in a hidden element.
    var hostFirmwareTable = $('#host-firmware-table').registerTable(null, {
        columns: [
            $.escapedColumn('name'),
            $.escapedColumn('vendor'),
            $.escapedColumn('version'),
            $.escapedColumn('plugin'),
            $.escapedColumn('updatable'),
            $.escapedColumn('guids'),
            $.escapedColumn('date')
        ],
        order: [
            [0, 'asc']
        ],
        rowId: 'id',
        processing: true,
        serverSide: true,
        select: false,
        language: {
            emptyTable: $('#host-firmware-empty').text()
        },
        ajax: {
            url: '../management/index.php?node='
                + Common.node
                + '&sub=getFirmware&id='
                + Common.id,
            type: 'post'
        }
    });
    // The Firmware page's Host devices table links here with #host-firmware,
    // so open this tab when the page loads with it.
    if (window.location.hash === '#host-firmware') {
        $('a[data-bs-toggle="tab"][href="#host-firmware"]').tab('show');
    }

    // ---------------------------------------------------------------
    // NETWORK DISCOVERY TAB (read only)
    //
    // One row per network adapter and switch neighbor from the last
    // Network Discovery task (#2480). The switch sent the text, so it is
    // untrusted: every column only escapes. The server builds the speed,
    // VLAN and "No LLDP heard" text. The empty-state sentence is
    // translated server side and handed over in a hidden element.
    var hostNetDiscoveryTable = $('#host-netdiscovery-table').registerTable(null, {
        columns: [
            $.escapedColumn('interface'),
            $.escapedColumn('mac'),
            $.escapedColumn('speed'),
            $.escapedColumn('duplex'),
            $.escapedColumn('sysName'),
            $.escapedColumn('chassisID'),
            $.escapedColumn('portID'),
            $.escapedColumn('portDescr'),
            $.escapedColumn('vlan'),
            $.escapedColumn('mgmtIP'),
            $.escapedColumn('date')
        ],
        order: [
            [0, 'asc']
        ],
        rowId: 'id',
        processing: true,
        serverSide: true,
        select: false,
        language: {
            emptyTable: $('#host-netdiscovery-empty').text()
        },
        ajax: {
            url: '../management/index.php?node='
                + Common.node
                + '&sub=getNetworkDiscovery&id='
                + Common.id,
            type: 'post'
        }
    });

    // Where each network adapter was connected before (#2477): one row per
    // continuous connection, newest first. The switch sent the text, so
    // every column only escapes. The server builds the Switch, speed and
    // VLAN text.
    var hostNetConnectionTable = $('#host-netconnection-table').registerTable(null, {
        columns: [
            $.escapedColumn('interface'),
            $.escapedColumn('mac'),
            $.escapedColumn('switch'),
            $.escapedColumn('portID'),
            $.escapedColumn('portDescr'),
            $.escapedColumn('vlan'),
            $.escapedColumn('speed'),
            $.escapedColumn('firstSeen'),
            $.escapedColumn('lastSeen')
        ],
        order: [
            [8, 'desc']
        ],
        rowId: 'id',
        processing: true,
        serverSide: true,
        select: false,
        ajax: {
            url: '../management/index.php?node='
                + Common.node
                + '&sub=getNetworkConnectionHistory&id='
                + Common.id,
            type: 'post'
        }
    });

    // FOG CLIENT AREA
    // ---------------------------------------------------------------
    // CLIENT SETTINGS TAB
    // Association area — col 0 is the module name (not a mainLink), given
    // responsivePriority so it never collapses.
    // A module is a SWITCH with three states, not a link that exists or
    // does not (ADR 0038):
    //
    //   On       a host row saying yes
    //   Off      a host row saying no -- and only a host may say it, so it
    //            beats every group grant
    //   Not set  no host row; the module's default decides, and a group
    //            that grants the module turns it on (GH-1972)
    //
    // So the cell is a select, not a checkbox. Unticking a checkbox deletes
    // the row, which under this design means "not set" -- and a group grant
    // would then switch the module straight back on, which is the opposite
    // of what the click meant.
    //
    // The row-selection plumbing is untouched: "Add selected" and "Remove
    // selected" read DataTables' own selection, not this control, so bulk
    // still works and now means On and Not set respectively.
    function moduleStateSelect(row) {
        // NULL from the LEFT JOIN is the third state, and it must not be
        // confused with '0'. == null catches null and undefined only.
        var state = row.state == null
                ? 'unset'
                : (parseInt(row.state, 10) === 1 ? 'on' : 'off'),
            options = [
                ['on', 'On'],
                ['off', 'Off'],
                ['unset', 'Not set']
            ],
            // w-auto, because .form-select is width:100%. A cell whose only
            // content is a 100%-wide control has no intrinsic width, so the
            // auto layout gives the column its header width -- and
            // fogSeedColWidths() then measures that and freezes it into the
            // <colgroup> before .fog-table-fixed goes on, where content can
            // no longer widen it. The select was 35px inside a 53px column
            // and every option read as "O". Sized to its widest option
            // instead, the seeded width fits the control.
            html = '<select class="form-select form-select-sm w-auto module-state"'
                + ' data-module="' + $.escapeHtml(String(row.id)) + '">';
        $.each(options, function(i, opt) {
            html += '<option value="' + opt[0] + '"'
                + (state === opt[0] ? ' selected' : '')
                + '>' + opt[1] + '</option>';
        });

        return html + '</select>';
    }

    var hostModulesTable = $.registerAssociationTab({
        slug: 'host-module',
        item: 'module',
        sub: 'getModulesList',
        columns: [
            {data: 'name'},
            {data: 'association'}
        ],
        columnDefs: [
            {
                responsivePriority: -1,
                targets: 0
            }
        ],
        checkboxRender: moduleStateSelect,
        // Bound here rather than once at load: the cell is re-rendered on
        // every draw, so a handler bound to the old element is gone. .off()
        // first for the same reason the shared checkbox binding does it --
        // a responsive recalc redraws and would otherwise stack handlers
        // and fire one commit per draw.
        onDraw: function(table) {
            var btn = $('#host-module-send');
            $('#host-module-table select.module-state')
                .off('change.moduleState')
                .on('change.moduleState', function() {
                    var sel = $(this);
                    $.apiCall(
                        btn.attr('method'),
                        btn.attr('action'),
                        {
                            confirmmodulestate: 1,
                            moduleid: sel.data('module'),
                            state: sel.val()
                        },
                        function(err) {
                            if (err) {
                                // Redraw so the control shows what the
                                // server actually holds. Leaving the failed
                                // choice on screen is the worse outcome:
                                // the row would read as OFF while the host
                                // still says nothing.
                                table.draw(false);
                                return;
                            }
                            table.draw(false);
                        }
                    );
                });
        }
    });

    // Auto log out area
    var hostModuleAloBtn = $('#host-alo-send'),
        hostModuleAloForm = $('#host-alo-form');

    function disableModuleAloButtons(disable) {
        hostModuleAloBtn.prop('disabled', disable);
    }

    hostModuleAloForm.on('submit', function(e) {
        e.preventDefault();
    });

    hostModuleAloBtn.on('click', function(e) {
        e.preventDefault();
        disableModuleAloButtons(true);
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            opts = {
                confirmalosend: 1,
                tme: $('#tme').val()
            };
        $.apiCall(method,action,opts,function(err) {
            disableModuleAloButtons(false);
            if (err) {
                return;
            }
            var url = '../management/index.php?node='
                + Common.node
                + '&sub=getHostAloVals'
                + '&id='
                + Common.id;
            Pace.ignore(function() {
                $.get(url, function(data) {
                    $('#tme').val(data.tme);
                }, 'json');
            });
        });
    });

    // ---------------------------------------------------------------
    // BIOS CREDENTIALS TAB
    var biosCredentialForm = $('#bios-credential-form');
    biosCredentialForm.on('submit', function(e) {
        e.preventDefault();
        var actions = biosCredentialForm.find('button[name="bios_action"]'),
            remove = actions.filter('[value="remove"]'),
            password = biosCredentialForm.find('#bios-supervisor-password'),
            submitter = e.originalEvent && e.originalEvent.submitter,
            action = submitter ? submitter.value : 'set',
            fields = biosCredentialForm.serializeArray().filter(function(field) {
                return action === 'set' || field.name !== 'bios_password';
            }),
            removeWasDisabled = remove.prop('disabled');
        fields.push({name: 'bios_action', value: action});
        password.val('');
        actions.prop('disabled', true);
        $.post(biosCredentialForm.attr('action'), fields, function(data) {
            removeWasDisabled = !data.configured;
            $('#bios-credential-status').text(data.msg);
        }, 'json').fail(function(xhr) {
            $.notifyFromAPI(xhr.responseJSON, xhr);
        }).always(function() {
            actions.prop('disabled', false);
            remove.prop('disabled', removeWasDisabled);
        });
    });

    // ACTIVE DIRECTORY TAB
    var ADForm = $('#active-directory-form'),
        ADFormBtn = $('#ad-send'),
        ADClearBtn = $('#ad-clear'),
        ADJoinDomain = $('#adEnabled');

    ADJoinDomain.on('change', function(e) {
        if (!this.checked) {
            return;
        }
        var indomain = $('#adDomain'),
            inou = $('#adOU'),
            inuser = $('#adUsername'),
            inpass = $('#adPassword');
        if (indomain.val() && inou.val() && inuser.val() && inpass.val()) {
            return;
        }
        Pace.ignore(function() {
            $.get('../management/index.php?sub=adInfo', function(data) {
                if (!indomain.val()) {
                    indomain.val(data.domainname);
                }
                if (!inou.val()) {
                    inou.val(data.ou)
                }
                if (!inuser.val()) {
                    inuser.val(data.domainuser);
                }
                if (!inpass.val()) {
                    inpass.val(data.domainpass);
                }
            }, 'json');
        });
    });

    ADForm.on('submit',function(e) {
        e.preventDefault();
    });
    ADFormBtn.on('click',function() {
        ADFormBtn.prop('disabled', true);
        ADClearBtn.prop('disabled', true);
        ADForm.processForm(function(err) {
            ADFormBtn.prop('disabled', false);
            ADClearBtn.prop('disabled', false);
        });
    });
    // The directory lookup is a POST, so it carries the CSRF token.
    // The button stays off while the lookup runs, so a second click cannot
    // start a second directory query.
    $('#rejoin-inspect').on('click', function() {
        var inspectBtn = $(this);
        inspectBtn.prop('disabled', true);
        $.post(ADForm.attr('action'), {rejoin_inspect_target: 1}, function(d) {
            $('#rejoin-target-candidate').html(d.html);
        }, 'json').fail(function(jqXHR) {
            $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
        }).always(function() {
            inspectBtn.prop('disabled', false);
        });
    });
    // Approve the legacy FOG Client's key, so it receives the domain join
    // password. A POST, so it carries the CSRF token. Bound directly, not
    // delegated from document: a document handler would be added again on
    // every AJAX visit to this page. On success the status line replaces the
    // button, so nothing needs to bind again.
    $('#approve-client').on('click', function() {
        var approveBtn = $(this);
        approveBtn.prop('disabled', true);
        // client_key names the key this page showed; the server refuses the
        // approval if a different key is bound now.
        $.post(ADForm.attr('action'), {
            approve_client: 1,
            // attr(), not data(): data() turns a hex string that looks
            // numeric, such as 12e45..., into a number.
            client_key: approveBtn.attr('data-client-key')
        }, function(d) {
            $.notifyFromAPI(d, false);
            $('#legacy-client-vouch').html(d.html);
        }, 'json').fail(function(jqXHR) {
            $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
            approveBtn.prop('disabled', false);
        });
    });
    ADClearBtn.on('click',function() {
        ADClearBtn.prop('disabled', true);
        ADFormBtn.prop('disabled', true);

        var restoreMap = [];
        ADForm.find('input[type="text"], input[type="password"], textarea').each(function(i, e) {
            restoreMap.push({checkbox: false, e: e, val: $(e).val()});
            $(e).val('');
            $(e).prop('disabled', true);
        });
        ADForm.find('input[type=checkbox]').each(function(i, e) {
            restoreMap.push({checkbox: true, e: e, val: $(e)[0].checked});
            $(e).prop('checked', false).trigger('change');
            $(e).prop('disabled', true);
        });

        ADForm.find('input[type=text], input[type=password], textarea').val('');
        ADForm.find('input[type=checkbox]').prop('checked', false).trigger('change');

        ADForm.processForm(function(err) {
            ADClearBtn.prop('disabled', false);
            ADFormBtn.prop('disabled', false);
            for (var i = 0; i < restoreMap.length; i++) {
                var field = restoreMap[i];
                if (field.checkbox) {
                    if (err) {
                        $(field.e).prop('checked', !!field.val).trigger('change');
                    }
                    $(field.e).prop('disabled', false);
                } else {
                    if (err) {
                        $(field.e).val(field.val);
                    }
                    $(field.e).prop('disabled', false);
                }
            }
        });
    });

    // ---------------------------------------------------------------
    // POWER MANAGMENT TAB

    // The form Control elements of Power Management.
    var powermanagementForm = $('#host-powermanagement-cron-form'),
        // Insert Form cron elements.
        minutes = $('.cronmin', powermanagementForm),
        hours = $('.cronhour', powermanagementForm),
        dom = $('.crondom', powermanagementForm),
        month = $('.cronmonth', powermanagementForm),
        dow = $('.crondow', powermanagementForm),
        scheduleModal = $('#scheduleModal'),
        scheduleBtn = $('#scheduleBtn'),
        scheduleModalCancelBtn = $('#scheduleCancelBtn'),
        scheduleModalCreateBtn = $('#scheduleCreateBtn'),
        scheduleForm = $('#host-powermanagement-cron-form'),
        pmdelete = $('#pm-delete');

    // FOG Cron
    $('.fogcron').cron({
        initial: '* * * * *',
        onChange: function() {
            var vals = $(this).cron('value').split(' ');
            minutes.val(vals[0]);
            hours.val(vals[1]);
            dom.val(vals[2]);
            month.val(vals[3]);
            dow.val(vals[4]);
        }
    });
    powermanagementForm.on('submit', function(e) {
        e.preventDefault();
    });
    // The Power Management List element.
    function onPMSelect(selected) {
        var disable = selected.count() == 0;
    }

    var powermanagementTable = $('#host-powermanagement-table').registerTable(onPMSelect, {
        columns: [
            {data: 'id'},
            {data: 'action'}
        ],
        columnDefs: [
            {
                targets: 0,
                render: function(data, type, row) {
                    return escapeHtml(row.min)
                        + ' '
                        + escapeHtml(row.hour)
                        + ' '
                        + escapeHtml(row.dom)
                        + ' '
                        + escapeHtml(row.month)
                        + ' '
                        + escapeHtml(row.dow);
                }
            }
        ],
        rowId: 'id',
        processing: true,
        serverSide: true,
        ajax: {
            url: '../management/index.php?node='
                + Common.node
                + '&sub=getPowermanagementList&id='
                + Common.id,
            type: 'post'
        }
    });

    scheduleBtn.on('click', function(e) {
        e.preventDefault();
        scheduleModal.modal('show');
    });
    scheduleModal.registerModal();
    // Outside the dialog events: a handler for each opening sent the form twice.
    scheduleModalCreateBtn.on('click', function() {
        $(this).prop('disabled', true);
        scheduleForm.processForm(function(err) {
            scheduleModalCreateBtn.prop('disabled', false);
            if (err) {
                return;
            }
            $.hideModal(scheduleModal);
            powermanagementTable.draw(false);
        });
    });

    pmdelete.on('click', function(e) {
        scheduleBtn.prop('disabled', true);

        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            toDel = $.getSelectedIds(powermanagementTable),
            opts = {
                pmdelete: 1,
                rempowermanagements: toDel
            };
        $.apiCall(method,action,opts,function(err) {
            scheduleBtn.prop('disabled', false);
            if (err) {
                return;
            }
            powermanagementTable.draw(false);
            powermanagementTable.rows({selected: true}).deselect();
        });
    });

    // ---------------------------------------------------------------
    // INVENTORY TAB
    var hostInventoryForm = $('#host-inventory-form'),
        hostInventoryUpdateBtn = $('#host-inventory-send');

    hostInventoryForm.on('submit', function(e) {
        e.preventDefault();
    });

    hostInventoryUpdateBtn.on('click', function(e) {
        e.preventDefault();
        $(this).prop('disabled', true);
        var method = hostInventoryForm.attr('method'),
            action = hostInventoryForm.attr('action'),
            opts = {
                confirminventoryadd: 1,
                pu: $('#pu').val(),
                other1: $('#other1').val(),
                other2: $('#other2').val()
            };
        // Drawn only for a user who may edit the host (#2651). Absent, the
        // post carries no choice and the model stays as it is.
        if ($('#hardwaremodel').length) {
            opts.hardwaremodel = $('#hardwaremodel').val();
        }
        $.apiCall(method,action,opts,function(err) {
            hostInventoryUpdateBtn.prop('disabled', false);
            if (err) {
                return;
            }
            // As processForm() does: see fogHasUnsavedForm().
            hostInventoryForm.removeData('fogUnsaved');
        })
    });

    // HISTORY TABS
    // ---------------------------------------------------------------
    // LOGIN HISTORY TAB
    // Absent for a user without usertracking.view -- the tab is not
    // rendered at all (ADR 0023), so there is nothing to register.
    var $hostLoginHist = $('#host-login-history-table');
    var hostHistoryLoginTable = !$hostLoginHist.length ? null :
      $hostLoginHist.registerTable(null, {
        // Every column escapes. `username` and `description` are written by
        // the client check-in, so they are attacker-writable, and DataTables
        // writes cell data as HTML unless a column supplies its own render.
        // Route returns these as plain text -- the escape is the reader's
        // job, the same way the inventory report below does it.
        columns: [
            $.escapedColumn('createdTime'),
            $.escapedColumn('action'),
            $.escapedColumn('username'),
            $.escapedColumn('description')
        ],
        order: [
            [0, 'desc']
        ],
        rowId: 'id',
        processing: true,
        serverSide: true,
        select: false,
        ajax: {
            url: '../management/index.php?node='
                + Common.node
                + '&sub=getLoginHist&id='
                + Common.id,
            type: 'post'
        }
    });

    // ---------------------------------------------------------------
    // IMAGE HISTORY TAB
    var hostHistoryImageTable = $('#host-image-history-table').registerTable(null, {
        // taskLog since imagingLog was retired (ADR 0022 decision 3).
        // statename is added by Route's tasklog column case; the rest are
        // the model's own keys.
        columns: [
            {data: 'createdBy'},
            {data: 'createdTime'},
            {data: 'statename'},
            {data: 'taskTypeName'},
            {data: 'imageName'},
            // The report text of a warning or an error. A machine on the
            // network wrote it, so it is escaped.
            {data: 'text', render: $.fn.dataTable.render.text()}
        ],
        order: [
            [1, 'desc']
        ],
        rowId: 'id',
        processing: true,
        serverSide: true,
        select: false,
        ajax: {
            url: '../management/index.php?node='
                + Common.node
                + '&sub=getImageHist&id='
                + Common.id,
            type: 'post'
        }
    });

    // ---------------------------------------------------------------
    // SNAPIN HISTORY TAB
    var hostHistorySnapinTable = $('#host-snapin-history-table').registerTable(null, {
        columns: [
            {data: 'snapinLink'},
            {data: 'checkin'},
            {data: 'complete'},
            {data: 'diff'},
            {data: 'return'},
            {data: 'status'}
        ],
        columnDefs: [
            {
                responsivePriority: -1,
                render: function(data, type, row) {
                    return data;
                },
                targets: 0
            },
        ],
        order: [
            [1, 'desc']
        ],
        rowId: 'id',
        processing: true,
        serverSide: true,
        select: false,
        ajax: {
            url: '../management/index.php?node='
                + Common.node
                + '&sub=getSnapinHist&id='
                + Common.id,
            type: 'post'
        }
    });

    // ---------------------------------------------------------------
    // AGENT ACTIVITY TAB
    //
    // The same rows the Logging > Agent Activity page shows for this host,
    // through the same query. Every column escapes: an audit row carries
    // subject labels and detail text a machine on the network supplied, and
    // DataTables writes cell data as HTML unless a column renders it.
    var agentOutcomeClass = {
        allowed: 'text-bg-success',
        denied: 'text-bg-danger',
        failed: 'text-bg-warning',
        partial: 'text-bg-warning',
        unknown: 'text-bg-secondary'
    };
    function agentEscaped(field) {
        return {
            data: field,
            render: function(d, t) {
                // display only: the CSV/copy exports ask for other types and
                // escaping those would put &amp; into the exported file.
                return t === 'display'
                    ? $.escapeHtml(d === null ? '' : String(d))
                    : d;
            }
        };
    }
    var hostAgentActivityTable = $('#host-agent-activity-table').registerTable(null, {
        columns: [
            agentEscaped('createdTime'),
            agentEscaped('type'),
            agentEscaped('text'),
            {
                data: 'outcome',
                render: function(d, t) {
                    var v = d === null ? '' : String(d);
                    if (t !== 'display') {
                        return v;
                    }
                    return '<span class="badge '
                        + (agentOutcomeClass[v] || agentOutcomeClass.unknown)
                        + '">' + $.escapeHtml(v) + '</span>';
                }
            }
        ],
        order: [
            [0, 'desc']
        ],
        rowId: 'id',
        processing: true,
        serverSide: true,
        select: false,
        ajax: {
            url: '../management/index.php?node='
                + Common.node
                + '&sub=getAgentActivity&id='
                + Common.id,
            type: 'post'
        }
    });

    // Enable searching
    if (Common.search && Common.search.length > 0) {
        macsTable.search(Common.search).draw();
        // Associations
        hostGroupsTable.search(Common.search).draw();
        hostPrintersTable.search(Common.search).draw();
        hostSnapinsTable.search(Common.search).draw();
        hostBundlesTable.search(Common.search).draw();
        if (hostSoftwareTable) {
            hostSoftwareTable.search(Common.search).draw();
        }
        // FOG Client
        hostModulesTable.search(Common.search).draw();
        powermanagementTable.search(Common.search).draw();
        // History
        if (hostHistoryLoginTable) {
          hostHistoryLoginTable.search(Common.search).draw();
        }
        hostHistoryImageTable.search(Common.search).draw();
        hostHistorySnapinTable.search(Common.search).draw();
        hostSoftwareStatusTable.search(Common.search).draw();
    }

    // ---------------------------------------------------------------
    // SITE TAB
    // Single dropdown, so registerSelectTab rather than the grid wiring.
    // node:'site' adds the create-and-select button when the user holds
    // site.create; without it the tab is just the select and Update.
    $.registerSelectTab({
        slug: 'host-site',
        send: 'site-send',
        node: 'site'
    });
})(jQuery);
