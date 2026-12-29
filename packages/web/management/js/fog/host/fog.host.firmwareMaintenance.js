(function($) {
    // The temporary firmware maintenance hosts (#3146). PHP renders the list,
    // and Release Reservation asks first, as every destructive button does.
    var url = '../management/index.php?node=host&sub=firmwareMaintenance',
        list = $('#maintenanceHosts'),
        modal = $('#maintenanceReleaseModal'),
        confirmBtn = $('#confirmMaintenanceRelease'),
        hostID = 0,
        // The HTML of the newest answer: the list, before it is a DataTable.
        newest;

    // Reads the list again and leaves the page in place, so the toast stays.
    function reloadList() {
        $.ajax(url, {
            // The header and the flag of a page link: HTML, without the shell.
            headers: {'X-Requested-With': 'AjaxPageLink'},
            data: {contentOnly: true}
        }).done(function(html) {
            var answer = $('<div>').append($.parseHTML(html)).find('#maintenanceHosts').html();
            // An error page has no list, and the list stays.
            if (answer !== undefined) {
                newest = answer;
                showList();
            }
        });
    }

    function showList() {
        var old = list.find('#maintenanceHostsTable');
        // The user can leave the page before the answer.
        if (!document.body.contains(list[0])) {
            return;
        }
        if (old.length && $.fn.dataTable.isDataTable(old[0])) {
            // destroy() throws while the saved layout of the table still loads.
            if (!old.DataTable().ready()) {
                old.off('init.dt.maintenance').one('init.dt.maintenance', function() {
                    setTimeout(showList, 0);
                });
                return;
            }
            old.DataTable().destroy();
        }
        list.html(newest);
        fogStartLists(list);
    }

    // Delegated: the rows are replaced after a release.
    list.on('click', '.maintenance-release', function() {
        hostID = $(this).data('id');
        $('#maintenanceReleaseMac').text($(this).data('mac'));
        // Not after the answer: a second click while the dialog closes would
        // ask for the same host again.
        confirmBtn.prop('disabled', false);
        modal.modal('show');
    });
    confirmBtn.on('click', function() {
        confirmBtn.prop('disabled', true);
        $.apiCall('post', url, {maintenanceHostID: hostID}, function() {
            $.hideModal(modal);
            // After a refusal too: the host may be gone already.
            reloadList();
        });
    });
})(jQuery);
