(function($) {
    var addToGroup = $('#addSelectedToGroup'),
        deleteSelected = $('#deleteSelected'),
        massEdit = $('#massEditSelected'),
        setModel = $('#setHardwareModel'),
        setModelModal = $('#setHardwareModelModal'),
        queueTask = $('#queueTask'),
        queueTaskModal = $('#queueTaskModal'),
        groupModal = $('#addToGroupModal'),
        groupModalSelect = $('#groupSelect'),
        createnewBtn = $('#createnew'),
        createnewModal = $('#createnewModal'),
        createForm = $('#create-form'),
        createnewSendBtn = $('#send');
    var groupList = [];
    var selectedIds = new Set(),
        projectingSelection = false,
        openListSelection = $('#openHostListSelection'),
        selectionCount = $('#host-selection-count'),
        listModal = $('#hostListSelection'),
        listText = $('#hostListSelectionText'),
        identifierType = $('#hostIdentifierType'),
        identifiers = $('#hostIdentifiers'),
        preview = $('#hostSelectionPreview'),
        resolveIdentifiers = $('#resolveHostIdentifiers'),
        applyMatches = $('#applyHostMatches'),
        selectionError = $('#hostSelectionError'),
        lookupRequest;
    // How many rows were ticked when the Queue Task modal was opened. Read
    // again at submit time rather than trusted: the grid stays interactive
    // behind the modal.
    var queueCount = 0;

    function disableButtons(disable) {
        addToGroup.prop('disabled', disable);
        deleteSelected.prop('disabled', disable);
        massEdit.prop('disabled', disable);
        setModel.prop('disabled', disable);
        queueTask.prop('disabled', disable);
    }
    disableButtons(true);

    function onSelect() {
        var count = selectedIds.size;
        disableButtons(count == 0);
        applyQuickAvailability(count);
        if (table) {
            table.button('fogDeselectAll:name').enable(count > 0);
        }
        selectionCount.text((listText.attr('data-selected') || '').replace('%d', count));
    }

    function projectSelection() {
        projectingSelection = true;
        // The set also contains IDs for rows that the server hasn't sent.
        table.rows(function(index, data) {
            return !selectedIds.has(String(data.id));
        }, {selected: true}).deselect();
        table.rows(function(index, data) {
            return selectedIds.has(String(data.id));
        }, {selected: false}).select();
        projectingSelection = false;
        onSelect();
        fogSyncActionBox(table);
    }

    function clearSelection() {
        selectedIds.clear();
        projectSelection();
    }

    function clearPreview() {
        if (lookupRequest) {
            lookupRequest.abort();
            lookupRequest = null;
        }
        resolveIdentifiers.prop('disabled', false);
        preview.addClass('d-none').find('tbody').empty();
        selectionError.addClass('d-none').empty();
        applyMatches.prop('disabled', true);
    }

    function loadGroupSelect(){
        var hostGroupUpdateBtn = $('#confirmGroupAdd');
        groupModalSelect.select2({
            // The dropdown must live INSIDE the modal. select2 appends it to
            // <body> by default at z-index 1051, and a Bootstrap 5 modal is
            // 1055 -- so the list rendered, populated and correct, entirely
            // behind the modal: elementFromPoint() over its first row
            // returned the modal's own help paragraph. Nothing errors, and
            // from the outside it is indistinguishable from a search that
            // matched nothing.
            //
            // Raising the z-index is not the fix. The bootstrap-5 theme does
            // carry .select2-dropdown{z-index:1056}, but this control is
            // built without `theme`, so its container is
            // select2-container--default and that rule never applies -- and
            // a modal is a stacking context anyway, so a dropdown outside it
            // is competing at the page level rather than inside the dialog.
            //
            // Same reasoning, and the same one-liner, as the .fog-select2
            // loop in fog.common.js, which every other select in a modal
            // already goes through.
            dropdownParent: groupModal,
            tags: true,
            // COMMA ONLY. A space used to commit the term as a tag too,
            // which made every group whose name contains one impossible to
            // reach: typing "Something DarksideMilk" turned into the tag
            // "Something" at the first space, the search never ran on the
            // full name, and Add then CREATED a group called "Something"
            // because an unmatched term is sent in groups_new. Two of the
            // three groups on the reporter's own server were named that way.
            // Comma and semicolon separate, so pasting a list of names
            // works either way round. Same trade-off as the space in
            // miniature -- a group actually named "Lab;Annex" cannot be
            // TYPED whole -- but it is recoverable where the space was not:
            // the search runs on every keystroke before the separator, so
            // the real group is already in the list to be picked, and Tab
            // or Enter below commits the whole term without one.
            tokenSeparators: [',', ';'],
            ajax: {
                url: function(params) {
                    // `*` is the route's wildcard.
                    //
                    // The filter goes in ?filter=, because the path form
                    // (names/name=) is a deprecated alias (#3709). The filter
                    // is itself a query string, so the value is encoded for
                    // it and then once more for the URL.
                    return '../group/names?filter='
                        + encodeURIComponent(
                            'name='
                            + encodeURIComponent('*' + params.term + '*')
                        );
                },
                dataType: 'json',
                processResults: function(data, params) {
                    // /names now answers with the rows under `data`, the
                    // same envelope every list route uses. Tolerate both
                    // shapes so this page keeps working against a server
                    // that has not been updated yet.
                    var rows = (data && data.data) ? data.data : data;
                    return {
                        results: $.map(rows, function(item) {
                            return {
                                id: item.id || item.name,
                                name: item.name,
                                text: item.name
                            };
                        }),
                        totals: rows.length
                    };
                }
            },
            width: '100%',
            placeholder: 'Select or create group',
            createTag: function (params) {
                var term = $.trim(params.term);
                if (term === '') {
                    return;
                }
                return {
                    id: term,
                    text: term,
                    newOption: true
                }
            },
            templateResult: function (data) {
                if (!data.text.length) {
                    return;
                }
                var $result = $("<span></span>");

                $result.text(data.text);
                if (data.newOption) {
                    $result.append(" <em><b>(new)</b></em>");
                }
                return $result;
            }
        });

        // TAB COMMITS THE HIGHLIGHTED OPTION, the way Enter already does.
        //
        // Without this Tab throws the term away: select2 binds its own
        // keydown on the search field, closes the dropdown on Tab and clears
        // what you typed, so a name typed and tabbed simply vanished.
        // Measured before the change -- type "Lab Room Two", press Tab, and
        // the select holds no option and the field is empty.
        //
        // CAPTURE phase, because select2's handler is bound first and a
        // bubbling one would only run after it had already closed. And the
        // key is re-dispatched as Enter rather than the option being
        // selected directly: select2 hangs no data on the results <li>
        // ($(li).data('data') is undefined here), so its own Enter path is
        // the available API and reuses the code Enter is already tested on.
        //
        // Shift+Tab is left alone so it still moves focus backwards out of
        // the control, and with nothing highlighted Tab keeps its normal
        // meaning. The listener needs no teardown: it is on the container
        // select2 builds, which select2('destroy') removes when the modal
        // closes.
        groupModalSelect.next('.select2-container').each(function() {
            this.addEventListener('keydown', function(e) {
                if (e.key !== 'Tab' || e.shiftKey) {
                    return;
                }
                if (!groupModal.find('.select2-results__option--highlighted').length) {
                    return;
                }
                e.preventDefault();
                e.stopPropagation();
                $(e.target).trigger(
                    $.Event('keydown', {which: 13, keyCode: 13, key: 'Enter'})
                );
            }, true);
        });

        // One submit for both directions. The only thing that differs on the
        // wire is `action`, so add and remove cannot drift apart about what
        // "the selection" is or which ids are sent -- which is the same
        // reason massEditSelection() exists server-side.
        //
        // A term select2 could not match an existing group by is sent as a
        // NAME, in groups_new. The server resolves those against the groups
        // that exist before it creates anything (groupName is UNIQUE), so
        // typing the name of a group instead of picking it from the list
        // does the same thing either way, and remove is told which of the
        // names it could not find rather than silently doing nothing.
        function submitMembership(remove) {
            // :selected, not every option. select2's createTag puts the
            // term you are still typing into the select as an UNSELECTED
            // <option> so it can be offered as "(new)". Reading every option
            // submitted that half-typed text as well, so picking
            // "Something DarksideMilk" out of the list after typing
            // "Something Dark" joined the right group AND created a junk one
            // named for the fragment.
            var items = groupModalSelect.find('option:selected').map(function() {return $(this).val()}).get(),
                hosts = $.getSelectedIds(table),
                groups = [],
                groups_new = [];
            $.map(items, function(item) {
                item = $.trim(item);
                if (item === '') {
                    return;
                }
                if ($.isNumeric(item)) {
                    groups.push(item);
                } else {
                    groups_new.push(item);
                }
            });
            var action = '../management/index.php?node='
                + Common.node
                + '&sub=saveGroup',
                method = 'post',
                opts = {
                    hosts: hosts,
                    groups: groups,
                    groups_new: groups_new,
                    action: remove ? 'remove' : 'add'
                };
            $.apiCall(method,action,opts,function(err) {
                if (err) {
                    return;
                }
                groupModalSelect.val(null);
                $.hideModal(groupModal);
                // The Groups column is on this grid now, so the chips are
                // stale the moment this returns. Redrawn holding the current
                // page and selection, because the point of editing labels in
                // bulk is to keep going.
                table.ajax.reload(null, false);
            });
        }

        // NAMESPACED, AND UNBOUND FIRST. loadGroupSelect() runs on every
        // show.bs.modal -- select2 is destroyed on close and has to be built
        // again -- so a plain .on() here stacked a second handler on the
        // second open and a third on the third. That was already true of the
        // Add button before Remove existed: open the modal twice, click Add
        // once, and the POST went twice. Harmless for an idempotent add;
        // not harmless for a remove, and not harmless at all now that the
        // handler creates groups.
        hostGroupUpdateBtn
            .off('click.fogGroupMembership')
            .on('click.fogGroupMembership', function(e) {
                e.preventDefault();
                submitMembership(false);
            });

        $('#confirmGroupRemove')
            .off('click.fogGroupMembership')
            .on('click.fogGroupMembership', function(e) {
                e.preventDefault();
                submitMembership(true);
            });
    }

    // Build the column list from the header row instead of hardcoding it.
    //
    // The Ping Status header is conditional on FOG_HOST_LOOKUP server-side
    // (HostManagement::index()), so a fixed list here had one more column
    // than the table had <th> whenever that setting was off. DataTables
    // compares the two and raises "Incorrect column count", which kills the
    // whole grid rather than one cell -- and nothing on the page says why.
    // Each <th> carries its data key in data-col, so the two now cannot
    // drift, and any column added or gated server-side needs no change here.
    //
    // colIndex maps a key to its position, because columnDefs addresses
    // columns by index and those indexes move whenever a column is added or
    // gated. That was the other half of the same bug.
    var columns = [],
        colIndex = {};
    $('#dataTable thead th:not([data-host-asset])').each(function() {
        var key = $(this).attr('data-col');
        if (!key) {
            // Keep the counts equal no matter what: an untagged header costs
            // one blank cell, where skipping it would resurrect the
            // column-count mismatch this whole block exists to prevent.
            if (window.console && console.warn) {
                console.warn('FOG: host list header with no data-col', this);
            }
            columns.push({data: null, defaultContent: ''});
            return;
        }
        colIndex[key] = columns.length;
        columns.push({data: key});
    });

    var columnDefs = [];
    if ('mainlink' in colIndex) {
        columnDefs.push({
            responsivePriority: -1,
            targets: colIndex.mainlink
        });
    }
    if ('primac' in colIndex) {
        columnDefs.push({
            responsivePriority: 0,
            render: function (data, type, row) {
                if (type !== 'display') {
                    return data;
                }
                return (data || '') + macVendorIcon(row.primac_vendor);
            },
            targets: colIndex.primac
        });
    }
    if ('groups' in colIndex) {
        columnDefs.push({
            // Not sortable, because the server has nothing to ORDER BY. This
            // column is a relationship through groupMembers rather than a
            // column of `hosts`, so it carries no `db` and orderColumn()
            // skips it -- a header click would re-request the page and give
            // back the same order, which reads as the grid being broken.
            // Filtering is what the column is for and that does reach the
            // query; see the sqlfilter contract on
            // FOGManagerController::relationFilter().
            orderable: false,
            // Kept through the responsive collapse. A label you cannot see
            // on a narrow window is not doing its job.
            responsivePriority: 1,
            render: function (data, type, row) {
                // Display only. Sort, search and the CSV export get the
                // server's plain comma-joined names back untouched -- markup
                // baked into the value is the GH-1446 failure, where
                // registerExportTable() escapes each cell and the chips land
                // in the CSV as literal '<a class="badge...'.
                if (type !== 'display') {
                    return data;
                }
                var list = row.groups_list || [];
                if (!list.length) {
                    return '';
                }
                // Built here rather than server-side so the names are escaped
                // by the same helper every other JS-rendered cell uses. A
                // group name is user-supplied text and this cell is markup.
                //
                // text-bg-secondary, not bg-secondary: it pins the text
                // color AND the background, both !important, so the chip
                // reads the same in either theme. bg-secondary pins only
                // the background, which left the text to fog-default-ui's
                // own .badge rule -- and that re-themes badges per mode
                // (--fog-badge-bg / --fog-text-strong, and a white-on-
                // primary variant), so dark mode came out near-invisible
                // while light mode looked fine.
                return $.map(list, function(group) {
                    return '<a class="badge text-bg-secondary ' +
                        'text-decoration-none me-1" ' +
                        'href="../management/index.php?node=group&amp;' +
                        'sub=edit&amp;id=' +
                        encodeURIComponent(group.id) + '">' +
                        $.escapeHtml(String(group.name || '')) +
                        '</a>';
                }).join('');
            },
            targets: colIndex.groups
        });
    }

    if ('deployed' in colIndex) {
        columnDefs.push({
            render: function (data, type, row) {
                // GH-1245: "never deployed" is NULL from schema step 344 on,
                // and was the zero date before it. Both spellings reach here
                // on an upgraded server until the rows are rewritten, so both
                // have to blank the cell.
                if (!data || String(data).indexOf('0000-00-00') === 0) {
                    return '';
                }
                return data;
            },
            targets: colIndex.deployed
        });
    }

    if ('arch' in colIndex) {
        columnDefs.push({
            render: function (data, type, row) {
                if (type !== 'display') {
                    return data;
                }
                // Spelled out rather than blanked, unlike 'deployed' above.
                // A never-deployed host and a blank cell mean the same thing,
                // but a blank architecture reads as x86 to anyone scanning a
                // list -- which is the assumption schema step 369 exists to
                // stop. NULL here means the host has not PXE booted since the
                // upgrade, not that it is x86.
                if (!data) {
                    return '<span class="text-muted">Not yet seen</span>';
                }
                return '<code>' + data + '</code>';
            },
            targets: colIndex.arch
        });
    }

    if ('sitescope' in colIndex) {
        columnDefs.push({
            render: function (data, type, row) {
                // Display only. The name is stored text, so it is escaped.
                if (type !== 'display') {
                    return data;
                }
                return $.escapeHtml(String(data || ''));
            },
            targets: colIndex.sitescope
        });
    }

    if ('sbstate' in colIndex) {
        columnDefs.push({
            render: function (data, type, row) {
                // Display only -- sort, search and the CSV export all get the
                // server's plain text back untouched. A badge baked into the
                // value is the GH-1446 failure: registerExportTable() escapes
                // each cell, so the markup lands in the CSV as literal text.
                if (type !== 'display') {
                    return data;
                }
                // Color carries the same meaning the enrollment task acts on,
                // so the grid and the refusal cannot tell different stories:
                // green is ready to enroll unattended, blue is enrollable with
                // someone at the machine, red cannot run the task at all, and
                // gray is "we have never heard from this host" -- which is
                // deliberately not the same gray-as-harmless as the others,
                // because unknown is allowed through with a warning.
                var raw = String(row.sbstatecode || '');
                var tone = 'secondary';
                if (raw === 'setup') {
                    tone = 'success';
                } else if (raw === 'disabled') {
                    tone = 'info';
                } else if (raw === 'enforcing') {
                    tone = 'danger';
                } else if (raw === 'nonefi' || raw === 'noefivars') {
                    tone = 'warning';
                }
                if (!raw) {
                    return '<span class="text-muted">' + (data || '') +
                        '</span>';
                }
                // text-bg-, not bg-: see the group chips above. Bootstrap
                // picks the readable foreground per tone -- white on danger,
                // black on warning -- where bg- alone leaves it to
                // fog-default-ui's own .badge rule and the answer changes
                // with the theme.
                return '<span class="badge text-bg-' + tone + '">' +
                    (data || '') + '</span>';
            },
            targets: colIndex.sbstate
        });
    }
    if ('sbenrolled' in colIndex) {
        columnDefs.push({
            render: function (data, type, row) {
                if (type !== 'display') {
                    return data;
                }
                // Blank, not "Never": an empty enrollment cell next to a
                // populated Secure Boot cell already reads as "not enrolled",
                // and the word would crowd a column most fleets never look at.
                if (!data) {
                    return '';
                }
                // A staged MOK request is NOT an enrollment and must not read
                // as one -- the machine will not boot with Secure Boot on
                // until someone confirms it at the MokManager screen. The
                // date alone would say the opposite.
                if (String(row.sbenrollvia || '') === 'mok-pending') {
                    return data +
                        ' <span class="badge text-bg-warning">pending</span>';
                }
                // The comparison the fingerprint column exists for, shown
                // where somebody scanning a fleet will see it. 'stale' means
                // this host trusts a certificate this server no longer
                // serves: it boots fine today and stops booting under Secure
                // Boot the day the old kernels are retired, with nothing on
                // screen to connect the two events.
                //
                // Only 'stale' is badged. A green "current" on every
                // correctly-enrolled host is a badge on the majority, which
                // is decoration -- the exception is what needs finding.
                if (String(row.sbenrollfresh || '') === 'stale') {
                    return data +
                        ' <span class="badge text-bg-danger">old cert</span>';
                }
                return data;
            },
            targets: colIndex.sbenrolled
        });
    }

    // ---------------------------------------------------------------
    // QUICK TASKS
    //
    // One click, one task. The Queue Task button in the toolbar stays and is
    // still the way to reach anything that needs options -- a snapin choice,
    // an account to reset, a debug session. These three need none, so making
    // somebody open a modal, pick the type and then confirm a form with
    // nothing on it is three clicks spent on a decision already made.
    //
    // They sit below the rows with the other actions on the selection (rule
    // R2: grid actions are below the rows, not in a header above them). The
    // server builds the buttons, disabled, in the actionbox beside Queue Task
    // (HostManagement::_quickTaskItems()), and only for a user who holds
    // host.task and may start that task type.
    //
    // Which ones are usable is decided by how many rows are ticked, using
    // the ttIsAccess value the SERVER put on each entry rather than a rule
    // written again here: 'host' (Capture) means exactly one row, 'group'
    // (Multi-Cast) means two or more, 'both' (Deploy) means any. The Queue
    // Task modal filters on the same value and deployMultiPost() refuses on
    // it, so all three agree by construction and a button that somehow
    // slipped through enabled still cannot create a task the server would
    // not have made anyway. Multi-Cast is the exception to "one click": it
    // opens the Queue Task form to ask which image to deploy (see
    // runQuickTask()).
    var quickTasks = $('.btn-actionbox .quicktask').map(function() {
        var el = $(this);
        return {
            type: el.attr('data-type'),
            access: el.attr('data-access'),
            name: el.attr('data-name'),
            el: el
        };
    }).get();

    function quickTaskUsable(access, count) {
        if (count < 1) {
            return false;
        }
        if (access === 'group') {
            return count > 1;
        }
        if (access === 'host') {
            return count === 1;
        }
        return true;
    }

    // Gray the ones this many rows cannot run, rather than hiding them. The
    // Queue Task modal hides its rows because it is a list of everything the
    // server offers and an unusable entry there is noise; here there are
    // three fixed buttons in a fixed order, and a button that disappears and
    // comes back as you tick rows is harder to aim at than one that grays.
    function applyQuickAvailability(count) {
        $.each(quickTasks, function(i, task) {
            task.el.prop('disabled', !quickTaskUsable(task.access, count));
        });
    }

    // Guards the window between the click and the server's answer. The
    // button stays enabled underneath -- disabling it would fight
    // applyQuickAvailability() on the deselect that follows -- so without
    // this an impatient double-click is two identical taskings.
    var quickTaskRunning = false;

    function runQuickTask(task, dt) {
        var hosts = $.getSelectedIds(dt);
        if (quickTaskRunning || !quickTaskUsable(task.access, hosts.length)) {
            return;
        }
        // Multi-Cast (ttIsAccess 'group') opens the Queue Task modal at its
        // form instead of posting. One session carries one image for every
        // selected host, and only the admin can say which, so the form asks
        // for it. It is the one quick task that needs a choice.
        if (task.access === 'group') {
            queueTaskModal.modal('show');
            loadQueueTask(task.type, task.name, task.access);
            return;
        }
        quickTaskRunning = true;
        // Straight to the create. deployMulti (the options form) is skipped
        // deliberately for Deploy and Capture: there is nothing on it these
        // two types need, and fetching it only to post it back unchanged is
        // the click this feature exists to remove. Everything the form's POST
        // is checked for -- site scope, pending hosts, an assigned and
        // enabled image -- is checked in deployMultiPost(), not in the form,
        // so nothing is skipped but the rendering.
        $.apiCall(
            'post',
            '../management/index.php?node=host&sub=deployMulti&type='
                + encodeURIComponent(task.type),
            {hosts: hosts},
            function(err) {
                quickTaskRunning = false;
                if (err) {
                    // Keep the selection. The refusal is nearly always
                    // something about these hosts that the person is about
                    // to go and fix, and losing the ticks means finding them
                    // again.
                    return;
                }
                clearSelection();
            }
        );
    }

    // The server escaped the label and the data attributes, and every button
    // starts disabled: nothing is ticked on first draw.
    $.each(quickTasks, function(i, task) {
        task.el.on('click', function(e) {
            e.preventDefault();
            runQuickTask(task, table);
        });
    });

    // Deep links from the Hosts Overview's Agent Versions card:
    // ?node=host&agentVersion=0.0.9 opens the grid filtered to hosts running
    // exactly that version, and ?node=host&agentUpdateState=refused to hosts
    // in exactly that update state. Each is sent as an initial column search
    // in the same "condition, separator, value" form the Column search row
    // writes, so the server applies its exact-match condition rather than
    // contains-anywhere (a plain search for 0.1.1 would also match 0.1.11).
    var searchCols = [];
    var linkedCols = [];
    $.each(['agentVersion', 'agentUpdateState'], function(i, col) {
        var value = $_GET[col];
        if (!value || !(col in colIndex)) {
            return;
        }
        searchCols[colIndex[col]] = {
            search: '=' + columnSearchSeparator + value
        };
        linkedCols.push(col);
    });

    var table = $('#dataTable').data('fogSelectedIds', selectedIds).registerTable(onSelect, {
        select: {style: 'multi+shift', info: false},
        clearSelection: clearSelection,
        searchCols: searchCols,
        // Sort on the host name. Named rather than numbered for the same
        // reason columnDefs is: the position moves when a column is added
        // or gated, and a stale index silently sorts the wrong column.
        order: [
            [('mainlink' in colIndex ? colIndex.mainlink : 0), 'asc']
        ],
        // lastping/lastcheckin need no render: both arrive already formatted
        // by the server, or empty when the host has never been seen.
        columns: columns,
        rowId: 'id',
        columnDefs: columnDefs,
        processing: true,
        serverSide: true,
        ajax: {
            url: '../management/index.php?node=host&sub=list',
            type: 'POST'
        }
    });

    table.on('select.dt deselect.dt', function(e, dt, kind, indexes) {
        if (projectingSelection || kind !== 'row') {
            return;
        }
        dt.rows(indexes).ids().each(function(id) {
            if (e.type === 'select') {
                selectedIds.add(String(id));
            } else {
                selectedIds.delete(String(id));
            }
        });
        onSelect();
    });
    table.on('draw.dt', projectSelection);
    function showSelectionControls() {
        var toolbar = $(table.table().container()).find('.fog-dt-toolbar');
        openListSelection.removeClass('d-none').appendTo(toolbar.find('.dt-buttons'));
        selectionCount.removeClass('d-none').appendTo(toolbar);
        onSelect();
    }
    if (table.settings()[0]._bInitComplete) {
        showSelectionControls();
    } else {
        table.one('init.dt', showSelectionControls);
    }
    openListSelection.on('click', function() {
        listModal.modal('show');
    });
    listModal.attr('aria-labelledby', 'hostListSelectionTitle')
        .on('shown.bs.modal', function() {
            identifiers.trigger('focus');
        })
        .on('hide.bs.modal', clearPreview)
        .on('hidden.bs.modal', function() {
            openListSelection.trigger('focus');
        });
    identifierType.on('change', clearPreview);
    identifiers.on('input', clearPreview);
    resolveIdentifiers.on('click', function() {
        clearPreview();
        resolveIdentifiers.prop('disabled', true);
        lookupRequest = $.ajax({
            type: 'POST',
            url: '../management/index.php?node=host&sub=getHostListSelection',
            data: {type: identifierType.val(), identifiers: identifiers.val()},
            dataType: 'json'
        }).done(function(data) {
            var texts = {
                found: listText.attr('data-found'),
                notFound: listText.attr('data-not-found'),
                ambiguous: listText.attr('data-ambiguous'),
                duplicate: listText.attr('data-duplicate')
            };
            if (!data || !Array.isArray(data.results)) {
                selectionError.removeClass('d-none').text(listText.attr('data-failed'));
                return;
            }
            data.results.forEach(function(result) {
                var name = $('<td>');
                if (result.status === 'found') {
                    name.append($('<label>').append(
                        $('<input>', {
                            type: 'checkbox',
                            class: 'form-check-input me-2',
                            value: result.id,
                            checked: true
                        }),
                        document.createTextNode(result.name)
                    ));
                }
                preview.find('tbody').append($('<tr>').append(
                    $('<td>').text(result.value), name, $('<td>').text(texts[result.status])
                ));
            });
            preview.removeClass('d-none');
            applyMatches.prop('disabled', !preview.find(':checked').length);
        }).fail(function(xhr, status) {
            if (status !== 'abort') {
                selectionError.removeClass('d-none').text(
                    (xhr.responseJSON || {}).error || listText.attr('data-failed')
                );
            }
        }).always(function() {
            lookupRequest = null;
            resolveIdentifiers.prop('disabled', false);
        });
    });
    preview.on('change', ':checkbox', function() {
        applyMatches.prop('disabled', !preview.find(':checked').length);
    });
    applyMatches.on('click', function() {
        preview.find(':checked').each(function() {
            selectedIds.add(this.value);
        });
        projectSelection();
        $.hideModal(listModal);
    });

    if (Common.search && Common.search.length > 0) {
        table.search(Common.search).draw();
    }

    // A filter you cannot see reads as missing hosts. So the linked filter
    // shows its column and opens the Column search row, where the condition
    // and value appear and can be cleared. Done after init, because the saved
    // layout (which may hide the column) loads asynchronously and would
    // otherwise be applied over this.
    if (linkedCols.length) {
        var showLinkedFilter = function() {
            // Found by data source, not colIndex: a saved layout can have
            // dragged the column, and colIndex is the header's own order.
            table.columns().every(function() {
                if (linkedCols.indexOf(this.dataSrc()) !== -1) {
                    this.visible(true);
                }
            });
            $(table.table().container()).addClass('fog-colsearch-on');
        };
        if (table.settings()[0]._bInitComplete) {
            showLinkedFilter();
        } else {
            table.one('init', showLinkedFilter);
        }
    }

    $.registerPeerOriginConfirmation(table);
    createnewModal.registerModal(Common.createModalShow, Common.createModalHide);
    createnewBtn.on('click', function(e) {
        e.preventDefault();
        createnewModal.modal('show');
    });
    createnewSendBtn.on('click', function(e) {
        e.preventDefault();
        // One request per click, as $.registerListPage (#2723).
        if (createnewSendBtn.prop('disabled')) {
            return;
        }
        createnewSendBtn.prop('disabled', true);
        createForm.processForm(function(err) {
            createnewSendBtn.prop('disabled', false);
            if (err) {
                return;
            }
            table.draw(false);
            $.hideModal(createnewModal);
        });
    });
    $('#mac').inputmask({mask: Common.masks.mac});
    $.initProductKeyField('#key');
    // ---------------------------------------------------------------
    // ACTIVE DIRECTORY TAB
    var ADJoinDomain = $('#adEnabled');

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

    // Delete hosts.
    deleteSelected.on('click', function() {
        disableButtons(true);
        $.deleteSelected(table, function(err) {
            // if we couldn't delete the items, enable the buttons for the rows
            // that are still selected. A search can have taken them away
            // meanwhile.
            if (err) {
                onSelect();
                fogSyncActionBox(table);
            } else {
                clearSelection();
            }
        }, {ids: $.getSelectedIds(table)});
    });

    // Edit the selected hosts' group membership, both directions.
    groupModal.registerModal(
        // On show
        null,
        // On close
        function(e) {
            // Clear the group selector and data
            groupModalSelect.select2('destroy');
        }
    );

    groupModal.on('show.bs.modal', function(e) {
        Pace.track(function(){
            loadGroupSelect();
        });
    });

    addToGroup.on('click', function() {
        groupModal.modal('show');
    });

    // Set hardware model (#3205): one model on every ticked host, as a
    // manual choice. The server checks host.edit and every host's site
    // scope, and one refused id refuses the whole request.
    setModel.on('click', function() {
        $('#setHardwareModelChoice').val('');
        setModelModal.find('.hwm-host-count').text(
            ' (' + $.getSelectedIds(table).length + ')'
        );
        setModelModal.modal('show');
    });
    $('#setHardwareModelSend').on('click', function(e) {
        e.preventDefault();
        var choice = $('#setHardwareModelChoice').val(),
            send = $(this);
        if (!choice) {
            // The first option is the placeholder, which names what is missing.
            $.notify('Error', $('#setHardwareModelChoice option:first').text(), 'error');
            return;
        }
        send.prop('disabled', true);
        $.apiCall('post', '../management/index.php?node=host&sub=setHardwareModel', {
            hosts: $.getSelectedIds(table),
            hardwaremodel: choice
        }, function(err) {
            send.prop('disabled', false);
            if (err) {
                return;
            }
            $.hideModal(setModelModal);
            table.ajax.reload(null, false);
        });
    });

    // ---------------------------------------------------------------
    // QUEUE TASK
    //
    // Two panes in one modal: the Basic/Advanced accordion, then the chosen
    // task's options form fetched from the server. The Create button belongs
    // to the second pane only, so it stays hidden until there is a form for
    // it to submit.
    var queuePicker = $('#queue-task-picker'),
        queueHolder = $('#queue-task-form-holder'),
        queueSend = $('#queueTaskSend'),
        queueName = $('.queue-task-name');

    // Which task types a selection of this size can actually run.
    //
    // The two exceptions are the whole reason the count matters. Multi-Cast
    // ships as ttIsAccess='group' because one session serves many hosts, so
    // it means nothing for a single host; Capture ships as ttIsAccess='host'
    // because an image comes off exactly one machine. Everything else is
    // 'both'. The server refuses the same two cases in
    // assertSelectionTaskable(), so this is the courtesy, not the guard.
    function applyTaskAvailability(count) {
        // Every item that declares an access, not just the task types. The
        // power items carry data-access="both" and so are never hidden, but
        // reading the attribute rather than the class means one rule applies
        // to the whole accordion instead of a list of exceptions.
        $('[data-access]', queuePicker).each(function() {
            var access = $(this).attr('data-access'),
                usable = true;
            if (access === 'group' && count < 2) {
                usable = false;
            }
            if (access === 'host' && count > 1) {
                usable = false;
            }
            // The description cell beside it goes too, or the table shows a
            // row of prose with nothing to click.
            $(this).closest('tr').toggleClass('d-none', !usable);
        });
    }

    function showQueuePicker() {
        queueHolder.empty().addClass('d-none');
        queuePicker.removeClass('d-none');
        queueSend.addClass('d-none').off('click');
        $.resetTaskRetry(queueSend);
        queueName.text('');
    }

    queueTask.on('click', function() {
        queueCount = $.getSelectedIds(table).length;
        if (queueCount < 1) {
            return;
        }
        applyTaskAvailability(queueCount);
        showQueuePicker();
        queueTaskModal.modal('show');
    });

    queueTaskModal.on('hidden.bs.modal', function() {
        showQueuePicker();
    });

    // Shut down, restart and wake take no options, so there is no second
    // pane to fetch -- the click IS the action. Read the selection HERE for
    // the same reason the Create button below does: the grid is live behind
    // the modal, so what was ticked when it opened is not necessarily what is
    // ticked now, and the ids are what the server acts on.
    $('.powertaskitem').on('click', function(e) {
        e.preventDefault();
        var action = $(this).attr('data-power'),
            hosts = $.getSelectedIds(table),
            $item = $(this);

        if (hosts.length < 1) {
            return;
        }
        $item.addClass('disabled');
        $.apiCall(
            'post',
            '../management/index.php?node=host&sub=taskPowerMulti',
            {action: action, hosts: hosts},
            function(err) {
                $item.removeClass('disabled');
                if (err) {
                    return;
                }
                $.hideModal(queueTaskModal);
                clearSelection();
            }
        );
    });

    // Fetches a task type's options form into the Queue Task modal. Shared by
    // the picker's rows and the grid's quick Multi-Cast button, so there is
    // one loader. For Multi-Cast the selected ids go on the request so the
    // server can preselect the image the hosts share.
    //
    // The form is a GET, so the ids ride in the request line, and Apache
    // refuses a line over 8190 bytes with a 414 (a few hundred ids). Above
    // this many hosts none are sent: nothing is preselected and the admin
    // picks the image. The unicast form uses a bounded sample to offer the
    // archive choices. The submit validates the whole selection again.
    var PRESELECT_ID_CAP = 200;

    function loadQueueTask(type, taskName, access) {
        var hosts = $.getSelectedIds(table),
            previewIds = access === 'group' && hosts.length > PRESELECT_ID_CAP
                ? [] : hosts.slice(0, PRESELECT_ID_CAP);

        if (hosts.length < 1) {
            return;
        }
        queueCount = hosts.length;

        queuePicker.addClass('d-none');
        queueHolder.removeClass('d-none').html('Loading, please wait...');
        queueName.text(' - ' + taskName);
        $('#queueTaskModal .modal-dialog').setLoading(true);

        Pace.track(function() {
            $.ajax({
                type: 'get',
                url: '../management/index.php?node=host&sub=deployMulti'
                    + '&type=' + encodeURIComponent(type)
                    + '&count=' + encodeURIComponent(hosts.length),
                data: previewIds.length ? {hosts: previewIds} : {},
                dataType: 'json',
                success: function(data) {
                    $('#queueTaskModal .modal-dialog').setLoading(false);
                    queueHolder.html($.parseHTML(data.msg));

                    var form = $('#host-deploy-multi-form'),
                        // The hosts that the conflict dialog reviewed.
                        kept = null;
                    $('<input type="hidden" name="reportTaskConflicts" value="1">').appendTo(form);
                    Common.iCheck('#queue-task-form-holder input');

                    queueSend.removeClass('d-none').off('click').on(
                        'click',
                        function(e) {
                            e.stopImmediatePropagation();
                            // A multicast of hosts in several storage groups
                            // answers 409 and creates nothing (#2313). The
                            // admin confirms one session for each group, and
                            // the same form is posted again with
                            // splitByStorageGroup set. A confirmation covers
                            // one deploy only.
                            // The speed split answer (#2391) is cleared with
                            // it, for the same reason.
                            var clearSplit = function() {
                                $('input[name="splitByStorageGroup"]', form).remove();
                                $.clearSpeedSplitAnswer(form);
                            };
                            // It stays for the two questions above, and
                            // covers one click too.
                            var clearChoice = function() {
                                $('input[name="conflicts"]', form).remove();
                            };
                            var send = function() {
                                // Read the selection again HERE. The grid is
                                // still live behind the modal, so what was
                                // ticked when the form was fetched is not
                                // necessarily what is ticked now, and the
                                // ids are what the server tasks. The conflict
                                // dialog's own choice wins.
                                var current = kept || $.getSelectedIds(table);
                                $('input.queued-host', form).remove();
                                $.each(current, function(i, id) {
                                    $('<input>').attr({
                                        type: 'hidden',
                                        name: 'hosts[]',
                                        'class': 'queued-host'
                                    }).val(id).appendTo(form);
                                });
                                form.processForm(function(err) {
                                    if (err) {
                                        if ($.taskConflictActions(err, form, queueSend, {
                                            selectHosts: function(ids) {
                                                kept = ids;
                                            },
                                            // Only for hosts whose task the
                                            // user may not see.
                                            resubmit: function(choice) {
                                                clearChoice();
                                                $('<input type="hidden" name="conflicts">').val(choice).appendTo(form);
                                                send();
                                            }
                                        })) {
                                            return;
                                        }
                                        if ($.groupTaskSplit(err, function() {
                                            clearSplit();
                                            $('<input>').attr({
                                                type: 'hidden',
                                                name: 'splitByStorageGroup'
                                            }).val('1').appendTo(form);
                                            send();
                                        }, clearSplit)) {
                                            return;
                                        }
                                        // Much slower hosts get the offer
                                        // of their own session (#2391). It
                                        // comes after the storage group
                                        // confirmation, which stays in the
                                        // form for the re-post.
                                        if ($.groupTaskSpeedSplit(err, function(choice, ids) {
                                            $.setSpeedSplitAnswer(form, choice, ids);
                                            send();
                                        }, clearSplit)) {
                                            return;
                                        }
                                        clearSplit();
                                        return;
                                    }
                                    $.hideModal(queueTaskModal);
                                    clearSelection();
                                });
                            };
                            clearChoice();
                            clearSplit();
                            send();
                        }
                    );
                },
                error: function(jqXHR, textStatus) {
                    if (textStatus == 'abort') {
                        return;
                    }
                    $('#queueTaskModal .modal-dialog').setLoading(false);
                    // Same treatment as the mass edit fetch below, for the
                    // same reason -- Bootstrap 5 drops a hide() that lands
                    // inside the show transition, so a refusal that comes
                    // back faster than the fade left this modal sitting on
                    // "Loading, please wait..." with nothing in it to say
                    // why. This one is opened from the button beside Mass
                    // edit, over the same selection, and would have been the
                    // next report.
                    queueHolder.removeClass('d-none').html(
                        '<div class="alert alert-danger mb-0">'
                        + $.escapeHtml(
                            String(
                                (jqXHR.responseJSON
                                    && $.apiErrorText(jqXHR.responseJSON))
                                || jqXHR.statusText
                                || 'Request failed'
                            )
                        )
                        + '</div>'
                    );
                    $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
                }
            });
        });
    }

    $('.queuetaskitem').on('click', function(e) {
        e.preventDefault();
        loadQueueTask(
            $(this).attr('data-type'),
            $(this).text(),
            $(this).attr('data-access')
        );
    });

    // Mass edit. The modal and its handlers are shared with the group page;
    // see $.registerMassEdit() in fog.common.js.
    $.registerMassEdit({
        button: massEdit,
        selection: function() {
            var hosts = $.getSelectedIds(table);
            return hosts.length ? {hosts: hosts} : null;
        },
        onSaved: function() {
            table.ajax.reload(null, false);
        }
    });
})(jQuery);
