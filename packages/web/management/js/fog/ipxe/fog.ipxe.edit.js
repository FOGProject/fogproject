(function($) {
    // ----------------------------------------------------
    // GENERAL TAB
    var form = $('#ipxe-general-form'),
        status = $('#menu-password-status'),
        passwordInput = $('#menupassword'),
        removeBtn = $('#clear-menu-password'),
        // True while the post that removes the password is in flight.
        clearing = false;

    // The script editor: line numbers and the label check (#2260).
    var editor = form.find('[name="params"]').ipxeScriptEditor();

    // The line that says whether a password is set, and the button that
    // removes it, follow the save without a reload.
    function showStatus(isSet) {
        status.text(status.data(isSet ? 'set' : 'none'));
        removeBtn.toggle(isSet);
    }

    $.registerGeneralTab({
        nameInputSel: '#ipxe',
        formSel: '#ipxe-general-form',
        trimName: true,
        onSuccess: function() {
            if (clearing) {
                showStatus(false);
            } else if (passwordInput.val() !== '') {
                showStatus(true);
            }
            clearing = false;
            passwordInput.val('');
            // The stored password may have changed, and it decides the
            // legacy password warning in the script panel.
            if (editor) {
                editor.recheck();
            }
        }
    });

    // A real click on Update is not a removal, even after a failed one.
    $('#general-send').on('click', function(e) {
        if (!e.isTrigger) {
            clearing = false;
        }
    });

    // Remove password saves the form with clearpassword set. The flag is
    // appended for the one post: processForm() reads the form at once. It is
    // a command, not a column of the entry, so it opts out of the edit
    // conflict declaration (#2748).
    removeBtn.on('click', function() {
        var flag = $('<input type="hidden" name="clearpassword" value="1" data-fog-no-field=""/>');
        clearing = true;
        form.append(flag);
        $('#general-send').trigger('click');
        flag.remove();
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
                $.carryToasts();
                window.location.href = '../management/index.php?node='
                    + Common.node + '&sub=edit&id='
                    + encodeURIComponent(data.object.id);
            }
        );
    });
})(jQuery);
