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

  // The installed FOS files, with the FOS Release and Latest builds beside them.
  // `catalogs` has the answer of each channel, and {} for a request that failed.
  var fos = $('#fog-fos-versions'),
    fosFiles = JSON.parse(fos.find('#fos-files-table').attr('data-rows') || '[]'),
    fosTable = null,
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
    return (data.status !== 'ready' ? [] : (row.role === 'kernel' ? data.data : data.companions))
      .filter(function(file) {
        return file.id.split('_').pop() === row.arch;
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
    var installed = {version: versionNumber(row.version), tag: row.tag},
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

  // The state of a channel that has no build to show: a text of the box.
  function fosState(channel) {
    if (!(channel in catalogs)) {
      return 'checking';
    }
    return ['ready', 'missing', 'empty'].indexOf(catalogs[channel].status) < 0 ? 'unavailable' : 'missing';
  }

  function fosText(key) {
    return fos.attr('data-' + key);
  }

  function muted(text) {
    return '<span class="text-body-secondary">' + esc(text) + '</span>';
  }

  // Sorts 6.6.9 before 6.12.35. An unknown version sorts after each number.
  function versionKey(version) {
    return version ? version.replace(/\d+/g, function(number) { return number.padStart(12, '0'); }) : '~';
  }

  // A cell is what it shows, the text that a search reads, and its sort key.
  function noteCell(text) {
    return {html: muted(text), text: text, key: '~'};
  }

  // `hiddenText` says to a screen reader what the dash means.
  function dashCell(hiddenText) {
    return {
      // Without position-relative the hidden text makes a narrow page wider.
      html: !hiddenText ? muted('\u2014') : '<span class="position-relative"><span aria-hidden="true">'
        + muted('\u2014') + '</span><span class="visually-hidden">' + esc(hiddenText) + '</span></span>',
      text: '',
      key: '~'
    };
  }

  function versionCell(version, tag, update) {
    var unknown = fosText('unavailable');
    return {
      html: '<div>' + (version ? esc(version) : muted(unknown)) + '</div>'
        + '<div>' + esc(fosText('tag-label')) + ': ' + (tag ? esc(tag) : muted(unknown)) + '</div>'
        + (update ? '<strong>' + esc(update) + '</strong>' : ''),
      text: [version || unknown, tag || unknown, update].filter(Boolean).join(' '),
      key: versionKey(version)
    };
  }

  function buildCell(channel) {
    return function(row) {
      var build = fosBuild(row, channel);
      if (row.backup) {
        return dashCell();
      }
      if (!row.arch) {
        return noteCell(fosText('other'));
      }
      return build
        ? versionCell(versionNumber(build.version), build.tag_name, hasFosUpdate(row, build) ? fosText('update') : '')
        : noteCell(fosText(fosState(channel)));
    };
  }

  function backupsCell(row) {
    var blocks = row.backups.map(function(backup) {
      return [backup.name, (backup.version || fosText('unavailable')) + ', ' + (backup.tag || fosText('unavailable'))];
    });
    return !blocks.length ? dashCell(fosText('no-backup')) : {
      html: '<ul class="list-unstyled mb-0">' + blocks.map(function(block) {
        return '<li class="mb-1">' + block.map(esc).join('<br>') + '</li>';
      }).join('') + '</ul>',
      text: blocks.map(function(block) { return block.join(' '); }).join(' '),
      key: blocks[0][0]
    };
  }

  function fosColumn(name, cell) {
    return {
      data: name,
      // By its own type, a column of names with a tag in them loses the tag.
      type: 'string',
      // The Filter button compares with the plain text. The search of the table
      // decodes its text as HTML, so that text is escaped.
      searchBuilder: {orthogonal: {display: 'filter', search: 'plain'}},
      render: function(value, type, row) {
        var shown = cell(row);
        if (type === 'display') {
          return shown.html;
        }
        if (type === 'plain') {
          return shown.text;
        }
        return type === 'filter' ? esc(shown.text) : shown.key;
      }
    };
  }

  function drawFos() {
    // The saved layout is read before the first draw, and an answer can come
    // before it. It can also come after the user left the page.
    if (fosTable && document.body.contains(fos[0])) {
      fosTable.rows().invalidate().draw(false);
    }
  }

  // One short line for a screen reader. The table itself is not read out.
  function sayFos() {
    $('#fog-fos-status').text(['release', 'latest'].map(function(channel) {
      var catalog = catalogs[channel] || {};
      return fosText(channel) + ': ' + (catalog.status === 'ready' ? catalog.tag : fosText(fosState(channel)));
    }).join('. '));
  }

  if (fos.length) {
    $('#fos-files-table').registerTable(null, {
      data: fosFiles,
      columns: [
        fosColumn('name', function(row) {
          return {
            html: '<span>' + esc(row.name) + '</span>'
              + (row.backup ? ' <span class="badge text-bg-secondary">' + esc(fosText('backup')) + '</span>' : ''),
            text: row.name + (row.backup ? ' ' + fosText('backup') : ''),
            key: row.name
          };
        }),
        fosColumn('role', function(row) {
          return {html: esc(fosText(row.role)), text: fosText(row.role), key: fosText(row.role)};
        }),
        fosColumn('version', function(row) { return versionCell(row.version, row.tag); }),
        fosColumn('release', buildCell('release')),
        fosColumn('latest', buildCell('latest')),
        fosColumn('backups', backupsCell)
      ],
      rowId: 'name',
      order: [],
      serverSide: false,
      select: false,
      responsive: false,
      // A cell has more than one line. Infinite scroll cuts each cell to one.
      scroller: false,
      language: {emptyTable: esc(fosText('empty'))},
      initComplete: function() {
        fosTable = this.api();
        drawFos();
      }
    });
  }

  if (fosFiles.length) {
    sayFos();
    ['release', 'latest'].forEach(function(channel) {
      $.ajax({
        url: '../management/index.php',
        data: {sub: 'getKernels', fosChannel: channel},
        dataType: 'json',
        timeout: 15000
      }).done(function(data) {
        catalogs[channel] = data || {};
      }).fail(function() {
        catalogs[channel] = {};
      }).always(function() {
        // Latest can arrive first, and it needs the date of the release. The
        // draw makes each cell again, so it also gets that.
        sayFos();
        drawFos();
      });
    });
  }

  // Keep the installed version and channel request independent of peer
  // latency. Limit concurrent requests and never poll an offline server.
  var peers = $('#fog-peer-versions'),
    peerList = peerTable(),
    pending = peerList ? peerList.rows().nodes().toArray() : peers.find('[data-peer-id]').toArray(),
    unavailable = peers.attr('data-unavailable');

  // The DataTable of the paired servers, or null while its saved layout still
  // loads. Until then all rows are in the page, and the table reads them later.
  function peerTable() {
    var node = $('#fogPeerVersionsTable');
    return $.fn.dataTable.isDataTable(node) && node.DataTable().ready() ? node.DataTable() : null;
  }

  // Changes cells of a row: `write` gets a function that finds a cell by name.
  // A search or a hidden column takes a cell out of the page, so the cells come
  // from the table. It then reads the row again, for the sort and the search.
  function writePeer(row, write) {
    var table = peerTable(),
      cells;
    if (!document.body.contains(peers[0])) {
      return;
    }
    cells = table ? $(table.cells(row, '').nodes().toArray()) : row.children();
    write(function(name) { return cells.filter('.peer-' + name); });
    if (table) {
      table.row(row).invalidate('dom').draw(false);
    }
  }

  function showPeer(row, data) {
    var versions = data.versions;
    writePeer(row, function(cell) {
      cell('status').text(data.status || unavailable);
      if (!versions) {
        return;
      }
      cell('version').html(versionHtml(versions.label, versions.build.commit, versions.build.date));
      cell('time').text(data.checkedAt || unavailable);
      if (versions.files.length) {
        var files = $('<ul class="list-unstyled mb-0">');
        versions.files.forEach(function(file) {
          var metadata = [file.version, file.release].filter(Boolean).join(' · ');
          $('<li>').append($('<strong>').text(file.name), ' ', $('<span>').text(metadata || unavailable))
            .appendTo(files);
        });
        cell('fos').empty().append(files);
      }
    });
    if (!versions) {
      return;
    }
    published.done(function(available) {
      var comparable = available.filter(function(release) {
        // The rule of UpdateInformation::compareChannel(): a release candidate
        // is also compared with the releases (r), and never the other way.
        return versions.key && release.key && (release.key[0] === versions.key[0]
          || (versions.key[0] === 'c' && release.key[0] === 'r'));
      });
      var updatesFound = comparable.filter(function(release) {
        return release.key.slice(1) > versions.key.slice(1);
      });
      writePeer(row, function(cell) {
        cell('updates').html(updatesFound.length
          ? updatesFound.map(function(release) { return versionHtml(release.version, release.commit); }).join('<br>')
          : esc(comparable.length ? peers.attr('data-no-update') : unavailable));
      });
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
      writePeer(row, function(cell) {
        cell('status').text((xhr.responseJSON || {}).status || unavailable);
      });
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

  function bootFileTable(data, rows, id) {
    // An older node sends no mtime. Then the date sorts by its text.
    var dated = rows.some(function(row) { return Number.isInteger(row.mtime); }),
      html = '',
      i,
      row;
    if (!rows.length) {
      return '<div class="alert alert-warning">' + esc(data.empty_lang)
        + '</div>';
    }
    html = '<table id="' + id + '" class="display table table-bordered table-striped" data-fog-list>'
      + '<thead>'
      + '<tr>'
      + '<th>' + esc(data.file_lang) + '</th>'
      + '<th>' + esc(data.role_lang) + '</th>'
      + '<th>' + esc(data.version_lang) + '</th>'
      + '<th>' + esc(data.release_lang) + '</th>'
      + '<th>' + esc(data.ins_lang) + '</th>'
      + '</tr></thead><tbody>';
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
        + '<td' + (dated ? ' data-order="' + (Number.isInteger(row.mtime) ? row.mtime : -1) + '"' : '')
          + '>' + esc(row.installed) + '</td>'
        + '</tr>';
    }

    return html + '</tbody></table>';
  }

  // The active files, then the backup copies in a closed section.
  function bootFileTables(data, n) {
    var rows = data.rows || [],
      backups = rows.filter(function(row) { return row.backup; }),
      html = bootFileTable(data, rows.filter(function(row) { return !row.backup; }), 'nodeBootFiles' + n);
    return backups.length
      ? html + '<details><summary>' + esc(data.backup_lang) + '</summary>'
        + bootFileTable(data, backups, 'nodeBootBackups' + n) + '</details>'
      : html;
  }

  // Storage Node version and boot file information.
  $('.kernvers').each(function(i) {
    // Declared, because a bare URL = ... replaces the browser's own URL for
    // every later page of this tab.
    var nodeurl = $(this).attr('urlcall'),
      newelement = document.createElement('a'),
      // The panel around it has the ID of the node, for the IDs of its tables.
      panel = $(this).closest('[id^="nodekernvers-"]'),
      box = /^nodekernvers-(\d+)$/.exec(panel.attr('id')),
      n = box ? box[1] : i + 1,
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
            + bootFileTables(data, n)
            + '</div>'
            + '</div>'
        );
        // The user can leave the page before the answer.
        if (document.body.contains(this)) {
          fogStartLists(this);
          // A table in a closed section or panel has no width to measure.
          $(this).find('details').on('toggle', fogAdjustAllTables);
          panel.on('shown.bs.collapse', fogAdjustAllTables);
        }
      },
      error: function(jqXHR, textStatus, errorThrown) {
        $(this).text(textStatus);
      }
    });
  });
})(jQuery);
