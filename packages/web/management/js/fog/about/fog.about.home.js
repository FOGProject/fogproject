(function($) {
  var updates = $('#fog-update-information');
  if (updates.length) {
    $.getJSON('../status/updateinfo.php').done(function(data) {
      if (!data || !Array.isArray(data.rows)) {
        updates.find('.fog-update-unavailable').removeClass('d-none');
        return;
      }
      var body = updates.find('tbody');
      data.rows.forEach(function(row) {
        $('<tr>')
          .append($('<th scope="row">').text(row.channel))
          .append($('<td>').text(row.version))
          .append($('<td>').text(row.status))
          .appendTo(body);
      });
      updates.find('table').removeClass('d-none');
    }).fail(function() {
      updates.find('.fog-update-unavailable').removeClass('d-none');
    }).always(function() {
      updates.find('.fog-update-loading').addClass('d-none');
    });
  }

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
            + esc(data.node_vers)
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
