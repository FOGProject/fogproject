(function($) {
    // ---------------------------------------------------------------
    // GENERAL TAB
    var generalFormBtn = $('#general-send'),
        generalDeleteBtn = $('#general-delete'),
        resetEncryptionBtn = $('#reset-encryption-data'),
        resetEncryptionModal = $('#resetencryptionmodal'),
        resetEncryptionCancelBtn = $('#resetencryptionCancel'),
        resetEncryptionConfirmBtn = $('#resetencryptionConfirm'),
        opts = {};

    // Mask for product key.
    $.initProductKeyField('#key');

    $('#andHosts').on('change', function(e) {
        if (!this.checked) {
            opts = {};
            return;
        }
        opts = {andHosts: 1};
    });

    $.registerGeneralTab({
        nameInputSel: '#group',
        formSel: '#group-general-form',
        deleteOpts: function() {
            $('#andHosts').trigger('change');
            return opts;
        }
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
                groupid: Common.id
            };
        $.apiCall(method, action, opts, function(err) {
            // Enable our general form buttons.
            generalFormBtn.prop('disabled', false);
            generalDeleteBtn.prop('disabled', false);
            resetEncryptionBtn.prop('disabled', false);
            if (err) {
                return;
            }
            // Hide modal
            resetEncryptionModal.modal('hide');
        });
    });

    // ---------------------------------------------------------------
    // TASKS TAB
    var taskItem = $('.taskitem'),
        taskModal = $('#task-modal');
    // The one loader for the task form: the Tasks tab links and the info
    // card's Deploy and Multi-Cast buttons both open it, so the image
    // picker, schedule fields and conflict handling live in one place.
    var openTaskForm = function(taskName, method) {
        // Show Modal loading
        $('.task-name').text('Loading...');
        $('#task-form-holder').html("Loading, please wait...");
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

                    var scheduleType = $('input[name="scheduleType"]'),
                        groupDeployForm = '#group-deploy-form',
                        minutes = $('#cronMin', $(groupDeployForm)),
                        hours = $('#cronHour', $(groupDeployForm)),
                        dom = $('#cronDom', $(groupDeployForm)),
                        month = $('#cronMonth', $(groupDeployForm)),
                        dow = $('#cronDow', $(groupDeployForm)),
                        createTaskBtn = $('#tasking-send');
                    Common.iCheck('#task-form-holder input');

                    $('#checkdebug').on('change', function(e) {
                        if (!this.checked) {
                            return;
                        }
                        $('.hideFromDebug,.delayedinput,.croninput').addClass('d-none');
                        $('.instant').prop('checked', true).trigger('change');
                    }).on('change', function(e) {
                        if (this.checked) {
                            return;
                        }
                        $('.hideFromDebug').removeClass('d-none');
                    });
                    $('input[name="scheduleType"]').on('change', function(e) {
                        switch (this.value) {
                            case 'instant':
                                $('.delayedinput,.croninput').addClass('d-none');
                                break;
                            case 'single':
                                $('.delayedinput').removeClass('d-none');
                                $('.croninput').addClass('d-none');
                                $('#delayedinput').datetimepicker('show');
                                break;
                            case 'cron':
                                $('.delayedinput').addClass('d-none');
                                $('.croninput').removeClass('d-none');
                                break;
                        }
                    });
                    $('#tasking-send').on('click', function(e) {
                        e.stopImmediatePropagation();
                        // processForm hands the callback the jqXHR on a
                        // failure. A 409 lists member hosts that already
                        // hold a task (#2213): the task modal stays open
                        // under the conflict modal, and a choice posts the
                        // same form again with `conflicts` set.
                        //
                        // A second 409 asks whether a multicast deploy may
                        // make one session for each storage group its hosts
                        // are in (#2313). Each 409 asks one question and the
                        // answer to the other stays in the form, so the
                        // admin is never asked twice for the same post: a
                        // conflict choice survives the split re-post, and a
                        // split confirmation survives a conflict re-post.
                        var answer = function(name, value) {
                            var field = $('input[name="' + name + '"]', $(groupDeployForm));
                            if (!field.length) {
                                field = $('<input type="hidden" name="' + name + '"/>')
                                    .appendTo($(groupDeployForm));
                            }
                            field.val(value);
                        };
                        // An answer covers one deploy only, so a retry after
                        // a refusal or a stop asks again.
                        var clearAnswers = function() {
                            $(
                                'input[name="conflicts"],input[name="splitByStorageGroup"]',
                                $(groupDeployForm)
                            ).remove();
                        };
                        var send = function() {
                            $(groupDeployForm).processForm(function(err) {
                                if (err) {
                                    if ($.groupTaskConflicts(err, function(choice) {
                                        answer('conflicts', choice);
                                        send();
                                    }, clearAnswers)) {
                                        return;
                                    }
                                    if ($.groupTaskSplit(err, function() {
                                        answer('splitByStorageGroup', '1');
                                        send();
                                    }, clearAnswers)) {
                                        return;
                                    }
                                    clearAnswers();
                                    return;
                                }
                                taskModal.modal('hide');
                            });
                        };
                        send();
                    });
                    taskModal.on('hide.bs.modal', function(e) {
                        $(groupDeployForm).remove();
                        $('#task-form-holder').empty();
                    });
                    $('#delayedinput').datetimepicker({format: 'YYYY-MM-DD HH:mm:ss'});
                    $('.fogcron').cron({
                        initial: '* * * * *',
                        onChange: function() {
                            vals = $(this).cron('value').split(' ');
                            minutes.val(vals[0]);
                            hours.val(vals[1]);
                            dom.val(vals[2]);
                            month.val(vals[3]);
                            dow.val(vals[4]);
                        }
                    });
                },
                error: function(jqXHR, textStatus, errorThrown) {
                    if(textStatus == 'abort') return; // Do not show error message on abort.
                    req = null;
                    // See $.taskFormFailed (forum 18314).
                    $.taskFormFailed(jqXHR, taskName);
                }
            });
        });
    };
    taskItem.on('click', function(e) {
        e.preventDefault();
        openTaskForm($(this).text(), $(this).attr('href'));
    });
    // The info card's group Deploy and Multi-Cast carry data-open-form (see
    // FOGPageRender::renderQuickTaskActions) and are skipped by the one-click
    // handler in fog.common.js. The card sits outside this tab, so bind by
    // the button's own data; the URL is the one the Tasks tab links carry.
    $('#edit-info-card .fog-quicktask[data-open-form]')
        .off('click.fogOpenForm')
        .on('click.fogOpenForm', function(e) {
            e.preventDefault();
            var btn = $(this);
            openTaskForm(
                btn.text().trim(),
                '?node=group&sub=deploy&id=' + encodeURIComponent(btn.data('id'))
                + '&type=' + encodeURIComponent(btn.data('type'))
            );
        });

    // ASSOCIATIONS
    // ---------------------------------------------------------------
    // HOST ASSOCIATION TAB
    var groupHostsTable = $.registerAssociationTab({
        slug: 'group-host',
        item: 'host',
        sub: 'getHostsList'
    });

    // GH-1938: mass edit the members. The group id goes to the server, which
    // resolves the membership itself, so no grid paging can cut it short.
    // The button is absent when the user cannot mass edit hosts.
    $.registerMassEdit({
        button: '#group-massedit-open',
        selection: function() {
            return {group: Common.id};
        }
    });

    // ---------------------------------------------------------------
    // PRINTER TAB
    // Association area
    // ADR 0038: the group owns its printers, so this is the plain on/off
    // association tab. It replaced a tri-state one that showed All/Some/None
    // coverage across member hosts with an n-of-total drill-down -- a whole
    // vocabulary that existed only because the group owned nothing itself.
    var groupPrintersTable = $.registerAssociationTab({
        slug: 'group-printer',
        item: 'printer',
        sub: 'getPrintersList',
        onDraw: function() {
            groupPrinterDefaultSelectorUpdate();
        }
    });
    // The printer create form hides all but the selected type section, and that
    // JS lives on the printer pages, which do not load here. node:'printer'
    // because Common.node is 'group' here and would aim getPrinterInfo wrong.
    // validate matches what the printer pages pass, so hidden sections are not
    // validated. Association goes through Group::addPrinter(), which writes
    // one grant row on the group.
    $.registerCreateAndAssociate('group-printer', groupPrintersTable, {
        onForm: function(form) {
            form.initPrinterFormUI({node: 'printer'});
        },
        validate: ':input:visible'
    });

    // Default area
    var groupPrinterDefaultUpdateBtn = $('#group-printer-default-send'),
        groupPrinterDefaultSelector = $('#printerselector'),
        groupPrinterDefaultSelectorUpdate = function() {
            var url = '../management/index.php?node='
                + Common.node
                + '&sub=getPrintersSelect&printerID='
                + $('#printer option:selected').val();
            Pace.ignore(function() {
                groupPrinterDefaultSelector.html('');
                $.get(url, function(data) {
                    groupPrinterDefaultSelector.html(data.content);
                    groupPrinterDefaultUpdateBtn.prop('disabled', data.disablebtn);
                }, 'json');
            });
        };

    function disablePrinterDefaultButtons(disable) {
        groupPrinterDefaultUpdateBtn.prop('disabled', disable);
    }

    groupPrinterDefaultSelectorUpdate();

    groupPrinterDefaultUpdateBtn.on('click', function(e) {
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

    // ---------------------------------------------------------------
    // SNAPINS TAB
    // Association area
    var groupSnapinsTable = $.registerAssociationTab({
        slug: 'group-snapin',
        item: 'snapin',
        sub: 'getSnapinsList',
        afterCommit: loadGroupSnapinOrder
    });
    // wirePackTypes matches the snapin ADD page, since this modal renders the
    // same _addFields() form. Association goes through Group::addSnapin(),
    // which writes one grant row on the group.
    $.registerCreateAndAssociate('group-snapin', groupSnapinsTable, {
        onForm: function(form) {
            form.initSnapinCommandUI({wirePackTypes: true});
        }
    });

    // ---------------------------------------------------------------
    // GROUP SNAPIN RUN ORDER (the snapins this group grants)
    var groupSnapinOrderList = $('#group-snapin-order-list'),
        groupSnapinOrderSaveBtn = $('#group-snapin-order-save');

    function updateGroupSnapinOrderPositions() {
        groupSnapinOrderList.children('li').each(function(i) {
            $(this).find('.snapin-order-pos').text((i + 1) + '. ');
        });
    }

    function renderGroupSnapinOrder(items) {
        groupSnapinOrderList.empty();
        if (!items || items.length === 0) {
            groupSnapinOrderList.append(
                $('<li>', {'class': 'list-group-item text-muted'})
                    .text('No snapins are shared by every host in this group.')
            );
            groupSnapinOrderSaveBtn.prop('disabled', true);
            return;
        }
        groupSnapinOrderSaveBtn.prop('disabled', false);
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
            groupSnapinOrderList.append(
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
        updateGroupSnapinOrderPositions();
    }

    function loadGroupSnapinOrder() {
        $.ajax({
            url: '../management/index.php?node=' + Common.node
                + '&sub=getSnapinOrderList&id=' + Common.id,
            dataType: 'json',
            success: function(data) {
                renderGroupSnapinOrder(data && data.data ? data.data : []);
            }
        });
    }

    groupSnapinOrderList.on('click', '.snapin-order-up', function(e) {
        e.preventDefault();
        var li = $(this).closest('li'),
            prev = li.prev('li');
        if (prev.length) {
            li.insertBefore(prev);
            updateGroupSnapinOrderPositions();
        }
    });

    groupSnapinOrderList.on('click', '.snapin-order-down', function(e) {
        e.preventDefault();
        var li = $(this).closest('li'),
            next = li.next('li');
        if (next.length) {
            li.insertAfter(next);
            updateGroupSnapinOrderPositions();
        }
    });

    groupSnapinOrderSaveBtn.on('click', function(e) {
        e.preventDefault();
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            order = [];
        groupSnapinOrderList.children('li').each(function() {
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

    loadGroupSnapinOrder();

    // ---------------------------------------------------------------
    // SOFTWARE TAB
    // One grid: the software this group grants, in run order. The shared
    // helper draws, edits and saves it.
    var groupSoftwareTable = $.registerSoftwareGrid({
        slug: 'group-software',
        node: Common.node,
        id: Common.id
    });

    // FOG CLIENT AREA
    // ---------------------------------------------------------------
    // CLIENT SETTINGS TAB
    // Association area
    var groupModulesTable = $.registerAssociationTab({
        slug: 'group-module',
        item: 'module',
        sub: 'getModulesList',
        columns: [
            // Aisle 097: this tab overrides the default association column set,
            // so it reads the raw 'name' field rather than the server-escaped
            // mainLink. Latent today (module names are not user-writable through
            // the UI) but it is the same sink shape as the snapin tab.
            {data: 'name', render: $.fn.dataTable.render.text()},
            {data: 'association'}
        ]
    });

    // ---------------------------------------------------------------
    // POWER MANAGEMENT TAB
    //
    // ADR 0038: the grid lists the GROUP'S OWN grants -- one row per schedule
    // the group grants, not a summary of what its member hosts hold. It reads
    // ?sub=getGrouppowermanagementList, a page endpoint rather than a REST
    // route, for the reason GroupManagement::getGrouppowermanagementList()
    // gives.
    var powermanagementDeleteBtn = $('#powermanagement-delete'),
        powermanagementDeleteModal = $('#deletepowermanagementmodal'),
        powermanagementDeleteConfirmBtn = $('#deletepowermanagementConfirm'),
        pmGrantDelete = $('#pm-delete'),
        ondemandModalBtn = $('#ondemandBtn'),
        ondemandModal = $('#ondemandModal'),
        ondemandModalConfirmBtn = $('#ondemandCreateBtn'),
        scheduleModalBtn = $('#scheduleBtn'),
        scheduleModal = $('#scheduleModal'),
        scheduleModalConfirmBtn = $('#scheduleCreateBtn'),
        instantForm = $('#group-powermanagement-instant-form'),
        scheduleForm = $('#group-powermanagement-cron-form'),
        minutes = $('.cronmin', scheduleForm),
        hours = $('.cronhour', scheduleForm),
        dom = $('.crondom', scheduleForm),
        month = $('.cronmonth', scheduleForm),
        dow = $('.crondow', scheduleForm);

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

    // No select callback: the delete button posts the ticked ids and an empty
    // post is a no-op, which is how the host page's identical grid behaves.
    // A disable-on-empty handler here would have to agree with registerTable's
    // notion of "selected" on first draw, and getting that wrong leaves the
    // button dead rather than merely unhelpful.
    var powermanagementTable = $('#group-powermanagement-table').registerTable(null, {
        columns: [
            {data: 'id'},
            {data: 'action'}
        ],
        columnDefs: [
            {
                targets: 0,
                // The five cron fields joined for display. escapeHtml on each
                // rather than $.escapedColumn on the column, because the cell
                // is built from five values and there is no single one to
                // escape.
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
                + '&sub=getGrouppowermanagementList&id='
                + Common.id,
            type: 'post'
        }
    });

    scheduleForm.on('submit', function(e) {
        e.preventDefault();
    });
    instantForm.on('submit', function(e) {
        e.preventDefault();
    });

    // New scheduled grant.
    scheduleModalBtn.on('click', function(e) {
        e.preventDefault();
        scheduleModal.modal('show');
    });
    scheduleModal.registerModal(
        function(e) {
            scheduleModalConfirmBtn.on('click', function() {
                $(this).prop('disabled', true);
                scheduleForm.processForm(function(err) {
                    scheduleModalConfirmBtn.prop('disabled', false);
                    if (err) {
                        return;
                    }
                    scheduleModal.modal('hide');
                    powermanagementTable.draw(false);
                });
            });
        },
        function(e) {
            $(this).modal('hide');
        }
    );

    // New immediate task. Still a fan-out, so it changes nothing in the grid
    // above -- no redraw, because no grant was created.
    ondemandModalBtn.on('click', function(e) {
        e.preventDefault();
        ondemandModal.modal('show');
    });
    ondemandModal.registerModal(
        function(e) {
            ondemandModalConfirmBtn.on('click', function() {
                $(this).prop('disabled', true);
                instantForm.processForm(function(err) {
                    ondemandModalConfirmBtn.prop('disabled', false);
                    if (err) {
                        return;
                    }
                    ondemandModal.modal('hide');
                });
            });
        },
        function(e) {
            $(this).modal('hide');
        }
    );

    // Revoke the ticked grants.
    pmGrantDelete.on('click', function(e) {
        e.preventDefault();
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            toDel = $.getSelectedIds(powermanagementTable),
            opts = {
                pmremove: 1,
                remgrants: toDel
            };
        $.apiCall(method, action, opts, function(err) {
            if (err) {
                return;
            }
            powermanagementTable.draw(false);
            powermanagementTable.rows({selected: true}).deselect();
        });
    });

    // The legacy sweep: member hosts' OWN rows, not this group's grants.
    powermanagementDeleteBtn.on('click', function(e) {
        e.preventDefault();
        powermanagementDeleteModal.modal('show');
    });
    powermanagementDeleteConfirmBtn.on('click', function(e) {
        e.preventDefault();
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            opts = {
                pmdelete: 1
            };
        $.apiCall(method, action, opts, function(err) {
            if (err) {
                return;
            }
            powermanagementDeleteModal.modal('hide');
        });
    });

    // ---------------------------------------------------------------
    // INVENTORY TAB

    // HISTORY TABS
    // ---------------------------------------------------------------
    // LOGIN HISTORY TAB
    // Absent for a user without usertracking.view -- see the host page.
    var $groupLoginHist = $('#group-login-history-table');
    var groupHistoryLoginTable = !$groupLoginHist.length ? null :
      $groupLoginHist.registerTable(null, {
        // hostLink stays raw -- it is a server-built <a>, and escaping it
        // would print the markup literally. Everything beside it is plain
        // text from Route and escapes here; `username` and `description`
        // are written by the client check-in. Same split as the inventory
        // report and the host page's copy of this tab.
        columns: [
            {data: 'hostLink'},
            $.escapedColumn('createdTime'),
            $.escapedColumn('action'),
            $.escapedColumn('username'),
            $.escapedColumn('description')
        ],
        // Host first, because RowGroup only groups correctly when the
        // grouped column is the primary sort -- otherwise a host's rows
        // scatter and its group header repeats. Then createdTime
        // descending, so newest is at the top WITHIN each host, which is
        // what the three host-page tabs already do.
        //
        // Column 0 is hostLink. Sorting it ascending puts the hosts in
        // alphabetical order, not id order: the model joins `hosts` into
        // its list query and Route::_hostNameOrder() sorts the column on
        // the joined name. All of that is server-side -- these grids are
        // serverSide:true, so DataTables sorts nothing itself.
        order: [
            [0, 'asc'],
            [1, 'desc']
        ],
        rowId: 'id',
        rowGroup: {
            dataSrc: 'hostLink'
        },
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
    var groupHistoryImageTable = $('#group-image-history-table').registerTable(null, {
        columns: [
            {data: 'hostLink'},
            {data: 'createdBy'},
            {data: 'createdTime'},
            {data: 'statename'},
            {data: 'taskTypeName'},
            {data: 'imageName'}
        ],
        // Host first, because RowGroup only groups correctly when the
        // grouped column is the primary sort -- otherwise a host's rows
        // scatter and its group header repeats. Then createdTime
        // descending, so newest is at the top WITHIN each host, which is
        // what the three host-page tabs already do.
        //
        // Column 0 is hostLink. Sorting it ascending puts the hosts in
        // alphabetical order, not id order: the model joins `hosts` into
        // its list query and Route::_hostNameOrder() sorts the column on
        // the joined name. All of that is server-side -- these grids are
        // serverSide:true, so DataTables sorts nothing itself.
        order: [
            [0, 'asc'],
            [2, 'desc']
        ],
        rowId: 'id',
        rowGroup: {
            dataSrc: 'hostLink'
        },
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
    var groupHistorySnapinTable = $('#group-snapin-history-table').registerTable(null, {
        columns: [
            {data: 'hostLink'},
            {data: 'snapinLink'},
            {data: 'checkin'},
            {data: 'complete'},
            {data: 'diff'},
            {data: 'return'},
            {data: 'status'}
        ],
        // Host first, because RowGroup only groups correctly when the
        // grouped column is the primary sort -- otherwise a host's rows
        // scatter and its group header repeats. Then checkin
        // descending, so newest is at the top WITHIN each host, which is
        // what the three host-page tabs already do.
        //
        // Column 0 is hostLink. Sorting it ascending puts the hosts in
        // alphabetical order, not id order: the model joins `hosts` into
        // its list query and Route::_hostNameOrder() sorts the column on
        // the joined name. All of that is server-side -- these grids are
        // serverSide:true, so DataTables sorts nothing itself.
        order: [
            [0, 'asc'],
            [2, 'desc']
        ],
        rowId: 'id',
        rowGroup: {
            dataSrc: 'hostLink'
        },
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

    // Enable searching
    if (Common.search && Common.search.length > 0) {
        // Associations
        groupHostsTable.search(Common.search).draw();
        groupPrintersTable.search(Common.search).draw();
        groupSnapinsTable.search(Common.search).draw();
        if (groupSoftwareTable) {
            groupSoftwareTable.search(Common.search).draw();
        }
        // FOG Client
        groupModulesTable.search(Common.search).draw();
        // History
        if (groupHistoryLoginTable) {
          groupHistoryLoginTable.search(Common.search).draw();
        }
        groupHistoryImageTable.search(Common.search).draw();
        groupHistorySnapinTable.search(Common.search).draw();
    }

    // ---------------------------------------------------------------
    // OVERVIEW TAB
    // Fills the placeholders groupOverview() renders from getOverview().
    var overviewTable = null,
        overviewMembers = 0,
        overviewPowerBtn = null;

    // The striped progress bar of the Active Tasks list, copied from
    // fog.task.list.js on purpose: a group-side copy avoids a dependency
    // between two page scripts. The value is already an integer.
    function overviewProgressBar(pct) {
        var value = parseInt(pct, 10) || 0;
        return '<div class="progress progress-md active">'
            + '<div class="progress-bar progress-bar-success progress-bar-striped" role="progressbar" aria-valuenow="'
            + value
            + '" aria-valuemin="0" aria-valuemax="100" style="width:'
            + value
            + '%">'
            + value
            + '%'
            + '</div>'
            + '</div>';
    }

    // Sets a tile's number and its warning color. The tile is a card that
    // renderStatTiles() draws, so the color is the card's own class.
    function overviewTile(id, text, warn) {
        var tile = $('#' + id);
        tile.text(text);
        tile.closest('.card')
            .toggleClass('card-danger', !!warn)
            .toggleClass('card-primary', !warn);
    }

    // The hosts table. Client-side: the rows come with the JSON. Built once;
    // refreshes replace the rows and keep the sort, search and page.
    function overviewHostsTable(i18n) {
        if (overviewTable) {
            return overviewTable;
        }
        var pingBadge = {
            online: 'text-bg-success',
            offline: 'text-bg-danger',
            unknown: 'text-bg-secondary'
        };
        overviewTable = $('#group-overview-hosts').registerTable(null, {
            data: [],
            // Classic paging: the table sits in a tab that is hidden at
            // load, which Scroller cannot measure.
            scroller: false,
            // The grid is not a selection list.
            select: false,
            columns: [
                {data: 'name'},
                {data: 'mac'},
                {data: 'ip'},
                {data: 'ping'},
                {data: 'image'},
                {data: 'task'},
                {data: 'deployed'}
            ],
            columnDefs: [
                {
                    targets: 0,
                    render: function(data, type, row) {
                        if (type !== 'display') {
                            return data;
                        }
                        return '<a href="../management/index.php?node=host'
                            + '&sub=edit&id=' + parseInt(row.id, 10) + '">'
                            + $.escapeHtml(data) + '</a>';
                    }
                },
                {
                    targets: 3,
                    render: function(data, type) {
                        // Ping off: nothing to show, so a dash.
                        if (data === 'off') {
                            return type === 'display'
                                ? '<span class="text-muted">&mdash;</span>' : '';
                        }
                        var label = String(i18n[data] || data);
                        if (type !== 'display') {
                            return label;
                        }
                        return '<span class="badge ' + pingBadge[data] + '">'
                            + $.escapeHtml(label) + '</span>';
                    }
                },
                {
                    targets: 5,
                    render: function(data, type) {
                        if (!data) {
                            return type === 'display'
                                ? '<span class="text-muted">&mdash;</span>' : '';
                        }
                        var text = data.type + ' ('
                            + String(i18n[data.state] || data.state) + ')';
                        if (type !== 'display') {
                            return text;
                        }
                        var html = $.escapeHtml(text);
                        // Only a running imaging task has a percent.
                        if (data.progress !== null && data.progress !== undefined) {
                            html += overviewProgressBar(data.progress);
                        }
                        return html;
                    }
                },
                {
                    targets: 6,
                    render: function(data, type) {
                        if (data) {
                            return $.escapeHtml(data);
                        }
                        return type === 'display'
                            ? '<span class="text-muted">&mdash;</span>' : '';
                    }
                }
            ],
            rowId: 'id',
            language: {emptyTable: i18n.noHosts || ''}
        });
        return overviewTable;
    }

    function renderGroupOverview(d) {
        // The text comes from PHP (data-i18n), so it is translated there.
        var i18n = $('#group-overview-card').data('i18n') || {},
            fmt = function(key, n) {
                return String(i18n[key] || '').replace('%d', n);
            },
            gap = $('#group-overview-gap'),
            none = '<span class="text-muted">' + $.escapeHtml(i18n.none || '')
                + '</span>';
        overviewMembers = parseInt(d.members, 10) || 0;

        // 1. Tiles. With no expected count, show the member count alone.
        var members = String(d.members);
        if (d.expected > 0) {
            members += ' / ' + d.expected;
        }
        overviewTile('group-overview-tile-members', members, d.missing > 0);
        overviewTile(
            'group-overview-tile-online',
            d.pingActive ? d.online : '—',
            false
        );
        overviewTile(
            'group-overview-tile-offline',
            d.pingActive ? d.offline : '—',
            d.pingActive && d.offline > 0
        );
        overviewTile('group-overview-tile-tasks', d.queued + d.running, false);
        $('#group-overview-ping-off').toggleClass('d-none', !!d.pingActive);

        // 2. Details. One image, or a warning when the hosts differ.
        var image = $('#group-overview-image');
        if (d.mixedImages) {
            image.html('<span class="text-warning">'
                + $.escapeHtml(fmt('mixed', d.images.length)) + '</span>');
        } else if (d.images.length > 0) {
            image.text(d.images[0].name);
        } else {
            image.html(none);
        }
        if (d.expected > 0) {
            $('#group-overview-expected').text(d.expected);
        } else {
            $('#group-overview-expected').text(i18n.notSet || '');
        }
        // text-bg-* pins the text color too, which the theme needs.
        gap.removeClass('text-bg-warning').text('');
        if (d.missing > 0) {
            gap.addClass('text-bg-warning').text(fmt('missing', d.missing));
        } else if (d.over > 0) {
            gap.addClass('text-bg-warning').text(fmt('over', d.over));
        }
        var profiles = '';
        $.each(d.profiles, function(i, p) {
            profiles += '<div><a href="../management/index.php?node=regprofile'
                + '&sub=edit&id=' + parseInt(p.id, 10) + '">'
                + $.escapeHtml(p.name) + '</a> <small class="text-muted">'
                + $.escapeHtml(p.mask) + '</small></div>';
        });
        $('#group-overview-profiles').html(profiles || none);

        // 4. Hosts. clear().rows.add().draw(false) keeps the user's sort,
        // search and page. registerTable() loads the saved table state from
        // the server, so DataTables builds the table after registerTable()
        // returns. A draw before that throws (there is no tbody yet), so the
        // rows go in through ready(), which waits for the build.
        var hostsTable = overviewHostsTable(i18n);
        hostsTable.ready(function() {
            hostsTable.clear().rows.add(d.hosts).draw(false);
        });

        // 5. Recent tasks.
        var recent = '';
        $.each(d.recent, function(i, r) {
            recent += '<tr><td>' + $.escapeHtml(r.time) + '</td><td>'
                + $.escapeHtml(r.host) + '</td><td>' + $.escapeHtml(r.type)
                + '</td><td>' + $.escapeHtml(r.image) + '</td><td>'
                + $.escapeHtml(String(i18n[r.state] || r.state))
                + '</td></tr>';
        });
        if (recent === '') {
            recent = '<tr><td colspan="5" class="text-muted">'
                + $.escapeHtml(i18n.noDeploys || '') + '</td></tr>';
        }
        $('#group-overview-recent tbody').html(recent);
    }

    // Restart all and Shutdown all. They post to the Power Management tab's
    // own immediate action (pmaddod=1), after a confirmation with the count.
    $('#group-overview-card .group-overview-power').on('click', function(e) {
        e.preventDefault();
        var i18n = $('#group-overview-card').data('i18n') || {},
            key = $(this).data('action') === 'shutdown'
                ? 'shutdownConfirm' : 'restartConfirm';
        overviewPowerBtn = $(this);
        $('#group-overview-power-text').text(
            String(i18n[key] || '').replace('%d', overviewMembers)
        );
        // The modal type colors its footer buttons (fog-default-ui.scss):
        // danger for Shutdown, warning for Restart.
        $('#group-overview-power-modal')
            .removeClass('modal-danger modal-warning')
            .addClass(key === 'shutdownConfirm'
                ? 'modal-danger' : 'modal-warning')
            .modal('show');
    });
    $('#group-overview-power-go').on('click', function(e) {
        e.preventDefault();
        var btn = overviewPowerBtn;
        // Taken before the request so a second click has nothing to send.
        overviewPowerBtn = null;
        $('#group-overview-power-modal').modal('hide');
        if (!btn) {
            return;
        }
        // The cron fields stay empty: an immediate action has no schedule.
        $.apiCall(
            'post',
            btn.data('url'),
            {pmaddod: 1, action: btn.data('action')}
        );
    });

    function loadGroupOverview() {
        // doPageLoad() cannot cancel a stray timer, so end quietly once the
        // tab is gone from the page.
        if (!document.querySelector('#group-overview')) {
            return;
        }
        $.ajax({
            url: '../management/index.php?node=' + Common.node
                + '&sub=getOverview&id=' + Common.id,
            dataType: 'json',
            success: renderGroupOverview
        });
    }

    loadGroupOverview();
    // setInterval, not a setTimeout chain: doPageLoad() clears intervals.
    setInterval(loadGroupOverview, 10000);

    // ---------------------------------------------------------------
    // SITE TAB
    // Single dropdown, so registerSelectTab rather than the grid wiring.
    // node:'site' adds the create-and-select button when the user holds
    // site.create; without it the tab is just the select and Update.
    $.registerSelectTab({
        slug: 'group-site',
        send: 'site-send',
        node: 'site'
    });
})(jQuery)
