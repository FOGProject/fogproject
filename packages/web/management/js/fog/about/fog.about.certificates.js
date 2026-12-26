/**
 * The Certificates page: import a root CA, remove one, bring your own web
 * server certificate (adopt, sign a request, or upload), set the install
 * preferences.
 *
 * Everything here posts to ?node=about&sub=certificates, which Authorization
 * gates on system.pki for POST and settings.view for GET. A viewer without the
 * grant is served the same page with the controls absent, so nothing below
 * needs to reason about permissions -- the elements simply are not there.
 *
 * The downloads are plain links and deliberately have no JavaScript: they are
 * ordinary GETs that stream a file, so a middle-click or a right-click-save
 * behaves the way an administrator expects.
 */
(function($) {
  var rootForm = $('#pki-root-form'),
    importBtn = $('#pki-import-root'),
    clearBtn = $('#pki-clear-root'),
    leafForm = $('#pki-leaf-form'),
    adoptBtn = $('#pki-adopt-leaf'),
    leafBtn = $('#pki-import-leaf'),
    csrForm = $('#pki-csr-form'),
    csrBtn = $('#pki-make-csr'),
    csrInstallBtn = $('#pki-install-csr');

  $('#pki-copy-web-spki').on('click', async function() {
    var field = document.getElementById('pki-web-spki'),
      status = $('#pki-web-spki-copy-status'),
      copied = false;

    status.text('');
    try {
      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(field.value);
        copied = true;
      } else {
        // The Clipboard API is unavailable on an HTTP management page.
        field.focus();
        field.select();
        copied = document.execCommand('copy');
      }
    } catch (e) {
      copied = false;
    }
    status.text(this.getAttribute(copied ? 'data-copied' : 'data-copy-failed'));
  });

  rootForm.on('submit', function(e) {
    e.preventDefault();
  });

  leafForm.on('submit', function(e) {
    e.preventDefault();
  });

  csrForm.on('submit', function(e) {
    e.preventDefault();
  });

  csrBtn.on('click', function(e) {
    e.preventDefault();
    // Only worth a confirmation when a request is already pending: a new one
    // makes a new key, and a certificate the CA is still signing for the old
    // request will be refused afterward.
    if (csrInstallBtn.length && !window.confirm(
      'Generate a new signing request? The pending one is replaced along '
      + 'with its key, so a certificate issued from it would be refused.'
    )) {
      return;
    }
    csrBtn.prop('disabled', true);
    // The optional details ride along with the action. Collected by id rather
    // than serialized from a form, because these fields sit in the card that
    // routes one and two share and must not be dragged in by route three's
    // upload form -- and an empty field is simply not sent, which is what
    // makes an untouched form ask for FOG's own derived request.
    var payload = {action: 'makeLeafCsr'};
    $.each({
      csrcn: '#pki-csrcn',
      csro: '#pki-csro',
      csrou: '#pki-csrou',
      csrl: '#pki-csrl',
      csrst: '#pki-csrst',
      csrc: '#pki-csrc',
      csrnames: '#pki-csrnames'
    }, function(key, sel) {
      var el = $(sel);
      if (el.length && $.trim(el.val()) !== '') {
        payload[key] = el.val();
      }
    });
    $.apiCall('post', csrForm.attr('action'), payload,
      function(err) {
        csrBtn.prop('disabled', false);
        if (err) {
          return;
        }
        $.reloadKeepingToasts();
      });
  });

  csrInstallBtn.on('click', function(e) {
    e.preventDefault();
    if (!window.confirm(
      'Install the certificate issued from the pending request, and serve '
      + 'it? The web server is reloaded, so this takes effect now.'
    )) {
      return;
    }
    csrInstallBtn.prop('disabled', true);
    // processForm carries the file inputs and the hidden action together; no
    // key travels, the pair is the one the server generated.
    csrForm.processForm(function(err) {
      csrInstallBtn.prop('disabled', false);
      if (err) {
        return;
      }
      $.reloadKeepingToasts();
    });
  });

  importBtn.on('click', function(e) {
    e.preventDefault();
    // processForm builds a FormData from the form element itself, which is
    // what carries the uploaded file and the hidden action field together.
    rootForm.processForm(function(err) {
      if (err) {
        return;
      }
      // Reload rather than patch the card in place: an import changes the
      // chain table, the trust-anchor bundle's certificate count and whether
      // the Remove button exists. Re-rendering by hand would be three places
      // to keep in step with the server's own view of the same thing.
      $.reloadKeepingToasts();
    });
  });

  clearBtn.on('click', function(e) {
    e.preventDefault();
    if (!window.confirm(
      'Stop trusting the imported root CA on this server?'
    )) {
      return;
    }
    clearBtn.prop('disabled', true);
    $.apiCall('post', rootForm.attr('action'), {action: 'clearRoot'},
      function(err) {
        clearBtn.prop('disabled', false);
        if (err) {
          return;
        }
        $.reloadKeepingToasts();
      });
  });

  adoptBtn.on('click', function(e) {
    e.preventDefault();
    if (!window.confirm(
      'Serve the certificate in the customizations directory instead of the '
      + 'one FOG issued? The web server is reloaded, so this takes effect now.'
    )) {
      return;
    }
    adoptBtn.prop('disabled', true);
    $.apiCall('post', leafForm.attr('action'), {action: 'adoptCustomLeaf'},
      function(err) {
        adoptBtn.prop('disabled', false);
        if (err) {
          return;
        }
        $.reloadKeepingToasts();
      });
  });

  leafBtn.on('click', function(e) {
    e.preventDefault();
    if (!window.confirm(
      'Upload this certificate and its private key, and serve it? The key '
      + 'passes through the web application for this one request. If it is a '
      + 'wildcard, it covers hosts other than this server.'
    )) {
      return;
    }
    leafBtn.prop('disabled', true);
    // processForm builds the FormData from the form element, so the four file
    // inputs, the passphrase and the hidden action all travel in one POST --
    // the helper needs them under a single request id.
    leafForm.processForm(function(err) {
      leafBtn.prop('disabled', false);
      if (err) {
        return;
      }
      // Reloaded rather than patched: adopting a certificate changes the chain
      // table, the derived "managed elsewhere" state, whether the key-exposure
      // alarm fires, and this tab's own summary of the directory.
      $.reloadKeepingToasts();
    });
  });

  // One handler for ALL FOUR switches, the netboot transport included -- it
  // used to need its own because it was a select posting a word. It is a
  // switch now and posts the same flag as the rest; the page turns that flag
  // into `https` or `auto` on the way to the helper, because "force https" is
  // the yes/no this row actually asks. Each posts only its own key, so two
  // administrators changing different preferences cannot overwrite each
  // other's -- the helper rewrites a single line of .fogsettings per call.
  $('.pki-pref').on('change', function() {
    var box = $(this),
      wanted = box.prop('checked');
    box.prop('disabled', true);
    $.apiCall('post', box.data('action'), {
      action: 'setPreference',
      key: box.data('key'),
      value: wanted ? 1 : ''
    }, function(err) {
      box.prop('disabled', false);
      if (err) {
        // Put the control back to what the server still holds. Leaving it
        // showing the rejected value is the worse failure here: the whole
        // point of the card is to say what the next installer run will do,
        // and a switch that lies about that is worse than no switch.
        box.prop('checked', !wanted);
      }
    });
  });
})(jQuery);
