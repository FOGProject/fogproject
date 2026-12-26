/**
 * The WinPE Boot Media edit page (#2914): the General tab only.
 *
 * Update posts the name, the description and any file chosen. A chosen file
 * replaces the stored one. The file inputs are cleared after a save, so the
 * next Update does not send the same file again. The answer of a save with
 * files holds the new "Stored: N bytes, SHA-256" line of each file, and the
 * page stays open (#3841).
 */
(function($) {
  $.registerGeneralTab({
    nameInputSel: '#winpe',
    formSel: '#winpe-general-form',
    onSuccess: function(data) {
      // "Use for WIM imaging" can change what the box shows (#3670).
      $('#wim-readiness').trigger('fogWimReadinessLoad');
      $('#winpe-general-form input[type="file"]').val('');
      // Each line is HTML that the server escaped (_fileHelp()).
      $.each((data && data.fileHelp) || {}, function(key, line) {
        $('#winpe-help-' + key).replaceWith(line);
      });
    }
  });
})(jQuery);
