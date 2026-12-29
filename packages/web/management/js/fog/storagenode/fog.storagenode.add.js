(function($) {
    var jscolors = $('.fog-jscolor');
    if ($(jscolors).length !== 0) {
        $(jscolors).each((index, element) => {
            // The picker reads the field. An empty color stays empty (#3544).
            new jscolor(element, {'required': false});
        });
    }
    $('#storagenode-create-form').wireCreateForm();
})(jQuery);
