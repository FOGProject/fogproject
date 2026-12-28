(function($) {
    $('#image-create-form').wireCreateForm();
    $('.imagepath-input').on('keyup change blur focus focusout', function(e) {
        var start = this.selectionStart,
            end = this.selectionEnd;
        this.value = this.value.replace(/[^\w+\/\.\-]/g,'');
        this.setSelectionRange(start,end);
        e.preventDefault();
    });
    $('.slider').slider();
    $('#image-create-form').initImagePoolUI();
    // The path follows the name until the user changes the path.
    $('#image').mirror('#path', /[^\w+\.-]/g);
})(jQuery);
