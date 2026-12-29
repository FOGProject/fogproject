(function($) {
    // The temporary firmware maintenance hosts (#3146). PHP renders the list,
    // and Release Reservation asks first, as every destructive button does.
    var url = '../management/index.php?node=host&sub=firmwareMaintenance',
        list = $('#maintenanceHosts'),
        modal = $('#maintenanceReleaseModal'),
        confirmBtn = $('#confirmMaintenanceRelease'),
        // The hosts in the dialog: a new selection does not change them.
        hosts = [],
        // From the click in the dialog until the list is read again.
        busy = false,
        run = null,
        actions;

    // Reads the list again and leaves the page in place, so the toast stays.
    function reloadList() {
        $.ajax(url, {
            // The header and the flag of a page link: HTML, without the shell.
            headers: {'X-Requested-With': 'AjaxPageLink'},
            data: {contentOnly: true}
        }).done(function(html) {
            var answer = $('<div>').append($.parseHTML(html)).find('#maintenanceHosts').html();
            // An error page has no list, and the list stays. The user can leave
            // the page before the answer.
            if (answer === undefined || !document.body.contains(list[0])) {
                return;
            }
            list.find('#maintenanceHostsTable').DataTable().destroy();
            list.html(answer);
            fogStartLists(list);
            watchList();
        }).always(function() {
            busy = false;
            actions.sync();
        });
    }

    // The table and its button are new after each release.
    function watchList() {
        actions = $.registerRowActions(list.find('#maintenanceHostsTable'), [
            {button: list.find('#maintenanceRelease')}
        ], function() {
            return busy;
        });
    }
    watchList();

    list.on('click', '#maintenanceRelease', function() {
        hosts = actions.rows().nodes().toArray().map(function(tr) {
            return {id: $(tr).attr('data-id'), mac: $(tr).attr('data-mac')};
        });
        $('#maintenanceReleaseMacs').empty().append(hosts.map(function(host) {
            return $('<li></li>').text(host.mac);
        }));
        // Not after the answer: a second click while the dialog closes would
        // ask for the same hosts again.
        confirmBtn.prop('disabled', false);
        modal.modal('show');
    });
    confirmBtn.on('click', function() {
        busy = true;
        confirmBtn.prop('disabled', true);
        actions.sync();
        run = $.postForRows({
            url: url,
            rows: hosts,
            body: function(host) {
                return {maintenanceHostID: host.id};
            },
            texts: confirmBtn,
            name: function(host) {
                return host.mac;
            },
            done: function() {
                $.hideModal(modal);
                // After a refusal too: the host may be gone already.
                reloadList();
            }
        });
    });
    // Cancel: the hosts that are not asked for yet stay.
    modal.on('hide.bs.modal', function() {
        if (run) {
            run.stop();
        }
    });
})(jQuery);
