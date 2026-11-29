$(function() {
    // ---------------------------------------------------------------
    // GENERAL TAB
    $.registerGeneralTab({
        nameInputSel: '#regprofile',
        formSel: '#regprofile-general-form'
    });

    // ---------------------------------------------------------------
    // GROUP ASSOCIATION TAB
    var regprofileGroupsTable = $.registerAssociationTab({
        slug: 'regprofile-group',
        item: 'group',
        sub: 'getGroupsList'
    });

    // The tab can create a group without leaving the page.
    $.registerCreateAndAssociate('regprofile-group', regprofileGroupsTable);

    if (Common.search && Common.search.length > 0) {
        regprofileGroupsTable.search(Common.search).draw();
    }
});
