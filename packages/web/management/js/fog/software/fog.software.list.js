(function($) {
    // Backend labels are hardcoded rather than fetched, matching the design:
    // each backend is a row here, not a redesign.
    var backendLabels = {
        choco: 'Chocolatey',
        flatpak: 'Flatpak',
        snap: 'Snap',
        snapin: 'Snapin',
        winget: 'WinGet'
    };

    $.registerListPage({
        order: [
            [0, 'asc']
        ],
        columns: [
            {data: 'mainlink'},
            {data: 'backend'},
            {data: 'package'},
            {data: 'version'},
            {data: 'state'},
            {data: 'isEnabled'}
        ],
        rowId: 'id',
        columnDefs: [
            {
                responsivePriority: -1,
                targets: 0
            },
            {
                render: function(data, type, row) {
                    return backendLabels[data] || data;
                },
                targets: 1
            },
            {
                // '' is any version, 'latest' tracks the source, anything
                // else is a pinned version string shown as-is.
                render: function(data, type, row) {
                    if (data === 'latest') {
                        return 'Latest';
                    }
                    if (!data) {
                        return 'Any';
                    }
                    return data;
                },
                targets: 3
            },
            {
                render: function(data, type, row) {
                    return $.capitalizeFirstLetter(data || '');
                },
                targets: 4
            },
            {
                responsivePriority: 0,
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
        // The node is 'software' (#4518).
        noun: 'software item'
    });
})(jQuery);
