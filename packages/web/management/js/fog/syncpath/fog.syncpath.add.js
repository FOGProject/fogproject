/**
 * Create a Storage Sync item (#2336). After the create, the edit page of
 * the new item opens, so the admin can pick its storage groups: no group
 * takes part at first.
 */
(function($) {
    var createForm = $('#syncpath-create-form'),
        createFormBtn = $('#send');

    createFormBtn.on('click', function() {
        createFormBtn.prop('disabled', true);
        createForm.processForm(function(err, data) {
            createFormBtn.prop('disabled', false);
            if (err || !data || !data.id) {
                return;
            }
            $.carryToasts();
            window.location = '../management/index.php?node='
                + Common.node
                + '&sub=edit&id='
                + parseInt(data.id, 10);
        });
    });
})(jQuery);
