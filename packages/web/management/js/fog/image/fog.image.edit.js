(function($) {
    $('#image-scripts-form').on('submit', function(e) {
        e.preventDefault();
        var form = $(this);
        var rows = [];
        form.find('[data-script]').each(function() {
            var row = $(this);
            var position = Number(row.find('input[type=number]').val());
            if (position > 0) {
                rows.push({
                    ownerGroupId: Number(row.attr('data-owner')),
                    scriptName: row.attr('data-script'),
                    position: position,
                    enabled: row.find('input[type=checkbox]').prop('checked')
                });
            }
        });
        var button = form.find('button[type=submit]').prop('disabled', true);
        $.post(form.attr('action'), {
            assignments: JSON.stringify(rows),
            revision: form.find('[name=revision]').val(),
            _csrf: form.find('[name=_csrf]').val()
        }).done(function(response) {
            if (response && response.error) {
                form.find('[role=status]').text($.apiErrorText(response));
                return;
            }
            $.notifyFromAPI(response);
            // The reload opens the tab that the address names.
            history.replaceState(history.state, '', '#image-scripts');
            $.reloadKeepingToasts();
        }).fail(function(xhr) {
            form.find('[role=status]').text($.apiErrorText(xhr.responseJSON || {}) || xhr.statusText);
        }).always(function() {
            button.prop('disabled', false);
        });
    });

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
            single: {
                field: 'primary',
                button: '#image-storagegroup-primary-send',
                flag: 'confirmprimary',
                value: 'primary',
                ask: $.singleDialog('#image-primary-modal'),
                lockTitle: $('#image-storagegroup-primary-send').attr('data-locked-title'),
                note: '#image-note-primary'
            },
            afterCommit: newestCopyUpdate
        });

    // The Newest Copy card shows while another group than the primary one holds
    // the newest copy (#2961). The server writes the badge and the texts of the
    // two dialogs. It sends `stuck` when the landing was never confirmed, to a
    // user who may act on it. The group rides on the dialogs.
    function newestCopyUpdate() {
        Pace.ignore(function() {
            $.get('../management/index.php?node=' + Common.node
                + '&sub=getImagePrimaryStoragegroups&id=' + Common.id, function(data) {
                var card = $('#image-newest-card');
                $('#image-storagegroup-newest').text(data.newest);
                card.toggleClass('d-none', !data.newest)
                    .find('.card-footer').toggleClass('d-none', !data.stuck);
                if (data.stuck) {
                    $('#image-newest-confirm-modal-text').text(data.stuck.confirmText);
                    $('#image-newest-primary-modal-text').text(data.stuck.primaryText);
                    $('#image-newest-confirm-modal, #image-newest-primary-modal')
                        .data('groupid', data.stuck.group);
                }
            }, 'json');
        });
    }
    if (hasStoragegroups) {
        newestCopyUpdate();
    }

    $('#image-newest-confirm-open').on('click', function(e) {
        e.preventDefault();
        $('#image-newest-confirm-modal').modal('show');
    });
    $('#image-newest-primary-open').on('click', function(e) {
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
                newestCopyUpdate();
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
    // INTEGRITY TAB (#2429, #4224). The rows come from getIntegrityList, and
    // the text from PHP in a data attribute. There is no polling: the service
    // answers on its own schedule, and Refresh shows the result.
    var integrityTable = $('#image-integrity-table'),
        integrityI18n = integrityTable.data('i18n') || {},
        integrityVerify = $('#image-verify'),
        integrityGrid = null,
        // Does the post of Verify Image still run?
        integrityPosting = false,
        // Did the last answer say that the image has no storage node?
        integrityNone = false,
        // The rows of a post that ended after the last list request started.
        // That request is older, so its answer does not replace them.
        integrityPosted = null;

    function integrityState(r) {
        return (integrityI18n.states || {})[r.state] || r.state;
    }

    function integrityBadge(color, text) {
        return '<span class="badge text-bg-' + $.escapeHtml(color) + '">'
            + $.escapeHtml(text) + '</span>';
    }

    // What is wrong with one file.
    function integrityProblem(f) {
        return (integrityI18n.problems || {})[f.problem] || f.problem;
    }

    function integrityFailureCount(r) {
        if (!r.failureCount) {
            return integrityI18n.noFailures || '';
        }
        return String((r.failureCount === 1
            ? integrityI18n.failureCountOne : integrityI18n.failureCount) || '')
            .replace('{count}', r.failureCount);
    }

    function integrityFailures(r) {
        var html = '';
        if (!r.failureCount) {
            return $.escapeHtml(integrityFailureCount(r));
        }
        $.each(r.failures || [], function(i, f) {
            html += '<li><span class="text-muted">'
                + $.escapeHtml(integrityProblem(f))
                + '</span> <code>' + $.escapeHtml(f.path) + '</code></li>';
        });
        if (r.failureCount > (r.failures || []).length) {
            html += '<li class="text-muted">'
                + $.escapeHtml(String(integrityI18n.failureCapped || '')
                    .replace('{shown}', r.failures.length)
                    .replace('{count}', r.failureCount))
                + '</li>';
        }
        return '<details><summary>' + $.escapeHtml(integrityFailureCount(r))
            + '</summary><ul class="mb-0">' + html + '</ul></details>';
    }

    function integrityGeneration(r) {
        return r.generation + (r.state === 'stale' ? ' / ' + r.imageGeneration : '');
    }

    // A column. text(r) is what the cell says, show(r) its markup, and sort(r)
    // the sort value. The filter value is escaped too: DataTables decodes a
    // value with a "&" as HTML before it searches.
    function integrityColumn(field, opts) {
        return {
            data: field,
            type: opts.type || 'string',
            // The filter value is text, also where the cell sorts by a number.
            searchBuilderType: 'string',
            render: function(value, type, r) {
                if (type === 'sort' || type === 'type') {
                    return opts.sort ? opts.sort(r) : opts.text(r);
                }
                return type === 'display' && opts.show ? opts.show(r) : $.escapeHtml(opts.text(r));
            }
        };
    }

    // A date sorts by the stored value. "Never" is '', before each date.
    function integrityDate(field) {
        return integrityColumn(field, {
            text: function(r) {
                return r[field + '__display'] || r[field] || integrityI18n.never || '';
            },
            sort: function(r) {
                return r[field] || '';
            }
        });
    }

    function integritySyncButton() {
        integrityVerify.prop('disabled', integrityPosting || integrityNone);
    }

    // What the table says when it has no row: a key of the text. Only "none"
    // is an answer, and only then there is nothing to verify.
    function integritySays(settings, key) {
        settings.oLanguage.sEmptyTable = $.escapeHtml(integrityI18n[key]);
        integrityNone = key === 'none';
        integritySyncButton();
    }

    // The same for the rows of an answer. With rows the text does not show, so
    // it is already the one for the next load, which empties the table.
    function integrityAnswered(settings, rows) {
        integritySays(settings, rows.length ? 'loading' : 'none');
    }

    // The widths are fixed after the first draw. Measure again, so that a new
    // value does not break inside a word. The opening of the tab does this for
    // a table that is hidden now.
    function integrityFit() {
        if (integrityTable.is(':visible')) {
            fogReleaseColWidths(integrityTable[0]);
            new $.fn.dataTable.Api(integrityTable).columns.adjust();
        }
    }

    if (integrityTable.length) {
        // Bound first: an answer can come while DataTables starts.
        integrityTable.on('preXhr.dt', function(e, settings) {
            integrityPosted = null;
            integritySays(settings, 'loading');
            new $.fn.dataTable.Api(settings).draw(false);
        }).on('xhr.dt', function(e, settings, answer, jqXHR) {
            var api = new $.fn.dataTable.Api(settings);
            // A newer load stopped this one.
            if (jqXHR.statusText === 'abort') {
                return;
            }
            if (!answer || !answer.data) {
                // DataTables shows the reason.
                if (!integrityPosted) {
                    integritySays(settings, 'loadFail');
                    api.clear().draw();
                }
                return;
            }
            answer.data = integrityPosted || answer.data;
            integrityAnswered(settings, answer.data);
            // The first load adds its rows to the rows of a post.
            api.clear().one('draw.dt', integrityFit);
        });
        integrityGrid = integrityTable.registerTable(null, {
            order: [],
            rowId: 'nodeID',
            select: false,
            // State and Problems can have more than one line, and infinite
            // scroll cuts each cell to one.
            responsive: false,
            scroller: false,
            language: {loadingRecords: $.escapeHtml(integrityI18n.loading)},
            processing: true,
            serverSide: false,
            ajax: {
                url: '../management/index.php?node=' + Common.node
                    + '&sub=getIntegrityList&id=' + Common.id,
                type: 'get'
            },
            columns: [
                integrityColumn('node', {
                    text: function(r) {
                        return r.node
                            + (r.master ? '' : ' (' + integrityI18n.replica + ')')
                            + (r.enabled ? '' : ' ' + integrityI18n.disabled);
                    },
                    show: function(r) {
                        return $.escapeHtml(r.node)
                            + (r.master ? '' : ' <span class="text-muted small">('
                                + $.escapeHtml(integrityI18n.replica) + ')</span>')
                            + (r.enabled ? '' : ' ' + integrityBadge('secondary', integrityI18n.disabled));
                    },
                    sort: function(r) { return r.node; }
                }),
                integrityColumn('group', {
                    text: function(r) {
                        return r.group + (r.primary ? ' ' + integrityI18n.primary : '');
                    },
                    show: function(r) {
                        return $.escapeHtml(r.group)
                            + (r.primary ? ' ' + integrityBadge('secondary', integrityI18n.primary) : '');
                    },
                    sort: function(r) { return r.group; }
                }),
                integrityColumn('state', {
                    text: integrityState,
                    show: function(r) {
                        return integrityBadge((integrityI18n.colors || {})[r.state] || 'secondary', integrityState(r))
                            + (r.message ? '<div class="small text-muted">'
                                + $.escapeHtml(r.message) + '</div>' : '')
                            + (r.wait ? '<div class="small text-muted">'
                                + $.escapeHtml(r.wait) + '</div>' : '');
                    }
                }),
                integrityColumn('generation', {
                    type: 'num',
                    text: integrityGeneration,
                    show: function(r) {
                        if (r.state !== 'stale') {
                            return $.escapeHtml(integrityGeneration(r));
                        }
                        return '<span title="' + $.escapeHtml(
                            String(integrityI18n.staleGeneration || '')
                                .replace('{checked}', r.generation)
                                .replace('{current}', r.imageGeneration)
                        ) + '">' + $.escapeHtml(integrityGeneration(r)) + '</span>';
                    },
                    sort: function(r) { return r.generation; }
                }),
                integrityDate('lastAttempt'),
                integrityDate('lastSuccess'),
                // When the oldest file of the copy was last read in full.
                integrityDate('readAt'),
                integrityColumn('duration', {
                    type: 'num',
                    // A pass under one second records 0. Show it; only a node
                    // never checked has no duration.
                    text: function(r) {
                        return r.lastAttempt ? String(r.duration || 0) + ' ' + integrityI18n.seconds : '';
                    },
                    sort: function(r) { return r.lastAttempt ? r.duration || 0 : -1; }
                }),
                integrityColumn('failureCount', {
                    type: 'num',
                    text: function(r) {
                        return [integrityFailureCount(r)].concat($.map(r.failures || [], function(f) {
                            return integrityProblem(f) + ' ' + f.path;
                        })).join(' ');
                    },
                    show: integrityFailures,
                    sort: function(r) { return r.failureCount; }
                })
            ]
        });
    }

    // The Storage Node Overview's Integrity badge links here with
    // #image-integrity, so open this tab when the page loads with that hash.
    if (window.location.hash === '#image-integrity') {
        $('a[data-bs-toggle="tab"][href="#image-integrity"]').tab('show');
    }

    // Verify Image asks the service; it hashes nothing here. The answer
    // carries the rows, now Pending, for the table.
    integrityVerify.on('click', function(e) {
        e.preventDefault();
        integrityPosting = true;
        integritySyncButton();
        // NOT "id", for the reason the boot PIN request gives above.
        $.apiCall(
            'post',
            '../management/index.php?node=' + Common.node + '&sub=verifyimage',
            {imageid: Common.id},
            function(err, data) {
                var settings = integrityGrid.settings()[0];
                integrityPosting = false;
                integritySyncButton();
                // Before the saved layout is here, the list is not asked yet,
                // and its answer will have these rows.
                if (err || !data || !data.rows || !settings.bInitialised) {
                    return;
                }
                integrityPosted = data.rows;
                integrityAnswered(settings, data.rows);
                // The page, the search and the sort stay.
                integrityGrid.clear().rows.add(data.rows).draw(false);
                integrityFit();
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
                        wimError(answer.error && $.apiErrorText(answer) || '');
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
                    engineShow({error: (answer && $.apiErrorText(answer)) || engineI18n.failed});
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
    // MOVE IMAGE (#3128). The server gives every text of the card. It is drawn
    // from the answer of each request, and asked for again while FOG works.
    var move = $('#image-move-panel'),
        moveList = $('#image-move-places'),
        moveTarget = $('#image-move-target'),
        moveStart = $('#image-move-start'),
        moveCancel = $('#image-move-cancel'),
        moveRetry = $('#image-move-retry'),
        // The nodes and the pools that the card shows.
        movePlaces = move.attr('data-places'),
        // Until the first answer, no button works, and the card asks again.
        moveAnswer = {isActive: true, isRunning: true},
        // The requests with no answer yet, and the number of the newest one.
        moveOpen = 0,
        moveSeq = 0,
        // Does a start, a cancel or a retry have no answer yet?
        moveBusy = false,
        moveTimer = null;

    // Is the card of this page still there? Another image page has its own.
    function moveShown() {
        return document.body.contains(move[0]);
    }
    function moveUpdate() {
        moveStart.prop('disabled', moveBusy || moveAnswer.isActive || !moveTarget.val());
        moveCancel.prop('disabled', moveBusy || !moveAnswer.canCancel);
        moveRetry.prop('disabled', moveBusy || !moveAnswer.canRetry);
    }
    // The move goes on while the dialog is open. When a cancel then means
    // something else, or can leave other folders, ask again. The server checks
    // the same for a change that this page did not see.
    function moveAskCancel() {
        var shown = moveAnswer.shown;
        bootbox.confirm({
            // The name of a folder can be longer than the box.
            message: '<div class="text-break">' + moveAnswer.confirm + '</div>',
            // The color of the button is the one of the dialog.
            className: 'modal-danger',
            buttons: {
                // Not "Cancel": the question is whether to cancel.
                cancel: {label: moveAnswer.close, className: 'btn-outline-secondary float-start'},
                confirm: {label: moveAnswer.cancel, className: 'btn-danger'}
            },
            callback: function(ok) {
                if (!ok || !moveShown() || !moveAnswer.shown) {
                    return;
                }
                if (moveAnswer.shown === shown) {
                    moveCall($.apiCall, 'cancelmove', {shown: shown});
                } else {
                    moveAskCancel();
                }
            }
        });
    }
    function moveDrawPlaces() {
        var old = moveList.find('table[data-fog-list]'),
            chosen = moveTarget.val();
        if (!moveShown() || moveAnswer.placesKey === movePlaces) {
            return;
        }
        if (old.length && $.fn.dataTable.isDataTable(old[0])) {
            // destroy() throws while the saved layout of the table still loads.
            if (!old.DataTable().ready()) {
                old.off('init.dt.move').one('init.dt.move', function() {
                    setTimeout(moveDrawPlaces, 0);
                });
                return;
            }
            old.DataTable().destroy();
        }
        movePlaces = moveAnswer.placesKey;
        moveList.html(moveAnswer.places);
        fogStartLists(moveList);
        // A pool that is not there any more leaves nothing chosen.
        moveTarget.html(moveAnswer.options).val(chosen);
        moveUpdate();
    }
    function moveDraw(answer) {
        moveAnswer = answer;
        $('#image-move-job').toggleClass('d-none', !answer.isActive)
            .toggleClass('alert-danger', answer.needsHelp).toggleClass('alert-warning', !answer.needsHelp);
        $('#image-move-step').text(answer.step);
        $('#image-move-message').text(answer.message);
        $('#image-move-by').text(answer.by);
        $('#image-move-updated').text(answer.updated);
        moveCancel.text(answer.cancel).toggleClass('d-none', !answer.isActive);
        moveRetry.toggleClass('d-none', !answer.canRetry);
        $('#image-move-kept').text(answer.kept).toggleClass('d-none', !answer.kept);
        // It names the folders to look at, so it stays until the user leaves.
        if (answer.canceled) {
            $('#image-move-canceled').text(answer.canceled).removeClass('d-none');
        }
        moveDrawPlaces();
    }
    function moveCall(call, sub, values) {
        var isChange = call === $.apiCall,
            mine = ++moveSeq;
        moveOpen++;
        moveBusy = moveBusy || isChange;
        moveUpdate();
        call('post', '../management/index.php?node=image&sub=' + sub, $.extend({imageid: Common.id}, values), function(err, answer) {
            moveOpen--;
            moveBusy = moveBusy && !isChange;
            if (!moveShown()) {
                return;
            }
            if (!err && answer) {
                // An answer from before a click says nothing about now.
                if (mine === moveSeq) {
                    moveDraw(answer);
                }
            } else if (isChange) {
                // Refused: another user can have changed the move.
                moveCall(engineQuiet, 'currentmovestatus', {});
            }
            moveUpdate();
        });
    }
    function movePoll() {
        if (!moveShown()) {
            clearInterval(moveTimer);
        } else if (moveAnswer.isRunning && !moveOpen && !$.pageLoading()) {
            moveCall(engineQuiet, 'currentmovestatus', {});
        }
    }
    if (move.length) {
        moveTarget.on('change', moveUpdate);
        moveStart.on('click', function() {
            var pair = moveTarget.val().split(':');
            moveCall($.apiCall, 'movecurrent', {nodeid: pair[0], poolid: pair[1]});
        });
        moveCancel.on('click', moveAskCancel);
        moveRetry.on('click', function() {
            moveCall($.apiCall, 'retrymove', {shown: moveAnswer.shown});
        });
        moveCall(engineQuiet, 'currentmovestatus', {});
        // An interval, because doPageLoad() clears those when the new page is here.
        moveTimer = setInterval(movePoll, 5000);
    }

    // ---------------------------------------------------------------
    // GENERATIONS TAB (#2331, S4). Both tables load from the generations sub
    // when the tab opens, and again after an action. The text and the
    // permission flags come from PHP in data attributes. There is no polling:
    // the service works a request on its own schedule, and opening the tab
    // again shows the result.
    var genTable = $('#image-generations-table'),
        genI18n = genTable.data('i18n') || {},
        genOff = String(genTable.data('history-off')) === '1',
        genInherits = String(genTable.data('inherits')) === '1',
        genTab = $('a[data-bs-toggle="tab"][href="#image-generations"]'),
        genDeleteModal = '#image-generation-delete-modal',
        genRestoreModal = $('#image-generation-restore-modal'),
        genLabelModal = $('#image-generation-label-modal'),
        genDeleteBtn = $('#image-generation-delete'),
        genRestoreBtn = $('#image-generation-restore'),
        genRestoreHint = genRestoreBtn.attr('data-hint'),
        genProtectBtn = $('#image-generation-protect'),
        genUnprotectBtn = $('#image-generation-unprotect'),
        genLabelBtn = $('#image-generation-label'),
        genLabelText = $('#image-generation-label-text'),
        // The buttons that post from the three dialogs. A run turns them off, and
        // the next opening of a dialog turns them on: a dialog that fades out can
        // still get a click.
        genCommits = $('#image-generation-delete-confirm, #image-generation-restore-confirm, '
            + '#image-generation-label-confirm'),
        // The two DataTables. The first opening of the tab makes them.
        genGrid = null,
        restoreGrid = null,
        // The generation that the open Restore or Edit label dialog is about.
        genAsked = 0,
        // The last run of posts, and whether it still runs.
        genRun = null,
        genBusy = false;

    // A label from one of the i18n maps; an unknown key shows as itself.
    function genLabel(map) {
        return function(key) {
            return (map || {})[key] || key || '';
        };
    }

    // A column of plain text. opts: text(value, row) gives what the cell says,
    // sort is the key of the row that holds the sort value, and type is the
    // DataTables type.
    function genColumn(field, opts) {
        opts = $.extend({type: 'string'}, opts);
        return {
            data: field,
            type: opts.type,
            render: function(value, type, row) {
                if (opts.sort && (type === 'sort' || type === 'type')) {
                    return row[opts.sort];
                }
                var text = opts.text ? opts.text(value, row) : value;
                return type === 'display' ? $.escapeHtml(text) : text;
            }
        };
    }

    // A pending or a deleting generation allows no action.
    function genSettled(row) {
        return row.state !== 'pending' && row.state !== 'deleting';
    }

    // The ticked generations. With a test, only the ones that pass it.
    function genTicked(test) {
        return genGrid.rows(function(i, row) {
            return !test || test(row);
        }, {selected: true}).data().toArray();
    }
    function genIsProtected(row) {
        return !!row.protected;
    }
    function genIsOpen(row) {
        return !row.protected;
    }
    function genNumbers(rows) {
        return $.map(rows, function(row) {
            return row.generation;
        });
    }

    function genSyncButtons() {
        var rows = genTicked(),
            one = rows.length === 1 ? rows[0] : null,
            locked = rows.filter(genIsProtected).length;
        genDeleteBtn.prop('disabled', genBusy || !rows.length || locked > 0)
            .attr('data-hint', locked ? genI18n.deleteProtected : null);
        genRestoreBtn.prop('disabled', genBusy || !one || one.state !== 'archived')
            .attr('data-hint', one && one.state === 'broken' ? genI18n.restoreBroken : genRestoreHint);
        genProtectBtn.prop('disabled', genBusy || locked === rows.length);
        genUnprotectBtn.prop('disabled', genBusy || !locked);
        genLabelBtn.prop('disabled', genBusy || !one);
        if (genBusy) {
            genCommits.prop('disabled', true);
        }
        fogSyncActionBox(genGrid);
    }

    // Makes one of the two tables. key is its list in the answer.
    function genRegister(table, key, empty, onSelect, opts) {
        // Bound first: an answer can come while DataTables starts.
        table.on('xhr.dt', function(e, settings, answer, jqXHR) {
            // A newer load stopped this one.
            if (jqXHR.statusText === 'abort') {
                return;
            }
            settings.oLanguage.sEmptyTable = answer ? empty : $.escapeHtml(genI18n.loadFail);
            if (!answer) {
                // Old rows can be wrong now. DataTables shows the reason.
                new $.fn.dataTable.Api(settings).clear().draw();
            }
        });
        return table.registerTable(onSelect, $.extend({
            order: [],
            language: {emptyTable: empty},
            processing: true,
            serverSide: false,
            ajax: {
                url: '../management/index.php?node=' + Common.node + '&sub=generations',
                type: 'POST',
                // NOT "id", for the reason the boot PIN request gives above.
                data: {imageid: Common.id},
                dataSrc: key
            }
        }, opts));
    }

    function genMakeTables() {
        // The note follows the image: its own number when it has one, so the
        // settings link shows only when the image inherits (S5).
        var empty = $.escapeHtml(genI18n.empty);
        if (genOff && genInherits) {
            empty += '<br/><a href="?node=about&sub=settings&search=IMAGEARCHIVEGENERATIONS">'
                + $.escapeHtml(genI18n.off) + '</a>';
        } else if (genOff) {
            empty += '<br/>' + $.escapeHtml(genI18n.offImage);
        }
        genGrid = genRegister(genTable, 'generations', empty, genSyncButtons, {
            rowId: 'generation',
            select: ['can-restore', 'can-delete', 'can-edit'].some(function(flag) {
                return String(genTable.data(flag)) === '1';
            }) ? undefined : false,
            columns: [
                genColumn('generation', {type: 'num'}),
                {
                    data: 'state',
                    type: 'string',
                    render: function(state, type, row) {
                        var label = genLabel(genI18n.states)(state),
                            badge = row.protected ? genI18n.protectedBadge : '';
                        if (type !== 'display') {
                            return $.trim(label + ' ' + badge);
                        }
                        return $.escapeHtml(label) + (badge
                            ? ' <span class="badge text-bg-secondary">' + $.escapeHtml(badge) + '</span>'
                            : '');
                    }
                },
                genColumn('size', {type: 'num', sort: 'bytes', text: function(size, row) {
                    // A pending generation is not chunked yet: no size.
                    return row.state === 'pending' ? '' : size;
                }}),
                genColumn('checked', {text: genLabel(genI18n.checked)}),
                genColumn('created', {sort: 'createdSort'}),
                genColumn('label')
            ]
        });
        // Select All and a load that ticks the same rows again do not ask
        // whether a row allows an action.
        genGrid.on('select.dt', function() {
            genGrid.rows(function(i, row) {
                return !genSettled(row);
            }, {selected: true}).deselect();
        });
        // A message can have more than one line, and infinite scroll cuts each
        // cell to one.
        restoreGrid = genRegister($('#image-restores-table'), 'restores', $.escapeHtml(genI18n.noRestores), null, {
            select: false,
            responsive: false,
            scroller: false,
            columns: [
                genColumn('generation', {type: 'num'}),
                {
                    data: 'imageID',
                    type: 'num',
                    render: function(id, type) {
                        id = parseInt(id, 10) || 0;
                        if (type !== 'display') {
                            return id;
                        }
                        return id ? '<a href="?node=image&sub=edit&id=' + id + '">' + id + '</a>' : '';
                    }
                },
                genColumn('state', {text: genLabel(genI18n.restoreStates)}),
                genColumn('checked', {text: genLabel(genI18n.checked)}),
                genColumn('message'),
                genColumn('created', {sort: 'createdSort'})
            ]
        });
    }

    function loadGenerations() {
        if (!genGrid) {
            genMakeTables();
            return;
        }
        $.each([genGrid, restoreGrid], function(i, grid) {
            // The first load is still to come: the saved layout is not here yet.
            if (!grid.settings()[0].bInitialised) {
                return;
            }
            // A load that did not end yet would tick its own rows again.
            grid.off('draw.dt.dtSelect');
            // The page number, the search text and the ticks stay.
            grid.ajax.reload(function() {
                // The widths are fixed after the first draw. Measure again, so
                // that a new value does not break inside a word.
                fogReleaseColWidths(grid.table().node());
                grid.columns.adjust();
            }, false);
        });
    }

    // Posts the generations to a sub, one after the other. fields is what each
    // post has besides the generation. done(refused) runs at the end.
    function genPost(sub, generations, fields, done) {
        // Read now: another page can load during the run, with its own ID.
        var body = $.extend({imageid: Common.id}, fields),
            changed = [];
        genBusy = true;
        genSyncButtons();
        genRun = $.postInTurn(
            '../management/index.php?node=' + Common.node + '&sub=' + sub,
            generations,
            function(generation) {
                return $.extend({generation: generation}, body);
            },
            function(generation, reason) {
                if (reason === '') {
                    changed.push(generation);
                }
            },
            function(refused) {
                // Null: no message of the server gave a reason.
                if (refused.some(function(item) { return item.reason === null; })) {
                    $.notify(genTable.closest('.card').find('.card-title').text(), genI18n.noAnswer, 'error');
                }
                genBusy = false;
                // A row that did not change keeps its tick, for another try.
                genGrid.rows(function(i, row) {
                    return generations.indexOf(row.generation) === -1
                        || changed.indexOf(row.generation) !== -1;
                }, {selected: true}).deselect();
                genSyncButtons();
                loadGenerations();
                done(refused);
            }
        );
    }

    if (genTable.length) {
        genTab.on('shown.bs.tab', loadGenerations);
        genDeleteBtn.on('click', function() {
            var generations = genNumbers(genTicked()),
                started = false;
            $('#image-generation-delete-question').text(
                generations.length === 1
                    ? genI18n.confirmDelete.replace('{generation}', generations[0])
                    : genI18n.confirmDeleteMany.replace('{numbers}', generations.join(', '))
            );
            $.confirmDelete(generations.length, function(closed) {
                // Null is the click on Delete. It also calls when the dialog closes.
                if (closed !== null) {
                    return;
                }
                // $.confirmDelete() turned every button of the dialog off. Cancel
                // stops the run, and with the focus in the dialog Esc does too.
                $('#image-generation-delete-cancel').prop('disabled', false).trigger('focus');
                // One run for each opening: $.confirmDelete() turns Delete on
                // again when the dialog has faded in.
                if (started) {
                    return;
                }
                started = true;
                genPost('deletegeneration', generations, {}, function() {
                    $.finishConfirmDelete(genDeleteModal);
                });
            }, {
                modal: genDeleteModal,
                confirmSel: '#image-generation-delete-confirm'
            });
        });
        // On the tab, so that it runs after the handler of $.confirmDelete().
        $('#image-generations').on('shown.bs.modal', genDeleteModal, genSyncButtons);
        $(genDeleteModal).on('hide.bs.modal', function() {
            if (genRun) {
                genRun.stop();
            }
        });
        // Restore asks first, and names the free space it needs on the
        // storage node when the manifest gives the size (S6).
        genRestoreBtn.on('click', function() {
            var row = genTicked()[0];
            genAsked = row.generation;
            $('#image-generation-restore-question').text(
                (row.restoreSize
                    ? genI18n.confirmRestore.replace('{size}', row.restoreSize)
                    : genI18n.confirmRestoreNoSize
                ).replace('{generation}', genAsked)
            );
            genCommits.prop('disabled', false);
            genRestoreModal.modal('show');
        });
        $('#image-generation-restore-confirm').on('click', function() {
            genPost('restoregeneration', [genAsked], {}, function() {
                $.hideModal(genRestoreModal);
            });
        });
        genProtectBtn.on('click', function() {
            genPost('updategeneration', genNumbers(genTicked(genIsOpen)), {protected: 1}, $.noop);
        });
        genUnprotectBtn.on('click', function() {
            genPost('updategeneration', genNumbers(genTicked(genIsProtected)), {protected: 0}, $.noop);
        });
        genLabelBtn.on('click', function() {
            var row = genTicked()[0];
            genAsked = row.generation;
            genLabelText.val(row.label);
            genCommits.prop('disabled', false);
            genLabelModal.modal('show');
        });
        $('#image-generation-label-confirm').on('click', function() {
            genPost('updategeneration', [genAsked], {label: genLabelText.val()}, function(refused) {
                // A refusal keeps the dialog and the typed text.
                if (refused.length) {
                    genCommits.prop('disabled', false);
                    return;
                }
                $.hideModal(genLabelModal);
            });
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
