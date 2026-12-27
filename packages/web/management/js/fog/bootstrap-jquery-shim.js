/**
 * Bootstrap 5 jQuery compatibility shim.
 *
 * Bootstrap 5 dropped the jQuery plugin API ($.fn.modal/.tab/.tooltip) and the
 * jQuery event aliases. FOG has ~180 jQuery `.modal('show'|'hide')` call sites,
 * a handful of `.tooltip()`/`.tab('show')` calls, and code that binds the
 * `show/shown/hide/hidden.bs.modal` events via jQuery `.on()`. Rather than
 * rewrite every call site, this shim re-implements those jQuery methods on top
 * of the native `bootstrap.*` component API. The `.on('*.bs.modal')` handlers
 * need no help: Bootstrap fires those events through jQuery itself.
 *
 * Loaded after bootstrap5.bundle and jQuery, before any FOG JS.
 */
(function ($) {
  if (!$ || !window.bootstrap) {
    return;
  }
  var bs = window.bootstrap;

  // Do not re-trigger the component events here. Bootstrap 5 already fires
  // each one as a jQuery event when jQuery is on the page, so a second trigger
  // ran every .on('*.bs.modal') handler twice (#3709).
  $.fn.modal = function (arg) {
    return this.each(function () {
      var config = (typeof arg === 'object' && arg) ? arg : {};
      var inst = bs.Modal.getOrCreateInstance(this, config);
      if (arg === undefined) {
        inst.show();
      } else if (typeof arg === 'string') {
        if (typeof inst[arg] === 'function') {
          inst[arg]();
        }
      } else if (typeof arg === 'object' && arg.show) {
        // Mirror legacy `.modal({show:true})`. registerModal passes show:false,
        // so the common init path only constructs the instance here.
        inst.show();
      }
    });
  };

  $.fn.tab = function (arg) {
    return this.each(function () {
      var inst = bs.Tab.getOrCreateInstance(this);
      if (arg === 'show' || arg === undefined) {
        inst.show();
      } else if (typeof arg === 'string' && typeof inst[arg] === 'function') {
        inst[arg]();
      }
    });
  };

  $.fn.tooltip = function (arg) {
    return this.each(function () {
      var config = (typeof arg === 'object' && arg) ? arg : {};
      var inst = bs.Tooltip.getOrCreateInstance(this, config);
      if (typeof arg === 'string' && typeof inst[arg] === 'function') {
        inst[arg]();
      }
    });
  };
})(jQuery);
