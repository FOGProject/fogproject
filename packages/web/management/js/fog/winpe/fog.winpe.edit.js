/**
 * The WinPE Boot Media edit page (#2914): the General tab only.
 *
 * Update posts the name, the description and any file chosen. A chosen file
 * replaces the stored one. The file inputs are cleared after a save, so the
 * next Update does not send the same file again.
 */
(function($) {
  $.registerGeneralTab({
    nameInputSel: '#winpe',
    formSel: '#winpe-general-form',
    onSuccess: function() {
      $('#winpe-general-form input[type="file"]').val('');
    }
  });
})(jQuery);
