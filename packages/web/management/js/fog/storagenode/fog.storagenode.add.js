(function($) {
    var jscolors = $('.fog-jscolor');
    if ($(jscolors).length !== 0) {
        $(jscolors).each((index, element) => {
            let color = $('#graphcolor').val();
            // An empty color stays empty (#3544).
            new jscolor(element, color ? {'value': color} : {'required': false});
        });
    }
    $('#storagenode-create-form').wireCreateForm();
})(jQuery);
