/**
 * The Storage Sync edit page (#2322). Same wiring as the image page: the
 * General form, the storage group association tab, and the primary group
 * selector. An item that an administrator added can be renamed and deleted
 * (#2336). A built-in item has a read-only name and no delete button.
 */
(function($) {
    // ---------------------------------------------------------------
    // GENERAL TAB
    $.registerGeneralTab({
        nameInputSel: '#syncpath-name',
        formSel: '#syncpath-general-form',
        trimName: true
    });

    // ---------------------------------------------------------------
    // STORAGEGROUP TAB
    var syncpathStoragegroupsTable = $.registerAssociationTab({
        slug: 'syncpath-storagegroup',
        item: 'storagegroup',
        sub: 'getStoragegroupsList',
        afterCommit: function() {
            setTimeout(syncpathStoragegroupPrimarySelectorUpdate, 1000);
        }
    });

    // Primary area
    var primaryUpdateBtn = $('#syncpath-storagegroup-primary-send'),
        primarySelector = $('#storagegroupselector'),
        syncpathStoragegroupPrimarySelectorUpdate = function() {
            var url = '../management/index.php?node='
                + Common.node
                + '&sub=getSyncpathPrimaryStoragegroups&id='
                + Common.id;
            Pace.ignore(function() {
                primarySelector.html('');
                $.get(url, function(data) {
                    primarySelector.html(data.content);
                    primaryUpdateBtn.prop('disabled', data.disablebtn);
                }, 'json');
            });
        };

    syncpathStoragegroupPrimarySelectorUpdate();

    primaryUpdateBtn.on('click', function(e) {
        e.preventDefault();
        var method = $(this).attr('method'),
            action = $(this).attr('action'),
            opts = {
                confirmprimary: 1,
                primary: $('#storagegroup option:selected').val()
            };
        $.apiCall(method, action, opts, function(err) {
            primaryUpdateBtn.prop('disabled', false);
            if (err) {
                return;
            }
            // The grid shows the primary flag; the info card shows the name.
            syncpathStoragegroupsTable.draw(false);
        });
    });

    if (Common.search && Common.search.length > 0) {
        syncpathStoragegroupsTable.search(Common.search).draw();
    }
})(jQuery);
