(function($) {
  // The DNS Names forms under Network. Auto-loaded by the
  // js/fog/<node>/fog.<node>.<sub>.js convention, so nothing registers this
  // file.
  //
  // The forms are plain POSTs: sub=netdns answers with the whole page,
  // carrying the refusal or the "Requested" line. But disableFormDefaults()
  // in fog.common.js preventDefaults the submit event of every form, so the
  // buttons posted nothing. HTMLFormElement.submit() fires no submit event,
  // so it posts past that block, as fog.network.netsettings.js does. Each form
  // prints its own _csrf field, so the bootstrap-csrf.js listener that is
  // skipped here is not needed.
  $('#netdns-add-form, .netdns-remove-form').on('submit', function() {
    this.submit();
  });
})(jQuery);
