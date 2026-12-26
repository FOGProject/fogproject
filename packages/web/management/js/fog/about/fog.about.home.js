(function($) {
  // A version as VersionLabel::html() writes it: the label, then the date and a
  // link to the commit when they are known. The values can come from another
  // server, so the commit is checked before it goes into a link.
  var commitLabel = $('#fogversion').attr('data-commit-label') || 'Commit';
  function versionHtml(label, commit, date) {
    var html = esc(label);
    if (!/^[0-9a-f]{40}$/.test(commit || '')) {
      return html;
    }
    return html + (date ? ' &middot; ' + esc(date) : '') + ' &middot; ' + esc(commitLabel)
      + ' <a href="https://github.com/FOGProject/fogproject/commit/' + commit
      + '" target="_blank" rel="noopener noreferrer"><code>' + commit.substr(0, 10) + '</code></a>';
  }

  // Copy the text of a field, and say in `status` whether it worked. The two
  // messages are data attributes of `texts`.
  async function copyField(field, status, texts) {
    var copied = false;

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
    status.text(texts.attr(copied ? 'data-copied' : 'data-copy-failed'));
  }

  // The update command of a channel, with its Copy button. It runs nothing.
  function commandCell(row) {
    var field = $('<input type="text" readonly class="form-control font-monospace">')
      .attr('aria-label', updates.attr('data-command') + ': ' + row.channel)
      // Wide enough to read the whole command, with room for the padding.
      .css('min-width', (row.command.length + 4) + 'ch')
      .val(row.command);
    return $('<td>').append($('<div class="input-group input-group-sm flex-nowrap">').append(
      field,
      $('<button type="button" class="btn btn-secondary">').text(updates.attr('data-copy'))
        .on('click', function() {
          copyField(field[0], $('#fog-update-command-status'), updates);
        })
    ));
  }

  var updates = $('#fog-update-information'),
    published = $.Deferred(),
    channels = [];
  if (updates.length) {
    $.getJSON('../status/updateinfo.php').done(function(data) {
      if (!data || !Array.isArray(data.rows)) {
        updates.find('.fog-update-unavailable').removeClass('d-none');
        return;
      }
      channels = data.rows;
      var body = updates.find('tbody'),
        // A column that is empty in every row is not shown.
        hasStatus = data.rows.some(function(row) { return row.status; });
      updates.find('th.fog-update-status').toggleClass('d-none', !hasStatus);
      data.rows.forEach(function(row) {
        $('<tr>')
          .append($('<th scope="row">').text(row.channel))
          .append($('<td>').html(versionHtml(row.version, row.commit)))
          .append(hasStatus ? $('<td>').text(row.status) : null)
          .append(commandCell(row))
          .appendTo(body);
      });
      $('#fog-update-command-help').removeClass('d-none');
      updates.find('table').removeClass('d-none');
    }).fail(function() {
      updates.find('.fog-update-unavailable').removeClass('d-none');
    }).always(function() {
      updates.find('.fog-update-loading').addClass('d-none');
      published.resolve(channels);
    });
  } else {
    published.resolve(channels);
  }

  // The FOS Release and Latest builds, beside the installed files.
  var fos = $('#fog-fos-versions'),
    catalogs = {},
    buildTag = /^\d{8}-\d{6}$/,
    releaseTag = /^\d+(\.\d+)+$/;

  // The leading number of a version: 6.18.65 of "6.18.65-custom".
  function versionNumber(text) {
    return (/^\d+(\.\d+)+/.exec(text) || [''])[0];
  }

  // 6.18.65, 1.8.1 and 20261219-124953 all compare field by field.
  function isOlder(installed, available) {
    var left = installed.split(/[.-]/).map(Number),
      right = available.split(/[.-]/).map(Number);
    for (var i = 0; i < Math.max(left.length, right.length); i++) {
      if ((left[i] || 0) !== (right[i] || 0)) {
        return (left[i] || 0) < (right[i] || 0);
      }
    }
    return false;
  }

  // The published build of an installed file in a channel.
  function fosBuild(row, channel) {
    var data = catalogs[channel] || {};
    // The kernel catalog also has the init files of the same release.
    return (data.status !== 'ready' ? [] : (row.attr('data-fos-role') === 'kernel' ? data.data : data.companions))
      .filter(function(file) {
        return file.id.split('_').pop() === row.attr('data-fos-arch');
      })[0];
  }

  // When the build with this tag was made, in seconds, or 0 when not known. The
  // tag of a build is its date. A release is dated by the Release column, and an
  // older release was made before that one.
  function fosBuilt(tag, release) {
    var date = /^(\d{4})(\d\d)(\d\d)-(\d\d)(\d\d)(\d\d)$/.exec(tag);
    if (date) {
      return Date.UTC(date[1], date[2] - 1, date[3], date[4], date[5], date[6]) / 1000;
    }
    return release && releaseTag.test(tag) && releaseTag.test(release.tag_name)
      && !isOlder(release.tag_name, tag) ? release.created : 0;
  }

  // Tags of one form order the builds. A release tag (1.8.1) and a build tag
  // (20261219-124953) do not compare. There the kernel or Buildroot version
  // decides, and for one version the date. When a tag or a version is not known,
  // no update is claimed.
  function hasFosUpdate(row, build) {
    var installed = {version: versionNumber(row.attr('data-version')), tag: row.attr('data-tag')},
      available = {version: versionNumber(build.version), tag: build.tag_name},
      built;
    if (!installed.tag || !available.tag || !installed.version || !available.version) {
      return false;
    }
    var sameForm = [buildTag, releaseTag].some(function(form) {
      return form.test(installed.tag) && form.test(available.tag);
    });
    if (sameForm) {
      return isOlder(installed.tag, available.tag);
    }
    if (isOlder(installed.version, available.version) || isOlder(available.version, installed.version)) {
      return isOlder(installed.version, available.version);
    }
    built = fosBuilt(installed.tag, fosBuild(row, 'release'));
    return built > 0 && built < build.created;
  }

  function showFos(channel) {
    var state = (catalogs[channel] || {}).status,
      absent = ['ready', 'missing', 'empty'].indexOf(state) < 0 ? 'data-unavailable' : 'data-missing';
    fos.find('tr[data-fos-arch!=""][data-fos-arch]').each(function() {
      var row = $(this),
        cell = row.find('.fos-' + channel),
        build = fosBuild(row, channel);
      if (!build) {
        cell.text(fos.attr(absent));
        return;
      }
      cell.text(versionNumber(build.version) || fos.attr('data-unavailable'))
        .append($('<div>').text(fos.attr('data-tag-label') + ': ' + build.tag_name));
      if (hasFosUpdate(row, build)) {
        cell.append($('<strong>').text(fos.attr('data-update')));
      }
    });
  }

  if (fos.length) {
    ['release', 'latest'].forEach(function(channel) {
      $.ajax({
        url: '../management/index.php',
        data: {sub: 'getKernels', fosChannel: channel},
        dataType: 'json',
        timeout: 15000
      }).done(function(data) {
        catalogs[channel] = data;
        // Latest can arrive first, and it needs the date of the release.
        Object.keys(catalogs).forEach(showFos);
      }).fail(function() {
        showFos(channel);
      });
    });
  }

  // Keep the installed version and channel request independent of peer
  // latency. Limit concurrent requests and never poll an offline server.
  var peers = $('#fog-peer-versions'),
    pending = peers.find('[data-peer-id]').toArray(),
    unavailable = peers.attr('data-unavailable');

  function showPeer(row, data) {
    var versions = data.versions;
    row.find('.peer-status').text(data.status || unavailable);
    if (!versions) {
      return;
    }
    row.find('.peer-version').html(versionHtml(versions.label, versions.build.commit, versions.build.date));
    row.find('.peer-time').text(data.checkedAt || unavailable);
    if (versions.files.length) {
      var files = $('<ul class="list-unstyled mb-0">');
      versions.files.forEach(function(file) {
        var metadata = [file.version, file.release].filter(Boolean).join(' · ');
        $('<li>').append($('<strong>').text(file.name), ' ', $('<span>').text(metadata || unavailable))
          .appendTo(files);
      });
      row.find('.peer-fos').empty().append(files);
    }
    published.done(function(available) {
      var comparable = available.filter(function(release) {
        return versions.key && release.key && release.key[0] === versions.key[0];
      });
      var updatesFound = comparable.filter(function(release) {
        return release.key > versions.key;
      });
      row.find('.peer-updates').html(updatesFound.length
        ? updatesFound.map(function(release) { return versionHtml(release.version, release.commit); }).join('<br>')
        : esc(comparable.length ? peers.attr('data-no-update') : unavailable));
    });
  }

  function loadPeer() {
    if (!peers.length || !document.body.contains(peers[0])) {
      return;
    }
    var row = $(pending.shift());
    if (!row.length) {
      return;
    }
    $.ajax({
      url: '../management/index.php',
      dataType: 'json',
      data: {node: 'remoteserver', sub: 'getVersionInformation', id: row.attr('data-peer-id')},
      timeout: 12000
    }).done(function(data) {
      showPeer(row, data || {});
    }).fail(function(xhr) {
      row.find('.peer-status').text((xhr.responseJSON || {}).status || unavailable);
    }).always(loadPeer);
  }

  for (var worker = 0; worker < 3 && pending.length; worker++) {
    loadPeer();
  }

  $('#fog-update-log-copy').on('click', function() {
    copyField(document.getElementById('fog-update-log'), $('#fog-update-log-copy-status'), $(this));
  });

  /**
   * Escape a value from the node before putting it in the page.
   *
   * These rows carry filenames off a disk and version banners out of a
   * kernel image, so they are data, not markup.
   */
  function esc(v) {
    return $('<div>').text(v === null || v === undefined ? '' : v).html();
  }

  function bootFileTable(data, rows) {
    var html = '',
      i,
      row;
    if (!rows.length) {
      return '<div class="alert alert-warning">' + esc(data.empty_lang)
        + '</div>';
    }
    html = '<table class="table table-striped">'
      + '<tbody>'
      + '<tr>'
      + '<th>' + esc(data.file_lang) + '</th>'
      + '<th>' + esc(data.role_lang) + '</th>'
      + '<th>' + esc(data.version_lang) + '</th>'
      + '<th>' + esc(data.release_lang) + '</th>'
      + '<th>' + esc(data.ins_lang) + '</th>'
      + '</tr>';
    for (i = 0; i < rows.length; i++) {
      row = rows[i];
      html += '<tr>'
        + '<td>' + esc(row.name) + '</td>'
        + '<td>' + esc(row.role_label || row.role) + '</td>'
        // A value that could not be read says so, in muted text. It used to
        // render as "Unknown" whatever the reason was.
        + '<td>' + (row.version
          ? esc(row.version)
          : '<span class="text-muted">' + esc(data.unreadable_lang)
            + '</span>') + '</td>'
        + '<td>' + (row.release
          ? esc(row.release)
          : '<span class="text-muted">' + esc(row.note) + '</span>') + '</td>'
        + '<td>' + esc(row.installed) + '</td>'
        + '</tr>';
    }

    return html + '</tbody></table>';
  }

  // The active files, then the backup copies in a closed section.
  function bootFileTables(data) {
    var rows = data.rows || [],
      backups = rows.filter(function(row) { return row.backup; }),
      html = bootFileTable(data, rows.filter(function(row) { return !row.backup; }));
    return backups.length
      ? html + '<details><summary>' + esc(data.backup_lang) + '</summary>'
        + bootFileTable(data, backups) + '</details>'
      : html;
  }

  // Storage Node version and boot file information.
  $('.kernvers').each(function() {
    // Declared, because a bare URL = ... replaces the browser's own URL for
    // every later page of this tab.
    var nodeurl = $(this).attr('urlcall'),
      newelement = document.createElement('a'),
      mainurl;
    newelement.href = nodeurl;
    mainurl = '..'+newelement.pathname+newelement.search;

    $.ajax({
      context: this,
      url: mainurl,
      type: 'post',
      data: {
        url: nodeurl
      },
      success: function(data, textStatus, jqXHR) {
        if (typeof(data) == null || typeof(data) == 'undefined') {
          $(this).text('No data returned');
          return;
        }
        // The master proxies this request to the node, so a node that is
        // unreachable, or answering with an error page, arrives here as a
        // body that is not JSON. Parsing it unguarded threw and left the
        // panel blank, which looks identical to a node with nothing
        // installed.
        if (typeof data === 'string') {
          try {
            data = JSON.parse(data);
          } catch (e) {
            $(this).html(
                '<div class="alert alert-warning">'
                + esc('Storage Node did not return boot file information')
                + '</div>'
            );
            return;
          }
        }
        $(this).html(
            '<div class="card">'
            + '<div class="card-header">'
            + '<h4 class="card-title">' + esc(data.node_version_lang)
            + '</h4>'
            + '</div>'
            + '<div class="card-body">'
            // A node on an older release sends node_vers alone.
            + versionHtml(data.node_label || data.node_vers, (data.node_build || {}).commit, (data.node_build || {}).date)
            + '</div>'
            + '</div>'
            + '<div class="card">'
            + '<div class="card-header">'
            + '<h4 class="card-title">' + esc(data.boot_files_lang) + '</h4>'
            + '</div>'
            + '<div class="card-body">'
            + bootFileTables(data)
            + '</div>'
            + '</div>'
        );
      },
      error: function(jqXHR, textStatus, errorThrown) {
        $(this).text(textStatus);
      }
    });
  });
})(jQuery);
