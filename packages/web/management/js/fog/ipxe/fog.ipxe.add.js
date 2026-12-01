(function($) {
    var form = $('#ipxe-create-form'),
        // The script editor: line numbers and the label check (#2260).
        editor = form.find('[name="params"]').ipxeScriptEditor();
    form.wireCreateForm({
        mode: 'clear',
        // The clear empties the textarea; the editor shows it empty too.
        onSuccess: function() {
            if (editor) {
                editor.reset();
            }
        }
    });
})(jQuery);
