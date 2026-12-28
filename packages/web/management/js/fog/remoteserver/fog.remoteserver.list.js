/**
 * The Remote FOG Servers page (ADR 0055, slice 3b).
 *
 * One card per server, drawn from one JSON list. The card shows the next
 * step for the server's state: confirm the pin, save a token, then list the
 * source's images and pull them. A token is write-only: the box is cleared
 * after every save and the list never holds a token. The images of a source
 * are asked live when the administrator opens them. Nothing here polls.
 * Every value from the server is escaped before it goes into markup.
 */
(function($) {
  var root = $('#remoteserver-cards'),
    addBtn = $('#remoteserver-add'),
    modal = $('#remoteserver-pull-modal'),
    editModal = $('#remoteserver-edit-modal'),
    base = '../management/index.php?node=' + Common.node + '&sub=',
    pulling = null,
    editing = null,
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
    });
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
      html += '<p>' + e(t('token-help')) + '</p>'
        + '<input type="password" class="form-control remoteserver-token" '
        + 'autocomplete="new-password" spellcheck="false" placeholder="' + e(t('token-placeholder')) + '">';
    } else {
      html += '<div class="remoteserver-images"></div><div class="remoteserver-groups"></div>'
        + '<div class="remoteserver-snapins"></div>';
      if (t('may-apply-export')) {
        var sites = JSON.parse(t('apply-sites') || '[]');
        var siteID = 'remoteserver-apply-site-' + e(s.id);
        if (sites.length) {
          html += '<label for="' + siteID + '">' + e(t('apply-site')) + '</label>'
            + '<select class="form-select remoteserver-apply-site" id="' + siteID + '">'
            + '<option value="">' + e(t('apply-no-site')) + '</option>';
          $.each(sites, function(i, site) {
            html += '<option value="' + e(site.id) + '">' + e(site.name) + '</option>';
          });
          html += '</select>';
        }
        html += '<label class="form-check mt-2"><input class="form-check-input remoteserver-apply-images" type="checkbox"> '
          + e(t('apply-image-assignments')) + '</label>'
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
      'snapinChanges', 'snapinPending', 'snapinWithheld'].forEach(function(key) {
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
      + (config.summary && config.summary.snapinAssignmentsUnsupported
        ? '<p>' + e(t('schedule-snapins-unsupported')) + '</p>' : '')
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
      + '<label class="form-check"><input class="form-check-input" type="checkbox" name="snapinAssignments" value="1"'
      + (config.snapinAssignments ? ' checked' : '') + '> ' + e(t('schedule-snapins')) + '</label>'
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
      return '<button class="btn btn-primary float-end remoteserver-save-token">'
        + e(t('save-token')) + '</button>';
    }
    // Floats in a block footer: the primary is emitted first and lands rightmost.
    return actionGroup('end', 'primary', [
      {may: true, handler: 'remoteserver-show-images', text: t('show-images')},
      {may: true, handler: 'remoteserver-show-groups', text: t('show-groups')},
      {may: t('may-pick-snapin'), handler: 'remoteserver-show-snapins', text: t('show-snapins')}
    ]) + actionGroup('end', 'secondary', [
      {may: s.canPullFirmware, handler: 'remoteserver-pull-firmware', text: t('pull-firmware')},
      {may: t('may-apply-host-snapins'), handler: 'remoteserver-host-snapins', text: t('apply-host-snapins')}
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
        + '" data-enabled="' + e(s.enabled) + '" data-peer-pull="' + e(s.peerApprovalPull)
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
        panel.find('.remoteserver-settings-message').text(response && response.error);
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
      panel.find('.remoteserver-settings-message').text(err ? response.error : response.msg);
      panel.find('tbody tr').each(function() {
        var result = (response.results || {})[$(this).attr('data-key')];
        if (typeof result === 'string') {
          $(this).find('.remoteserver-settings-status').text(result);
        }
      });
    });
  });

  function imageRow(s, img) {
    var link = img.link, cells = '', actions = '';
    cells += '<td>' + e(img.name) + '</td><td>' + e(img.generation) + '</td><td>' + e(size(img.size)) + '</td>'
      + '<td>' + e(img.transferable ? t('yes') : t('no')) + '</td>';
    if (link) {
      // A pulling link with a message is paused: a cut or a wait.
      var label = link.state === states.linkPulling && link.message ? 'state-paused' : 'state-' + link.state;
      cells += '<td>' + e(t(label) || t('state-unknown'))
        + (link.message ? ' - ' + e(link.message) : '') + '</td>';
      // A flex row in a fixed order: Unlink (danger) left, Update (primary) right.
      actions += '<div class="d-flex align-items-center gap-2">'
        + '<button class="btn btn-sm btn-danger remoteserver-unlink" data-state="'
        + e(link.state) + '">' + e(t('unlink')) + '</button>'
        + '<label class="mb-0"><input type="checkbox" class="remoteserver-auto" '
        + (link.auto ? 'checked' : '') + '> ' + e(t('auto')) + '</label>'
        + '<button class="btn btn-sm btn-success remoteserver-pull-now">' + e(t('pull-now')) + '</button>';
      if (link.state === states.linkConflict) {
        actions += '<button class="btn btn-sm btn-warning remoteserver-accept">' + e(t('accept')) + '</button>';
      }
      actions += '<button class="btn btn-sm btn-primary remoteserver-update-auto">' + e(t('update')) + '</button>'
        + '</div>';
    } else {
      cells += '<td></td>';
      actions += '<button class="btn btn-sm btn-secondary remoteserver-pull-open"'
        + (img.transferable ? '' : ' disabled') + '>' + e(t('pull')) + '</button>';
    }
    // Every row action posts to a sub that needs the edit right. Pull makes
    // an image, so it needs more.
    if (!t(link ? 'may-edit' : 'may-pull')) {
      actions = '';
    }
    return '<tr data-remote="' + e(img.id) + '" data-name="' + e(img.defaultName || '') + '" data-path="'
      + e(img.defaultPath || '') + '" data-title="' + e(img.name) + '"'
      + (link ? ' data-link="' + e(link.id) + '"' : '') + '>' + cells + '<td>' + actions + '</td></tr>';
  }

  function showImages(card) {
    var id = card.data('id'), box = card.find('.remoteserver-images');
    get('getRemoteImages&id=' + encodeURIComponent(id), function(err, res) {
      var html = '';
      if (err) {
        return;
      }
      html = '<table class="table table-bordered"><thead><tr>'
        + '<th>' + e(t('col-name')) + '</th><th>' + e(t('col-generation')) + '</th>'
        + '<th>' + e(t('col-size')) + '</th><th>' + e(t('col-transferable')) + '</th>'
        + '<th>' + e(t('col-local')) + '</th><th></th></tr></thead><tbody>';
      $.each(res.data || [], function(i, img) {
        html += imageRow({id: id}, img);
      });
      box.html(html + '</tbody></table>');
      // The list is open, so its button now closes it (#3042).
      card.find('.remoteserver-show-images').text(t('hide-images'));
    });
  }

  function hostSnapinDialog(card) {
    var title = 'remote-host-snapin-title';
    var dialog = $('<div class="modal fade" tabindex="-1" aria-labelledby="' + title
      + '"><div class="modal-dialog"><div class="modal-content">'
      + '<div class="modal-header"><h5 class="modal-title" id="' + title + '">' + e(t('apply-host-snapins'))
      + '</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="'
      + e(t('snapin-close')) + '"></button></div><div class="modal-body"></div><div class="modal-footer"></div>'
      + '</div></div></div>').appendTo(document.body);
    var body = dialog.find('.modal-body'), footer = dialog.find('.modal-footer');
    var hosts = $('<select class="form-select" id="remote-host-snapin-host" disabled></select>').appendTo(
      $('<div class="mb-3"></div>').append($('<label for="remote-host-snapin-host">').text(t('host-snapins-choose'))).appendTo(body));
    $('<option>').val('').text(t('host-snapins-choose')).appendTo(hosts);
    var report = $('<div aria-live="polite"></div>').appendTo(body);
    var preview = $('<button type="button" class="btn btn-secondary" disabled>').text(t('host-snapins-preview')).appendTo(footer);
    var apply = $('<button type="button" class="btn btn-primary" disabled>').text(t('apply-host-snapins')).appendTo(footer);
    var plan = null;
    function request(data, callback) {
      preview.add(apply).add(hosts).prop('disabled', true);
      $.ajax({
        type: 'POST',
        url: base + 'applyhostsnapins',
        data: $.extend({id: card.data('id')}, data),
        dataType: 'json'
      }).done(callback).fail(function(xhr) {
        plan = null;
        report.empty().append($('<p class="text-danger">').text(xhr.responseJSON && xhr.responseJSON.error || t('host-snapins-preview')));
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
          report.append($('<p>').text(t('host-snapins-pending')));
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
        report.append($('<p>').text(t('host-snapins-none')));
      }
      if (data.withheld) {
        report.append($('<p>').text(data.withheld));
      }
    });
  }

  root.on('click', '.remoteserver-host-snapins', function() {
    hostSnapinDialog($(this).closest('.remoteserver-card'));
  });

  function snapinDialog(card, entry, groups) {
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
      var fields = {id: card.data('id'), source: entry.id, sourceName: entry.name, sourceHash: entry.sha512};
      $.each(form.serializeArray(), function(i, item) { fields[item.name] = item.value; });
      var submit = form.find('[type="submit"]').prop('disabled', true);
      post('pickSnapin', fields, function(error) {
        submit.prop('disabled', false);
        if (!error) {
          dialog.modal('hide');
          showSnapins(card, 0);
        }
      });
    });
    dialog.one('hidden.bs.modal', function() { dialog.remove(); });
    dialog.modal('show');
  }

  function showSnapins(card, after) {
    var box = card.find('.remoteserver-snapins');
    get('getRemoteSnapins&id=' + encodeURIComponent(card.data('id')) + '&after=' + after, function(err, response) {
      if (err) {
        return;
      }
      var table = $('<table class="table table-bordered"><thead><tr><th></th><th></th><th>SHA-512</th><th></th><th></th></tr></thead><tbody></tbody></table>');
      var headings = table.find('th');
      headings.eq(0).text(t('col-name'));
      headings.eq(1).text(t('col-size'));
      headings.eq(3).text(t('col-local'));
      var picks = {};
      $.each(response.picks, function(i, pick) { picks[pick.rspSourceID] = pick; });
      $.each(response.data, function(i, entry) {
        var pick = picks[entry.id], row = $('<tr>'), done = !!pick && pick.rspState === 'complete',
          changed = done && (pick.rspSourceName !== entry.name || pick.rspHash !== entry.sha512);
        $('<td>').text(entry.name).appendTo(row);
        $('<td>').text(size(entry.size)).appendTo(row);
        $('<td class="text-break">').text(entry.sha512).appendTo(row);
        var local = $('<td>').text(pick ? t('snapin-pick-' + (changed ? 'changed' : pick.rspState)) + (pick.rspMessage ? ': ' + pick.rspMessage : '') : '').appendTo(row);
        // The server sends no name to a user who may not view snapins.
        if (done && pick.sName) {
          local.append(' ', $('<a>').attr('href', '../management/index.php?node=snapin&sub=edit&id=' + encodeURIComponent(pick.rspLocalID)).text(pick.sName));
        }
        // One local snapin for each remote snapin: only its delete allows
        // another pick.
        if (done) {
          $('<td>').appendTo(row);
          table.find('tbody').append(row);
          return;
        }
        var action = $('<button type="button" class="btn btn-sm btn-secondary">').text(t('pick-snapin'));
        action.prop('disabled', !entry.transferable || !response.groups.length || (!!pick && /^(queued|running|cleanup)$/.test(pick.rspState)));
        action.on('click', function() { snapinDialog(card, entry, response.groups); });
        $('<td>').append(action).appendTo(row);
        table.find('tbody').append(row);
      });
      box.empty().append(table);
      if (response.next) {
        $('<button type="button" class="btn btn-secondary">').text(t('snapin-next'))
          .on('click', function() { showSnapins(card, response.next); }).appendTo(box);
      }
    });
  }

  root.on('click', '.remoteserver-show-snapins', function() {
    showSnapins($(this).closest('.remoteserver-card'), 0);
  });

  // A Show button opens its list; on an open list it reads Hide and closes it.
  // Returns true when it closed the list, so the caller loads nothing.
  function closeIfOpen(btn, box, kind) {
    if (!box.children().length) {
      return false;
    }
    box.empty();
    btn.text(t('show-' + kind));
    return true;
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
        reloadCards();
      }
    });
  });

  root.on('click', '.remoteserver-pull-firmware', function() {
    var button = $(this).prop('disabled', true);
    post('pullfirmware', {id: button.closest('.remoteserver-card').data('id')}, function() {
      button.prop('disabled', false);
    });
  });

  root.on('click', '.remoteserver-show-images', function() {
    var btn = $(this), card = btn.closest('.remoteserver-card');
    if (closeIfOpen(btn, card.find('.remoteserver-images'), 'images')) {
      return;
    }
    showImages(card);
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

  // Slice 3c: the source's host groups, each with a one-shot Pull group.
  root.on('click', '.remoteserver-show-groups', function() {
    var btn = $(this), card = btn.closest('.remoteserver-card'), box = card.find('.remoteserver-groups');
    if (closeIfOpen(btn, box, 'groups')) {
      return;
    }
    get('getRemoteGroups&id=' + encodeURIComponent(card.data('id')), function(err, res) {
      var html = '';
      if (err) {
        return;
      }
      // #2867: the destination site, offered only while the install has
      // real sites. Blank keeps the source's site names.
      if (t('may-pull-group') && (res.sites || []).length) {
        html += '<div class="mb-2"><label class="form-label" for="remoteserver-site-' + e(card.data('id')) + '">'
          + e(t('dest-site')) + '</label><select class="form-select remoteserver-pull-site" id="remoteserver-site-'
          + e(card.data('id')) + '"><option value="">' + e(t('dest-site-source')) + '</option>';
        $.each(res.sites, function(i, s) {
          html += '<option value="' + e(s.id) + '">' + e(s.name) + '</option>';
        });
        html += '</select></div>';
      }
      html += '<table class="table table-bordered"><thead><tr><th>' + e(t('col-group'))
        + '</th><th></th></tr></thead><tbody>';
      $.each(res.data || [], function(i, g) {
        html += '<tr data-group="' + e(g.name) + '"><td>' + e(g.name) + '</td><td>'
          + (t('may-pull-group')
            ? '<button class="btn btn-sm btn-secondary remoteserver-pull-group">'
              + e(t('pull-group')) + '</button>'
            : '')
          + '</td></tr>';
      });
      box.html(html + '</tbody></table>');
      btn.text(t('hide-groups'));
    });
  });

  root.on('click', '.remoteserver-pull-group', function() {
    var btn = $(this), card = btn.closest('.remoteserver-card');
    if (!window.confirm(t('confirm-pull-group'))) {
      return;
    }
    btn.prop('disabled', true);
    post('pullgroup', {
      id: card.data('id'),
      group: btn.closest('tr').attr('data-group'),
      site: card.find('.remoteserver-pull-site').val() || ''
    }, function() {
      btn.prop('disabled', false);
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
            if (conflict.type === 'host' && (conflict.fields || []).indexOf('imageAssignment') === -1) {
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
      enabled: $('#remoteserver-edit-enabled').is(':checked') ? 1 : 0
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

  root.on('click', '.remoteserver-pull-open', function() {
    var tr = $(this).closest('tr');
    pulling = {id: $(this).closest('.remoteserver-card').data('id'), remote: tr.data('remote')};
    $('#remoteserver-pull-source').text(tr.attr('data-title'));
    $('#remoteserver-pull-name').val(tr.attr('data-name'));
    $('#remoteserver-pull-path').val(tr.attr('data-path'));
    $('#remoteserver-pull-auto').prop('checked', false);
    modal.modal('show');
  });

  $('#remoteserver-pull-commit').on('click', function() {
    var btn = $(this);
    if (!pulling) {
      return;
    }
    btn.prop('disabled', true);
    post('pick', {
      id: pulling.id,
      remoteid: pulling.remote,
      name: $('#remoteserver-pull-name').val(),
      path: $('#remoteserver-pull-path').val(),
      auto: $('#remoteserver-pull-auto').is(':checked') ? 1 : 0
    }, function(err) {
      var card = root.find('.remoteserver-card[data-id="' + pulling.id + '"]');
      btn.prop('disabled', false);
      if (!err) {
        modal.modal('hide');
        showImages(card);
      }
    });
  });

  function linkAction(btn, sub, extra, confirmText) {
    var tr = btn.closest('tr'), card = btn.closest('.remoteserver-card');
    if (confirmText && !window.confirm(confirmText)) {
      return;
    }
    post(sub, $.extend({link: tr.data('link')}, extra), function(err) {
      if (!err) {
        showImages(card);
      }
    });
  }

  root.on('click', '.remoteserver-pull-now', function() {
    linkAction($(this), 'pullnow', {});
  });
  root.on('click', '.remoteserver-accept', function() {
    linkAction($(this), 'accept', {});
  });
  root.on('click', '.remoteserver-update-auto', function() {
    var tr = $(this).closest('tr');
    linkAction($(this), 'setauto', {auto: tr.find('.remoteserver-auto').is(':checked') ? 1 : 0});
  });
  root.on('click', '.remoteserver-unlink', function() {
    linkAction(
      $(this),
      'unlink',
      {},
      $(this).attr('data-state') === states.linkMoving ? t('confirm-unlink-moving') : t('confirm-unlink')
    );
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
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(done);
      return;
    }
    // No clipboard API (a page that is not secure): select the box for Ctrl+C.
    tokenValue.trigger('focus').trigger('select');
    done();
  });

  $(window).on('pagehide', clearToken);

  reloadCards();
})(jQuery);
