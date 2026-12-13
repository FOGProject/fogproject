/**
 * One multicast session's page (#2253): stat tiles, the session card, the
 * stream's overall progress and a table of the hosts in the session.
 *
 * Loaded by Page.php for ?node=task&sub=multicastSession, which looks for
 * js/fog/task/fog.task.<sub>.js with the sub's own case. The server draws the
 * first paint (TaskManagement::multicastSession()); this file refreshes every
 * part of it from getMulticastSessionClients every 5s.
 */
(function($) {
  // The page's root element. Absent means this script was loaded on some
  // other page, or the page was swapped out by an AJAX navigation.
  var root = document.getElementById('multicast-session-root');
  if (!root) {
    return;
  }

  var sessionId = parseInt(root.getAttribute('data-session-id'), 10) || 0,
    // The server draws the five switch and port headers, and sends their
    // fields, only for a user who may see them (#2477, phase 3).
    topology = root.getAttribute('data-topology') === '1',
    POLL_MS = 5000,
    $table = $('#multicast-session-clients-table'),
    table = null,
    timer = null,
    cancelBtn = $('#multicast-session-cancel'),
    startBtn = $('#multicast-session-startnow'),
    retryBtn = $('#multicast-session-retry'),
    // Shutdown after deploy (#2286). The switch exists only for a user who
    // may task; without it this is an empty set and every use is a no-op.
    shutdownSwitch = $('#multicast-session-shutdown-switch'),
    shutdownBusy = false,
    // The hosts Retry incomplete hosts offers, from the latest payload
    // (#2259). Kept so the modal opens with rows as current as the table.
    candidates = [],
    // Every user-visible format string comes from PHP (data-i18n on the
    // root), so it is translated there and a refresh writes the same words
    // as the first paint. This file formats nothing itself.
    i18n = $(root).data('i18n') || {};

  // Fills a translated format. Each %d, %s or numbered %n$d/%n$s is
  // replaced by the next argument; a numbered one takes that argument.
  function fmt(key, args) {
    var next = 0;
    return String(i18n[key] || '').replace(
      /%(?:(\d+)\$)?[ds]/g,
      function(m, n) {
        return String(args[n ? parseInt(n, 10) - 1 : next++]);
      }
    );
  }

  // The striped progress bar. A copy of taskProgressBar() in
  // fog.task.list.js, kept here so this file depends on no other page's
  // script. The percent text wins; the numeric pct is the fallback when it
  // is empty. This copy has no fog-task-progress class: its cell holds the
  // bar alone, so the bar keeps the full cell width.
  function taskProgressBar(percentText, pct) {
    var value = percentText ? parseInt(percentText) : parseInt(pct);
    return '<div class="progress progress-md active">'
      + '<div class="progress-bar progress-bar-success progress-bar-striped" role="progressbar" aria-valuenow="'
      + value
      + '" aria-valuemin="0" aria-valuemax="100" style="width:'
      + value
      + '%">'
      + value
      + '%'
      + '</div>'
      + '</div>';
  }

  // The host grid. Client side: a session has one row per host and the
  // server sends them all. Every server string goes through
  // $.escapeHtml, because DataTables writes a cell as HTML.
  function buildTable() {
    var columns = [
        {data: 'hostname'},
        {data: 'state'},
        {data: 'percent'},
        {data: 'bpm'},
        {data: 'dataCopied'},
        {data: 'previousBpm'}
      ],
      columnDefs = [
        {
          render: function(data, type, row) {
            if (type !== 'display' || !row.hostid) {
              return type === 'display' ? $.escapeHtml(data) : data;
            }
            return '<a href="../management/index.php?node=host&sub=edit&id='
              + parseInt(row.hostid, 10) + '">' + $.escapeHtml(data)
              + '</a>';
          },
          targets: 0
        },
        {
          render: function(data, type, row) {
            if (type !== 'display') {
              return data;
            }
            // A Failed host with a FOS report links to it (#2780).
            return $.escapeHtml(data) + ' <i class="fas fa-'
              + $.escapeHtml(row.stateicon) + '"></i>'
              + (row.report ?
                ' <button type="button" class="btn btn-sm btn-outline-danger '
                + 'multicast-session-report" data-hostid="'
                + (parseInt(row.hostid, 10) || 0) + '" data-taskid="'
                + (parseInt(row.taskid, 10) || 0) + '">'
                + $.escapeHtml(i18n.reportButton) + '</button>' :
                '');
          },
          targets: 1
        },
        {
          render: function(data, type, row) {
            // No transfer data (queued, not yet started) has no bar.
            if (type !== 'display') {
              return parseInt(data ? data : row.pct, 10) || 0;
            }
            return row.dataTotal ? taskProgressBar(data, row.pct) : '';
          },
          targets: 2
        },
        {
          render: function(data, type, row) {
            // Sort on bytes: the text carries its own unit (#2286).
            if (type !== 'display') {
              return row.bpmBytes || 0;
            }
            return row.dataTotal ?
              $.escapeHtml(fmt('perMin', [data])) :
              '';
          },
          targets: 3
        },
        {
          render: function(data, type, row) {
            if (type !== 'display') {
              return data;
            }
            return row.dataTotal ?
              $.escapeHtml(fmt('dataOf', [data, row.dataTotal])) :
              '';
          },
          targets: 4
        },
        {
          render: function(data, type, row) {
            // Sort on bytes, as the Speed column does. Empty with no
            // earlier run (#2391).
            if (type !== 'display') {
              return row.previousBpmBytes || 0;
            }
            if (!data) {
              return '';
            }
            return $.escapeHtml(
              fmt(row.previousMulticast ? 'perMinMulticast' : 'perMin', [data])
            );
          },
          targets: 5
        }
      ];
    if (topology) {
      // The switch sends this text, so every cell is escaped.
      $.each(['switch', 'port', 'linkSpeed', 'vlan', 'discovered'], function(i, key) {
        columns.push({data: key});
        // The column just pushed is the last one.
        var target = columns.length - 1;
        columnDefs.push({
          render: function(data, type, row) {
            // Link speed sorts on the number: "100 Mbps" before "1000 Mbps".
            if (key === 'linkSpeed' && type !== 'display') {
              return row.linkSpeedMbps || 0;
            }
            return type === 'display' ? $.escapeHtml(data) : data;
          },
          targets: target
        });
      });
    }
    return $table.registerTable(null, {
      order: [
        [0, 'asc']
      ],
      select: false,
      scroller: false,
      data: [],
      columns: columns,
      columnDefs: columnDefs
    });
  }

  // The tiles come from renderStatTiles(), which cannot name a tile, so the
  // PHP wraps them in #multicast-session-tiles and each tile is found by
  // order. The order must match multicastSession(): Expected, Waiting,
  // Active, Complete, Failed.
  function updateTiles(data) {
    var counts = data.counts || {},
      values = [
        parseInt((data.session || {}).expected, 10) || 0,
        (counts.queued || 0) + (counts.checkedin || 0),
        counts.running || 0,
        counts.complete || 0,
        counts.failed || 0
      ],
      $tiles = $('#multicast-session-tiles .card');
    $.each(values, function(i, value) {
      var $tile = $tiles.eq(i);
      $tile.find('h3').text(value);
      // Failed is the only tile that is bad news; it goes red above zero,
      // as renderStatTiles() draws it on first paint.
      if (i === 4) {
        $tile.toggleClass('card-danger', value > 0)
          .toggleClass('card-primary', value <= 0);
      }
    });
  }

  function updateSession(session) {
    var maxwait = parseInt(session.maxwait, 10) || 0;
    $('#multicast-session-name').text(session.name || '');
    $('#multicast-session-state')
      .text(session.state || '')
      .attr('class', 'badge ' + (session.stateclass || 'bg-secondary'));
    $('#multicast-session-image')
      .text(session.imagename || '')
      .attr(
        'href',
        '../management/index.php?node=image&sub=edit&id='
          + (parseInt(session.imageid, 10) || 0)
      );
    $('#multicast-session-start').text(session.starttime || '');
    // Stored in seconds; shown in minutes, as the create form asks for them.
    $('#multicast-session-maxwait')
      .text(maxwait > 0 ? fmt('min', [Math.round(maxwait / 60)]) : '-');
    $('#multicast-session-port').text(parseInt(session.port, 10) || 0);
    $('#multicast-session-interface').text(session.interface || '');
    // A refresh must not fight a user mid-click: while the switch's post is
    // in flight, the user's choice stands. After it, the refresh shows the
    // server value, so another admin's change shows too (#2286).
    if (!shutdownBusy) {
      shutdownSwitch.prop('checked', !!session.shutdown);
      $('#multicast-session-shutdown').text(
        session.shutdown ? i18n.yes : i18n.no
      );
    }
    // Canceling a finished session means nothing, so the button follows
    // the session's state.
    cancelBtn.prop('disabled', !session.active);
    // Start Now means something only while the sender still waits for hosts.
    startBtn.prop('disabled', !session.waiting);
  }

  function updateProgress(progress) {
    var value = parseInt(progress.percent, 10) || 0,
      hasSpeed = progress.bpm !== null && progress.bpm !== undefined;
    $('#multicast-session-bar')
      .css('width', value + '%')
      .attr('aria-valuenow', value)
      .text(value + '%');
    $('#multicast-session-complete').text(
      fmt('complete', [
        parseInt(progress.complete, 10) || 0,
        parseInt(progress.of, 10) || 0
      ])
    );
    // Speed shows only while a client is running.
    $('#multicast-session-speed-wrap').toggleClass('d-none', !hasSpeed);
    $('#multicast-session-speed')
      .text(hasSpeed ? fmt('perMin', [progress.bpm]) : '');
  }

  // Retry incomplete hosts means something only while a host can be
  // retried, which the server counts (#2259). A retry in flight keeps the
  // button disabled until its answer arrives.
  var retrying = false;
  function updateRetry(data) {
    candidates = data.candidates || [];
    retryBtn.prop(
      'disabled',
      retrying || !(parseInt(data.retryable, 10) > 0)
    );
  }

  function draw(data) {
    updateRetry(data);
    updateTiles(data);
    updateSession(data.session || {});
    updateProgress(data.progress || {});
    // clear().rows.add().draw(false) keeps the sort, the search and the page
    // across a refresh. Re-initializing the table would lose them.
    // registerTable() loads the saved table state from the server, so
    // DataTables builds the table after registerTable() returns. A draw
    // before that throws (there is no tbody yet), so the rows go in through
    // ready(), which waits for the build.
    table.ready(function() {
      // The note for a pre-boundary discovery date (#2557). registerTable()'s
      // rowCallback marks a flagged cell from the note on the settings. A
      // server-side grid gets it from its xhr; this table has no ajax, so
      // the poll puts it there before the draw.
      table.settings()[0].fogUnadjustedNote = data._unadjustednote || '';
      table.clear().rows.add(data.clients || []).draw(false);
    });
  }

  function load() {
    // A page that was navigated away from leaves this interval behind only
    // when the page-switch teardown missed it; stop either way.
    if (!document.body.contains(root)) {
      clearInterval(timer);
      return;
    }
    $.ajax({
      type: 'get',
      url: '../management/index.php?node=' + Common.node
        + '&sub=getMulticastSessionClients',
      // NOT "id": on node=task the page constructor reads id as a Task id
      // and answers 404 "No task exists with ID n" before this sub runs.
      data: {sessionid: sessionId},
      dataType: 'json',
      success: function(data) {
        if (!data || !document.body.contains(root)) {
          return;
        }
        draw(data);
      }
    });
  }

  // Cancel session posts what the Active Multicast Tasks cancel posts: the
  // session id in tasks[] and cancelconfirm, to sub=activemulticast. The
  // method and the action are on the button, as on the grid's own.
  // The button only opens the page's confirm modal; the modal's own Cancel
  // session button does the post. The text is translated on the server.
  var cancelModal = $('#multicast-session-cancel-modal'),
    // One post per confirm (#2723): a second click before the modal has
    // closed sends nothing. Its own flag, not the opener's disabled state,
    // which load() rewrites every poll while the modal is open.
    canceling = false;
  cancelBtn.on('click', function() {
    cancelModal.modal('show');
  });
  cancelModal.on('click', '#multicast-session-cancel-go', function(e) {
    e.preventDefault();
    if (canceling) {
      return;
    }
    canceling = true;
    $.hideModal(cancelModal);
    cancelBtn.prop('disabled', true);
    $.apiCall(
      cancelBtn.attr('method'),
      cancelBtn.attr('action'),
      {cancelconfirm: '1', tasks: [sessionId]},
      function(err) {
        canceling = false;
        if (err) {
          cancelBtn.prop('disabled', false);
          return;
        }
        load();
      }
    );
  });

  // Start Now (#2258) posts the session id to sub=startnow. The server
  // cancels the hosts that have not joined, and the daemon then tells
  // udp-sender to go. As with cancel, the button only opens the confirm
  // modal and the modal's own button does the post; method and action are on
  // the button. The session id is "sessionid", not "id", as in load().
  var startModal = $('#multicast-session-startnow-modal'),
    // As canceling: one post per confirm (#2723).
    starting = false;
  startBtn.on('click', function() {
    startModal.modal('show');
  });
  startModal.on('click', '#multicast-session-startnow-go', function(e) {
    e.preventDefault();
    if (starting) {
      return;
    }
    starting = true;
    $.hideModal(startModal);
    startBtn.prop('disabled', true);
    $.apiCall(
      startBtn.attr('method'),
      startBtn.attr('action'),
      {sessionid: sessionId},
      function(err) {
        starting = false;
        if (err) {
          startBtn.prop('disabled', false);
          return;
        }
        load();
      }
    );
  });

  // Shutdown after deploy (#2286) posts the session id and the new value to
  // sub=sessionshutdown. The server changes the session and every task that
  // has not finished. On an error the switch goes back to the server value.
  shutdownSwitch.on('change', function() {
    var on = shutdownSwitch.prop('checked');
    shutdownBusy = true;
    $.apiCall(
      shutdownSwitch.attr('method'),
      shutdownSwitch.attr('action'),
      {sessionid: sessionId, shutdown: on ? 1 : 0},
      function(err) {
        shutdownBusy = false;
        if (err) {
          shutdownSwitch.prop('checked', !on);
        }
        $('#multicast-session-shutdown').text(
          shutdownSwitch.prop('checked') ? i18n.yes : i18n.no
        );
      }
    );
  });

  // The FOS report of a Failed host (#2780). The text is in the row the grid
  // already has, so opening the modal costs no request. Written with .text(),
  // because it is sent by whatever called the FOS endpoint.
  var reportModal = $('#multicast-session-report-modal'),
    reportCopy = $('#multicast-session-report-copy');
  $table.on('click', '.multicast-session-report', function(e) {
    e.preventDefault();
    var row = table && table.row($(this).closest('tr')).data();
    if (!row) {
      return;
    }
    $('#multicast-session-report-time').text(
      (row.hostname || '') + (row.reporttime ?
        ' - ' + fmt('reportTime', [row.reporttime]) : '')
    );
    $('#multicast-session-report-text').text(row.report || '');
    reportCopy.text(i18n.copy);
    reportModal.modal('show');
  });
  reportCopy.on('click', function() {
    // Failure time first, so a pasted report carries it.
    var text = $('#multicast-session-report-time').text() + '\n\n'
      + $('#multicast-session-report-text').text(),
      done = function() {
        reportCopy.text(i18n.copied);
      },
      fallback = function() {
        var ta = $('<textarea readonly></textarea>').val(text)
          .css({position: 'fixed', top: 0, left: 0, opacity: 0})
          .appendTo(reportModal);
        ta[0].select();
        try {
          document.execCommand('copy');
          done();
        } catch (err) {}
        ta.remove();
      };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(done, fallback);
    } else {
      fallback();
    }
  });

  // Retry incomplete hosts (#2259). The button opens a list of the hosts
  // whose task failed or was canceled, every one checked. The modal's own
  // button posts the checked ones to sub=retryhosts; method and action are on
  // the button, and the ids go as hostids[]. A new session id in the answer
  // gets a link, because the retry makes a session of its own. Every server
  // string goes through $.escapeHtml: a host name is user input.
  var retryModal = $('#multicast-session-retry-modal'),
    retryList = $('#multicast-session-retry-list'),
    retryGo = $('#multicast-session-retry-go');
  retryBtn.on('click', function() {
    var rows = '';
    $.each(candidates, function(i, host) {
      rows += '<tr><td><input type="checkbox" class="form-check-input" '
        + 'checked value="' + (parseInt(host.hostID, 10) || 0) + '"></td>'
        + '<td>' + $.escapeHtml(host.hostName) + '</td>'
        + '<td>' + $.escapeHtml(host.stateName) + '</td></tr>';
    });
    if (!rows) {
      rows = '<tr><td colspan="3">' + $.escapeHtml(i18n.retryNone)
        + '</td></tr>';
    }
    retryList.html(rows);
    retryGo.prop('disabled', !candidates.length);
    retryModal.modal('show');
  });
  retryModal.on('click', '#multicast-session-retry-go', function(e) {
    e.preventDefault();
    // As cancel: one post per confirm (#2723).
    if (retrying) {
      return;
    }
    var hostIds = [];
    retryList.find('input:checked').each(function() {
      hostIds.push(parseInt($(this).val(), 10));
    });
    // Nothing checked: nothing to send. The modal stays open to fix it.
    if (!hostIds.length) {
      return;
    }
    $.hideModal(retryModal);
    retrying = true;
    retryBtn.prop('disabled', true);
    $.apiCall(
      retryBtn.attr('method'),
      retryBtn.attr('action'),
      {sessionid: sessionId, hostids: hostIds},
      function(err, data) {
        retrying = false;
        if (err) {
          // The next refresh sets the button from the server's count.
          load();
          return;
        }
        // A new multicast session has its own page. Offered as a link under
        // the title, not followed, so the admin stays where the old
        // session's hosts are.
        if (data && parseInt(data.sessionid, 10) > 0) {
          $('#multicast-session-retry-link').remove();
          $('<p id="multicast-session-retry-link"></p>').append(
            $('<a></a>')
              .attr(
                'href',
                '../management/index.php?node=task&sub=multicastSession'
                  + '&sessionid=' + parseInt(data.sessionid, 10)
              )
              .text(i18n.retryOpen)
          ).insertAfter($(root).children('p').first());
        }
        load();
      }
    );
  });

  table = buildTable();
  load();
  // setInterval, which the page-switch teardown clears. load() still checks
  // for the root element first, per ADR 0012.
  timer = setInterval(load, POLL_MS);
})(jQuery);
