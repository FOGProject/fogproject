(function($) {
    var deleteSelected = $('#deleteSelected'),
        deleteModal = $('#deleteModal'),
        confirmDelete = $('#confirmDeleteModal'),
        cancelDelete = $('#closeDeleteModal'),
        numPluginString = confirmDelete.val(),
        activateBtn = $('#activate'),
        installBtn = $('#install'),
        deactivateBtn = $('#deactivate'),
        removeBtn = $('#remove'),
        updateBtn = $('#update'),
        forgetBtn = $('#forget');

    // Refresh the "PLUGIN OPTIONS" sidebar section after a plugin's
    // installed/active state changes, so new items appear (and removed ones
    // disappear) without a full page reload. Only the inner HTML of
    // .plugin-options is replaced; the parent <ul data-lte-toggle="treeview">
    // is left intact so AdminLTE's delegated treeview handler keeps working.
    // The parts of the page shell that depend on the plugins: the sidebar, and
    // the notice of a plugin that needs a database update.
    function refreshShell() {
        $.fogLoadNotices(true);
        $.get('../management/index.php?node=plugin&sub=sidebar')
            .done(function(html) {
                $('.plugin-options').html(html);
            });
    }
    function disableButtons(disable) {
        activateBtn.prop('disabled', disable);
        installBtn.prop('disabled', disable);
        deactivateBtn.prop('disabled', disable);
        removeBtn.prop('disabled', disable);
        updateBtn.prop('disabled', disable);
        forgetBtn.prop('disabled', disable);
    }
    function onSelect(selected) {
        var disabled = selected.count() == 0;
        disableButtons(disabled);
    }

    disableButtons(true);
    // Fixed layout, clipping and column resizing all come from registerTable()
    // now -- every list page gets them, so there is nothing to set up here.
    // This page's header widths (25/15/30/15/15 across the five visible
    // columns, set in PluginManagement) are what the fixed layout then
    // honors. Description is not among them: registerTable() turns it into
    // the row's tooltip on every grid rather than a column.
    var table = $('#dataTable').registerTable(onSelect, {
        // This list has only six short columns and a small, fixed row set,
        // so the responsive collapse never helps here -- it just hides four
        // columns behind a per-row expander at full width and makes the
        // expander fight the row-click selection. Keep every column visible.
        responsive: false,
        order: [
            [0, 'asc']
        ],
        columns: [
            {data: 'name'},
            {data: 'description'},
            {data: 'version'},
            {data: 'location'},
            {data: 'state'},
            {data: 'installed'}
        ],
        rowId: 'id',
        createdRow: function(row, data, dataIndex) {
            $(row).attr('hash', data.hash);
        },
        columnDefs: [
            {
                // Surface "Update available" as a badge on the plugin name,
                // the leftmost and most visible column, so it's obvious which
                // plugin needs the update without scanning across to Installed.
                // A badge, not a button (rule R2: no button sits in a row):
                // "Apply pending updates" below the rows applies it to the
                // selected plugins.
                render: function(data, type, row) {
                    // Keep sorting/searching keyed on the plain name only.
                    if (type !== 'display') {
                        return data;
                    }
                    // The plugin works on the web pages, so this is a note
                    // under the name and never replaces a badge beside it.
                    // Text, not a tooltip: it holds a command to copy.
                    var note = row.unapproved
                        ? '<div class="small text-wrap"><i class="fas fa-user-shield text-warning"></i> ' + esc(row.unapproved) + '</div>'
                        : '';
                    if (row.needsupdate > 0) {
                        return data + ' <span class="badge text-bg-warning"><i class="fas fa-triangle-exclamation"></i> Update available</span>' + note;
                    }
                    // Not a button: there is nothing the admin can do to this
                    // plugin from here. It states why activating it will be
                    // refused, so the refusal isn't the first they hear of it.
                    // Ahead of the incompatible badge: with no code there is
                    // no manifest, so compatError() finds nothing wrong and
                    // the row would otherwise look completely ordinary.
                    if (row.missing > 0 && row.retired) {
                        return data + ' <span class="badge text-bg-danger" title="'+$.escapeHtml(row.name + ' ' + row.retired)+' Use Forget to remove the row."><i class="fas fa-ban"></i> Retired</span>';
                    }
                    if (row.missing > 0) {
                        return data + ' <span class="badge text-bg-danger" title="The plugin directory is gone. It cannot be activated. Use Forget to remove the row."><i class="fas fa-link-slash"></i> Missing</span>';
                    }
                    if (row.retired) {
                        return data + ' <span class="badge text-bg-danger" title="'+$.escapeHtml(row.name + ' ' + row.retired)+'"><i class="fas fa-ban"></i> Retired</span>' + note;
                    }
                    if (row.incompatible) {
                        return data + ' <span class="badge text-bg-danger" title="'+$.escapeHtml(row.incompatible)+'"><i class="fas fa-ban"></i> Incompatible</span>' + note;
                    }
                    return data + note;
                },
                responsivePriority: -1,
                targets: 0
            },
            {
                responsivePriority: 0,
                targets: 1
            },
            {
                // A plugin that has never declared a version reads '' from
                // pVersion; an em dash says "didn't say" rather than looking
                // like a rendering fault.
                render: function(data, type, row) {
                    if (type !== 'display') {
                        return data;
                    }
                    return data ? data : '<span class="text-muted">&mdash;</span>';
                },
                targets: 2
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
                targets: 4
            },
            {
                // Installed status only; the "Update available" action now
                // rides on the always-visible name column above.
                render: function(data, type, row) {
                    var enabled = '<span class="badge text-bg-success"><i class="fas fa-circle-check"></i></span>';
                    var disabled = '<span class="badge text-bg-danger"><i class="fas fa-circle-xmark"></i></span>';
                    if (data > 0) {
                        return enabled;
                    } else {
                        return disabled;
                    }
                },
                targets: 5
            }
        ],
        processing: true,
        serverSide: true,
        ajax: {
            url: '../management/index.php?node='+Common.node+'&sub=list',
            type: 'post'
        },
    });

    if (Common.search && Common.search.length > 0) {
        table.search(Common.search).draw();
    }

    activateBtn.on('click', function(e) {
        e.preventDefault();
        disableButtons(true);
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            rows = table.rows({selected: true}),
            toActivate = $.getSelectedIds(table),
            opts = {
                plugins: toActivate,
                btnpressed: 1
            };
        $.apiCall(method, action, opts, function(err) {
            disableButtons(!table.rows({selected: true}).count());
            if (err) {
                return;
            }
            table.draw(false);
            table.rows({selected: true}).deselect();
            refreshShell();
        });
    });
    deactivateBtn.on('click', function(e) {
        e.preventDefault();
        disableButtons(true);
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            rows = table.rows({selected: true}),
            toDeactivate = $.getSelectedIds(table),
            opts = {
                plugins: toDeactivate,
                btnpressed: 1
            };
        $.apiCall(method, action, opts, function(err) {
            disableButtons(!table.rows({selected: true}).count());
            if (err) {
                return;
            }
            table.draw(false);
            table.rows({selected: true}).deselect();
            refreshShell();
        });
    });
    installBtn.on('click', function(e) {
        e.preventDefault();
        disableButtons(true);
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            rows = table.rows({selected: true}),
            toInstall = $.getSelectedIds(table),
            opts = {
                plugins: toInstall,
                btnpressed: 1
            };
        $.apiCall(method, action, opts, function(err) {
            disableButtons(!table.rows({selected: true}).count());
            if (err) {
                return;
            }
            table.draw(false);
            table.rows({selected: true}).deselect();
            refreshShell();
        });
    });
    // Apply pending schema migrations to all selected plugins.
    updateBtn.on('click', function(e) {
        e.preventDefault();
        disableButtons(true);
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            rows = table.rows({selected: true}),
            toUpdate = $.getSelectedIds(table),
            opts = {
                plugins: toUpdate,
                btnpressed: 1
            };
        $.apiCall(method, action, opts, function(err) {
            disableButtons(!table.rows({selected: true}).count());
            if (err) {
                return;
            }
            table.draw(false);
            table.rows({selected: true}).deselect();
            refreshShell();
        });
    });
    // ---- Upload a plugin archive -------------------------------------
    // Two steps on purpose. The first POST only unpacks the archive somewhere
    // the autoloader does not look and reports what is inside it; nothing is
    // installed until the second POST confirms the token. That is what makes
    // the checksum and manifest shown here worth reading -- they describe the
    // thing that is about to be installed, not the file name the browser sent.
    var uploadBtn = $('#plugin-upload'),
        uploadModalEl = $('#plugin-uploadModal'),
        uploadForm = $('#plugin-upload-form'),
        uploadPreview = $('#plugin-upload-preview'),
        uploadSend = $('#plugin-upload-send'),
        stagedToken = null;

    function resetUpload() {
        stagedToken = null;
        uploadPreview.addClass('d-none').empty();
        uploadForm.removeClass('d-none').empty();
        uploadSend.prop('disabled', false).text(uploadSend.data('label') || 'Upload');
    }
    function esc(s) {
        return $('<div/>').text(s === undefined || s === null ? '' : s).html();
    }
    function row(label, value) {
        return '<dt class="col-sm-3">' + esc(label) + '</dt>'
            + '<dd class="col-sm-9">' + esc(value) + '</dd>';
    }
    uploadSend.data('label', uploadSend.text());

    uploadBtn.on('click', function(e) {
        e.preventDefault();
        resetUpload();
        // Fetched each time the modal opens, so the "switch this on first"
        // message reflects the server as it is now.
        uploadForm.load('../management/index.php?node=plugin&sub=installArchive');
        uploadModalEl.modal('show');
    });
    uploadModalEl.on('hidden.bs.modal', resetUpload);

    uploadSend.on('click', function(e) {
        e.preventDefault();
        var btn = $(this);
        // Second click: the archive is already staged, so confirm it.
        if (stagedToken) {
            btn.prop('disabled', true);
            $.apiCall(
                'post',
                '../management/index.php?node=plugin&sub=installArchiveCommit',
                {token: stagedToken},
                function(err) {
                    btn.prop('disabled', false);
                    if (err) {
                        return;
                    }
                    $.hideModal(uploadModalEl);
                    table.draw(false);
                    refreshShell();
                }
            );
            return;
        }
        var file = $('#pluginarchive')[0];
        if (!file || !file.files.length) {
            return;
        }
        var data = new FormData();
        data.append('pluginarchive', file.files[0]);
        btn.prop('disabled', true);
        // processData=false is apiCall's FormData mode. Going through it
        // rather than a hand-rolled $.ajax is what gets the upload progress
        // bar, the error toast and the CSRF header without repeating any of
        // them here.
        $.apiCall(
            'post',
            '../management/index.php?node=plugin&sub=installArchive',
            data,
            function(err, res) {
                btn.prop('disabled', false);
                if (err || !res || !res.token) {
                    return;
                }
                var m = res.manifest || {};
                stagedToken = res.token;
                uploadForm.addClass('d-none');
                uploadPreview.removeClass('d-none').html(
                    (res.upgrade
                        ? '<div class="alert alert-warning">'
                            + esc(res.name)
                            + ' is already installed here. Confirming will replace its files.'
                            + '</div>'
                        : '')
                    + '<dl class="row mb-0">'
                    + row('Plugin', res.name)
                    + row('Version', m.version || '—')
                    + row('Author', m.author || '—')
                    + row('Homepage', m.homepage || '—')
                    + row('Requires FOG', (m.fog_min || 'any') + ' — ' + (m.fog_max || 'any'))
                    + row('Requires plugins', (m.requires && m.requires.length) ? m.requires.join(', ') : '—')
                    + row('Description', m.description || '—')
                    + row('Files', res.files)
                    + row('SHA-256', res.sha256)
                    + '</dl>'
                );
                btn.text('Install ' + res.name);
            },
            false
        );
    });

    removeBtn.on('click', function(e) {
        e.preventDefault();
        disableButtons(true);
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            rows = table.rows({selected: true}),
            toRemove = $.getSelectedIds(table),
            opts = {
                plugins: toRemove,
                btnpressed: 1
            };
        $.apiCall(method, action, opts, function(err) {
            disableButtons(!table.rows({selected: true}).count());
            if (err) {
                return;
            }
            table.draw(false);
            table.rows({selected: true}).deselect();
            refreshShell();
        });
    });

    forgetBtn.on('click', function(e) {
        e.preventDefault();
        disableButtons(true);
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            opts = {
                plugins: $.getSelectedIds(table),
                btnpressed: 1
            };
        $.apiCall(method, action, opts, function(err) {
            disableButtons(!table.rows({selected: true}).count());
            if (err) {
                return;
            }
            // The rows are gone, not merely changed, so redraw from the
            // server rather than repainting the current page in place.
            table.rows({selected: true}).deselect();
            table.draw(false);
            refreshShell();
        });
    });
})(jQuery);
