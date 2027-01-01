(function($) {
    var createForm = $('#create-form'),
        createnewModal = $('#createnewModal');

    // The yes/no badge of the Default and Registration columns.
    function flagBadge(data, type, row) {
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
    }

    $.registerListPage({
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
            {render: flagBadge, targets: 2},
            {render: flagBadge, targets: 4}
        ],
        // The rows come from this page's own sub, not from sub=list.
        url: '../management/index.php?node='
            + Common.node
            + '&sub=getMenuList',
        // The node is 'ipxe', and the button counted "ipxes" (#4518).
        noun: 'menu item'
    });

    // The script editor in the create modal (#2260). The modal show resets
    // the form, and an editor made while the modal is hidden has no size, so
    // the editor takes the textarea's value again on every show.
    var scriptEditor = createForm.find('[name="params"]').ipxeScriptEditor();
    if (scriptEditor) {
        createnewModal.on('shown.bs.modal', scriptEditor.reset);
    }
})(jQuery);
