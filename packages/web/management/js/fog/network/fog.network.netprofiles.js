(function($) {
  // Network profiles (#2313). Auto-loaded by the js/fog/<node>/fog.<node>.<sub>.js
  // convention on the Profiles page, and on no other page.
  //
  // The page posts the chosen file twice, as an upload: Preview, then Apply.
  // The server reads the file again for Apply and decides from that, never
  // from the preview. The digest in the second post names the file that was
  // previewed, so a different file is refused. The preview is markup that the
  // server escaped; every value of the file went through Initiator::e().
  var url = '../management/index.php?node=network&sub=netprofiles',
    file = $('#profile-file'),
    result = $('#profile-result'),
    previewBtn = $('#profilePreview'),
    applyBtn = $('#profileApply'),
    digest = '';

  // Preview is the primary button until a preview with something to write is
  // on the page. Then Apply is the primary button, on the right.
  function showApply(on) {
    applyBtn.toggleClass('d-none', !on);
    previewBtn
      .toggleClass('btn-primary', !on)
      .toggleClass('btn-secondary', on);
  }
  function reset() {
    digest = '';
    result.empty();
    showApply(false);
  }
  function send(action, btn) {
    var data = new FormData();
    if (!file[0] || !file[0].files.length) {
      $.notify('Network Profile', 'Choose a profile file.', 'warning');
      return;
    }
    data.append('file', file[0].files[0]);
    data.append('action', action);
    if (action === 'apply') {
      data.append('digest', digest);
    }
    btn.prop('disabled', true);
    // The fifth argument, false, is apiCall's FormData mode (processData).
    // Without it jQuery tries to serialize the FormData and throws.
    $.apiCall('post', url, data, function(err, res) {
      btn.prop('disabled', false);
      if (err || !res) {
        // A refusal has shown its message. A stale digest has nothing to apply.
        showApply(false);
        return;
      }
      result.html(res.html || '');
      if (action === 'preview') {
        digest = res.digest || '';
        showApply(digest !== '' && res.writes > 0);
        return;
      }
      // Applied. Another apply of the same preview would find only Same.
      digest = '';
      showApply(false);
    }, false);
  }

  file.on('change', function() {
    var name = this.files.length ? this.files[0].name : '';
    $('#profile-form .filedisp').val(name);
    reset();
  });
  previewBtn.on('click', function(e) {
    e.preventDefault();
    send('preview', $(this));
  });
  applyBtn.on('click', function(e) {
    e.preventDefault();
    send('apply', $(this));
  });
})(jQuery);
