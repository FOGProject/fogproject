(function($) {
    $('#user-create-form').wireCreateForm({mode: 'clear'});

    // "API Only Account" hides and disables the password fields: that is the
    // rule on each field (fog.conditional.fields.js). What the rule does not
    // do is clear them, so that re-ticking the box cannot bring back a
    // half-typed password, or leave an error against a row nobody can see.
    //
    // Delegated off document rather than bound to #apionly directly so the
    // same wiring covers the create-and-associate modal, whose markup is
    // fetched after this file has run.
    $(document).on('change', '#apionly', function() {
        if (!$(this).is(':checked')) {
            return;
        }
        $('#password, #password_name')
            .val('')
            .removeClass('is-invalid')
            // validateForm() inserts the message directly after the input.
            .next('span.invalid-feedback').remove();
    }).trigger('change');
})(jQuery);
