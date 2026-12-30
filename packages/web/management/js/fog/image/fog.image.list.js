(function($) {
    // Columns and their render targets are both derived from the header
    // row's data-col attributes, never from literal indexes.
    //
    // They used to be literals, and it broke the moment a column was added:
    // Architecture went in at position 1 and every columnDefs target below it
    // still pointed at its old number, so the lock render landed on the new
    // column and the enabled render landed on Protected. Nothing errored --
    // the grid just showed the wrong icon in the wrong place. Same failure the
    // host grid documents, same fix.
    var columns = [],
        colIndex = {};
    $('#dataTable thead th').each(function() {
        var key = $(this).attr('data-col');
        if (!key) {
            // Keep the counts equal: DataTables raises "Incorrect column
            // count" and draws nothing at all if the header row and this
            // list disagree.
            if (window.console && console.warn) {
                console.warn('FOG: image list header with no data-col', this);
            }
            columns.push({data: null, defaultContent: ''});
            return;
        }
        colIndex[key] = columns.length;
        columns.push({data: key});
    });

    var columnDefs = [];
    if ('mainlink' in colIndex) {
        columnDefs.push({
            responsivePriority: -1,
            targets: colIndex.mainlink
        });
    }
    if ('arch' in colIndex) {
        columnDefs.push({
            render: function(data, type, row) {
                if (type !== 'display') {
                    return data;
                }
                // Spelled out rather than blank: an empty cell reads as x86
                // to anyone scanning. Images captured before schema step 370
                // have no architecture recorded and never will.
                if (!data) {
                    return '<span class="text-muted">Not recorded</span>';
                }
                return '<code>' + data + '</code>';
            },
            targets: colIndex.arch
        });
    }
    if ('sectorsize' in colIndex) {
        columnDefs.push({
            render: function(data, type, row) {
                if (type !== 'display') {
                    return data;
                }
                // 512n and 512e are not separated: they differ only in
                // PHYSICAL block size, which no capture records, and they are
                // interchangeable as deploy targets because only the logical
                // size governs whether the geometry fits.
                if (!data) {
                    return '<span class="text-muted">Not recorded</span>';
                }
                if (parseInt(data, 10) === 4096) {
                    return '<code>4Kn</code>';
                }
                if (parseInt(data, 10) === 512) {
                    return '<code>512n/512e</code>';
                }
                return '<code>' + data + '</code>';
            },
            targets: colIndex.sectorsize
        });
    }
    if ('protected' in colIndex) {
        columnDefs.push({
            responsivePriority: 0,
            render: function(data, type, row) {
                var lock = '<span class="badge text-bg-warning"><i class="fas fa-lock fa-1x"></i></span>';
                var unlock = '<span class="badge text-bg-danger"><i class="fas fa-unlock fa-fx"></i></span>';
                if (row.protected > 0) {
                    return lock;
                }
                return unlock;
            },
            targets: colIndex.protected
        });
    }
    if ('isEnabled' in colIndex) {
        columnDefs.push({
            render: function(data, type, row) {
                var enabled = '<span class="badge text-bg-success"><i class="fas fa-circle-check"></i></span>';
                var disabled = '<span class="badge text-bg-danger"><i class="fas fa-circle-xmark"></i></span>';
                if (row.isEnabled > 0) {
                    return enabled;
                }
                return disabled;
            },
            targets: colIndex.isEnabled
        });
    }
    if ('toReplicate' in colIndex) {
        columnDefs.push({
            render: function(data, type, row) {
                var on = '<span class="badge text-bg-success"><i class="fas fa-circle-check"></i></span>';
                var off = '<span class="badge text-bg-danger"><i class="fas fa-circle-xmark"></i></span>';
                return row.toReplicate > 0 ? on : off;
            },
            targets: colIndex.toReplicate
        });
    }

    // Multi-Cast makes one session of one image. FOG refuses a WIM image.
    var multicast = $('.btn-actionbox .quicktask');
    var table = $.registerListPage({
        order: [
            [0, 'asc']
        ],
        columns: columns,
        rowId: 'id',
        columnDefs: columnDefs,
        onSelect: function(selected) {
            multicast.prop('disabled', selected.count() !== 1 || selected.data()[0].engine === 'wim');
        }
    });
    $.registerItemSwitch(table);
    if (multicast.length) {
        var openSession = $.registerSessionCreate();
        multicast.on('click', function(e) {
            e.preventDefault();
            var row = table.rows({selected: true}).data()[0];
            if (row) {
                openSession(row.id, row.name + ' - (' + row.id + ')');
            }
        });
    }
    $('.imagepath-input').on('keyup change blur focus focusout', function(e) {
        var start = this.selectionStart,
            end = this.selectionEnd;
        this.value = this.value.replace(/[^\w+\/\.\-]/g,'');
        this.setSelectionRange(start,end);
        e.preventDefault();
    });
    $('.slider').slider();
    $('#create-form').initImagePoolUI();
    // The path follows the name until the user changes the path.
    $('#image').mirror('#path', /[^\w+\.-]/g);
})(jQuery);
