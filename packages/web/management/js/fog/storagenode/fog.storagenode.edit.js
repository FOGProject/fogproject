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
        $('#node-key-reveal code').text(key);
        revealModal.off('hidden.bs.modal').on('hidden.bs.modal', function() {
            $('#node-key-reveal code').text('');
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
    // first report of the node. Remove is there for each saved key beside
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
    // Add and Remove post to the same tab of the page, and the table then loads
    // its rows again. The form is there only for a user with full access.
    function setupAddresses() {
        var form = $('#storagenode-addresses-form'),
            modal = $('#storagenode-address-add-modal'),
            send = $('#storagenode-address-add-send'),
            removeSelected = $('#storagenode-addresses-remove'),
            removeModal = '#storagenode-address-remove-modal',
            table = $('#storagenode-addresses-table').registerTable(function(selected) {
                removeSelected.prop('disabled', !selected.count());
            }, {
                columns: [
                    $.escapedColumn('address'),
                    $.escapedColumn('family'),
                    $.escapedColumn('interface')
                ],
                rowId: 'id',
                select: form.length ? undefined : false,
                processing: true,
                serverSide: false,
                ajax: {
                    url: pinBase + 'getAddressList&id=' + Common.id,
                    type: 'get'
                }
            });

        // Enter in a field clicks Add, which is the submit button of the form.
        form.on('submit', function(e) {
            e.preventDefault();
        });
        $('#storagenode-addresses-add').on('click', function() {
            form.find('input[type="text"]').val('');
            modal.modal('show');
        });
        send.on('click', function() {
            send.prop('disabled', true);
            form.processForm(function(err) {
                send.prop('disabled', false);
                // A refusal keeps the dialog and the typed text.
                if (err) {
                    return;
                }
                $.hideModal(modal);
                table.ajax.reload(null, false);
            });
        });
        removeSelected.on('click', function() {
            var ids = $.getSelectedIds(table);
            if (!ids.length) {
                return;
            }
            $.confirmDelete(ids.length, function(closed) {
                // Null is the click on Remove. It also calls when the dialog closes.
                if (closed) {
                    return;
                }
                $.apiCall('POST', form.attr('action'), {
                    addressaction: 'remove',
                    removeaddresses: ids
                }, function(err) {
                    $.finishConfirmDelete(removeModal);
                    if (!err) {
                        table.ajax.reload(null, false);
                    }
                });
            }, {
                modal: removeModal,
                confirmSel: '#storagenode-address-remove-confirm'
            });
        });
    }

    if ($('#storagenode-addresses-table').length) {
        setupAddresses();
    }

    // ----------------------------------------------------
    // SHARES TAB (#3818)
    // A button posts the rev that the page shows for each selected share, and
    // the server records the wish only while the share still has that rev. The
    // page reloads so the table shows the stored rows. The hash brings it back
    // to this tab, and the link on another record of the same machine has it
    // too.
    var sharesHash = '#storagenode-shares',
        poolsHash = '#storagenode-pools';

    function setupShares(buttons) {
        var busy = false,
            actions = $.registerRowActions($('#storagenodeSharesTable'), buttons.map(function() {
                var button = $(this);
                return {button: button, takes: isOther(button.attr('data-want')), hint: button.attr('data-none')};
            }).get(), function() {
                return busy;
            });

        // A share that has the wanted value already is not sent.
        function isOther(want) {
            return function(tr) {
                return $(tr).attr('data-now') !== want;
            };
        }

        buttons.on('click', function() {
            var button = $(this),
                want = button.attr('data-want'),
                shares = actions.rows(isOther(want)).nodes().toArray();
            busy = true;
            actions.sync();
            $.postForRows({
                url: pinBase + 'switchshare&id=' + Common.id,
                rows: shares,
                body: function(tr) {
                    return {share: $(tr).attr('data-share'), rev: $(tr).attr('data-rev'), want: want};
                },
                texts: button,
                name: function(tr) {
                    return $(tr).attr('data-share');
                },
                each: function(tr, reason) {
                    // For a page that stays.
                    if (reason === '') {
                        $(tr).attr('data-now', want);
                    }
                },
                done: function(refused, cut) {
                    busy = false;
                    actions.sync();
                    // With no answer from the server, a reload can lose the page.
                    if (!cut) {
                        reloadOnTab(sharesHash);
                    }
                }
            });
        });
    }

    // Only a user who may turn the shares on or off has the buttons.
    if ($('#storagenode-shares-off').length) {
        setupShares($('#storagenode-shares-off, #storagenode-shares-on'));
    }

    function reloadOnTab(hash) {
        history.replaceState(history.state, '', hash);
        $.reloadKeepingToasts();
    }

    // ----------------------------------------------------
    // STORAGE POOLS TAB (#3995)
    // The page has the rows with the state that was read last. For a user who
    // may edit the node, opening the tab asks for the state of now.
    var poolsCard = $('#storagenode-pools-card');

    // A click on a link ends every open request. The page stays when the next
    // one does not load, so the state must be right then too.
    function isAborted(jqXHR) {
        return !!jqXHR && jqXHR.statusText === 'abort';
    }

    // As $.apiCall, but with a toast for an error only: the tab and the modal
    // show the answer.
    function poolAsk(sub, data, cb) {
        $.ajax({
            type: 'POST',
            url: pinBase + sub + '&id=' + Common.id,
            cache: false,
            dataType: 'json',
            data: data,
            success: function(answer) {
                cb(null, answer);
            },
            error: function(jqXHR) {
                if (!isAborted(jqXHR)) {
                    $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
                }
                cb(jqXHR);
            }
        });
    }

    function setupPools() {
        var mayEdit = poolsCard.data('mayEdit') === 1,
            mayAll = poolsCard.data('mayAll') === 1,
            view = JSON.parse($('#storagenode-pools-view').text()),
            refresh = $('#storagenode-pools-refresh'),
            removeSelected = $('#storagenode-pools-remove'),
            editSelected = $('#storagenode-pools-edit'),
            columns = [
                {data: 'path'},
                {data: 'state'},
                numberColumn('space', 'freeBytes'),
                numberColumn('images', 'imageCount'),
                numberColumn('minFree', 'minFreeBytes'),
                {data: 'default'}
            ],
            reading = false,
            // True when a change asks for the rows while a request is open.
            readAgain = false,
            table;

        // A cell with HTML that sorts by a plain number of the row.
        function numberColumn(name, number) {
            return {
                data: name,
                // Without it DataTables sees the HTML, and sorts as text.
                type: 'html-num',
                render: function(html, type, row) {
                    return type === 'sort' ? row[number] : html;
                }
            };
        }

        table = $('#storagenode-pools-table').registerTable(function(selected) {
            var count = selected.count();
            removeSelected.prop('disabled', !count);
            editSelected.prop('disabled', count !== 1);
        }, {
            data: [],
            columns: columns,
            // The server gives the first order: the default pool first.
            order: [],
            responsive: false,
            // A cell has more than one line, and infinite scroll cuts it to one.
            scroller: false,
            select: mayEdit ? undefined : false,
            createdRow: function(tr, row) {
                if (mayEdit && row.id === null) {
                    tr.title = poolsCard.attr('data-no-record-hint');
                }
            }
        });
        // The own folder of the node can have no record: nothing to edit or
        // remove. A click and Select All leave it unselected.
        table.on('select.dt', function() {
            table.rows(function(index, row) {
                return row.id === null;
            }, {selected: true}).deselect();
        });

        function draw(next) {
            var ticked;
            view = next;
            // The saved layout is on its way: init.dt draws the last view.
            if (!table.settings()[0].bInitialised) {
                return;
            }
            ticked = table.rows({selected: true}).data().pluck('id').toArray();
            table.clear().rows.add(view.rows);
            if (ticked.length) {
                table.rows(function(index, row) {
                    return ticked.indexOf(row.id) !== -1;
                }).select();
            }
            $('#storagenode-pools-at').text(view.at);
            $('#storagenode-pools-commands').html(view.commands);
            table.draw(false);
        }
        table.on('init.dt', function() {
            draw(view);
        });

        // The server reads the node at most once a minute.
        function readStates() {
            if (!mayEdit || reading) {
                return;
            }
            reading = true;
            refresh.prop('disabled', true);
            poolAsk('poolstate', {}, function(err, answer) {
                reading = false;
                refresh.prop('disabled', false);
                if (readAgain) {
                    readAgain = false;
                    if (!isAborted(err)) {
                        readStates();
                    }
                }
                if (err || !answer || !answer.rows) {
                    // The rows stay. "Disabled" is from the database.
                    draw($.extend({}, view, {
                        at: '',
                        rows: $.map(view.rows, function(row) {
                            return row.key === 'disabled' ? row : $.extend({}, row, {state: view.unknown, space: '', freeBytes: null});
                        })
                    }));
                    return;
                }
                draw(answer);
            });
        }

        function reloadRows() {
            readAgain = reading;
            readStates();
        }

        draw(view);
        refresh.on('click', readStates);
        $('a[data-bs-toggle="tab"][href="' + poolsHash + '"]').on('shown.bs.tab', readStates);
        if (mayEdit) {
            setupPoolEdit(table, editSelected, reloadRows);
        }
        if (mayAll) {
            setupPoolAdd();
            setupPoolRemove(table, removeSelected, reloadRows);
        }
    }

    function setupPoolAdd() {
        var modal = $('#storagenode-pool-add-modal'),
            path = $('#poolpath'),
            minFree = $('#pooladdminfree'),
            unit = $('#pooladdunit'),
            shared = $('#poolshared'),
            check = $('#storagenode-pool-check'),
            add = $('#storagenode-pool-add'),
            facts = $('#storagenode-pool-facts'),
            passed = $('#storagenode-pool-passed'),
            problems = $('#storagenode-pool-problems'),
            command = $('#storagenode-pool-command'),
            sharedBox = $('#storagenode-pool-shared'),
            // What the last check of the text in the field said, null for none.
            checked = null,
            adding = false;

        function syncAdd() {
            add.prop('disabled', adding || !checked || !checked.passed
                || (checked.needsShared && !shared.prop('checked')));
        }

        function clearCheck() {
            checked = null;
            facts.addClass('d-none').find('[data-fact]').text('');
            passed.addClass('d-none');
            problems.empty();
            command.addClass('d-none').find('pre > code').text('');
            sharedBox.addClass('d-none');
            shared.prop('checked', false);
            syncAdd();
        }

        $('#storagenode-pools-add').on('click', function() {
            path.val('');
            minFree.val('');
            unit.prop('selectedIndex', 0);
            clearCheck();
            modal.modal('show');
        });
        path.on('input', clearCheck);
        shared.on('change', syncAdd);

        check.on('click', function() {
            var text = path.val();
            clearCheck();
            check.prop('disabled', true);
            poolAsk('poolcheck', {poolpath: text}, function(err, answer) {
                check.prop('disabled', false);
                // The text changed while the node was read.
                if (err || !answer || path.val() !== text) {
                    return;
                }
                checked = answer;
                facts.toggleClass('d-none', !answer.type && !answer.mount && !answer.size)
                    .find('[data-fact]').each(function() {
                        $(this).text(answer[$(this).data('fact')]);
                    });
                problems.append($.map(answer.problems, function(problem) {
                    return $('<li></li>').text(problem);
                }));
                command.toggleClass('d-none', !answer.command)
                    .find('pre > code').text(answer.command || '');
                passed.toggleClass('d-none', !answer.passed || answer.needsShared);
                sharedBox.toggleClass('d-none', !answer.passed || !answer.needsShared);
                syncAdd();
            });
        });

        add.on('click', function() {
            adding = true;
            syncAdd();
            $.apiCall('POST', pinBase + 'pooladd&id=' + Common.id, {
                poolpath: path.val(),
                minfree: minFree.val(),
                unit: unit.val(),
                poolshared: shared.prop('checked') ? 1 : 0
            }, function(err) {
                adding = false;
                syncAdd();
                if (!err) {
                    reloadOnTab(poolsHash);
                }
            });
        });
    }

    function setupPoolEdit(table, editSelected, reloadRows) {
        var modal = $('#storagenode-pool-edit-modal'),
            minFree = $('#pooleditminfree'),
            unit = $('#pooleditunit'),
            enabled = $('#poolenabled'),
            isDefault = $('#pooldefault'),
            save = $('#storagenode-pool-save'),
            pool = null;

        editSelected.on('click', function() {
            var pools = table.rows({selected: true}).data();
            if (pools.length !== 1) {
                return;
            }
            pool = pools[0];
            $('#storagenode-pool-path').text(pool.edit.path);
            minFree.val(pool.edit.minFree);
            unit.val(pool.edit.unit);
            // The default moves when another pool gets it.
            isDefault.prop({checked: pool.edit['default'], disabled: pool.edit['default']});
            $('#storagenode-pool-export-note').toggleClass('d-none', pool.edit.own);
            // change: the rule of the note reads the box.
            enabled.prop('checked', pool.edit.enabled).trigger('change');
            modal.modal('show');
        });

        save.on('click', function() {
            var changes = {},
                number = $.trim(minFree.val());
            if (number !== pool.edit.minFree || (number !== '' && unit.val() !== pool.edit.unit)) {
                changes.minfree = number;
                changes.unit = unit.val();
            }
            if (enabled.prop('checked') !== pool.edit.enabled) {
                changes.enabled = enabled.prop('checked') ? 1 : 0;
            }
            if (isDefault.prop('checked') !== pool.edit['default']) {
                changes['default'] = 1;
            }
            if ($.isEmptyObject(changes)) {
                modal.modal('hide');
                return;
            }
            save.prop('disabled', true);
            $.apiCall('POST', pinBase + 'pooledit&id=' + Common.id, $.extend({pool: pool.id}, changes), function(err) {
                save.prop('disabled', false);
                if (!err) {
                    reloadOnTab(poolsHash);
                    return;
                }
                // Another user removed the pool: show the pools of now.
                if (err.status === 404) {
                    $.hideModal(modal);
                    reloadRows();
                }
            });
        });
    }

    function setupPoolRemove(table, removeSelected, reloadRows) {
        var modal = $('#storagenode-pool-remove-modal'),
            list = $('#storagenode-pool-remove-list'),
            confirm = $('#storagenode-pool-remove'),
            pools = [],
            refused = [],
            removing = false,
            isClosed = true;

        removeSelected.on('click', function() {
            // The last request of a run that was canceled is still open.
            if (removing) {
                return;
            }
            pools = table.rows({selected: true}).data().toArray();
            refused = [];
            list.empty().append($.map(pools, function(pool) {
                return $('<li></li>').attr('data-pool', pool.id).text(pool.edit.path);
            }));
            confirm.prop('disabled', !pools.length);
            isClosed = false;
            modal.modal('show');
        });

        // Cancel stops the removal of the pools that are not asked for yet.
        modal.on('hide.bs.modal', function() {
            pools = [];
            isClosed = true;
            confirm.prop('disabled', true);
        });

        // One at a time. A refusal does not stop the others.
        function removeNext() {
            var pool = pools.shift();
            if (!pool) {
                removing = false;
                // After Cancel the user can be in another modal.
                if (refused.length || isClosed) {
                    // Remove asks again for what was refused.
                    pools = isClosed ? [] : refused;
                    refused = [];
                    confirm.prop('disabled', !pools.length);
                    reloadRows();
                } else {
                    reloadOnTab(poolsHash);
                }
                return;
            }
            $.apiCall('POST', pinBase + 'poolremove&id=' + Common.id, {pool: pool.id}, function(err, answer) {
                var item = list.children('[data-pool="' + pool.id + '"]');
                if (err) {
                    refused.push(pool);
                    item.addClass('text-danger').text(
                        pool.edit.path + ': ' + (answer && answer.error && $.apiErrorText(answer) || poolsCard.data('noAnswer'))
                    );
                } else {
                    item.remove();
                }
                if (isAborted(err)) {
                    pools = [];
                    removing = false;
                    return;
                }
                removeNext();
            });
        }

        confirm.on('click', function() {
            confirm.prop('disabled', true);
            removing = true;
            removeNext();
        });
    }

    if (poolsCard.length) {
        setupPools();
    }

    // ----------------------------------------------------
    // IMAGE STORES CARD (#4177)
    // On the same tab, also for a NAS node, which has no table of pools. The
    // rows are only true for the moment that FOG reads the folders, so the page
    // has none at first, and an old one never stays after a failed request.
    function setupStores(card) {
        var node = $('#storagenode-stores-table'),
            refresh = $('#storagenode-stores-refresh'),
            status = $('#storagenode-stores-status'),
            modal = $('#storagenode-store-modal'),
            renew = $('#storagenode-store-renew'),
            same = $('#storagenode-store-same'),
            reading = false,
            // True from the click in the dialog until the last answer.
            renewing = false,
            run = null,
            // The folders in the dialog that need a new ID.
            stores = [],
            actions = $.registerRowActions(node, [{
                button: $('#storagenode-stores-new'),
                takes: canRenew,
                hint: $('#storagenode-stores-new').attr('data-none')
            }], isBusy);

        function isBusy() {
            return reading || renewing;
        }
        function canRenew(tr) {
            return $(tr).attr('data-can-renew') === '1';
        }
        function syncStores() {
            refresh.prop('disabled', isBusy());
            actions.sync();
        }
        // Puts these rows in the list. The sort and the search stay.
        function showRows(html) {
            fogStartLists(card);
            var table = node.DataTable();
            // The table takes its first rows when its saved layout is here.
            if (!table.ready()) {
                node.one('init.dt', function() {
                    setTimeout(function() {
                        showRows(html);
                    }, 0);
                });
                return;
            }
            table.clear().rows.add($('<tbody>').html(html).children().toArray()).draw();
        }

        function readStores() {
            if (isBusy()) {
                return;
            }
            reading = true;
            syncStores();
            status.text(card.data('reading'));
            poolAsk('storestate', {}, function(err, answer) {
                var isRead = !err && !!answer && typeof answer.rows === 'string';
                reading = false;
                showRows(isRead ? answer.rows : '');
                syncStores();
                status.text(isRead ? '' : card.data('noAnswer'));
            });
        }

        // Shows each folder of these rows, with its state.
        function fillFolders(target, trs) {
            target.empty().append(trs.map(function(tr) {
                return $('<li></li>').text($(tr).attr('data-folder') + ' (' + $(tr).attr('data-state') + ')');
            }));
        }

        $('#storagenode-stores-new').on('click', function() {
            var trs = actions.rows().nodes().toArray(),
                others = trs.filter(function(tr) {
                    return !canRenew(tr);
                });
            trs = trs.filter(canRenew);
            stores = trs.map(function(tr) {
                // attr() and not data(), which reads some IDs as a number.
                return {
                    folder: $(tr).attr('data-folder'),
                    record: $(tr).attr('data-record'),
                    live: $(tr).attr('data-live')
                };
            });
            fillFolders($('#storagenode-store-folders'), trs);
            fillFolders(same.find('ul'), others);
            same.toggleClass('d-none', !others.length);
            renew.prop('disabled', false);
            modal.modal('show');
        });
        renew.on('click', function() {
            renewing = true;
            renew.prop('disabled', true);
            syncStores();
            run = $.postForRows({
                url: pinBase + 'storenew&id=' + Common.id,
                rows: stores,
                body: function(store) {
                    return store;
                },
                texts: renew,
                name: function(store) {
                    return store.folder;
                },
                done: function() {
                    renewing = false;
                    syncStores();
                    $.hideModal(modal);
                    // A refusal says that the list is old, so it is read again
                    // too. Not for a person who leaves the page.
                    if (!$.pageLoading()) {
                        readStores();
                    }
                }
            });
        });
        // Cancel: the folders that are not asked for yet stay as they are.
        modal.on('hide.bs.modal', function() {
            if (run) {
                run.stop();
            }
        });
        refresh.on('click', readStores);
        $('a[data-bs-toggle="tab"][href="' + poolsHash + '"]').on('shown.bs.tab', readStores);
    }

    // Only a user who may edit the node has the table.
    if ($('#storagenode-stores-table').length) {
        setupStores($('#storagenode-stores-card'));
    }

    // Last: the tab asks for its data when it opens.
    if (location.hash === sharesHash || location.hash === poolsHash) {
        $('a[data-bs-toggle="tab"][href="' + location.hash + '"]').tab('show');
        history.replaceState(history.state, '', location.pathname + location.search);
    }
})(jQuery);
