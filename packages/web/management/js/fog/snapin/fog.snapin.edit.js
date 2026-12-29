(function($) {
    // ---------------------------------------------------------------
    // GENERAL TAB
    var opts = {};

    // Shall we delete the snapin file as well?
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

    // The "Snapin File (exists)" selector. Its rule hides the row while the
    // storage node holds no snapin files, so a refresh states the new count.
    var snapinFileSelector = $('#snapinfileexist'),
        snapinFileSelectorShow = function(count) {
            $('#snapinfilecount').attr('data-value', count).trigger('change');
        },
        snapinFileSelectorUpdate = function() {
            var url = '../management/index.php?node='
                + Common.node
                + '&sub=getSnapinFileSelector&id='
                + Common.id;
            $.get(url, function(data) {
                // change lets select2 redraw and the command preview follow.
                snapinFileSelector.html(data.content).trigger('change');
                snapinFileSelectorShow(data.count);
            }, 'json');
        };

    $.registerGeneralTab({
        nameInputSel: '#snapin',
        formSel: '#snapin-general-form',
        deleteOpts: function() {
            $('#andFile').trigger('change');
            return opts;
        },
        onSuccess: function() {
            // A saved upload is now on the storage node and is this snapin's
            // file. Clear the file input so the next Update does not send it
            // again, then re-read the list so the new file shows as selected.
            $('#snapinfile').val('').trigger('change');
            $('#snapin-general-form .filedisp').val('');
            snapinFileSelectorUpdate();
        }
    });

    // Shared command-builder UI (fog.common.js), scoped to the general form so
    // it cannot reach the association tables below. Edit form wires packTypes.
    $('#snapin-general-form')
        .initSnapinCommandUI({wirePackTypes: true});
    // ASSOCIATIONS
    // ---------------------------------------------------------------
    // HOST TAB
    var snapinHostsTable = $.registerAssociationTab({
        slug: 'snapin-host',
        item: 'host',
        sub: 'getHostsList'
    });

    // ---------------------------------------------------------------
    // STORAGEGROUP TAB
    var snapinStoragegroupsTable = $.registerAssociationTab({
        slug: 'snapin-storagegroup',
        item: 'storagegroup',
        sub: 'getStoragegroupsList',
        single: {
            field: 'primary',
            button: '#snapin-storagegroup-primary-send',
            flag: 'confirmprimary',
            value: 'primary',
            ask: $.singleDialog('#snapin-primary-modal'),
            lockTitle: $('#snapin-storagegroup-primary-send').attr('data-locked-title')
        }
    });

    if (Common.search && Common.search.length > 0) {
        snapinStoragegroupsTable.search(Common.search).draw();
        snapinHostsTable.search(Common.search).draw();
    }
})(jQuery);
