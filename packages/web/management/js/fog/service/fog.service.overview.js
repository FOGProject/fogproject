/**
 * Agent/Client Settings (#4043): the client modules on the left, the settings
 * and the hosts of one module on the right.
 *
 * node=service and node=module both load this file (Page.php). The list, the
 * selection and the pane load are shared (fog.overview.js). The pane carries a
 * part only for a user who may see it, so each part is wired when it is there.
 * Every request names its own node: the settings are of node=service and the
 * hosts of node=module, whichever of the two shows the page.
 */
(function($) {
    var hostsTable = null;

    function wireSettings(pane) {
        // disableFormDefaults() ran before this form existed.
        pane.find('form').on('submit', function(e) {
            e.preventDefault();
        });
        pane.find('.module-settings-update').on('click', function() {
            var btn = $(this);
            btn.prop('disabled', true);
            $.apiCall(
                btn.attr('method'),
                btn.attr('action'),
                btn.closest('form').serialize() + '&update',
                function() {
                    btn.prop('disabled', false);
                }
            );
        });
    }

    function wireHosts(pane, id) {
        if (!pane.find('#module-host-table').length) {
            return null;
        }
        // The server draws Add selected only for a user who may change hosts.
        var mayEdit = pane.find('#module-host-send').length > 0;
        return $.registerAssociationTab({
            slug: 'module-host',
            item: 'host',
            url: '../management/index.php?node=module&sub=getHostsList&id=' + id,
            allowAdd: mayEdit,
            allowRemove: mayEdit
        });
    }

    $.fogOverview({
        root: '#modules-overview',
        beforePane: function() {
            if (hostsTable) {
                $.fogOverview.destroyGrid(hostsTable);
                hostsTable = null;
            }
        },
        onPane: function(id) {
            var pane = $('#modules-overview-pane');
            wireSettings(pane);
            hostsTable = wireHosts(pane, id);
        }
    });
})(jQuery);
