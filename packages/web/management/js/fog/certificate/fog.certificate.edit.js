(function($) {
    $.registerGeneralTab({
        nameInputSel: '#certificate',
        formSel: '#certificate-general-form'
    });

    // The tabs of who gets the certificate. The server leaves out a tab the
    // user may not see, and locks one the user may not change.
    $.each(
        {host: 'getHostsList', group: 'getGroupsList', bundle: 'getBundlesList'},
        function(item, sub) {
            var slug = 'certificate-' + item;
            if (!$('#' + slug + '-table').length) {
                return;
            }
            $.registerAssociationTab({
                slug: slug,
                item: item,
                sub: sub,
                allowAdd: $('#' + slug + '-send').attr('data-add-locked') !== '1',
                allowRemove: $('#' + slug + '-remove').length > 0,
                // A bundle with a certificate needs the right to be granted.
                confirmAdd: 'bundle' === item ? '#certificate-bundle-dialog' : null
            });
        }
    );

    // What the hosts reported. Read only.
    $('#certificate-results-table').registerTable(null, {
        columns: [
            {data: 'hostLink'},
            $.escapedColumn('os'),
            $.escapedColumn('status'),
            $.escapedColumn('reason'),
            $.escapedColumn('checked')
        ],
        order: [
            [4, 'desc']
        ],
        rowId: 'id',
        processing: true,
        serverSide: true,
        select: false,
        ajax: {
            url: '../management/index.php?node='
                + Common.node
                + '&sub=getResultsList&id='
                + Common.id,
            type: 'post'
        }
    });
})(jQuery);
