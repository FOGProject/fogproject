(function($) {
    // Approve
    var approveSelected = $('#approve'),
        approveModal = $('#approveModal'),
        confirmApprove = $('#confirmApproveModal'),
        // Deny
        denySelected = $('#deny'),
        denyModal = $('#denyModal'),
        confirmDeny = $('#confirmDenyModal'),
        allowAgain = $('#allowAgain'),
        allowModal = $('#allowAgainModal'),
        confirmAllow = $('#confirmAllowAgain'),
        reviewed = [],
        // Select a host for a request that has none (#4510)
        selectHost = $('#selectHost'),
        selectModal = $('#selectHostModal'),
        selectBody = $('#selectHostBody'),
        confirmSelect = $('#confirmSelectHost'),
        // The request the dialog is about, and the number of its question: an
        // answer for a dialog that was closed and opened again is dropped.
        // hosts: the IDs that it showed, which the approval sends back.
        asked = {id: 0, number: 0, hosts: [], version: null},
        // Form to work with. It has the texts, in the language of the user.
        pendingForm = $('#agent-pending-form'),
        method = pendingForm.attr('method'),
        action = pendingForm.attr('action');

    function disableButtons (disable) {
        approveSelected.prop('disabled', disable);
        denySelected.prop('disabled', disable);
        allowAgain.prop('disabled', disable);
    }
    function onSelect (selected) {
        var rows = selected.data().toArray(),
            // Why the button is off. With no ticked row the hint of the whole
            // button row shows.
            why = rows.length > 1 ? 'one'
                : (rows.length && rows[0].hostID > 0 ? 'bound'
                    : (rows.length && rows[0].reason !== 'identity-conflict' ? 'reason' : ''));
        disableButtons(!rows.length);
        selectHost.prop('disabled', !rows.length || why !== '')
            // Also on the arrow: with this one action off, the menu does not
            // open, and nobody sees the hint in it.
            .add(selectHost.closest('.btn-group').children('.dropdown-toggle-split'))
            .attr('data-hint', why ? selectHost.attr('data-hint-' + why) : null);
    }
    function text (name) {
        return pendingForm.attr('data-' + name) || '';
    }
    function esc (s) {
        return $('<div>').text(s == null ? '' : String(s)).html();
    }

    disableButtons(true);
    // Client-side table: the rows come from the same whitelisted payload
    // the admin JSON route serves (see HostManagement::getPendingAgentList),
    // fetched once and paged in the browser. There is no server-side
    // listem() for this class on purpose -- its rows carry key material.
    var table = $('#dataTable').registerTable(onSelect, {
        order: [
            [6, 'desc']
        ],
        columns: [
            {data: 'hostname'},
            {data: 'reason'},
            {data: 'os'},
            {data: 'agentVersion'},
            {data: 'remoteIP'},
            {data: 'identity'},
            {data: 'created'}
        ],
        columnDefs: [
            {
                render: function (data, type, row) {
                    if (!row.state || type === 'sort') {
                        return type === 'display' ? esc(data) : data;
                    }
                    var status = text(row.state + '-status'),
                        label = status + (row.state === 'denied' && row.decided ? ' · ' + row.decided : '');
                    return type === 'display'
                        ? esc(data) + '<br><span class="fw-semibold">' + esc(label) + '</span>'
                        : esc(data + ' ' + label);
                },
                targets: 6
            },
            {
                // The name the machine reported, and under it the host that
                // an approval binds the agent to. The two can differ, and
                // only the second one is FOG's own.
                render: function (data, type, row) {
                    if (type === 'filter') {
                        // The text of the cell, so a search finds what shows.
                        // Escaped: DataTables reads a value with & as HTML.
                        return esc(data + ' ' + (row.hostID > 0
                            ? text('host-in-fog') + ' ' + (row.hostName || row.hostID)
                            : text('no-host')));
                    }
                    if (type !== 'display') {
                        return data + ' ' + (row.hostName || '');
                    }
                    if (row.hostID > 0) {
                        return esc(data) + '<br><small class="text-muted">' + esc(text('host-in-fog'))
                            + ' <a href="../management/index.php?node=host&sub=edit&id='
                            + parseInt(row.hostID, 10) + '">' + esc(row.hostName || row.hostID)
                            + '</a></small>';
                    }
                    return esc(data) + '<br><small class="text-muted">' + esc(text('no-host')) + '</small>';
                },
                targets: 0
            },
            {
                // An identity conflict names the other hosts its MACs
                // belong to, so the admin can see who the conflict is with.
                render: function (data, type, row) {
                    var others = row.conflictHosts || [],
                        // A host holds one agent seat per OS. new-seat is the
                        // second OS of a host that already has an agent.
                        // seat-removed is a key whose seat an admin removed.
                        shown = data === 'new-seat' || data === 'seat-removed'
                            ? text(data)
                            : data,
                        names = others.map(function (h) {
                            return h.name;
                        });
                    if (type === 'filter') {
                        // The stored reason, and the text of the cell.
                        return esc(data + ' ' + shown
                            + (names.length ? ' ' + text('mac-also-on') + ' ' + names.join(', ') : ''));
                    }
                    if (type !== 'display') {
                        return data + ' ' + names.join(' ');
                    }
                    if (!others.length) {
                        return esc(shown);
                    }
                    return esc(shown) + '<br><small class="text-muted">'
                        + esc(text('mac-also-on')) + ' '
                        + others.map(function (h) {
                            return '<a href="../management/index.php?node=host&sub=edit&id='
                                + parseInt(h.id, 10) + '">' + esc(h.name) + '</a>';
                        }).join(', ')
                        + '</small>';
                },
                targets: 1
            },
            {
                render: function (data, type, row) {
                    return esc(data) + (row.arch ? '/' + esc(row.arch) : '');
                },
                targets: 2
            },
            {
                // What the machine said it is. The serial is what an admin
                // can check against a label; the UUID is what the server
                // matched on.
                render: function (data, type) {
                    var id = data || {};
                    if (type !== 'display') {
                        return (id.system_serial || '') + ' ' + (id.system_uuid || '');
                    }
                    var parts = [];
                    if (id.system_serial) {
                        parts.push(esc(id.system_serial));
                    }
                    if (id.system_uuid) {
                        parts.push('<small class="text-muted">' + esc(id.system_uuid) + '</small>');
                    }
                    return parts.join('<br>');
                },
                targets: 5
            }
        ],
        rowId: 'id',
        processing: true,
        serverSide: false,
        ajax: {
            url: '../management/index.php?node='
            + Common.node
            + '&sub=getPendingAgentList&state=' + encodeURIComponent(text('state') || 'pending'),
            type: 'post'
        }
    });

    if (Common.search && Common.search.length > 0) {
        table.search(Common.search).draw();
    }

    function decide (which, modal, button, rows) {
        disableButtons(true);
        rows = rows || table.rows({selected: true}).data().toArray();
        var opts = {pending: rows.map(function (row) { return row.id; }), hosts: {}, versions: {}};
        // The host each row shows. The server refuses to approve a request
        // that names another host by now.
        rows.forEach(function (row) {
            opts.hosts[row.id] = row.hostID;
            if (row.decisionVersion) {
                opts.versions[row.id] = row.decisionVersion;
            }
        });
        opts[which] = 1;
        $.apiCall(method, action, opts, function(err) {
            $.hideModal(modal);
            // Redraw whatever happened: a partial failure has still
            // decided some rows, and the error toast names the rest.
            table.ajax.reload(function () {
                table.rows({selected: true}).deselect();
                disableButtons(true);
            }, false);
            button.prop('disabled', false);
        });
    }

    // One value in the dialog. An empty one is not known.
    function valueCell (value) {
        return $('<td class="text-break">').text(value || text('not-known'));
    }
    // A host of the dialog: its name, with a radio button when it can be
    // selected, and each value of the computer beside the one of the host.
    function hostBlock (host, selectable) {
        var name = 'selectHost' + parseInt(host.id, 10),
            block = $('<div class="mb-3 select-host">'),
            body = $('<tbody>');
        if (selectable) {
            block.append($('<div class="form-check mb-1">').append(
                $('<input type="radio" class="form-check-input" name="selectedHost">')
                    .attr('id', name).val(host.id),
                $('<label class="form-check-label fw-bold">').attr('for', name).text(host.name)
            ));
        } else {
            block.append($('<div class="fw-bold mb-1">').text(host.name));
        }
        if (host.pending) {
            block.append($('<p class="text-warning-emphasis pending-host mb-1">').text(text('pending-host')));
        }
        $.each(host.values, function(i, value) {
            body.append($('<tr>').append(
                $('<th scope="row">').text(value.label),
                valueCell(value.computer),
                valueCell(value.host),
                $('<td>').text(text(value.result === 'unknown' ? 'not-known' : value.result))
                    .toggleClass('text-danger', value.result === 'differs')
            ));
        });
        return block.append($('<div class="table-responsive">').append(
            $('<table class="table table-sm mb-0">').append(
                $('<thead>').append($('<tr>').append(
                    $.map(['field', 'computer', 'host', 'result'], function(heading) {
                        return $('<th scope="col">').text(text(heading));
                    })
                )),
                body
            )
        ));
    }
    // Asks for the hosts at this moment: the MAC addresses can have changed
    // since the list was loaded. No host is selected in advance.
    selectHost.on('click', function() {
        var row = table.rows({selected: true}).data().toArray()[0],
            number = ++asked.number;
        if (!row) {
            return;
        }
        asked.id = row.id;
        asked.version = row.decisionVersion;
        confirmSelect.prop('disabled', true);
        selectBody.empty().text(text('loading'));
        selectModal.modal('show');
        $.apiCall(
            'get',
            '../management/index.php?node=' + Common.node
                + '&sub=getPendingAgentHosts&enrollment=' + parseInt(row.id, 10),
            {},
            function(err, answer) {
                if (number !== asked.number) {
                    return;
                }
                selectBody.empty();
                if (err || !answer || !answer.hosts) {
                    selectBody.append(
                        $('<p class="text-danger mb-0">').text((answer && answer.error && $.apiErrorText(answer)) || text('no-answer'))
                    );
                    return;
                }
                selectBody.append(
                    $('<p class="fw-bold mb-1">').text(answer.computer),
                    $('<p>').text(answer.text)
                );
                asked.hosts = $.map(answer.hosts, function(host) {
                    return host.id;
                });
                $.each(answer.hosts, function(i, host) {
                    selectBody.append(hostBlock(host, answer.selectable));
                });
            },
            true,
            true
        );
    });
    selectBody.on('change', 'input[name="selectedHost"]', function() {
        confirmSelect.prop('disabled', false);
    });
    confirmSelect.on('click', function() {
        var host = selectBody.find('input[name="selectedHost"]:checked').val(),
            opts = {pending: [asked.id], select: {}, compared: {}, approvepending: 1};
        if (asked.version) {
            opts.versions = {};
            opts.versions[asked.id] = asked.version;
        }
        if (!host) {
            return;
        }
        opts.select[asked.id] = host;
        // The server refuses when the hosts are others by now.
        opts.compared[asked.id] = asked.hosts;
        confirmSelect.prop('disabled', true);
        $.apiCall(method, action, opts, function() {
            $.hideModal(selectModal);
            // Also after a refusal: the request can have another state now.
            table.ajax.reload(null, false);
        });
    });

    approveSelected.on('click', function() {
        approveModal.modal('show');
    });
    confirmApprove.on('click', function() {
        decide('approvepending', approveModal, confirmApprove);
    });
    denySelected.on('click', function() {
        denyModal.modal('show');
    });
    confirmDeny.on('click', function() {
        decide('denypending', denyModal, confirmDeny);
    });
    allowAgain.on('click', function () {
        reviewed = table.rows({selected: true}).data().toArray();
        if (!reviewed.length) {
            return;
        }
        var requests = $('#allowAgainRequests').empty();
        reviewed.forEach(function (row) {
            requests.append($('<li>').text([row.hostname, row.hostName, row.decided].filter(Boolean).join(' · ') || row.id));
        });
        allowModal.modal('show');
    });
    confirmAllow.on('click', function () {
        confirmAllow.prop('disabled', true);
        decide('allowagain', allowModal, confirmAllow, reviewed);
    });
})(jQuery);
