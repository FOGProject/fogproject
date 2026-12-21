(function($) {
  // The role is the only line that differs between fog.kernels.kernel.js and
  // fog.kernels.initrd.js. Every other line is the same in both files;
  // tests/kernel-initrd-js-in-sync.test.sh refuses a one-sided change.
  var role = 'initrd';
  var otherRole = role === 'kernel' ? 'initrd' : 'kernel',
    listSub = role === 'kernel' ? 'getKernels' : 'getInitrds',
    channel = $('#fos-update-channel'),
    status = $('#fos-update-status'),
    downloadSelected = $('#download-send'),
    downloadModal = $('#downloadModal'),
    confirmDownloadBtn = $('#confirmDownload'),
    companionBlock = $('#companion-block'),
    companionNone = $('#companion-none'),
    companionCheck = $('#download-companion'),
    rowButtonLabel = $.escapeHtml(downloadSelected.text()),
    dateData = {_: 'date', sort: 'created', type: 'created'},
    companionRows = [],
    request = null,
    parts = null,
    companionParts = null,
    busy = false;

  if (!channel.length) {
    return;
  }
  downloadSelected.prop('disabled', true);

  function defaultName(forRole, arch) {
    if (forRole === 'kernel') {
      return arch === '32' ? 'bzImage32' : (arch === 'arm64' ? 'arm_Image' : 'bzImage');
    }
    return arch === '32' ? 'init_32.xz' : (arch === 'arm64' ? 'arm_init.cpio.gz' : 'init.xz');
  }

  function setName(forRole, arch) {
    var val = defaultName(forRole, arch);
    $('#' + forRole + '-name').val(val).prop('placeholder', val);
  }

  function partsOf(row) {
    var query = getQueryParams(row.download);
    return {
      url: query.file,
      arch: query.arch,
      buildroot: row.version,
      tag_name: row.tag_name
    };
  }

  function onSelect(selected) {
    downloadSelected.prop('disabled', busy || selected.count() === 0);
  }

  function defaultOrder() {
    return [[4, 'desc'], [0, 'desc']];
  }

  var table = $('#dataTable').registerTable(onSelect, {
    data: [],
    select: {style: 'single', selector: 'td:not(.fog-row-action)'},
    order: defaultOrder(),
    columns: [
      {data: 'tag_name', render: $.fn.dataTable.render.text()},
      {data: 'version', responsivePriority: 2, render: $.fn.dataTable.render.text()},
      {data: 'arch', responsivePriority: 2},
      {data: 'type'},
      {data: dateData},
      {
        data: null,
        orderable: false,
        searchable: false,
        className: 'fog-row-action',
        responsivePriority: 1,
        defaultContent: '<button type="button" class="btn btn-primary btn-sm fog-row-download">'
          + rowButtonLabel + '</button>'
      }
    ],
    // Keep saved table preferences and migrate the old tag sort once.
    stateLoadParams: function(settings, data) {
      if (!data.fogDateSort) {
        data.order = defaultOrder();
        data.fogOrder = [[dateData, 'desc'], ['tag_name', 'desc']];
      }
    },
    stateSaveParams: function(settings, data) {
      data.fogDateSort = 1;
    },
    initComplete: function() {
      // The shared initializer loads table preferences asynchronously.
      // DataTables cannot draw until it has created the table body.
      var catalogTable = this.api();
      function reloadCatalog() {
        loadCatalog(catalogTable);
      }
      if (document.body.contains(channel[0])) {
        channel.on('change', reloadCatalog);
        Pace.track(reloadCatalog);
      }
    },
    rowId: 'download',
    buttons: [],
    rowGroup: {dataSrc: 'date'}
  });

  table.on('draw', function() {
    onSelect(table.rows({selected: true}));
  });

  function loadCatalog(table) {
    if (request) {
      request.abort();
    }
    parts = null;
    companionParts = null;
    companionRows = [];
    table.clear().draw();
    status.text(status.attr('data-loading'));
    var pending = $.ajax({
      url: '../management/index.php',
      data: {sub: listSub, fosChannel: channel.val()},
      cache: false,
      dataType: 'json',
      timeout: 15000
    });
    request = pending;
    pending.done(function(data) {
      if (request !== pending || !document.body.contains(channel[0])) {
        return;
      }
      var state = data && data.status;
      if (state !== 'ready') {
        status.text(status.attr('data-' + state) || status.attr('data-unavailable'));
        return;
      }
      companionRows = data.companions;
      table.rows.add(data.data).draw();
      status.text(data.tag ? status.attr('data-resolved') + ': ' + data.tag : '');
    }).fail(function(xhr, state) {
      if (request === pending && state !== 'abort') {
        status.text(status.attr('data-unavailable'));
      }
    }).always(function() {
      if (request === pending) {
        request = null;
      }
    });
  }

  function openDownload(row) {
    if (!row.data() || busy) {
      return;
    }
    parts = partsOf(row.data());
    // The catalog contains both roles from one upstream response. Require the
    // same concrete tag and architecture, even when the channel is Latest.
    var match = companionRows.find(function(release) {
      return release.tag_name === parts.tag_name
        && getQueryParams(release.download).arch === parts.arch;
    });
    companionParts = match ? partsOf(match) : null;
    setName(role, parts.arch);
    if (companionParts) {
      setName(otherRole, parts.arch);
    }
    $('#download-fos-build').text(parts.tag_name + ' · ' + parts.buildroot
      + (companionParts ? ' / ' + companionParts.buildroot : ''));
    companionBlock.toggleClass('d-none', !companionParts);
    companionNone.toggleClass('d-none', !!companionParts);
    companionCheck.prop('checked', true);
    $('#companion-input').removeClass('d-none');
    confirmDownloadBtn.prop('disabled', false);
    downloadModal.modal('show');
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
    var tr = $(this).closest('tr');
    if (tr.hasClass('child')) {
      tr = tr.prev();
    }
    openDownload(table.row(tr));
  });
  confirmDownloadBtn.on('click', function(e) {
    e.preventDefault();
    if (!parts || busy) {
      return;
    }
    busy = true;
    channel.prop('disabled', true);
    confirmDownloadBtn.prop('disabled', true);
    var jobs = [{role: role, p: parts}],
      steps = [];
    if (companionParts && companionCheck.is(':checked')) {
      jobs.push({role: otherRole, p: companionParts});
    }
    // Every selected file must finish the native download step before the
    // first install step starts. A failed companion leaves both files in place.
    jobs.forEach(function(job) {
      steps.push({
        url: '../management/index.php?node=' + Common.node + '&sub=' + job.role,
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
          data: {msg: msg, buildroot: job.p.buildroot, tag_name: job.p.tag_name}
        });
      });
    });
    function finish() {
      busy = false;
      channel.prop('disabled', false);
      confirmDownloadBtn.prop('disabled', false);
      onSelect(table.rows({selected: true}));
    }
    (function run(i) {
      if (i >= steps.length) {
        finish();
        $.hideModal(downloadModal);
        return;
      }
      $.apiCall('post', steps[i].url, steps[i].data, function(err) {
        if (err) {
          finish();
          return;
        }
        run(i + 1);
      });
    })(0);
  });
})(jQuery);
