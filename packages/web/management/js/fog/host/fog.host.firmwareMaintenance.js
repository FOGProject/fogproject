(function($) {
    // The temporary firmware maintenance hosts (#3146). PHP renders the list,
    // and Release Reservation asks first, as every destructive button does.
    var url = '../management/index.php?node=host&sub=firmwareMaintenance',
        list = $('#maintenanceHosts'),
        modal = $('#maintenanceReleaseModal'),
        confirmBtn = $('#confirmMaintenanceRelease'),
        hostID = 0;

    // Reads the list again and leaves the page in place, so the toast stays.
    function reloadList() {
        $.ajax(url, {
            // The header and the flag of a page link: HTML, without the shell.
            headers: {'X-Requested-With': 'AjaxPageLink'},
            data: {contentOnly: true}
        }).done(function(html) {
            list.html($('<div>').append($.parseHTML(html)).find('#maintenanceHosts').html());
        });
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
