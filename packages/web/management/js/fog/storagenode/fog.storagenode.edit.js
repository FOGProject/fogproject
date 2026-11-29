(function($) {
    // ----------------------------------------------------
    // GENERAL TAB
    var jscolors = $('.jscolor');
    if ($(jscolors).length !== 0) {
        $(jscolors).each((index, element) => {
            let color = $('#graphcolor').val();
            new jscolor(element, {'value': color});
        });
    }

    $.registerGeneralTab({
        nameInputSel: '#storagenode',
        formSel: '#storagenode-general-form'
    });

    // ----------------------------------------------------
    // ADDRESSES TAB (#2152)
    // One form, two actions: the hidden addressaction field says which.
    // The page reloads on success so the list shows the stored rows.
    var addressForm = $('#storagenode-addresses-form'),
        addressAdd = $('#storagenode-addresses-add'),
        addressRemove = $('#storagenode-addresses-remove'),
        addressAction = $('#addressaction');

    function sendAddresses(action) {
        addressAction.val(action);
        addressAdd.prop('disabled', true);
        addressRemove.prop('disabled', true);
        addressForm.processForm(function(err) {
            addressAdd.prop('disabled', false);
            addressRemove.prop('disabled', false);
            if (err) {
                return;
            }
            window.location.reload();
        });
    }
    addressForm.on('submit', function(e) {
        e.preventDefault();
    });
    addressAdd.on('click', function() {
        sendAddresses('add');
    });
    addressRemove.on('click', function() {
        sendAddresses('remove');
    });
})(jQuery);
