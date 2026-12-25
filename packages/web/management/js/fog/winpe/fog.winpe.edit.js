/**
 * The WinPE Boot Media edit page (#2914): the General tab only.
 *
 * Update posts the name, the description and any file chosen. A chosen file
 * replaces the stored one. The file inputs are cleared after a save, so the
 * next Update does not send the same file again. When a file was replaced the
 * page reloads, so the server draws the "Stored: N bytes, SHA-256" lines for
 * the new files (the certificates pane refreshes the same way).
 */
(function($) {
  $.registerGeneralTab({
    nameInputSel: '#winpe',
    formSel: '#winpe-general-form',
    onSuccess: function() {
      // "Use for WIM imaging" can change what the box shows (#3670).
      $('#wim-readiness').trigger('fogWimReadinessLoad');
      var files = $('#winpe-general-form input[type="file"]');
      var replaced = files.filter(function() {
        return '' !== this.value;
      }).length > 0;
      files.val('');
      if (replaced) {
        location.reload();
      }
    }
  });
})(jQuery);
