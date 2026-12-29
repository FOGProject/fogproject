(function($) {
    // The actions of UserManagement::accessActions(), and their dialog.
    var actions = $('#userEnable, #userDisable, #userApiOn, #userApiOff'),
        modal = $('#userAccessModal'),
        confirm = $('#confirmUserAccess'),
        progress = $('#userAccessProgress'),
        // The button and the ticked rows that the dialog is about.
        asked = null,
        // What $.postInTurn() returned for the run that goes on.
        turn = null,
        // Whether posts are still going out.
        busy = false,
        // Whether the dialog is closed, or waits for its fade to close.
        canceled = true,
        table;

    // A text of the page, in the user's language.
    function t(key) {
        return $('#userAccess').attr('data-' + key);
    }
    // No other change of the ticked users starts while a run goes on.
    function syncButtons(selected) {
        var off = busy || !selected.count();
        actions.prop('disabled', off);
        $('#deleteSelected').prop('disabled', off);
    }
    function syncRow() {
        syncButtons(table.rows({selected: true}));
        fogSyncActionBox(table);
    }
    // Cancel: the users that are not asked for yet stay, and Confirm is off
    // until the dialog opens again.
    function cancel() {
        canceled = true;
        confirm.prop('disabled', true);
        if (turn) {
            turn.stop();
        }
    }
    // One post for each user, one after the other: the server then counts the
    // administrators that are left before each change. One message at the end
    // says what happened to all of them.
    function run() {
        var button = asked.button,
            rows = asked.rows,
            changed = [],
            failed = {},
            notes = [],
            answered = 0;

        function count() {
            progress.text(t('progress').replace('%1$d', answered).replace('%2$d', rows.length));
        }
        busy = true;
        syncRow();
        count();
        turn = $.postInTurn(function(row) {
            return '../management/index.php?node=user&sub=access&id=' + row.id;
        }, rows, function() {
            return {field: button.attr('data-field'), value: button.attr('data-value')};
        }, function(row, reason, answer) {
            answered++;
            count();
            // A success that cannot be read is no success.
            if (reason === '' && answer && answer.msg) {
                changed.push(row);
                $.each(answer.notes || [], function(i, note) {
                    notes.push(row.name + ': ' + note);
                });
                return;
            }
            failed[row.id] = reason || t('no-answer');
        }, function(refused) {
            var lines;
            // After no answer, also the users that were not sent.
            $.each(refused, function(i, item) {
                failed[item.row.id] = item.reason || t('no-answer');
            });
            lines = rows.filter(function(row) {
                return row.id in failed;
            }).map(function(row) {
                return row.name + ': ' + failed[row.id];
            }).concat(notes);
            busy = false;
            turn = null;
            cancel();
            $.hideModal(modal);
            $.notify(
                button.text(),
                (changed.length ? [t('changed').split('%s').join(changed.map(function(row) {
                    return row.name;
                }).join(', '))] : []).concat(lines).join('\n'),
                lines.length ? 'warning' : 'success',
                lines.length > 0
            );
            // A refused user keeps the tick, for another try.
            table.rows(changed.map(function(row) { return '#' + row.id; })).deselect();
            syncRow();
            table.draw(false);
        }, true);
    }

    table = $.registerListPage({
        onSelect: syncButtons,
        order: [
            [0, 'asc']
        ],
        columns: [
            {data: 'mainlink'},
            {data: 'display'},
            {data: 'api'},
            {data: 'apionly'},
            {data: 'disabled'}
        ],
        rowId: 'id',
        columnDefs: [
            {
                responsivePriority: -1,
                targets: 0
            },
            {
                responsivePriority: 0,
                targets: 1
            },
            {
                render: function(data, type, row) {
                    var enabled = '<span class="badge text-bg-success"><i class="fas fa-circle-check"></i></span>';
                    var disabled = '<span class="badge text-bg-danger"><i class="fas fa-circle-xmark"></i></span>';
                    if (data > 0) {
                        return enabled;
                    } else {
                        return disabled;
                    }
                },
                targets: 2
            },
            {
                // Deliberately NOT the check/cross pair used for API? above.
                // A cross there means "this is switched off", which is a
                // state somebody may want to change. Neither value here is
                // wrong: an API-only account is not a broken account, it is
                // a different KIND of account, so the pair is "stands out"
                // against "ordinary" rather than "good" against "bad".
                //
                // Same shape as the protected column on images and snapins,
                // which is the established two-badge pattern in these grids.
                // fa-key rather than fa-robot because the bundled Font
                // Awesome is 4.7.0 and has no fa-robot.
                render: function(data, type, row) {
                    var apiOnly = '<span class="badge text-bg-warning">'
                        + '<i class="fas fa-key"></i></span>';
                    var interactive = '<span class="badge text-bg-secondary">'
                        + '<i class="fas fa-user"></i></span>';
                    if (data > 0) {
                        return apiOnly;
                    }
                    return interactive;
                },
                targets: 3
            },
            {
                // Enabled? (#3158 U5a). The field is "disabled", so a check
                // means 0 and a cross means a disabled account: the same
                // pair as API?, because a disabled account is switched off.
                render: function(data, type, row) {
                    var accountEnabled = '<span class="badge text-bg-success"><i class="fas fa-circle-check"></i></span>';
                    var accountDisabled = '<span class="badge text-bg-danger"><i class="fas fa-circle-xmark"></i></span>';
                    if (parseInt(data, 10) > 0) {
                        return accountDisabled;
                    }
                    return accountEnabled;
                },
                targets: 4
            }
        ]
    });

    actions.on('click', function() {
        var button = $(this),
            question = button.attr('data-question'),
            rows = table.rows({selected: true}).data().toArray();
        // The keyboard reaches the page behind the dialog while it fades in.
        if (busy || !canceled || !rows.length) {
            return;
        }
        asked = {button: button, rows: rows, question: question};
        $('#userAccessTitle').text(button.text());
        $('#userAccessList').empty().append(rows.map(function(row) {
            return $('<li></li>').text(row.name);
        }));
        $('#userAccessQuestion').text(question || '').toggleClass('d-none', !question);
        confirm.text(button.text()).toggleClass('d-none', !question);
        progress.text('');
        modal.modal('show');
        // Bootstrap opens no dialog that still fades out. Then nothing starts.
        if (!question && !canceled) {
            run();
        }
    });
    confirm.on('click', function() {
        if (canceled || busy) {
            return;
        }
        confirm.prop('disabled', true);
        run();
    });
    modal.on('show.bs.modal', function() {
        canceled = false;
        confirm.prop('disabled', !asked.question);
    }).on('hide.bs.modal', cancel).on('click', function(e) {
        // Bootstrap ignores a close while the dialog fades in, and fires no
        // event. A click beside the dialog counts only for a run that Confirm
        // started: the second click of a double click on a button of the list
        // also lands there, and must not stop the run that the first one started.
        if ($(e.target).closest('[data-bs-dismiss="modal"]').length
            || (e.target === this && busy && asked.question)
        ) {
            cancel();
            $.hideModal(modal);
        }
    });
    // On the document: the dialog has no focus while it fades in.
    $(document).off('keydown.useraccess').on('keydown.useraccess', function(e) {
        if (e.key === 'Escape' && !canceled) {
            cancel();
            $.hideModal(modal);
        }
    });
})(jQuery);
