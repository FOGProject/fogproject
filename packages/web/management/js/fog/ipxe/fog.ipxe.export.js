(function($) {
    $('#ipxe-export-table').registerExportTable([
        {data: 'name'},
        {data: 'description', visible: false},
        {data: 'params', visible: false},
        {data: 'default', visible: false},
        {data: 'regMenu', visible: false},
        {data: 'args', visible: false},
        {data: 'hotkey', visible: false},
        {data: 'keysequence', visible: false},
        {data: 'order', visible: false},
        {data: 'parent', visible: false},
        {data: 'submenu', visible: false},
        {data: 'haspassword', visible: false}
    ]);
})(jQuery);
