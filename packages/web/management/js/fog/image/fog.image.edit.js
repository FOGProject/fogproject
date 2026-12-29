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
        },
        // Another path clears the import of a WIM file.
        onSuccess: function(data) {
            if (data && data.wimFile) {
                wimPlace(data.wimFile);
            }
        }
    });

    $('.imagepath-input').on('keyup change blur focus focusout', function(e) {
        var start = this.selectionStart,
            end = this.selectionEnd;
        this.value = this.value.replace(/[^\w+\/\.\-]/g,'');
        this.setSelectionRange(start,end);
        e.preventDefault();
    });
    // Only for an image with no path: a stored path names files that exist, so
    // it never follows the name. An image that uses the WIM file of another
    // image has no path field.
    if ($('.imagepath-input').val() === '') {
        $('.imagename-input').mirror('.imagepath-input', /[^\w+\.-]/g);
    }

    $('.slider').slider();

    // Multi-Cast: a named session of this image.
    var multicast = $('#image-multicast');
    if (multicast.length) {
        var openSession = $.registerSessionCreate();
        multicast.on('click', function(e) {
            e.preventDefault();
            openSession(multicast.data('image'), multicast.data('label'));
        });
    }

    // ASSOCIATIONS
    // ---------------------------------------------------------------
    // HOST TAB
    var imageHostsTable = $.registerAssociationTab({
        slug: 'image-host',
        item: 'host',
        sub: 'getHostsList'
    });

    // ---------------------------------------------------------------
    // STORAGEGROUP TAB. An image that uses the WIM file of another image has
    // no such tab (#3571).
    var hasStoragegroups = $('#image-storagegroup-table').length > 0,
        imageStoragegroupsTable = hasStoragegroups && $.registerAssociationTab({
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
                    // Read-only: the group that holds the newest copy, shown
                    // only when it is not the primary group (#2961).
                    if (data.newest) {
                        imageStoragegroupPrimarySelector.append(
                            '<div class="mt-2"><span class="badge text-bg-info" '
                            + 'id="image-storagegroup-newest">'
                            + $.escapeHtml(data.newest) + '</span></div>'
                        );
                    }
                    // A landing that never confirmed (#2961): two actions.
                    // The commit is the right button; the one that replaces
                    // the branch copy is the destructive one, on the left.
                    // Each opens its confirmation modal with the text the
                    // server wrote. The group rides on the modal.
                    if (data.stuck) {
                        imageStoragegroupPrimarySelector.append(
                            '<div class="mt-2 clearfix">'
                            + '<button type="button" class="btn btn-primary float-end" '
                            + 'id="image-newest-confirm-open"></button>'
                            + '<button type="button" class="btn btn-danger float-start" '
                            + 'id="image-newest-primary-open"></button></div>'
                        );
                        $('#image-newest-confirm-open').text(data.stuck.confirmLabel);
                        $('#image-newest-primary-open').text(data.stuck.primaryLabel);
                        $('#image-newest-confirm-modal-text').text(data.stuck.confirmText);
                        $('#image-newest-primary-modal-text').text(data.stuck.primaryText);
                        $('#image-newest-confirm-modal, #image-newest-primary-modal')
                            .data('groupid', data.stuck.group);
                    }
                    imageStoragegroupPrimaryUpdateBtn.prop('disabled', data.disablebtn);
                }, 'json');
            });
        };

    // The two actions of a stuck landing (#2961). The buttons are drawn by
    // the selector update above, so the clicks are delegated.
    imageStoragegroupPrimarySelector.on('click', '#image-newest-confirm-open', function(e) {
        e.preventDefault();
        $('#image-newest-confirm-modal').modal('show');
    });
    imageStoragegroupPrimarySelector.on('click', '#image-newest-primary-open', function(e) {
        e.preventDefault();
        $('#image-newest-primary-modal').modal('show');
    });
    function newestCopySend(modalID, sub) {
        var modal = $(modalID);
        $.apiCall(
            'post',
            '../management/index.php?node=' + Common.node + '&sub=' + sub,
            {imageid: Common.id, groupid: modal.data('groupid')},
            function() {
                // Redraw either way: a refused action means the landing
                // changed, and the page shows what it is now.
                modal.modal('hide');
                imageStoragegroupPrimarySelectorUpdate();
            }
        );
    }
    $('#image-newest-confirm-send').on('click', function(e) {
        e.preventDefault();
        newestCopySend('#image-newest-confirm-modal', 'confirmnewestcopy');
    });
    $('#image-newest-primary-send').on('click', function(e) {
        e.preventDefault();
        newestCopySend('#image-newest-primary-modal', 'useprimarycopy');
    });

    function disableStoragegroupPrimaryButtons(disable) {
        imageStoragegroupPrimaryUpdateBtn.prop('disabled', disable);
    }

    if (hasStoragegroups) {
        imageStoragegroupPrimarySelectorUpdate();
    }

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
        pinSeq = 0,
        // True while a request is out, so an edit to the lifetime fields
        // cannot turn Request PIN back on and issue a second PIN.
        pinBusy = false;

    // Converts the lifetime fields to minutes with fog.bootpin.lifetime.js,
    // draws the preview line, and disables Request PIN on an error. Returns
    // the lifetime() result, so submit posts the same minutes the preview
    // shows. The texts are PHP's, in the request div's data- attributes.
    function showPinLifetime() {
        var form = $('#image-boot-pin-request'),
            expiresAt = $('#image-boot-pin-expires-at').val(),
            amountField = $('#image-boot-pin-amount'),
            amount = $.trim(amountField.val()),
            result = FogBootPinLifetime.lifetime(
                // A number the browser cannot parse ("2-") reads as '';
                // NaN makes it an error instead of a silent default.
                amountField[0].validity.badInput
                    ? NaN
                    : (amount === '' ? null : Number(amount)),
                $('#image-boot-pin-unit').val(),
                FogBootPinLifetime.parseLocal(expiresAt),
                new Date(),
                Number(form.data('maxMinutes'))
            ),
            shown = FogBootPinLifetime.describe(result, form.data());
        $('#image-boot-pin-preview').text(shown.text).toggleClass('text-danger', shown.error);
        showUnattendedWarning(result);
        $('#image-boot-pin-submit').prop('disabled', shown.error || pinBusy);
        return result;
    }
    // The Unattended deploy warning (#2639): shown while the box is ticked,
    // with the expiry from the same lifetime() result as the preview. Empty
    // fields mean the server default, so the expiry is now plus that
    // default; a lifetime error shows the warning with no date. It is a
    // warning only: it never disables Request PIN.
    function showUnattendedWarning(result) {
        var warn = $('#image-boot-pin-unattended-warning'),
            expires = result.expires;
        if (!$('#image-boot-pin-unattended').is(':checked')) {
            warn.addClass('d-none').text('');
            return;
        }
        if (!result.error && null === expires) {
            expires = new Date(Date.now() + Number(warn.data('defaultMinutes')) * 60000);
        }
        // text(), never html(): the date and the texts reach the page as text.
        warn.text(
            result.error
                ? String(warn.data('warningNoDate'))
                : FogBootPinLifetime.sprintf(
                    warn.data('warning'),
                    [FogBootPinLifetime.formatLocal(expires)]
                )
        ).removeClass('d-none');
    }
    pinModal.on(
        'input change',
        '#image-boot-pin-amount, #image-boot-pin-unit, #image-boot-pin-expires-at, '
            + '#image-boot-pin-unattended',
        showPinLifetime
    );

    // Puts the modal back in its request state: the lifetime fields empty
    // and the unit back to minutes, the PIN gone, Cancel and Request PIN
    // shown and Done hidden. showPinLifetime() then replaces the old preview
    // with the default lifetime line.
    function showPinRequestState() {
        $('#image-boot-pin-amount').val('');
        $('#image-boot-pin-unit').val('minutes');
        $('#image-boot-pin-expires-at').val('').trigger('change');
        // Unticked on every open: unattended is chosen per PIN.
        $('#image-boot-pin-unattended').prop('checked', false);
        $('#image-boot-pin-value').val('');
        $('#image-boot-pin-expires').text('');
        $('#image-boot-pin-result').addClass('d-none');
        $('#image-boot-pin-request, #image-boot-pin-mode').removeClass('d-none');
        $('#image-boot-pin-cancel, #image-boot-pin-submit').removeClass('d-none');
        $('#image-boot-pin-close').addClass('d-none');
        // No request is out for a modal in this state; showPinLifetime()
        // turns Request PIN on unless the lifetime is an error.
        pinBusy = false;
        showPinLifetime();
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
            // Converted again now, so an "Expires at" counts from the click.
            lifetime = showPinLifetime(),
            mySeq;
        // An error posts nothing; the preview already shows why.
        if (lifetime.error) {
            return;
        }
        mySeq = ++pinSeq;
        // Empty fields send no minutes, and the server uses the default.
        if (lifetime.minutes !== null) {
            opts.minutes = lifetime.minutes;
        }
        // The Unattended deploy box, always sent: 1 or 0.
        opts.unattended = $('#image-boot-pin-unattended').is(':checked') ? 1 : 0;
        pinBusy = true;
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
                // Request PIN comes back on unless the fields were edited
                // into an error while the request was out.
                pinBusy = false;
                showPinLifetime();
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
                $('#image-boot-pin-request, #image-boot-pin-mode').addClass('d-none');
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

    // ---------------------------------------------------------------
    // INTEGRITY TAB (#2429). The rows and the text come from PHP in data
    // attributes, so the first draw and the redraw after Verify Image share
    // one renderer. There is no polling: the service answers on its own
    // schedule, and a reload shows the result.
    var integrityTable = $('#image-integrity-table'),
        integrityI18n = integrityTable.data('i18n') || {},
        integritySeq = 0;

    // The Storage Node Overview's Integrity badge links here with
    // #image-integrity, so open this tab when the page loads with that hash.
    if (window.location.hash === '#image-integrity') {
        $('a[data-bs-toggle="tab"][href="#image-integrity"]').tab('show');
    }

    function integrityBadge(state) {
        var states = integrityI18n.states || {},
            colors = integrityI18n.colors || {};
        return '<span class="badge text-bg-' + $.escapeHtml(colors[state] || 'secondary')
            + '">' + $.escapeHtml(states[state] || state) + '</span>';
    }

    function integrityFailures(r) {
        var i18n = integrityI18n, problems = i18n.problems || {}, html = '';
        if (!r.failureCount) {
            return $.escapeHtml(i18n.noFailures || '');
        }
        $.each(r.failures || [], function(i, f) {
            html += '<li><span class="text-muted">'
                + $.escapeHtml(problems[f.problem] || f.problem)
                + '</span> <code>' + $.escapeHtml(f.path) + '</code></li>';
        });
        if (r.failureCount > (r.failures || []).length) {
            html += '<li class="text-muted">'
                + $.escapeHtml(String(i18n.failureCapped || '')
                    .replace('{shown}', r.failures.length)
                    .replace('{count}', r.failureCount))
                + '</li>';
        }
        return '<details><summary>'
            + $.escapeHtml(String((r.failureCount === 1 ? i18n.failureCountOne : i18n.failureCount) || '').replace('{count}', r.failureCount))
            + '</summary><ul class="mb-0">' + html + '</ul></details>';
    }

    function integrityGeneration(r) {
        if (r.state === 'stale') {
            return '<span title="' + $.escapeHtml(
                String(integrityI18n.staleGeneration || '')
                    .replace('{checked}', r.generation)
                    .replace('{current}', r.imageGeneration)
            ) + '">' + String(r.generation) + ' / ' + String(r.imageGeneration) + '</span>';
        }
        // A number, never user text; escapeHtml answers '' for 0.
        return String(r.generation);
    }

    function renderIntegrity(rows) {
        var html = '', i18n = integrityI18n;
        $.each(rows || [], function(i, r) {
            var node = $.escapeHtml(r.node)
                + (r.master ? '' : ' <span class="text-muted small">('
                    + $.escapeHtml(i18n.replica || '') + ')</span>')
                + (r.enabled ? '' : ' <span class="badge text-bg-secondary">'
                    + $.escapeHtml(i18n.disabled || '') + '</span>'),
                group = $.escapeHtml(r.group)
                    + (r.primary ? ' <span class="badge text-bg-secondary">'
                        + $.escapeHtml(i18n.primary || '') + '</span>' : '');
            html += '<tr><td>' + node + '</td><td>' + group + '</td><td>'
                + integrityBadge(r.state)
                + (r.message ? '<div class="small text-muted">'
                    + $.escapeHtml(r.message) + '</div>' : '')
                + (r.wait ? '<div class="small text-muted">'
                    + $.escapeHtml(r.wait) + '</div>' : '')
                + '</td><td>' + integrityGeneration(r) + '</td><td>'
                + $.escapeHtml(r.lastAttempt__display || r.lastAttempt || i18n.never || '') + '</td><td>'
                + $.escapeHtml(r.lastSuccess__display || r.lastSuccess || i18n.never || '') + '</td><td>'
                // When the oldest file of the copy was last read in full.
                + $.escapeHtml(r.readAt__display || r.readAt || i18n.never || '') + '</td><td>'
                // A pass under one second records 0. Show it; only a node
                // never checked has no duration.
                + (r.lastAttempt ? String(r.duration || 0) + ' ' + $.escapeHtml(i18n.seconds || '') : '')
                + '</td><td>' + integrityFailures(r) + '</td></tr>';
        });
        if (html === '') {
            html = '<tr><td colspan="9" class="text-muted">'
                + $.escapeHtml(i18n.none || '') + '</td></tr>';
        }
        integrityTable.find('tbody').html(html);
    }

    if (integrityTable.length) {
        renderIntegrity(integrityTable.data('rows'));
    }

    // Verify Image asks the service; it hashes nothing here. The answer
    // carries the rows, now Pending, and redraws the table.
    $('#image-verify').on('click', function(e) {
        e.preventDefault();
        var btn = $(this), mySeq = ++integritySeq;
        btn.prop('disabled', true);
        // NOT "id", for the reason the boot PIN request gives above.
        $.apiCall(
            'post',
            '../management/index.php?node=' + Common.node + '&sub=verifyimage',
            {imageid: Common.id},
            function(err, data) {
                btn.prop('disabled', false);
                if (mySeq !== integritySeq || err || !data || !data.rows) {
                    return;
                }
                renderIntegrity(data.rows);
            }
        );
    });

    // ---------------------------------------------------------------
    // WIM FILE TAB (#3574). Read file lists the editions of the image.wim on
    // the storage node, and Import takes the selected one. The text comes
    // from PHP in a data attribute.
    var wimTable = $('#image-wim-table'),
        wimI18n = wimTable.data('i18n') || {},
        wimRead = $('#image-wim-read'),
        wimImport = $('#image-wim-import'),
        // Another image of the same file (#3571). Not there for an image
        // that uses the file of another one.
        wimNew = $('#image-wim-new'),
        wimName = $('#image-wim-name'),
        wimBusy = false,
        // Raised by each call and by a save of another folder: an answer
        // that is older than that is dropped.
        wimSeq = 0,
        // Did the import of this image go away since the last call began?
        wimGone = false,
        // The file that the editions are of. Import and New image from this
        // edition send it back.
        wimFileId = '';

    function wimSelected() {
        return parseInt(wimTable.find('input:checked').val(), 10) || 0;
    }

    function wimButtons() {
        var none = wimBusy || !wimSelected();
        wimRead.prop('disabled', wimBusy);
        wimImport.prop('disabled', none);
        wimNew.prop('disabled', none || $.trim(wimName.val()) === '');
    }

    function wimStatus(index) {
        $('#image-wim-status').text(
            index ? String(wimI18n.uses || '').replace('%d', index) : (wimI18n.none || '')
        );
        // A new image needs an imported file.
        $('.image-wim-imported').toggleClass('d-none', !index);
    }

    function renderWim(data) {
        var html = '';
        $.each(data.editions || [], function(i, r) {
            var index = parseInt(r.index, 10) || 0,
                name = $.escapeHtml(r.name);
            // A refused index has no radio button, and says why.
            html += '<tr><td>' + (r.refusal ? '' : '<input type="radio" class="form-check-input" '
                + 'name="image-wim-index" value="' + index + '" aria-label="' + name + '"'
                + (index === data.index ? ' checked' : '') + '>')
                + '</td><td>' + index + '</td><td>' + name
                + (r.refusal ? '<div class="small text-muted">' + $.escapeHtml(r.refusal) + '</div>' : '')
                + '</td><td>' + $.escapeHtml(r.edition)
                + '</td><td>' + $.escapeHtml(r.arch)
                + '</td><td>' + $.escapeHtml(r.size) + '</td></tr>';
        });
        wimTable.toggleClass('d-none', html === '').find('tbody').html(html);
    }

    // Shows where the file goes, or why it can go nowhere, and the index in
    // use. The list of editions is of the old folder, so another one clears it.
    function wimPlace(place) {
        var error = place.error || '',
            folder = $('#image-wim-place code'),
            node = $('#image-wim-place strong');
        if (folder.text() !== place.folder || node.text() !== place.nodeName) {
            wimSeq++;
            renderWim({});
            wimButtons();
        }
        folder.text(place.folder);
        node.text(place.nodeName);
        $('#image-wim-place').toggleClass('d-none', error !== '');
        $('#image-wim-no-place').text(error).toggleClass('d-none', error === '');
        wimStatus(place.index);
        if (!place.index) {
            wimAgain();
        }
    }

    // The reason of a refusal stays until the next call: the toast closes
    // before a command in it can be copied.
    function wimError(text) {
        $('#image-wim-error').text(text).toggleClass('d-none', text === '');
    }

    // This image has another file now, or none, so each image of the list
    // needs a choice.
    function wimAgain() {
        wimGone = true;
        $('.image-wim-again').text(wimI18n.again || '');
    }

    // Posts to one sub. All the buttons stay disabled while it runs. With
    // always, done() gets an answer from before the save of another folder
    // too.
    function wimCall(sub, data, done, always) {
        var mySeq = ++wimSeq;
        wimGone = false;
        wimError('');
        wimBusy = true;
        wimButtons();
        $.apiCall(
            'post',
            '../management/index.php?node=' + Common.node + '&sub=' + sub,
            // NOT "id", for the reason the boot PIN request gives above.
            $.extend({imageid: Common.id}, data),
            function(err, answer) {
                if (mySeq === wimSeq || always) {
                    if (err && answer) {
                        wimError(answer.error || '');
                    }
                    done(err || !answer ? null : answer);
                }
                wimBusy = false;
                wimButtons();
            }
        );
    }

    wimTable.on('change', 'input', wimButtons);
    wimName.on('input', wimButtons);
    wimRead.on('click', function(e) {
        e.preventDefault();
        // A read that fails clears the list: it is of another file.
        wimCall('readwim', {}, function(answer) {
            if (answer) {
                wimPlace(answer);
                wimFileId = answer.fileId;
            }
            renderWim(answer || {});
        });
    });
    wimImport.on('click', function(e) {
        e.preventDefault();
        wimCall('importwim', {index: wimSelected(), fileId: wimFileId}, function(answer) {
            if (answer) {
                wimStatus(answer.index);
                $('#image-note-srvsize, #image-info-srvsize').text(answer.serverSize);
                wimAgain();
            }
        });
    });
    wimNew.on('click', function(e) {
        e.preventDefault();
        wimCall('createwimedition', {index: wimSelected(), name: wimName.val(), fileId: wimFileId}, function(answer) {
            if (!answer) {
                return;
            }
            wimName.val('');
            // The new image, with a link to it. FOG made it, so it is in the
            // list also when this image got another folder in the meantime.
            $('#image-wim-editions').removeClass('d-none').find('tbody').append(
                '<tr><td><a href="?node=image&sub=edit&id=' + (parseInt(answer.id, 10) || 0) + '">'
                    + $.escapeHtml(answer.name) + '</a></td><td>' + (parseInt(answer.index, 10) || 0)
                    + '</td><td class="image-wim-again">' + (wimGone ? $.escapeHtml(wimI18n.again || '') : '') + '</td></tr>'
            );
        }, true);
    });

    // ---------------------------------------------------------------
    // CHANGE ENGINE (#3690). The button and its modal are there only for a
    // user who may edit the image. The modal asks the server first, and
    // offers the change only when nothing stops it. The text comes from PHP
    // in a data attribute. An image with data has another button, which the
    // typed name of the image turns on (#3643).
    var engineModal = $('#image-engine-modal'),
        engineI18n = $('#image-engine-text').data('i18n') || {},
        engineSend = $('#image-engine-send'),
        engineDelete = $('#image-engine-delete'),
        engineName = $('#image-engine-name'),
        // Raised by each request and when the modal closes: an answer that is
        // older than that is dropped.
        engineSeq = 0,
        // The answer that the modal shows, null when it offers no change.
        engineAnswer = null;

    function engineList(selector, texts) {
        var html = '';
        $.each(texts || [], function(i, text) {
            html += '<li>' + $.escapeHtml(text) + '</li>';
        });
        $(selector).html(html).toggleClass('d-none', html === '');
    }

    // Fills in the {words} of a text. In one pass, so a name with "{to}" in it
    // stays as it is.
    function engineFill(text, words) {
        return String(text || '').replace(/\{(\w+)\}/g, function(all, key) {
            return undefined === words[key] ? all : words[key];
        });
    }

    // Draws the modal. What is not given is empty, so no part of an older
    // answer stays.
    function engineShow(parts) {
        var skipped = parts.notChecked || [],
            schedules = parts.schedules || [],
            folders = parts.folders || [],
            generations = parts.generations || [],
            hasData;
        engineAnswer = parts.answer || null;
        hasData = !!engineAnswer && !!engineAnswer.hasData;
        $('#image-engine-question').text(parts.question || '');
        engineList('#image-engine-refusals', parts.refusals);
        $('#image-engine-folders-text').text(folders.length ? engineI18n.folders : '');
        engineList('#image-engine-folders', folders);
        $('#image-engine-generations').text(
            generations.length ? engineFill(engineI18n.generations, {numbers: generations.join(', ')}) : ''
        );
        engineList('#image-engine-warnings', parts.warnings);
        $('#image-engine-schedules-text').text(schedules.length ? engineI18n.schedules : '');
        engineList('#image-engine-schedules', schedules);
        $('#image-engine-not-checked').text(
            // A function: a "$&" in a name is no pattern then.
            skipped.length ? String(engineI18n.notChecked || '').replace('%s', function() {
                return skipped.join(', ');
            }) : ''
        );
        $('#image-engine-error').text(parts.error || '').toggleClass('d-none', !parts.error);
        engineSend.toggleClass('d-none', !engineAnswer || hasData).prop('disabled', !engineAnswer || hasData);
        $('#image-engine-confirm').toggleClass('d-none', !hasData);
        if (hasData) {
            engineName.val('').prop('disabled', false);
        }
        engineDelete.toggleClass('d-none', !hasData).prop('disabled', true);
    }

    // The server compares the name again.
    function engineIsNamed() {
        return !!engineAnswer && !!engineAnswer.hasData
            && String(engineName.val()).trim() === String(engineAnswer.name).trim();
    }

    function enginePreview(answer) {
        var question = answer.to === 'wim' ? engineI18n.toWim : engineI18n.toPartclone,
            notes = [];
        if (!answer.allowed) {
            engineShow({
                question: engineI18n.refused,
                refusals: $.map(answer.refusals || [], function(refusal) {
                    return refusal.text;
                }),
                notChecked: answer.notChecked
            });
            return;
        }
        if (answer.hasData) {
            question = engineI18n['delete'];
            notes = engineI18n.deleteNotes || [];
        }
        engineShow({
            answer: answer,
            question: engineFill(question, {name: answer.name, from: answer.fromName, to: answer.toName}),
            folders: $.map(answer.willDelete || [], function(found) {
                return engineFill(found.outside ? engineI18n.folderOutside : engineI18n.folder, found);
            }),
            generations: answer.generations,
            warnings: notes.concat([engineI18n.reset, engineI18n.unsaved], answer.warnings || []),
            schedules: answer.schedules,
            notChecked: answer.notChecked
        });
    }

    // As $.apiCall, but with no toast.
    function engineQuiet(method, url, data, cb) {
        $.ajax({
            type: method,
            url: url,
            cache: false,
            data: data,
            success: function(answer) {
                // A page in place of JSON is an error too.
                cb(!answer || typeof answer !== 'object' ? true : null, answer);
            },
            error: function(jqXHR) {
                cb(jqXHR, jqXHR.responseJSON);
            }
        });
    }

    // With a toast for an error only: the dialog shows the preview (#3773).
    function engineAsk(method, url, data, cb) {
        engineQuiet(method, url, data, function(err, answer) {
            if (err) {
                $.notifyFromAPI(answer, err);
            }
            cb(err, answer);
        });
    }

    // failed() is for a call that is not of the modal.
    function engineCall(call, sub, data, done, failed) {
        var mySeq = ++engineSeq;
        call(
            'post',
            '../management/index.php?node=' + Common.node + '&sub=' + sub,
            // NOT "id", for the reason the boot PIN request gives above.
            $.extend({imageid: Common.id}, data),
            function(err, answer) {
                if (!err && answer) {
                    done(answer, mySeq !== engineSeq);
                    return;
                }
                if (failed) {
                    failed();
                } else if (mySeq === engineSeq) {
                    engineShow({error: (answer && answer.error) || engineI18n.failed});
                }
            }
        );
    }

    $('#image-engine-change').on('click', function(e) {
        e.preventDefault();
        engineShow({question: engineI18n.loading});
        engineModal.modal('show');
        engineCall(engineAsk, 'enginepreview', {}, function(answer, stale) {
            if (!stale) {
                enginePreview(answer);
            }
        });
    });
    function engineChange(extra) {
        engineCall(
            $.apiCall,
            'changeengine',
            $.extend({engine: engineAnswer.to, token: engineAnswer.token}, extra),
            function() {
                // Also when the modal is closed by now: the engine is changed
                // or its job runs, so this page shows the old state.
                $.reloadKeepingToasts();
            }
        );
    }
    engineSend.on('click', function(e) {
        e.preventDefault();
        if (!engineAnswer) {
            return;
        }
        engineSend.prop('disabled', true);
        engineChange({});
    });
    engineName.on('input', function() {
        engineDelete.prop('disabled', !engineIsNamed());
    });
    engineDelete.on('click', function(e) {
        e.preventDefault();
        if (!engineIsNamed()) {
            return;
        }
        engineDelete.prop('disabled', true);
        // Or the next letter would turn the button on again.
        engineName.prop('disabled', true);
        engineChange({deletedata: 1, confirmname: engineName.val()});
    });
    engineModal.on('hidden.bs.modal', function() {
        engineSeq++;
        engineShow({});
    });

    // ---------------------------------------------------------------
    // GENERATIONS TAB (#2331, S4). The rows load from the generations sub
    // when the tab opens, and again after a Restore or a Delete. The text and
    // the permission flags come from PHP in data attributes. There is no
    // polling: the service works a request on its own schedule, and opening
    // the tab again shows the result.
    var genTable = $('#image-generations-table'),
        genI18n = genTable.data('i18n') || {},
        genCanRestore = String(genTable.data('can-restore')) === '1',
        genCanDelete = String(genTable.data('can-delete')) === '1',
        genCanEdit = String(genTable.data('can-edit')) === '1',
        genOff = String(genTable.data('history-off')) === '1',
        genInherits = String(genTable.data('inherits')) === '1',
        restoreTable = $('#image-restores-table'),
        genTab = $('a[data-bs-toggle="tab"][href="#image-generations"]'),
        genSeq = 0;

    function genHead(headings) {
        var html = '';
        $.each(headings || [], function(i, h) {
            html += '<th>' + $.escapeHtml(h) + '</th>';
        });
        return '<tr>' + html + '</tr>';
    }

    // A label from one of the i18n maps; an unknown key shows as itself.
    function genLabel(map, key) {
        return $.escapeHtml((map || {})[key] || key || '');
    }

    function genButtons(r) {
        var gen = parseInt(r.generation, 10) || 0, html = '';
        // Destructive on the left, the primary action on the right.
        // A protected generation has no Delete button: remove the protection
        // first (S5).
        if (genCanDelete && !r.protected
            && (r.state === 'archived' || r.state === 'broken')
        ) {
            html += '<button type="button" '
                + 'class="btn btn-danger btn-sm image-generation-delete" '
                + 'data-generation="' + gen + '">'
                + $.escapeHtml(genI18n['delete'] || '') + '</button> ';
        }
        if (genCanEdit && (r.state === 'archived' || r.state === 'broken')) {
            html += '<button type="button" '
                + 'class="btn btn-secondary btn-sm image-generation-protect" '
                + 'data-generation="' + gen + '" '
                + 'data-protect="' + (r.protected ? '0' : '1') + '">'
                + $.escapeHtml((r.protected ? genI18n.unprotect : genI18n.protect) || '')
                + '</button> ';
        }
        // The size the restore needs rides on the button for its confirm
        // (S6); '' when the generation has no manifest.
        if (genCanRestore && r.state === 'archived') {
            html += '<button type="button" '
                + 'class="btn btn-primary btn-sm image-generation-restore" '
                + 'data-generation="' + gen + '" '
                + 'data-restore-size="' + $.escapeHtml(r.restoreSize || '') + '">'
                + $.escapeHtml(genI18n.restore || '') + '</button>';
        }
        return html;
    }

    // The label cell: an editable box with its Save button when the user may
    // edit a settled row, else the text.
    function genLabelCell(r) {
        var gen = parseInt(r.generation, 10) || 0,
            badge = r.protected
                ? '<span class="badge text-bg-secondary me-1">'
                    + $.escapeHtml(genI18n.protectedBadge || '') + '</span>'
                : '';
        if (genCanEdit && (r.state === 'archived' || r.state === 'broken')) {
            return badge + '<div class="input-group input-group-sm">'
                + '<input type="text" maxlength="255" '
                + 'class="form-control image-generation-label" '
                + 'data-generation="' + gen + '" '
                + 'placeholder="' + $.escapeHtml(genI18n.labelPlaceholder || '') + '" '
                + 'value="' + $.escapeHtml(r.label || '') + '"/>'
                + '<button type="button" '
                + 'class="btn btn-secondary btn-sm image-generation-label-save" '
                + 'data-generation="' + gen + '">'
                + $.escapeHtml(genI18n.labelSave || '') + '</button></div>';
        }
        return badge + $.escapeHtml(r.label || '');
    }

    function renderGenerations(data) {
        var i18n = genI18n, html = '', restores = '';
        $.each(data.generations || [], function(i, r) {
            html += '<tr><td>' + String(parseInt(r.generation, 10) || 0)
                + '</td><td>' + genLabel(i18n.states, r.state)
                // A pending generation is not chunked yet: no size.
                + '</td><td>' + (r.state === 'pending' ? '' : $.escapeHtml(r.size || ''))
                + '</td><td>' + genLabel(i18n.checked, r.checked)
                + '</td><td>' + $.escapeHtml(r.created || '')
                + '</td><td>' + genLabelCell(r)
                + '</td><td class="text-end text-nowrap">' + genButtons(r)
                + '</td></tr>';
        });
        if (html === '') {
            // The note follows the image: its own number when it has one, so
            // the settings link shows only when the image inherits (S5).
            html = '<tr><td colspan="7" class="text-muted">'
                + $.escapeHtml(i18n.empty || '')
                + (genOff && genInherits ? '<br/><a href="?node=about&sub=settings&search='
                    + 'IMAGEARCHIVEGENERATIONS">' + $.escapeHtml(i18n.off || '')
                    + '</a>' : '')
                + (genOff && !genInherits ? '<br/>' + $.escapeHtml(i18n.offImage || '') : '')
                + '</td></tr>';
        }
        genTable.find('thead').html(genHead(i18n.generationHeadings));
        genTable.find('tbody').html(html);
        $.each(data.restores || [], function(i, r) {
            var newID = parseInt(r.imageID, 10) || 0;
            restores += '<tr><td>' + String(parseInt(r.generation, 10) || 0)
                + '</td><td>' + (newID ? '<a href="?node=image&sub=edit&id='
                    + newID + '">' + String(newID) + '</a>' : '')
                + '</td><td>' + genLabel(i18n.restoreStates, r.state)
                + '</td><td>' + genLabel(i18n.checked, r.checked)
                + '</td><td>' + $.escapeHtml(r.message || '')
                + '</td><td>' + $.escapeHtml(r.created || '')
                + '</td></tr>';
        });
        if (restores === '') {
            restores = '<tr><td colspan="6" class="text-muted">'
                + $.escapeHtml(i18n.noRestores || '') + '</td></tr>';
        }
        restoreTable.find('thead').html(genHead(i18n.restoreHeadings));
        restoreTable.find('tbody').html(restores);
    }

    // Deliberately not $.apiCall: that raises a toast on every answer, and
    // this load runs each time the tab opens. Only the newest answer draws.
    // NOT "id", for the reason the boot PIN request gives above.
    function loadGenerations() {
        var mySeq = ++genSeq;
        $.ajax({
            type: 'POST',
            url: '../management/index.php?node=' + Common.node + '&sub=generations',
            data: {imageid: Common.id},
            dataType: 'json',
            success: function(data) {
                if (mySeq === genSeq) {
                    renderGenerations(data || {});
                }
            },
            error: function() {
                if (mySeq !== genSeq) {
                    return;
                }
                genTable.find('tbody').html(
                    '<tr><td colspan="7" class="text-danger">'
                    + $.escapeHtml(genI18n.loadFail || '') + '</td></tr>'
                );
            }
        });
    }

    // Restore, Delete, Protect and the label save post through $.apiCall,
    // which shows the server's answer as a toast. The table redraws after
    // any answer: a refusal (409) usually means the row changed state under
    // the page. extra carries the update's own field (protected or label).
    function generationAction(sub, btn, extra) {
        var gen = parseInt(btn.data('generation'), 10) || 0;
        btn.prop('disabled', true);
        $.apiCall(
            'post',
            '../management/index.php?node=' + Common.node + '&sub=' + sub,
            $.extend({imageid: Common.id, generation: gen}, extra || {}),
            function() {
                loadGenerations();
            }
        );
    }

    if (genTable.length) {
        genTab.on('shown.bs.tab', loadGenerations);
        // Restore asks first, and names the free space it needs on the
        // storage node when the manifest gives the size (S6).
        genTable.on('click', '.image-generation-restore', function(e) {
            e.preventDefault();
            var btn = $(this),
                gen = parseInt(btn.data('generation'), 10) || 0,
                size = String(btn.attr('data-restore-size') || ''),
                text = size === ''
                    ? String(genI18n.confirmRestoreNoSize || '')
                    : String(genI18n.confirmRestore || '').replace('{size}', size);
            if (!window.confirm(text.replace('{generation}', gen))) {
                return;
            }
            generationAction('restoregeneration', btn);
        });
        genTable.on('click', '.image-generation-protect', function(e) {
            e.preventDefault();
            var btn = $(this);
            generationAction('updategeneration', btn, {
                protected: String(btn.data('protect')) === '1' ? '1' : '0'
            });
        });
        genTable.on('click', '.image-generation-label-save', function(e) {
            e.preventDefault();
            var btn = $(this);
            generationAction('updategeneration', btn, {
                label: btn.closest('td').find('.image-generation-label').val()
            });
        });
        genTable.on('click', '.image-generation-delete', function(e) {
            e.preventDefault();
            var gen = parseInt($(this).data('generation'), 10) || 0;
            if (!window.confirm(
                String(genI18n.confirmDelete || '').replace('{generation}', gen)
            )) {
                return;
            }
            generationAction('deletegeneration', $(this));
        });
        // A link to #image-generations opens the tab, which loads it. A tab
        // already open fires no shown event, so it loads here.
        if (window.location.hash === '#image-generations') {
            if ($('#image-generations').hasClass('active')) {
                loadGenerations();
            } else {
                genTab.tab('show');
            }
        }
    }

    // ---------------------------------------------------------------
    // CHANGE ENGINE, PROGRESS (#3643). While FOG deletes the files of the
    // image, PHP draws a card in place of the button and the modal. This
    // draws it again, from the answers of enginestatus. The page is loaded
    // again when the change is done or canceled.
    var engineJobCard = document.querySelector('#image-engine-job'),
        engineJob = $('#image-engine-job'),
        engineJobI18n = engineJob.data('i18n') || {},
        engineJobCancel = $('#image-engine-job-cancel'),
        engineJobRetry = $('#image-engine-job-retry'),
        // Can files be gone? The question of Cancel says so.
        engineJobStarted = String(engineJob.data('started')) === '1',
        // The calls with no answer yet.
        engineJobOpen = 0,
        engineJobTimer = null;

    // Is the card of this page still there? Another image page has its own.
    function engineJobShown() {
        return engineJobCard !== null && document.querySelector('#image-engine-job') === engineJobCard;
    }

    function engineJobDraw(answer) {
        var job = answer.job;
        // Such an answer says nothing about the job.
        if (!job) {
            return;
        }
        engineJobStarted = !!job.started;
        engineJob.toggleClass('alert-danger', !!job.needsHelp).toggleClass('alert-warning', !job.needsHelp);
        $('#image-engine-job-title').text(
            engineFill(engineJobI18n.title, {from: answer.fromName, to: answer.toName})
        );
        $('#image-engine-job-step').text((engineJobI18n.steps || {})[job.state] || '');
        $('#image-engine-job-message').text(job.message || '');
        $('#image-engine-job-by').text(
            answer.created ? engineFill(engineJobI18n.by, {user: job.createdBy, time: answer.created}) : ''
        );
        $('#image-engine-job-updated').text(
            answer.updated ? engineFill(engineJobI18n.updated, {time: answer.updated}) : ''
        );
        engineJobRetry.toggleClass('d-none', !job.canRetry);
    }

    function engineJobReload() {
        // Or the next poll would start the load again.
        clearInterval(engineJobTimer);
        window.location.reload();
    }

    // ended() runs after each answer, also one that is not drawn.
    function engineJobCall(call, sub, done, ended) {
        engineJobOpen++;
        engineCall(call, sub, {}, function(answer, stale) {
            engineJobOpen--;
            ended();
            if (!stale && engineJobShown()) {
                done(answer);
            }
        }, function() {
            engineJobOpen--;
            ended();
        });
    }

    function engineJobPoll() {
        // Its answer can reload the window, and the user just left this page.
        if (!engineJobShown() || engineJobOpen > 0 || $.pageLoading()) {
            return;
        }
        engineJobCall(engineQuiet, 'enginestatus', function(answer) {
            if (answer.job === null) {
                engineJobReload();
            } else {
                engineJobDraw(answer);
            }
        }, $.noop);
    }

    // A click on Retry or Cancel. $.apiCall shows the answer as a toast.
    function engineJobPost(sub, done) {
        var buttons = engineJobRetry.add(engineJobCancel);
        buttons.prop('disabled', true);
        engineJobCall($.apiCall, sub, done, function() {
            buttons.prop('disabled', false);
        });
    }

    engineJobRetry.on('click', function(e) {
        e.preventDefault();
        if (window.confirm(engineJobI18n.retry)) {
            engineJobPost('retryengine', engineJobDraw);
        }
    });
    engineJobCancel.on('click', function(e) {
        e.preventDefault();
        if (window.confirm(engineJobStarted ? engineJobI18n.cancelStarted : engineJobI18n.cancel)) {
            engineJobPost('cancelengine', function() {
                // Not engineJobReload(): a cancel answers with a message (#3922).
                clearInterval(engineJobTimer);
                $.reloadKeepingToasts();
            });
        }
    });
    if (engineJobCard) {
        // An interval, because doPageLoad() clears those when the new page is here.
        engineJobTimer = setInterval(engineJobPoll, 10000);
    }

    if (Common.search && Common.search.length > 0) {
        if (hasStoragegroups) {
            imageStoragegroupsTable.search(Common.search).draw();
        }
        imageHostsTable.search(Common.search).draw();
    }
})(jQuery);
