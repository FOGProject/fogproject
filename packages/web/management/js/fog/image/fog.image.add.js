(function($) {
    $('#image-create-form').wireCreateForm();
    $('.imagepath-input').on('keyup change blur focus focusout', function(e) {
        var start = this.selectionStart,
            end = this.selectionEnd;
        this.value = this.value.replace(/[^\w+\/\.\-]/g,'');
        this.setSelectionRange(start,end);
        e.preventDefault();
    });
    if ($('.imagepath-input').val().length <= 0) {
        $('.imagename-input').on('keyup change blur focus focusout', function(e) {
            $('.imagepath-input').val(this.value).trigger('change');
        });
    }
    $('.slider').slider();
    // A WIM image (#3029) has no image type, partition, Image Manager or
    // compression, and cannot be offered for remote pull, so the form hides
    // those rows while WIM is chosen. WIM Compression (#3384) shows only then.
    // Hidden fields still post their values.
    var showEngineFields = function() {
        var wim = 'wim' === $('#engine').val();
        $.each(
            ['imagetype', 'imagepartitiontype', 'imagemanage', 'compression', 'allowRemotePull'],
            function(i, field) {
                $('label[for="' + field + '"]').closest('.row').toggleClass('d-none', wim);
            }
        );
        $('label[for="wimCompress"]').closest('.row').toggleClass('d-none', !wim);
        if (wim) {
            $('#allowRemotePull').prop('checked', false);
        }
    };
    $('#engine').on('change', showEngineFields);
    showEngineFields();
    var image = $('#image'),
        path = $('#path');
    if (path.val().length == 0 || path.val() == null) {
        image.mirror(path, /[^\w+\/\.-]/g);
    }
    path.on('change', function(e) {
        var start = this.selectionStart,
            end = this.selectionEnd;
        this.value = this.value.replace(/[^\w+\/\.-]/g);
        this.setSelectionRange(start, end);
    });
})(jQuery);
