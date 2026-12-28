(function($) {
    // ----------------------------------------------------
    // GENERAL TAB
    var jscolors = $('.fog-jscolor');
    if ($(jscolors).length !== 0) {
        $(jscolors).each((index, element) => {
            // The picker reads the field. An empty color stays empty (#3544).
            new jscolor(element, {'required': false});
        });
    }

    var generalForm = $('#storagenode-general-form'),
        keyInput = $('#apikey'),
        passInput = $('#pass'),
        removeKeyBtn = $('#clear-node-key'),
        regenKeyBtn = $('#regenerate-node-key'),
        confirmModal = $('#node-key-confirm-modal'),
        revealModal = $('#node-key-reveal-modal'),
        // True while the post that removes the node key is in flight.
        clearingKey = false,
        // True for the one click the confirm modal sends on.
        keyConfirmed = false;

    // A typed key, Remove and Regenerate all break a standalone peer until
    // it is updated, so each one asks first. Registered before
    // registerGeneralTab so it runs first on the same button and can stop
    // the save. The click the modal sends on carries keyConfirmed.
    $('#general-send').on('click', function(e) {
        if (keyConfirmed || $.trim(keyInput.val()) === '') {
            return;
        }
        e.stopImmediatePropagation();
        askKeyConfirm('set', function() {
            $('#general-send').trigger('click');
        });
    });

    // Shows the confirm modal for one action ('set', 'remove', 'regenerate'
    // or 'hostkey'): only the title, body and button of that action are
    // shown. onYes runs once on confirm, with keyConfirmed set for the
    // click it sends.
    function askKeyConfirm(action, onYes) {
        confirmModal.find('[data-action]').addClass('d-none')
            .filter('[data-action="' + action + '"]').removeClass('d-none');
        $('#node-key-confirm-' + action).off('click').on('click', function() {
            confirmModal.modal('hide');
            keyConfirmed = true;
            onYes();
            keyConfirmed = false;
        });
        confirmModal.modal('show');
    }

    // Shows a regenerated key once. Cleared on hide so it is not kept in
    // the page.
    function showNewKey(key) {
        $('#node-key-reveal').text(key);
        $('#node-key-copy').off('click').on('click', function() {
            if (navigator.clipboard) {
                navigator.clipboard.writeText(key);
            }
        });
        revealModal.off('hidden.bs.modal').on('hidden.bs.modal', function() {
            $('#node-key-reveal').text('');
            $('#node-key-copy').off('click');
        });
        revealModal.modal('show');
    }

    $.registerGeneralTab({
        nameInputSel: '#storagenode',
        formSel: '#storagenode-general-form',
        onSuccess: function(data) {
            // A regenerated key comes back once, in nodekey. A key is
            // stored now, so offer Remove.
            if (data && data.nodekey) {
                showNewKey(data.nodekey);
                removeKeyBtn.show();
                keyInput.attr('placeholder', removeKeyBtn.data('storedPlaceholder'));
            }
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
        askKeyConfirm('remove', function() {
            var flag = $('<input type="hidden" name="clearapikey" value="1" data-fog-no-field=""/>');
            clearingKey = true;
            generalForm.append(flag);
            $('#general-send').trigger('click');
            flag.remove();
        });
    });

    // Regenerate node key saves the form with regeneratekey set. The server
    // makes the key and answers with it once. The flag is a command like
    // clearapikey, so it opts out of the edit conflict declaration.
    regenKeyBtn.on('click', function() {
        askKeyConfirm('regenerate', function() {
            var flag = $('<input type="hidden" name="regeneratekey" value="1" data-fog-no-field=""/>');
            generalForm.append(flag);
            $('#general-send').trigger('click');
            flag.remove();
        });
    });

    // ----------------------------------------------------
    // TLS PIN (#2880)
    // Read asks the server for the key the node serves now and saves
    // nothing. Confirm posts the pin the admin saw, and the server saves it
    // only when it is still the live key.
    var pinBase = '../management/index.php?node=' + Common.node + '&sub=',
        pinRead = $('#read-node-pin'),
        pinConfirm = $('#confirm-node-pin'),
        pinValue = $('#read-node-pin-value'),
        pinSeen = '';

    function clearSeenPin() {
        pinSeen = '';
        pinValue.text('').addClass('d-none');
        pinConfirm.addClass('d-none');
    }

    pinRead.on('click', function() {
        pinRead.prop('disabled', true);
        clearSeenPin();
        $.apiCall('POST', pinBase + 'readpin&id=' + Common.id, {}, function(err, data) {
            pinRead.prop('disabled', false);
            if (err || !data || !data.pin) {
                return;
            }
            pinSeen = data.pin;
            pinValue.text(pinSeen).removeClass('d-none');
            pinConfirm.removeClass('d-none');
        });
    });

    pinConfirm.on('click', function() {
        pinConfirm.prop('disabled', true);
        $.apiCall('POST', pinBase + 'confirmpin&id=' + Common.id, {pin: pinSeen}, function(err, data) {
            pinConfirm.prop('disabled', false);
            if (err || !data || !data.pin) {
                return;
            }
            // change: the rule of Accept captures over HTTPS reads the pin.
            $('#tlsPin').val(data.pin).trigger('change');
            clearSeenPin();
        });
    });

    // ----------------------------------------------------
    // REPORT KEY (#2974)
    // The key the node signs its archive reports with. A different key waits
    // for an admin. The button posts the fingerprint that the page shows, and
    // the server approves only that key.
    var keyApprove = $('#approve-report-key');

    keyApprove.on('click', function() {
        keyApprove.prop('disabled', true);
        $.apiCall('POST', pinBase + 'approvekey&id=' + Common.id, {fingerprint: keyApprove.data('fingerprint')}, function(err) {
            keyApprove.prop('disabled', false);
            if (err) {
                return;
            }
            $('#reportKeyState').attr('data-state', 'enrolled').text(keyApprove.data('enrolled') || 'Enrolled');
            $('#reportKeyPending').addClass('d-none').text('');
            keyApprove.addClass('d-none');
        });
    });

    // ----------------------------------------------------
    // SSH HOST KEY (ADR 0070)
    // Accept is there when FOG refused the key of a server, or held back the
    // first report of the node. Remove is there for each accepted key beside
    // the reported ones. Each button posts the key that the page shows, and
    // the server takes only that one.
    var hostKeyButtons = $('.accept-ssh-host-key, .remove-ssh-host-key');

    function sendHostKey(sub, data) {
        hostKeyButtons.prop('disabled', true);
        $.apiCall('POST', pinBase + sub + '&id=' + Common.id, data, function(err) {
            hostKeyButtons.prop('disabled', false);
            if (err) {
                return;
            }
            $.reloadKeepingToasts();
        });
    }
    $('.accept-ssh-host-key').on('click', function() {
        sendHostKey('accepthostkey', {key: $(this).data('key')});
    });
    $('.remove-ssh-host-key').on('click', function() {
        var data = {row: $(this).data('row'), key: $(this).data('key')};
        askKeyConfirm('hostkey', function() {
            sendHostKey('removehostkey', data);
        });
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
            $.reloadKeepingToasts();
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

    // ----------------------------------------------------
    // SHARES TAB (#3818)
    // Each button posts the rev that the page shows, and the server records
    // the wish only while the share still has that rev. The page reloads so
    // the table shows the stored rows. The hash brings it back to this tab,
    // and the link on another record of the same machine has it too.
    var shareButtons = $('.node-share-switch'),
        sharesHash = '#storagenode-shares';

    if (location.hash === sharesHash) {
        $('a[data-bs-toggle="tab"][href="' + sharesHash + '"]').tab('show');
        history.replaceState(history.state, '', location.pathname + location.search);
    }

    shareButtons.on('click', function() {
        var button = $(this);
        shareButtons.prop('disabled', true);
        $.apiCall('POST', pinBase + 'switchshare&id=' + Common.id, {
            share: button.attr('data-share'),
            rev: button.attr('data-rev'),
            want: button.attr('data-want')
        }, function(err) {
            shareButtons.prop('disabled', false);
            if (err) {
                return;
            }
            history.replaceState(history.state, '', sharesHash);
            $.reloadKeepingToasts();
        });
    });
})(jQuery);
