(function($) {
  // The tabbed task page marker; absent means we were loaded on some other
  // page (or the page was already swapped out), so do nothing.
  var initialTabEl = document.getElementById('task-initial-tab');
  if (!initialTabEl) {
    return;
  }

  // ---------------------------------------------------------------
  // PANE REGISTRY
  //
  // One entry per tab pane. Tables initialize lazily on first activation
  // (only the landing tab pays the init/first-load cost) and only the
  // visible pane's table is reloaded by the shared 5s tick. poll:false
  // (Recent) still refreshes on every tab activation, just not on the tick.
  var panes = {
    active: {
      id: 'active',
      poll: true,
      table: null,
      build: buildActive
    },
    multicast: {
      id: 'multicast',
      poll: true,
      table: null,
      build: buildMulticast
    },
    snapins: {
      id: 'snapins',
      poll: true,
      table: null,
      build: buildSnapins
    },
    scheduled: {
      id: 'scheduled',
      poll: true,
      table: null,
      build: buildScheduled
    },
    deletions: {
      id: 'deletions',
      poll: true,
      table: null,
      build: buildDeletions
    },
    recent: {
      id: 'recent',
      poll: false,
      table: null,
      build: buildRecent
    },
    logs: {
      id: 'logs',
      poll: false,
      table: null,
      build: buildLogs
    }
  };

  // Pause is in the toolbar of each list, after Refresh. It stops the automatic
  // refresh of every list and of the counts. Refresh still works then.
  var paused = false;
  function pauseText() {
    return '<i class="fas fa-' + (paused ? 'play' : 'pause') + '"></i> '
      + $.escapeHtml($(initialTabEl).data(paused ? 'continue' : 'pause'));
  }
  function pauseButton() {
    return {
      name: 'taskPause',
      text: pauseText,
      titleAttr: $(initialTabEl).data('pause-hint'),
      action: function() {
        paused = !paused;
        $.each(panes, function(id, pane) {
          if (pane.table) {
            pane.table.button('taskPause:name').text(pauseText());
          }
        });
        if (!paused) {
          updateBadges();
          activatePane(visiblePaneId());
        }
      }
    };
  }

  function paneOnSelect(pane) {
    return function(selected) {
      $('#' + pane.id + ' .cancel-selected, #' + pane.id + ' .shutdown-selected')
        .prop('disabled', selected.count() == 0);
      syncPaneAction(pane, selected);
    };
  }

  // The buttons below a pane's rows that act on the selection but are not
  // Cancel or Shutdown. Force start selected is live when a selected task can
  // be forced; Request PIN takes exactly one session.
  function syncPaneAction(pane, selected) {
    if (pane.id === 'active') {
      $('#active .force-start-selected')
        .prop('disabled', forceableRows(selected).length === 0);
    } else if (pane.id === 'multicast') {
      $('#multicast .request-pin')
        .prop('disabled', selected.count() !== 1);
    }
  }

  // Names the group of the machines that are not registered, when a person
  // groups a list by Host. They have no host name, so their heading is
  // "(empty)". Only the lists with a hostLabel call this.
  //
  // Bound to the pane and not to the table: the draw event bubbles, so
  // RowGroup, which binds to the table later than this, has its headings by now.
  function nameUnregisteredGroup(pane) {
    $('#' + pane.id).on('draw.dt', function(e, settings) {
      if (!settings._fogGroup || settings._fogGroup.key !== 'hostname') {
        return;
      }
      var table = new $.fn.dataTable.Api(settings);
      $(table.table().body()).children('tr.dtrg-start').each(function() {
        var rows = table.rows($(this).nextUntil('tr.dtrg-group')).data().toArray();
        if (rows.length && rows.every(function(row) {
          return !row.hostid && row.hostLabel;
        })) {
          $(this).children().text(initialTabEl.getAttribute('data-unregistered-heading'));
        }
      });
    });
  }

  // ---------------------------------------------------------------
  // TABLE BUILDERS (ported unchanged from the former per-sub task files)

  // The striped progress bar for the Active Tasks column. The percent text
  // wins; the numeric pct is the fallback when it is empty. The multicast
  // session page (fog.task.multicastSession.js) keeps its own copy.
  // fog-task-progress puts the bar inline, ahead of its percentage.
  // The grid clips each row to one line (.fog-table-clip).
  // A bar on a second line lost its percentage (forum 18357).
  // The percentage is after the bar, not in it: the filled part of a small
  // value is too narrow for it, and it has the blue of a selected row.
  function taskProgressBar(percentText, pct) {
    var value = percentText ? parseInt(percentText) : parseInt(pct);
    return '<div class="progress progress-md active fog-task-progress">'
      + '<div class="progress-bar progress-bar-success progress-bar-striped" role="progressbar" aria-valuenow="'
      + value
      + '" aria-valuemin="0" aria-valuemax="100" style="width:'
      + value
      + '%"></div>'
      + '</div>'
      + '<span class="fog-task-percent">' + value + '%</span>';
  }

  // The Force start selected button exists only for a user who may task
  // (TaskManagement::_paneButtons() and _tabbed() test the same permission).
  // The marker carries what the button needs from the server: which task
  // types and states can be forced, and the translated text.
  var forceCfg = $('#force-start-config');

  // The selected tasks that can be forced to start: a deploy or a capture,
  // waiting to start, not forced already. The server checks each again.
  function forceableRows(selected) {
    if (!forceCfg.length) {
      return [];
    }
    var types = String(forceCfg.data('types')).split(','),
      states = String(forceCfg.data('states')).split(','),
      rows = [];
    selected.data().each(function(row) {
      if (parseInt(row.isForced, 10) > 0
        || types.indexOf(String(row.typeID)) < 0
        || states.indexOf(String(row.stateID)) < 0
      ) {
        return;
      }
      rows.push(row);
    });
    return rows;
  }

  // The second line of the Status cell: the computer got its boot files and
  // FOS did not report back (#4487). The server decides it and translates it.
  function noReportLine(row) {
    if (!row.noReport) {
      return '';
    }
    return '<div class="small text-body-secondary text-wrap">'
      + $.escapeHtml(row.noReport)
      + ' <a class="no-report-link" target="_blank" rel="noopener noreferrer"'
      + ' href="https://docs.fogproject.org/en/latest/kb/troubleshooting/black-screen-after-init-xz">'
      + $.escapeHtml(initialTabEl.getAttribute('data-no-report-link'))
      + '</a></div>';
  }

  // ---------------------------------------------------------------
  // THE SCREEN OF FOS (#4012)
  //
  // An icon in the Status cell of Active Tasks and the State cell of Recent.
  // The mouse on it shows a small copy of the screen of the computer; a click
  // opens it large. The server sends text and colors, and each piece goes in
  // as a text node, never as HTML. The screen of an ended task is asked for
  // once.
  var screenModal = $('#fos-screen-modal'),
    screenTip = null,
    screenShown = null,
    screenTimer = null,
    // The order of the colors is the one of a VGA console.
    screenColors = [
      '#000000', '#0000aa', '#00aa00', '#00aaaa', '#aa0000', '#aa00aa', '#aa5500', '#aaaaaa',
      '#555555', '#5555ff', '#55ff55', '#55ffff', '#ff5555', '#ff55ff', '#ffff55', '#ffffff'
    ];

  function screenLink(row) {
    if (!row.hasScreen) {
      return '';
    }
    return ' <a href="#" class="fos-screen-link" data-task="' + parseInt(row.id, 10)
      + '" data-host="' + $.escapeHtml(row.hostname || row.hostLabel || '')
      + '" aria-label="' + $.escapeHtml(initialTabEl.getAttribute('data-screen-label'))
      + '"><i class="fas fa-desktop"></i></a>';
  }

  function drawScreen(box, data) {
    var pre = document.createElement('pre');
    pre.className = 'fos-screen';
    data.lines.forEach(function(line, i) {
      var row = document.createElement('div');
      // Each line is above the next one, whose color would cut off a "g".
      row.style.zIndex = data.rows - i;
      line.forEach(function(run) {
        var span = document.createElement('span');
        span.style.color = screenColors[run[1] & 15];
        if (run[1] >> 4) {
          span.style.backgroundColor = screenColors[(run[1] >> 4) & 7];
        }
        span.textContent = run[0];
        row.appendChild(span);
      });
      // A line break is not drawn, and it keeps the lines apart in a copy.
      row.appendChild(document.createTextNode('\n'));
      pre.appendChild(row);
    });
    box.replaceChildren(pre);
    // One character is 0.6 of the font size wide, and a line is 1.2 of it high.
    // So the whole screen fits in the box and in the window.
    pre.style.fontSize = Math.min(
      box.clientWidth / (data.cols * 0.605),
      (window.innerHeight - 260) / (data.rows * 1.2)
    ) + 'px';
  }

  // Asks for the screen that is open now, and again after 3 seconds.
  function pollScreen() {
    clearTimeout(screenTimer);
    var shown = screenShown;
    if (!shown || !document.body.contains(shown.box)) {
      return;
    }
    $.ajax({
      type: 'get',
      url: '../management/index.php?node=' + Common.node + '&sub=fosscreen&taskid=' + shown.task,
      dataType: 'json',
      success: function(data) {
        if (screenShown !== shown) {
          return;
        }
        drawScreen(shown.box, data);
        if (shown.age) {
          shown.age.text(data.ended ? data.text : shown.age.data('text').replace('%s', data.age));
        }
        // The screen of an ended task does not change.
        if (data.ended) {
          screenShown = null;
        }
      },
      error: function(jqXHR) {
        // Not there: the task is gone. The last screen stays on the page.
        if (screenShown === shown && jqXHR.status === 404) {
          if (shown.age) {
            shown.age.text(shown.age.data('none'));
          }
          screenShown = null;
        }
      },
      complete: function() {
        if (screenShown === shown) {
          screenTimer = setTimeout(pollScreen, 3000);
        }
      }
    });
  }

  function hideScreenTip() {
    if (screenTip) {
      if (screenShown && screenShown.box === screenTip) {
        screenShown = null;
      }
      screenTip.remove();
      screenTip = null;
    }
  }

  function wireScreens() {
    // On the document: the list draws its rows again every 5 seconds, so an
    // icon can go away under the mouse with no mouseleave.
    $(document).off('.fosscreen').on('mouseover.fosscreen', function(e) {
      var link = e.target.closest ? e.target.closest('.fos-screen-link') : null;
      if (!link) {
        hideScreenTip();
        return;
      }
      if (screenModal.hasClass('show') || (screenTip && screenTip.dataset.task === link.dataset.task)) {
        return;
      }
      hideScreenTip();
      var at = link.getBoundingClientRect();
      screenTip = document.createElement('div');
      screenTip.className = 'fos-screen-tip';
      screenTip.dataset.task = link.dataset.task;
      document.body.appendChild(screenTip);
      screenTip.style.left = Math.max(8, Math.min(at.left, window.innerWidth - screenTip.offsetWidth - 8)) + 'px';
      if (at.bottom + 330 > window.innerHeight) {
        screenTip.style.bottom = (window.innerHeight - at.top + 6) + 'px';
      } else {
        screenTip.style.top = (at.bottom + 6) + 'px';
      }
      screenShown = {task: link.dataset.task, box: screenTip};
      pollScreen();
    });
    // The click must not select the row.
    $('#active-tasks-table, #recent-tasks-table').on('click', '.fos-screen-link', function(e) {
      e.preventDefault();
      e.stopPropagation();
      hideScreenTip();
      screenModal.find('.fos-screen-host').text(this.dataset.host);
      screenModal.find('.fos-screen-box').empty();
      screenShown = {
        task: this.dataset.task,
        box: screenModal.find('.fos-screen-box')[0],
        age: screenModal.find('.fos-screen-age').text('')
      };
      screenModal.modal('show');
    });
    // The width of the dialog is known only now, and the size of the text needs it.
    screenModal.on('shown.bs.modal', pollScreen).on('hidden.bs.modal', function() {
      screenShown = null;
    });
  }
  wireScreens();

  function buildActive(pane) {
    nameUnregisteredGroup(pane);
    // A click on the link opens the page only. Select listens on the container
    // of the table, so the click must stop here.
    $('#active-tasks-table').on('click', '.no-report-link', function(e) {
      e.stopPropagation();
    });
    return $('#active-tasks-table').registerTable(paneOnSelect(pane), {
      extraButtons: [pauseButton()],
      // Infinite-scroll (Scroller) for UI consistency with the other lists, but
      // with deferRender explicitly OFF for this table only. It polls every 5s and
      // frequently transitions to zero rows (task canceled/completed); with
      // deferRender on, DataTables caches the last window's row node and Scroller
      // leaves it -- striped progress bar and all -- orphaned in the fixed-height
      // scroll body on the empty draw, beneath "No data available in table".
      // Disabling deferRender makes every draw rebuild the row nodes, so the empty
      // draw clears the body cleanly. The perf cost is nil for a short live-status
      // list (server-side only ever sends the current viewport window anyway).
      deferRender: false,
      order: [
        [0, 'asc'],
        [4, 'desc']
      ],
      columns: [
        {data: 'hostname'},
        {data: 'imagename'},
        {data: 'storagenodename'},
        {data: 'createdBy'},
        {data: 'scheduledStartTime'},
        {data: 'checkInTime'},
        {data: 'tasktypename'},
        {data: 'taskstatename'},
        {data: 'percent'},
        {data: 'timeRemaining'},
        {data: 'dataCopied'},
        {data: 'bpm'}
      ],
      // The last three are new in 1.9.
      addedColumns: {at: 9, count: 3, width: 'percent'},
      rowId: 'id',
      // Responsive hides the column with the highest responsivePriority first.
      // A column with no value gets 10000. So every column sets one here.
      // The kept order: Host, Progress, Force Start (when present), Status,
      // Image, Type, then the rest (forum 18357).
      columnDefs: [
        {
          responsivePriority: -1,
          // The minimum widths of Host, Status and the two times are in
          // fog-default-ui.scss, as for Progress below.
          className: 'fog-task-host-col',
          render: function(data, type, row) {
            // A task for an unregistered host has no host row, only the MAC
            // it booted with (forum 18086). Nothing to link to. The server
            // sends the translated text.
            if (!row.hostid && row.hostLabel) {
              return $.escapeHtml(row.hostLabel);
            }
            return '<a href="../management/index.php?node=host&sub=edit&id=' + row.hostid + '">' + $.escapeHtml(data) + '</a>';
          },
          targets: 0
        },
        {
          responsivePriority: 2,
          className: 'fog-task-image-col',
          render: function(data, type, row) {
            return '<a href="../management/index.php?node=image&sub=edit&id=' + row.imageid + '">' + $.escapeHtml(data) + '</a>';
          },
          targets: 1
        },
        {
          responsivePriority: 5,
          render: function(data, type, row) {
            return '<a href="../management/index.php?node=storagenode&sub=edit&id=' + row.storagenodeid + '">' + $.escapeHtml(data) + '</a>';
          },
          targets: 2
        },
        {
          responsivePriority: 4,
          render: function(data, type, row) {
            return '<a href="../management/index.php?node=user&sub=edit&id=' + row.userid + '">' + $.escapeHtml(data) + '</a>';
          },
          targets: 3
        },
        {
          responsivePriority: 6,
          className: 'fog-task-time-col',
          render: function(data, type, row) {
            return data;
          },
          targets: 4
        },
        {
          responsivePriority: 7,
          className: 'fog-task-time-col',
          render: function(data, type, row) {
            return data;
          },
          targets: 5
        },
        {
          responsivePriority: 3,
          render: function(data, type, row) {
            // taskTypes is a LEFT JOIN: a deleted type is null, not ''
            // (GH-1953), and null would print as the word "null".
            return (row.tasktypename || '')
              + ' <i class="fas fa-' + (row.tasktypeicon || '') + '"></i> '
          },
          targets: 6
        },
        {
          responsivePriority: 1,
          className: 'fog-task-status-col',
          render: function(data, type, row) {
            // A forced task says so here: it has no column of its own.
            var forced = forceCfg.length && parseInt(row.isForced, 10) > 0
              ? ' (' + $.escapeHtml(forceCfg.data('forced')) + ')'
              : '';
            return row.taskstatename
              + ' <i class="fas fa-' + row.taskstateicon + '"></i>'
              + forced + ' '
              + screenLink(row)
              + noReportLine(row)
              + (row.taskWait ? '<div class="text-body-secondary small">'
                + $.escapeHtml(row.taskWait) + '</div>' : '');
          },
          targets: 7
        },
        {
          // Progress is what an admin watches on this page (forum 18357).
          responsivePriority: 0,
          // Its minimum width is in fog-default-ui.scss (#3973).
          className: 'fog-task-progress-col',
          render: function(data, type, row) {
            // A task with no transfer data (queued, a snapin task, any
            // non-imaging task) has nothing to show here -- rendering the
            // fields anyway reads as "/ of (/min)" with an empty bar.
            if (!row.dataTotal) {
              return '';
            }
            return taskProgressBar(data, row.pct);
          },
          targets: 8
        },
        {
          // These three fold before Task Type and after Storage Node. The search
          // box leaves them out: "12" is in almost every time and size.
          responsivePriority: 3.1,
          className: 'fog-task-left-col',
          searchable: false,
          render: function(data, type, row) {
            if (type !== 'display') {
              return data || '';
            }
            return row.dataTotal
              ? $.escapeHtml(row.timeElapsed) + ' / ' + $.escapeHtml(row.timeRemaining)
              : '';
          },
          targets: 9
        },
        {
          // A size is stored as text such as "1.57 GiB", which does not sort.
          responsivePriority: 3.3,
          className: 'fog-task-copied-col',
          searchable: false,
          orderable: false,
          render: function(data, type, row) {
            return row.dataTotal
              ? $.escapeHtml(row.dataCopied) + ' of ' + $.escapeHtml(row.dataTotal)
              : '';
          },
          targets: 10
        },
        {
          responsivePriority: 3.2,
          className: 'fog-task-speed-col',
          searchable: false,
          orderable: false,
          render: function(data, type, row) {
            return row.dataTotal ? $.escapeHtml(row.bpm) + '/min' : '';
          },
          targets: 11
        }
      ],
      serverSide: true,
      ajax: {
        url: '../management/index.php?node=' + Common.node + '&sub=getActiveTasks'
          + (/^[1-9]\d*$/.test($_GET.taskId || '') ? '&taskId=' + $_GET.taskId : ''),
        type: 'post'
      }
    });
  }

  // The Request PIN button and its modal exist only for a user who may task
  // (TaskManagement::_paneButtons() and _tabbed() test the same permission).
  var pinModal = $('#boot-pin-modal');

  function buildMulticast(pane) {
    var columns = [
        {data: 'name'},
        {data: 'imagename'},
        {data: 'clients'},
        {data: 'starttime'},
        {data: 'taskstatename'},
        {data: 'percent'}
      ],
      columnDefs = [
        {
          // Empty for an image the user cannot see.
          render: function(data, type, row) {
            if (type !== 'display') {
              return data;
            }
            return data
              ? '<a href="../management/index.php?node=image&sub=edit&id='
                + parseInt(row.imageid, 10) + '">' + $.escapeHtml(data) + '</a>'
              : '';
          },
          targets: 1
        },
        {
          render: function(data, type) {
            return type !== 'display' ? data : taskProgressBar(data, data);
          },
          targets: 5
        },
        {
          render: function(data, type, row) {
            if (type !== 'display') {
              return data;
            }
            // A link, so the count opens the session's own page (#2253). The
            // id is forced to an integer; the count text is built by
            // fogMulticastClients() from numbers only.
            return '<a href="../management/index.php?node=task'
              + '&sub=multicastSession&sessionid=' + parseInt(row.id, 10)
              + '">'
              + fogMulticastClients(data, row.expectedClients)
              + '</a>';
          },
          targets: 2
        },
        {
          render: function(data, type, row) {
            // A site child that no node sends carries a notice (#2892). It
            // holds a node name an admin typed, so it is escaped.
            return '<i class="fas fa-' + $.escapeHtml(row.taskstateicon || '') + '"></i>'
              + (row.unclaimed
                ? ' <span class="text-danger small unclaimed-notice">'
                  + $.escapeHtml(row.unclaimed) + '</span>'
                : '');
          },
          targets: 4
        }
      ];
    // The page draws the Site column only when the server has sites.
    if ($('#active-multicast-table thead th').length > columns.length) {
      columns.push({
        data: 'sitename',
        orderable: false,
        searchable: false,
        render: $.fn.dataTable.render.text()
      });
    }
    return $('#active-multicast-table').registerTable(paneOnSelect(pane), {
      // Several sessions can be canceled at once; Request PIN needs exactly one.
      select: {style: 'multi+shift'},
      extraButtons: [pauseButton()],
      order: [
        [0, 'asc']
      ],
      columns: columns,
      rowId: 'id',
      columnDefs: columnDefs,
      serverSide: true,
      ajax: {
        url: '../management/index.php?node=' + Common.node + '&sub=getActiveMulticastTasks',
        type: 'post'
      }
    });
  }

  // Create session (the button and its dialog exist only for a user who may
  // create one).
  if ($('#task-session-create').length) {
    var openSession = $.registerSessionCreate(function() {
      panes.multicast.table.draw(false);
    });
    $('#multicast').on('click', '#task-session-create', function(e) {
      e.preventDefault();
      openSession();
    });
  }

  // Force start selected posts each forceable selected task to sub=forcestart
  // after one confirm, one request at a time, so the server checks the task,
  // its site scope and its state one by one. The body is "taskid", NOT "id":
  // on node=task the page constructor reads id as a Task id and answers 404
  // before this sub runs. A reply, success or refusal, redraws the grid so
  // the rows show what the server now says.
  $('#active').on('click', '.force-start-selected', function(e) {
    e.preventDefault();
    var btn = $(this),
      ids = [];
    if (!panes.active.table) {
      return;
    }
    $.each(forceableRows(panes.active.table.rows({selected: true})), function(i, row) {
      ids.push(parseInt(row.id, 10));
    });
    if (ids.length < 1 || !window.confirm(forceCfg.data('confirm'))) {
      return;
    }
    btn.prop('disabled', true);
    (function next(i) {
      if (i >= ids.length) {
        panes.active.table.ajax.reload(null, false);
        return;
      }
      $.apiCall(
        'post',
        '../management/index.php?node=' + Common.node + '&sub=forcestart',
        {taskid: ids[i]},
        function() {
          next(i + 1);
        }
      );
    })(0);
  });

  // The session the open modal will request a PIN for. Set when the modal
  // opens in its request state, read when Request PIN is clicked.
  var pinSessionId = 0,
    // Counts requests. Submit and closing the modal each bump it, so a reply
    // that comes back after the modal closed finds its number stale and
    // draws nothing: it would show one session's PIN under another's.
    pinSeq = 0,
    // True while a request is out, so an edit to the lifetime fields cannot
    // turn Request PIN back on and issue a second PIN.
    pinBusy = false;

  // Converts the lifetime fields to minutes with fog.bootpin.lifetime.js,
  // draws the preview line, and disables Request PIN on an error. Returns the
  // lifetime() result, so submit posts the same minutes the preview shows.
  // The texts are PHP's, in the request div's data- attributes.
  function showPinLifetime() {
    var form = $('#boot-pin-request'),
      expiresAt = $('#boot-pin-expires-at').val(),
      amountField = $('#boot-pin-amount'),
      amount = $.trim(amountField.val()),
      result = FogBootPinLifetime.lifetime(
        // A number the browser cannot parse ("2-") reads as ''; NaN makes
        // it an error instead of a silent default.
        amountField[0].validity.badInput
          ? NaN
          : (amount === '' ? null : Number(amount)),
        $('#boot-pin-unit').val(),
        FogBootPinLifetime.parseLocal(expiresAt),
        new Date(),
        Number(form.data('maxMinutes'))
      ),
      shown = FogBootPinLifetime.describe(result, form.data());
    $('#boot-pin-preview').text(shown.text).toggleClass('text-danger', shown.error);
    $('#boot-pin-submit').prop('disabled', shown.error || pinBusy);
    return result;
  }
  pinModal.on(
    'input change',
    '#boot-pin-amount, #boot-pin-unit, #boot-pin-expires-at',
    showPinLifetime
  );

  // Puts the modal back in its request state: the lifetime fields empty and
  // the unit back to minutes, the PIN gone, Cancel and Request PIN shown and
  // Done hidden. showPinLifetime() then replaces the old preview with the
  // default lifetime line.
  function showPinRequestState() {
    $('#boot-pin-amount').val('');
    $('#boot-pin-unit').val('minutes');
    $('#boot-pin-expires-at').val('').trigger('change');
    $('#boot-pin-value').val('');
    $('#boot-pin-expires').text('');
    $('#boot-pin-result').addClass('d-none');
    $('#boot-pin-request').removeClass('d-none');
    $('#boot-pin-cancel, #boot-pin-submit').removeClass('d-none');
    $('#boot-pin-close').addClass('d-none');
    // No request is out for a modal in this state; showPinLifetime() turns
    // Request PIN on unless the lifetime is an error.
    pinBusy = false;
    showPinLifetime();
  }

  // Request PIN opens the modal and issues nothing: the lifetime is chosen
  // in the modal first. The button sits below the rows and reads the one
  // selected session (the grid selects a single row).
  $('#multicast').on('click', '.request-pin', function(e) {
    e.preventDefault();
    var row = panes.multicast.table
        ? panes.multicast.table.row({selected: true}).data()
        : null,
      sessionName = row ? row.name : '';
    if (!row) {
      return;
    }
    pinSessionId = parseInt(row.id, 10);
    showPinRequestState();
    $('.boot-pin-session').text(sessionName ? ' - ' + sessionName : '');
    pinModal.modal('show');
  });
  // The modal's own Request PIN posts the session and the lifetime.
  pinModal.on('click', '#boot-pin-submit', function(e) {
    e.preventDefault();
    var btn = $(this),
      // NOT "id": on node=task the page constructor reads id as a Task id
      // and answers 404 "No task exists with ID n" before this sub runs.
      opts = {sessionid: pinSessionId},
      // Converted again now, so an "Expires at" counts from the click.
      lifetime = showPinLifetime(),
      mySeq;
    // An error posts nothing; the preview already shows why.
    if (lifetime.error) {
      return;
    }
    mySeq = ++pinSeq;
    // Empty fields send no minutes, and the server uses the default.
    if (lifetime.minutes !== null) {
      opts.minutes = lifetime.minutes;
    }
    pinBusy = true;
    btn.prop('disabled', true);
    $.apiCall(
      'post',
      '../management/index.php?node=' + Common.node + '&sub=requestpin',
      opts,
      function(err, data) {
        // The modal closed or was submitted again since: this reply is stale.
        if (mySeq !== pinSeq) {
          return;
        }
        // Request PIN comes back on unless the fields were edited into an
        // error while the request was out.
        pinBusy = false;
        showPinLifetime();
        // An error stays in the request state; apiCall has already shown
        // the server's message.
        if (err || !data || !data.pin) {
          return;
        }
        // Shown, never stored: not in localStorage, not in a data attribute.
        // The server cannot show it again and neither should this page.
        $('#boot-pin-value').val(data.pin);
        $('#boot-pin-expires').text(data.expires);
        $('#boot-pin-request').addClass('d-none');
        $('#boot-pin-result').removeClass('d-none');
        $('#boot-pin-cancel, #boot-pin-submit').addClass('d-none');
        $('#boot-pin-close').removeClass('d-none');
      }
    );
  });
  // Select the PIN on click so it can be copied. Bound here and not as an
  // inline onclick: the Content Security Policy blocks inline handlers.
  pinModal.on('click', '#boot-pin-value', function() {
    this.select();
  });
  pinModal.on('hidden.bs.modal', function() {
    $('#boot-pin-value').val('');
    $('#boot-pin-expires').text('');
    pinSeq++;
    showPinRequestState();
  });

  function buildSnapins(pane) {
    return $('#active-snapintasks-table').registerTable(paneOnSelect(pane), {
      extraButtons: [pauseButton()],
      order: [
        [0, 'asc'],
        [2, 'desc']
      ],
      columns: [
        {data: 'snapinname'},
        {data: 'hostname'},
        {data: 'checkin'},
        {data: 'taskstatename'}
      ],
      rowId: 'id',
      columnDefs: [
        {
          render: function(data, type, row) {
            return '<a href="../management/index.php?node=snapin&sub=edit&id='
              + (row.snapinid || '')
              + '">'
              // snapins is a LEFT JOIN: a deleted snapin's name is null
              // (GH-1953), which would print as "null".
              + '(' + (row.snapinid || '') + ') - ' + (data || '')
              + '</a>';
          },
          targets: 0
        },
        {
          render: function(data, type, row) {
            return '<a href="../management/index.php?node=host&sub=edit&id='
              + (row.hostid || '')
              + '">'
              // hosts is a LEFT JOIN: a deleted host leaves both the id and
              // the name null (GH-1953), which would print as "null".
              + '(' + (row.hostid || '') + ') - ' + (data || '')
              + '</a>';
          },
          targets: 1
        },
        {
          render: function(data, type, row) {
            return data
              + ' <i class="fas fa-'
              + row.taskstateicon
              + '"></i>';
          },
          targets: 3
        }
      ],
      serverSide: true,
      ajax: {
        url: '../management/index.php?node=' + Common.node + '&sub=getActiveSnapinTasks',
        type: 'post'
      }
    });
  }

  function buildScheduled(pane) {
    return $('#scheduled-task-table').registerTable(paneOnSelect(pane), {
      extraButtons: [pauseButton()],
      columns: [
        {data: 'hostLink'},
        {data: 'taskTypeName'},
        {data: 'starttime'},
        {data: 'isActive'},
        {data: 'type'}
      ],
      rowId: 'id',
      serverSide: true,
      ajax: {
        url: '../management/index.php?node=' + Common.node + '&sub=getScheduledTasks',
        type: 'post'
      }
    });
  }

  function buildDeletions(pane) {
    return $('#scheduled-deletion-table').registerTable(paneOnSelect(pane), {
      extraButtons: [pauseButton()],
      columns: [
        {data: 'storagegroupLink'},
        {data: 'path'},
        {data: 'pathtype'},
        {data: 'createdTime'},
        {data: 'completedTime'},
        {data: 'createdBy'},
        {data: 'taskstatename'}
      ],
      rowId: 'id',
      serverSide: true,
      ajax: {
        url: '../management/index.php?node=' + Common.node + '&sub=getScheduledDeleteQueues',
        type: 'post'
      }
    });
  }

  // The task-again target for a Recent row: the host's deploy form for the
  // same task type. A row with no host (an unregistered MAC) or no type has
  // nothing to run again, so it gets null and the button stays off. The id
  // and type are cast to numbers, and the name is shown through .text(), never as markup.
  function recentRunTarget(row) {
    var hostId = row ? parseInt(row.hostid, 10) : 0,
      typeId = row ? parseInt(row.typeID, 10) : 0;
    // The task types this user may run again (TaskManagement::_recentPane()).
    var runTypes = String($('#recent-run-config').attr('data-types') || '')
      .split(',').map(Number);
    if (!hostId || !typeId || runTypes.indexOf(typeId) < 0) {
      return null;
    }
    return {
      url: '../management/index.php?node=host&sub=deploy&id=' + hostId
        + '&type=' + typeId,
      // A deleted type's name is null from the LEFT JOIN (GH-1953).
      name: (row.tasktypename || '') + ' - ' + (row.hostname || '')
    };
  }

  function onRecentSelect(selected) {
    var row = selected.count() === 1 ? selected.data()[0] : null;
    $('#recent-run-again').prop('disabled', recentRunTarget(row) === null);
  }

  function buildRecent(pane) {
    nameUnregisteredGroup(pane);
    // Read-only history: rows link out to the host/image/user. The one
    // action, Run this task again, sits below the rows and acts on the single
    // selected row (rule R2). No polling.
    var table = $('#recent-tasks-table').registerTable(onRecentSelect, {
      extraButtons: [pauseButton()],
      select: {style: 'single'},
      order: [
        [5, 'desc'],
        [0, 'asc']
      ],
      columns: [
        {data: 'hostname'},
        {data: 'imagename'},
        {data: 'tasktypename'},
        {data: 'createdBy'},
        {data: 'taskstatename'},
        {data: 'statechanged'}
      ],
      rowId: 'id',
      columnDefs: [
        {
          responsivePriority: -1,
          render: function(data, type, row) {
            // No host row but a MAC: an unregistered host (forum 18086).
            if (!row.hostid && row.hostLabel) {
              return $.escapeHtml(row.hostLabel);
            }
            if (!row.hostid) {
              return $.escapeHtml(data);
            }
            return '<a href="../management/index.php?node=host&sub=edit&id=' + row.hostid + '">' + $.escapeHtml(data) + '</a>';
          },
          targets: 0
        },
        {
          responsivePriority: 1,
          render: function(data, type, row) {
            if (!row.imageid) {
              return $.escapeHtml(data);
            }
            return '<a href="../management/index.php?node=image&sub=edit&id=' + row.imageid + '">' + $.escapeHtml(data) + '</a>';
          },
          targets: 1
        },
        {
          render: function(data, type, row) {
            return $.escapeHtml(data || '')
              + ' <i class="fas fa-' + $.escapeHtml(row.tasktypeicon || '') + '"></i> ';
          },
          targets: 2
        },
        {
          render: function(data, type, row) {
            if (!row.userid) {
              return $.escapeHtml(data);
            }
            return '<a href="../management/index.php?node=user&sub=edit&id=' + row.userid + '">' + $.escapeHtml(data) + '</a>';
          },
          targets: 3
        },
        {
          render: function(data, type, row) {
            return $.escapeHtml(data || '')
              + ' <i class="fas fa-' + $.escapeHtml(row.taskstateicon || '') + '"></i> '
              + screenLink(row);
          },
          className: 'fog-task-status-col',
          targets: 4
        },
        {
          responsivePriority: 0,
          className: 'fog-task-time-col',
          targets: 5
        }
      ],
      serverSide: true,
      ajax: {
        url: '../management/index.php?node=' + Common.node + '&sub=getRecentTasks',
        type: 'post',
        data: function(d) {
          d.typegroup = $('#recent-type-filter').val();
          d.states = $('input[name="recent-state-filter"]:checked').val();
        }
      }
    });
    // A filter change or a reload redraws the rows and drops the selection.
    table.on('draw', function() {
      onRecentSelect(table.rows({selected: true}));
    });
    return table;
  }

  function buildLogs(pane) {
    nameUnregisteredGroup(pane);
    // Read-only history of taskLog, which nothing has ever displayed. Message
    // is the wide column, so it is the one that survives a narrow viewport;
    // the icons come from the same taskStates/taskTypes rows the other panes
    // draw from, so a Failed row is marked the same way everywhere.
    return $('#task-logs-table').registerTable(null, {
      extraButtons: [pauseButton()],
      order: [
        [0, 'desc']
      ],
      columns: [
        {data: 'logtime'},
        {data: 'hostname'},
        {data: 'tasktypename'},
        {data: 'taskstatename'},
        {data: 'logtype'},
        {data: 'logtext'},
        {data: 'createdBy'}
      ],
      rowId: 'id',
      columnDefs: [
        {
          responsivePriority: 0,
          targets: 0
        },
        {
          responsivePriority: 1,
          render: function(data, type, row) {
            // No host row but a MAC: an unregistered host (forum 18086).
            if (!row.hostid && row.hostLabel) {
              return $.escapeHtml(row.hostLabel);
            }
            // A row can genuinely have no name to show: state rows written
            // before schema 341 carry no copy of one, and once their task is
            // deleted the join has nothing to fall back on either. Schema 373
            // fills in every such row whose task still exists; the rest are
            // unrecoverable. Say so with a dash rather than leaving the cell
            // empty, which reads as a rendering fault. Dash rather than words
            // because this file has no translation mechanism.
            if (!data) {
              return '<span class="text-body-secondary">&mdash;</span>';
            }
            if (!row.hostid) {
              return $.escapeHtml(data);
            }
            return '<a href="../management/index.php?node=host&sub=edit&id=' + row.hostid + '">' + $.escapeHtml(data) + '</a>';
          },
          targets: 1
        },
        {
          render: function(data, type, row) {
            // Same as the host column, and the icon goes with it: an icon
            // beside no name is worse than no icon.
            if (!data) {
              return '<span class="text-body-secondary">&mdash;</span>';
            }
            return $.escapeHtml(data)
              + ' <i class="fas fa-' + $.escapeHtml(row.tasktypeicon || '') + '"></i> ';
          },
          targets: 2
        },
        {
          render: function(data, type, row) {
            return $.escapeHtml(data || '')
              + ' <i class="fas fa-' + $.escapeHtml(row.taskstateicon || '') + '"></i> ';
          },
          targets: 3
        },
        {
          // Ranked above task type and state, because it is the column that
          // says whether the machine stopped or carried on -- the first thing
          // anyone opening this tab is looking for, and the one that must not
          // be the one Responsive collapses away on a laptop.
          responsivePriority: 2,
          render: function(data) {
            // Badged rather than left as bare text, for the same reason.
            var cls = {error: 'bg-danger', warning: 'bg-warning text-dark'};
            return '<span class="badge ' + (cls[data] || 'bg-secondary') + '">'
              + $.escapeHtml(data || '')
              + '</span>';
          },
          targets: 4
        },
        {
          responsivePriority: -1,
          // Escaped, like every other column here. DataTables writes cell
          // content with innerHTML, so a column with no render is an HTML
          // sink -- and this is the one column fed by taskerror.class.php,
          // an endpoint FOS reaches without authenticating. It was the only
          // one left bare.
          //
          // Flattened as well: the stored report now keeps its line breaks,
          // which the modal renders in a <pre>. In a one-line grid cell they
          // are only whitespace, and a preview that starts with a blank line
          // reads as an empty column.
          render: function(data) {
            return $.escapeHtml(
              String(data || '').replace(/\s+/g, ' ').trim()
            );
          },
          // Responsive takes the columns in order of priority and folds every
          // column after the first that does not fit. This one comes first and
          // stays on one line, so a long report folded the whole grid down to
          // Time (#3745). The cap limits only what the column asks for: a
          // drag can still make it wider.
          createdCell: function(td) {
            td.style.maxWidth = '30rem';
          },
          targets: 5
        }
      ],
      serverSide: true,
      ajax: {
        url: '../management/index.php?node=' + Common.node + '&sub=getTaskLogs',
        type: 'post',
        data: function(d) {
          d.logtypes = $('input[name="log-type-filter"]:checked').val();
        }
      },
      createdRow: function(row) {
        // The whole row is the target, so say so: without a pointer there is
        // nothing to suggest the message has more behind it.
        $(row).css('cursor', 'pointer');
      }
    });
  }

  // ---------------------------------------------------------------
  // LOG ENTRY DETAIL
  //
  // Filled from the row the grid already holds -- no request. The message is
  // the reason this exists: it is the column that truncates on a narrow
  // viewport, and a FOS report carries the script it came from and the
  // arguments it was passed, which is exactly what someone reading it needs.
  function showLogDetail(row) {
    // Time is the server's formatted value, as the grid cell shows it: the
    // row's own `logtime` is the sortable string.
    var badge = {error: 'bg-danger', warning: 'bg-warning text-dark'},
      $dl = $('#task-log-detail'),
      pairs = [
        ['Time', $.escapeHtml(row.logtime__display || row.logtime || '')],
        ['Host', row.hostid ?
          '<a href="../management/index.php?node=host&sub=edit&id=' + row.hostid + '">' + $.escapeHtml(row.hostname || '') + '</a>' :
          (row.hostLabel ?
            $.escapeHtml(row.hostLabel) :
            $.escapeHtml(row.hostname || ''))],
        ['Task', $.escapeHtml(String(row.taskid || '')) + ' &mdash; ' + $.escapeHtml(row.tasktypename || '')],
        ['State at the time', $.escapeHtml(row.taskstatename || '')
          + ' <i class="fas fa-' + $.escapeHtml(row.taskstateicon || '') + '"></i>'],
        ['Type', '<span class="badge ' + (badge[row.logtype] || 'bg-secondary') + '">'
          + $.escapeHtml(row.logtype || '') + '</span>'],
        ['Recorded by', $.escapeHtml(row.createdBy || '')]
      ],
      html = '';
    $.each(pairs, function(i, pair) {
      html += '<dt class="col-sm-3">' + pair[0] + '</dt>'
        + '<dd class="col-sm-9">' + pair[1] + '</dd>';
    });
    // A state change has no message at all, which is a fact worth showing
    // rather than an empty box.
    html += '<dt class="col-sm-3">Message</dt><dd class="col-sm-9">'
      + (row.logtext ?
        // NOT .text-wrap: Bootstrap defines that as
        // `white-space: normal !important`, which overrides the <pre> and
        // collapses exactly the line breaks the report is now stored with.
        // pre-wrap keeps them and still wraps long lines inside the modal.
        '<pre class="mb-0" style="white-space:pre-wrap;overflow-wrap:anywhere;">' + $.escapeHtml(row.logtext) + '</pre>' :
        '<em>none</em>')
      + '</dd>';
    $dl.html(html);
    $('#task-log-modal').modal('show');
  }

  // Delegated, because the grid replaces its rows on every draw.
  $(document).on('click', '#task-logs-table tbody tr', function(e) {
    // A row carries links out to the host; let those win.
    if ($(e.target).closest('a').length) {
      return;
    }
    var row = panes.logs.table && panes.logs.table.row(this).data();
    if (row) {
      showLogDetail(row);
    }
  });

  // ---------------------------------------------------------------
  // PER-PANE ACTION BUTTONS
  //
  // Bound once, at the pane's first activation.
  function bindPaneButtons(pane) {
    var $pane = $('#' + pane.id),
      cancelSelected = $pane.find('.cancel-selected');
    cancelSelected.prop('disabled', true);
    // Force start selected and Request PIN follow the selection too, and the
    // 5s poll can change a task's state under a selected row, so they are
    // re-read after every draw.
    $pane.find('.force-start-selected, .request-pin').prop('disabled', true);
    pane.table.on('draw', function() {
      syncPaneAction(pane, pane.table.rows({selected: true}));
    });
    // Shutdown after deploy for the selected tasks (#2286), on the active
    // pane only. Each button carries the value it sets in data-shutdown.
    var shutdownSelected = $pane.find('.shutdown-selected');
    shutdownSelected.prop('disabled', true);
    shutdownSelected.on('click', function() {
      var btn = $(this);
      shutdownSelected.prop('disabled', true);
      $.apiCall(btn.attr('method'), btn.attr('action'), {
        'tasks': $.getSelectedIds(pane.table),
        'shutdown': btn.attr('data-shutdown')
      }, function(err) {
        if (!err) {
          pane.table.draw(false);
        }
        shutdownSelected.prop('disabled', pane.table.rows({selected: true}).count() == 0);
      });
    });
    cancelSelected.on('click', function() {
      cancelSelected.prop('disabled', true);
      var toRemove = $.getSelectedIds(pane.table),
        opts = {
          'cancelconfirm': '1',
          'tasks': toRemove
        };
      $.apiCall(cancelSelected.attr('method'), cancelSelected.attr('action'), opts, function(err) {
        if (!err) {
          pane.table.draw(false);
          pane.table.rows({selected: true}).deselect();
        } else {
          cancelSelected.prop('disabled', !pane.table.rows({selected: true}).count());
        }
      });
    });
  }

  // ---------------------------------------------------------------
  // TAB ACTIVATION

  function activatePane(id) {
    var pane = panes[id];
    if (!pane) {
      return; // Plugin-injected tab; not ours to drive.
    }
    if (!pane.table) {
      pane.table = pane.build(pane);
      if (Common.search && Common.search.length > 0) {
        pane.table.search(Common.search).draw();
      }
      bindPaneButtons(pane);
    } else if (!paused) {
      pane.table.ajax.reload(null, false);
    }
  }

  function visiblePaneId() {
    for (var id in panes) {
      var el = document.getElementById(id);
      if (el && el.classList.contains('active')) {
        return id;
      }
    }
    return null;
  }

  // The row that holds the list of tabs and the panes. Scoping the listener
  // (and the link queries) here keeps them clear of any other tab markup and
  // lets the handler die with the element on an AJAX page swap.
  var activePane = document.getElementById('active'),
    tabScope = (activePane && activePane.closest('.fog-tab-list')) || document;

  function navLinkFor(id) {
    return tabScope.querySelector('a[role="tab"][href="#' + id + '"]');
  }

  // The tab shim only bridges modal events to jQuery, so listen natively.
  // Bootstrap fires shown.bs.tab on the link; it bubbles to the row.
  tabScope.addEventListener('shown.bs.tab', function(e) {
    if (!document.body.contains(initialTabEl)) {
      return;
    }
    var href = e.target.getAttribute('href') || '';
    if (href.charAt(0) === '#') {
      activatePane(href.slice(1));
    }
  });

  // ---------------------------------------------------------------
  // SHARED 5s TICK: refresh the visible pane's table + the tab count badges.
  //
  // setTimeout chains aren't cleared by the AJAX-nav teardown
  // (clearAllIntervals only kills intervals), so each tick re-checks that
  // this page is still in the DOM and stops rescheduling once it's gone.
  var POLL_MS = 5000;

  function updateBadges() {
    $.ajax({
      type: 'get',
      url: '../management/index.php?node=' + Common.node + '&sub=getTaskCounts',
      dataType: 'json',
      success: function(counts) {
        if (!counts) {
          return;
        }
        $('.task-count-badge').each(function() {
          var key = $(this).data('count');
          if (!(key in counts)) {
            return;
          }
          var n = parseInt(counts[key]) || 0;
          $(this)
            .text(n)
            .toggleClass('bg-primary', n > 0)
            .toggleClass('bg-secondary opacity-50', n === 0);
        });
      }
    });
  }

  function tick() {
    if (!document.body.contains(initialTabEl)) {
      return;
    }
    if (!paused) {
      updateBadges();
      var pane = panes[visiblePaneId()];
      if (pane && pane.table && pane.poll) {
        pane.table.ajax.reload(null, false);
      }
    }
    setTimeout(tick, POLL_MS);
  }

  // ---------------------------------------------------------------
  // RECENT AND LOG TAB FILTERS

  function reloadRecent() {
    if (panes.recent.table) {
      panes.recent.table.ajax.reload(null, true);
    }
  }

  function reloadLogs() {
    if (panes.logs.table) {
      panes.logs.table.ajax.reload(null, true);
    }
  }
  $('#recent-type-filter').on('change', reloadRecent);
  $('input[name="recent-state-filter"]').on('change', reloadRecent);
  $('input[name="log-type-filter"]').on('change', reloadLogs);

  // ---------------------------------------------------------------
  // RECENT TAB RE-DEPLOY (ported from the host edit tasking tab; delegated
  // because the rows are redrawn by DataTables)
  var taskModal = $('#task-modal');
  $('#recent').on('click', '#recent-run-again', function(e) {
    e.preventDefault();
    var row = panes.recent.table
        ? panes.recent.table.row({selected: true}).data()
        : null,
      target = recentRunTarget(row);
    if (!target) {
      return;
    }
    var taskName = target.name;
    var method = target.url;

    // Show Modal loading
    $('.task-name').text('Loading...');
    $('#task-form-holder').html("Loading, please wait...");
    $.setTaskingSend();
    $('#task-modal .modal-dialog').setLoading(true);
    taskModal.modal('show'); // NOTE: If you remove modal loading UI, you will need to put this after the HTML is added.
    // END: Show modal loading

    // Interrupt AJAX if modal closed
    var req;
    taskModal.on('hidden.bs.modal', function() {
      if (req != null) {
        req.abort();
      }
    });
    // END: Interrupt AJAX if modal closed

    Pace.track(function() {
      req = $.ajax({
        type: 'get',
        url: method,
        dataType: 'json',
        success: function(data, textStatus, jqXHR) {
          $('#task-form-holder').html($.parseHTML(data.msg));

          // Hide modal loading
          req = null;
          $('#task-modal .modal-dialog').setLoading(false);
          $('.task-name').text(taskName);
          // END: Hide modal loading

          var hostDeployForm = '#host-deploy-form';
          Common.iCheck('#task-form-holder input');
          $.wireTaskSchedule($(hostDeployForm));

          $.setTaskingSend(function(e) {
            e.stopImmediatePropagation();
            $(hostDeployForm).processForm(function(err) {
              if (err) {
                return;
              }
              $.hideModal(taskModal);
            });
          });
          taskModal.on('hidden.bs.modal', function(e) {
            $(hostDeployForm).remove();
            $('#task-form-holder').empty();
          });
        },
        error: function(jqXHR, textStatus, errorThrown) {
          if (textStatus == 'abort') return; // Do not show error message on abort.
          req = null;
          // The modal stays open: see $.taskFormFailed (forum 18314).
          $.taskFormFailed(jqXHR, taskName);
        }
      });
    });
  });

  // ---------------------------------------------------------------
  // STARTUP: resolve which tab to land on, then start the tick.
  //
  // Priority: a valid #hash deep link, then the server-provided initial tab
  // (legacy ?sub= links), then whatever the server marked active. fog.js may
  // have already shown the hash tab before this script ran (script order on
  // a full page load), so an already-active target is activated directly --
  // .tab('show') on the active link fires no shown event.
  var target = null,
    hashMatch = location.hash.match(/^#([A-Za-z0-9_-]+)$/);
  if (hashMatch) {
    target = navLinkFor(hashMatch[1]);
  }
  if (!target) {
    target = navLinkFor(initialTabEl.value);
  }
  if (!target) {
    target = tabScope.querySelector('a[role="tab"].active');
  }
  if (target) {
    if (target.classList.contains('active')) {
      var targetHref = target.getAttribute('href') || '';
      if (targetHref.charAt(0) === '#') {
        activatePane(targetHref.slice(1));
      }
    } else {
      $(target).tab('show');
    }
  }

  updateBadges();
  setTimeout(tick, POLL_MS);
})(jQuery);
