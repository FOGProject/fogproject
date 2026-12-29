(function($) {
  var openers = $('#updatemacs, #deletemacs'),
    noAnswer = $('#maclistNoAnswer');

  // Wires one dialog. The IDs of its parts start with the ID of its opener,
  // and data is what its Confirm posts.
  function wireDialog(id, data) {
    var modal = $('#' + id + 'modal'),
      confirmBtn = $('#' + id + 'Confirm'),
      cancelBtn = $('#' + id + 'Cancel'),
      progress = $('#' + id + 'Progress'),
      reason = $('#' + id + 'Reason'),
      running = false;

    function setRunning(on) {
      running = on;
      confirmBtn.add(cancelBtn).prop('disabled', on);
      progress.toggleClass('d-none', !on);
      if (on) {
        reason.addClass('d-none').empty();
      }
    }

    $('#' + id).on('click', function(e) {
      e.preventDefault();
      openers.prop('disabled', true);
      reason.addClass('d-none').empty();
      setRunning(false);
      modal.modal('show');
    });
    cancelBtn.on('click', function(e) {
      e.preventDefault();
      $.hideModal(modal);
    });
    // Esc, a click beside the dialog and Cancel all end here. None of them
    // may take the dialog away while its request runs.
    modal.on('hide.bs.modal', function(e) {
      if (running) {
        e.preventDefault();
      }
    });
    modal.on('hidden.bs.modal', function() {
      openers.prop('disabled', false);
    });
    confirmBtn.on('click', function(e) {
      e.preventDefault();
      setRunning(true);
      Pace.ignore(function() {
        $.ajax({
          url: '../management/index.php?node='+Common.node+'&sub='+Common.sub,
          type: 'post',
          data: data,
          dataType: 'json',
          success: function(res) {
            // The buttons stay off while the dialog fades out. The opener
            // turns them on again.
            running = false;
            $('#lookupcount').text(res.count);
            $.hideModal(modal);
            $.notifyFromAPI(res, false);
          },
          error: function(jqXHR) {
            var res = jqXHR.responseJSON;
            if (!res || !res.error) {
              res = {title: noAnswer.data('title'), error: noAnswer.text()};
            }
            setRunning(false);
            if (res.count !== undefined) {
              $('#lookupcount').text(res.count);
            }
            reason.text(res.error).removeClass('d-none');
            // The button lost the focus when it was turned off, and Esc works
            // only with the focus in the dialog.
            confirmBtn.trigger('focus');
            $.notifyFromAPI(res, jqXHR);
          }
        });
      });
    });
  }

  wireDialog('updatemacs', {update: '1'});
  wireDialog('deletemacs', {clear: '1'});
})(jQuery);
