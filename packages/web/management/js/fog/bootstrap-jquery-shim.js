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

  // Closing a dialog is final, also while it fades.
  //
  // Bootstrap drops a hide() during the fade-in, without an event. And the
  // buttons of a dialog still work during its fade-out. So Cancel and a fast
  // click on the other button still sent what the user had canceled. This
  // covers every dialog: core, plugins and bootbox.
  var show = bs.Modal.prototype.show,
    hide = bs.Modal.prototype.hide,
    opens = function (inst) { return inst._isShown && inst._isTransitioning; },
    closes = function (inst) {
      return inst._isTransitioning && (inst._fogClosing || !inst._isShown);
    };
  bs.Modal.prototype.show = function () {
    // A close that waits belongs to the opening before this one.
    if (!this._isShown && !this._isTransitioning) {
      this._fogClosing = false;
    }
    return show.apply(this, arguments);
  };
  bs.Modal.prototype.hide = function () {
    var inst = this, event = window.event;
    if (!opens(inst)) {
      return hide.apply(inst, arguments);
    }
    // The second click of a double click lands beside the dialog that the
    // first one opened. It does not close that dialog.
    if (inst._fogClosing || (event && event.type === 'click' && event.target === inst._element)) {
      return;
    }
    inst._fogClosing = true;
    // Not through jQuery: a page can remove the jQuery handlers of a dialog.
    inst._element.addEventListener('shown.bs.modal', function () {
      if (inst._fogClosing) {
        inst._fogClosing = false;
        inst.hide();
      }
    }, {once: true});
  };
  // On window, in the capture phase: before the handlers of the dialog, and
  // before Bootstrap, which closes on a click of Cancel in that phase too.
  ['click', 'submit', 'keydown'].forEach(function (type) {
    window.addEventListener(type, function (e) {
      var modal = e.target.closest && e.target.closest('.modal'),
        inst = modal && bs.Modal.getInstance(modal);
      if (inst && closes(inst) && (type !== 'keydown' || e.key === 'Enter')) {
        e.preventDefault();
        e.stopImmediatePropagation();
      }
    }, true);
  });
  // The focus is not in the dialog during its fade-in, so Bootstrap does not
  // see Escape.
  window.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') {
      return;
    }
    // Not .modal.show: the class comes after the fade of the backdrop.
    document.querySelectorAll('.modal').forEach(function (modal) {
      var inst = bs.Modal.getInstance(modal);
      if (!inst || !opens(inst)) {
        return;
      }
      if (inst._config.keyboard) {
        inst.hide();
      } else {
        // bootbox turns the key off and handles it by this event. Any other
        // dialog has no handler for it, and stays open.
        $(modal).trigger('escape.close.bb');
      }
    });
  });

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
