(function($) {
    // The Image Stores page (#4248). PHP renders the list, and the answer of a
    // rename has the new one.
    var list = $('#imagestores-list'),
        modal = $('#imagestore-rename-modal'),
        field = $('#imagestore-name'),
        refusal = $('#imagestore-refusal'),
        save = $('#imagestore-save'),
        // The store in the dialog: a new selection does not change it.
        id = null,
        // From the click on Save until the new list is here.
        busy = false,
        actions;

    // The table and its button are new after each rename.
    function watchList() {
        var table = list.find('table[data-fog-list]'),
            button = list.find('#imagestore-rename');
        actions = $.registerRowActions(table, [{
            button: button,
            takes: function() {
                return table.DataTable().rows({selected: true, search: 'applied'}).count() === 1;
            },
            hint: button.attr('data-many')
        }], function() {
            return busy;
        });
    }

    function showList(html) {
        var old = list.find('table[data-fog-list]');
        if (old.length && $.fn.dataTable.isDataTable(old[0])) {
            // destroy() throws while the saved layout of the table still loads.
            if (!old.DataTable().ready()) {
                old.one('init.dt', function() {
                    setTimeout(function() {
                        showList(html);
                    }, 0);
                });
                return;
            }
            old.DataTable().destroy();
        }
        list.html(html);
        fogStartLists(list);
        busy = false;
        watchList();
    }
    watchList();

    list.on('click', '#imagestore-rename', function() {
        var row = $(actions.rows().nodes()[0]);
        // attr() and not data(), which reads some names as a number.
        id = row.attr('data-id');
        field.val(row.attr('data-name')).attr('placeholder', row.attr('data-automatic'));
        refusal.text('');
        save.prop('disabled', false);
        modal.modal('show');
    });
    save.on('click', function() {
        busy = true;
        save.prop('disabled', true);
        refusal.text('');
        actions.sync();
        $.apiCall('post', '../management/index.php?node=imagestores&sub=rename', {id: id, name: field.val()}, function(err, answer) {
            // The user can leave the page before the answer.
            if (!document.body.contains(list[0])) {
                return;
            }
            if (!err && answer && typeof answer.list === 'string') {
                $.hideModal(modal);
                showList(answer.list);
                return;
            }
            busy = false;
            save.prop('disabled', false);
            refusal.text(answer && answer.error ? $.apiErrorText(answer) : save.attr('data-no-answer'));
            actions.sync();
        });
    });
})(jQuery);
