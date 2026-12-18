// The Export Software page (#3081). Without this file the JS loader fell back
// to fog.software.list.js, so the export grid was never drawn. The column list
// is positional and must match the <th> row FOGPage::export() emits;
// tests/export-columns-match-headers.test.php compares the two.
(function($) {
    $('#software-export-table').registerExportTable([
        {data: 'name'},
        {data: 'description', visible: false},
        {data: 'backend'},
        {data: 'package'},
        {data: 'version'},
        {data: 'state', visible: false},
        {data: 'source', visible: false},
        {data: 'args', visible: false},
        {data: 'timeout', visible: false},
        {data: 'returnCodes', visible: false},
        {data: 'isEnabled', visible: false},
        {data: 'stopSnapins', visible: false},
        {data: 'cache', visible: false},
        {data: 'createdTime', visible: false},
        {data: 'createdBy', visible: false},
        {data: 'installSnapin', visible: false},
        {data: 'uninstallSnapin', visible: false},
        {data: 'detectType', visible: false},
        {data: 'detectValue', visible: false},
        {data: 'revision', visible: false}
    ]);
})(jQuery);
