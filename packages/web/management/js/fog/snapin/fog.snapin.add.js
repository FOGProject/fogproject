(function($) {
    // Shared command-builder UI (fog.common.js), scoped to this form. Add form
    // wires packTypes.
    $('#snapin-create-form')
        .initSnapinCommandUI({wirePackTypes: true})
        .wireCreateForm();
})(jQuery);
