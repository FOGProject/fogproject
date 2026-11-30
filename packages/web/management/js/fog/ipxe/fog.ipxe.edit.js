(function($) {
    // ----------------------------------------------------
    // GENERAL TAB
    $.registerGeneralTab({
        nameInputSel: '#ipxe',
        formSel: '#ipxe-general-form',
        trimName: true
    });

    // Clone (#2254). The server saves a copy of the stored item, not of the
    // form, so unsaved edits are not copied. A success answers with the new
    // item, and the page goes to its edit page.
    $('#general-clone').on('click', function(e) {
        var btn = $(this);
        e.preventDefault();
        btn.prop('disabled', true);
        $.apiCall(
            'POST',
            '../management/index.php?node=' + Common.node
                + '&sub=clonemenu&id=' + Common.id,
            {},
            function(err, data) {
                if (err || !data || !data.object || !data.object.id) {
                    btn.prop('disabled', false);
                    return;
                }
                window.location.href = '../management/index.php?node='
                    + Common.node + '&sub=edit&id='
                    + encodeURIComponent(data.object.id);
            }
        );
    });
})(jQuery);
