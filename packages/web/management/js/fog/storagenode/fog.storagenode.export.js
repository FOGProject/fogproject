(function($) {
    $('#storagenode-export-table').registerExportTable([
        {data: 'name'},
        {data: 'description', visible: false},
        {data: 'isMaster', visible: false},
        {data: 'storagegroupID', visible: false},
        {data: 'isEnabled', visible: false},
        {data: 'isGraphEnabled', visible: false},
        {data: 'path'},
        {data: 'ftppath'},
        {data: 'bitrate', visible: false},
        {data: 'helloInterval', visible: false},
        {data: 'snapinpath'},
        {data: 'sslpath'},
        {data: 'ip'},
        {data: 'maxClients'},
        {data: 'user', visible: false},
        {data: 'interface'},
        {data: 'bandwidth', visible: false},
        {data: 'webroot'},
        {data: 'graphcolor', visible: false},
        {data: 'sshport', visible: false},
        {data: 'ftpport', visible: false},
        {data: 'imagingBudget', visible: false},
        {data: 'serveHttps', visible: false},
        {data: 'pullHttps', visible: false},
        {data: 'acceptUpload', visible: false}
    ]);
})(jQuery);
