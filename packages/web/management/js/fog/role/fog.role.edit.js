$(function() {
    // ---------------------------------------------------------------
    // GENERAL TAB
    $.registerGeneralTab({
        nameInputSel: '#role',
        formSel: '#role-general-form'
    });

    // ---------------------------------------------------------------
    // PERMISSIONS TAB
    var permForm = $('#role-permission-form'),
        permFormBtn = $('#permission-send'),
        permAll = $('#role-perm-all'),
        permBoxes = $('.role-perm-box'),
        permUnsaved = $('#role-perm-unsaved'),
        // Each box and the administrator toggle, as the server has them.
        permSaved = permBoxes.add(permAll).map(function() {
            return this.defaultChecked;
        }).get(),
        // The boxes from before the administrator toggle ticked them all.
        permBefore = null;

    function permTicks(boxes) {
        return boxes.map(function() {
            return this.checked;
        }).get();
    }

    // The texts that follow the boxes: how many differ from the saved role,
    // and that a Task box needs a task type.
    function showPermState() {
        var ticks = permTicks(permBoxes.add(permAll)),
            changed = ticks.filter(function(tick, i) {
                return tick !== permSaved[i];
            }).length;
        permUnsaved
            .text(changed ? permUnsaved.attr('data-text').replace('{count}', changed) : '')
            .toggleClass('d-none', !changed);
        $('#role-perm-notask').toggleClass(
            'd-none',
            permAll.is(':checked')
                || !permBoxes.filter('[data-perm-task]:checked').length
                || roleHasTaskType()
        );
    }

    // The administrator toggle ticks the whole table, and gives the boxes
    // back when it goes off. The table's rule disables it while the toggle is
    // on (fog.conditional.fields.js).
    function applyAllPerm() {
        if (permAll.is(':checked')) {
            permBefore = permBefore || permTicks(permBoxes);
            permBoxes.prop('checked', true);
        } else if (permBefore) {
            permBoxes.prop('checked', function(i) {
                return permBefore[i];
            });
            permBefore = null;
        }
        showPermState();
    }

    permForm.on('submit', function(e) {
        e.preventDefault();
    });
    permAll.on('change', applyAllPerm);
    permBoxes.on('change', showPermState);
    // None, View only, Maintainer, All. The server wrote on each box which
    // buttons tick it; every other box loses its tick. Nothing is posted.
    permForm.on('click', '[data-perm-fill]', function() {
        var fill = $(this).attr('data-perm-fill');
        permBoxes.prop('checked', function() {
            return $(this).attr('data-perm-fills').split(' ').indexOf(fill) !== -1;
        });
        showPermState();
    });
    permFormBtn.on('click', function() {
        permFormBtn.prop('disabled', true);
        permForm.processForm(function(err) {
            permFormBtn.prop('disabled', false);
            if (err) {
                return;
            }
            var wasAll = permSaved[permBoxes.add(permAll).index(permAll)];
            permSaved = permTicks(permBoxes.add(permAll));
            showPermState();
            // Full access replaces the task types too, so draw both tabs again.
            if (wasAll !== permAll.is(':checked')) {
                $.reloadKeepingToasts();
            }
        });
    });

    // ---------------------------------------------------------------
    // TASK TYPES TAB
    // The allowed types are hidden inputs in the form, one for each type, and
    // each save posts all of them. The table only shows them: a search hides
    // rows, and must not take a grant away. "All task types" posts itself
    // alone, because the list's rule disables the inputs while it is on. It
    // does not change them: only a save does.
    var taskTypeForm = $('#role-tasktype-form'),
        taskTypeFormBtn = $('#tasktype-send'),
        taskTypeAll = $('#role-tasktype-all'),
        taskTypeList = $('#role-tasktype-list'),
        taskTypeState = $('#role-tasktype-state'),
        taskTypeGrid = $('#role-tasktype-table'),
        taskTypeAllow = $('#tasktype-allow'),
        taskTypeDeny = $('#tasktype-deny'),
        // The types on this server. A grant can name one that is gone.
        taskTypesKnown = (taskTypeList.attr('data-types') || '').split(' ').filter(Boolean),
        // A full access role has the box disabled. The box is also disabled
        // while the task types cannot be read, and then there is no Update.
        taskTypeFullAccess = taskTypeAll.is(':disabled') && taskTypeFormBtn.length > 0,
        taskTypeSending = false,
        // What the server has.
        taskTypeSaved = {
            all: taskTypeAll.prop('defaultChecked') === true,
            types: taskTypeList.find('input').map(function() {
                return this.value.replace('tasktype.', '');
            }).get()
        },
        taskTypeTable;

    function knownTaskTypes(types) {
        return types.filter(function(id) {
            return taskTypesKnown.indexOf(id) !== -1;
        });
    }

    // Full access ends with no task type, so it does not count as one.
    function roleHasTaskType() {
        return !taskTypeFullAccess
            && (taskTypeSaved.all || knownTaskTypes(taskTypeSaved.types).length > 0);
    }

    function listTaskTypes(types) {
        taskTypeList.empty().append(types.map(function(id) {
            return $('<input type="hidden" name="tasktype[]" data-fog-no-field>')
                .attr('id', 'tasktype-' + id)
                .val('tasktype.' + id);
        }));
        // The list's rule, now: the form can be posted before its next frame.
        if (window.FogConditionalFields) {
            window.FogConditionalFields.apply();
        }
    }

    // The two buttons work on a saved list. While "All task types" is on, or
    // not saved yet, there is none.
    function syncTaskTypeButtons() {
        var blocked = taskTypeSaved.all || taskTypeAll.is(':checked');
        if (!taskTypeAllow.length) {
            return;
        }
        taskTypeAllow.add(taskTypeDeny).prop(
            'disabled',
            blocked || taskTypeSending || !$.getSelectedIds(taskTypeTable).length
        );
        taskTypeAllow.closest('.btn-actionbox').find('button')
            .attr('data-hint', blocked ? taskTypeGrid.attr('data-all-hint') : null);
        fogSyncActionBox(taskTypeTable);
    }

    // The table and the sentence, from what is saved.
    function showTaskTypes() {
        var count = knownTaskTypes(taskTypeSaved.types).length;
        taskTypeTable.rows().every(function() {
            taskTypeTable.cell(this.index(), 1).data(
                taskTypeGrid.attr(
                    taskTypeSaved.types.indexOf(String(this.id())) !== -1 ? 'data-yes' : 'data-no'
                )
            );
        });
        taskTypeState.text(
            taskTypeState.attr('data-' + (taskTypeSaved.all ? 'all' : (count ? 'some' : 'none')))
                .replace('{allowed}', count)
                .replace('{total}', taskTypesKnown.length)
        );
        taskTypeTable.rows({selected: true}).deselect();
        taskTypeTable.draw(false);
    }

    function postTaskTypes(types) {
        var all = taskTypeAll.is(':checked');
        listTaskTypes(types);
        taskTypeSending = true;
        syncTaskTypeButtons();
        taskTypeFormBtn.prop('disabled', true);
        taskTypeForm.processForm(function(err) {
            taskTypeFormBtn.prop('disabled', false);
            taskTypeSending = false;
            if (!err) {
                // The server drops a type that is gone.
                taskTypeSaved = {all: all, types: all ? taskTypesKnown : knownTaskTypes(types)};
                showTaskTypes();
                showPermState();
            }
            listTaskTypes(taskTypeSaved.types);
            syncTaskTypeButtons();
        });
    }

    // Saves the form with these types. A save that takes the last one away
    // asks first.
    function saveTaskTypes(types) {
        if (taskTypeAll.is(':checked') || knownTaskTypes(types).length || !roleHasTaskType()) {
            postTaskTypes(types);
            return;
        }
        bootbox.confirm(taskTypeGrid.attr('data-confirm-none'), function(yes) {
            if (yes) {
                postTaskTypes(types);
            }
        });
    }

    taskTypeTable = taskTypeGrid.registerTable(syncTaskTypeButtons, {
        serverSide: false,
        rowId: 'id',
        order: [[2, 'asc']],
        columns: [{data: 'name'}, {data: 'allowed'}, {data: 'id', type: 'num'}],
        // No buttons, no ticks.
        select: taskTypeAllow.length ? undefined : false
    });
    taskTypeForm.on('submit', function(e) {
        e.preventDefault();
    });
    taskTypeAll.on('change', syncTaskTypeButtons);
    taskTypeFormBtn.on('click', function() {
        saveTaskTypes(taskTypeSaved.types);
    });
    taskTypeAllow.on('click', function() {
        var ids = $.getSelectedIds(taskTypeTable);
        saveTaskTypes(taskTypeSaved.types.concat(ids.filter(function(id) {
            return taskTypeSaved.types.indexOf(id) === -1;
        })));
    });
    taskTypeDeny.on('click', function() {
        var ids = $.getSelectedIds(taskTypeTable);
        saveTaskTypes(taskTypeSaved.types.filter(function(id) {
            return ids.indexOf(id) === -1;
        }));
    });
    syncTaskTypeButtons();
    applyAllPerm();

    // ---------------------------------------------------------------
    // USER ASSOCIATION TAB
    var roleUsersTable = $.registerAssociationTab({
        slug: 'role-user',
        item: 'user',
        sub: 'getUsersList'
    });

    // ---------------------------------------------------------------
    // USER GROUP ASSOCIATION TAB
    var roleUserGroupsTable = $.registerAssociationTab({
        slug: 'role-usergroup',
        item: 'usergroup',
        sub: 'getUserGroupsList'
    });

    // ---------------------------------------------------------------
    // SITE GRANTS TAB
    // The other end of the Site page's "Granted To -> Roles" tab; both
    // write siteRoleGrants. Rendered only when the user holds site.view,
    // so guard on the table existing rather than assuming the tab is here.
    var roleSitesTable = null;
    if ($('#role-site').length > 0) {
        roleSitesTable = $.registerSiteGrantTab('role-site');
    }

    if (Common.search && Common.search.length > 0) {
        roleUsersTable.search(Common.search).draw();
        roleUserGroupsTable.search(Common.search).draw();
        if (roleSitesTable) {
            roleSitesTable.search(Common.search).draw();
        }
    }
});
