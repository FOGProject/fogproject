(function($) {
  var initrdData = {},
    downloadSelected = $('#download-send');
  downloadSelected.prop('disabled', true);
  Pace.track(function() {
    $.ajax({
      url: '../management/index.php?sub=getInitrds',
      type: 'get',
      cache: false,
      dataType: 'json',
      success: function(data, textStatus, jqXHR) {
        // The route answers with the releases under `data`, the same
        // envelope every list route uses. DataTables' `data` option takes
        // the rows themselves, so hand it the rows -- tolerating both
        // shapes, as the host list's group typeahead does.
        var rows = (data && data.data) ? data.data : data;
        function onSelect(selected) {
          var disabled = selected.count() == 0;
          downloadSelected.prop('disabled', disabled);
        };
        var downloadModal = $('#downloadModal'),
          confirmDownloadBtn = $('#confirmDownload'),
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
            order: [
              [0, 'desc']
            ],
            columns: [
              {data: 'tag_name'},
              // Version and arch stay beside the row's Download button on a
              // narrow screen: they say what the button downloads.
              {data: 'version', responsivePriority: 2},
              {data: 'arch', responsivePriority: 2},
              {data: 'type'},
              {data: 'date'},
              // Per-row Download (#2340). Highest responsive priority, so a
              // narrow screen collapses the other columns before this one.
              {
                data: null,
                orderable: false,
                searchable: false,
                className: 'fog-row-action',
                responsivePriority: 1,
                defaultContent: '<button type="button" '
                  + 'class="btn btn-primary btn-sm fog-row-download">'
                  + rowButtonLabel + '</button>'
              }
            ],
            rowId: 'download',
            buttons: [],
            rowGroup: {
              dataSrc: 'date'
            }
          });
        table.on('draw', function() {
          onSelect(table.rows({selected: true}));
        });
        var downloadurl,
          downloadparts,
          parts = {};
        // Open the confirm modal for one release. Both the button under the
        // table (the selected row) and each row's own button land here, so
        // the confirm and install flow is the same for both.
        function openDownload(row) {
          var rowData = row.data(),
            val;
          downloadurl = row.id();
          downloadparts = getQueryParams(downloadurl);
          parts = {
            node: downloadparts['node'],
            sub: downloadparts['sub'],
            url: downloadparts['file'],
            arch: downloadparts['arch'],
            buildroot: rowData.version,
            tag_name: rowData.tag_name
          };
          val = parts.arch == 32 ? 'init_32.xz' : (parts.arch == 'arm64' ? 'arm_init.cpio.gz' : 'init.xz');
          $('#initrd-name').prop('placeholder', val).prop('value', val);
          downloadModal.modal('show');
        }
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
          var dstName = $('#initrd-name').val(),
            opts = {
              install: 1,
              file: parts.url,
              dstName: dstName,
              buildroot: parts.buildroot,
              tag_name: parts.tag_name
            },
            fetchurl = '../management/index.php?node='
            + Common.node
            + '&sub='
            + parts.sub,
            dlurl = '../management/index.php?sub=initrdfetch';
          $.apiCall('post', fetchurl, opts, function(err) {
            if (err) {
              return;
            }
            $.apiCall('post', dlurl, {msg: 'dl', buildroot: opts.buildroot, tag_name: opts.tag_name}, function(err) {
              if (err) {
                return;
              }
              $.apiCall('post', dlurl, {msg: 'tftp', buildroot: opts.buildroot, tag_name: opts.tag_name}, function(err) {
                if (err) {
                  return;
                }
                downloadModal.modal('hide');
              });
            });
          });
        });
      },
      error: function(jqXHR, textStatus, errorThrown) {
        $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
      }
    });
  });
})(jQuery);
