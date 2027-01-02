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
})(jQuery);
