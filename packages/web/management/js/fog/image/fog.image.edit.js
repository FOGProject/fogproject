(function($) {
    // ---------------------------------------------------------------
    // GENERAL TAB
    var opts = {};

    // Should we delete the image files too?
    $('#andFile').on('change', function(e) {
        e.preventDefault();
        // Clear it, don't just return. deleteOpts() hands registerGeneralTab
        // whatever this variable holds, so returning early left a previous
        // check's {andFile: 1} in place -- ticking the box, changing your
        // mind and deleting still queued the file for deletion. There is no
        // undo for that. fog.group.edit.js always got this right.
        if (!this.checked) {
            opts = {};
            return;
        }
        opts = {andFile: 1};
    });

    $.registerGeneralTab({
        nameInputSel: '#image',
        formSel: '#image-general-form',
        deleteOpts: function() {
            $('#andFile').trigger('change');
            return opts;
        }
    });

    $('.imagepath-input').on('keyup change blur focus focusout', function(e) {
        var start = this.selectionStart,
            end = this.selectionEnd;
        this.value = this.value.replace(/[^\w+\/\.\-]/g,'');
        this.setSelectionRange(start,end);
        e.preventDefault();
    });
    if ($('.imagepath-input').val().length <= 0) {
        $('.imagename-input').on('keyup change blur focus focusout', function(e) {
            $('.imagepath-input').val(this.value).trigger('change');
        });
    }

    $('.slider').slider();

    // ASSOCIATIONS
    // ---------------------------------------------------------------
    // HOST TAB
    var imageHostsTable = $.registerAssociationTab({
        slug: 'image-host',
        item: 'host',
        sub: 'getHostsList'
    });

    // ---------------------------------------------------------------
    // STORAGEGROUP TAB
    var imageStoragegroupsTable = $.registerAssociationTab({
        slug: 'image-storagegroup',
        item: 'storagegroup',
        sub: 'getStoragegroupsList',
        afterCommit: function() {
            setTimeout(imageStoragegroupPrimarySelectorUpdate, 1000);
        }
    });

    // Primary area
    var imageStoragegroupPrimaryUpdateBtn = $('#image-storagegroup-primary-send'),
        imageStoragegroupPrimarySelector = $('#storagegroupselector'),
        imageStoragegroupPrimarySelectorUpdate = function() {
            var url = '../management/index.php?node='
                + Common.node
                + '&sub=getImagePrimaryStoragegroups&id='
                + Common.id;
            Pace.ignore(function() {
                imageStoragegroupPrimarySelector.html('');
                $.get(url, function(data) {
                    imageStoragegroupPrimarySelector.html(data.content);
                    imageStoragegroupPrimaryUpdateBtn.prop('disabled', data.disablebtn);
                }, 'json');
            });
        };

    function disableStoragegroupPrimaryButtons(disable) {
        imageStoragegroupPrimaryUpdateBtn.prop('disabled', disable);
    }

    imageStoragegroupPrimarySelectorUpdate();

    imageStoragegroupPrimaryUpdateBtn.on('click', function(e) {
        e.preventDefault();
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            opts = {
                confirmprimary: 1,
                primary: $('#storagegroup option:selected').val()
            };
        $.apiCall(method,action,opts,function(err) {
            disableStoragegroupPrimaryButtons(false);
            if (err) {
                return;
            }
        });
    });

    // ---------------------------------------------------------------
    // BOOT PIN TAB (#2213). The tab and its modal exist only for a user who
    // may task, so the handlers bind to nothing for anyone else.
    var pinModal = $('#image-boot-pin-modal'),
        // Counts requests. Submit and closing the modal each bump it, so a
        // reply that comes back after the modal closed finds its number
        // stale and draws nothing.
        pinSeq = 0;

    // Puts the modal back in its request state: the lifetime box empty, the
    // PIN gone, Cancel and Request PIN shown and Done hidden.
    function showPinRequestState() {
        $('#image-boot-pin-minutes').val('');
        $('#image-boot-pin-value').val('');
        $('#image-boot-pin-expires').text('');
        $('#image-boot-pin-result').addClass('d-none');
        $('#image-boot-pin-request').removeClass('d-none');
        $('#image-boot-pin-cancel, #image-boot-pin-submit').removeClass('d-none');
        $('#image-boot-pin-close').addClass('d-none');
        $('#image-boot-pin-submit').prop('disabled', false);
    }

    // Request PIN opens the modal and issues nothing: the lifetime is chosen
    // in the modal first.
    $('#image-request-pin').on('click', function(e) {
        e.preventDefault();
        showPinRequestState();
        pinModal.modal('show');
    });
    // The modal's own Request PIN posts the image and the lifetime.
    pinModal.on('click', '#image-boot-pin-submit', function(e) {
        e.preventDefault();
        var btn = $(this),
            // NOT "id": the page constructor loads id as this page's own
            // object, so the image travels as imageid, as sessionid does on
            // the task page.
            opts = {imageid: Common.id},
            minutes = $.trim($('#image-boot-pin-minutes').val()),
            mySeq = ++pinSeq;
        // An empty box sends nothing, and the server uses the default.
        if (minutes !== '') {
            opts.minutes = minutes;
        }
        btn.prop('disabled', true);
        $.apiCall(
            'post',
            '../management/index.php?node=' + Common.node + '&sub=requestpin',
            opts,
            function(err, data) {
                // The modal closed or was submitted again since: this reply
                // is stale.
                if (mySeq !== pinSeq) {
                    return;
                }
                btn.prop('disabled', false);
                // An error stays in the request state; apiCall has already
                // shown the server's message.
                if (err || !data || !data.pin) {
                    return;
                }
                // Shown, never stored: not in localStorage, not in a data
                // attribute. The server cannot show it again and neither
                // should this page.
                $('#image-boot-pin-value').val(data.pin);
                $('#image-boot-pin-expires').text(data.expires);
                $('#image-boot-pin-request').addClass('d-none');
                $('#image-boot-pin-result').removeClass('d-none');
                $('#image-boot-pin-cancel, #image-boot-pin-submit').addClass('d-none');
                $('#image-boot-pin-close').removeClass('d-none');
            }
        );
    });
    // Select the PIN on click so it can be copied. Bound here and not as an
    // inline onclick: the Content Security Policy blocks inline handlers.
    pinModal.on('click', '#image-boot-pin-value', function() {
        this.select();
    });
    pinModal.on('hidden.bs.modal', function() {
        $('#image-boot-pin-value').val('');
        $('#image-boot-pin-expires').text('');
        pinSeq++;
        showPinRequestState();
    });

    if (Common.search && Common.search.length > 0) {
        imageStoragegroupsTable.search(Common.search).draw();
        imageHostsTable.search(Common.search).draw();
    }
})(jQuery);
