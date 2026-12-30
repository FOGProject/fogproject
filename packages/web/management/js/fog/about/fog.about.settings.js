(function($) {
  var base = '../management/index.php?node=' + Common.node,
    saveAction = base + '&sub=' + Common.sub,
    contentUrl = base + '&sub=settingsContent',
    cacheAction = base + '&sub=',
    method = 'post',
    activeCat = null;

  // Relayout sliders that live in a now-visible panel. bootstrap-slider
  // measures width at init time, so any slider built while its panel was
  // hidden renders at zero width until relaid out.
  // The instance lives on the original input, which bootstrap-slider hides
  // behind its own div.slider; calling relayout on that div logged "cannot
  // call methods on slider prior to initialization" for every slider shown.
  function relayoutVisibleSliders() {
    $('#settings-content input.slider').each(function() {
      if (!$(this).data('slider')
        || !$(this).closest('.settings-row').is(':visible')) {
        return;
      }
      try {
        $(this).slider('relayout');
      } catch (e) {}
    });
  }

  // Each category badge counts the settings that apply now (#3385). The
  // server counts the setting rows, so the email test rows, outside the
  // fieldset, stay out. A category with none left shows its line instead.
  function countSettings() {
    $('#settings-content .settings-panel').each(function() {
      var cat = $(this).attr('data-cat'),
        count = $(this).find('fieldset .settings-row').filter(function() {
          return !$(this).closest('.settings-when.d-none').length;
        }).length;
      $('#settings-nav a').filter(function() {
        return $(this).attr('data-cat') === cat;
      }).find('.badge').text(count);
      $(this).find('.settings-empty-note').toggleClass('d-none', count !== 0);
    });
  }

  function isMobile() {
    return window.matchMedia
      && window.matchMedia('(max-width: 767px)').matches;
  }

  // Select a category. On desktop this is the single visible panel; on mobile
  // it is the expanded accordion section. Visibility itself is driven by CSS
  // off the .active class + the .searching mode flag. Falls back to the first
  // category when the requested one is gone (e.g. after a body reload).
  function showCategory(cat) {
    var $navItems = $('#settings-nav li'),
      matched = false;
    $navItems.removeClass('active');
    $navItems.each(function() {
      if ($(this).find('a').attr('data-cat') === cat) {
        $(this).addClass('active');
        matched = true;
      }
    });
    if (!matched) {
      var $first = $navItems.first();
      cat = $first.find('a').attr('data-cat');
      $first.addClass('active');
    }
    activeCat = cat;
    $('.settings-layout').removeClass('searching');
    // A search leaves d-none on each panel with no match.
    $('.settings-panel').removeClass('d-none').each(function() {
      $(this).toggleClass('active', $(this).attr('data-cat') === cat);
    });
    $('.settings-noresults').addClass('d-none');
    relayoutVisibleSliders();
  }

  // Filter rows across every category by a search term. Empty term restores
  // single-category nav mode.
  function applySearch(term) {
    term = (term || '').trim().toLowerCase();
    if (term === '') {
      $('.settings-row').removeClass('d-none');
      $('.settings-panel').removeClass('d-none');
      showCategory(activeCat);
      return;
    }
    $('.settings-layout').addClass('searching');
    $('#settings-nav li').removeClass('active');
    var anyVisible = false;
    $('.settings-panel').each(function() {
      var $panel = $(this),
        anyRow = false,
        // A term that names the category ("Rebranding") shows every row in
        // it, as unisearch's category match does.
        catHit = ($panel.attr('data-cat') || '').toLowerCase()
          .indexOf(term) !== -1;
      $panel.find('.settings-row').each(function() {
        var hay = $(this).attr('data-search') || '';
        if (catHit || hay.indexOf(term) !== -1) {
          $(this).removeClass('d-none');
          anyRow = true;
        } else {
          $(this).addClass('d-none');
        }
      });
      $panel.toggleClass('d-none', !anyRow);
      if (anyRow) {
        anyVisible = true;
      }
    });
    $('.settings-noresults').toggleClass('d-none', anyVisible);
    relayoutVisibleSliders();
  }

  // Reload the settings body fragment after a save so derived values and any
  // server-side normalization are reflected, then restore the view state.
  // Runs after a save. A notice above the page can ask for this setting, so
  // the notices are checked again too.
  function reloadSettings() {
    $.fogLoadNotices(true);
    $.get(contentUrl, function(html) {
      $('#settings-content').html(html);
      initSettings();
      var term = $('#settings-search').val();
      if (term && term.trim() !== '') {
        applySearch(term);
      } else {
        showCategory(activeCat);
      }
    });
  }

  // #3135: FOG_SERVER_LABEL and FOG_SERVER_COLOR are rendered in the page
  // shell (badge, header stripe, title prefix), outside the settings
  // fragment. After either is saved, fetch the server's own identity and
  // apply it, so the page and a fresh load cannot disagree. An empty value
  // gives what the shell renders for it: no stripe, a plain secondary badge,
  // no badge at all, no title prefix.
  function applyServerIdentity(id) {
    var $nav = $('nav.app-header'),
      $holder = $('.fog-server-identity'),
      $badge = $holder.find('.badge'),
      prefix, title;
    $nav.css('border-top', id.color ? '4px solid ' + id.color : '');
    if (!id.label) {
      $badge.remove();
    } else {
      if (!$badge.length) {
        $badge = $('<span class="badge"></span>').prependTo($holder);
      }
      $badge.text(id.label);
      if (id.color) {
        $badge.removeClass('text-bg-secondary').css({
          'background-color': id.color,
          'color': id.textColor
        });
      } else {
        $badge.addClass('text-bg-secondary').css({
          'background-color': '',
          'color': ''
        });
      }
    }
    // The shell title is "<label> · <page> | FOG Project"; the label it
    // was rendered with sits on the holder as data-label.
    prefix = $holder.attr('data-label') ? $holder.attr('data-label') + ' \u00b7 ' : '';
    title = document.title;
    if (prefix && title.indexOf(prefix) === 0) {
      title = title.slice(prefix.length);
    }
    $holder.attr('data-label', id.label);
    document.title = (id.label ? id.label + ' \u00b7 ' : '') + title;
  }

  function refreshServerIdentity(el) {
    // The setting key is the input's id. Its name is the setting's row id
    // ("4416"), so matching on name never fired.
    var key = el.id;
    if (key !== 'FOG_SERVER_LABEL' && key !== 'FOG_SERVER_COLOR') {
      return;
    }
    $.get(base + '&sub=serverIdentityJson', applyServerIdentity, 'json');
  }

  // Settings whose row carries the .settings-refresh-note icon only take
  // effect after a full page reload (see fogconfigurationpage.page.php). On a
  // successful save, follow the server's "saved" toast with a reminder so the
  // user isn't left wondering why nothing changed. Call before reloadSettings()
  // while the source element is still in the DOM.
  function maybeNudgeRefresh(el) {
    if (!$(el).closest('.settings-row').find('.settings-refresh-note').length) {
      return;
    }
    $.notify(
      'Reload required',
      'This setting takes effect after you reload the page. A hard refresh '
        + '(Ctrl+F5, or Cmd+Shift+R) may be required.',
      'info'
    );
  }

  // FOG_USER_VALIDPASSCHARS is the regular expression the User page tests
  // every password against, in JavaScript. A pattern that does not compile
  // here, or matches none of these probes, blocks every local password
  // change (#2513). The server runs the same check in PCRE, which reads a
  // few constructs differently ([[:alpha:]], \A), so this one runs in the
  // dialect that the User page uses. The probes are the list
  // PasswordPolicy::patternProbes() builds; keep the two in step.
  function passwordPatternProbes() {
    var classes = [
        'abcdefghijklmnopqrstuvwxyz',
        'ABCDEFGHIJKLMNOPQRSTUVWXYZ',
        '0123456789',
        '!@#$%^&*()-_=+[]{};:\'",.<>/?\\|`~ '
      ],
      probes = [];
    for (var mask = 1; mask < 16; mask++) {
      var set = classes.filter(function(c, bit) { return mask & (1 << bit); });
      for (var first = 0; first < set.length; first++) {
        var order = set.slice(first).concat(set.slice(0, first)),
          probe = '';
        for (var i = 0; probe.length < 128; i++) {
          for (var c = 0; c < order.length; c++) {
            probe += order[c].charAt(i % order[c].length);
          }
        }
        for (var len = 1; len <= 128; len++) {
          probes.push(probe.substring(0, len));
        }
      }
    }
    return probes;
  }
  function passwordPatternError(pattern) {
    var regex;
    if (pattern === '') {
      return null;
    }
    try {
      regex = new RegExp(pattern);
    } catch (err) {
      return 'This is not a valid regular expression.';
    }
    // PasswordPolicy::PCRE_ONLY: \A, \z, \p and the like
    // are plain letters here, and [[:alpha:]] is a set of characters, so
    // the pattern asks for something other than it says.
    if (/(?:^|[^\\])(?:\\\\)*\\[AaCeEFgGhHiIjJkKlLmMNoOpPqQRTUVXyYzZ]|\[\[:/.test(pattern)) {
      return 'This uses syntax that the browser reads differently, such as '
        + '\\A, \\z, \\p or [[:alpha:]].';
    }
    var probes = passwordPatternProbes();
    for (var p = 0; p < probes.length; p++) {
      if (regex.test(probes[p])) {
        return null;
      }
    }
    return 'No password matches this pattern. It is a regular expression, '
      + 'not a list of allowed characters. The default (?=.*){4,} accepts '
      + 'any password.';
  }

  function saveCheckbox(el, val) {
    var opts = {};
    opts[$(el).attr('name')] = val;
    $.apiCall(method, saveAction, opts, function(err) {
      if (err) {
        // As in $.checkItemUpdate(): the server changed nothing.
        el.checked = !el.checked;
        return;
      }
      maybeNudgeRefresh(el);
      reloadSettings();
    });
  }

  // Initialize plugins and (re)bind save handlers for the freshly rendered
  // body. Safe to call again after a fragment reload.
  function initSettings() {
    $('#settings-content .fog-jscolor').each(function() {
      // Each picker reads its own field (#3044). An empty color stays empty
      // (#3544): an empty FOG_SERVER_COLOR means "no color".
      new jscolor(this, {'required': false});
    });
    $('#settings-content .slider').slider();
    // A slider draws its own handle, which a disabled fieldset does not stop.
    $('#settings-content fieldset[disabled] input.slider').slider('disable');
    $('#settings-content [data-bs-toggle="tooltip"]').tooltip();
    $('#settings-content :password').each(function() {
      if (!$(this).prev().hasClass('input-group-text')) {
        $(this).before(
          '<span class="input-group-text">'
          + '<i class="far fa-eye-slash fogpasswordeye"></i></span>'
        );
      }
    });
    // Not a field inside an input group: at full width it drops to a new line,
    // below its eye button.
    $('#settings-content .input-group,#settings-content .form-control')
      .not('.input-group > .form-control').css({
        width: '100%'
      });
    Common.iCheck('#settings-content :input');

    $('#settings-content .resettoken').off('click.fogset')
      .on('click.fogset', function(e) {
        e.preventDefault();
        Pace.ignore(function() {
          $.ajax({
            url: '../status/newtoken.php',
            dataType: 'json',
            success: function(data) {
              $('.token').val(data);
              var opts = $('.token').serialize();
              $.apiCall(method, saveAction, opts, function(err) {
                if (err) {
                  return;
                }
                // FOG keeps only a hash of the token (#3169), so this is
                // the one time it can be read. No reload: a reload would
                // clear the field before the admin copies it.
                $('.token').trigger('select');
              });
            },
            error: function() {}
          });
        });
      });

    // .settings-nosave marks the test email form and the read-only mail
    // command. They are not settings, so a change must not post them.
    $('#settings-content :input').not('.settings-nosave').each(function() {
      var ev = $(this).hasClass('slider') ? 'slideStop' : 'change';
      $(this).off(ev + '.fogset').on(ev + '.fogset', function(e) {
        e.preventDefault();
        var el = this,
          opts = new FormData(),
          url = saveAction;
        if (el.id === 'FOG_WEB_LOGO') {
          if (!el.files.length) { return; }
          // PHP drops the multipart fields when post_max_size is exceeded.
          // The query parameter still identifies the attempted upload.
          url += '&webLogoUpload=1';
        }
        if (el.id === 'FOG_USER_VALIDPASSCHARS') {
          var patternError = passwordPatternError(el.value);
          if (patternError) {
            $.notify('FOG_USER_VALIDPASSCHARS not saved', patternError, 'error');
            return;
          }
        }
        opts.append(el.name, el.files ? el.files[0] : el.value);
        $.apiCall(method, url, opts, function(err) {
          if (err) {
            return;
          }
          maybeNudgeRefresh(el);
          refreshServerIdentity(el);
          reloadSettings();
        }, false);
      });
    });
    $('#settings-content :checkbox')
      .off('change.fogset')
      .on('change.fogset', function(e) {
        if (!e.target.checked) { return; }
        saveCheckbox(this, 1);
      })
      .on('change.fogset', function(e) {
        if (e.target.checked) { return; }
        saveCheckbox(this, 0);
      });

    FogConditionalFields.apply();
    countSettings();
  }

  // Persistent handlers (chrome that survives body reloads).
  // A refused save does not reload the body, so the rows and the badges are
  // worked out on the change too. off() first: the script runs again on an
  // AJAX page change.
  $('#settings-content').off('change.fogcount').on('change.fogcount', function() {
    FogConditionalFields.apply();
    countSettings();
  });
  $('#settings-content').on('click', '#fog-web-logo-remove', function() {
    var button = this;
    $.apiCall(method, saveAction, {FOG_WEB_LOGO: 'remove'}, function(err) {
      if (err) {
        return;
      }
      maybeNudgeRefresh(button);
      reloadSettings();
    });
  });
  $('#settings-content').on('click', '#settings-nav a', function(e) {
    e.preventDefault();
    $('#settings-search').val('');
    $('.settings-row').removeClass('d-none');
    showCategory($(this).attr('data-cat'));
  });
  // Mobile accordion: the panel title toggles its own section. No-op on
  // desktop (the side-nav drives selection there) and while searching.
  $('#settings-content').on('click', '.settings-panel-title', function() {
    if (!isMobile() || $('#settings-search').val().trim() !== '') {
      return;
    }
    var cat = $(this).attr('data-cat');
    if (cat === activeCat) {
      activeCat = null;
      $('.settings-panel').removeClass('active');
      $('#settings-nav li').removeClass('active');
      return;
    }
    showCategory(cat);
  });
  $('#settings-search').on('input', function() {
    applySearch($(this).val());
  });
  $('#settings-search-clear').on('click', function(e) {
    e.preventDefault();
    $('#settings-search').val('');
    applySearch('');
  });
  $('#settings-cache-flush').off('click').on('click', function(e) {
    e.preventDefault();
    $.apiCall('post', cacheAction + 'cacheFlushPost', {});
  });
  $('#settings-cache-refresh').off('click').on('click', function(e) {
    e.preventDefault();
    $.apiCall('post', cacheAction + 'cacheRefreshPost', {});
  });
  // Delegated: the button lives in the body that reloadSettings() replaces.
  $('#settings-content').on('click', '#settings-test-email', function(e) {
    e.preventDefault();
    $.apiCall('post', cacheAction + 'testEmail', {
      to: $('#settings-test-email-to').val()
    });
  });

  initSettings();
  // ?cat= opens one category (the old iPXE Menu Configuration URL lands on
  // FOG Boot Settings); an unknown or absent one falls back to the first.
  showCategory($_GET['cat'] || null);
  if (Common.search && Common.search.length > 0) {
    $('#settings-search').val(Common.search);
    applySearch(Common.search);
  }
})(jQuery);
