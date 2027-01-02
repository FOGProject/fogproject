/**
 * The Remote FOG Servers page (ADR 0055, slice 3b).
 *
 * One card per server, drawn from one JSON list. The card shows the next
 * step for the server's state: confirm the pin, save a token, then list the
 * source's images and pull them. A token is write-only: the box is cleared
 * after every save and the list never holds a token. The images, groups,
 * snapins and printers of a source are asked live when the administrator opens
 * their list, a table in the card. Nothing here polls.
 * Every value from the server is escaped before it goes into markup.
 */
(function($) {
  var root = $('#remoteserver-cards'),
    addBtn = $('#remoteserver-add'),
    modal = $('#remoteserver-pull-modal'),
    editModal = $('#remoteserver-edit-modal'),
    base = '../management/index.php?node=' + Common.node + '&sub=',
    // The image that the pull dialog is open for.
    pulling = null,
    // The printer that the map or the create dialog is open for.
    mapping = null,
    editing = null,
    // The source lists that are open or load, by the key of openList().
    lists = {},
    // The keys of the lists whose posts still go out. Not on the list itself:
    // it can close, and open again, before the last answer.
    running = {},
    // The most requests for one load of a list: 100 snapins or printers in each.
    maxPages = 1000,
    // The Fix buttons of Test: action of a check => sub that makes the write.
    fixSubs = {replication: 'fixreplication', servehttps: 'fixservehttps', chunkindex: 'fixchunkindex'},
    states = {};

  if (!root.length) {
    return;
  }

  // A text from a data- attribute of the card list.
  function t(key) {
    return root.attr('data-' + key) || '';
  }

  // The server states the page tests, as the page names them (one map).
  try {
    states = JSON.parse(t('states')) || {};
  } catch (err) {
    states = {};
  }

  function e(value) {
    return $.escapeHtml(value === null || value === undefined ? '' : String(value));
  }

  function size(bytes) {
    var units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'], i = 0, n = Number(bytes) || 0;
    while (n >= 1024 && i < units.length - 1) {
      n /= 1024;
      i++;
    }
    return (i === 0 ? n : n.toFixed(1)) + ' ' + units[i];
  }

  function post(sub, data, done) {
    $.apiCall('POST', base + sub, data, done);
  }

  // A read. $.apiCall toasts every answer, and a list carries no message, so
  // it showed "Bad Response" on each reload. A read toasts only a refusal.
  function get(sub, done) {
    $.ajax({
      type: 'GET',
      url: base + sub,
      cache: false,
      dataType: 'json',
      success: function(res) {
        done(null, res);
      },
      error: function(jqXHR) {
        $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
        done(jqXHR, jqXHR.responseJSON);
      }
    });
  }

  function reloadCards() {
    get('getRemoteServerList', function(err, res) {
      if (err) {
        return;
      }
      draw(res.data || []);
      // The cards hold tabs, and the address can name one of them.
      $.openNamedTab();
    });
  }

  // effects: what a new token stops, for a server that has a token.
  function tokenSection(effects) {
    return [t('token-help')].concat(effects || []).map(function(text) { return '<p>' + e(text) + '</p>'; }).join('')
      + '<input type="password" class="form-control remoteserver-token" '
      + 'autocomplete="new-password" spellcheck="false" placeholder="' + e(t('token-placeholder')) + '">';
  }

  function tokenButton() {
    return '<button class="btn btn-primary float-end remoteserver-save-token">' + e(t('save-token')) + '</button>';
  }

  function stateSection(s) {
    var html = '';
    // The pin and the token boxes belong to buttons that need the edit right.
    if (!t('may-edit') && s.state !== states.ready) {
      return html;
    }
    if (s.state === states.pinNew || s.state === states.pinChanged) {
      html += '<p>' + e(t('pin-compare')) + '</p>';
      if (s.state === states.pinChanged) {
        html += '<p>' + e(t('pin-current')) + ' <code>' + e(s.pin) + '</code></p>';
      }
      html += '<p>' + e(t('pin-seen')) + ' <code>' + e(s.pendingPin) + '</code></p>'
        + '<input type="text" class="form-control remoteserver-pin-input" '
        + 'placeholder="' + e(t('pin-placeholder')) + '" spellcheck="false">';
    } else if (s.state === states.needsToken) {
      html += tokenSection();
    } else {
      html += '<div class="remoteserver-images"></div><div class="remoteserver-groups"></div>'
        + '<div class="remoteserver-snapins"></div><div class="remoteserver-printers"></div>';
      if (t('may-apply-export')) {
        var sites = JSON.parse(t('apply-sites') || '[]');
        var siteID = 'remoteserver-apply-site-' + e(s.id);
        if (sites.length) {
          // mt-3: the buttons of the last open list are above it.
          html += '<label class="mt-3" for="' + siteID + '">' + e(t('apply-site')) + '</label>'
            + '<select class="form-select remoteserver-apply-site" id="' + siteID + '">'
            + '<option value="">' + e(t('apply-no-site')) + '</option>';
          $.each(sites, function(i, site) {
            html += '<option value="' + e(site.id) + '">' + e(site.name) + '</option>';
          });
          html += '</select>';
        }
        html += '<label class="form-check mt-2"><input class="form-check-input remoteserver-apply-images" type="checkbox"> '
          + e(t('apply-image-assignments')) + '</label>'
          + '<label class="form-check"><input class="form-check-input remoteserver-apply-host-settings" type="checkbox"> '
          + e(t('apply-host-settings')) + '</label>'
          + '<p class="form-text">' + e(t('apply-host-settings-help')) + '</p>'
          + '<button type="button" class="btn btn-secondary mt-2 remoteserver-apply-export">'
          + e(t('apply-export')) + '</button>'
          + '<ul class="mt-2 remoteserver-apply-result" aria-live="polite"></ul>';
      }
    }
    return html;
  }

  /** The settings and the last result of the scheduled Apply. */
  function scheduleSection(s) {
    var config = s.schedule;
    if (!config || !Object.keys(config).length) {
      return '';
    }
    var status = [e(t('schedule-state-' + config.status))];
    if (config.user) {
      status.push(e(t('schedule-user')) + ' ' + e(config.user));
    }
    ['attempt', 'success', 'next'].forEach(function(key) {
      if (config[key]) {
        status.push(e(t('schedule-' + key)) + ' ' + e(new Date(config[key] * 1000).toLocaleString()));
      }
    });
    ['created', 'updated', 'conflicts', 'pending', 'missing', 'unshared',
      'snapinChanges', 'snapinPending', 'snapinWithheld', 'printerChanges', 'printerPending',
      'printerWithheld'].forEach(function(key) {
      if (config.summary && Object.prototype.hasOwnProperty.call(config.summary, key)) {
        status.push(e(t('schedule-' + key)) + ' ' + e(config.summary[key]));
      }
    });
    var sites = JSON.parse(t('apply-sites') || '[]');
    // A site that this user cannot choose must not turn into "no site" on save.
    var known = !config.site || sites.some(function(site) {
      return Number(site.id) === config.site;
    });
    var options = (known ? '' : '<option value="" selected disabled>' + e(t('schedule-choose-site')) + '</option>')
      + '<option value="0">' + e(t('apply-no-site')) + '</option>';
    sites.forEach(function(site) {
      options += '<option value="' + e(site.id) + '"' + (Number(site.id) === config.site ? ' selected' : '')
        + '>' + e(site.name) + '</option>';
    });
    return '<details class="remoteserver-schedule-details mt-3"><summary>' + e(t('schedule-title')) + '</summary>'
      + '<p class="text-muted">' + status.join(' &middot; ') + '</p>'
      + (config.summary && config.summary.imageAssignmentsUnsupported
        ? '<p>' + e(t('schedule-images-unsupported')) + '</p>' : '')
      + (config.summary && config.summary.hostSettingsUnsupported
        ? '<p>' + e(t('schedule-settings-unsupported')) + '</p>' : '')
      + (config.summary && config.summary.snapinAssignmentsUnsupported
        ? '<p>' + e(t('schedule-snapins-unsupported')) + '</p>' : '')
      + (config.summary && config.summary.printerAssignmentsUnsupported
        ? '<p>' + e(t('schedule-printers-unsupported')) + '</p>' : '')
      + (!config.ready ? '<p>' + e(t('schedule-first')) + '</p>' : '')
      + '<form class="remoteserver-schedule clearfix">'
      + '<label class="form-check"><input class="form-check-input" type="checkbox" name="enabled" value="1"'
      + (config.enabled ? ' checked' : (config.ready ? '' : ' disabled')) + '> ' + e(t('schedule-enabled')) + '</label>'
      + '<label class="d-block">' + e(t('schedule-interval'))
      + '<input class="form-control" type="number" name="interval" min="5" max="1440" step="1" required value="'
      + e(config.interval) + '"></label>'
      + '<label class="form-check"><input class="form-check-input" type="checkbox" name="hosts" value="1"'
      + (config.hosts ? ' checked' : '') + '> ' + e(t('schedule-hosts')) + '</label>'
      + '<label class="form-check"><input class="form-check-input" type="checkbox" name="imageAssignments" value="1"'
      + (config.imageAssignments ? ' checked' : '') + '> ' + e(t('apply-image-assignments')) + '</label>'
      + '<label class="form-check"><input class="form-check-input" type="checkbox" name="hostSettings" value="1"'
      + (config.hostSettings ? ' checked' : '') + '> ' + e(t('apply-host-settings')) + '</label>'
      + '<p class="form-text">' + e(t('apply-host-settings-help')) + '</p>'
      + '<label class="form-check"><input class="form-check-input" type="checkbox" name="snapinAssignments" value="1"'
      + (config.snapinAssignments ? ' checked' : '') + '> ' + e(t('schedule-snapins')) + '</label>'
      + '<label class="form-check"><input class="form-check-input" type="checkbox" name="printerAssignments" value="1"'
      + (config.printerAssignments ? ' checked' : '') + '> ' + e(t('schedule-printers')) + '</label>'
      + '<label class="form-check"><input class="form-check-input" type="checkbox" name="groups" value="1"'
      + (config.groups ? ' checked' : '') + '> ' + e(t('schedule-groups')) + '</label>'
      + '<label class="d-block">' + e(t('schedule-group-ids'))
      + '<input class="form-control" type="text" name="groupsids" value="' + e(config.groupIds.join(', ')) + '">'
      + '<span class="form-text">' + e(t('schedule-group-help')) + '</span></label>'
      + '<label class="d-block">' + e(t('apply-site')) + '<select class="form-select" name="site" required>'
      + options + '</select></label>'
      + '<button class="btn btn-primary float-end mt-2" type="submit">' + e(t('schedule-save')) + '</button></form></details>';
  }

  root.on('submit', '.remoteserver-schedule', function(event) {
    event.preventDefault();
    var form = $(this);
    var data = form.serializeArray();
    var card = form.closest('.remoteserver-card');
    data.push({name: 'id', value: card.attr('data-id')});
    var body = {};
    data.forEach(function(field) {
      body[field.name] = field.value;
    });
    var button = form.find('button[type="submit"]').prop('disabled', true);
    post('saveapplyschedule', body, function(err) {
      button.prop('disabled', false);
      if (!err) {
        refreshSchedule(card);
      }
    });
  });

  function refreshSchedule(card) {
    get('getRemoteServerList', function(err, response) {
      if (err) {
        return;
      }
      var config = (response.data || []).find(function(s) {
        return Number(s.id) === Number(card.data('id'));
      });
      if (config) {
        var old = card.find('.remoteserver-schedule-details');
        old.replaceWith($(scheduleSection(config)).prop('open', old.prop('open')));
      }
    });
  }

  /** Release needs no contact with the source, so it stays when the pin or the token is not ready. */
  function bindingSection(s) {
    if (!t('may-bind-host')) {
      return '';
    }
    var id = 'remoteserver-binding-' + e(s.id), ready = s.state === states.ready;
    return '<details class="remoteserver-host-binding mt-3"><summary>' + e(t('host-binding')) + '</summary>'
      + '<div class="row g-2 mt-1">'
      + (ready
        ? '<div class="col-sm"><label for="' + id + '-source">' + e(t('source-host-id')) + '</label>'
          + '<input type="number" min="1" step="1" class="form-control remoteserver-binding-source" id="' + id + '-source"></div>'
        : '')
      + '<div class="col-sm"><label for="' + id + '-local">' + e(t('local-host-id')) + '</label>'
      + '<input type="number" min="1" step="1" class="form-control remoteserver-binding-local" id="' + id + '-local"></div></div>'
      + (ready
        ? '<button type="button" class="btn btn-secondary mt-2 remoteserver-compare-hosts">' + e(t('compare-hosts')) + '</button> '
        : '')
      + '<button type="button" class="btn btn-outline-secondary mt-2 remoteserver-release-host">' + e(t('release-host')) + '</button>'
      + '<div class="remoteserver-host-comparison mt-2" aria-live="polite"></div></details>';
  }

  // One button for related actions, with the markup of FOGPage::makeActionGroup():
  // the first action that the user may use is the button, the rest are its menu.
  function actionGroup(side, color, actions) {
    var buttonOpen = '<button type="button" class="btn btn-' + color;
    actions = actions.filter(function(action) {
      return action.may;
    });
    if (!actions.length) {
      return '';
    }
    var main = actions.shift(), mainTail = ' ' + main.handler + '">' + e(main.text) + '</button>';
    if (!actions.length) {
      return buttonOpen + ' float-' + side + mainTail;
    }
    return '<div class="btn-group float-' + side + '">' + buttonOpen + mainTail
      + buttonOpen + ' dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" data-bs-reference="parent">'
      + '<span class="visually-hidden">' + e(t('toggle-menu')) + '</span></button>'
      + '<ul class="dropdown-menu" role="menu">'
      + actions.map(function(action) {
        return '<li><button type="button" class="dropdown-item ' + action.handler + '">' + e(action.text) + '</button></li>';
      }).join('') + '</ul></div>';
  }

  function stateButton(s) {
    if (!t('may-edit') && s.state !== states.ready) {
      return '';
    }
    if (s.state === states.pinNew || s.state === states.pinChanged) {
      return '<button class="btn btn-primary float-end remoteserver-confirm-pin">'
        + e(s.state === states.pinNew ? t('confirm-pin') : t('confirm-new-pin')) + '</button>';
    }
    if (s.state === states.needsToken) {
      return tokenButton();
    }
    // Floats in a block footer: the primary is emitted first and lands rightmost.
    return actionGroup('end', 'primary', [
      {may: true, handler: 'remoteserver-show-images', text: t('show-images')},
      {may: true, handler: 'remoteserver-show-groups', text: t('show-groups')},
      {may: t('may-pick-snapin'), handler: 'remoteserver-show-snapins', text: t('show-snapins')},
      {may: t('may-map-printer'), handler: 'remoteserver-show-printers', text: t('show-printers')}
    ]) + actionGroup('end', 'secondary', [
      {may: s.canPullFirmware, handler: 'remoteserver-pull-firmware', text: t('pull-firmware')},
      {may: t('may-apply-host-snapins'), handler: 'remoteserver-host-snapins', text: t('apply-host-snapins')},
      {may: t('may-apply-host-printers'), handler: 'remoteserver-host-printers', text: t('apply-host-printers')}
    ]);
  }

  function status(s) {
    var parts = [e(s.url), e(t('group')) + ' ' + e(s.group)];
    if (s.lastContact) {
      parts.push(e(t('last-contact')) + ' ' + e(s.lastContact));
    }
    if (s.unreachableSince) {
      parts.push(e(t('unreachable-since')) + ' ' + e(s.unreachableSince));
    }
    if (s.lastError) {
      parts.push(e(t('last-error')) + ' ' + e(s.lastError));
    }
    // Why "Pull all images" adds none. Test does not clear it.
    if (s.pullAllError) {
      parts.push(e(s.pullAllError));
    }
    return '<p class="text-muted remoteserver-status">' + parts.join(' &middot; ') + '</p>';
  }

  function settingsTabs(s, overview) {
    if (!s.canCompareSettings) {
      return overview;
    }
    var prefix = 'remoteserver-' + e(s.id);
    return '<div class="nav nav-tabs mb-3" role="tablist">'
      + '<button type="button" class="nav-link active" role="tab" data-bs-toggle="tab"'
      + ' id="' + prefix + '-overview-tab" data-bs-target="#' + prefix + '-overview"'
      + ' aria-controls="' + prefix + '-overview" aria-selected="true">' + e(t('settings-overview')) + '</button>'
      + '<button type="button" class="nav-link" role="tab" data-bs-toggle="tab"'
      + ' id="' + prefix + '-settings-tab" data-bs-target="#' + prefix + '-settings"'
      + ' aria-controls="' + prefix + '-settings" aria-selected="false">' + e(t('settings-tab')) + '</button></div>'
      + '<div class="tab-content">'
      + '<div class="tab-pane active" role="tabpanel" aria-labelledby="' + prefix + '-overview-tab"'
      + ' id="' + prefix + '-overview">' + overview + '</div>'
      + '<div class="tab-pane remoteserver-settings" role="tabpanel"'
      + ' aria-labelledby="' + prefix + '-settings-tab" id="' + prefix + '-settings">'
      + '<button type="button" class="btn btn-secondary remoteserver-settings-compare">'
      + e(t('settings-compare')) + '</button>'
      + '<div class="remoteserver-settings-message mt-2" role="status"></div>'
      + '<div class="remoteserver-settings-preview"></div></div></div>';
  }

  function draw(servers) {
    var html = '';
    if (!servers.length) {
      html = '<p>' + e(t('no-servers')) + '</p>';
    }
    $.each(servers, function(i, s) {
      // The card holds its own values for the edit modal, escaped.
      html += '<div class="card card-primary card-outline remoteserver-card" data-id="' + e(s.id)
        + '" data-name="' + e(s.name) + '" data-url="' + e(s.url) + '" data-group="' + e(s.groupID)
        + '" data-bandwidth="' + e(s.receiveBandwidth || '')
        + '" data-enabled="' + e(s.enabled) + '" data-pull-all="' + e(s.pullAll) + '" data-peer-pull="' + e(s.peerApprovalPull)
        + '" data-peer-token="' + e(s.peerApprovalTokenID) + '">'
        + '<div class="card-header"><h4 class="card-title">' + e(s.name) + '</h4></div>'
        + '<div class="card-body">' + settingsTabs(s,
          status(s) + '<ul class="list-unstyled remoteserver-test"></ul>' + stateSection(s) + bindingSection(s) + scheduleSection(s))
        + '</div>'
        + '<div class="card-footer">'
        + actionGroup('start', 'danger', [
          {may: t('may-delete'), handler: 'remoteserver-delete', text: t('delete-server')}
        ])
        + actionGroup('start', 'secondary', [
          {may: t('may-edit'), handler: 'remoteserver-edit', text: t('edit')},
          {may: t('may-edit') && s.state === states.ready, handler: 'remoteserver-replace-token', text: t('replace-token')},
          {may: true, handler: 'remoteserver-test-run', text: t('test')}
        ])
        + stateButton(s)
        + '</div></div>';
    });
    if (t('may-bind-host')) {
      html += '<details class="remoteserver-host-binding remoteserver-orphan-binding mt-3">'
        + '<summary>' + e(t('release-host-no-pairing')) + '</summary>'
        + '<label class="mt-2" for="remoteserver-orphan-host">' + e(t('local-host-id')) + '</label>'
        + '<input type="number" min="1" step="1" class="form-control remoteserver-binding-local" id="remoteserver-orphan-host">'
        + '<button type="button" class="btn btn-outline-secondary mt-2 remoteserver-release-host">' + e(t('release-host')) + '</button></details>';
    }
    Object.keys(lists).forEach(function(key) {
      closeList(lists[key]);
    });
    root.html(html);
  }

  function settingValue(value) {
    if (value === null) {
      return '&mdash;';
    }
    return value === '' ? '<em>' + e(t('settings-empty')) + '</em>' : e(value);
  }

  root.on('shown.bs.tab', '.nav-link[data-bs-toggle="tab"]', function() {
    var card = $(this).closest('.remoteserver-card');
    card.find('.card-footer').toggleClass('d-none', $(this).attr('aria-controls') === card.find('.remoteserver-settings').attr('id'));
  });

  function drawSettings(panel, response) {
    var html = '<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr>'
      + '<th scope="col">' + (response.canApply ? e(t('settings-pick')) : '') + '</th>'
      + '<th scope="col">' + e(t('settings-setting')) + '</th>'
      + '<th scope="col">' + e(t('settings-local')) + '</th>'
      + '<th scope="col">' + e(t('settings-source')) + '</th>'
      + '<th scope="col">' + e(t('settings-status')) + '</th></tr></thead><tbody>';
    $.each(response.rows, function(i, row) {
      html += '<tr data-key="' + e(row.key) + '"><td>'
        + (response.canApply && row.selectable
          ? '<input type="checkbox" class="form-check-input" aria-label="'
            + e(t('settings-pick') + ' ' + row.key) + '" value="' + e(row.key) + '">'
          : '')
        + '</td><th scope="row"><code>' + e(row.key) + '</code>'
        + (row.description ? '<small class="d-block fw-normal">' + e(row.description) + '</small>' : '')
        + '</th><td>' + settingValue(row.local) + '</td><td>' + settingValue(row.source)
        + '</td><td class="remoteserver-settings-status">' + e(row.status) + '</td></tr>';
    });
    html += '</tbody></table></div>';
    if (response.canApply) {
      html += '<div class="clearfix"><button type="button" disabled'
        + ' class="btn btn-primary float-end remoteserver-settings-apply">'
        + e(t('settings-apply')) + '</button></div>';
    }
    panel.data('preview', response.preview).find('.remoteserver-settings-preview').html(html);
  }

  root.on('click', '.remoteserver-settings-compare', function() {
    var button = $(this).prop('disabled', true),
      panel = button.closest('.remoteserver-settings'),
      id = button.closest('.remoteserver-card').data('id');
    panel.find('.remoteserver-settings-preview, .remoteserver-settings-message').empty();
    get('compareSharedSettings&id=' + encodeURIComponent(id), function(err, response) {
      button.prop('disabled', false);
      if (err) {
        panel.find('.remoteserver-settings-message').text(response && $.apiErrorText(response));
        return;
      }
      drawSettings(panel, response);
    });
  });

  root.on('change', '.remoteserver-settings input[type="checkbox"]', function() {
    var panel = $(this).closest('.remoteserver-settings');
    panel.find('.remoteserver-settings-apply').prop('disabled', !panel.find('input:checked').length);
  });

  root.on('click', '.remoteserver-settings-apply', function() {
    var button = $(this).prop('disabled', true),
      panel = button.closest('.remoteserver-settings'),
      compare = panel.find('.remoteserver-settings-compare').prop('disabled', true),
      keys = panel.find('input:checked').map(function() { return this.value; }).get();
    panel.find('input').prop('disabled', true);
    post('applySharedSettings', {
      id: button.closest('.remoteserver-card').data('id'),
      preview: panel.data('preview'),
      keys: keys
    }, function(err, response) {
      compare.prop('disabled', false);
      if (!response) {
        return;
      }
      panel.find('.remoteserver-settings-message').text(err ? $.apiErrorText(response) : response.msg);
      panel.find('tbody tr').each(function() {
        var result = (response.results || {})[$(this).attr('data-key')];
        if (typeof result === 'string') {
          $(this).find('.remoteserver-settings-status').text(result);
        }
      });
    });
  });

  // One row of the image table: the image of the source, and the texts that the
  // table shows for it.
  function imageRow(img) {
    // reason: why "Pull all images" did not add the image.
    var link = img.link, local = img.reason || '';
    if (link) {
      // A pulling link with a message is paused: a cut or a wait.
      var label = link.state === states.linkPulling && link.message ? 'state-paused' : 'state-' + link.state;
      local = (t(label) || t('state-unknown')) + (link.message ? ' - ' + link.message : '');
    }
    return $.extend({}, img, {
      ready: t(img.transferable ? 'yes' : 'no'),
      local: local,
      auto: link ? t(link.auto ? 'yes' : 'no') : ''
    });
  }

  // The rows of the snapin table: each snapin of the source with its pick here.
  function snapinRows(data, picked) {
    var picks = {};
    $.each(picked, function(i, pick) { picks[pick.rspSourceID] = pick; });
    return data.map(function(entry) {
      var pick = picks[entry.id], done = !!pick && pick.rspState === 'complete',
        changed = done && (pick.rspSourceName !== entry.name || pick.rspHash !== entry.sha512);
      return $.extend({}, entry, {
        // One local snapin for each remote snapin: only its delete allows
        // another pick.
        done: done,
        busy: !!pick && /^(queued|running|cleanup)$/.test(pick.rspState),
        local: pick
          ? t('snapin-pick-' + (changed ? 'changed' : pick.rspState)) + (pick.rspMessage ? ': ' + pick.rspMessage : '')
          : '',
        localID: pick ? pick.rspLocalID : null,
        // The server sends no name to a user who may not view snapins.
        localName: done && pick.sName || ''
      });
    });
  }

  // The text of the local printer of a row. The server gives no ID and no name
  // for a local printer that the user may not see.
  function printerLocal(row) {
    return row.linked ? (row.localID ? row.localName : t('printer-hidden')) : '';
  }

  // The columns of a list. Each value is text and is escaped for display only,
  // so a search and a sort use the text itself.
  function textColumn(field, title, more) {
    return $.extend({
      data: field,
      title: e(title),
      type: 'string',
      render: function(d, type) {
        return type === 'display' ? e(d) : d;
      }
    }, more);
  }

  function sizeColumn() {
    return textColumn('size', t('col-size'), {
      type: 'num',
      // The Filter panel sees the text, for example "1.5 GiB".
      searchBuilderType: 'string',
      render: function(d, type) {
        return type === 'sort' || type === 'type' ? Number(d) || 0 : size(d);
      }
    });
  }

  // The buttons below each list, for what this user may do. '' for none.
  function imageButtons() {
    var may = t('may-edit');
    return actionGroup('start', 'danger', [{may: may, handler: 'remoteserver-unlink', text: t('unlink')}])
      + actionGroup('start', 'warning', [{may: may, handler: 'remoteserver-accept', text: t('accept')}])
      + actionGroup('start', 'secondary', [
        {may: may, handler: 'remoteserver-pull-now', text: t('pull-now')},
        {may: may, handler: 'remoteserver-auto-on', text: t('auto-on')},
        {may: may, handler: 'remoteserver-auto-off', text: t('auto-off')}
      ])
      + actionGroup('end', 'primary', [{may: t('may-pull'), handler: 'remoteserver-pull-open', text: t('pull')}]);
  }

  function groupButtons() {
    return actionGroup('end', 'primary', [
      {may: t('may-pull-group'), handler: 'remoteserver-pull-group', text: t('pull-group')}
    ]);
  }

  function snapinButtons() {
    return actionGroup('end', 'primary', [
      {may: t('may-pick-snapin'), handler: 'remoteserver-pick-snapin', text: t('pick-snapin')}
    ]);
  }

  function printerButtons() {
    var may = t('may-map-printer');
    return actionGroup('start', 'danger', [{may: may, handler: 'remoteserver-unlink-printer', text: t('unlink')}])
      + actionGroup('end', 'primary', [
        {may: may, handler: 'remoteserver-map-printer', text: t('map-printer')},
        {may: may && t('may-create-printer'), handler: 'remoteserver-create-printer', text: t('create-printer')}
      ]);
  }

  // Turns one button of a list off or on. hint says why it is off.
  function setButton(list, handler, off, hint) {
    list.box.find('.remoteserver-' + handler).prop('disabled', !!off).attr('data-hint', hint);
  }

  // Which buttons of each list are on, for its ticked rows. off: posts for the
  // list still go out.
  function syncImages(list, rows, off) {
    var one = rows.length === 1 ? rows[0] : null,
      linked = rows.length > 0 && rows.every(function(row) { return row.link; }),
      conflict = linked && rows.every(function(row) { return row.link.state === states.linkConflict; });
    ['unlink', 'pull-now', 'auto-on', 'auto-off'].forEach(function(handler) {
      setButton(list, handler, off || !linked, off ? '' : t('hint-linked'));
    });
    setButton(list, 'accept', off || !conflict, off ? '' : t('hint-conflict'));
    setButton(list, 'pull-open', !one || one.link || !one.transferable,
      t(!one ? 'hint-one-image' : one.link ? 'hint-image-linked' : 'hint-image-not-ready'));
  }

  function syncGroups(list, rows, off) {
    setButton(list, 'pull-group', off || !rows.length, '');
  }

  function syncSnapins(list, rows) {
    var one = rows.length === 1 ? rows[0] : null, why = '';
    if (!one) {
      why = 'hint-one-snapin';
    } else if (one.done) {
      why = 'hint-snapin-here';
    } else if (one.busy) {
      why = 'hint-snapin-busy';
    } else if (!one.transferable) {
      why = 'hint-snapin-blocked';
    } else if (!list.answer.groups.length) {
      why = 'hint-snapin-group';
    }
    setButton(list, 'pick-snapin', why, t(why));
  }

  function syncPrinters(list, rows, off) {
    var one = rows.length === 1 ? rows[0] : null, why = '',
      hidden = rows.some(function(row) { return row.linked && !row.localID; }),
      linked = rows.length > 0 && rows.every(function(row) { return row.linked; });
    if (!one) {
      why = 'hint-one-printer';
    } else if (hidden) {
      why = 'hint-printer-hidden';
    } else if (one.gone) {
      why = 'printer-gone';
    } else if (!one.knownType) {
      why = 'hint-printer-type';
    }
    setButton(list, 'create-printer', off || why, off ? '' : t(why));
    why = why || (list.answer.local.length ? '' : 'hint-printer-none');
    setButton(list, 'map-printer', off || why, off ? '' : t(why));
    setButton(list, 'unlink-printer', off || !linked || hidden, off ? '' : t(hidden ? 'hint-printer-hidden' : 'hint-printer-linked'));
  }

  // The four lists of a card. rows() makes the rows of the table from the
  // items of the source and the last answer. Each row has an id.
  var kinds = {
    images: {
      sub: 'getRemoteImages',
      buttons: imageButtons,
      sync: syncImages,
      rows: function(data) { return data.map(imageRow); },
      columns: function() {
        return [
          textColumn('name', t('col-name')),
          textColumn('generation', t('col-generation'), {type: 'num'}),
          sizeColumn(),
          textColumn('ready', t('col-transferable')),
          textColumn('local', t('col-local')),
          textColumn('auto', t('col-auto'))
        ];
      }
    },
    groups: {
      sub: 'getRemoteGroups',
      buttons: groupButtons,
      sync: syncGroups,
      rows: function(data) {
        return data.map(function(group) { return {id: group.name, name: group.name}; });
      },
      columns: function() { return [textColumn('name', t('col-group'))]; }
    },
    snapins: {
      sub: 'getRemoteSnapins',
      buttons: snapinButtons,
      sync: syncSnapins,
      rows: function(data, answer) { return snapinRows(data, answer.picks); },
      columns: function() {
        // The widths keep room beside the 128 characters of SHA-512.
        return [
          textColumn('name', t('col-name'), {width: '20%'}),
          $.extend(sizeColumn(), {width: '10%'}),
          textColumn('sha512', 'SHA-512', {className: 'text-break'}),
          textColumn('local', t('col-local'), {
            width: '25%',
            render: function(d, type, row) {
              if (type !== 'display') {
                return row.localName ? d + ' ' + row.localName : d;
              }
              return e(d) + (row.localName
                ? ' <a href="../management/index.php?node=snapin&sub=edit&id=' + encodeURIComponent(row.localID) + '">'
                  + e(row.localName) + '</a>'
                : '');
            }
          })
        ];
      }
    },
    printers: {
      sub: 'getRemotePrinters',
      buttons: printerButtons,
      sync: syncPrinters,
      rows: function(data) {
        return data.map(function(printer) {
          return $.extend({}, printer, {
            // A source that got a new server ID can have the same printer ID twice.
            key: printer.serverId + '-' + printer.id,
            typeText: printer.gone ? t('printer-gone') : printer.knownType ? printer.typeName
              : t('printer-type-unknown').replace('%s', function() { return printer.typeName; }),
            driver: printer.gone ? '' : t(printer.hasDriver ? 'yes' : 'no'),
            config: printer.gone ? '' : t(printer.hasConfig ? 'yes' : 'no'),
            local: printerLocal(printer)
          });
        });
      },
      columns: function() {
        return [
          textColumn('name', t('col-name')),
          textColumn('typeText', t('col-printer-type')),
          textColumn('driver', t('col-printer-driver')),
          textColumn('config', t('col-printer-config')),
          textColumn('local', t('col-printer-local'), {
            render: function(d, type, row) {
              return type !== 'display' ? d : row.localID
                ? '<a href="../management/index.php?node=printer&sub=edit&id=' + encodeURIComponent(row.localID) + '">' + e(d) + '</a>'
                : e(d);
            }
          })
        ];
      }
    }
  };

  /**
   * Asks the source for all the rows of a list, one page after the other, and
   * keeps them in list.rows. A refusal keeps the rows of the last good load.
   *
   * done(good) does not run when the list closed or a newer load started, and
   * then no more pages are asked for.
   */
  function loadRows(list, done) {
    var turn = ++list.turn, data = [], pages = 0;
    function ask(after) {
      pages++;
      get(kinds[list.kind].sub + '&id=' + encodeURIComponent(list.id) + (after ? '&after=' + after : ''), function(err, answer) {
        if (list.closed || turn !== list.turn) {
          return;
        }
        if (err) {
          done(false);
          return;
        }
        data = data.concat(answer.data || []);
        if (answer.next && pages < maxPages) {
          ask(answer.next);
          return;
        }
        if (answer.next) {
          $.notify(t('show-' + list.kind), t(list.kind + '-too-many'), 'error');
          done(false);
          return;
        }
        list.answer = answer;
        list.rows = kinds[list.kind].rows(data, answer);
        $.each(list.rows, function(i, row) {
          // The table finds a row by '#' and this ID, and a group name can hold
          // characters that end or break a selector.
          row.rowID = 'remoteserver-' + list.key + '-' + String(row.key || row.id).replace(/[^A-Za-z0-9]/g, function(c) {
            return '_' + c.charCodeAt(0) + '_';
          });
        });
        done(true);
      });
    }
    ask(0);
  }

  function tickedRows(list) {
    return list.table.rows({selected: true}).data().toArray();
  }

  function syncButtons(list) {
    if (list.closed || !list.table) {
      return;
    }
    kinds[list.kind].sync(list, tickedRows(list), !!running[list.key]);
    fogSyncActionBox(list.table);
  }

  // The footer of the card stays at the bottom of the window too, so the buttons
  // of the list stop above it.
  function placeButtons(list) {
    list.box.children('.btn-actionbox').css('bottom', 'calc(var(--fog-keyboard, 0px) + '
      + (list.box.closest('.card').children('.card-footer').outerHeight() || 0) + 'px)');
  }

  // A narrow window puts the buttons of the footer on more lines.
  $(window).on('resize', function() {
    $.each(lists, function(key, list) { placeButtons(list); });
  });

  // Draws the table of a list whose first rows are here.
  function drawList(list) {
    var buttons = kinds[list.kind].buttons(), first = true;
    list.box.data('list', list).html(
      '<table class="display table table-bordered table-striped w-100" id="remoteserver-' + e(list.key) + '"></table>'
      + (buttons ? '<div class="btn-actionbox" data-select-hint="' + e(t('select-hint')) + '">' + buttons + '</div>' : '')
    );
    placeButtons(list);
    list.table = list.box.children('table').registerTable(function() {
      syncButtons(list);
    }, {
      select: buttons ? undefined : false,
      processing: true,
      serverSide: false,
      responsive: false,
      scroller: false,
      rowId: 'rowID',
      order: [[0, 'asc']],
      columns: kinds[list.kind].columns(),
      ajax: function(data, draw) {
        if (first) {
          first = false;
          draw({data: list.rows});
          return;
        }
        // Also after a refusal: Refresh emptied the table before it asked.
        loadRows(list, function() {
          draw({data: list.rows});
        });
      }
    });
    syncButtons(list);
  }

  // The table waits for its saved layout. Until then reload() and destroy() fail.
  function isWaiting(list) {
    return !list.table.settings()[0].bInitialised;
  }

  // The page number, the search text and the ticks stay. A list whose first rows
  // are still on their way starts again: they can be older than the change.
  function reloadList(key) {
    var list = lists[key];
    if (!list) {
      return;
    }
    if (!list.table) {
      list.load();
      return;
    }
    if (isWaiting(list)) {
      list.table.one('init.dt', function() {
        setTimeout(function() { reloadList(key); }, 0);
      });
      return;
    }
    list.table.ajax.reload(function() {
      // The widths are fixed after the first draw. Measure again, so that a
      // new value does not break inside a word.
      fogReleaseColWidths(list.table.table().node());
      list.table.columns.adjust();
    }, false);
  }

  /**
   * Shows the new state of saved rows at once (#4405). The reload that follows
   * asks the source, and when the source refuses, it keeps these rows.
   *
   * ids: the rowID of each row. change: gets a row, and returns a new row, or
   * null when the row goes. It never changes the row itself: an open dialog
   * holds that one, and posts what it showed when it opened.
   */
  function changeRows(key, ids, change) {
    var list = lists[key], hasTable = list && list.table && !isWaiting(list), rows = [];
    if (!list) {
      return;
    }
    $.each(list.rows, function(i, row) {
      if (ids.indexOf(row.rowID) >= 0) {
        var shown = hasTable && list.table.row('#' + row.rowID);
        row = change(row);
        // A Refresh that still waits for the source has emptied the table.
        if (shown && shown.any()) {
          if (row) {
            shown.data(row);
          } else {
            shown.remove();
          }
        }
      }
      if (row) {
        rows.push(row);
      }
    });
    list.rows = rows;
    if (hasTable) {
      list.table.draw(false);
      syncButtons(list);
    }
  }

  // The new local printer of saved rows. localID: 0 after an unlink.
  function relinkPrinters(key, ids, localID, localName) {
    changeRows(key, ids, function(row) {
      // A row whose source printer is gone was there only for its link.
      if (row.gone && !localID) {
        return null;
      }
      row = $.extend({}, row, {linked: localID > 0, localID: localID, localName: localName});
      row.local = printerLocal(row);
      return row;
    });
  }

  // The new link of saved images. link: null after an unlink.
  function relinkImages(key, ids, link) {
    changeRows(key, ids, function(row) {
      return row.gone && !link ? null : imageRow($.extend({}, row, {link: link}));
    });
  }

  function closeList(list) {
    list.closed = true;
    delete lists[list.key];
    var early = list.table && isWaiting(list);
    if (list.table && !early) {
      list.table.destroy();
    }
    list.box.empty();
    if (early) {
      // Bound after empty(), which takes the handlers away.
      list.table.on('init.dt', function() {
        setTimeout(function() {
          list.table.destroy();
        }, 0);
      });
    }
  }

  // A Show button opens its list; on an open list it reads Hide and closes it.
  // Returns true when it closed the list, so the caller loads nothing.
  function closeIfOpen(btn, key) {
    var list = lists[key];
    if (!list) {
      return false;
    }
    closeList(list);
    btn.text(t('show-' + list.kind));
    return true;
  }

  function openList(btn, kind) {
    var card = btn.closest('.remoteserver-card'), id = card.data('id'), key = kind + '-' + id, list;
    if (closeIfOpen(btn, key)) {
      return;
    }
    list = lists[key] = {
      key: key, kind: kind, id: id, box: card.find('.remoteserver-' + kind), rows: [], turn: 0, closed: false, table: null
    };
    list.load = function() {
      loadRows(list, function(good) {
        btn.prop('disabled', false);
        if (!good) {
          closeList(list);
          return;
        }
        drawList(list);
        btn.text(t('hide-' + kind));
      });
    };
    btn.prop('disabled', true);
    list.load();
  }

  Object.keys(kinds).forEach(function(kind) {
    root.on('click', '.remoteserver-show-' + kind, function() {
      openList($(this), kind);
    });
  });

  function hostAssignmentDialog(card, printers) {
    var title = printers ? 'remote-host-printer-title' : 'remote-host-snapin-title';
    var hostID = printers ? 'remote-host-printer-host' : 'remote-host-snapin-host';
    var dialog = $('<div class="modal fade" tabindex="-1" aria-labelledby="' + title
      + '"><div class="modal-dialog"><div class="modal-content">'
      + '<div class="modal-header"><h5 class="modal-title" id="' + title + '">' + e(t(printers ? 'apply-host-printers' : 'apply-host-snapins'))
      + '</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="'
      + e(t('snapin-close')) + '"></button></div><div class="modal-body"></div><div class="modal-footer"></div>'
      + '</div></div></div>').appendTo(document.body);
    var body = dialog.find('.modal-body'), footer = dialog.find('.modal-footer');
    var hosts = $('<select class="form-select" disabled></select>').attr('id', hostID).appendTo(
      $('<div class="mb-3"></div>').append($('<label>').attr('for', hostID).text(t('host-snapins-choose'))).appendTo(body));
    $('<option>').val('').text(t('host-snapins-choose')).appendTo(hosts);
    var report = $('<div aria-live="polite"></div>').appendTo(body);
    var preview = $('<button type="button" class="btn btn-secondary" disabled>').text(t('host-snapins-preview')).appendTo(footer);
    var apply = $('<button type="button" class="btn btn-primary" disabled>').text(t(printers ? 'apply-host-printers' : 'apply-host-snapins')).appendTo(footer);
    var plan = null;
    function request(data, callback) {
      preview.add(apply).add(hosts).prop('disabled', true);
      $.ajax({
        type: 'POST',
        url: base + (printers ? 'applyhostprinters' : 'applyhostsnapins'),
        data: $.extend({id: card.data('id')}, data),
        dataType: 'json'
      }).done(callback).fail(function(xhr) {
        plan = null;
        report.empty().append($('<p class="text-danger">').text(xhr.responseJSON && $.apiErrorText(xhr.responseJSON) || t('host-snapins-preview')));
      }).always(function() {
        hosts.prop('disabled', false);
        preview.prop('disabled', !hosts.val());
        updateApply();
      });
    }
    function updateApply() {
      apply.prop('disabled', !plan || report.find('input:checkbox:not(:checked)').length > 0);
    }
    hosts.on('change', function() {
      plan = null;
      report.empty();
      preview.prop('disabled', !hosts.val());
      updateApply();
    });
    preview.on('click', function() {
      plan = null;
      report.empty();
      request({source: hosts.val()}, function(data) {
        report.append($('<h6>').text(data.host));
        if (data.pending.length) {
          report.append($('<p>').text(t(printers ? 'host-printers-pending' : 'host-snapins-pending')));
          if (printers) {
            var pending = $('<ul>').appendTo(report);
            $.each(data.pending, function(_, entry) {
              $('<li>').text(entry.name || '#' + entry.source).appendTo(pending);
            });
          }
        }
        var changes = Object.keys(data.changes);
        if (!changes.length) {
          report.append($('<p>').text(t('host-snapins-empty')));
          return;
        }
        var list = $('<ul class="list-group"></ul>').appendTo(report);
        $.each(data.changes, function(id, change) {
          var row = $('<li class="list-group-item"></li>').appendTo(list);
          var action = change.type === 'order' ? '' : t('host-snapins-' + change.type) + ' ';
          if (change.confirm) {
            var label = $('<label class="form-check"></label>').appendTo(row);
            $('<input type="checkbox" class="form-check-input">').val(id).on('change', updateApply).appendTo(label);
            $('<span>').text(action + change.name).appendTo(label);
            if (change.type === 'add') {
              $('<small class="d-block">').text(t('host-snapins-enabled')).appendTo(label);
            }
          } else {
            row.text(action + change.name);
          }
        });
        plan = data;
      });
    });
    apply.on('click', function() {
      var checked = report.find('input:checked').map(function() { return this.value; }).get();
      request({source: hosts.val(), review: plan.review, confirmed: JSON.stringify(checked)}, function(data, _text, xhr) {
        $.notifyFromAPI(data, xhr);
        dialog.modal('hide');
      });
    });
    dialog.one('hidden.bs.modal', function() { dialog.remove(); });
    dialog.modal('show');
    request({}, function(data) {
      $.each(data.hosts, function(_, host) {
        $('<option>').val(host.id).text(host.name).appendTo(hosts);
      });
      if (!data.hosts.length) {
        report.append($('<p>').text(t(printers ? 'host-printers-none' : 'host-snapins-none')));
      }
      if (data.withheld) {
        report.append($('<p>').text(data.withheld));
      }
    });
  }

  root.on('click', '.remoteserver-host-snapins, .remoteserver-host-printers', function() {
    hostAssignmentDialog($(this).closest('.remoteserver-card'), $(this).hasClass('remoteserver-host-printers'));
  });

  function snapinDialog(list, entry, groups) {
    var title = 'remote-snapin-pick-title';
    var dialog = $('<div class="modal fade" tabindex="-1" aria-labelledby="' + title
      + '"><div class="modal-dialog"><form class="modal-content">'
      + '<div class="modal-header"><h5 class="modal-title" id="' + title + '">' + e(t('pick-snapin'))
      + '</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="'
      + e(t('snapin-close')) + '"></button></div><div class="modal-body"></div><div class="modal-footer">'
      + '<button type="submit" class="btn btn-primary">' + e(t('pick-snapin')) + '</button>'
      + '</div></form></div></div>').appendTo(document.body);
    var form = dialog.find('form'), body = form.find('.modal-body');
    function field(key, label, value, options, required) {
      var input = options ? $('<select class="form-select"></select>') : $('<input class="form-control">');
      input.attr({name: key, id: 'remote-snapin-' + key}).prop('required', required);
      if (options) {
        $.each(options, function(index, option) {
          $('<option>').val(option.id).text(option.name).appendTo(input);
        });
      } else {
        input.val(value);
        if (key === 'args' || key === 'rwa') {
          input.attr({type: 'password', autocomplete: 'new-password'});
        }
      }
      $('<div class="mb-2"></div>').append($('<label>').attr('for', input.attr('id')).text(t(label)), input).appendTo(body);
    }
    field('name', 'col-name', entry.name, null, true);
    field('file', 'snapin-file', '', null, true);
    field('group', 'group', '', [{id: '', name: t('snapin-choose')}].concat(groups), true);
    field('type', 'snapin-kind', '', [{id: '', name: t('snapin-choose')},
      {id: '0', name: t('normal-snapin')}, {id: '1', name: t('snapin-pack')}], true);
    field('run', 'snapin-run-with', '', null, true);
    field('os', 'snapin-os', '', [{id: '', name: t('snapin-any')},
      {id: 'windows', name: 'Windows'}, {id: 'linux', name: 'Linux'}, {id: 'darwin', name: 'macOS'}], false);
    field('args', 'snapin-args', '', null, false);
    field('rwa', 'snapin-run-with-args', '', null, false);
    if (entry.hasArguments) {
      $('<label class="form-check"></label>').append(
        $('<input type="checkbox" class="form-check-input" name="noArgs" value="1">'),
        $('<span>').text(t('snapin-no-args'))
      ).appendTo(body);
    }
    form.on('submit', function(event) {
      event.preventDefault();
      var fields = {id: list.id, source: entry.id, sourceName: entry.name, sourceHash: entry.sha512};
      $.each(form.serializeArray(), function(i, item) { fields[item.name] = item.value; });
      var submit = form.find('[type="submit"]').prop('disabled', true);
      post('pickSnapin', fields, function(error, answer) {
        submit.prop('disabled', false);
        if (!error) {
          dialog.modal('hide');
          if (answer && answer.state) {
            changeRows(list.key, [entry.rowID], function(row) {
              return snapinRows([row], [{
                rspSourceID: row.id, rspSourceName: entry.name, rspHash: entry.sha512, rspState: answer.state, rspLocalID: null
              }])[0];
            });
          }
          reloadList(list.key);
        }
      });
    });
    dialog.one('hidden.bs.modal', function() { dialog.remove(); });
    dialog.modal('show');
  }

  addBtn.on('click', function() {
    addBtn.prop('disabled', true);
    post('addserver', {
      name: $('#remoteserver-name').val(),
      url: $('#remoteserver-url').val(),
      groupid: $('#remoteserver-group').val()
    }, function(err) {
      addBtn.prop('disabled', false);
      if (!err) {
        $('#remoteserver-name, #remoteserver-url').val('');
        reloadCards();
      }
    });
  });

  root.on('click', '.remoteserver-confirm-pin', function() {
    var card = $(this).closest('.remoteserver-card');
    post('confirmpin', {id: card.data('id'), pin: card.find('.remoteserver-pin-input').val()}, function(err) {
      if (!err) {
        reloadCards();
      }
    });
  });

  root.on('click', '.remoteserver-save-token', function() {
    var btn = $(this), card = btn.closest('.remoteserver-card'), box = card.find('.remoteserver-token');
    btn.prop('disabled', true);
    post('settoken', {id: card.data('id'), token: box.val()}, function(err) {
      // Cleared whatever the answer was: a token is never kept on the page.
      box.val('');
      btn.prop('disabled', false);
      if (!err) {
        // Also when the cards do not load again.
        btn.closest('.remoteserver-new-token').remove();
        reloadCards();
      }
    });
  });

  // Replace token: the box of a server with no token, in a card that has one
  // (#4405). It never shows the saved token. A refused save leaves it open.
  root.on('click', '.remoteserver-replace-token', function() {
    var card = $(this).closest('.remoteserver-card'), effects = [t('replace-token-help')];
    if (!card.find('.remoteserver-new-token').length) {
      // No typed token stays behind in another card.
      root.find('.remoteserver-new-token').remove();
      if (Number(card.attr('data-pull-all'))) {
        effects.push(t('replace-token-pull-all'));
      }
      // The saved schedule, not a tick that is not saved yet.
      if (card.find('.remoteserver-schedule [name="enabled"]').prop('defaultChecked')) {
        effects.push(t('replace-token-schedule'));
      }
      card.find('.remoteserver-test').after('<div class="remoteserver-new-token mb-3">' + tokenSection(effects)
        + '<div class="clearfix mt-2">' + tokenButton()
        + '<button type="button" class="btn btn-outline-secondary float-start remoteserver-close-token">'
        + e(t('snapin-close')) + '</button></div></div>');
    }
    card.find('.remoteserver-token').trigger('focus');
  });

  root.on('click', '.remoteserver-close-token', function() {
    $(this).closest('.remoteserver-new-token').remove();
  });

  root.on('click', '.remoteserver-pull-firmware', function() {
    var button = $(this).prop('disabled', true);
    post('pullfirmware', {id: button.closest('.remoteserver-card').data('id')}, function() {
      button.prop('disabled', false);
    });
  });

  // Test: the setup checklist, grouped by where each step is done. A missing
  // step shows what to do and a link to the existing page; Test again
  // rechecks. Only a page here (?node=) or the source's https page is linked.
  root.on('click', '.remoteserver-test-run', function() {
    var btn = $(this), card = btn.closest('.remoteserver-card'), box = card.find('.remoteserver-test'),
      // The arrow of the group, when Test is in its menu.
      toggle = btn.closest('.dropdown-menu').siblings('.dropdown-toggle-split'),
      icons = {
        ok: 'fa-check text-success', warn: 'fa-exclamation-triangle text-warning', fail: 'fa-times text-danger'
      };
    btn.prop('disabled', true);
    fogMenuToggle(toggle, true);
    get('testServer&id=' + encodeURIComponent(card.data('id')), function(err, res) {
      var html = '';
      btn.prop('disabled', false);
      fogMenuToggle(toggle, false);
      if (err) {
        return;
      }
      $.each(['source', 'here'], function(i, side) {
        var items = $.grep(res.data || [], function(c) {
          return c.side === side;
        });
        if (!items.length) {
          return;
        }
        html += '<li class="fw-bold mt-1">' + e(t('side-' + side)) + '</li>';
        $.each(items, function(j, c) {
          var link = String(c.link || ''), remote = 0 === link.indexOf('https://');
          html += '<li><i class="fa ' + (icons[c.level] || icons.fail) + ' me-1"></i>' + e(c.message);
          // Fix: the server sends an action only when this user may make
          // that write. The sub is looked up here, never taken from the answer.
          if (fixSubs.hasOwnProperty(c.action)) {
            html += '<button class="btn btn-sm btn-primary ms-2 remoteserver-fix" data-action="'
              + e(c.action) + '">' + e(t('fix')) + '</button>';
          }
          if (c.fix) {
            html += '<div class="ms-4 text-muted">' + e(c.fix);
            if (remote || 0 === link.indexOf('?node=')) {
              html += ' <a href="' + e(link) + '"' + (remote ? ' target="_blank" rel="noopener noreferrer"' : '')
                + '>' + e(t(remote ? 'open-source' : 'open-page')) + '</a>';
            }
            html += '</div>';
          }
          html += '</li>';
        });
      });
      box.html(html);
      // The test can clear an old error, so show the status it left. The
      // cards can be drawn again meanwhile, so the card is looked up.
      get('getRemoteServerList', function(err, list) {
        if (err) {
          return;
        }
        $.each(list.data || [], function(i, s) {
          if (String(s.id) === String(card.data('id'))) {
            root.find('.remoteserver-card[data-id="' + Number(s.id) + '"] .remoteserver-status').replaceWith(status(s));
          }
        });
      });
    });
  });

  // A Fix button of Test: one write, then Test runs again to show the result.
  root.on('click', '.remoteserver-fix', function() {
    var btn = $(this), card = btn.closest('.remoteserver-card'), sub = fixSubs[btn.attr('data-action')];
    if (!sub) {
      return;
    }
    btn.prop('disabled', true);
    post(sub, {id: card.data('id')}, function(err) {
      btn.prop('disabled', false);
      if (!err) {
        card.find('.remoteserver-test-run').trigger('click');
      }
    });
  });

  // confirmServer is the server ID that the user accepts with its new certificate.
  function applyExport(btn, confirmServer) {
    var card = btn.closest('.remoteserver-card');
    btn.prop('disabled', true);
    var result = card.find('.remoteserver-apply-result').empty();
    post('applyexport', {
      id: card.data('id'),
      site: card.find('.remoteserver-apply-site').val() || '',
      imageAssignments: card.find('.remoteserver-apply-images').is(':checked') ? '1' : '',
      hostSettings: card.find('.remoteserver-apply-host-settings').is(':checked') ? '1' : '',
      confirmserver: confirmServer
    }, function(err, response) {
      btn.prop('disabled', false);
      if (!err) {
        refreshSchedule(card);
        $.each(response.details || [], function(i, line) {
          $('<li>').text(line).appendTo(result);
        });
        if (t('may-bind-host')) {
          $.each(response.conflicts || [], function(i, conflict) {
            // An image or a settings conflict is on a host that is bound already.
            var bound = (conflict.fields || []).some(function(field) {
              return field === 'imageAssignment' || field.indexOf('settings.') === 0;
            });
            if (conflict.type === 'host' && !bound) {
              var local = conflict.local ? conflict.local.id : '';
              $('<li>').append($('<button type="button" class="btn btn-link p-0 remoteserver-review-host">')
                .text(t('compare-hosts') + ' · ' + t('source-host-id') + ' ' + conflict.id
                  + (local ? ' · ' + t('local-host-id') + ' ' + local : ''))
                .data({source: conflict.id, local: local})).appendTo(result);
            }
          });
        }
      } else if (!confirmServer && response && response.confirmserver && window.confirm(response.error)) {
        applyExport(btn, response.confirmserver);
      }
    });
  }

  root.on('click', '.remoteserver-apply-export', function() {
    if (window.confirm(t('confirm-apply-export'))) {
      applyExport($(this), '');
    }
  });

  function bindingFields(panel) {
    return {
      id: panel.closest('.remoteserver-card').data('id') || 0,
      source: panel.find('.remoteserver-binding-source').val(),
      host: panel.find('.remoteserver-binding-local').val()
    };
  }

  function showHostComparison(panel, comparison) {
    var review = panel.find('.remoteserver-host-comparison').empty().data('review', comparison.review);
    var table = $('<table class="table table-sm">').appendTo(review);
    $('<thead>').append($('<tr>').append($('<th>'), $('<th scope="col">').text(t('host-source')),
      $('<th scope="col">').text(t('host-local')))).appendTo(table);
    var body = $('<tbody>').appendTo(table);
    $.each({name: 'host-name', macs: 'host-macs', uuid: 'host-uuid', serial: 'host-serial'}, function(field, label) {
      var source = comparison.source[field], local = comparison.local[field];
      $('<tr>').append($('<th scope="row">').text(t(label)), $('<td>').text([].concat(source || []).join(', ') || '—'),
        $('<td>').text([].concat(local || []).join(', ') || '—')).appendTo(body);
    });
    if (comparison.bound) {
      $('<p>').text(t('hosts-bound')).appendTo(review);
      return;
    }
    $('<p>').text(t('host-binding-effect')).appendTo(review);
    var bind = $('<button type="button" class="btn btn-primary remoteserver-bind-host">').text(t('bind-host'));
    if (comparison.warning) {
      var acknowledge = $('<input type="checkbox" class="form-check-input remoteserver-binding-ack">');
      $('<label class="alert alert-warning d-block">').append(acknowledge, document.createTextNode(' ' + t('host-identity-warning')))
        .appendTo(review);
      bind.prop('disabled', true);
      acknowledge.on('change', function() { bind.prop('disabled', !this.checked); });
    }
    bind.appendTo(review);
  }

  root.on('click', '.remoteserver-review-host', function() {
    var panel = $(this).closest('.remoteserver-card').find('.remoteserver-host-binding');
    var local = $(this).data('local');
    panel.prop('open', true).find('.remoteserver-binding-source').val($(this).data('source')).trigger('input');
    // Empty when the report names no local host: an ID from another conflict must not stay.
    panel.find('.remoteserver-binding-local').val(local);
    panel.find(local ? '.remoteserver-compare-hosts' : '.remoteserver-binding-local').trigger('focus');
  });

  root.on('input', '.remoteserver-binding-source, .remoteserver-binding-local', function() {
    $(this).closest('.remoteserver-host-binding').find('.remoteserver-host-comparison').empty().removeData('review');
  });

  root.on('click', '.remoteserver-compare-hosts', function() {
    var button = $(this), panel = button.closest('.remoteserver-host-binding'), fields = bindingFields(panel);
    panel.find('.remoteserver-host-comparison').empty().removeData('review');
    button.prop('disabled', true);
    post('bindexistinghost', fields, function(err, response) {
      button.prop('disabled', false);
      var current = bindingFields(panel);
      if (!err && fields.host === current.host && fields.source === current.source) {
        showHostComparison(panel, response.comparison);
      }
    });
  });

  root.on('click', '.remoteserver-bind-host, .remoteserver-release-host', function() {
    var button = $(this), panel = button.closest('.remoteserver-host-binding'), fields = bindingFields(panel);
    var review = panel.find('.remoteserver-host-comparison'), releasing = button.hasClass('remoteserver-release-host');
    if (releasing) {
      if (!window.confirm(t('confirm-release-host'))) { return; }
      fields.confirmed = 1;
    } else {
      fields.review = review.data('review');
      fields.acknowledged = review.find('.remoteserver-binding-ack').is(':checked') ? 1 : 0;
    }
    button.prop('disabled', true);
    post(releasing ? 'releaseboundhost' : 'bindexistinghost', fields, function() {
      button.prop('disabled', false);
      review.empty().removeData('review');
    });
  });

  root.on('click', '.remoteserver-delete', function() {
    var card = $(this).closest('.remoteserver-card');
    if (!window.confirm(t('confirm-delete'))) {
      return;
    }
    post('deleteserver', {id: card.data('id'), confirmdel: 1}, function(err) {
      if (!err) {
        reloadCards();
      }
    });
  });

  // The edit modal: the card's own values in, the edited fields out. A refusal
  // (a new address or group while images are linked) comes back as a toast.
  root.on('click', '.remoteserver-edit', function() {
    var card = $(this).closest('.remoteserver-card');
    editing = card.attr('data-id');
    $('#remoteserver-edit-name').val(card.attr('data-name'));
    $('#remoteserver-edit-url').val(card.attr('data-url'));
    $('#remoteserver-edit-group').val(card.attr('data-group'));
    $('#remoteserver-edit-bandwidth').val(card.attr('data-bandwidth'));
    $('#remoteserver-edit-enabled').prop('checked', card.attr('data-enabled') === '1');
    $('#remoteserver-edit-pull-all').prop('checked', card.attr('data-pull-all') === '1');
    $('#remoteserver-edit-peer-pull').prop('checked', card.attr('data-peer-pull') === '1');
    $('#remoteserver-edit-peer-token').val(card.attr('data-peer-token'));
    editModal.modal('show');
  });

  $('#remoteserver-edit-commit').on('click', function() {
    var btn = $(this);
    if (!editing) {
      return;
    }
    btn.prop('disabled', true);
    var data = {
      id: editing,
      name: $('#remoteserver-edit-name').val(),
      url: $('#remoteserver-edit-url').val(),
      groupid: $('#remoteserver-edit-group').val(),
      receivebandwidth: $('#remoteserver-edit-bandwidth').val(),
      enabled: $('#remoteserver-edit-enabled').is(':checked') ? 1 : 0,
      pullall: $('#remoteserver-edit-pull-all').is(':checked') ? 1 : 0
    };
    var peerPull = $('#remoteserver-edit-peer-pull');
    if (peerPull.length) {
      data.peerapprovalpull = peerPull.is(':checked') ? 1 : 0;
      data.peerapprovaltoken = $('#remoteserver-edit-peer-token').val();
    }
    post('editserver', data, function(err) {
      btn.prop('disabled', false);
      if (!err) {
        editModal.modal('hide');
        reloadCards();
      }
    });
  });

  // The list that a button below a table belongs to.
  function listOf(button) {
    return $(button).closest('.btn-actionbox').parent().data('list');
  }

  /**
   * Posts for the rows of a list, one after the other. The buttons that act on
   * the ticked rows are off until the last answer, and then the list loads again.
   *
   * o: list, rows, title {String} for a message, sub, body {Function} the fields
   *    of the post for one row, each {Function} optional, runs after each answer
   *    with the row and the reason of a refusal, done {Function} optional, saved
   *    {Function} optional, gets the rowID of each saved row before the reload.
   * Returns the run of $.postInTurn().
   */
  function postRows(o) {
    var key = o.list.key, posted = [];
    running[key] = true;
    syncButtons(o.list);
    return $.postInTurn(base + o.sub, o.rows, o.body, function(row, reason) {
      if (reason === '') {
        posted.push(row.rowID);
      }
      if (o.each) {
        o.each(row, reason);
      }
    }, function(refused) {
      // The list can be closed, or open again, by now.
      var list = lists[key];
      delete running[key];
      if (refused.some(function(item) { return item.reason === null; })) {
        $.notify(o.title, t('no-answer'), 'error');
      }
      if (o.done) {
        o.done();
      }
      if (list && list.table) {
        // A refused row keeps its tick, for another try.
        list.table.rows(posted.map(function(id) { return '#' + id; })).deselect();
        syncButtons(list);
      }
      if (o.saved) {
        o.saved(posted);
      }
      reloadList(key);
    });
  }

  function linkFields(row) {
    return {link: row.link.id};
  }

  /**
   * Opens a dialog that names the ticked rows and asks about them. Its button
   * posts for each one.
   *
   * o: as in postRows(), and modal {String} its ID, question {String}, name
   *    {Function} optional, the text for one row.
   */
  function askRows(o) {
    o.modal = $('#' + o.modal).data('asked', o);
    o.name = o.name || function(row) { return row.name; };
    o.modal.find('.remoteserver-rows-question').text(o.question);
    nameRows(o);
    lockRows(o, false);
    o.modal.modal('show');
  }

  // While the posts go out, the button is off and the one choice for all rows stays.
  function lockRows(o, off) {
    o.modal.find('.remoteserver-rows-commit, select').prop('disabled', off);
  }

  function nameRows(o) {
    o.modal.find('.remoteserver-rows-names').empty().append(o.rows.map(function(row) {
      return $('<li>').text(o.name(row));
    }));
  }

  $('.remoteserver-rows-commit').on('click', function() {
    var o = $(this).closest('.modal').data('asked');
    // The dialog can be open for other rows when a late answer comes.
    function isShown() {
      return o.modal.data('asked') === o;
    }
    lockRows(o, true);
    nameRows(o);
    o.each = function(row, reason) {
      var at = o.rows.indexOf(row), item = isShown() ? o.modal.find('.remoteserver-rows-names li').eq(at) : $();
      if (reason === '') {
        o.rows.splice(at, 1);
        item.remove();
      } else if (reason) {
        item.addClass('text-danger').text(o.name(row) + ': ' + reason);
      }
    };
    o.done = function() {
      if (!isShown()) {
        return;
      }
      // The button asks again for the rows that are left.
      lockRows(o, false);
      if (!o.rows.length) {
        $.hideModal(o.modal);
      }
    };
    o.run = postRows(o);
  });

  // Cancel: the rows that are not asked for yet stay as they are.
  $('.remoteserver-rows-modal').on('hide.bs.modal', function() {
    var o = $(this).data('asked');
    if (o && o.run) {
      o.run.stop();
    }
  });

  root.on('click', '.remoteserver-unlink', function() {
    var list = listOf(this), rows = tickedRows(list);
    function isMoving(row) {
      return row.link.state === states.linkMoving;
    }
    askRows({
      list: list,
      rows: rows,
      title: t('unlink'),
      modal: 'remoteserver-unlink-modal',
      question: t(rows.some(isMoving) ? 'confirm-unlink-moving' : 'confirm-unlink'),
      name: function(row) {
        return row.name + (isMoving(row) ? ' (' + t('state-' + states.linkMoving) + ')' : '');
      },
      sub: 'unlink',
      body: linkFields,
      saved: function(ids) { relinkImages(list.key, ids, null); }
    });
  });

  root.on('click', '.remoteserver-accept', function() {
    var list = listOf(this);
    askRows({
      list: list,
      rows: tickedRows(list),
      title: t('accept'),
      modal: 'remoteserver-accept-modal',
      question: t('confirm-accept'),
      sub: 'accept',
      body: linkFields
    });
  });

  root.on('click', '.remoteserver-pull-now', function() {
    var list = listOf(this);
    postRows({list: list, rows: tickedRows(list), title: t('pull-now'), sub: 'pullnow', body: linkFields});
  });

  $.each(['on', 'off'], function(i, value) {
    root.on('click', '.remoteserver-auto-' + value, function() {
      var list = listOf(this);
      postRows({
        list: list,
        rows: tickedRows(list),
        title: t('auto-' + value),
        sub: 'setauto',
        body: function(row) { return $.extend(linkFields(row), {auto: value === 'on' ? 1 : 0}); }
      });
    });
  });

  root.on('click', '.remoteserver-pull-open', function() {
    var list = listOf(this), row = tickedRows(list)[0];
    pulling = {key: list.key, id: list.id, remote: row.id, rowID: row.rowID};
    $('#remoteserver-pull-source').text(row.name);
    $('#remoteserver-pull-name').val(row.defaultName || '');
    $('#remoteserver-pull-path').val(row.defaultPath || '');
    $('#remoteserver-pull-auto').prop('checked', false);
    $('#remoteserver-pull-commit').prop('disabled', false);
    modal.modal('show');
  });

  $('#remoteserver-pull-commit').on('click', function() {
    var btn = $(this), pull = pulling;
    if (!pull) {
      return;
    }
    btn.prop('disabled', true);
    post('pick', {
      id: pull.id,
      remoteid: pull.remote,
      name: $('#remoteserver-pull-name').val(),
      path: $('#remoteserver-pull-path').val(),
      auto: $('#remoteserver-pull-auto').is(':checked') ? 1 : 0
    }, function(err, answer) {
      // The dialog can be open for another image by now.
      if (pulling === pull) {
        btn.prop('disabled', false);
        if (!err) {
          modal.modal('hide');
        }
      }
      if (!err) {
        if (answer && answer.link) {
          relinkImages(pull.key, [pull.rowID], answer.link);
        }
        reloadList(pull.key);
      }
    });
  });

  // The choices of the destination site of Pull group (#2867). '' for none: this
  // server has no site to choose, or the user may not pull a group.
  function siteOptions(sites) {
    if (!t('may-pull-group') || !sites.length) {
      return '';
    }
    // Blank keeps the site names of the source.
    return '<option value="">' + e(t('dest-site-source')) + '</option>' + sites.map(function(site) {
      return '<option value="' + e(site.id) + '">' + e(site.name) + '</option>';
    }).join('');
  }

  root.on('click', '.remoteserver-pull-group', function() {
    var list = listOf(this), sites = siteOptions(list.answer.sites || []), choice = $('#remoteserver-pull-group-site').html(sites).val('');
    $('#remoteserver-pull-group-sites').toggleClass('d-none', !sites);
    askRows({
      list: list,
      rows: tickedRows(list),
      title: t('pull-group'),
      modal: 'remoteserver-pull-group-modal',
      question: t('confirm-pull-group'),
      sub: 'pullgroup',
      body: function(row) { return {id: list.id, group: row.name, site: choice.val() || ''}; }
    });
  });

  root.on('click', '.remoteserver-pick-snapin', function() {
    var list = listOf(this);
    snapinDialog(list, tickedRows(list)[0], list.answer.groups);
  });

  // What the list showed for a printer. The server refuses one that changed.
  function printerFields(list, row) {
    return {
      id: list.id, source: row.id, serverId: row.serverId, sourceName: row.name, sourceType: row.type, expected: row.localID
    };
  }

  function openPrinter(list, name) {
    var row = tickedRows(list)[0];
    mapping = {
      key: list.key, row: row, fields: printerFields(list, row), dialog: $('#remoteserver-' + name + '-modal'),
      commit: $('#remoteserver-' + name + '-commit').prop('disabled', true)
    };
    mapping.dialog.find('.remoteserver-printer-name').text(row.name);
    mapping.dialog.modal('show');
    return mapping;
  }

  // answer: of the post, with the ID of the local printer. name: its name.
  function printerSaved(asked, err, answer, name) {
    var list = lists[asked.key], localID = Number(!err && answer && answer.localId) || 0;
    // The dialog can be open for another printer by now.
    if (mapping === asked) {
      asked.commit.prop('disabled', false);
      if (!err) {
        asked.dialog.modal('hide');
      }
    }
    if (localID) {
      // A new printer can be mapped to another row, also before a reload works.
      if (list && list.answer && !list.answer.local.some(function(printer) { return Number(printer.id) === localID; })) {
        list.answer.local.push({id: localID, name: name});
      }
      relinkPrinters(asked.key, [asked.row.rowID], localID, name);
    }
    if (!err) {
      reloadList(asked.key);
    }
  }

  root.on('click', '.remoteserver-map-printer', function() {
    var list = listOf(this), choice = $('#remoteserver-map-printer-local').empty();
    openPrinter(list, 'map-printer');
    $('<option>').val('').text(t('snapin-choose')).appendTo(choice);
    $.each(list.answer.local, function(i, printer) {
      $('<option>').val(printer.id).text(printer.name).appendTo(choice);
    });
    choice.val(mapping.row.localID || '').trigger('change');
  });

  $('#remoteserver-map-printer-local').on('change', function() {
    $('#remoteserver-map-printer-commit').prop('disabled', !$(this).val());
  });

  $('#remoteserver-map-printer-commit').on('click', function() {
    var asked = mapping, choice = $('#remoteserver-map-printer-local'), name = choice.find('option:selected').text();
    asked.commit.prop('disabled', true);
    post('mapRemotePrinter', $.extend({target: choice.val()}, asked.fields), function(err, answer) {
      printerSaved(asked, err, answer, name);
    });
  });

  // The form is the one of the printer page, so it has the same fields and
  // labels, and the fields of a plugin. It posts to mapRemotePrinter.
  root.on('click', '.remoteserver-create-printer', function() {
    var asked = openPrinter(listOf(this), 'create-printer'), holder = $('#remoteserver-create-printer-form').empty();
    function failed() {
      if (mapping === asked) {
        holder.setLoading(false);
        holder.text(t('printer-form-failed'));
      }
    }
    holder.setLoading(true);
    $.get('../management/index.php?node=printer&sub=addModal', function(html) {
      var form = $('<div>').html(html).find('#create-form');
      if (mapping !== asked) {
        return;
      }
      if (!form.length) {
        failed();
        return;
      }
      holder.setLoading(false);
      prefixFormIds(form, 'remoteserver-printer-');
      form.attr('action', base + 'mapRemotePrinter');
      $.each($.extend({create: 1}, asked.fields), function(name, value) {
        $('<input type="hidden">').attr('name', name).val(value).appendTo(form);
      });
      holder.html(form);
      form.find('[name="printer"]').val(asked.row.name);
      form.find('[name="printertype"]').val(asked.row.knownType).trigger('change');
      form.initPrinterFormUI({node: 'printer'});
      form.on('submit', function(event) {
        event.preventDefault();
        asked.commit.trigger('click');
      });
      asked.commit.prop('disabled', false);
    }).fail(failed);
  });

  $('#remoteserver-create-printer-commit').on('click', function() {
    var asked = mapping, form = $('#remoteserver-create-printer-form form'),
      name = String(form.find('[name="printer"]').val() || '').trim();
    asked.commit.prop('disabled', true);
    form.processForm(function(err, answer) {
      printerSaved(asked, err, answer, name);
    }, ':input:visible');
  });

  root.on('click', '.remoteserver-unlink-printer', function() {
    var list = listOf(this);
    askRows({
      list: list,
      rows: tickedRows(list),
      title: t('unlink'),
      modal: 'remoteserver-unlink-printer-modal',
      question: t('confirm-unlink-printer'),
      name: function(row) { return row.name + ' (' + row.localName + ')'; },
      sub: 'unlinkRemotePrinter',
      body: function(row) { return printerFields(list, row); },
      saved: function(ids) { relinkPrinters(list.key, ids, 0, ''); }
    });
  });

  // The Create replication token card (#3043). The token is in the answer
  // once. It is shown in a read-only box with a Copy button, never put in
  // storage or a URL, and the box is emptied before the next request and
  // when the page goes away.
  var tokenCard = $('#remoteserver-token-card'),
    tokenBody = tokenCard.find('.card-body'),
    tokenValue = $('#remoteserver-token-value'),
    tokenResult = $('#remoteserver-token-result');

  function tokenText(key) {
    return tokenBody.attr('data-' + key) || '';
  }

  function clearToken() {
    tokenValue.val('');
    tokenResult.addClass('d-none');
    $('#remoteserver-token-note').empty();
  }

  $('#remoteserver-token-create').on('click', function() {
    var btn = $(this);
    clearToken();
    btn.prop('disabled', true);
    post('replicationtoken', {
      name: $('#remoteserver-token-name').val(),
      expires: $('#remoteserver-token-expires').val(),
      sites: $('#remoteserver-token-sites').val() || []
    }, function(err, res) {
      btn.prop('disabled', false);
      if (err || !res || !res.token) {
        return;
      }
      tokenValue.val(res.token);
      $('#remoteserver-token-note').html(
        e(tokenText('shown-once')) + ' ' + e(tokenText('revoke')) + ' <a href="../management/index.php?node=user&sub=edit&id='
        + encodeURIComponent(res.userID) + '">' + e(res.user) + '</a>'
      );
      tokenResult.removeClass('d-none');
      $('#remoteserver-token-name').val('');
    });
  });

  $('#remoteserver-token-copy').on('click', function() {
    var btn = $(this), text = tokenValue.val();
    function done() {
      btn.text(tokenText('copied'));
      setTimeout(function() {
        btn.text(tokenText('copy'));
      }, 2000);
    }
    // When the browser does not copy: select the box for Ctrl+C.
    $.copyText(text).then(done, function() {
      tokenValue.trigger('focus').trigger('select');
    });
  });

  $(window).on('pagehide', clearToken);

  reloadCards();
})(jQuery);
