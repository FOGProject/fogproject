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
      var body = updates.find('tbody');
      data.rows.forEach(function(row) {
        $('<tr>')
          .append($('<th scope="row">').text(row.channel))
          .append($('<td>').html(versionHtml(row.version, row.commit)))
          .append($('<td>').text(row.status))
          .appendTo(body);
      });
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

  $('#fog-update-log-copy').on('click', async function() {
    var field = document.getElementById('fog-update-log'),
      status = $('#fog-update-log-copy-status'),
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

  /**
   * Escape a value from the node before putting it in the page.
   *
   * These rows carry filenames off a disk and version banners out of a
   * kernel image, so they are data, not markup.
   */
  function esc(v) {
    return $('<div>').text(v === null || v === undefined ? '' : v).html();
  }

  function bootFileTable(data) {
    var rows = data.rows || [],
      html = '',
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

  // Storage Node version and boot file information.
  $('.kernvers').each(function() {
    URL = $(this).attr('urlcall');
    newelement = document.createElement('a');
    newelement.href = URL;
    mainurl = '..'+newelement.pathname+newelement.search;

    $.ajax({
      context: this,
      url: mainurl,
      type: 'post',
      data: {
        url: URL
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
            + bootFileTable(data)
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
