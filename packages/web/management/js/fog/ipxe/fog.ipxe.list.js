(function($) {
    var deleteSelected = $('#deleteSelected'),
        createnewBtn = $('#createnew'),
        createnewModal = $('#createnewModal'),
        createForm = $('#create-form'),
        createnewSendBtn = $('#send');

    function disableButtons(disable) {
        deleteSelected.prop('disabled', disable);
    }
    function onSelect(selected) {
        var disabled = selected.count() == 0;
        disableButtons(disabled);
    }
    disableButtons(true);
    var table = $('#dataTable').registerTable(onSelect, {
        order: [
            [0, 'asc']
        ],
        columns: [
            {data: 'mainlink'},
            {data: 'description'},
            {data: 'default'},
            {data: 'regMenuText'},
            {data: 'hotkey'},
            {data: 'keysequence'},
            // The networks the entry is limited to, or All (#2313). Scope
            // names are user data, so the cell is text.
            {data: 'networks', orderable: false, render: $.fn.dataTable.render.text()}
        ],
        rowId: 'id',
        columnDefs: [
            {
                responsivePriority: -1,
                targets: 0
            },
            {
                render: function(data, type, row) {
                    if (data > 0) {
                        var label = 'success',
                            check = 'check-circle';
                    } else {
                        var label = 'danger',
                            check = 'times-circle';
                    }
                    return '<span class="badge text-bg-'
                        + label
                        + '"><i class="fas fa-'
                        + check
                        + '"></i></span>';
                },
                targets: 2
            },
            {
                render: function(data, type, row) {
                    if (data > 0) {
                        var label = 'success',
                            check = 'check-circle';
                    } else {
                        var label = 'danger',
                            check = 'times-circle';
                    }
                    return '<span class="badge text-bg-'
                        + label
                        + '"><i class="fas fa-'
                        + check
                        + '"></i></span>';
                },
                targets: 4
            }
        ],
        processing: true,
        serverSide: true,
        ajax: {
            url: '../management/index.php?node='
                + Common.node
                + '&sub=getMenuList',
            type: 'post'
        },
    });
    if (Common.search && Common.search.length > 0) {
        table.search(Common.search).draw();
    }

    createnewModal.registerModal(Common.createModalShow, Common.createModalHide);
    // The script editor in the create modal (#2260). The modal show resets
    // the form, and an editor made while the modal is hidden has no size, so
    // the editor takes the textarea's value again on every show.
    var scriptEditor = createForm.find('[name="params"]').ipxeScriptEditor();
    if (scriptEditor) {
        createnewModal.on('shown.bs.modal', scriptEditor.reset);
    }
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
    deleteSelected.on('click', function() {
        disableButtons(true);
        $.deleteSelected(table, function(err) {
            // if we couldn't delete the items, enable the buttons
            // as the rows still exist and are selected.
            if (err) {
                disableButtons(false);
            }
            createnewBtn.prop('disabled', false);
        });
    });
})(jQuery);
