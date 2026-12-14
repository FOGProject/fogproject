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

    var generalForm = $('#storagenode-general-form'),
        keyInput = $('#apikey'),
        passInput = $('#pass'),
        removeKeyBtn = $('#clear-node-key'),
        // True while the post that removes the node key is in flight.
        clearingKey = false;

    $.registerGeneralTab({
        nameInputSel: '#storagenode',
        formSel: '#storagenode-general-form',
        onSuccess: function() {
            // A typed key is now stored: offer Remove. A removal hides it
            // and restores the placeholder for an empty key.
            if (clearingKey) {
                removeKeyBtn.hide();
                keyInput.attr('placeholder', removeKeyBtn.data('placeholder'));
            } else if ($.trim(keyInput.val()) !== '') {
                removeKeyBtn.show();
                keyInput.attr('placeholder', removeKeyBtn.data('storedPlaceholder'));
            }
            clearingKey = false;
            keyInput.val('');
            // The password is stored now (it was required only while none
            // was): empty the field and say it is unchanged.
            if ($.trim(passInput.val()) !== '') {
                passInput.attr('placeholder', passInput.data('storedPlaceholder'))
                    .prop('required', false);
            }
            passInput.val('');
        }
    });

    // A real click on Update is not a removal, even after a failed one.
    $('#general-send').on('click', function(e) {
        if (!e.isTrigger) {
            clearingKey = false;
        }
    });

    // Remove node key saves the form with clearapikey set. The flag is
    // appended for the one post: processForm() reads the form at once. It is
    // a command, not a column of the node, so it opts out of the edit
    // conflict declaration (#2748). Mirrors fog.ipxe.edit.js.
    removeKeyBtn.on('click', function() {
        var flag = $('<input type="hidden" name="clearapikey" value="1" data-fog-no-field=""/>');
        clearingKey = true;
        generalForm.append(flag);
        $('#general-send').trigger('click');
        flag.remove();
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
