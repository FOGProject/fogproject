/**
 * The Secure Boot page: the Copy button of each certificate fingerprint.
 *
 * Bound on the buttons themselves, which FOG's own navigation replaces with
 * the page. So a second visit does not bind twice.
 */
(function($) {
  $('.secureboot-copy').on('click', async function() {
    var field = document.getElementById(this.getAttribute('data-field')),
      status = $('#' + field.id + '-status'),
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
})(jQuery);
