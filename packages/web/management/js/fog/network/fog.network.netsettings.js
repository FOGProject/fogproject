(function($) {
  // The Network Settings form under Network. Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention, so nothing registers this
  // file.
  //
  // The form is a plain POST: sub=netsettings answers with the whole page,
  // carrying the field errors or the "Saved" line. But disableFormDefaults()
  // in fog.common.js preventDefaults the submit event of every form, so the
  // Save button posted nothing. HTMLFormElement.submit() fires no submit
  // event, so it posts past that block (the fogPostDownload() precedent).
  // The form prints its own _csrf field, so the bootstrap-csrf.js listener
  // that is skipped here is not needed.
  $('#netsettings-form').on('submit', function() {
    this.submit();
  });
})(jQuery);
