(function($) {
  // The role is the only line that differs between fog.kernels.kernel.js and
  // fog.kernels.initrd.js. Every other line is the same in both files;
  // tests/kernel-initrd-js-in-sync.test.sh refuses a one-sided change.
  var role = 'kernel';
  var otherRole = (role === 'kernel') ? 'initrd' : 'kernel',
    listSub = {kernel: 'getKernels', initrd: 'getInitrds'},
    downloadSelected = $('#download-send'),
    // Both release-list requests below wait this long, then fail. The
    // server waits up to 24 hours for GitHub (FOGURLRequests $_timeout), so
    // without this limit the page waits as long.
    LIST_TIMEOUT_MS = 20000;
  downloadSelected.prop('disabled', true);
  // The default file name for a release, by role and architecture code.
  function defaultName(forRole, arch) {
    if (forRole === 'kernel') {
      return arch == 32 ? 'bzImage32' : (arch == 'arm64' ? 'arm_Image' : 'bzImage');
    }
    return arch == 32 ? 'init_32.xz' : (arch == 'arm64' ? 'arm_init.cpio.gz' : 'init.xz');
  }
  // Fill a role's name field with that role's default for the architecture.
  function setName(forRole, arch) {
    var val = defaultName(forRole, arch);
    $('#' + forRole + '-name').val(val).prop('placeholder', val);
  }
  // The route answers with the releases under `data`, the same envelope
  // every list route uses. DataTables' `data` option takes the rows
  // themselves, so hand it the rows -- tolerating both shapes, as the host
  // list's group typeahead does.
  function rowsOf(data) {
    return (data && data.data) ? data.data : data;
  }
  // What one release row's download needs: its own start route, the file,
  // the architecture code, and the versions the fetch steps log.
  function partsOf(rowData) {
    var q = getQueryParams(rowData.download);
    return {
      sub: q['sub'],
      url: q['file'],
      arch: q['arch'],
      buildroot: rowData.version,
      tag_name: rowData.tag_name
    };
  }
  // The other role's releases, fetched the first time the window opens and
  // kept for the page. Lazy because each list is a GitHub API call. Only a
  // list with rows is kept: the route answers an empty list when GitHub
  // fails or rate-limits, and that must not read as "no match" for the
  // rest of the page. cb(null) means the list could not be loaded.
  var otherRows = null;
  function loadOther(cb) {
    if (otherRows) {
      cb(otherRows);
      return;
    }
    $.ajax({
      url: '../management/index.php?sub=' + listSub[otherRole],
      type: 'get',
      cache: false,
      dataType: 'json',
      // Download stays disabled until this answers. If GitHub does not
      // answer, the window must show the "could not be loaded" message and
      // enable Download. jQuery reports the timeout through error, so
      // cb(null) below covers it.
      timeout: LIST_TIMEOUT_MS,
      success: function(data) {
        var list = rowsOf(data);
        if (!list || !list.length) {
          cb(null);
          return;
        }
        otherRows = list;
        cb(otherRows);
      },
      error: function() {
        cb(null);
      }
    });
  }
  Pace.track(function() {
    $.ajax({
      url: '../management/index.php?sub=' + listSub[role],
      type: 'get',
      cache: false,
      dataType: 'json',
      // If GitHub does not answer, the table stays empty. The limit makes
      // the error handler below show the failure.
      timeout: LIST_TIMEOUT_MS,
      success: function(data, textStatus, jqXHR) {
        var rows = rowsOf(data);
        function onSelect(selected) {
          var disabled = selected.count() == 0;
          downloadSelected.prop('disabled', disabled);
        };
        // The Date column shows `date` and sorts by `created`, a Unix
        // timestamp, so the sort follows the date and not the date text.
        var dateData = {_: 'date', sort: 'created', type: 'created'};
        // Newest release first; the tag breaks a tie. rowGroup groups by
        // `date`, and a group stays in one block only when the sort follows
        // the date. A function, so each caller gets its own array.
        function defaultOrder() {
          return [[4, 'desc'], [0, 'desc']];
        }
        var downloadModal = $('#downloadModal'),
          confirmDownloadBtn = $('#confirmDownload'),
          companionBlock = $('#companion-block'),
          companionNone = $('#companion-none'),
          companionError = $('#companion-error'),
          companionCheck = $('#download-companion'),
          // The row button reuses the server-rendered label of the button
          // under the table, so it carries the same translation.
          rowButtonLabel = $.escapeHtml(downloadSelected.text()),
          table = $('#dataTable').registerTable(onSelect, {
            data: rows,
            select: {
              style: 'single',
              // A click on the row's own Download button must not toggle
              // the row's selection.
              selector: 'td:not(.fog-row-action)'
            },
            order: defaultOrder(),
            columns: [
              {data: 'tag_name'},
              // Version and arch stay beside the row's Download button on a
              // narrow screen: they say what the button downloads.
              {data: 'version', responsivePriority: 2},
              {data: 'arch', responsivePriority: 2},
              {data: 'type'},
              {data: dateData},
              // Per-row Download (#2340). Highest responsive priority, so a
              // narrow screen collapses the other columns before this one.
              {
                data: null,
                orderable: false,
                searchable: false,
                className: 'fog-row-action',
                responsivePriority: 1,
                // Drawn only beside the button under the table, whose post
                // it shares.
                defaultContent: downloadSelected.length
                  ? '<button type="button" '
                    + 'class="btn btn-primary btn-sm fog-row-download">'
                    + rowButtonLabel + '</button>'
                  : ''
              }
            ],
            // Each user's sort is saved for a year (registerTable stateSave).
            // A layout saved before the date sort has no `fogDateSort` mark
            // and still carries the old tag sort, so it would hide the new
            // default. Replace that sort once; the mark is saved with the
            // next save, and later sorts the user picks are kept.
            // `fogOrder` names the sorted columns by their data key, and
            // registerTable's fogApplyOrder() uses it to move the sort back
            // to the right column after a column drag. So it gets the same
            // sort, by key.
            stateLoadParams: function(settings, data) {
              if (!data.fogDateSort) {
                data.order = defaultOrder();
                data.fogOrder = [[dateData, 'desc'], ['tag_name', 'desc']];
              }
            },
            stateSaveParams: function(settings, data) {
              data.fogDateSort = 1;
            },
            rowId: 'download',
            buttons: [],
            rowGroup: {
              dataSrc: 'date'
            }
          });
        table.on('draw', function() {
          onSelect(table.rows({selected: true}));
        });
        // The release being confirmed, and the matching release of the
        // other role (same tag, same architecture), if the feed has one.
        var parts = {},
          companionParts = null;
        // Open the confirm window for one release. Both the button under the
        // table (the selected row) and each row's own button land here, so
        // the confirm and install flow is the same for both.
        function openDownload(row) {
          var opened = partsOf(row.data());
          parts = opened;
          companionParts = null;
          setName(role, parts.arch);
          // The pairing option (#2344) shows only once the lookup answers.
          // Confirm waits for it too: the option is on by default, so a
          // click before the answer would download one file unasked.
          companionBlock.addClass('d-none');
          companionNone.addClass('d-none');
          companionError.addClass('d-none');
          companionCheck.prop('checked', true);
          $('#companion-input').removeClass('d-none');
          confirmDownloadBtn.prop('disabled', true);
          downloadModal.modal('show');
          loadOther(function(list) {
            // The window may have been reopened for another release while
            // the list was loading; this answer is for the old one.
            if (parts !== opened) {
              return;
            }
            confirmDownloadBtn.prop('disabled', false);
            if (!list) {
              companionError.removeClass('d-none');
              return;
            }
            var match = list.filter(function(r) {
              return r.tag_name === opened.tag_name
                && getQueryParams(r.download)['arch'] == opened.arch;
            })[0];
            if (!match) {
              companionNone.removeClass('d-none');
              return;
            }
            companionParts = partsOf(match);
            setName(otherRole, opened.arch);
            companionBlock.removeClass('d-none');
          });
        }
        companionCheck.on('change', function() {
          $('#companion-input').toggleClass('d-none', !this.checked);
        });
        downloadSelected.on('click', function(e) {
          e.preventDefault();
          openDownload(table.row({selected: true}));
        });
        $('#dataTable').on('click', '.fog-row-download', function(e) {
          e.preventDefault();
          // Responsive moves a collapsed cell into a child row; its data
          // row is the one just before it.
          var tr = $(this).closest('tr');
          if (tr.hasClass('child')) {
            tr = tr.prev();
          }
          openDownload(table.row(tr));
        });
        confirmDownloadBtn.on('click', function(e) {
          e.preventDefault();
          var jobs = [{role: role, p: parts}],
            steps = [];
          if (companionParts && companionCheck.is(':checked')) {
            jobs.push({role: otherRole, p: companionParts});
          }
          // Each file takes three requests: start (records the file in the
          // session), dl (downloads and checks it), tftp (backs up the old
          // file and installs the new one). Every file is started and
          // downloaded before any is installed, so a failed download leaves
          // both working files in place. The session keys are per role, so
          // the two files' steps do not collide.
          jobs.forEach(function(job) {
            steps.push({
              url: '../management/index.php?node=' + Common.node
                + '&sub=' + job.p.sub,
              data: {
                install: 1,
                file: job.p.url,
                dstName: $('#' + job.role + '-name').val(),
                buildroot: job.p.buildroot,
                tag_name: job.p.tag_name
              }
            });
          });
          ['dl', 'tftp'].forEach(function(msg) {
            jobs.forEach(function(job) {
              steps.push({
                url: '../management/index.php?sub=' + job.role + 'fetch',
                data: {
                  msg: msg,
                  buildroot: job.p.buildroot,
                  tag_name: job.p.tag_name
                }
              });
            });
          });
          // One step at a time; the first error stops the rest. apiCall
          // has already shown the server's message by then.
          (function run(i) {
            if (i >= steps.length) {
              $.hideModal(downloadModal);
              return;
            }
            $.apiCall('post', steps[i].url, steps[i].data, function(err) {
              if (err) {
                return;
              }
              run(i + 1);
            });
          })(0);
        });
      },
      error: function(jqXHR, textStatus, errorThrown) {
        $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
      }
    });
  });
})(jQuery);
