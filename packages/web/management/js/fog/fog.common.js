/**
 * Renders a multicast session's client count as joined/expected.
 *
 * msClients is -1 or -2 until the first host checks in, which is a sentinel
 * meaning "nobody yet", not a count. Showing it raw made 0-of-30 and
 * 29-of-30 indistinguishable. msSessClients is 0 for sessions created
 * without an expected size, which have no total to count toward.
 */
function fogMulticastClients(joined, expected) {
  joined = parseInt(joined, 10);
  expected = parseInt(expected, 10);
  if (isNaN(joined) || joined < 0) {
    joined = 0;
  }
  if (isNaN(expected) || expected < 1) {
    return joined + ' / <span class="text-muted">&mdash;</span>';
  }
  return joined + ' / ' + expected;
}

/**
 * Builds one column's search control: a condition picker and a value box.
 *
 * The picker is a native <select> rather than a Bootstrap dropdown on
 * purpose. In scrolling mode DataTables moves the header into
 * div.dt-scroll-head, which clips its overflow -- a dropdown-menu opened in
 * there is cut off at the header's own height. A native select's popup is
 * drawn by the browser outside the document, so it cannot be clipped by any
 * ancestor.
 *
 * A date column gets type="date" so the browser supplies its own calendar;
 * that also means the value arrives as YYYY-MM-DD, which is exactly the whole
 * day the server's date conditions are written around.
 *
 * @param {number} index the column's DataTables index
 * @param {string} type  the server-derived type: string, num or date
 *
 * @return {jQuery} the control
 */
function fogColumnSearchControl(index, type) {
  var conditions = columnSearchConditions[type] || columnSearchConditions.string,
    // A plain flex row rather than Bootstrap's .input-group: the group's
    // joined-borders rules assume its children never wrap, and these have to
    // -- FOG's grids run from a 60px ID column to a wide name, and a control
    // that cannot wrap leaves the narrow ones with an unusably thin box.
    group = $('<div class="fog-colsearch"/>'),
    mode = $('<select class="form-select form-select-sm fog-colsearch-mode"/>'),
    box = $('<input class="form-control form-control-sm fog-colsearch-input"/>'),
    i;
  box.attr('type', type === 'date' ? 'date' : 'text');
  for (i = 0; i < conditions.length; i++) {
    mode.append(
      $('<option/>')
        .attr('value', conditions[i].v)
        .attr('title', conditions[i].t)
        .text(conditions[i].s)
    );
  }
  return group.attr('data-column', index).append(mode).append(box);
}

/**
 * Reads one control and pushes it into that column's DataTables search.
 *
 * The wire value is the condition, the separator, then what was typed. An
 * empty box clears the column instead of searching for nothing -- except for
 * the two conditions that HAVE no value ("is empty" / "is not empty"), where
 * the empty box is the whole point, so the box is disabled and the condition
 * alone is sent.
 *
 * @param {object} api   the DataTables API for the table
 * @param {jQuery} group one .fog-colsearch control
 *
 * @return {void}
 */
function fogColumnSearchApply(api, group) {
  var index = parseInt(group.attr('data-column'), 10),
    condition = group.find('select.fog-colsearch-mode').val(),
    box = group.find('input.fog-colsearch-input'),
    valueless = condition === 'null' || condition === '!null',
    wire;
  box.prop('disabled', valueless);
  if (valueless) {
    wire = condition + columnSearchSeparator;
  } else if (box.val() === '') {
    wire = '';
  } else {
    wire = condition + columnSearchSeparator + box.val();
  }
  if (api.column(index).search() !== wire) {
    api.column(index).search(wire).draw();
  }
}

/**
 * Clears every column search when the row is hidden.
 *
 * A filter you cannot see is indistinguishable from missing data, so hiding
 * the row has to mean unfiltering rather than merely concealing why the grid
 * is short. Redraws only if something was actually cleared.
 *
 * @param {object} api the DataTables API for the table
 *
 * @return {void}
 */
function fogColumnSearchSync(api) {
  var container = $(api.table().container()),
    cleared = false;
  if (container.hasClass('fog-colsearch-on')) {
    return;
  }
  container.find('div.fog-colsearch').each(function() {
    var group = $(this),
      index = parseInt(group.attr('data-column'), 10);
    group.find('input.fog-colsearch-input').val('').prop('disabled', false);
    group.find('select.fog-colsearch-mode').prop('selectedIndex', 0);
    if (api.column(index).search() !== '') {
      api.column(index).search('');
      cleared = true;
    }
  });
  if (cleared) {
    api.draw();
  }
}

/**
 * Repopulates the boxes from the searches the table is actually running.
 *
 * The row is rebuilt on every draw, so the DOM is not where a column search
 * lives -- DataTables' own column state is. Without this the boxes would go
 * blank the moment the first filtered response came back, while the grid
 * stayed filtered.
 *
 * @param {object} api the DataTables API for the table
 *
 * @return {void}
 */
function fogColumnSearchRestore(api) {
  $(api.table().container()).find('div.fog-colsearch').each(function() {
    var group = $(this),
      index = parseInt(group.attr('data-column'), 10),
      search = api.column(index).search(),
      parts;
    if (search === '') {
      return;
    }
    // Never write over the box being typed in: this runs when the response to
    // that very keystroke arrives.
    if (group.find(':focus').length) {
      return;
    }
    parts = search.split(columnSearchSeparator);
    if (parts.length < 2) {
      // Set by something other than this row -- a plain contains-anywhere
      // search, which is what column().search() has always meant.
      group.find('input.fog-colsearch-input').val(search);
      return;
    }
    group.find('select.fog-colsearch-mode').val(parts[0]);
    group
      .find('input.fog-colsearch-input')
      .val(parts[1])
      .prop('disabled', parts[0] === 'null' || parts[0] === '!null');
  });
}

/**
 * Builds, or rebuilds, the search row beneath a table's header.
 *
 * Cloned from the title row rather than generated from the column list: the
 * header only holds cells for VISIBLE columns, so cloning is what keeps the
 * boxes lined up with the columns they belong to without tracking visibility
 * separately. Rebuilt whenever that changes.
 *
 * Columns the server will not match on -- a checkbox, an action link, a
 * computed count, a value the emitter strips -- get an empty cell rather than
 * a box, for the same reason they are left out of the Filter panel: a control
 * that silently does nothing reads as the feature being broken.
 *
 * @param {object} api   the DataTables API for the table
 * @param {object} types the server's _searchtypes map
 *
 * @return {void}
 */
function fogColumnSearchRow(api, types) {
  var header = $(api.table().header()),
    title = header.find('tr').not('.fog-colsearch-row').first(),
    columns = api.settings()[0].aoColumns,
    existing = header.find('tr.fog-colsearch-row'),
    visible = [],
    signature,
    position,
    row;
  // Map each header cell to the column it is showing. With ColReorder on, a
  // column's index no longer says where its heading sits, so walking
  // columns(':visible') in index order pairs every box with the wrong column
  // the moment anything is dragged -- and the box then filters a column the
  // user is not looking at, silently.
  //
  // ':visIdx' resolves a DISPLAY position back to a column, accounting for
  // both hidden and reordered columns, so it is the right selector -- but it
  // is only right at the moment it is read. A saved layout's column order is
  // applied AFTER the first response, so a row built at xhr time and left
  // alone describes the pre-restore layout and every box filters a column its
  // heading does not belong to. That is why the rebuild below is bound to
  // init and draw as well as to the reorder event itself; the signature check
  // makes the extra passes free.
  for (position = 0; position < title.children().length; position++) {
    visible.push(api.column(position + ':visIdx').index());
  }
  signature = visible.join(',');
  // In scrolling mode DataTables keeps a second, sizing-only copy of the
  // header in the scroll body and clones the whole thead into it -- our row
  // included. That copy is collapsed to zero height, so it is invisible
  // rather than a doubled row, but it is still a live set of controls with
  // the same data-column values, reachable by keyboard and going stale the
  // moment anything is typed in the real one. Only the header the API points
  // at is ours; drop any other copy.
  $(api.table().container())
    .find('tr.fog-colsearch-row')
    .not(existing)
    .remove();
  // Rebuild only when the row is actually gone or now describes the wrong
  // columns. This runs on every response and on every width recalculation,
  // and replacing the row unconditionally would take the focus out of the box
  // the user is typing in the moment their own search came back.
  if (existing.length && existing.attr('data-columns') === signature) {
    fogColumnSearchFold(title, existing);
    return;
  }
  existing.remove();
  row = $('<tr class="fog-colsearch-row"/>').attr('data-columns', signature);
  title.children().each(function(position) {
    var cell = $('<th class="fog-colsearch-cell"/>'),
      index = visible[position],
      key = index === undefined ? null : columns[index].data,
      type = key !== null && key in types ? types[key] : false;
    if (type) {
      cell.append(fogColumnSearchControl(index, type));
    }
    row.append(cell);
  });
  fogColumnSearchFold(title, row);
  header.append(row);
}

/**
 * Hides the search boxes of the columns Responsive has folded away.
 *
 * Responsive hides a heading with display:none. It does not know this row, so
 * without this the boxes of the folded columns stay, as cells with no column:
 * a run of crushed boxes past the edge of the table (#3745).
 *
 * @param {jQuery} title the title row of the header
 * @param {jQuery} row   the search row, one cell for each title cell
 *
 * @return {void}
 */
function fogColumnSearchFold(title, row) {
  var cells = row.children();
  title.children().each(function(position) {
    cells.eq(position).css('display', this.style.display);
  });
}

/**
 * Lays a paged grid out again after its search row was shown or hidden.
 *
 * The boxes are wider than many columns, and the columns carry fixed widths
 * from the layout before. A scrolling grid needs nothing here: its header
 * keeps the widths of its body.
 *
 * @param {object} dt the DataTables API for the table
 *
 * @return {void}
 */
function fogColumnSearchLayout(dt) {
  var node = dt.table().node();
  // A grid in a hidden tab measures zero. The shown.bs.tab pass sizes it.
  if (dt.init().scroller || !node.offsetWidth) {
    return;
  }
  fogReleaseColWidths(node);
  dt.columns.adjust();
}

/**
 * Where the REST API lives, from the hidden input the page shell emits.
 *
 * Derived server-side from FOG_WEB_ROOT rather than assumed to be '/fog/',
 * which the installer's -W/--webroot can change.
 *
 * @return {string} the API base path, with a trailing slash
 */
function fogApiBase() {
  return $('#apiBase').val() || '/fog/';
}

/**
 * The preference key a table's saved state is stored under.
 *
 * Namespaced so that preferences added later cannot collide with a grid's,
 * and keyed on the table's DOM id -- which is what distinguishes the host
 * list from the image list, since every FOG grid is built by the same helper.
 *
 * @param {object} settings the DataTables settings object
 *
 * @return {string} the key, or '' when the table has no id to key on
 */
function fogStateKey(settings) {
  var id = settings.sTableId || '';
  // Read from the URL directly rather than from $_GET, which is populated
  // during page init and so may not be ready when a table is built. Getting
  // that wrong is not a crash -- it is every page silently sharing one key,
  // which is exactly the collision this function exists to prevent.
  var params = new URLSearchParams(window.location.search);
  var node = params.get('node') || '';
  var sub = params.get('sub') || '';
  if (!id) {
    return '';
  }
  // The id alone is not enough: FOG builds most grids as `#dataTable`, so
  // the host list and the image list would share one saved layout and each
  // would load the other's column widths. The page the table is on is what
  // actually identifies it.
  return 'dt.' + node + '.' + sub + '.' + id;
}

/**
 * Strips the parts of a DataTables state that must not be restored.
 *
 * Column ORDER, VISIBILITY, page length and sort are preferences: they say
 * how you like to look at the list. A SEARCH is a question you asked once,
 * and restoring one silently is the same failure the Column search toggle
 * avoids by clearing when it closes -- you open Hosts, see 3 of 86, and
 * nothing on screen says why. So the searches are dropped on the way out
 * rather than on the way in, which also keeps them out of the stored value
 * entirely: a filter someone typed is not something to persist server-side
 * on their behalf.
 *
 * A SELECTION is the same thing with teeth. DataTables Select registers its
 * own stateSaveParams handler that writes `select.rows` -- the row ids -- into
 * every save, and a matching stateLoadParams that re-selects them and calls
 * state.save() again. Nothing here asked for that and nothing here reads it.
 * Left in, three hosts ticked on Friday come back ticked on Monday, from
 * whichever machine you next sign in on, because this store is server-side and
 * lasts a year. Every bulk action on the page reads rows({selected: true}), so
 * what is restored is not a view of the list -- it is a loaded gun pointed at
 * rows the person in front of it did not choose, sitting somewhere down an
 * 86-row virtual scroll where they cannot see it.
 *
 * Verified on the lab server before this was written: selecting three hosts
 * POSTed `select: {rows: ["#211","#48","#49"], ...}` to
 * system/userpref/dt.host.list.dataTable, and the next load came up with three
 * rows selected and their checkboxes ticked.
 *
 * Select's restore is guarded on `void 0 !== l.select`, so dropping the key
 * makes it a clean no-op rather than an error -- and skips the extra
 * state.save() it fires on every page load.
 *
 * @param {object} state the state DataTables wants saved
 *
 * @return {object} a copy safe to store
 */
function fogOrderKeys(settings, order) {
  var columns = settings.aoColumns,
    keys = [],
    key,
    i;
  for (i = 0; i < (order || []).length; i++) {
    key = fogColName(columns[order[i][0]]);
    if (key) {
      keys.push([key, order[i][1]]);
    }
  }
  return keys;
}
/**
 * What a saved layout calls a column: its `data` key, or its `name` in a table
 * that takes its rows from the HTML, where `data` is not a string.
 *
 * @param {object} column a column of settings.aoColumns, or undefined
 *
 * @return {*} the key, or a falsy value when the column has none
 */
function fogColName(column) {
  if (!column || typeof column.data === 'string') {
    return column && column.data;
  }
  return column.name || column.data;
}
/**
 * Puts the sort back on the column it was saved against.
 *
 * A no-op unless the restored sort actually names a different column than
 * the one saved, which is only the case when the columns have been reordered
 * -- so the common visit costs nothing, and the redraw (a request, on a
 * server-side table) happens only where the alternative is a table sorted by
 * the wrong column.
 */
function fogApplyOrder(api) {
  var loaded = api.state.loaded(),
    columns = api.settings()[0].aoColumns,
    wanted = [],
    lookup = {},
    i;
  if (!loaded || !loaded.fogOrder || !loaded.fogOrder.length) {
    return;
  }
  for (i = 0; i < columns.length; i++) {
    lookup[fogColName(columns[i])] = i;
  }
  for (i = 0; i < loaded.fogOrder.length; i++) {
    if (loaded.fogOrder[i][0] in lookup) {
      wanted.push([lookup[loaded.fogOrder[i][0]], loaded.fogOrder[i][1]]);
    }
  }
  if (!wanted.length || JSON.stringify(wanted) === JSON.stringify(api.order())) {
    return;
  }
  api.order(wanted).draw(false);
}
function fogStripVolatileState(state) {
  var copy = $.extend(true, {}, state), i;
  delete copy.search;
  delete copy.searchBuilder;
  delete copy.select;
  for (i = 0; i < (copy.columns || []).length; i++) {
    delete copy.columns[i].search;
  }
  // `time` is deliberately KEPT. DataTables will not apply a state that has
  // no timestamp -- _fnImplementState opens with `if (state && state.time)`
  // and silently drops it otherwise -- and it is also what stateDuration
  // measures against, which is the escape hatch that lets a bad saved layout
  // age out instead of following someone forever. Stripping it made every
  // saved layout unrestorable, with nothing logged and no error: the table
  // simply came up in its default arrangement every time.
  return copy;
}

/**
 * Turns a grid's Description column into a row tooltip.
 *
 * A description is prose ABOUT the whole record, not a value to line up
 * against the other columns. It is routinely longer than everything else on
 * the row put together, so as a column it either dictates the table's widths
 * or is clipped to an ellipsis that says nothing -- and it does that on every
 * grid that carries one, which is why the rule lives here rather than being
 * decided page by page. A page writes `{data: 'description'}` and gets the
 * same treatment whichever list it is.
 *
 * HIDDEN, NOT DROPPED, and the difference matters. The column still rides the
 * request, so the global search box and the Filter button still match on a
 * description -- FOGManagerController::filter() resolves each searchable
 * column out of `request.columns`, which carries invisible columns too, so
 * removing it would have quietly taken description search with it. It is kept
 * out of the Column Visibility picker (`noVis`) because "sometimes a column,
 * sometimes a tooltip" is a worse answer than either one.
 *
 * @param {Array} columns the DataTables column list, modified in place
 *
 * @return {Array} indexes of the description columns, for the state fix-up
 */
function fogDescriptionColumns(columns) {
  var found = [],
    col,
    i;
  for (i = 0; i < (columns || []).length; i++) {
    col = columns[i];
    if (!col || col.data !== 'description') {
      continue;
    }
    // Opted out: see fogKeptDescriptionColumns().
    if (col.fogKeepColumn === true) {
      continue;
    }
    col.visible = false;
    col.className = (col.className ? col.className + ' ' : '') + 'noVis';
    found.push(i);
  }
  return found;
}

/**
 * Forces Description hidden in a state saved before it became a tooltip.
 *
 * Column visibility is part of the saved state and the state wins over the
 * column definition, so without this every user who has ever loaded one of
 * these grids would keep the column they already have and see no change at
 * all -- the feature would look like it had not shipped. Only the visible
 * flag is touched; the rest of their layout is theirs.
 *
 * @param {Array}  indexes the description columns, from fogDescriptionColumns
 * @param {object} state   the state about to be handed to DataTables
 *
 * @return {object} the same state
 */
function fogHideDescriptionState(indexes, state) {
  var i;
  if (!state || !state.columns) {
    return state;
  }
  for (i = 0; i < indexes.length; i++) {
    if (state.columns[indexes[i]]) {
      state.columns[indexes[i]].visible = false;
    }
  }
  return state;
}

/**
 * The description columns a page keeps as real columns.
 *
 * The tooltip rule above is for a description that is prose about the
 * record. Some grids carry a short label under the same field name -- the
 * host MAC Address tab's per-MAC description ("Dock NIC") -- and there the
 * label IS a value to line up against the others. Such a column sets
 * `fogKeepColumn: true` and fogDescriptionColumns() leaves it alone.
 *
 * @param {Array} columns the DataTables column list
 *
 * @return {Array} indexes of the kept description columns
 */
function fogKeptDescriptionColumns(columns) {
  var found = [],
    i;
  for (i = 0; i < (columns || []).length; i++) {
    if (columns[i] && columns[i].data === 'description' &&
      columns[i].fogKeepColumn === true
    ) {
      found.push(i);
    }
  }
  return found;
}

/**
 * Forces a kept description column visible in a saved state.
 *
 * The mirror of fogHideDescriptionState(): a layout saved while the tooltip
 * rule hid the column stores it as hidden, and the state wins over the
 * column definition, so without this the column would stay hidden for every
 * user who loaded the grid before it was kept.
 *
 * @param {Array}  indexes the kept columns, from fogKeptDescriptionColumns
 * @param {object} state   the state about to be handed to DataTables
 *
 * @return {object} the same state
 */
function fogShowKeptDescriptionState(indexes, state) {
  var i;
  if (!state || !state.columns) {
    return state;
  }
  for (i = 0; i < indexes.length; i++) {
    if (state.columns[indexes[i]]) {
      state.columns[indexes[i]].visible = true;
    }
  }
  return state;
}

var fogPrefInFlight = {},
  fogPrefPending = {},
  // What runs once no write is in flight. See fogPrefSettled().
  fogPrefWaiting = [],
  // True from the first reset in the Preferences dialog until the page loads
  // again: the tables that are open must not store their old layout (#3975).
  fogLayoutsReset = false;

/**
 * Where the API reads, stores and deletes one preference.
 *
 * A slash stays a slash: Apache refuses %2F in a path, and the route matches
 * a slash.
 *
 * @param {string} key the preference key
 *
 * @return {string} the URL
 */
function fogPrefUrl(key) {
  return fogApiBase() + 'system/userpref/' + encodeURIComponent(key).replace(/%2F/g, '/');
}

/**
 * Sends one write of a preference, or holds it while another is in flight.
 *
 * @param {string}   type  POST to store, DELETE to delete
 * @param {string}   key   the preference key
 * @param {string}   value the value to store
 * @param {function} cb    optional callback, receives an error or null
 *
 * @return {void}
 */
function fogPrefSend(type, key, value, cb) {
  if (fogLayoutsReset && type === 'POST' && key.indexOf('dt.') === 0) {
    if (cb) { cb(null); }
    return;
  }
  // AT MOST ONE WRITE PER KEY IN FLIGHT, and the newest value wins.
  //
  // One user gesture routinely produces SEVERAL saves of the same key: a grid
  // writes its whole state on every column-sizing pass and every redraw, and
  // DataTables fires those itself while a column is being resized. Sent
  // concurrently they are answered in whatever order the server finishes
  // them, and the row keeps whichever ANSWERS last rather than whichever was
  // SENT last.
  //
  // Measured on the lab, one double-click-to-fit on the host list:
  //
  //     send 1012   send 1012   send 1522
  //       ok 1012     ok 1522     ok 1012
  //
  // -- the stale write answered last, so the page showed the fitted layout
  // while the server kept the old one, and the next page load undid the fit.
  // It reads exactly like the layout being ignored, which is why it is worth
  // the queue: the write succeeded, twice, with the wrong value.
  //
  // So while a key's write is in flight, later values for it are held rather
  // than sent, and only the newest is sent when that one completes. Anything
  // superseded in between is dropped -- it was never going to be the final
  // answer. Per KEY, not globally: two different preferences have no ordering
  // relationship and must not wait on each other.
  //
  // A delete goes through the same queue (#3975): it waits for the write in
  // flight, or that write would answer last and bring the row back.
  if (fogPrefInFlight[key]) {
    // Callbacks accumulate rather than replace. A caller that passed one is
    // waiting to hear what happened, and dropping its callback with its value
    // would leave it waiting forever; they are all told the outcome of the
    // write that actually lands, which is the one whose value stuck.
    fogPrefPending[key] = {
      type: type,
      value: value,
      cbs: (fogPrefPending[key] ? fogPrefPending[key].cbs : []).concat(cb ? [cb] : [])
    };
    return;
  }
  fogPrefInFlight[key] = true;
  $.ajax({
    url: fogPrefUrl(key),
    type: type,
    contentType: 'application/json',
    data: type === 'POST' ? JSON.stringify({ value: value }) : undefined,
    global: false,
    // Its own beforeSend keeps the write out of $.xhrPool, so a click on a
    // link right after the choice does not abort it.
    beforeSend: function() {},
    success: function() { if (cb) { cb(null); } },
    error: function(xhr) { if (cb) { cb(xhr); } },
    // complete, not success: a failed write must release the key too, or one
    // error would wedge that preference for the rest of the page's life.
    complete: function() {
      delete fogPrefInFlight[key];
      var next = fogPrefPending[key];
      if (next) {
        delete fogPrefPending[key];
        fogPrefSend(next.type, key, next.value, function(err) {
          for (var i = 0; i < next.cbs.length; i++) {
            next.cbs[i](err);
          }
        });
      }
      if (!Object.keys(fogPrefInFlight).length) {
        fogPrefWaiting.splice(0).forEach(function(run) { run(); });
      }
    }
  });
}

/**
 * Runs a function when no write of a preference is in flight.
 *
 * @param {function} cb the function
 *
 * @return {void}
 */
function fogPrefSettled(cb) {
  if (Object.keys(fogPrefInFlight).length) {
    fogPrefWaiting.push(cb);
    return;
  }
  cb();
}

/**
 * Stores one preference for the signed-in user.
 *
 * Deliberately not $.apiCall: that raises a toast on every response, and
 * these fire on every column drag and every sort. A failure is not worth
 * interrupting anybody over either: the worst case is that one change of a
 * layout is lost at the next load.
 *
 * @param {string}   key   the preference key
 * @param {string}   value the value to store
 * @param {function} cb    optional callback, receives an error or null
 *
 * @return {void}
 */
function fogPrefStore(key, value, cb) {
  fogPrefSend('POST', key, value, cb);
}

/**
 * Deletes one preference of the signed-in user, and its copy in this browser.
 *
 * @param {string}   key the preference key
 * @param {function} cb  receives an error or null
 *
 * @return {void}
 */
function fogPrefDelete(key, cb) {
  fogPrefSend('DELETE', key, '', function(err) {
    if (!err) {
      try {
        window.localStorage.removeItem(key);
      } catch (e) {}
    }
    cb(err);
  });
}

/**
 * Reads one preference for the signed-in user.
 *
 * @param {string}   key the preference key
 * @param {function} cb  receives (error, value)
 *
 * @return {void}
 */
function fogPrefFetch(key, cb) {
  $.ajax({
    url: fogPrefUrl(key),
    type: 'GET',
    global: false,
    success: function(data) { cb(null, (data && data.value) || ''); },
    error: function(xhr) { cb(xhr, ''); }
  });
}

/**
 * The preference key for one of a grid's affordances.
 *
 * Namespaced under the grid's own layout key so two tables cannot collide,
 * and suffixed so an affordance cannot collide with the layout itself.
 *
 * @param {object} dt   the DataTables API for the table
 * @param {string} name the affordance
 *
 * @return {string} the key, or '' when the table has no id to key on
 */
function fogAffordanceKey(dt, name) {
  var base = fogStateKey(dt.settings()[0]);
  return base ? base + '.' + name : '';
}

/**
 * Remembers whether one of a grid's affordances is showing.
 *
 * Deliberately a BOOLEAN and never a filter term. Restoring "the search row
 * is open" shows an empty row; restoring what was typed in it would show a
 * short grid with no visible reason, which is the failure the layout state
 * avoids by stripping searches entirely.
 *
 * @param {object}  dt   the DataTables API for the table
 * @param {string}  name the affordance
 * @param {boolean} on   whether it is showing
 *
 * @return {void}
 */
function fogAffordanceStore(dt, name, on) {
  var key = fogAffordanceKey(dt, name);
  if (!key) {
    return;
  }
  // An empty value clears the preference, so "off" leaves no row behind --
  // the same convention the rest of the store uses for "no opinion".
  fogPrefStore(key, on ? '1' : '');
}

/**
 * Reads one affordance back and applies it.
 *
 * @param {object}   dt    the DataTables API for the table
 * @param {string}   name  the affordance
 * @param {function} apply receives true when it was left showing
 *
 * @return {void}
 */
function fogAffordanceRestore(dt, name, apply) {
  var key = fogAffordanceKey(dt, name);
  if (!key) {
    return;
  }
  fogPrefFetch(key, function(err, value) {
    if (!err && value === '1') {
      apply();
    }
  });
}

/**
 * Display-timezone picker in the navbar.
 *
 * Reads and writes the same preference store the grid layouts use, so a chosen
 * zone follows the user to any browser. Bound once, on the shell's modal --
 * the shell is not re-rendered by AJAX navigation, so there is nothing to
 * rebind on a page change.
 *
 * Saving reloads. Dates are rendered SERVER-side (grids included, see
 * FOGManagerController::displayDates), so nothing already on the page can be
 * relabeled in place -- and a picker that appeared to do nothing until the
 * next navigation would read as broken.
 */
function fogBindTimezonePicker() {
  // #prefsModal, not #tzModal: the timezone picker now shares the preferences
  // dialog with the theme choices. Missing this rename is a silent failure --
  // the dialog still opens and the select still renders, it just never loads
  // the stored value and Save does nothing.
  var modal = document.getElementById('prefsModal');
  if (!modal) {
    return;
  }
  $(modal).on('show.bs.modal', function() {
    // Read on open rather than at page load: this is one request per use of a
    // control almost nobody opens, against one on every single page view.
    fogPrefFetch('display.timezone', function(err, value) {
      $('#tzSelect').val(err ? '' : (value || ''));
    });
    fogPrefFetch('display.language', function(err, value) {
      $('#langSelect').val(err ? '' : (value || ''));
    });
    fogPrefFetch('display.timeformat', function(err, value) {
      $('#timeFormatSelect').val(err ? '' : (value || ''));
    });
  });
  // One Save for both selects. The language is stored first: the server
  // also puts it into the session, so the reload is already in it.
  $('#tzSave').on('click', function() {
    var language = $('#langSelect').val() || '';
    var chosen = $('#tzSelect').val() || '';
    var timeFormat = $('#timeFormatSelect').val() || '';
    var button = $(this);
    button.prop('disabled', true);
    function failed(storeErr) {
      button.prop('disabled', false);
      // notifyFromAPI, not notify: $.notify takes (title, body, type),
      // and the object-and-options form this used to pass is a different
      // library's signature -- it rendered "[object Object]" as the title.
      // notifyFromAPI is also the better answer here because it surfaces
      // the reason the server actually gave.
      $.notifyFromAPI(storeErr.responseJSON, storeErr);
    }
    // An empty value clears the preference, which is exactly what "server
    // default" means -- the store deletes the row rather than holding an
    // empty string, so nothing has to know the default's name.
    fogPrefStore('display.language', language, function(langErr) {
      if (langErr) {
        failed(langErr);
        return;
      }
      fogPrefStore('display.timezone', chosen, function(storeErr) {
        if (storeErr) {
          failed(storeErr);
          return;
        }
        fogPrefStore('display.timeformat', timeFormat, function(fmtErr) {
          if (fmtErr) {
            failed(fmtErr);
            return;
          }
          window.location.reload();
        });
      });
    });
  });
}

// Bound the way theme.js binds its own shell control: the navbar is emitted
// once by the page shell and AJAX navigation replaces only the content area,
// so this runs once and stays wired.
if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', fogBindTimezonePicker);
} else {
  fogBindTimezonePicker();
}

/**
 * Starts a file download by POSTing `body` (a URLSearchParams) to `action`.
 *
 * A POST, not a navigation, because the DataTables request rides in the
 * body. On a GET it rides on the URL, and a wide grid such as hosts makes
 * that URL longer than the web server accepts (GH-1861: Apache answers 414).
 *
 * Submitted through the native form.submit(), which fires no submit event.
 * That is deliberate on both sides: disableFormDefaults() preventDefaults
 * every form on the page, and bootstrap-csrf.js hangs the _csrf field off
 * that same event -- so the token is appended here by hand rather than
 * relying on a listener that is deliberately not going to run.
 */
function fogPostDownload(action, body) {
  var meta = document.querySelector('meta[name="csrf-token"]');
  body.append('_csrf', meta ? meta.getAttribute('content') || '' : '');

  var form = document.createElement('form');
  form.method = 'post';
  form.action = action;
  body.forEach(function(value, key) {
    var input = document.createElement('input');
    input.type = 'hidden';
    input.name = key;
    input.value = value;
    form.appendChild(input);
  });
  document.body.appendChild(form);
  form.submit();
  document.body.removeChild(form);
}

/**
 * Runs the full server-side export for the "CSV (All)" and "JSON (All)"
 * buttons. Replays the table's current DataTables request (active search +
 * sort) but with no row limit, so the exportAll endpoint streams EVERY
 * matching record -- not just the rows the browser currently holds.
 *
 * CSV sends exactly the request it always has; only JSON adds "format".
 *
 * @param {object} dt     the DataTables API instance
 * @param {string} format 'csv' or 'json'
 */
function fogExportAll(dt, format) {
  var body = new URLSearchParams($.param(dt.ajax.params() || {}));
  body.set('start', '0');
  body.set('length', '-1');
  if (format === 'json') {
    body.set('format', 'json');
  }
  // Page-specific options from FOGPage::exportOptions(), such as the
  // user export's "Include password hashes". Sent only when ticked.
  $('input.fog-export-option:checked').each(function() {
    body.set(this.name, this.value);
  });
  fogPostDownload(
    '../management/index.php?node='
      + encodeURIComponent(Common.node)
      + '&sub=exportAll',
    body
  );
}

/**
 * A cell a spreadsheet will not run as a formula: the browser twin of
 * FOGPage::csvFormulaSafe(). A value that starts with = + - @ tab or CR gets
 * a leading single quote; a plain negative number is left alone. Host names,
 * disk models and serials are partly client-supplied, so the grid's own Copy
 * and CSV buttons need the same guard as the report export. Import never
 * reads these files; the import source is the server's "CSV (All)", which
 * stays unquoted so it round-trips.
 *
 * @param {*} value the cell text, already stripped of markup
 *
 * @return {*}
 */
function fogCsvFormulaSafe(value) {
  if (typeof value !== 'string' || !/^[=+\-@\t\r]/.test(value)) {
    return value;
  }
  // A plain negative number, written in digits: the same values PHP's
  // is_numeric() accepts, so "-Infinity" is quoted on both sides.
  if (/^-(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/.test(value)) {
    return value;
  }
  return "'" + value;
}

// exportOptions for the client-side Copy and CSV buttons. customizeData runs
// after DataTables has stripped each cell's markup, so the guard sees the
// text that is written out. The Excel button needs none: it stores every
// cell as a text string, which a spreadsheet never runs.
var fogFormulaSafeExport = {
  customizeData: function(data) {
    data.body = data.body.map(function(row) {
      return row.map(fogCsvFormulaSafe);
    });
  }
};

// The Excel file name of an export page: the browser title, with the page's own
// part replaced by data-export-file. Elsewhere '*', the DataTables default,
// which is the browser title.
function fogExcelFilename() {
  var name = $('[data-export-file]').attr('data-export-file');
  if (!name) {
    return '*';
  }
  return document.title.replace(/^.*?(?= \| |$)/, function() {
    return name;
  });
}

/**
 * Shows a new name in the page heading and in the browser tab.
 *
 * The tab title holds the heading's text with more around it, for example
 * " | FOG Project". Only the heading's part changes. The browser squeezes the
 * spaces of document.title, so the heading is compared in the same form. The
 * replacements are functions: "$&" in a name is text.
 */
function fogRenameTitle(oldName, newName) {
  var heading = $('#pageTitle'),
    before = heading.text(),
    after = before.replace(': ' + oldName, function() {
      return ': ' + newName;
    });
  document.title = document.title.replace(before.trim().replace(/\s+/g, ' '), function() {
    return after;
  });
  heading.text(after);
}

/**
 * The toolbar's Refresh: one request for each click.
 *
 * On a server-side grid every draw is a request, so emptying it first sent
 * two (#3744). Any other grid is emptied and then loaded again, which the
 * Agent Activity page depends on.
 *
 * @param {Object} dt the DataTables API of the grid.
 */
function fogRefreshGrid(dt) {
  if (!dt.page.info().serverSide) {
    dt.clear().draw();
  }
  dt.ajax.reload();
}

var deleteConfirmModal,
  deleteConfirmButton,
  deleteLang,
  // Per-column filtering, on every table that carries a button toolbar.
  //
  // DataTables' SearchBuilder: a popover of rules, each one column + one
  // condition + a value, combined with AND/OR and nestable into groups. The
  // conditions offered depend on what the column IS -- a datetime column gets
  // before/after/between/on with a calendar, a number gets the comparisons, a
  // string gets contains/starts/ends -- which is the whole reason for using it
  // over a row of text boxes. What the column is comes from the server, in the
  // payload's _searchtypes; see the xhr handler in registerTable().
  //
  // Reused by reference across every table. Buttons clones a button's config
  // per table before calling init(), which matters here because SearchBuilder
  // stores its instance ON that config -- without the clone, the last table
  // built would own everyone's filter panel.
  searchBuilderButton = {
    extend: 'searchBuilder',
    config: {
      i18n: {
        button: {
          0: '<i class="fas fa-filter"></i> Filter',
          _: '<i class="fas fa-filter"></i> Filter (%d)'
        }
      }
    }
  },
  // Per-column boxes in a second header row, as an alternative front end to
  // the same filtering. Both controls end up in the same server code path --
  // the box sends its condition inline, and FOGManagerController::filter()
  // hands it to the same criterion builder a Filter-panel rule goes through
  // -- so there is one set of guards, one escaping rule and one piece of
  // whole-day date arithmetic, not two. They stack: a box and a panel rule
  // are ANDed, which is why the row does not try to stay in sync with the
  // panel's state. There is nothing to sync.
  //
  // The condition each column offers comes from what the column IS, exactly
  // as the panel's does, and the vocabularies below mirror
  // FOGManagerController::$_sbConditions. The server re-validates every one
  // against the column's real SQL type, so this list is a convenience, never
  // a trust boundary.
  //
  // Labels are terse because they sit in a select inside a header cell; the
  // readable form is the option's title, which the browser shows on hover.
  columnSearchConditions = {
    string: [
      { v: 'contains', s: 'has', t: 'contains' },
      { v: '=', s: 'is', t: 'is exactly' },
      { v: 'starts', s: 'a…', t: 'starts with' },
      { v: 'ends', s: '…z', t: 'ends with' },
      { v: '!contains', s: '!has', t: 'does not contain' },
      { v: '!=', s: 'is not', t: 'is not' },
      { v: 'null', s: 'empty', t: 'is empty' },
      { v: '!null', s: 'set', t: 'is not empty' }
    ],
    num: [
      { v: '=', s: '=', t: 'equals' },
      { v: '!=', s: '\u2260', t: 'does not equal' },
      { v: '>', s: '>', t: 'greater than' },
      { v: '>=', s: '\u2265', t: 'at least' },
      { v: '<', s: '<', t: 'less than' },
      { v: '<=', s: '\u2264', t: 'at most' },
      { v: 'null', s: 'empty', t: 'is empty' },
      { v: '!null', s: 'set', t: 'is not empty' }
    ],
    date: [
      { v: '=', s: 'on', t: 'on that day' },
      { v: '>', s: 'after', t: 'after that day' },
      { v: '<', s: 'before', t: 'before that day' },
      { v: '!=', s: 'not on', t: 'not on that day' },
      { v: 'null', s: 'never', t: 'never set' },
      { v: '!null', s: 'set', t: 'is set' }
    ]
  },
  // Separates the condition from its value on the wire. Matches
  // FOGManagerController::COLUMN_SEARCH_SEPARATOR. The ASCII unit separator
  // cannot be typed into a box, so a value a user really entered can never be
  // mistaken for this form; a box with no separator in it keeps DataTables'
  // historical contains-anywhere meaning, which is what every other caller of
  // column().search() in FOG relies on.
  columnSearchSeparator = '\u001f',
  // Starts disabled and is enabled once the first response proves the server
  // can type the columns -- a client-side table sends no _searchtypes, and a
  // row of boxes that filtered on nothing but "contains" would be a different
  // feature wearing the same clothes.
  columnSearchButton = {
    name: 'colsearch',
    enabled: false,
    text: '<i class="fas fa-magnifying-glass-chart"></i> Column search',
    action: function(e, dt) {
      var on = $(dt.table().container())
        .toggleClass('fog-colsearch-on')
        .hasClass('fog-colsearch-on');
      fogColumnSearchSync(dt);
      fogColumnSearchLayout(dt);
      // WHETHER THE ROW IS SHOWN, never what is typed in it. The row is an
      // affordance -- "I like filtering from the headers" -- and remembering
      // that is not the same as remembering a question somebody asked once.
      // The terms are still cleared when the row closes, and still stripped
      // from the saved layout; see fogStripVolatileState().
      fogAffordanceStore(dt, 'searchrow', on);
    }
  },
  // Named, saved filters. A separate control from the Filter panel next to
  // it: that one BUILDS a filter, this one remembers the ones worth keeping
  // and hands them out. Everything about it lives in fog.filters.js -- the
  // toolbar only needs to know how to open it.
  savedFiltersButton = {
    name: 'savedfilters',
    text: '<i class="far fa-bookmark"></i> Saved filters',
    action: function(e, dt) {
      if (window.fogSavedFilters) {
        window.fogSavedFilters.open(dt);
      }
    }
  },
  // Groups the list by a column (#4303): the choices of the header menu, for
  // a touch screen. registerTable() drops it from a list that cannot group.
  groupByButton = {
    name: 'fogGroup',
    text: '<i class="fas fa-layer-group"></i> Group by',
    action: function(e, dt, node) {
      fogGroupToolbarMenu(dt, node[0]);
    }
  },
  exportButtons = [
    {
      extend: 'copy',
      text: '<i class="fas fa-copy"></i> Copy',
      exportOptions: fogFormulaSafeExport
    },
    {
      text: '<i class="far fa-file-excel"></i> CSV (All)',
      // Full server-side export. Replays the table's current DataTables
      // request (active search + sort) but with no row limit, so the
      // exportAll endpoint streams EVERY matching record as CSV -- not just
      // the rows the browser currently holds. The header row it emits is the
      // friendly column keys, which import auto-detects.
      action: function(e, dt, node, config) {
        fogExportAll(dt, 'csv');
      }
    },
    {
      text: '<i class="far fa-file-code"></i> JSON (All)',
      // The same full export as CSV (All), as a JSON document. The server
      // reads "format" to pick the output; import reads either file.
      action: function(e, dt, node, config) {
        fogExportAll(dt, 'json');
      }
    },
    {
      extend: 'excel',
      text: '<i class="far fa-file-excel"></i> Excel',
      filename: fogExcelFilename
    },
    {
      extend: 'print',
      text: '<i class="fas fa-print"></i> Print'
    },
    searchBuilderButton,
    savedFiltersButton,
    columnSearchButton,
    {
      extend: 'colvis',
      // Skips columns the grid hides on purpose rather than as a default --
      // today that is Description, which is a row tooltip everywhere (see
      // fogDescriptionColumns) and is not a column anyone should be able to
      // turn back on from here.
      columns: ':not(.noVis)',
      text: '<i class="fas fa-table-columns"></i> Column Visibility'
    },
    groupByButton,
    {
      text: '<i class="fas fa-arrows-rotate"></i> Refresh',
      action: function(e, dt, node, config) {
        fogRefreshGrid(dt);
      }
    }
  ],
  // Toolbar for report tables. Same as exportButtons minus the "CSV (All)"
  // full-export action -- reports are a read-only view, not an import source,
  // so the standard client-side CSV button is all they need.
  reportButtons = [
    {
      extend: 'copy',
      text: '<i class="fas fa-copy"></i> Copy',
      exportOptions: fogFormulaSafeExport
    },
    {
      extend: 'csv',
      text: '<i class="far fa-file-excel"></i> CSV',
      exportOptions: fogFormulaSafeExport
    },
    {
      extend: 'excel',
      text: '<i class="far fa-file-excel"></i> Excel'
    },
    {
      extend: 'print',
      text: '<i class="fas fa-print"></i> Print'
    },
    searchBuilderButton,
    savedFiltersButton,
    columnSearchButton,
    {
      extend: 'colvis',
      // Skips columns the grid hides on purpose rather than as a default --
      // today that is Description, which is a row tooltip everywhere (see
      // fogDescriptionColumns) and is not a column anyone should be able to
      // turn back on from here.
      columns: ':not(.noVis)',
      text: '<i class="fas fa-table-columns"></i> Column Visibility'
    },
    groupByButton,
    {
      text: '<i class="fas fa-arrows-rotate"></i> Refresh',
      action: function(e, dt, node, config) {
        fogRefreshGrid(dt);
      }
    }
  ],
  // Full export for a report table. Same role as the "CSV (All)" button on
  // the management export screen, and named identically because it solves the
  // identical problem: the DataTables export buttons beside it can only see
  // rows the browser is holding, which on a serverSide report is ONE PAGE.
  // Clicking CSV on a report with fifty thousand rows behind it produced a
  // file of twenty-five that looked exactly like a complete one.
  //
  // POSTED rather than navigated to, and that is the point. Route::listem()
  // reads its DataTables request -- search, sort, columns -- from php://input
  // and from nothing else, so a GET export carries an empty body and would
  // quietly ignore the search box. Posting the grid's own dt.ajax.params()
  // means the server answers the identical question it answers for the grid,
  // with length forced to -1 (bounded by MAX_ROWS server side, and the file
  // name says so when it bites). fogPostDownload() does the posting.
  reportCsvAllButton = {
    text: '<i class="far fa-file-excel"></i> CSV (All)',
    titleAttr: 'Export every row this report returns, not just this page',
    action: function(e, dt, node, config) {
      // The window (start/end/sources[]) rides on the page URL and the
      // report reads it from there, so it stays on the action's query
      // string; only the three that address the endpoint are restated.
      var params = new URLSearchParams(window.location.search);
      params.set('node', 'report');
      params.set('sub', 'exportAll');
      params.set('f', Common.f);

      var body = new URLSearchParams($.param(dt.ajax.params() || {}));
      body.set('start', '0');
      body.set('length', '-1');
      // The columns as the user has them: colvis choices and order carry
      // into the file, with the on-screen heading as the CSV heading.
      dt.columns(':visible').every(function() {
        body.append('cols[]', this.dataSrc());
        body.append('heads[]', $(this.header()).text().trim());
      });
      fogPostDownload('../management/index.php?' + params.toString(), body);
    }
  },
  // The report toolbar with the full export folded in beside the plain CSV,
  // so the pair reads as "what I am looking at" and "all of it".
  //
  // Placed by FINDING the csv button rather than at a fixed index, so
  // reordering reportButtons cannot silently move this somewhere that reads
  // as unrelated to it.
  //
  // A SEPARATE ARRAY, not an addition to reportButtons, because that one is
  // also worn by the audit and activity grids -- which are their own nodes,
  // have no `f`, and are not reports. registerReportTable() (plugin reports)
  // keeps the plain toolbar too: a plugin report that has not implemented
  // reportRows() would answer this button with an empty file, and a button
  // that silently produces nothing is the bug being fixed, not a feature.
  reportFileButtons = (function() {
    var at = 0;
    reportButtons.some(function(button, i) {
      if (button.extend === 'csv') {
        at = i + 1;
        return true;
      }
      return false;
    });
    return reportButtons.slice(0, at)
      .concat([reportCsvAllButton], reportButtons.slice(at));
  })(),
  $_GET,
  Common;
/**
 * Non-selector required functions.
 */
// quiet: true shows no message for the answer. cb still gets it.
$.apiCall = function(method, action, data, cb, processData, quiet) {
  if (undefined === processData) {
    processData = true;
  }
  Pace.track(function() {
    $.ajax('', {
      type: method,
      url: action,
      async: true,
      cache: false,
      data: data,
      contentType: !processData ? false : 'application/x-www-form-urlencoded',
      processData: !processData ? false : true,
      success: function(data, textStatus, jqXHR) {
        if (!quiet) {
          $.notifyFromAPI(data, jqXHR);
        }
        if (cb && typeof cb === 'function') {
          cb(null, data);
        }
      },
      error: function(jqXHR, textStatus, errorThrown) {
        $('#progressFileUp').remove();
        if (!quiet) {
          $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
        }
        if (cb && typeof cb === 'function') {
          cb(jqXHR, jqXHR.responseJSON);
        }
      },
      xhr: function() {
        var myXHR = $.ajaxSettings.xhr();
        if (myXHR.upload) {
          $('.filedisp')
            .after('<div class="form-control progressFileUp" id="progressFileUp">'
              + '<div class="fog-progress"><div class="progress progress-md active">'
              + '<div class="progress-bar progress-bar-success progress-bar-striped" role="progressbar" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100" style="width: 0%"></div></div>'
              + '<span>0.00%</span></div>'
            );
          myXHR.upload.addEventListener('progress', function(e) {
            if (e.lengthComputable) {
              var max = e.total,
                current = e.loaded,
                percentComplete = (current * 100) / max;
              $('#progressFileUp').html('<div class="fog-progress"><div class="progress progress-md active">'
                + '<div class="progress-bar progress-bar-success progress-bar-striped" role="progressbar" aria-valuenow="'
                + percentComplete.toFixed(2)
                + '" aria-valuemin="0" aria-valuemax="100" style="width:'
                + percentComplete.toFixed(2)
                + '%"></div></div>'
                + '<span>' + percentComplete.toFixed(2) + '%</span></div>');
              if (percentComplete === 100) {
                $('#progressFileUp').remove();
              }
            }
          }, false);
        }
        return myXHR;
      }
    });
  });
};
// One post for each row, one after the other. A refusal does not stop the next.
//
// url   - where each post goes, or url(row) that returns it.
// rows  - the rows, in order. The list itself does not change.
// body  - body(row) returns the fields of the post for one row.
// each  - each(row, reason, answer, status) runs after each answer. reason is ''
//         for success, else the reason the server gave, with its reference
//         when it has one (#4617), or null when it gave none. answer is the
//         body. status is the HTTP status: 200 for each success, 0 for no
//         answer.
// done  - done(refused) runs once at the end, also after stop(). refused is a
//         list of {row, reason}.
// quiet - optional: true shows no message for each answer.
//
// The object it returns has stop(): the open request ends, and no other one
// goes out. The rows that stop() left out are not in refused. After a request
// that got no answer (status 0) nothing more goes out either, and the rows that
// were not sent are in refused with null.
$.postInTurn = function(url, rows, body, each, done, quiet) {
  var waiting = rows.slice(),
    refused = [];
  function next() {
    if (!waiting.length) {
      done(refused);
      return;
    }
    var row = waiting.shift();
    $.apiCall('post', typeof url === 'function' ? url(row) : url, body(row), function(err, answer) {
      var reason = err ? answer && answer.error && $.apiErrorText(answer) || null : '';
      if (err) {
        refused.push({row: row, reason: reason});
      }
      each(row, reason, answer, err ? err.status : 200);
      if (err && err.status === 0) {
        $.each(waiting.splice(0), function(i, unsent) {
          refused.push({row: unsent, reason: null});
        });
      }
      next();
    }, undefined, quiet);
  }
  next();
  return {
    stop: function() {
      waiting = [];
    }
  };
};
// $.postInTurn() for the selected rows of a list, with one message at the end:
// how many worked, and each refused row with its reason. There is no message
// for a person who leaves the page.
//
// opts: url, rows and body as in $.postInTurn().
//       texts - the element with the texts of FOGPageRender::runTexts().
//       name  - name(row): what the message calls a refused row.
//       each  - optional: each(row, reason) after each answer. reason is '' for
//               success, else a text to show.
//       done  - done(refused, cut) runs once, after the message. Each reason in
//               refused is a text to show. cut is true when a request got no
//               answer.
$.postForRows = function(opts) {
  var worked = 0,
    cut = false;
  function text(reason) {
    return reason === null ? opts.texts.attr('data-no-answer') : reason;
  }
  return $.postInTurn(opts.url, opts.rows, opts.body, function(row, reason, answer, status) {
    worked += reason === '' ? 1 : 0;
    cut = cut || status === 0;
    if (opts.each) {
      opts.each(row, text(reason));
    }
  }, function(refused) {
    refused = $.map(refused, function(item) {
      return {row: item.row, reason: text(item.reason)};
    });
    if (!$.pageLoading()) {
      $.notify(
        opts.texts.attr('data-run-title'),
        [opts.texts.attr('data-run-done').replace('%d', worked)].concat($.map(refused, function(item) {
          return opts.name(item.row) + ': ' + item.reason;
        })).join('\n'),
        !refused.length ? 'success' : worked ? 'warning' : 'error'
      );
    }
    opts.done(refused, cut);
  }, true);
};
$.capitalizeFirstLetter = function(string) {
  return string.charAt(0).toUpperCase() + string.slice(1);
}
// HTML-escape a value for safe insertion into DataTables render strings.
// Regex version shared by the task and report pages. (host.edit.js keeps its
// own DOM-textNode variant, which has different quote/null semantics.)
$.escapeHtml = function(str) {
  // The number 0 is a value (#3901). null, undefined and '' are empty.
  if (!str && str !== 0) return '';
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}
// The rollout headline, "N of M agents on X", in one line. Empty when no
// target is set (nothing to measure against) or no agent has reported.
// Shared: the Hosts Overview table (#2385) and the version summary below.
// agents is HostManagement::agentCensus() plus 'desired'; t.onTarget is
// '%1$d of %2$d agents on %3$s'.
$.fogAgentHeadline = function(headline, agents, t) {
  var total = parseInt(agents.total, 10) || 0,
    onTarget = 0;
  $.each(agents.versions || [], function(i, row) {
    if (agents.desired && row.version === agents.desired) {
      onTarget = parseInt(row.count, 10) || 0;
    }
  });
  headline.text(
    total && agents.desired
      ? String(t.onTarget || '')
        .replace('%1$d', onTarget)
        .replace('%2$d', total)
        .replace('%3$s', agents.desired)
      : ''
  );
};
// The update states that need action, and their colors. 'refused' and
// 'cannot' link to the hosts in that state. One map for both cards.
$.fogAgentStateClass = {refused: 'text-danger', cannot: 'text-warning'};
// html wrapped in a link to the host list filtered to an agent version
// (fog.host.list.js reads ?agentVersion=). html is already escaped.
$.fogAgentVersionLink = function(version, html) {
  return '<a href="?node=host&agentVersion='
    + $.escapeHtml(encodeURIComponent(version)) + '">' + html + '</a>';
};
// html wrapped in a link to the hosts in an update state (?agentUpdateState=),
// in that state's color. html is already escaped.
$.fogAgentStateLink = function(state, html) {
  return '<a href="?node=host&agentUpdateState='
    + $.escapeHtml(encodeURIComponent(state)) + '" class="'
    + ($.fogAgentStateClass[state] || '') + '">' + html + '</a>';
};
// The version summary card of Groups -> Overview: a bar per version and a
// state line. agents is HostManagement::agentCensus() plus 'desired'. t
// holds the translated words: onTarget, noAgents, and unknown (the label of
// an empty version).
$.fogRenderAgentVersions = function(box, headline, agents, t) {
  var total = parseInt(agents.total, 10) || 0,
    versions = agents.versions || [];
  $.fogAgentHeadline(headline, agents, t);
  if (!total || !versions.length) {
    box.html('<p class="text-muted mb-0">' + $.escapeHtml(t.noAgents) + '</p>');
    return;
  }
  var html = '<table class="table table-sm mb-2"><tbody>';
  $.each(versions, function(i, row) {
    var count = parseInt(row.count, 10) || 0,
      pct = Math.round((count / total) * 100),
      isTarget = agents.desired && row.version === agents.desired,
      label = $.escapeHtml(row.version === '' ? t.unknown : row.version),
      text = isTarget ? '<b>' + label + '</b>' : label;
    // Each known version opens the host list filtered to it
    // (fog.host.list.js reads ?agentVersion=). Unknown is not linked: the
    // list cannot tell an enrolled host with no version yet from a host
    // with no agent at all.
    if (row.version !== '') {
      text = $.fogAgentVersionLink(row.version, text);
    }
    html += '<tr>'
      + '<td class="text-nowrap">' + text + '</td>'
      + '<td class="w-100 align-middle">'
      + '<div class="progress" style="height:6px;">'
      + '<div class="progress-bar" role="progressbar" style="width:' + pct + '%;"></div>'
      + '</div></td>'
      + '<td class="text-end text-nowrap">' + count + '</td>'
      + '</tr>';
  });
  html += '</tbody></table>';
  // The state line answers "is the remainder still working on it, or has it
  // stopped". The words are the stored values, as the host list's Agent
  // Update State column shows them. 'refused' and 'cannot' need action, so
  // they get a color and a link to the hosts in that state.
  var stateClass = $.fogAgentStateClass,
    states = agents.states || {},
    parts = [];
  $.each(['ok', 'pending', 'refused', 'cannot', 'unmanaged'], function(i, k) {
    var n = parseInt(states[k], 10) || 0;
    if (!n) {
      return;
    }
    var span = '<span class="' + (stateClass[k] || 'text-muted') + '">'
      + n + ' ' + k + '</span>';
    if (stateClass[k]) {
      span = $.fogAgentStateLink(k, span);
    }
    parts.push(span);
  });
  box.html(html + '<p class="mb-0 small">' + parts.join(' &middot; ') + '</p>');
};
// The "Create new tasking" modal's form fetch failed: say why IN the modal.
//
// The host, group and task list pages each opened the modal on "Loading,
// please wait...", then fetched ?sub=deploy. On a refusal the host and task
// pages called modal('hide'), and Bootstrap 5 drops a hide() that lands
// inside the show transition. A 400 comes back faster than the fade, so the
// box stayed on "Loading" with only a toast to say why. The group page did
// not try to hide it at all. Forum topic 18314: a host with no image, whose
// 400 says "Assigned image is invalid". The mass edit modal fixed the same
// race the same way ($.registerMassEdit).
$.taskFormFailed = function(jqXHR, taskName) {
  var reason = (jqXHR.responseJSON && $.apiErrorText(jqXHR.responseJSON))
    || jqXHR.statusText
    || 'Request failed';
  $('#task-modal .modal-dialog').setLoading(false);
  $('.task-name').text(taskName);
  // Escaped: the reason is server text going into markup.
  $('#task-form-holder').html(
    '<div class="alert alert-danger mb-0">'
    + $.escapeHtml(String(reason))
    + '</div>'
  );
  $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
};
// Create in the "Create new tasking" modal. The modal opens before its form
// arrives, so Create stays off until then.
//
// handler - the click handler for the form that arrived: Create goes on.
//      None, at each open: Create goes off, and the last form's handler with it.
$.setTaskingSend = function(handler) {
  var sendBtn = $('#tasking-send').off('click.fogTaskingSend');
  $.resetTaskRetry(sendBtn);
  if (handler) {
    sendBtn.on('click.fogTaskingSend', handler);
  }
  sendBtn.prop('disabled', !handler);
};
// What a modal that opened above another must put back when it closes.
//
// Closing it makes Bootstrap 5.3.3 undo what the modal under it still needs
// (_hideModal): the body's modal-open class and the focus trap. Put them
// back. The guards keep a renamed private member from throwing.
//
// The scroll lock needs nothing: the closing modal saved the body's overflow
// when it opened, which was already the lock from the modal below, and its
// close restores exactly that. Calling _scrollBar.hide() here saved the lock
// as the "original" value, so the lock outlived both modals (seen live on the
// lab).
//
// Shared by the conflict modal and the storage group split modal.
$.restoreModalBelow = function(modal) {
  var below = $('.modal.show').not(modal).first();
  if (below.length) {
    $('body').addClass('modal-open');
    var inst = window.bootstrap && bootstrap.Modal
      && bootstrap.Modal.getInstance(below[0]);
    // deactivate() first: the trap below still thinks it is active (this
    // modal's trap took the document listeners without telling it), and
    // activate() does nothing while _isActive is set.
    if (inst && inst._focustrap
      && typeof inst._focustrap.activate === 'function'
      && typeof inst._focustrap.deactivate === 'function') {
      inst._focustrap.deactivate();
      inst._focustrap.activate();
    }
  }
};
// Hide a Bootstrap modal even when the call lands inside its show fade.
// Bootstrap 5.3.3 drops a hide() made while _isShown && _isTransitioning
// (show() sets both; the fade-end callback clears _isTransitioning and then
// fires shown.bs.modal), so wait for shown.bs.modal in that case. Another
// Bootstrap version without these members falls through to a plain hide().
$.hideModal = function(modal) {
  var $m = $(modal),
    inst = window.bootstrap && bootstrap.Modal
      && bootstrap.Modal.getInstance($m[0]);
  if (inst && inst._isShown && inst._isTransitioning) {
    // The clicks in it do not count any more: see bootstrap-jquery-shim.js.
    inst._fogClosing = true;
    $m[0].addEventListener('shown.bs.modal', function() {
      if (inst._fogClosing) {
        inst._fogClosing = false;
        $m.modal('hide');
      }
    }, {once: true});
    return;
  }
  $m.modal('hide');
};
// The permission grid of an API token or OAuth client form
// (TokenIssueForm::scopeMatrix()). A row's All box ticks the row's other
// cells. Which cells an All box or the Administrator box disables is a rule
// on each cell (fog.conditional.fields.js). A cell the server drew disabled
// (data-locked) stays disabled.
// Every ticked, enabled cell: the scopes to post. A disabled cell under an
// All box or the Administrator box is left out, since the box covers it.
$.scopeMatrixValues = function(wrap) {
  return $(wrap).find('input[type="checkbox"]:checked:not(:disabled)')
    .map(function() { return this.value; }).get();
};
// Untick every cell. The change lets the cell rules enable what an All box
// disabled.
$.resetScopeMatrix = function(wrap) {
  $(wrap).find('input[type="checkbox"]').prop('checked', false);
  $(wrap).trigger('change');
};
$(document).off('change.scopeMatrix').on(
  'change.scopeMatrix',
  '.scope-matrix-wrap .scope-all',
  function() {
    $(this).closest('tr').find('.scope-box').not(this)
      .not('[data-locked]').prop('checked', this.checked);
  }
);
// The dialog for a new task that is refused over tasks in the way (#4015).
// The task form stays open under it. Nothing here creates a task, except the
// choices for all busy hosts that opts.resubmit() sends.
//
// xhr    the error $.apiCall passed to its callback.
// form   the task form.
// submit the button that posts it. It reads "Retry task creation" until
//        $.resetTaskRetry().
// opts   selectHosts(ids, note): optional, keeps these hosts in the form. The
//        note says how many, and comes only after a choice of the user.
//        resubmit(choice): optional. Posts again with `conflicts` set to
//        'exclude' or 'replace'. The server says which of the two it takes.
//
// Returns false when xhr is not that refusal. Host and task names are admin
// data: they only ever go in with .text().
$.taskConflictActions = function(xhr, form, submit, opts) {
  var problem = xhr && xhr.responseJSON;
  if (!problem || xhr.status !== 409 || problem.code !== 'task.active_conflict') {
    return false;
  }
  opts = opts || {};
  var labels = problem.labels,
    conflicts = problem.conflicts || [],
    hosts = problem.targetHostIds || [],
    canLeaveOut = !!opts.selectHosts && hosts.length > 0 && conflicts.length > 0,
    canCancel = conflicts.some(function(c) { return c.actions.cancel; }),
    canExcludeAll = !!opts.resubmit && !!problem.canExcludeAll,
    canReplaceAll = !!opts.resubmit && !!problem.canReplaceAll;
  if (submit.data('fogTaskLabel') === undefined) {
    submit.data('fogTaskLabel', submit.text());
  }
  submit.text(labels.retry);
  if (canLeaveOut) {
    opts.selectHosts(hosts);
  }
  // With nothing to show or to choose, the message of the refusal is enough.
  if (!conflicts.length && !canExcludeAll) {
    return true;
  }
  var modal = $(
    '<div class="modal fade" id="task-blocked-modal" tabindex="-1" aria-labelledby="task-blocked-title">'
      + '<div class="modal-dialog modal-lg"><div class="modal-content">'
      + '<div class="modal-header"><h4 class="modal-title" id="task-blocked-title"></h4></div>'
      + '<div class="modal-body"></div><div class="modal-footer"></div>'
      + '</div></div></div>'
  ).appendTo('body');
  modal.find('.modal-title').text(problem.title);
  var body = modal.find('.modal-body'),
    footer = modal.find('.modal-footer'),
    list = $('<table id="task-blocked-table" class="display table table-bordered table-striped" data-fog-list>'),
    actions = $('<div class="btn-actionbox clearfix">').attr('data-select-hint', labels.selectFirst),
    busy = false,
    rowActions;
  function button(id, css, text, parent, click) {
    return $('<button type="button">').attr('id', id).addClass('btn ' + css).text(text)
      .appendTo(parent).on('click', click);
  }
  function selectHosts(ids) {
    opts.selectHosts(ids, labels.kept.replace('%d', ids.length));
    $.notifyFromAPI({title: problem.title, msg: labels.selection});
    $.hideModal(modal);
  }
  $('<p>').text(problem.error).appendTo(body);
  if (problem.requestedTask) {
    $('<p>').text(labels.requested + ': ' + problem.requestedTask.typeLabel).appendTo(body);
  }
  if (problem.otherConflicts || !conflicts.length) {
    $('<p id="task-blocked-others">').text(labels.others).appendTo(body);
  }
  function selected() {
    return $.fn.dataTable.isDataTable(list)
      ? list.DataTable().rows({selected: true, search: 'applied'}).nodes().toArray() : [];
  }
  function conflictOf(tr) {
    return $(tr).data('conflict');
  }
  function keptHosts() {
    var out = selected().map(function(tr) { return conflictOf(tr).host.id; });
    return hosts.filter(function(id) { return out.indexOf(id) === -1; });
  }
  function setBusy(on) {
    busy = on;
    actions.add(footer).children('button').not('#task-blocked-cancel,#task-blocked-leave-out').prop('disabled', on);
    rowActions.sync();
  }
  function cancelSelected() {
    var rows = selected();
    if (!window.confirm(rows.map(function(tr) {
      var c = conflictOf(tr);
      return c.host.name + ' · #' + c.existingTask.id + '\n' + c.actions.cancelWarning;
    }).join('\n\n'))) {
      return;
    }
    setBusy(true);
    // One request for each task: a confirmation covers one task only.
    $.postForRows({
      url: '../management/index.php?node=task&sub=active',
      rows: rows,
      body: function(tr) {
        return {
          tasks: [conflictOf(tr).existingTask.id],
          cancelconfirm: 1,
          cancelConfirmation: conflictOf(tr).actions.cancelConfirmation
        };
      },
      texts: $('#task-blocked-cancel', actions),
      name: function(tr) {
        return conflictOf(tr).host.name;
      },
      each: function(tr, reason) {
        if (reason === '') {
          list.DataTable().row(tr).remove().draw(false);
        }
      },
      done: function(refused) {
        // A refused task changed, so the list is old. A retry shows a new one.
        if (refused.length || !list.DataTable().rows().count()) {
          $.hideModal(modal);
          return;
        }
        setBusy(false);
        // The button that had the focus is off now. Without this, Esc is lost.
        modal.trigger('focus');
      }
    });
  }
  if (conflicts.length) {
    if (canCancel || canLeaveOut) {
      $('<p>').text(canLeaveOut ? labels.pick : labels.pickCancel).appendTo(body);
      list.attr('data-fog-select', '');
    }
    var head = $('<tr>').appendTo($('<thead>').appendTo(list)),
      rows = $('<tbody>').appendTo(list);
    [labels.host, labels.task, labels.type, labels.state, labels.created].forEach(function(text) {
      $('<th>').text(text).appendTo(head);
    });
    conflicts.forEach(function(conflict) {
      var task = conflict.existingTask;
      $('<tr>').data('conflict', conflict).append(
        $('<td>').text(conflict.host.name),
        $('<td>').attr({'data-order': task.id, 'data-search': '#' + task.id}).append(
          $('<a target="_blank" rel="noopener">').attr(
            'href', '../management/index.php?node=task&sub=active&taskId=' + encodeURIComponent(task.id)
          ).text('#' + task.id)
        ),
        $('<td>').text(task.typeLabel),
        $('<td>').text(task.stateLabel),
        $('<td>').attr('data-order', task.createdAt || '')
          .text(task.createdAt ? new Date(task.createdAt).toLocaleString() : '')
      ).appendTo(rows);
    });
    list.appendTo(body);
  }
  actions.appendTo(body);
  var rowButtons = [];
  if (canCancel) {
    rowButtons.push({
      button: button('task-blocked-cancel', 'btn-danger float-start', labels.cancel, actions, cancelSelected).attr({
        'data-run-title': labels.cancel,
        'data-run-done': labels.canceled,
        'data-no-answer': labels.noAnswer
      }),
      takes: function(tr) { return conflictOf(tr).actions.cancel; }
    });
  }
  if (canReplaceAll) {
    button('task-blocked-replace-all', 'btn-warning float-start', labels.replaceAll, actions, function() {
      opts.resubmit('replace');
      $.hideModal(modal);
    });
  }
  if (canLeaveOut) {
    rowButtons.push({
      button: button('task-blocked-leave-out', 'btn-secondary float-start', labels.leaveOut, actions, function() {
        selectHosts(keptHosts());
      }),
      takes: function() { return keptHosts().length > 0; },
      hint: labels.onlyHosts
    });
  }
  button('task-blocked-close', 'btn-outline-secondary float-start', labels.close, footer, function() {
    $.hideModal(modal);
  });
  if (canExcludeAll) {
    button('task-blocked-exclude-all', 'btn-primary float-end', labels.excludeAll, footer, function() {
      opts.resubmit('exclude');
      $.hideModal(modal);
    });
  } else if (canLeaveOut) {
    var free = hosts.filter(function(id) {
      return !conflicts.some(function(c) { return c.host.id === id; });
    });
    button('task-blocked-exclude-all', 'btn-primary float-end', labels.excludeAll, footer, function() {
      selectHosts(free);
    }).prop('disabled', !free.length);
  }
  fogStartLists(body);
  rowActions = $.registerRowActions(list, rowButtons, function() {
    return busy;
  });
  // It opens above the task modal, as $.groupTaskConflicts() does.
  modal.on('show.bs.modal', function() {
    modal.css('z-index', 1065);
  }).on('shown.bs.modal', function() {
    $('.modal-backdrop').last().css('z-index', 1060);
    // The columns got their widths while the dialog was hidden.
    if ($.fn.dataTable.isDataTable(list)) {
      list.DataTable().columns.adjust();
    }
  }).one('hidden.bs.modal', function() {
    $.restoreModalBelow(modal);
    if ($.fn.dataTable.isDataTable(list)) {
      list.DataTable().destroy();
    }
    modal.remove();
    if (form.is(':visible')) {
      submit.trigger('focus');
    }
  }).modal('show');
  return true;
};
// Gives the button of a task form its own text back. For a form that closes
// and for the next form that loads.
$.resetTaskRetry = function(submit) {
  if (submit.data('fogTaskLabel') !== undefined) {
    submit.text(submit.data('fogTaskLabel')).removeData('fogTaskLabel');
  }
};

// A group task skips member hosts that already hold an active task. The
// server answers such a post with 409 and the list of those hosts (#2213);
// this shows the list and lets the admin choose.
//
// jqXHR     the error $.apiCall passed to its callback.
// resubmit  called with 'replace' or 'exclude' when the admin chooses. The
//           caller posts the same request again with `conflicts` set to it.
// onDismiss optional, called when the modal closes with no choice made.
//
// Returns false when jqXHR is not that 409, so the caller handles it as any
// other error. Returns true once the modal is shown.
//
// The modal is appended to body, so it sits in the root stacking context,
// but it can open above the task modal. Bootstrap stacks the second
// backdrop under the first modal, so both get a higher z-index.
// Host and task names are admin data: they only ever go in with .text().
$.groupTaskConflicts = function(jqXHR, resubmit, onDismiss) {
  if (!jqXHR || jqXHR.status !== 409 || !jqXHR.responseJSON
    || !Array.isArray(jqXHR.responseJSON.conflicts)) {
    return false;
  }
  var res = jqXHR.responseJSON,
    labels = res.labels || {},
    modal = $('#task-conflict-modal'),
    choice = null,
    cancelable = res.conflicts.some(function(c) {
      return c.cancelable;
    });
  if (!modal.length) {
    modal = $(
      '<div class="modal fade" id="task-conflict-modal" tabindex="-1" '
      + 'role="dialog" aria-hidden="true">'
      + '<div class="modal-dialog modal-lg"><div class="modal-content">'
      + '<div class="modal-header"><h4 class="modal-title"></h4></div>'
      + '<div class="modal-body"><p class="task-conflict-heading"></p>'
      + '<table class="table table-sm mb-0"><thead><tr><th></th><th></th>'
      + '<th></th></tr></thead><tbody></tbody></table></div>'
      + '<div class="modal-footer">'
      + '<button type="button" id="task-conflict-stop" '
      + 'class="btn btn-outline-secondary float-start"></button>'
      + '<button type="button" id="task-conflict-exclude" '
      + 'class="btn btn-secondary"></button>'
      + '<button type="button" id="task-conflict-replace" '
      + 'class="btn btn-primary"></button>'
      + '</div></div></div></div>'
    ).appendTo('body');
  }
  modal.find('.modal-title').text(res.title || '');
  modal.find('.task-conflict-heading').text(labels.heading || '');
  modal.find('thead th').eq(0).text(labels.host || '');
  modal.find('thead th').eq(1).text(labels.task || '');
  modal.find('thead th').eq(2).text(labels.state || '');
  var tbody = modal.find('tbody').empty();
  res.conflicts.forEach(function(c) {
    var state = $('<td>').text(c.stateName || '');
    if (!c.cancelable) {
      state.append(
        $('<br>'),
        $('<small class="text-muted">').text(labels.runningNote || '')
      );
    }
    tbody.append(
      $('<tr>').append(
        $('<td>').text(c.hostName || ''),
        $('<td>').text(c.typeName || ''),
        state
      )
    );
  });
  $('#task-conflict-stop').text(labels.stop || '');
  $('#task-conflict-exclude').text(labels.exclude || '');
  $('#task-conflict-replace')
    .text(labels.replace || '')
    .toggleClass('d-none', !(res.canReplace && cancelable));
  // Namespaced .off().on(): a repeat open must not stack handlers, or one
  // click would resubmit once per earlier open.
  modal
    .off('.fogTaskConflict')
    .on('show.bs.modal.fogTaskConflict', function() {
      modal.css('z-index', 1065);
    })
    .on('shown.bs.modal.fogTaskConflict', function() {
      $('.modal-backdrop').last().css('z-index', 1060);
    })
    .on('hidden.bs.modal.fogTaskConflict', function() {
      $.restoreModalBelow(modal);
      if (null === choice && typeof onDismiss === 'function') {
        onDismiss();
      }
    });
  modal.find('.modal-footer').off('.fogTaskConflict')
    .on('click.fogTaskConflict', '#task-conflict-exclude', function() {
      choice = 'exclude';
      resubmit(choice);
      $.hideModal(modal);
    })
    .on('click.fogTaskConflict', '#task-conflict-replace', function() {
      choice = 'replace';
      resubmit(choice);
      $.hideModal(modal);
    })
    .on('click.fogTaskConflict', '#task-conflict-stop', function() {
      $.hideModal(modal);
    });
  modal.modal('show');
  return true;
};
// A multicast deploy streams each session from one storage group. When the
// hosts of a group or of a host list selection fall in several groups, the
// server answers 409 with `splits` (each group and its host count) and
// creates nothing (#2313). This shows the list and asks to start one session
// for each group.
//
// jqXHR     the error $.apiCall passed to its callback.
// resubmit  called, with no argument, when the admin confirms. The caller
//           posts the same request again with `splitByStorageGroup` set to 1.
// onDismiss optional, called when the modal closes with no confirmation.
//
// Returns false when jqXHR is not that 409, so the caller handles it as any
// other error. Returns true once the modal is shown. The conflict 409 of
// $.groupTaskConflicts() has `conflicts` and this one has `splits`, so one
// error handler can offer both.
//
// Stacking is as for the conflict modal. Group names are admin data: they
// only ever go in with .text().
$.groupTaskSplit = function(jqXHR, resubmit, onDismiss) {
  if (!jqXHR || jqXHR.status !== 409 || !jqXHR.responseJSON
    || !Array.isArray(jqXHR.responseJSON.splits)) {
    return false;
  }
  var res = jqXHR.responseJSON,
    labels = res.labels || {},
    modal = $('#task-split-modal'),
    confirmed = false;
  if (!modal.length) {
    modal = $(
      '<div class="modal fade" id="task-split-modal" tabindex="-1" '
      + 'role="dialog" aria-hidden="true">'
      + '<div class="modal-dialog"><div class="modal-content">'
      + '<div class="modal-header"><h4 class="modal-title"></h4></div>'
      + '<div class="modal-body"><p class="task-split-heading"></p>'
      + '<table class="table table-sm"><thead><tr><th></th><th></th>'
      + '</tr></thead><tbody></tbody></table>'
      + '<p class="task-split-question fw-bold mb-0"></p></div>'
      + '<div class="modal-footer">'
      + '<button type="button" id="task-split-stop" '
      + 'class="btn btn-outline-secondary float-start"></button>'
      + '<button type="button" id="task-split-start" '
      + 'class="btn btn-primary float-end"></button>'
      + '</div></div></div></div>'
    ).appendTo('body');
  }
  modal.find('.modal-title').text(res.title || '');
  modal.find('.task-split-heading').text(labels.heading || '');
  modal.find('.task-split-question').text(labels.question || '');
  modal.find('thead th').eq(0).text(labels.group || '');
  modal.find('thead th').eq(1).text(labels.hosts || '');
  var tbody = modal.find('tbody').empty();
  res.splits.forEach(function(s) {
    tbody.append(
      $('<tr>').append(
        $('<td>').text(s.name || ''),
        $('<td>').text(String(s.hostCount))
      )
    );
  });
  $('#task-split-stop').text(labels.stop || '');
  // A scheduled multicast cannot be split. The server sends no `start` label
  // for it, so only the stop button shows and nothing is re-posted.
  $('#task-split-start').text(labels.start || '').toggle(!!labels.start);
  modal.find('.task-split-question').toggle(!!labels.question);
  // Namespaced .off().on(): a repeat open must not stack handlers.
  modal
    .off('.fogTaskSplit')
    .on('show.bs.modal.fogTaskSplit', function() {
      modal.css('z-index', 1065);
    })
    .on('shown.bs.modal.fogTaskSplit', function() {
      $('.modal-backdrop').last().css('z-index', 1060);
    })
    .on('hidden.bs.modal.fogTaskSplit', function() {
      $.restoreModalBelow(modal);
      if (!confirmed && typeof onDismiss === 'function') {
        onDismiss();
      }
    });
  modal.find('.modal-footer').off('.fogTaskSplit')
    .on('click.fogTaskSplit', '#task-split-start', function() {
      confirmed = true;
      resubmit();
      $.hideModal(modal);
    })
    .on('click.fogTaskSplit', '#task-split-stop', function() {
      $.hideModal(modal);
    });
  modal.modal('show');
  return true;
};
// A multicast session moves at the speed of its slowest host. When some hosts
// of a deploy are much slower than the rest, or have a failing disk, the
// server answers 409 with `speedSplit` (one entry per host, its rate already
// formatted as text) and creates nothing (#2391). This lists the hosts, each
// with a Standard/Slow toggle preset from the server's suggestion.
//
// jqXHR     the error $.apiCall passed to its callback.
// resubmit  called with ('keep', []) for "Keep one session", or with
//           ('apply', ids) for "Split", where ids are the hosts left on
//           Slow. The caller posts the same request again with `speedSplit`
//           and one `slowHosts[]` per id.
// onDismiss optional, called when the modal closes with no answer.
//
// Returns false when jqXHR is not that 409. The storage group 409 has
// `splits` and this one has `speedSplit`, so one error handler can offer
// both. Host and group names are admin data: they only go in with .text().
$.groupTaskSpeedSplit = function(jqXHR, resubmit, onDismiss) {
  if (!jqXHR || jqXHR.status !== 409 || !jqXHR.responseJSON
    || !Array.isArray(jqXHR.responseJSON.speedSplit)) {
    return false;
  }
  var res = jqXHR.responseJSON,
    labels = res.labels || {},
    modal = $('#task-speed-split-modal'),
    answered = false;
  if (!modal.length) {
    modal = $(
      '<div class="modal fade" id="task-speed-split-modal" tabindex="-1" '
      + 'role="dialog" aria-hidden="true">'
      + '<div class="modal-dialog modal-lg"><div class="modal-content">'
      + '<div class="modal-header"><h4 class="modal-title"></h4></div>'
      + '<div class="modal-body"><p class="task-speed-split-heading"></p>'
      + '<p class="task-speed-split-detail text-muted"></p>'
      + '<div class="task-speed-split-predicted"></div>'
      + '<table class="table table-sm"><thead><tr><th></th>'
      + '<th class="task-speed-split-group"></th><th></th>'
      + '<th class="task-speed-split-link"></th>'
      + '<th class="task-speed-split-link"></th>'
      + '<th class="task-speed-split-link"></th>'
      + '<th class="task-speed-split-link"></th><th></th>'
      + '</tr></thead><tbody></tbody></table></div>'
      + '<div class="modal-footer">'
      + '<button type="button" id="task-speed-split-keep" '
      + 'class="btn btn-outline-secondary float-start"></button>'
      + '<button type="button" id="task-speed-split-apply" '
      + 'class="btn btn-primary float-end"></button>'
      + '</div></div></div></div>'
    ).appendTo('body');
  }
  modal.find('.modal-title').text(res.title || '');
  modal.find('.task-speed-split-heading').text(labels.heading || '');
  modal.find('.task-speed-split-detail').text(labels.detail || '');
  // The predicted times, one line per storage group with a split (#2469).
  var predicted = modal.find('.task-speed-split-predicted').empty();
  (Array.isArray(labels.predicted) ? labels.predicted : []).forEach(
    function(line) {
      predicted.append($('<p class="mb-1">').text(line));
    }
  );
  var head = modal.find('thead th');
  head.eq(0).text(labels.host || '');
  head.eq(1).text(labels.group || '');
  head.eq(2).text(labels.rate || '');
  head.eq(3).text(labels.switch || '');
  head.eq(4).text(labels.port || '');
  head.eq(5).text(labels.linkSpeed || '');
  head.eq(6).text(labels.vlan || '');
  head.eq(7).text(labels.session || '');
  // The group column shows only when the deploy spans storage groups.
  modal.find('.task-speed-split-group').toggle(!!res.showGroup);
  // The four link columns show only when the server sent them, which it
  // does for a user who can already see the switch data (#2680).
  var showLink = !!labels.switch;
  modal.find('th.task-speed-split-link').toggle(showLink);
  var tbody = modal.find('tbody').empty();
  res.speedSplit.forEach(function(h) {
    var id = parseInt(h.id, 10),
      std = 'task-speed-std-' + id,
      slow = 'task-speed-slow-' + id,
      rate = $('<td>').text(h.rate || '');
    if (h.failing) {
      rate.append(
        ' ',
        $('<span class="badge text-bg-danger">').text(labels.failing || '')
      );
    }
    tbody.append(
      $('<tr>').append(
        $('<td>').text(h.name || ''),
        $('<td class="task-speed-split-group">').text(h.group || '')
          .toggle(!!res.showGroup),
        rate,
        // The switch sends this text, so it only goes in with .text().
        $('<td class="task-speed-split-link">').text(h.switch || '')
          .toggle(showLink),
        $('<td class="task-speed-split-link">').text(h.port || '')
          .toggle(showLink),
        $('<td class="task-speed-split-link">').text(h.linkSpeed || '')
          .toggle(showLink),
        $('<td class="task-speed-split-link">').text(h.vlan || '')
          .toggle(showLink),
        $('<td>').append(
          $('<div class="btn-group btn-group-sm" role="group">').append(
            $('<input type="radio" class="btn-check">').attr({
              name: 'task-speed-' + id, id: std
            }).prop('checked', !h.slow),
            $('<label class="btn btn-outline-secondary">').attr('for', std)
              .text(labels.standard || ''),
            $('<input type="radio" class="btn-check task-speed-slow">').attr({
              name: 'task-speed-' + id, id: slow
            }).data('id', id).prop('checked', !!h.slow),
            $('<label class="btn btn-outline-warning">').attr('for', slow)
              .text(labels.slow || '')
          )
        )
      )
    );
  });
  $('#task-speed-split-keep').text(labels.keep || '');
  $('#task-speed-split-apply').text(labels.split || '');
  // Namespaced .off().on(): a repeat open must not stack handlers.
  modal
    .off('.fogTaskSpeedSplit')
    .on('show.bs.modal.fogTaskSpeedSplit', function() {
      modal.css('z-index', 1065);
    })
    .on('shown.bs.modal.fogTaskSpeedSplit', function() {
      $('.modal-backdrop').last().css('z-index', 1060);
    })
    .on('hidden.bs.modal.fogTaskSpeedSplit', function() {
      $.restoreModalBelow(modal);
      if (!answered && typeof onDismiss === 'function') {
        onDismiss();
      }
    });
  modal.find('.modal-footer').off('.fogTaskSpeedSplit')
    .on('click.fogTaskSpeedSplit', '#task-speed-split-keep', function() {
      answered = true;
      resubmit('keep', []);
      $.hideModal(modal);
    })
    .on('click.fogTaskSpeedSplit', '#task-speed-split-apply', function() {
      var ids = [];
      modal.find('input.task-speed-slow:checked').each(function() {
        ids.push($(this).data('id'));
      });
      answered = true;
      resubmit('apply', ids);
      $.hideModal(modal);
    });
  modal.modal('show');
  return true;
};
// Writes the answer to the speed split question into a form: one
// `speedSplit` input and one `slowHosts[]` input per id. An earlier answer
// is removed first, and every other field is left as it is, so a storage
// group confirmation on the same form survives the re-post (#2391).
$.setSpeedSplitAnswer = function(form, choice, ids) {
  $.clearSpeedSplitAnswer(form);
  $('<input type="hidden" name="speedSplit"/>').val(choice).appendTo(form);
  (ids || []).forEach(function(id) {
    $('<input type="hidden" name="slowHosts[]"/>').val(id).appendTo(form);
  });
};
// Removes the speed split answer from a form.
$.clearSpeedSplitAnswer = function(form) {
  $('input[name="speedSplit"],input[name="slowHosts[]"]', form).remove();
};
/**
 * Fills the image generation select of a multicast form from the image the
 * form has selected, and again on every image change. The options come from
 * ImageManagement::multicastGenerationSelect(). A form with no generation
 * select or no image select, such as a unicast group deploy, is left alone.
 */
$.bindMulticastGeneration = function(form) {
    var generation = form.find('[data-multicast-generations]'),
        image = form.find('[name="image"]');
    if (!generation.length || !image.length) {
        return;
    }
    var catalog = generation.data('multicast-generations'),
        current = generation.find('option[value="current"]').text();
    image.on('change', function() {
        generation.empty().append(new Option(current, 'current', true, true));
        $.each(catalog[image.val()] || {}, function(value, choice) {
            var option = new Option(choice.label, value);
            option.disabled = choice.disabled;
            generation.append(option);
        });
        generation.trigger('change');
    }).trigger('change');
};
/**
 * The schedule fields of a create-task form (host, group, host list, Tasks
 * page). A rule on each field (FOGPageRender, fog.conditional.fields.js) says
 * when it shows, is required and is enabled. This does the rest.
 *
 * @param {jQuery} form the create-task form, after its markup is in the page
 */
$.wireTaskSchedule = function(form) {
    var minutes = $('#cronMin', form),
        hours = $('#cronHour', form),
        dom = $('#cronDom', form),
        month = $('#cronMonth', form),
        dow = $('#cronDow', form),
        cron = $('.fogcron', form);
    // A debug task runs now.
    $('#checkdebug', form).on('change', function() {
        if (this.checked) {
            $('#instant', form).prop('checked', true).trigger('change');
        }
    });
    $('#delayed', form).on('change', function() {
        // The input must be on the screen before the picker opens on it.
        FogConditionalFields.apply();
        $('#delayedinput', form).datetimepicker('show');
    });
    $('#delayedinput', form).datetimepicker({format: 'YYYY-MM-DD HH:mm:ss'});
    // The form of a set has no schedule fields, and the cron plugin throws
    // when nothing matched.
    if (cron.length) {
        cron.cron({
            initial: '* * * * *',
            onChange: function() {
                var vals = $(this).cron('value').split(' ');
                minutes.val(vals[0]);
                hours.val(vals[1]);
                dom.val(vals[2]);
                month.val(vals[3]);
                dow.val(vals[4]);
            }
        });
    }
};
/**
 * The group task form URL. One group is the form of its edit page. Two or more
 * are the same form for the set, which names them in groupIDs.
 *
 * The form is a GET, so the ids ride in the request line, and Apache refuses a
 * line over 8190 bytes. Above the cap (PRESELECT_ID_CAP in fog.host.list.js)
 * only the count goes: the form preselects no image. The post names every id.
 *
 * @param {Array} ids  the group ids
 * @param {*}     type the task type id
 */
$.groupTaskFormUrl = function(ids, type) {
    var cap = 200;
    if (ids.length === 1) {
        return '?node=group&sub=deploy&id=' + encodeURIComponent(ids[0])
            + '&type=' + encodeURIComponent(type);
    }
    return '?node=group&sub=deployMulti&type=' + encodeURIComponent(type)
        + (ids.length > cap
            ? '&count=' + ids.length
            : '&groupIDs=' + encodeURIComponent(ids.join(',')));
};
/**
 * Opens the group task form for a Deploy or Multi-Cast quick-task button
 * (data-open-form). The edit page's info card and the Groups Overview pane
 * both bind their buttons to this.
 */
$.openGroupQuickTask = function(btn) {
    btn = $(btn);
    $.openGroupTaskForm(
        btn.text().trim(),
        $.groupTaskFormUrl([btn.data('id')], btn.data('type'))
    );
};
// The one loader for the group task form. The group edit page (the Tasks tab
// links and the info card's Deploy and Multi-Cast buttons), the group list and
// Groups -> Overview (the pane's Deploy and Multi-Cast) all open it, so the
// image picker, schedule fields and conflict handling live in one place. The
// page prints #task-modal (GroupManagement::_groupTaskModal()).
//
// A created tasking triggers fog:groupTasked on #task-modal.
//
// taskName  the title shown after "Create new tasking".
// url       the form fetch, see $.groupTaskFormUrl().
// groupIDs  for a set only: the ids to post, comma separated. They are added
//           to the form, so a 409 re-post keeps them.
$.openGroupTaskForm = function(taskName, url, groupIDs) {
  var taskModal = $('#task-modal');
  // Show Modal loading
  $('.task-name').text('Loading...');
  $('#task-form-holder').html("Loading, please wait...");
  $.setTaskingSend();
  $('#task-modal .modal-dialog').setLoading(true);
  taskModal.modal('show'); // NOTE: If you remove modal loading UI, you will need to put this after the HTML is added.
  // END: Show modal loading

  // Interrupt AJAX if modal closed. Namespaced .off().on(): a repeat open
  // must not stack handlers.
  var req;
  taskModal.off('hidden.bs.modal.fogGroupTaskForm').on('hidden.bs.modal.fogGroupTaskForm', function() {
    if(req != null){
      req.abort();
    }
  });
  // END: Interrupt AJAX if modal closed

  Pace.track(function() {
    req = $.ajax({
      type: 'get',
      url: url,
      dataType: 'json',
      success: function(data, textStatus, jqXHR) {
        $('#task-form-holder').html($.parseHTML(data.msg));

        // Hide modal loading
        req = null;
        $('#task-modal .modal-dialog').setLoading(false);
        $('.task-name').text(taskName);
        // END: Hide modal loading

        var groupDeployForm = '#group-deploy-form';
        $('<input type="hidden" name="reportTaskConflicts" value="1">').appendTo(groupDeployForm);
        if (groupIDs) {
          $('<input type="hidden" name="groupIDs">').val(groupIDs)
            .appendTo($(groupDeployForm));
        }
        $.bindMulticastGeneration($(groupDeployForm));
        Common.iCheck('#task-form-holder input');
        $.wireTaskSchedule($(groupDeployForm));
        // The hosts kept in the conflict dialog are for a task that starts
        // now. A schedule runs on the whole group.
        $(groupDeployForm).on('change', 'input[name="scheduleType"]', function() {
          $('input[name="targetHostIds"],#task-kept-hosts', $(groupDeployForm)).remove();
        });

        $.setTaskingSend(function(e) {
          e.stopImmediatePropagation();
          // processForm hands the callback the jqXHR on a
          // failure. A 409 lists member hosts that already
          // hold a task (#2213): the task modal stays open
          // under the conflict modal, and a choice posts the
          // same form again with `conflicts` set.
          //
          // A second 409 asks whether a multicast deploy may
          // make one session for each storage group its hosts
          // are in (#2313). Each 409 asks one question and the
          // answer to the other stays in the form, so the
          // admin is never asked twice for the same post: a
          // conflict choice survives the split re-post, and a
          // split confirmation survives a conflict re-post.
          var answer = function(name, value) {
            var field = $('input[name="' + name + '"]', $(groupDeployForm));
            if (!field.length) {
              field = $('<input type="hidden" name="' + name + '"/>')
                .appendTo($(groupDeployForm));
            }
            field.val(value);
          };
          // An answer covers one deploy only, so a retry after
          // a refusal or a stop asks again.
          var clearAnswers = function() {
            $(
              'input[name="conflicts"],input[name="splitByStorageGroup"]',
              $(groupDeployForm)
            ).remove();
            $.clearSpeedSplitAnswer($(groupDeployForm));
          };
          var send = function() {
            $(groupDeployForm).processForm(function(err) {
              if (err) {
                if ($.taskConflictActions(err, $(groupDeployForm), $('#tasking-send'), {
                  selectHosts: function(ids, note) {
                    answer('targetHostIds', JSON.stringify(ids));
                    if (note) {
                      // The form says that every host gets the task.
                      $('#task-kept-hosts').remove();
                      $('<div class="alert alert-info" id="task-kept-hosts">').text(note)
                        .prependTo(groupDeployForm);
                    }
                  },
                  resubmit: function(choice) {
                    answer('conflicts', choice);
                    send();
                  }
                })) {
                  clearAnswers();
                  return;
                }
                if ($.groupTaskSplit(err, function() {
                  answer('splitByStorageGroup', '1');
                  send();
                }, clearAnswers)) {
                  return;
                }
                // A third 409 suggests a session of their own for
                // the much slower hosts (#2391). It comes after the
                // storage group confirmation, which stays in the form.
                if ($.groupTaskSpeedSplit(err, function(choice, ids) {
                  $.setSpeedSplitAnswer($(groupDeployForm), choice, ids);
                  send();
                }, clearAnswers)) {
                  return;
                }
                clearAnswers();
                return;
              }
              $.hideModal(taskModal);
              taskModal.trigger('fog:groupTasked');
            });
          };
          send();
        });
        // Namespaced .off().on(): a repeat open must not stack handlers.
        taskModal.off('hide.bs.modal.fogGroupTaskForm').on('hide.bs.modal.fogGroupTaskForm', function(e) {
          $(groupDeployForm).remove();
          $('#task-form-holder').empty();
          $.resetTaskRetry($('#tasking-send'));
        });
      },
      error: function(jqXHR, textStatus, errorThrown) {
        if(textStatus == 'abort') return; // Do not show error message on abort.
        req = null;
        // See $.taskFormFailed (forum 18314).
        $.taskFormFailed(jqXHR, taskName);
      }
    });
  });
};
// A DataTables column definition for a field that is PLAIN TEXT.
//
// Route's list formatters return text, not markup, and DataTables writes cell
// data as HTML unless a column supplies its own render -- so the escape lives
// here, at the renderer, for every grid alike. Escaping server side instead
// double-escapes wherever the reader also escapes, which is how the activity
// viewer came to show `Task &quot;host&quot; (ID 140) was saved`.
//
// The t === 'display' guard is load-bearing: the Buttons CSV/copy exports ask
// for other types, and escaping those would put &amp;/&lt; into the exported
// file. A column that intentionally emits markup (hostLink, mainlink) is not
// one of these -- it keeps `{data: field}` and escapes its own interpolations
// server side.
$.escapedColumn = function(field) {
  return {
    data: field,
    render: function(d, t) {
      return t === 'display' ? $.escapeHtml(d === null ? '' : String(d)) : d;
    }
  };
}
// Windows product-key display mask (mirror of FOGBase::productKeyMask).
// Empty -> ''. Already-masked (contains a bullet) -> returned unchanged so
// re-masking a redisplayed value is idempotent. A well-formed key (25 chars
// from the key-entry alphabet, N included) keeps its first and last group and
// bullets the middle three; anything else is fully bulleted. The charset has
// to match FOGBase::productKeyIsValid exactly, or a key the server stores is
// shown here as an unrecognized blob.
$.productKeyMask = function(value) {
  var str = String(value == null ? '' : value);
  if (str.indexOf('•') !== -1) {
    return str;
  }
  var stripped = str.toUpperCase().replace(/[^A-Z0-9]/g, '');
  if (stripped === '') {
    return '';
  }
  var bullets = '•••••';
  if (/^[BCDFGHJKMNPQRTVWXY2346789]{25}$/.test(stripped)) {
    return [
      stripped.slice(0, 5),
      bullets,
      bullets,
      bullets,
      stripped.slice(20, 25)
    ].join('-');
  }
  return [bullets, bullets, bullets, bullets, bullets].join('-');
}
// Wire a product-key input for consistent 5x5 entry.
//  - A plain/empty value (add form, or a legacy plaintext key) gets the
//    standard product-key inputmask immediately.
//  - A stored value shown masked (contains a bullet) defers the inputmask so
//    the masked display survives an untouched save (server keeps the stored
//    key when it sees the bullets). The masked display would fail an
//    exactlength check, so that attribute is stripped while masked and
//    restored the moment the user genuinely edits the field. Tab-through,
//    focus and modifier/navigation keys do NOT engage; a printable keystroke,
//    paste or cut clears the field and starts a clean masked entry.
$.initProductKeyField = function(selector) {
  var $field = $(selector);
  if (!$field.length) {
    return;
  }
  var masked = String($field.val() || '').indexOf('•') !== -1;
  if (!masked) {
    $field.inputmask({mask: Common.masks.productKey});
    return;
  }
  var savedExact = $field.attr('exactlength'),
    engaged = false;
  var engage = function() {
    if (engaged) {
      return;
    }
    engaged = true;
    if (savedExact !== undefined) {
      $field.attr('exactlength', savedExact);
    }
    $field.val('').inputmask({mask: Common.masks.productKey});
  };
  $field.removeAttr('exactlength');
  $field.on('keydown', function(e) {
    if (e.ctrlKey || e.altKey || e.metaKey) {
      return;
    }
    switch (e.key) {
      case 'Tab':
      case 'Shift':
      case 'Control':
      case 'Alt':
      case 'Meta':
      case 'Escape':
      case 'Enter':
      case 'ArrowLeft':
      case 'ArrowRight':
      case 'ArrowUp':
      case 'ArrowDown':
      case 'Home':
      case 'End':
      case 'PageUp':
      case 'PageDown':
        return;
    }
    engage();
  });
  $field.on('paste cut', function() {
    engage();
  });
}
// Fill only the keys of obj that are undefined from src (drop-in for the
// single lodash symbol FOG used, _.defaults; mutates and returns obj).
$.fogDefaults = function(obj, src) {
  obj = obj || {};
  for (var key in src) {
    if (obj[key] === undefined) {
      obj[key] = src[key];
    }
  }
  return obj;
}
$.checkItemUpdate = function(table, item, e, prop, opts, done) {
  var method = prop.attr('method'),
    action = prop.attr('action');
  if (item.checked) {
    opts = $.fogDefaults(opts, {
      confirmadd: 1,
      additems: [e.target.value]
    });
  } else {
    opts = $.fogDefaults(opts, {
      confirmdel: 1,
      remitems: [e.target.value]
    });
  }
  $.apiCall(method, action, opts, function(err) {
    if (err) {
      // The server changed nothing, so the box goes back. Setting the property
      // fires no change event, so this sends no request.
      item.checked = !item.checked;
      return;
    }
    table.draw(false);
    table.rows({selected: true}).deselect();
    if (typeof done === 'function') {
      done();
    }
  });
}
$.debugLog = function(obj) {
  if(Common.debug) {
    console.log(obj);
  }
}
$.deleteAssociated = function(table, url, cb, opts) {
  opts = opts || {};
  opts = $.fogDefaults(opts, {
    rows: table.rows({selected: true})
  });
  opts = $.fogDefaults(opts, {
    ids: opts.rows.ids().toArray()
  });

  var ajaxOpts = {
    confirmdel: 1,
    remitems: opts.ids
  };

  Pace.track(function(){
    $.ajax('', {
      type: 'post',
      url: url,
      async: true,
      data: ajaxOpts,
      success: function(res) {
        if (table !== undefined) {
          table.draw(false);
        }
        $.notifyFromAPI(res, false);
        if (cb && typeof(cb) === 'function') {
          cb(null, res);
        }
      },
      error: function(res) {
        $.notifyFromAPI(res.responseJSON, res);
        if (cb && typeof(cb) === 'function') {
          cb(res, res.responseJSON);
        }
      }
    });
  });
};
// opts.node       - entity node, used to build the default delete URL.
// opts.url        - the delete endpoint, when it is not <node>&sub=deletemulti.
// opts.modal      - confirm modal, when the page's own #deleteModal is not it.
// opts.confirmSel - that modal's confirm button.
// opts.noun       - what the confirm button should say is being deleted.
//                   The last three are passed straight through to $.confirmDelete;
//                   see the note there for why a page can need them.
$.deleteSelected = function(table, cb, opts) {
  opts = opts || {};
  opts = $.fogDefaults(opts, {
    node: Common.node,
    rows: table.rows({selected: true}),
    confirmed: false
  });
  opts = $.fogDefaults(opts, {
    ids: opts.rows.ids().toArray(),
    url: '../management/index.php?node=' + opts.node + '&sub=deletemulti',
  });
  $('#andFile').on('change', function(e) {
    e.preventDefault();
    if (!this.checked) {
      delete opts.andFile;
    } else {
      opts.andFile = 1;
    }
  });
  $('#andFile').trigger('change');
  $('#andHosts').on('change', function(e) {
    e.preventDefault();
    if (!this.checked) {
      delete opts.andHosts;
    } else {
      opts.andHosts = 1;
    }
  });
  $('#andHosts').trigger('change');

  var ajaxOpts = {
    confirmdel: 1,
    remitems: opts.ids,
    andHosts: 'andHosts' in opts ? 1 : 0,
    andFile: 'andFile' in opts ? 1 : 0
  };

  var numItems = ajaxOpts.remitems.length;

  // Always confirm first, whatever the settings. The dialog names how many
  // items go, and that is the check that somebody meant to delete them. It
  // used to be a password prompt shown only when FOG_REAUTH_ON_DELETE was
  // on, so with the setting off a bulk delete ran on the first click.
  if (!opts.confirmed) {
    $.confirmDelete(numItems, function(err) {
      if (err) {
        // The dialog also closes after a confirmed delete, or while its
        // request runs. The request tells the page the result, so this close
        // is not a failure, and it does not turn the buttons on again (#3529).
        if (opts.confirmed) {
          $(opts.modal || deleteConfirmModal).removeData('fogReenableOnHide');
          return;
        }
        if (cb && typeof(cb) === 'function') {
          cb(err);
        }
        return;
      }
      opts.confirmed = true;
      $.deleteSelected(table, cb, opts);
    }, {
      modal: opts.modal,
      confirmSel: opts.confirmSel,
      noun: opts.noun
    });
    return;
  }

  Pace.track(function(){
    $.ajax('', {
      type: 'post',
      url: opts.url,
      async: true,
      data: ajaxOpts,
      success: function(res) {
        if (table !== undefined) {
          table.draw(false);
        }
        $.finishConfirmDelete(opts.modal || deleteConfirmModal);
        $.notifyFromAPI(res, false);
        if (cb && typeof(cb) === 'function') {
          cb(null,res);
        }
      },
      error: function(res) {
        // A server fault can come after the items are gone.
        if (res.status >= 500 && table !== undefined) {
          table.draw(false);
        }
        $.finishConfirmDelete(opts.modal || deleteConfirmModal);
        $.notifyFromAPI(res.responseJSON, res);
        if (cb && typeof(cb) === 'function') {
          cb(res,res.responseJSON);
        }
      }
    });
  });
};
/**
 * Wire the create dialog that FOGPage::renderCreateModal() draws: #createnew
 * opens it, and #send posts its form. After a create the dialog closes. After a
 * refusal it stays open.
 *
 * @param {Function} onCreate onCreate(data), with the answer of the create
 * @param {String}   input    field selector given to processForm, for a form
 *                            that must only send its visible inputs
 */
$.registerCreateModal = function(onCreate, input) {
  var modal = $('#createnewModal'),
    sendBtn = $('#send');
  modal.registerModal(Common.createModalShow, Common.createModalHide);
  $('#createnew').on('click', function(e) {
    e.preventDefault();
    modal.modal('show');
  });
  sendBtn.on('click', function(e) {
    e.preventDefault();
    // One request per click; re-enabled when the request completes. Enter in
    // a field triggers this handler on a disabled button too.
    if (sendBtn.prop('disabled')) {
      return;
    }
    sendBtn.prop('disabled', true);
    $('#create-form').processForm(function(err, data) {
      sendBtn.prop('disabled', false);
      if (err) {
        return;
      }
      $.hideModal(modal);
      onCreate(data);
    }, input);
  });
};
/**
 * Wire a standard management list page.
 *
 * Nearly every top-level list (usergroup, role, group, user, module, and every
 * plugin) is the same skeleton: a server-side #dataTable whose only per-page
 * variation is its column set, a "create new" modal, and a "delete selected"
 * button. This owns that skeleton so each *.list.js is a single call passing
 * just its columns.
 *
 * Behavior is the historical first-class-page shape: after a successful create
 * the table redraws and the modal hides (selection is left intact); after a
 * successful delete $.deleteSelected redraws the table itself and the delete
 * button is only re-enabled on error (on success nothing is selected, so it
 * stays correctly disabled).
 *
 * @param {Object} opts
 *   columns     {Array}  DataTables column defs (required)
 *   columnDefs  {Array}  optional per-column defs (omit to leave unset)
 *   order       {Array}  optional initial sort (DataTables default if omitted)
 *   rowId       {String} optional row-id source column (usually 'id')
 *   url         {String} optional url the rows are fetched from, for a page
 *                        that serves its grid from a sub of its own; default
 *                        is this node's sub=list
 *   noun        {String} optional word for the confirm button of Delete
 *                        selected, for a node whose name reads badly
 *                        ("hardwaremanufacturers"); default is the node
 *
 * Options below were added for the pages that rebuilt this skeleton by hand
 * (grid consistency, #3203). Each is optional, and a caller that passes none
 * of them behaves exactly as before.
 *   type         {String}   ajax method of the row request; default 'post'
 *   serverSide   {Boolean}  false for a grid that holds every row in the
 *                           browser (client-side search, sort and paging);
 *                           default true. The ?search= deep link is applied
 *                           to server-side grids only, as it always was.
 *   createModal  {Boolean}  false for a page with no create modal (no
 *                           #createnew, #send or #create-form): the create
 *                           wiring is skipped. Default true.
 *   deleteButton {String}   selector of the "Delete selected" button, for a
 *                           page whose id is not #deleteSelected (default
 *                           '#deleteSelected')
 *   deleteOpts   {Object}   options handed to $.deleteSelected: url, modal,
 *                           confirmSel, node. noun above still applies when
 *                           this does not set one.
 *   reloadAfterDelete {Boolean} re-request the rows after a delete, for a
 *                           grid fed by ajax whose cache would otherwise keep
 *                           the deleted rows; default false
 *   reloadAfterCreate {Boolean} the same after a create, whose new row that
 *                           cache does not hold; default false
 *   onCreate     {Function} onCreate(data), with the answer of the create,
 *                           called in place of the redraw, for a page that
 *                           opens the new item
 *   onSelect     {Function} onSelect(selected, table), called after the
 *                           delete button is toggled, for the page's other
 *                           selection-driven buttons. Also called when a
 *                           delete finishes: with an empty selection after a
 *                           success, with the still-selected rows after a
 *                           refusal.
 *   processTarget {String}  field selector given to processForm, for a create
 *                           form that must only send its visible inputs
 *   tableOpts    {Object}   any other registerTable option (createdRow,
 *                           extraButtons, select, ...). The keys this
 *                           function sets itself win over the same key here.
 * @return {DataTable}
 */
$.registerListPage = function(opts) {
  opts = opts || {};
  var deleteSelected = $(opts.deleteButton || '#deleteSelected'),
    withCreate = opts.createModal !== false,
    serverSide = opts.serverSide !== false;

  function disableButtons(disable) {
    deleteSelected.prop('disabled', disable);
  }
  disableButtons(true);

  var tableOpts = $.extend({}, opts.tableOpts || {}, {
    columns: opts.columns,
    processing: true,
    serverSide: serverSide,
    ajax: {
      url: opts.url !== undefined ?
        opts.url :
        '../management/index.php?node=' + Common.node + '&sub=list',
      type: opts.type || 'post'
    }
  });
  if (opts.order !== undefined) {
    tableOpts.order = opts.order;
  }
  if (opts.rowId !== undefined) {
    tableOpts.rowId = opts.rowId;
  }
  if (opts.columnDefs !== undefined) {
    tableOpts.columnDefs = opts.columnDefs;
  }

  var table = $('#dataTable').registerTable(function(selected) {
    disableButtons(selected.count() == 0);
    if (typeof opts.onSelect === 'function') {
      opts.onSelect(selected, table);
    }
  }, tableOpts);

  if (serverSide && Common.search && Common.search.length > 0) {
    table.search(Common.search).draw();
  }

  if (withCreate) {
    $.registerCreateModal(function(data) {
      if (typeof opts.onCreate === 'function') {
        opts.onCreate(data);
        return;
      }
      table.draw(false);
      // A grid fed by ajax holds a cache without the new row.
      if (opts.reloadAfterCreate) {
        table.ajax.reload(null, false);
      }
    }, opts.processTarget);
  }
  deleteSelected.on('click', function() {
    disableButtons(true);
    var deleteOpts = $.extend({}, opts.deleteOpts || {});
    if (opts.noun && deleteOpts.noun === undefined) {
      deleteOpts.noun = opts.noun;
    }
    $.deleteSelected(table, function(err) {
      // A grid fed by ajax holds a cache that still has the deleted rows.
      if (opts.reloadAfterDelete) {
        table.ajax.reload(null, false);
      }
      // if we couldn't delete the items, re-enable the buttons for the rows
      // that are still selected. A search can have taken them away meanwhile.
      if (err) {
        disableButtons(!table.rows({selected: true}).count());
      }
      // The page's other selection buttons follow too: after a delete the
      // rows are gone and nothing is selected; after a refusal the same rows
      // are still selected.
      if (typeof opts.onSelect === 'function') {
        opts.onSelect(err ? table.rows({selected: true}) : table.rows([]), table);
      }
      fogSyncActionBox(table);
    }, $.isEmptyObject(deleteOpts) ? undefined : deleteOpts);
  });

  return table;
};
// Standard "General" edit-tab wiring, duplicated across every *.edit.js:
//   - the form's submit event is suppressed (buttons drive it);
//   - the save button disables itself + the delete button, runs processForm,
//     re-enables both, and on success refreshes the page title (and #pageTitle
//     text) from the renamed entity;
//   - the delete button opens the confirm modal, whose confirm button issues
//     the delete apiCall and redirects back to the list.
//
// opts.formSel          - required; the general <form> selector.
// opts.nameInputSel     - the name field whose value drives the title refresh.
//                         Omit for pages with no renameable title
//                         to skip all rename/title handling.
// opts.sendBtn          - save button   (default '#general-send').
// opts.deleteBtn        - delete button (default '#general-delete').
// opts.deleteModal      - confirm modal (default '#deleteModal').
// opts.confirmSel       - modal confirm button (default '#confirmDeleteModal').
// opts.updateTitle      - refresh document.title on rename (default true;
//                         storagegroup passes false to keep its existing
//                         behavior of only updating #pageTitle text).
// opts.trimName         - trim the name value before using it (ipxe/user).
// opts.processTarget    - processForm's field selector (printer: ':input:visible').
// opts.deleteOpts       - function evaluated at confirm-time returning the opts
//                         object for the delete apiCall (group/image/snapin read
//                         their andHosts/andFile checkbox live here).
// opts.onRenameSuccess  - function(newName, oldName) called after a successful
//                         save, before originalName advances, for page-specific
//                         follow-up (user display name, printer #printercopy).
// opts.onSuccess        - function(data) called after every successful save, for
//                         page state the save changed (snapin file selector).
$.registerGeneralTab = function(opts) {
  opts = opts || {};
  var nameInput = opts.nameInputSel ? $(opts.nameInputSel) : null,
    form = $(opts.formSel),
    sendBtn = $(opts.sendBtn || '#general-send'),
    deleteBtn = $(opts.deleteBtn || '#general-delete'),
    deleteModal = $(opts.deleteModal || '#deleteModal'),
    deleteConfirm = $(opts.confirmSel || '#confirmDeleteModal'),
    updateTitle = opts.updateTitle !== false,
    trimName = opts.trimName === true,
    originalName = nameInput ? nameInput.val() : null;

  function readName() {
    var v = nameInput.val();
    return trimName ? v.trim() : v;
  }
  function refreshTitle(newName) {
    if (!updateTitle) {
      return;
    }
    fogRenameTitle(originalName, newName);
  }

  form.on('submit', function(e) {
    e.preventDefault();
  });
  sendBtn.on('click', function() {
    sendBtn.prop('disabled', true);
    deleteBtn.prop('disabled', true);
    form.processForm(function(err, data) {
      sendBtn.prop('disabled', false);
      deleteBtn.prop('disabled', false);
      if (err) {
        return;
      }
      if (nameInput) {
        var newName = readName();
        refreshTitle(newName);
        if (typeof opts.onRenameSuccess === 'function') {
          opts.onRenameSuccess(newName, originalName);
        }
        originalName = newName;
      }
      if (typeof opts.onSuccess === 'function') {
        opts.onSuccess(data);
      }
    }, opts.processTarget);
  });
  deleteBtn.on('click', function() {
    deleteModal.modal('show');
  });
  deleteConfirm.on('click', function() {
    var action = '../management/index.php?node=' + Common.node
        + '&sub=delete&id=' + Common.id,
      delOpts = (typeof opts.deleteOpts === 'function') ? opts.deleteOpts() : null;
    // One request per confirm; re-enabled once the modal has hidden, so a
    // click in the rest of the show fade sends nothing. The callback below
    // always calls $.hideModal, so hidden always fires.
    if (deleteConfirm.prop('disabled')) {
      return;
    }
    deleteConfirm.prop('disabled', true);
    deleteModal.one('hidden.bs.modal', function() {
      deleteConfirm.prop('disabled', false);
    });
    $.apiCall('post', action, delOpts, function(err) {
      $.hideModal(deleteModal);
      if (err) {
        return;
      }
      $.carryToasts();
      window.location = '../management/index.php?node='
        + Common.node + '&sub=list';
    });
  });
};
// -----------------------------------------------------------------------
// $.registerAssociationTab(opts) - wire a standard "associated items" tab.
//
// Nearly every edit page carries one or more association tabs built from the
// same skeleton: an Add-selected button, a Remove-selected button that opens a
// confirm modal, a server-side DataTable with a per-row "associated" checkbox,
// and per-row checkbox toggles that POST immediately. Only the slug, the modal
// item name, the list endpoint, and (rarely) the sort/columns differ. This owns
// that skeleton so each tab is a single call.
//
// Element / endpoint conventions, all derived from opts.slug / opts.item:
//   table          #{slug}-table
//   add button     #{slug}-send      (carries method= and action= for the POST)
//   remove button  #{slug}-remove
//   delete modal   #{item}DelModal
//   confirm button #confirm{item}DeleteModal
//   list endpoint  ?node={Common.node}&sub={opts.sub}&id={Common.id}
//
// opts.slug        - required; the tab slug (e.g. 'site-host', 'user-role').
// opts.item        - required; the modal item type (e.g. 'host', 'user') keying
//                    #{item}DelModal / #confirm{item}DeleteModal. Not always the
//                    slug's suffix (usergroup-member's item is 'user').
// opts.sub         - required unless opts.url is given; the list endpoint sub
//                    (e.g. 'getHostsList').
// opts.url         - optional full list endpoint, replacing the derived one.
//                    Needed by a PLUGIN tab injected onto a core page: the
//                    derived URL points at the page's own node, and a plugin
//                    cannot add a sub method to a core page class, so its
//                    table has to be served from the plugin's own node. Core
//                    tabs should leave this unset and keep the convention.
// opts.order       - optional initial sort override (default is the
//                    association column ascending, then column 0 — associated
//                    rows first, then name).
// opts.columns     - optional DataTables columns (default the standard
//                    mainLink + association pair; ou passes a {data:'name'} col0
//                    it renders as a host link via opts.columnDefs).
// opts.columnDefs  - optional extra column defs, merged BEFORE the built-in
//                    associated-checkbox renderer on the association column.
// opts.checkboxRender - optional function(row) returning the FULL HTML for the
//                    association column cell, replacing the built-in plain
//                    checkbox. For tabs whose cell is not a simple on/off box
//                    (group's tri-state All/Some/None badge + host drill-down).
//                    The returned markup must still carry an
//                    input.associated[value=row.id] so the toggle/add/remove
//                    plumbing keeps working -- UNLESS the tab commits the
//                    cell itself, as host-module does: its cell is a
//                    three-state select (ADR 0038) and there is no checkbox
//                    to toggle, so it binds its own change handler in
//                    onDraw. The Add/Remove buttons are unaffected either
//                    way; they read DataTables' row selection, not this
//                    cell.
// opts.onDraw      - optional function(table) run at the end of every table
//                    redraw, after the checkbox styling/binding and button
//                    enable/disable. For tabs that mirror a side panel off the
//                    association state (host-printer's default-printer selector).
// opts.afterCommit - optional function() run after a successful add, remove, or
//                    per-row toggle commit. For tabs whose side panel must
//                    refresh once the association save lands (host-snapin's run
//                    order). Passed through as $.checkItemUpdate's done callback.
// opts.allowAdd    - optional; default true. Pass false to lock the add side
//                    (the bundle tabs when a grantor is outside the user's
//                    sites): "Add selected" stays disabled and an unassociated
//                    checkbox is rendered disabled, so no add can be started.
//                    Remove and a ticked box are unaffected. The server still
//                    refuses the add; this only tells the user first.
// opts.allowRemove - optional; default true. Pass false for a tab whose
//                    membership is a single-valued property of the row rather
//                    than a link row, so it can be repointed but not broken --
//                    a storage node's group. There are TWO ways to remove on a
//                    normal tab and hiding the button only closes one: an
//                    already-associated checkbox, when unticked, posts the same
//                    confirmdel/remitems on its own. So this also renders such
//                    a checkbox disabled. The matching renderAssocTab()
//                    argument suppresses the button and its confirm modal, and
//                    the two must agree -- a tab that hides the button while
//                    leaving the checkbox live still offers the operation.
// opts.single      - optional; a column that marks one row with a badge, and a
//                    button that moves the badge to the ticked row. The server
//                    draws the column and the button: the $single argument of
//                    renderAssocTab(). The badge text is the heading text.
//   field     - the row field that is true for the row with the badge.
//   button    - the selector of the button. Its data-hint says which row to
//               tick, and shows only while a row is ticked.
//   flag      - the name of the post field that is always 1.
//   value     - the name of the post field that holds the ID of the row.
//   ask       - optional function(row, post), run in place of the post. It
//               calls post(done) to go on, and done(err) runs after the
//               answer. See $.singleDialog().
//   lockTitle - optional title. The checkbox of the row with the badge is then
//               off, with this title, while another row is associated. It needs
//               recordsAssociated in the answer of the list.
//   note      - optional selector of a note that shows the name of that row,
//               while exactly one loaded row has the badge.
// Returns the DataTable API instance.
$.registerAssociationTab = function(opts) {
  opts = opts || {};
  var slug = opts.slug,
    item = opts.item,
    tableSel = '#' + slug + '-table',
    updateBtn = $('#' + slug + '-send'),
    removeBtn = $('#' + slug + '-remove'),
    deleteModal = $('#' + item + 'DelModal'),
    deleteConfirm = $('#confirm' + item + 'DeleteModal'),
    // data-remove-locked: the server rendered Remove locked (a bundle with a
    // grantor outside the user's sites), so no ticked box can be unticked.
    removeLocked = removeBtn.attr('data-remove-locked') === '1',
    allowRemove = opts.allowRemove !== false && !removeLocked,
    allowAdd = opts.allowAdd !== false,
    single = opts.single,
    singleBtn = $(single ? single.button : []),
    singleHint = singleBtn.attr('data-hint'),
    singlePosts = false,
    columns = withSingleColumn(opts.columns || [{data: 'mainLink'}, {data: 'association'}]),
    checkboxRender = opts.checkboxRender || function(row) {
      var associated = row.association === 'associated',
        checkval = associated ? ' checked' : '',
        // Ticking still works -- that is the repoint. Unticking is what has
        // no meaning, and it is a live commit path, not just a display state.
        // A locked add (allowAdd false) is the reverse: an unticked box is
        // an add, so it is rendered disabled.
        lockval = ((associated && !allowRemove) || (!associated && !allowAdd))
          ? ' disabled' : '';
      return '<div class="form-check">'
        + '<input type="checkbox" class="associated" name="associate[]" id="'
        + slug + '-associate-' + row.id
        + '" value="' + row.id + '"'
        + checkval
        + lockval
        + '/>'
        + '</div>';
    },
    columnDefs = (opts.columnDefs || []).concat([{
      render: function(data, type, row) {
        return checkboxRender(row);
      },
      targets: columns.length - 1
    }]);

  function disableButtons(disable) {
    // A locked add stays disabled whatever is selected.
    updateBtn.prop('disabled', disable || !allowAdd);
    removeBtn.prop('disabled', disable || removeLocked);
  }
  function onSelect(selected) {
    disableButtons(selected.count() == 0);
    if (single) {
      singleSelect(selected);
    }
  }
  function onCheckboxSelect(e) {
    var box = this,
      commit = function() {
        $.checkItemUpdate(table, box, e, updateBtn, undefined, opts.afterCommit);
      };
    if (!box.checked) {
      commit();
      return;
    }
    // A cancel puts the box back. Setting the property sends no request.
    askAdd(commit, function() {
      box.checked = false;
    });
  }
  // opts.confirmAdd: ask in that dialog before an add
  // (FOGPageRender::addDialog()).
  function askAdd(go, cancel) {
    if (!opts.confirmAdd) {
      go();
      return;
    }
    var dialog = $(opts.confirmAdd),
      confirmed = false;
    dialog.off('hidden.bs.modal.fogadd').one('hidden.bs.modal.fogadd', function() {
      if (!confirmed && cancel) {
        cancel();
      }
    });
    $(opts.confirmAdd + '-confirm').off('click.fogadd').one('click.fogadd', function(ev) {
      ev.preventDefault();
      confirmed = true;
      $.hideModal(dialog);
      go();
    });
    dialog.modal('show');
  }

  // The column of opts.single goes before the association column.
  function withSingleColumn(list) {
    if (!single) {
      return list;
    }
    var at = list.length - 1,
      badge = '<span class="badge text-bg-primary">'
        + $.escapeHtml($(tableSel + ' thead th').eq(at).text().trim()) + '</span>';
    return list.slice(0, at).concat([{
      data: single.field,
      orderable: false,
      searchable: false,
      render: function(has) {
        return has ? badge : '';
      }
    }], list.slice(at));
  }
  function singleRows() {
    return table.rows().data().toArray().filter(function(row) {
      return row[single.field];
    });
  }
  // The button is on for one associated row that is not the only one with the
  // badge.
  function singleSelect(selected) {
    var rows = selected.data().toArray(),
      row = rows[0],
      on = rows.length === 1 && row.association === 'associated'
        && !(row[single.field] && singleRows().length === 1);
    // With no ticked row the hint of the whole button row shows.
    singleBtn.prop('disabled', singlePosts || !on)
      .attr('data-hint', rows.length ? singleHint : null);
  }
  function singlePost(row, done) {
    var body = {};
    body[single.flag] = 1;
    body[single.value] = row.id;
    singlePosts = true;
    singleBtn.prop('disabled', true);
    $.apiCall(singleBtn.attr('method'), singleBtn.attr('action'), body, function(err) {
      singlePosts = false;
      if (!err) {
        // In this order: a draw ticks the rows again that were ticked when it
        // started.
        table.rows({selected: true}).deselect();
        table.draw(false);
      }
      singleSelect(table.rows({selected: true}));
      if (done) {
        done(err);
      }
      if (!err && typeof opts.afterCommit === 'function') {
        opts.afterCommit();
      }
    });
  }
  function singleDraw() {
    var rows = singleRows(),
      json = table.ajax.json();
    // recordsAssociated counts every row, and not only the loaded ones.
    if (single.lockTitle && json && json.recordsAssociated > 1) {
      rows.forEach(function(row) {
        $('#' + slug + '-associate-' + row.id)
          .prop('disabled', true)
          .attr('title', single.lockTitle);
      });
    }
    if (single.note && rows.length === 1) {
      $(single.note).text(rows[0].name);
    }
  }
  singleBtn.on('click', function(e) {
    e.preventDefault();
    var row = table.rows({selected: true}).data()[0];
    if (single.ask) {
      single.ask(row, function(done) {
        singlePost(row, done);
      });
    } else {
      singlePost(row);
    }
  });

  // The association column is not always index 1 -- the LDAP group tabs put a
  // directory-server column between the name and it -- so find it rather than
  // assume. Ascending puts 'associated' ahead of 'dissociated'.
  var assocIdx = columns.length - 1;
  for (var ci = 0; ci < columns.length; ci++) {
    if (columns[ci].data === 'association') {
      assocIdx = ci;
      break;
    }
  }

  // The association column is ALWAYS the first sort key (#2213). It used to be
  // only the default: a click on any other heading replaced the whole order,
  // associated and dissociated rows mixed, and a row just removed stayed where
  // it was with its box unticked. orderFixed.pre puts it ahead of whatever the
  // user sorts by, so a click on Name sorts within each block instead.
  //
  // DataTables would let a click on this heading add it to the user's order
  // as well, behind the fixed copy, where it does nothing. So the heading is
  // not orderable to DataTables, and a click flips the fixed direction itself
  // (assocHeaderClick below). Ascending puts 'associated' first.
  var assocDir = 'asc',
    defaultSortIdx = (assocIdx === 0 && columns.length > 1) ? 1 : 0;

  // By data name, not by the index above: ColReorder can move the column.
  function currentAssocIdx() {
    var idx = -1;
    table.columns().every(function(i) {
      if (this.dataSrc() === 'association') {
        idx = i;
      }
    });
    return idx;
  }
  function applyAssocFixed() {
    var idx = currentAssocIdx();
    if (idx < 0) {
      return;
    }
    table.order.fixed({pre: [[idx, assocDir]]});
  }

  var table = $(tableSel).registerTable(onSelect, {
    order: opts.order || [[defaultSortIdx, 'asc']],
    orderFixed: {pre: [[assocIdx, assocDir]]},
    columns: columns,
    rowId: 'id',
    columnDefs: columnDefs.concat([{orderable: false, targets: assocIdx}]),
    processing: true,
    serverSide: true,
    ajax: {
      url: opts.url
        || ('../management/index.php?node=' + Common.node
          + '&sub=' + opts.sub + '&id=' + Common.id),
      type: 'post'
    }
  });

  // FOGManagerController::order() skips every column the request marks as
  // not orderable, so without this the server would drop the fixed sort.
  table.on('preXhr.dt', function(e, settings, data) {
    for (var i = 0; i < (data.columns || []).length; i++) {
      if (data.columns[i].data === 'association') {
        data.columns[i].orderable = true;
      }
    }
  });

  // The info card's count for this tab (data-note-assoc="{slug}", declared
  // server side in $noteSources). Every list response carries the number of
  // associated items as recordsAssociated, so the note follows an add or a
  // remove instead of going stale until reload. Only the number text is
  // written. A tab whose page has no such note finds nothing and does
  // nothing. Namespaced and cleared first so a re-init does not stack one.
  table.off('xhr.dt.fogassoccount').on('xhr.dt.fogassoccount', function(e, settings, json) {
    if (!json || typeof json.recordsAssociated !== 'number') {
      return;
    }
    $('#edit-info-card [data-note-assoc="' + slug + '"]')
      .text(String(json.recordsAssociated))
      .trigger('fog:assoccount', [json.recordsAssociated]);
  });

  // The direction persists with the rest of the layout (stateSaveCallback in
  // registerTable keeps any key it is not told to strip).
  table.on('stateSaveParams.dt', function(e, settings, data) {
    data.fogAssocDir = assocDir;
  });
  table.on('init.dt', function() {
    var loaded = table.state.loaded(),
      idx = currentAssocIdx(),
      before = JSON.stringify(table.order()),
      rest;
    if (loaded && (loaded.fogAssocDir === 'asc' || loaded.fogAssocDir === 'desc')) {
      assocDir = loaded.fogAssocDir;
    }
    // A layout saved before this change carries the association column in
    // the user's order. Drop it: the fixed copy already sorts by it.
    rest = table.order().filter(function(o) {
      return o[0] !== idx;
    });
    applyAssocFixed();
    if (assocDir !== 'asc' || JSON.stringify(rest) !== before) {
      table.order(rest).draw(false);
    }
    // Bound here, on the wrapper. Before init, neither table().header() nor
    // table().container() is the element the user ends up clicking -- the
    // layout is still being built -- and a handler bound to either never
    // fires.
    $(table.table().container())
      .off('.fogassoc')
      .on('click.fogassoc keydown.fogassoc', 'thead th', assocHeaderClick);
  });
  // A dragged column keeps its sort.
  table.on('columns-reordered.dt', function() {
    applyAssocFixed();
  });

  // The heading cell is found by DataTables' own data-dt-column attribute,
  // not by column().header(): that throws once the column-search row has
  // been added to the header, because it looks the cell up in a header row
  // DataTables does not know the layout of. The search row's cells carry no
  // such attribute, so a click in a search box is not mistaken for this.
  function assocHeading(idx) {
    return $(table.table().header()).find('th[data-dt-column="' + idx + '"]');
  }
  function assocHeaderClick(e) {
    var idx = currentAssocIdx();
    if (idx < 0 || !assocHeading(idx).is(this)) {
      return;
    }
    if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') {
      return;
    }
    e.preventDefault();
    assocDir = (assocDir === 'asc') ? 'desc' : 'asc';
    applyAssocFixed();
    table.draw(false);
  }
  // Not orderable means DataTables gives the heading no tab stop. Set on
  // every draw: a set made once at init is gone by the next visit's draw.
  table.on('draw.dt', function() {
    assocHeading(currentAssocIdx()).attr('tabindex', 0);
  });

  updateBtn.on('click', function(e) {
    e.preventDefault();
    var method = $(this).attr('method'),
      action = $(this).attr('action'),
      ids = $.getSelectedIds(table);
    askAdd(function() {
      $.apiCall(method, action, {
        confirmadd: 1,
        additems: ids
      }, function(err) {
        disableButtons(false);
        if (err) {
          return;
        }
        table.draw(false);
        table.rows({selected: true}).deselect();
        if (typeof opts.afterCommit === 'function') {
          opts.afterCommit();
        }
      });
    });
  });

  removeBtn.on('click', function(e) {
    e.preventDefault();
    deleteModal.modal('show');
  });

  deleteConfirm.on('click', function() {
    // One request per confirm: a double-click sent the removal twice, and
    // the second identical refusal toast tripped Bootstrap (#2723).
    if (deleteConfirm.prop('disabled')) {
      return;
    }
    deleteConfirm.prop('disabled', true);
    // Re-enable once the modal has HIDDEN, not when the request returns: a
    // click in the rest of the show fade must not send a second POST. The
    // callback below always calls $.hideModal, so hidden always fires.
    deleteModal.one('hidden.bs.modal', function() {
      deleteConfirm.prop('disabled', false);
    });
    $.deleteAssociated(table, updateBtn.attr('action'), function(err) {
      // A refusal can answer before the show fade ends, and Bootstrap 5
      // drops a hide() inside that fade: $.hideModal waits it out.
      $.hideModal(deleteModal);
      if (err) {
        return;
      }
      table.draw(false);
      table.rows({selected: true}).deselect();
      if (typeof opts.afterCommit === 'function') {
        opts.afterCommit();
      }
    });
  });

  table.on('draw', function() {
    Common.iCheck(tableSel + ' input');
    // .off() before .on() so repeat draw events (responsive recalc, column
    // adjust) don't stack duplicate change handlers on the same checkbox and
    // fire N commit toasts per toggle. Mirrors the pre-factory setupHostAssoc.
    $(tableSel + ' input.associated')
      .off('change', onCheckboxSelect)
      .on('change', onCheckboxSelect);
    // A cell control saves on change. The server hides Add selected from a user
    // who may not edit (EDIT_LOCKED_BUTTONS), so the cells lock with it.
    if (updateBtn.hasClass('d-none')) {
      $(tableSel + ' tbody :input').prop('disabled', true);
    }
    if (single) {
      singleDraw();
    }
    onSelect(table.rows({selected: true}));
    if (typeof opts.onDraw === 'function') {
      opts.onDraw(table);
    }
  });

  return table;
};
// -----------------------------------------------------------------------
// $.singleDialog(modal) - returns the `ask` function of opts.single above, for
// the dialog that FOGPageRender::singleDialog() draws. The dialog closes after a
// success, and stays open after a refusal.
$.singleDialog = function(modal) {
  var dialog = $(modal),
    text = dialog.find('[data-text]'),
    confirm = $(modal + '-confirm'),
    post;
  confirm.on('click', function(e) {
    e.preventDefault();
    confirm.prop('disabled', true);
    post(function(err) {
      if (err) {
        confirm.prop('disabled', false);
        return;
      }
      $.hideModal(dialog);
    });
  });
  return function(row, go) {
    post = go;
    // Off until now after a success, so a click in the fade posts nothing.
    confirm.prop('disabled', false);
    text.text(text.attr('data-text').split('%1$s').join(row.name));
    dialog.modal('show');
  };
};
// -----------------------------------------------------------------------
// $.registerSiteGrantTab(slug) - the association tab that lists the sites a
// role or a user group grants. The server refuses a change of a site that the
// user may not manage, and a post that names one such site is refused whole.
// Those rows carry `locked` (FOGPageRender::siteLockColumn()): their checkbox
// is disabled, and they cannot stay selected for Add or Remove selected.
// Returns the DataTable API instance.
$.registerSiteGrantTab = function(slug) {
  var table = $.registerAssociationTab({
    slug: slug,
    item: 'site',
    sub: 'getSitesList',
    onDraw: function(dt) {
      dt.rows().data().each(function(row) {
        if (row.locked) {
          $('#' + slug + '-associate-' + row.id).prop('disabled', true);
        }
      });
    }
  });
  table.on('select', function(e, dt, type) {
    if (type !== 'row') {
      return;
    }
    dt.rows(function(idx, row) {
      return row.locked === true;
    }, {selected: true}).deselect();
  });
  return table;
};
// -----------------------------------------------------------------------
// $.registerOrderList(opts) - a run-order list with Move up / Move down and a
// Save order button, for an association tab whose items carry a sequence (the
// bundle tabs, #2707). Same markup and behavior as the host and group snapin
// order cards, which keep their own copies; the bundle order lists share this
// helper. No timers: the list loads on registration and
// after the owning tab commits, through the returned load().
//
// opts.list   - the <ol> selector (the server draws it).
// opts.save   - the Save order button selector. Its method and action
//               attributes carry the tab's update URL.
// opts.sub    - the page sub that answers {data: [{id, name}, ...]}.
// opts.field  - the POST field the ordered id list is sent under.
// opts.empty  - the text shown when the list is empty.
// opts.node   - optional; the node of the page. Default Common.node.
// Returns {load: function}.
$.registerOrderList = function(opts) {
  var list = $(opts.list),
    saveBtn = $(opts.save),
    // data-items-locked: the server locked the bundle's items (a grantor is
    // outside the user's sites), so Save stays disabled and the arrows go.
    locked = saveBtn.attr('data-items-locked') === '1',
    node = opts.node || Common.node;

  if (!list.length) {
    return {load: $.noop};
  }

  function positions() {
    list.children('li').each(function(i) {
      $(this).find('.order-pos').text((i + 1) + '. ');
    });
  }

  function render(items) {
    list.empty();
    if (!items || items.length === 0) {
      list.append(
        $('<li>', {'class': 'list-group-item text-muted'}).text(opts.empty)
      );
      saveBtn.prop('disabled', true);
      return;
    }
    saveBtn.prop('disabled', locked);
    $.each(items, function(i, item) {
      var controls = locked ? $('<span>') : $('<span>', {'class': 'float-end'}).append(
        $('<button>', {
          'type': 'button',
          'class': 'btn btn-sm btn-secondary order-up',
          'title': 'Move up'
        }).append($('<i>', {'class': 'fas fa-arrow-up'})),
        ' ',
        $('<button>', {
          'type': 'button',
          'class': 'btn btn-sm btn-secondary order-down',
          'title': 'Move down'
        }).append($('<i>', {'class': 'fas fa-arrow-down'}))
      );
      list.append(
        $('<li>', {'class': 'list-group-item', 'data-id': item.id}).append(
          $('<span>', {'class': 'order-pos'}),
          $('<span>', {'class': 'order-name'}).text(item.name),
          controls
        )
      );
    });
    positions();
  }

  function load() {
    $.ajax({
      url: '../management/index.php?node=' + node
        + '&sub=' + opts.sub + '&id=' + Common.id,
      dataType: 'json',
      success: function(data) {
        render(data && data.data ? data.data : []);
      }
    });
  }

  list.on('click', '.order-up', function(e) {
    e.preventDefault();
    var li = $(this).closest('li'),
      prev = li.prev('li');
    if (prev.length) {
      li.insertBefore(prev);
      positions();
    }
  });

  list.on('click', '.order-down', function(e) {
    e.preventDefault();
    var li = $(this).closest('li'),
      next = li.next('li');
    if (next.length) {
      li.insertAfter(next);
      positions();
    }
  });

  saveBtn.on('click', function(e) {
    e.preventDefault();
    var order = [],
      data = {};
    list.children('li').each(function() {
      var id = $(this).attr('data-id');
      if (id) {
        order.push(id);
      }
    });
    if (order.length === 0) {
      return;
    }
    data[opts.field] = order;
    $.apiCall($(this).attr('method'), $(this).attr('action'), data);
  });

  load();
  return {load: load};
};
// Puts `prefix` on the ids and label targets of a form fetched into another
// page, names the form `prefix` + 'realform', and records the prefix on it.
// name is what the POST reads and does not change.
function prefixFormIds(form, prefix) {
  form.attr({
    'id': prefix + 'realform',
    'data-id-prefix': prefix
  });
  form.find('[id]').each(function() {
    var el = $(this),
      oldId = el.attr('id'),
      newId = prefix + oldId;
    form.find('label[for="' + oldId + '"]').attr('for', newId);
    el.attr('id', newId);
    // A boot-file picker names the input it writes into by its id.
    form.find('[data-target="' + oldId + '"]').attr('data-target', newId);
  });
}
// The create session dialog of the image list, the image edit page and the
// Tasks tab (ImageManagement::sessionCreateDialog()). Returns open(image,
// label), which fetches the form each time, so the images and generations are
// current. image is the id to choose, or nothing; label is its picker text,
// used for a disabled image, which the form does not offer: it is added, so
// that the server's refusal shows. onCreated runs after a session is made.
$.registerSessionCreate = function(onCreated) {
  var modal = $('#session-create-modal'),
    holder = $('#session-create-holder'),
    confirmBtn = $('#session-create-confirm'),
    // Bumped on every open and close, so a late reply draws nothing.
    seq = 0;

  modal.on('hidden.bs.modal', function() {
    seq++;
    holder.empty();
  });
  confirmBtn.on('click', function(e) {
    e.preventDefault();
    var form = holder.find('form'),
      mine = seq;
    if (!form.length) {
      return;
    }
    confirmBtn.prop('disabled', true);
    form.processForm(function(err) {
      // A late answer leaves a dialog that was opened since alone.
      if (mine === seq) {
        confirmBtn.prop('disabled', false);
        if (!err) {
          $.hideModal(modal);
        }
      }
      if (err) {
        return;
      }
      if (typeof onCreated === 'function') {
        onCreated();
      }
    });
  });

  return function(image, label) {
    var mine = ++seq,
      failed = function() {
        holder.setLoading(false);
        $.notify('Error', 'Could not load the create form.', 'error');
      };
    holder.empty();
    confirmBtn.prop('disabled', true);
    modal.modal('show');
    holder.setLoading(true);
    $.get(
      '../management/index.php?node=image&sub=sessionCreateModal',
      function(html) {
        if (mine !== seq) {
          return;
        }
        var form = $('<div/>').html(html).find('#session-create-form');
        if (!form.length) {
          failed();
          return;
        }
        holder.setLoading(false);
        prefixFormIds(form, 'mcast-');
        holder.html(form);
        Common.iCheck();
        var select = form.find('[name="image"]');
        select.select2({width: '100%', dropdownParent: modal});
        if (image) {
          if (!select.find('option[value="' + parseInt(image, 10) + '"]').length) {
            select.append(new Option(label, image));
          }
          select.val(String(image)).trigger('change');
        }
        // Binds and fills the generations of the chosen image.
        $.bindMulticastGeneration(form);
        form.on('submit', function(ev) {
          ev.preventDefault();
        });
        confirmBtn.prop('disabled', false);
      }
    ).fail(function() {
      if (mine === seq) {
        failed();
      }
    });
  };
};
// "API Only Account" hides and disables the password fields: that is the rule
// on each field (fog.conditional.fields.js). What the rule does not do is
// clear them, so that re-ticking the box cannot bring back a half-typed
// password, or leave an error against a row nobody can see.
//
// Here and not in the user page's own script: the create-and-associate modal
// shows the same form on other pages. The fields are matched by name, which
// the modal's id prefix does not change.
$(document).on('change', 'input[name="apionly"]', function() {
  if (!$(this).is(':checked')) {
    return;
  }
  $(this).closest('form').find('[name="password"], [name="password_name"]')
    .val('')
    .removeClass('is-invalid')
    // validateForm() inserts the message directly after the input.
    .next('span.invalid-feedback').remove();
});
// -----------------------------------------------------------------------
// wireCreateModal(slug, opts) - the machinery behind the "Create New X" button
// and modal that renderAssocCreate() adds to a tab, so the thing being
// associated can be created without leaving the page.
//
// Two-request flow, both against endpoints that already exist:
//   1. GET  ?node={createNode}&sub=addModal - the REAL create form, fetched
//      into the empty modal on first open. Fetched rather than duplicated here
//      so the fields (including any a plugin injects via {NODE}_ADD_FIELDS)
//      can never drift from the create page's own.
//   2. The form's own action (?node={createNode}&sub=add, which the page
//      manager routes to addPost() on POST) via processForm() -- the same call
//      the node's list page makes from its own create modal, so validation,
//      CSRF and error reporting all stay on one path. It answers with the
//      created entity under `object` (see FOGPagePost::attachCreatedObject).
//
// What happens with that created object is the ONE thing that differs between
// the two tab shapes, so it is the one thing this does not decide: it hands the
// object to opts.onCreated and lets the caller associate it. An association
// GRID adds it by POSTing additems[] ($.registerCreateAndAssociate); a single
// DROPDOWN tab adds it by selecting the new option and committing the tab's own
// form ($.registerCreateAndSelect). Everything either side of that -- the lazy
// fetch, the id namespacing, Enter-to-submit, validation state, the reset -- is
// identical, and lives here once.
//
// If the create succeeds but no `object` comes back, the association is
// skipped and the user is told: better a half-done step they can see than a
// silent one.
//
// slug - the tab slug (e.g. 'host-group'), matching the button and modal ids.
// opts.onCreated(obj, done) - required; associate obj, then call done() to
//      close the modal and reset the create form for the next one.
// opts.onSkipped - optional; run when the create succeeded but gave us no
//      object to associate (the grid still wants a redraw so the new row shows).
// opts.orphanMessage - required; what to tell the user in that case.
// opts.onForm   - optional callback(form) run once, right after the fetched form
//      is in the DOM. Some create forms are not inert markup: the printer form's
//      type sections and the snapin form's command builder are driven by JS that
//      normally runs on the node's own page, and that JS does not travel with a
//      fetched fragment. The tab passes its node's initializer here rather than
//      this helper carrying a node->initializer map, which would make a shared
//      helper grow a branch per node and put plugin nodes out of reach.
// opts.validate - optional processForm() validate filter, mirroring
//      wireCreateForm({selector}). The printer form needs ':input:visible'
//      because its hidden type sections must not be validated; forms with
//      nothing hidden leave it unset and validate everything.
function wireCreateModal(slug, opts) {
  opts = opts || {};
  var onForm = opts.onForm,
    btn = $('#' + slug + '-create'),
    modal = $('#' + slug + '-createModal'),
    holder = $('#' + slug + '-create-form'),
    sendBtn = $('#' + slug + '-create-send'),
    createNode = btn.data('create-node'),
    loaded = false;

  if (!btn.length || !modal.length) {
    return;
  }

  btn.on('click', function(e) {
    e.preventDefault();
    modal.modal('show');
  });

  // Lazily fetch the form the first time the modal is opened, so a tab nobody
  // creates from costs nothing.
  modal.on('show.bs.modal', function() {
    if (loaded) {
      return;
    }
    loaded = true;
    // Off until the form is there. It stays off when the form does not load.
    sendBtn.prop('disabled', true);
    holder.setLoading(true);
    $.get(
      '../management/index.php?node=' + createNode + '&sub=addModal',
      function(html) {
        var parsed = $('<div/>').html(html),
          form = parsed.find('#create-form');
        holder.setLoading(false);
        if (!form.length) {
          loaded = false;
          $.notify('Error', 'Could not load the create form.', 'error');
          return;
        }
        // Namespace the ids. The create form is written for its own page,
        // where it is alone; a modal lives in the edit page's DOM for the
        // life of the page, so its ids can collide -- the group form's
        // kernel/init/dev are also host fields -- and a duplicate id silently
        // steals the host page's own selectors. Only id/for are rewritten;
        // name is what the POST reads and must not change. The form carries
        // the prefix, so a data-show-when rule still finds its controller
        // (fog.conditional.fields.js).
        prefixFormIds(form, slug + '-create-');
        holder.html(form);
        if (window.FogConditionalFields) {
          window.FogConditionalFields.apply();
        }
        // Before the keypress/focus wiring below, because an initializer can
        // change which fields are even visible -- the printer one hides every
        // type section but the selected one -- and focusing a hidden field or
        // binding Enter to it would be wrong.
        if (typeof onForm === 'function') {
          onForm(holder.find('form'));
        }
        sendBtn.prop('disabled', false);
        // Submit on Enter, matching the list page's create modal.
        holder.find(':input:not(textarea)').on('keypress', function(ev) {
          if (ev.which == 13) {
            ev.preventDefault();
            sendBtn.trigger('click');
          }
        });
        // :visible so a form whose initializer hid sections still opens with the
        // caret in a field the user can actually see.
        holder.find(':input:visible:first').trigger('focus');
      }
    ).fail(function(jqXHR) {
      // Let them retry by closing and reopening.
      loaded = false;
      holder.setLoading(false);
      $.notify('Error', $.apiErrorText(jqXHR.responseJSON || {}) || 'Could not load the create form.', 'error');
    });
  });

  // Clear validation state on close so a reopen does not show last time's
  // errors. The values are deliberately kept: a create that failed is usually
  // retried with a small edit, not retyped.
  modal.on('hidden.bs.modal', function() {
    holder.find('.is-invalid').removeClass('is-invalid');
    holder.find('span.invalid-feedback').remove();
  });

  sendBtn.on('click', function(e) {
    e.preventDefault();
    var form = holder.find('form');
    if (!form.length) {
      return;
    }
    sendBtn.prop('disabled', true);
    form.processForm(function(err, data) {
      sendBtn.prop('disabled', false);
      if (err) {
        return;
      }
      // The create already reported success to the user; all that is left is
      // associating what was made, which only the caller knows how to do.
      var obj = (data && data.object) ? data.object : null;
      if (!obj || !obj.id) {
        $.notify('Warning', opts.orphanMessage, 'notice');
        if (typeof opts.onSkipped === 'function') {
          opts.onSkipped();
        }
        $.hideModal(modal);
        return;
      }
      opts.onCreated(obj, function() {
        $.hideModal(modal);
        // Reset only after a clean run, so the next create starts empty.
        if (form[0]) {
          form[0].reset();
          // reset() restores field VALUES but fires no events, so any UI an
          // initializer drives off a select -- the printer type sections, the
          // snapin pack mode -- would be left displaying the previous choice
          // against a reset select. Re-fire change so those handlers re-sync;
          // they only read the current value, so running them again is safe.
          form.find('select').trigger('change');
        }
      });
    }, opts.validate);
  });
}
// $.registerCreateAndAssociate(slug, table, opts) - create-and-associate for an
// association GRID tab. The created id is POSTed to the tab's update URL, i.e.
// the same call "Add selected" makes, so this is not a second write path. The
// grid is redrawn whether or not the association half ran, so the new row shows
// up either way.
//
// slug  - the association tab slug (e.g. 'host-group'), matching the button.
// table - the tab's DataTable API instance, redrawn after a successful create.
// opts  - onForm/validate, passed through to wireCreateModal().
$.registerCreateAndAssociate = function(slug, table, opts) {
  opts = opts || {};
  // The endpoint rides on the button as a data attribute (renderAssocCreate
  // puts it there), so no URL is rebuilt here.
  var assocAction = $('#' + slug + '-create').data('assoc-action');
  wireCreateModal(slug, {
    onForm: opts.onForm,
    validate: opts.validate,
    orphanMessage: 'Created, but it could not be associated automatically. '
      + 'Add it from the list above.',
    onSkipped: function() {
      if (table) {
        table.draw(false);
      }
    },
    onCreated: function(obj, done) {
      $.apiCall('post', assocAction, {
        confirmadd: 1,
        additems: [obj.id]
      }, function() {
        if (table) {
          table.draw(false);
        }
        done();
      });
    }
  });
};
// $.registerSoftwareGrid(opts) - the Software tab of a host or a group: ONE
// DataTable that shows the owner's links in run order (and, on a host, what it
// inherits from its groups), edits them in the browser, and saves them all
// with one click.
//
// The server draws the card (FOGPageRender::renderSoftwareGrid) and answers
// the rows (getSoftwareGrid). Every string rides on a data attribute of
// #{slug}-i18n, because this script cannot call _().
//
// Why this grid is not built by $.fn.registerTable (rule R1 of the grid
// consistency plan, exemption D9): its rows are ordered by hand. RowReorder
// writes the dragged position into each row and redraws, so the table sorts
// on that one field (orderFixed) and offers no header sort, search, paging or
// column menu to fight it. The move handles and arrows are ordering handles,
// not actions, so they are exempt from R2 too. The actions on the rows are
// not: the Action select edits a field, and removing is Remove selected under
// the rows, which asks once for every selected row.
//
// Nothing is written until Save. A change is a field on the row's data object:
//   st      the Action the row will have: '' (inherit), 'present', 'absent'
//   unlink  true when the link will be removed ("Stop managing")
// A row that is not linked (inherited from a group) and has st !== '' will be
// linked with that state. The Link modal and Create write at once, through the
// same additems POST as Save step 1, and reload the grid. A reload keeps the
// edits already made (see reload()), so linking never throws them away.
//
// Save posts to the tab's existing update URL, in two requests that stop on
// the first failure:
//   1. confirmadd/additems (new links) and confirmdel/remitems (stop managing)
//   2. softwareorder[] (drag order of the links that remain) and
//      softwarestate[id] (every remaining link)
// They cannot be one request on a HOST: Host::addSoftware() only stages the
// new rows and save() writes them after the handler returns, while
// setSoftwareOrder()/setSoftwareStates() UPDATE rows, so on one request they
// would touch rows that do not exist yet.
//
// opts.slug - 'host-software' or 'group-software'
// opts.node - 'host' or 'group'
// opts.id   - the owner id
// Returns the DataTable API, so a page can apply the universal search to it.
$.registerSoftwareGrid = function(opts) {
  var slug = opts.slug,
    node = opts.node,
    id = opts.id,
    isHost = node === 'host',
    grid = $('#' + slug + '-grid'),
    i18n = $('#' + slug + '-i18n').data() || {},
    canEdit = grid.attr('data-can-edit') === '1',
    saveBtn = $('#' + slug + '-save'),
    removeSelBtn = $('#' + slug + '-remove-selected'),
    dirtyBadge = $('#' + slug + '-dirty'),
    linkModal = $('#' + slug + '-linkModal'),
    linkSelect = $('#' + slug + '-link-select'),
    removeModal = $('#' + slug + '-removeModal'),
    // The rows the open Remove modal is asking about.
    removing = [],
    available = [],
    // The ids of the linked rows in run order, as the server last sent them.
    origOrder = [],
    columns,
    dt;

  if (!grid.length) {
    return null;
  }

  // Fills {name}-style placeholders in a translated template.
  function fill(tpl, vals) {
    var out = String(tpl || '');
    $.each(vals, function(k, v) {
      out = out.split('{' + k + '}').join(v);
    });
    return out;
  }

  function actionLabel(state) {
    return state === 'absent' ? i18n.uninstall : i18n.install;
  }

  // "-> Install (group Lab PCs)": what an Action of Inherit comes to. It is
  // only shown while the row still says what the server last said, because
  // the server's answer is about the saved state, not an unsaved edit.
  function resolvedText(r) {
    // A group has no parent, so there is nothing to resolve: its Inherit
    // option carries its own wording (inheritGroup) and no arrow text.
    if (r.st !== '' || !isHost) {
      return '';
    }
    if (r.st !== r.state || r.effective === null) {
      return '';
    }
    var action = actionLabel(r.effective);
    if (r.source === 'host') {
      return '→ ' + fill(i18n.tplHost, {action: action});
    }
    if (r.source === 'group') {
      return '→ ' + fill(i18n.tplGroup, {action: action, group: r.sourceName});
    }
    if (r.source === 'bundle') {
      return '→ ' + fill(i18n.tplBundle, {action: action, bundle: r.sourceName});
    }
    // No link set a state: the package default applies. Name the group that
    // grants the entry, when one does.
    if (r.viaName) {
      return '→ ' + fill(i18n.tplPackageVia, {action: action, group: r.viaName});
    }
    return '→ ' + fill(i18n.tplPackage, {action: action});
  }

  // An agent status token as words: 'cannot_run' reads i18n.statusCannotRun.
  // An unknown token is shown as sent.
  function statusLabel(token) {
    var key = 'status' + String(token).replace(/(?:^|_)([a-z])/g, function(m, c) {
      return c.toUpperCase();
    });
    return i18n[key] || token;
  }

  function lastResult(r) {
    var parts = [];
    $.each([r.status ? statusLabel(r.status) : '', r.installedVersion, r.checked], function(i, v) {
      if (v) {
        parts.push(v);
      }
    });
    return parts.length ? parts.join(' ') : '—';
  }

  // True when the row is changed from what the server sent.
  function rowChanged(r) {
    if (r.linked) {
      return r.st !== r.state || r.unlink;
    }
    return r.st !== '';
  }

  // The ids of the linked rows, in the order they show.
  function linkedOrder() {
    var ids = [];
    dt.rows({order: 'applied'}).data().each(function(r) {
      if (r.linked) {
        ids.push(r.id);
      }
    });
    return ids;
  }

  function isDirty() {
    var changed = false;
    dt.rows().data().each(function(r) {
      if (rowChanged(r)) {
        changed = true;
      }
    });
    return changed || linkedOrder().join(',') !== origOrder.join(',');
  }

  function updateDirty() {
    dirtyBadge.toggleClass('d-none', !isDirty());
  }

  function redrawRow(tr) {
    dt.row(tr).invalidate().draw(false);
    updateDirty();
  }

  // Only a link of this page can be removed, and once.
  function removable(r) {
    return r.linked && !r.unlink;
  }

  // The Remove selected button is live while any row is selected.
  function updateBulk() {
    removeSelBtn.prop('disabled', dt.rows({selected: true}).count() < 1);
  }

  // Redraws every row after a change that spans rows.
  function redrawAll() {
    dt.rows().invalidate().draw(false);
    updateDirty();
    updateBulk();
  }

  // Moves a linked row one place, for a keyboard user who cannot drag. It
  // swaps positions with the next linked row, which is what a drop does.
  function moveRow(r, step) {
    var rows = dt.rows({order: 'applied'}).data().toArray(),
      at = $.inArray(r, rows),
      to = at + step,
      tmp;
    // Skip inherited rows and rows marked for removal: neither is numbered,
    // so a swap with one would look like the click did nothing.
    while (to >= 0 && to < rows.length && (!rows[to].linked || rows[to].unlink)) {
      to += step;
    }
    if (at < 0 || to < 0 || to >= rows.length || !rows[to].linked || rows[to].unlink) {
      return;
    }
    tmp = r.pos;
    r.pos = rows[to].pos;
    rows[to].pos = tmp;
    redrawAll();
  }

  columns = [
    {
      data: 'pos',
      width: '8em',
      render: function(d, type, r) {
        if (type !== 'display') {
          return d;
        }
        if (!r.linked) {
          return '';
        }
        var html = '';
        if (canEdit && !r.unlink) {
          html += '<i class="fas fa-grip-vertical text-muted me-1 px-1 sw-handle" title="'
            + $.escapeHtml(i18n.dragTitle) + '"></i>';
        }
        html += '<span class="sw-num"></span>';
        if (canEdit && !r.unlink) {
          // Keyboard access alongside drag.
          html += ' <button type="button" class="btn btn-sm btn-link p-0 '
            + 'sw-up" title="' + $.escapeHtml(i18n.moveUp) + '">'
            + '<i class="fas fa-arrow-up"></i></button>'
            + ' <button type="button" class="btn btn-sm btn-link p-0 '
            + 'sw-down" title="' + $.escapeHtml(i18n.moveDown) + '">'
            + '<i class="fas fa-arrow-down"></i></button>';
        }
        return html;
      }
    },
    {
      data: 'name',
      render: function(d, type, r) {
        if (type !== 'display') {
          return d;
        }
        var html = $.escapeHtml(d);
        if (r.note) {
          html += ' <span class="badge text-bg-secondary">'
            + $.escapeHtml(i18n[r.note]) + '</span>';
        }
        if (r.unlink) {
          html += ' <span class="badge text-bg-warning">'
            + $.escapeHtml(i18n.willUnlink) + '</span> '
            + '<a href="#" class="sw-undo">' + $.escapeHtml(i18n.undo) + '</a>';
        } else if (!r.linked && r.st !== '') {
          html += ' <span class="badge text-bg-info">'
            + $.escapeHtml(i18n.willLink) + '</span>';
        }
        return html;
      }
    },
    {
      data: 'package',
      render: function(d, type) {
        return type === 'display' ? $.escapeHtml(d) : d;
      }
    },
    {
      data: 'backend',
      render: function(d, type) {
        return type === 'display' ? $.escapeHtml(d) : d;
      }
    },
    {
      data: 'st',
      render: function(d, type, r) {
        if (type !== 'display') {
          return d;
        }
        var text = resolvedText(r),
          inherit = isHost ? i18n.inherit : i18n.inheritGroup,
          label = d === '' ? inherit : actionLabel(d),
          html = '';
        if (canEdit) {
          html = '<select class="form-select form-select-sm sw-action '
            // A narrow column squeezes w-auto, and the arrow then covers
            // the label: hold the select to its longest label.
            + 'd-inline-block w-auto" style="min-width: 8.5em"'
            + (r.unlink ? ' disabled' : '') + '>';
          $.each([
            ['', inherit],
            ['present', i18n.install],
            ['absent', i18n.uninstall]
          ], function(i, o) {
            html += '<option value="' + o[0] + '"'
              + (o[0] === d ? ' selected' : '') + '>'
              + $.escapeHtml(o[1]) + '</option>';
          });
          html += '</select>';
        } else {
          html = $.escapeHtml(label);
        }
        if (text) {
          html += ' <span class="text-muted ms-1">' + $.escapeHtml(text) + '</span>';
        }
        return html;
      }
    }
  ];
  if (isHost) {
    columns.push({
      data: 'status',
      render: function(d, type, r) {
        return type === 'display' ? $.escapeHtml(lastResult(r)) : d;
      }
    });
  }
  // No row-action column (R2 of the grid consistency plan): Remove selected
  // under the rows is the one way to remove, for one row or many. A removed
  // package that only keeps its link to show the result is dropped the same
  // way, by answering "Stop managing".

  dt = grid.DataTable({
    data: [],
    columns: columns,
    // Rows are ordered by their position and by nothing else: RowReorder
    // writes the new position into 'pos' and redraws, so the table has to sort
    // on it. No column is orderable, so no header click can fight that.
    orderFixed: [[0, 'asc']],
    // A click on a row selects it, as in every list.
    select: canEdit ? {style: 'multi+shift', info: false} : false,
    columnDefs: [{orderable: false, targets: '_all'}],
    // No default order on top of orderFixed: it would sort column 0 too.
    order: [],
    // Nothing is user-sortable, so no header should show a sort arrow. This
    // DataTables (2.0.8) has no option to hide the arrow orderFixed draws,
    // so drop the empty spans that carry it.
    initComplete: function() {
      $(this.api().table().header()).find('.dt-column-order').remove();
    },
    paging: false,
    info: false,
    dom: 't',
    autoWidth: false,
    language: {emptyTable: i18n.empty},
    rowReorder: canEdit ? {
      dataSrc: 'pos',
      // Only the grip icon. RowReorder takes the mouse press of its handle, so
      // a cell that is the handle gets no click and cannot select its row.
      // The icon is only on a linked row that is not marked for removal.
      selector: '.sw-handle',
      update: true
    } : false,
    rowCallback: function(tr, r) {
      $(tr).toggleClass('text-muted text-decoration-line-through', !!r.unlink);
    },
    drawCallback: function() {
      // Number the rows that will remain, so a row marked for removal does
      // not leave a gap.
      var n = 0;
      this.api().rows({order: 'applied'}).every(function() {
        var r = this.data();
        $(this.node()).find('.sw-num').text(r.linked && !r.unlink ? ++n : '');
      });
    }
  });

  // An inherited row sits after the linked ones and is not movable. A drop
  // that would shift one is refused.
  grid.on('row-reorder.dt', function(e, diff) {
    var i;
    for (i = 0; i < diff.length; i++) {
      if (!dt.row(diff[i].node).data().linked) {
        return false;
      }
    }
  });
  grid.on('row-reordered.dt', updateDirty);

  // Loads the grid. keep=true carries the edits already made across the load
  // (by software id), so a link made from the modal does not lose them.
  function reload(keep) {
    var edits = {},
      order = null;
    if (keep) {
      dt.rows().data().each(function(r) {
        edits[r.id] = {st: r.st, unlink: r.unlink};
      });
      order = linkedOrder();
    }
    $.ajax({
      url: '../management/index.php?node=' + node
        + '&sub=getSoftwareGrid&id=' + id,
      dataType: 'json',
      success: function(res) {
        var rows = (res && res.data) ? res.data : [],
          linked = [],
          other = [];
        available = (res && res.available) ? res.available : [];
        $.each(rows, function(i, r) {
          (r.linked ? linked : other).push(r);
        });
        origOrder = $.map(linked, function(r) {
          return r.id;
        });
        if (order) {
          // Keep the dragged order; anything new goes last.
          linked.sort(function(a, b) {
            var ia = $.inArray(a.id, order),
              ib = $.inArray(b.id, order);
            return (ia < 0 ? 1e6 : ia) - (ib < 0 ? 1e6 : ib);
          });
        }
        $.each(linked.concat(other), function(i, r) {
          // Inherited rows get positions after every linked one.
          r.pos = r.linked ? i + 1 : 1000 + i;
          r.st = r.state;
          r.unlink = false;
          if (edits[r.id]) {
            // An unlink edit carries no Action. If its unlink went through
            // before a later step failed, the row returns as inherited, and
            // carrying the Action it had would mark it "Will link on save".
            // If the unlink did not go through the row is still linked and
            // r.unlink restores the mark.
            if (edits[r.id].unlink) {
              r.unlink = r.linked;
            } else {
              // Safe for an added link: if the add went through, the row is
              // now linked and this Action is an unsaved edit on it (step 2
              // never ran); if the add did not, the row is still inherited
              // and this Action is what "Will link on save" means.
              r.st = edits[r.id].st;
            }
          }
        });
        // Back to the normal empty text after an earlier failed load.
        dt.settings()[0].oLanguage.sEmptyTable = i18n.empty;
        dt.clear().rows.add(linked.concat(other)).draw();
        updateDirty();
        updateBulk();
      },
      error: function(jqXHR) {
        // Say why in the grid, not only in a toast: an empty list would
        // read as "nothing is linked" when the load failed.
        available = [];
        origOrder = [];
        dt.settings()[0].oLanguage.sEmptyTable = i18n.loadFailed;
        dt.clear().draw();
        updateDirty();
        updateBulk();
        $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
      }
    });
  }

  // Posts to the tab's update URL, calling next() on success only.
  // quiet=true raises no success toast, for a step another request follows,
  // so a Save shows one toast and not one per request. A failure always
  // shows.
  function post(data, next, failed, quiet) {
    if (quiet) {
      $.ajax({
        type: 'post',
        url: saveBtn.attr('action'),
        cache: false,
        data: data,
        success: function(res) {
          if (res && res.error) {
            $.notifyFromAPI(res, true);
            failed();
            return;
          }
          next();
        },
        error: function(jqXHR) {
          $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
          failed();
        }
      });
      return;
    }
    $.apiCall(saveBtn.attr('method'), saveBtn.attr('action'), data, function(err, res) {
      if (err || (res && res.error)) {
        failed();
        return;
      }
      next();
    });
  }

  if (canEdit) {
    grid.on('change', 'select.sw-action', function() {
      var tr = $(this).closest('tr');
      dt.row(tr).data().st = this.value;
      redrawRow(tr);
    });

    grid.on('click', '.sw-undo', function(e) {
      e.preventDefault();
      var tr = $(this).closest('tr');
      dt.row(tr).data().unlink = false;
      redrawRow(tr);
    });

    // The Action, the arrows and Undo do their own work. A row that says why
    // it is not a link of this page has nothing to remove.
    grid.on('user-select.dt', function(e, table, type, cell, click) {
      if ($(click.target).closest('a, button, select').length || !removable(dt.row(cell.index().row).data())) {
        e.preventDefault();
      }
    });
    grid.on('select.dt deselect.dt', function() {
      // Shift selects all the rows between two clicks.
      dt.rows(function(i, r) {
        return !removable(r);
      }, {selected: true}).deselect();
      updateBulk();
    });

    grid.on('click', '.sw-up', function() {
      moveRow(dt.row($(this).closest('tr')).data(), -1);
    });

    grid.on('click', '.sw-down', function() {
      moveRow(dt.row($(this).closest('tr')).data(), 1);
    });

    // Remove selected asks what should happen: uninstall, or stop managing.
    // It asks about every selected row, and the answer applies to all of them.
    function askRemove(rows) {
      var names = $.map(rows, function(r) {
        return r.name;
      });
      // An Exclusive host (data-software-level, host grids only) uninstalls
      // what it no longer gets, so "Stop managing (leave installed)" is not
      // an answer there. Read at ask time: the level card can change it.
      var exclusive = grid.attr('data-software-level') === 'exclusive';
      removing = rows;
      $('#' + slug + '-remove-text').text(
        fill(i18n.removeText, {name: names.join(', ')})
        + (exclusive ? ' ' + i18n.removeExclusive : '')
      );
      // A package the host already removed has nothing left to uninstall, so
      // dropping its link is still offered on an Exclusive host (the old
      // Remove link button's rule).
      var allGone = rows.length > 0 && rows.every(function(r) {
        return 'absent' === r.state
          && ('removed' === r.status || 'converged' === r.status);
      });
      $('#' + slug + '-remove-stop').toggle(!exclusive || allGone);
      removeModal.modal('show');
    }
    removeSelBtn.on('click', function() {
      var rows = [];
      dt.rows({order: 'applied', selected: true}).data().each(function(r) {
        if (removable(r)) {
          rows.push(r);
        }
      });
      if (rows.length > 0) {
        askRemove(rows);
      }
    });
    // Applies the answer to the rows asked about, and clears the selection.
    function answerRemove(apply) {
      $.each(removing, function(i, r) {
        apply(r);
      });
      removing = [];
      dt.rows().deselect();
      $.hideModal(removeModal);
      redrawAll();
    }
    $('#' + slug + '-remove-uninstall').on('click', function() {
      answerRemove(function(r) {
        r.st = 'absent';
      });
    });
    $('#' + slug + '-remove-stop').on('click', function() {
      answerRemove(function(r) {
        r.unlink = true;
      });
    });

    // Link modal: a multi-select of what is not linked yet. The dropdown is
    // pinned to the modal, or Bootstrap's focus trap hides it behind it.
    $('#' + slug + '-link').on('click', function() {
      linkModal.modal('show');
    });
    linkModal.on('show.bs.modal', function() {
      linkSelect.empty();
      $.each(available, function(i, s) {
        linkSelect.append(new Option(s.name, s.id, false, false));
      });
      if (!linkSelect.data('select2')) {
        linkSelect.select2({width: '100%', dropdownParent: linkModal});
      }
      linkSelect.val(null).trigger('change');
    });
    $('#' + slug + '-link-send').on('click', function() {
      var ids = linkSelect.val() || [],
        btn = $(this);
      if (ids.length < 1) {
        $.hideModal(linkModal);
        return;
      }
      btn.prop('disabled', true);
      // Saves at once: the same additems POST as Save, then a reload.
      $.apiCall(saveBtn.attr('method'), saveBtn.attr('action'), {
        confirmadd: 1,
        additems: ids
      }, function() {
        btn.prop('disabled', false);
        $.hideModal(linkModal);
        reload(true);
      });
    });

    // Create new: the shared create modal, then the same additems POST.
    $.registerCreateAndAssociate(slug, {
      draw: function() {
        reload(true);
      }
    });

    saveBtn.on('click', function(e) {
      e.preventDefault();
      var add = [],
        rem = [],
        order = [],
        states = {},
        stepOne = {},
        stepTwo = {},
        failed = function() {
          // Keep what was typed; show what the server holds now.
          saveBtn.prop('disabled', false);
          reload(true);
        },
        finish = function() {
          saveBtn.prop('disabled', false);
          reload(false);
        };
      dt.rows({order: 'applied'}).data().each(function(r) {
        if (r.unlink) {
          rem.push(r.id);
        } else if (r.linked) {
          order.push(r.id);
          states[r.id] = r.st;
        } else if (r.st !== '') {
          add.push(r.id);
          order.push(r.id);
          states[r.id] = r.st;
        }
      });
      if (!isDirty()) {
        $.notify(i18n.nothing, '', 'notice');
        return;
      }
      if (add.length > 0) {
        stepOne.confirmadd = 1;
        stepOne.additems = add;
      }
      if (rem.length > 0) {
        stepOne.confirmdel = 1;
        stepOne.remitems = rem;
      }
      if (order.length > 0) {
        stepTwo.softwareorder = order;
        stepTwo.softwarestate = states;
      }
      saveBtn.prop('disabled', true);
      var two = function() {
        if (order.length < 1) {
          finish();
          return;
        }
        post(stepTwo, finish, failed);
      };
      if (add.length > 0 || rem.length > 0) {
        // Quiet when step 2 follows, so the Save raises one toast.
        post(stepOne, two, failed, order.length > 0);
      } else {
        two();
      }
    });
  }

  reload(false);
  return dt;
};
// $.registerCreateAndSelect(slug, opts) - create-and-associate for a tab whose
// association is a single DROPDOWN rather than a grid (the location/site/ou/
// windowskey plugin tabs). The new option is appended and selected, then the
// tab's own Update button is clicked so the association is written by exactly
// the path it would have taken had the admin picked the value by hand.
//
// Clicking the real button rather than POSTing here is deliberate: these tabs
// carry plugin-specific behavior on that button (site/location on a GROUP fans
// the choice out to every member host), and duplicating the submit would mean
// duplicating whatever the plugin does around it.
//
// opts.select - required; the tab's <select>, already resolved.
// opts.send   - required; the tab's Update button, already resolved.
// opts.onForm / opts.validate - passed through to wireCreateModal().
$.registerCreateAndSelect = function(slug, opts) {
  opts = opts || {};
  wireCreateModal(slug, {
    onForm: opts.onForm,
    validate: opts.validate,
    orphanMessage: 'Created, but it could not be selected automatically. '
      + 'Pick it from the list above.',
    onCreated: function(obj, done) {
      // trigger('change') both re-syncs any select2 wrapper and lets anything
      // else watching the field react, exactly as a manual pick would.
      opts.select
        .append($('<option/>', {value: obj.id, text: obj.name || obj.id}))
        .val(obj.id)
        .trigger('change');
      done();
      opts.send.trigger('click');
    }
  });
};
// $.registerSelectTab(opts) - wire a whole single-dropdown association tab.
//
// Nine plugin-injected tabs (location/site/ou on host+group, site on user+
// usergroup, windowskey on image) render the same card: one select, one Update
// button, in a form. Each shipped a near-identical JS file that did nothing but
// processForm() that form. That wiring lives here now, along with the optional
// create-and-select button, so a plugin tab is one call rather than a copy.
//
// opts.slug   - required; the tab slug (e.g. 'host-location'). The form is
//               #{slug}-form and the create button/modal are #{slug}-create*.
// opts.send   - required; the id of the tab's existing Update button
//               (e.g. 'location-send'). Not derived from the slug because these
//               ids predate the convention and are shared across a plugin's
//               tabs -- renaming them would be a bigger change than this.
// opts.select - optional; the select's NAME attribute, defaulting to opts.node.
// opts.node   - optional; the node owning the create form (e.g. 'location').
//               Omit and the tab is wired without a create button. Present but
//               the user lacking {node}.create simply means renderAssocCreate()
//               emitted no button, and the wiring no-ops.
$.registerSelectTab = function(opts) {
  opts = opts || {};
  var form = $('#' + opts.slug + '-form'),
    sendBtn = $('#' + opts.send);
  if (!form.length || !sendBtn.length) {
    return;
  }
  // No submit->preventDefault bind: disableFormDefaults() already blocks the
  // native submit of every form on the page.
  sendBtn.on('click', function() {
    sendBtn.prop('disabled', true);
    form.processForm(function() {
      sendBtn.prop('disabled', false);
    });
  });
  if (opts.node) {
    $.registerCreateAndSelect(opts.slug, {
      // By name, not id: the create modal namespaces every id it pulls in, but
      // never a name, so a name cannot be captured by the fetched form.
      select: form.find('[name="' + (opts.select || opts.node) + '"]'),
      send: sendBtn
    });
  }
};
// $.registerRuleConditions(prefix, follow) - the conditions of the rule form of
// HardwareModelManagement::_ruleFields() (#3828), on the Rules tab and in the
// Create rule dialog.
//
// #{prefix}-conditions holds one line for each condition, #{prefix}-condition
// is the template of a line and #{prefix}-condition-add adds one. There is
// always one line, and never more than data-max.
//
// A line warns about a value that firmware ships when nobody set the field
// (#3584). data-placeholders has the known ones in the form the matcher
// compares: ends trimmed, one space, upper case. Only the serial number and the
// asset tag are checked. It is a warning: the rule still saves.
//
// follow(source) is optional. It gives the pattern for a source that was
// chosen, and for a new line.
//
// Returns fill(conditions), which draws these and nothing else, values(), which
// reads them, and fields(), the same for a post. Each condition has source, mode
// and pattern.
$.registerRuleConditions = function(prefix, follow) {
  var box = $('#' + prefix + '-conditions'),
    template = $('#' + prefix + '-condition'),
    addBtn = $('#' + prefix + '-condition-add'),
    max = parseInt(box.attr('data-max'), 10),
    placeholders = JSON.parse(box.attr('data-placeholders') || '[]'),
    names = ['source', 'mode', 'pattern'];
  function field(line, name) {
    return line.find('[data-field="' + name + '"]');
  }
  function read(line) {
    var condition = {};
    names.forEach(function(name) {
      condition[name] = field(line, name).val();
    });
    return condition;
  }
  function values() {
    var list = [];
    box.children().each(function() {
      list.push(read($(this)));
    });
    return list;
  }
  function append(condition) {
    box.append(template.html());
    var line = box.children().last();
    names.forEach(function(name) {
      field(line, name).val(condition[name]);
    });
    return line;
  }
  // The word AND, the buttons and the warnings follow the lines.
  function refresh() {
    var lines = box.children();
    lines.each(function(i) {
      var line = $(this),
        condition = read(line),
        value = String(condition.pattern || '').replace(/\s+/g, ' ').trim().toUpperCase(),
        hit = ['sysserial', 'caseasset'].indexOf(condition.source) !== -1
          && placeholders.indexOf(value) !== -1;
      line.find('[data-and]').toggleClass('d-none', i === 0);
      line.find('[data-placeholder]').toggleClass('d-none', !hit);
      line.find('[data-remove]').prop('disabled', lines.length < 2);
    });
    addBtn.prop('disabled', lines.length >= max);
  }
  function fill(conditions) {
    box.empty();
    conditions.forEach(append);
    refresh();
  }
  box.on('change', '[data-field="source"]', function() {
    if (follow) {
      field($(this).closest('[data-condition]'), 'pattern').val(follow($(this).val()));
      refresh();
    }
  });
  box.on('input change', '[data-field]', refresh);
  box.on('click', '[data-remove]', function() {
    if (box.children().length < 2) {
      return;
    }
    $(this).closest('[data-condition]').remove();
    refresh();
    // The button that had the focus is gone.
    addBtn.trigger('focus');
  });
  addBtn.on('click', function(ev) {
    ev.preventDefault();
    if (box.children().length >= max) {
      return;
    }
    var line = append({source: 'sysproduct', mode: 'exact', pattern: ''}),
      source = field(line, 'source'),
      used = values().slice(0, -1).map(function(condition) {
        return condition.source;
      });
    // The first source that no other line has.
    source.find('option').each(function() {
      if (used.indexOf($(this).val()) === -1) {
        source.val($(this).val());
        return false;
      }
    });
    if (follow) {
      field(line, 'pattern').val(follow(source.val()));
    }
    refresh();
    source.trigger('focus');
  });
  // The conditions after the first are one JSON field. An empty list is sent
  // too: without the field the server keeps the ones it has.
  function fields() {
    var list = values(),
      post = list.shift();
    post.conditions = JSON.stringify(list);
    return post;
  }
  return {fill: fill, values: values, fields: fields};
};
// $.registerApplyRules(confirmText, done) - wire Apply rules now of the
// hardware model pages (HardwareModelManagement::_applyButton()).
//
// The button asks to confirm, posts once per click and shows the counts the
// server returns. The server refuses a caller who lacks either permission, and
// the button is not drawn for one. done() runs after a run that worked.
//
// Returns the function that runs the rules with no question, for a save that
// was asked to. Its optional argument is called as the $.apiCall callback is.
$.registerApplyRules = function(confirmText, done) {
  var btn = $('#hardwaremodel-apply');
  function run(cb) {
    btn.prop('disabled', true);
    $.apiCall(
      'post',
      '../management/index.php?node=' + Common.node + '&sub=applyrules',
      {},
      function(err) {
        btn.prop('disabled', false);
        if (!err) {
          done();
        }
        if (cb) {
          cb(err);
        }
      }
    );
  }
  btn.on('click', function(ev) {
    ev.preventDefault();
    bootbox.confirm(confirmText, function(ok) {
      if (ok) {
        run();
      }
    });
  });
  return run;
};
// $.registerReloadToggle(btn, opts) - wire the single pause/resume auto-refresh
// button emitted by FOGPage::makeReloadToggle().
//
// This replaced a pause button and a resume button sitting side by side with one
// of them always disabled, so every pane rendered a permanently dead control.
// One button relabels itself instead: it always shows the action you can take.
//
// Both labels come off the button's own data attributes rather than being
// written here, so the strings stay inside gettext on the PHP side. The color
// class is deliberately not touched - state is carried by the label alone, so
// the button does not change color under the cursor and cannot end up as a
// second btn-primary next to a real one (the multicast pane's Create).
//
// btn   - the toggle button, a jQuery object or selector.
// opts  - onPause/onResume callbacks. Called after the label has been swapped.
$.registerReloadToggle = function(btn, opts) {
  opts = opts || {};
  var $btn = $(btn);
  if (!$btn.length) {
    return;
  }
  // Start live. Callers that render already-paused would set data-paused="1".
  var paused = $btn.data('paused') === 1 || $btn.data('paused') === '1';
  function paint() {
    $btn.text(paused ? $btn.data('resume-label') : $btn.data('pause-label'));
    $btn.attr('data-paused', paused ? '1' : '0');
  }
  paint();
  $btn.prop('disabled', false);
  $btn.on('click', function(e) {
    e.preventDefault();
    paused = !paused;
    paint();
    if (paused) {
      if (opts.onPause) {
        opts.onPause();
      }
    } else if (opts.onResume) {
      opts.onResume();
    }
  });
};
// Column resizing - let the user drag a table's column borders.
//
// No DataTables release has ever shipped this; the only third-party option
// (Daniel Hobi's colResize) is an unmaintained fork that does not work against
// DataTables 2.x, and the bundle we vendor carries ColReorder (moving columns)
// but nothing for resizing. So this does the small thing directly rather than
// take on a dead dependency.
//
// HOW DATATABLES ACTUALLY HOLDS COLUMN WIDTHS -- this is the whole trick, and
// getting it wrong is why the first attempt did nothing at all:
//
//   * Widths live on a <colgroup>, NOT on the <th> elements. Setting
//     th.style.width is simply overruled by the <col>, so the drag appeared
//     to do nothing.
//   * In scroll mode (Scroller / scrollY) there are TWO tables -- a cloned
//     header in .dt-scroll-head and the real table in .dt-scroll-body -- and
//     each carries its OWN colgroup. Both have to be written or the header
//     slides out of alignment with the body.
//   * The header you can see and click in scroll mode is the CLONE. The real
//     table's own thead is still in the DOM but hidden (its cells wrap their
//     content in .dt-scroll-sizing), so grab strips attached there land
//     somewhere no pointer can reach.
//
// So: attach the strips to whichever header is visible, and on drag rewrite
// the matching <col> on every colgroup involved. Width is moved from one
// column to its neighbor, so the table's total width never changes and
// nothing reflows sideways.
//
// The last column is skipped on purpose -- it is the one absorbing whatever
// the others leave, so there is no neighbor to take width from.

// Resolve the pieces of a DataTable that resizing needs to talk to.
function fogTableParts(node, api) {
  var body = $(node),
    wrap = body.closest('.dt-container, .dataTables_wrapper'),
    head = wrap.find('.dt-scroll-head table, .dataTables_scrollHead table')
      .first(),
    visibleHead = head.length ? head : body,
    allTh = visibleHead.find('thead tr:first > th'),
    domIndex = [];

  // Responsive hides a column by putting display:none on its cells, it does
  // not remove them -- but DataTables' <colgroup> only ever carries the
  // columns that are actually showing. So the two lists routinely differ in
  // length, and they differ even at full width: the host list has always run
  // six header cells against five <col>s because its Description column is
  // hidden by default. Everything below addresses a column by its position in
  // the COLGROUP, so work out once which header cell each of those positions
  // belongs to instead of assuming the two line up 1:1.
  //
  // Comparing the counts without this is what left the host list with no
  // resize strips at any width -- the guard read a permanent six-versus-five
  // as "Responsive has collapsed this table" and bailed every time.
  //
  // Tested on the cell's OWN display rather than jQuery :visible on purpose:
  // :visible is false for every cell of a table sitting in a not-yet-shown
  // tab, which would throw away the mapping for a table that is merely
  // off-screen rather than collapsed.
  allTh.each(function (k) {
    if ($(this).css('display') !== 'none') {
      domIndex.push(k);
    }
  });

  return {
    // The table's column definitions, when the caller has an API to hand.
    // Only used to name a column (see fogColKey); resizing works without it.
    columns: api ? api.settings()[0].aoColumns : null,
    // All rows are in the page and the cells wrap: see fogWholeColWidths().
    scrollAll: !!(api && api.init().scrollAll),
    // The header the user actually sees and grabs.
    visibleHead: visibleHead,
    // The table holding the actual rows.
    body: body,
    // Every table whose colgroup has to stay in step.
    tables: head.length ? head.add(body) : body,
    // The header cells that have a <col> behind them, in colgroup order.
    headers: allTh.filter(function () {
      return $(this).css('display') !== 'none';
    }),
    // colgroup position -> DOM position of the matching th/td.
    domIndex: domIndex
  };
}

// Column widths the user set by hand, remembered per table so that a
// Responsive rebuild does not throw them away.
//
// Stored as each column's SHARE of the table rather than its pixel width, and
// keyed on the column's original DataTables index rather than its position in
// the current colgroup. Both parts are load-bearing:
//
//  - Responsive rebuilds the colgroup with only the columns still showing, so
//    colgroup position 3 is a different column at 700px than at 1400px.
//    data-dt-column keeps its original number even while the column is
//    hidden, which makes it the one handle that survives the rebuild.
//  - A pixel width measured in a 1400px-wide table means nothing in a 700px
//    one. Shares restore the same PROPORTIONS at whatever width is available,
//    which is what "my layout came back" actually feels like.
//
// Persisted per user, not just per page load. The shares ride the table's
// DataTables state -- the same object that already carries column order,
// visibility, page length and sort -- so they are written to localStorage AND
// to the preference store by stateSaveCallback below, and come back through
// stateLoadCallback before the first sizing pass runs. Nothing new is stored
// and no new key is invented; a width is simply another thing about "how I
// like to look at this list".
//
// What happens when a table's columns change underneath a stored layout was
// the open question that kept this in memory. The answer is the same one the
// saved SORT already uses: store against the column's NAME rather than its
// position. A name the table no longer has is ignored, a column the store has
// never seen takes its own freshly measured width (fogRestoredColWidths does
// this already, for the Responsive case), and a layout that goes bad ages out
// with the rest of the state after stateDuration.
var fogColWidthStore = {};

// Push the remembered widths out to where they survive a reload.
//
// Only ever called off a user GESTURE -- the end of a drag, a double-click to
// fit -- and never off a sizing pass, which fires on every ajax load, tab
// show and window resize and would turn a layout nobody touched into a stream
// of preference writes.
function fogSaveColWidths(api) {
  if (api) {
    api.state.save();
  }
}

// A table with no id has no identity worth storing against.
function fogTableKey(parts) {
  return parts.body.attr('id') || '';
}

// Identity of the column at colgroup position i.
//
// The column's NAME (its DataTables `data` key) where there is one, because
// that is what survives being stored and read back on a later visit -- an
// index does not, since adding or removing a column shifts every index after
// it and the stored widths would land on the wrong columns. Same reason the
// saved sort stores a name; see fogOrderKeys().
//
// data-dt-column is still how we get there: it is the column's ORIGINAL index
// and it stays put while ColReorder moves the cell around, so it is the one
// handle that maps a colgroup position back to a column definition.
//
// Columns with no name -- the select checkbox, an actions column -- fall back
// to that index, which is stable for as long as the column set is.
function fogColKey(parts, i) {
  var idx = parts.headers.eq(i).attr('data-dt-column'),
    col;
  if (idx === undefined) {
    return undefined;
  }
  col = parts.columns ? parts.columns[idx] : null;
  if (col && typeof col.data === 'string' && col.data) {
    return col.data;
  }
  // A table that takes its rows from the HTML: see fogStartLists().
  if (col && col.name) {
    return col.name;
  }
  return String(idx);
}

// The widths currently on the colgroup. After a drag this is where the truth
// lives -- the header cells have not been re-measured yet.
function fogCurrentColWidths(parts) {
  return parts.visibleHead.find('colgroup > col').map(function() {
    return parseFloat(this.style.width) || 0;
  }).get();
}

// Record the layout a user gesture just produced.
function fogRememberColWidths(parts, widths) {
  var key = fogTableKey(parts),
    total = 0,
    store,
    ck,
    i;

  if (!key || !widths || !widths.length) {
    return;
  }
  for (i = 0; i < widths.length; i++) {
    if (widths[i] <= 0) {
      return;
    }
    total += widths[i];
  }
  store = fogColWidthStore[key] = fogColWidthStore[key] || {};
  for (i = 0; i < widths.length; i++) {
    ck = fogColKey(parts, i);
    if (ck !== undefined) {
      store[ck] = widths[i] / total;
    }
  }
}

// Rebuild a width row from what was remembered, or null when this table has
// nothing stored for any column currently showing.
//
// The shares are renormalized over the remembered columns that show, and that
// is the whole trick for carrying a layout across a breakpoint: hide two of
// five columns and the surviving three keep the same proportions to each other
// that the user gave them, spread over the full table width.
//
// A column with nothing stored is not a reason to throw the layout away. It
// happens routinely in normal use -- searching the host list down to a few
// rows narrows the content enough that Responsive brings a previously hidden
// column BACK, and refusing to restore then meant a search silently undid the
// user's sizing. Such a column keeps its own freshly measured width, and the
// remembered columns split the rest in their own proportions. It must keep that
// width exactly: this runs on every sizing pass, and a column that gives up a
// part of its width each time shrinks to the floor (#3802).
function fogRestoredColWidths(parts, widths) {
  var store = fogColWidthStore[fogTableKey(parts)],
    shares = [],
    sumShare = 0,
    total = 0,
    rest = 0,
    out = [],
    widest = 0,
    drift,
    ck,
    i;

  if (!store || !widths || !widths.length) {
    return null;
  }
  for (i = 0; i < widths.length; i++) {
    if (widths[i] <= 0) {
      return null;
    }
    total += widths[i];
  }
  for (i = 0; i < widths.length; i++) {
    ck = fogColKey(parts, i);
    if (ck !== undefined && store[ck] !== undefined) {
      shares[i] = store[ck];
      sumShare += shares[i];
      rest += widths[i];
    }
  }
  // Nothing remembered about any showing column: leave the seeded widths be.
  if (sumShare <= 0) {
    return null;
  }
  drift = total;
  for (i = 0; i < widths.length; i++) {
    out[i] = Math.max(40, Math.round(
      shares[i] === undefined ? widths[i] : rest * shares[i] / sumShare
    ));
    drift -= out[i];
    if (out[i] > out[widest]) {
      widest = i;
    }
  }
  // Absorb the rounding into the widest column, where a pixel or two cannot
  // push anything under the 40px floor.
  out[widest] += drift;
  return out;
}

// Write a column and its neighbor in one go, on every colgroup involved.
function fogSetColPair(parts, i, widthA, widthB) {
  parts.tables.each(function() {
    var cols = $(this).find('colgroup > col');
    if (cols.length < i + 2) {
      return;
    }
    cols[i].style.width = widthA + 'px';
    cols[i + 1].style.width = widthB + 'px';
  });
}

// Write a whole row of column widths, on every colgroup involved.
function fogSetCols(parts, widths) {
  parts.tables.each(function() {
    var cols = $(this).find('colgroup > col');
    if (cols.length !== widths.length) {
      return;
    }
    cols.each(function(i) {
      this.style.width = widths[i] + 'px';
    });
  });
}

// Resize column i to `want`, paying for it out of ALL the other columns rather
// than only its right-hand neighbor.
//
// A drag takes width from the neighbor because the neighbor's border is the
// thing being dragged. A fit has no such anchor, and charging the whole cost
// to one column flattened it to the floor -- fitting the plugin Description
// took 238px straight out of Location and left it unreadable.
//
// So the cost is spread, and a donor is only asked for space it does not need
// for its OWN content: its floor is its own natural width, not a blind 40px.
// Without that the fit simply maxed out, because one very long description
// wants more width than the whole table has -- Description went to 1104px and
// every other column collapsed to 40. Now a column widens by whatever the
// others genuinely are not using, and stops there.
//
// The table's total width stays constant either way, so nothing reflows
// sideways and no horizontal scrollbar appears.
function fogFitColumn(parts, i, want, widths) {
  var out = widths.slice(),
    j,
    weights = [],
    sumWeight = 0,
    floor,
    delta = want - widths[i];

  for (j = 0; j < widths.length; j++) {
    if (j === i) {
      weights[j] = 0;
      continue;
    }
    if (delta > 0) {
      // Never below what this column needs for its own content -- and never
      // above its current width, so a column that is already too narrow is
      // simply not asked to contribute.
      floor = Math.min(widths[j], Math.max(40, fogNaturalColWidth(parts, j)));
      weights[j] = Math.max(0, widths[j] - floor);
    } else {
      // Shrinking hands space back in proportion to current width.
      weights[j] = widths[j];
    }
    sumWeight += weights[j];
  }
  if (!sumWeight) {
    return null;
  }
  if (delta > 0) {
    delta = Math.min(delta, sumWeight);
  } else {
    delta = Math.max(delta, 40 - widths[i]);
  }
  for (j = 0; j < out.length; j++) {
    if (j !== i) {
      out[j] = Math.round(widths[j] - (delta * weights[j] / sumWeight));
    }
  }
  // Absorb rounding drift into the fitted column so the widths still add up to
  // exactly what they did before.
  out[i] = widths.reduce(function(a, b) {
    return a + b;
  }, 0) - out.reduce(function(a, b, k) {
    return k === i ? a : a + b;
  }, 0);
  fogSetCols(parts, out);
  // Handed back so the caller can remember the layout this produced.
  return out;
}

// Widest content in a column, for double-click-to-fit.
//
// Measured in an off-screen ruler that borrows the cell's font and padding,
// rather than read off the cells themselves. A clipped cell reports its
// clipped width, so once a column is too narrow there is no way to ask it how
// wide it would like to be -- and reading scrollWidth would only ever let a
// column grow, never shrink back to fit content that is shorter than it.
//
// The ruler takes innerHTML, not text, so a cell holding a badge or a button
// measures as what it renders rather than as an empty string.
//
// Only RENDERED rows can be measured. With the scroller on that is the chunk
// currently drawn, not the whole result set -- so this fits what you can see.
// Measuring every row would mean rendering every row, which is precisely the
// cost the scroller exists to avoid.
function fogNaturalColWidth(parts, i) {
  // i is a colgroup position; the row cells are in DOM order and still
  // include any column Responsive has hidden, so translate before indexing.
  var domI = parts.domIndex[i],
    cells = parts.body.find('tbody tr').map(function() {
      return this.cells[domI];
    }).get(),
    title = parts.headers.eq(i).find('.dt-column-title'),
    probe = cells.length ? $(cells[0]) : title,
    ruler = $('#fog-col-ruler');

  if (!probe.length) {
    return 0;
  }
  if (!ruler.length) {
    ruler = $('<div id="fog-col-ruler"></div>').appendTo('body');
  }
  var cs = window.getComputedStyle(probe[0]),
    max = 0;
  ruler.css({
    position: 'absolute',
    top: '-9999px',
    left: '-9999px',
    visibility: 'hidden',
    whiteSpace: 'nowrap',
    fontFamily: cs.fontFamily,
    fontSize: cs.fontSize,
    fontWeight: cs.fontWeight,
    paddingLeft: cs.paddingLeft,
    paddingRight: cs.paddingRight
  });
  function measure(html, bold) {
    ruler.css('font-weight', bold ? 'bold' : cs.fontWeight).html(html);
    max = Math.max(max, Math.ceil(ruler[0].getBoundingClientRect().width));
  }
  // The heading counts too -- fitting a column so tightly that its own title
  // is cut off is not a fit.
  if (title.length) {
    measure(title.html(), true);
  }
  $.each(cells, function() {
    measure(this.innerHTML, false);
  });
  ruler.empty();
  // Slack for the sort arrow and cell border, so a fresh fit does not land
  // one pixel short and immediately re-clip what it just made room for.
  return max + 24;
}

// Make sure each colgroup carries explicit px widths, seeded from whatever the
// columns currently measure. Without this a non-scrolling table has a colgroup
// of empty <col>s (DataTables only fills them in when it sizes the table
// itself), and there is no width to move around.
function fogSeedColWidths(parts) {
  var widths = parts.headers.map(function() {
    return $(this).outerWidth();
  }).get();
  // A table inside a not-yet-shown tab measures zero. Seeding "0px" then would
  // stick, because seeding only fills in a col that has no width yet -- so
  // leave it alone and let the column-sizing pass that fires when the tab is
  // shown do the seeding against real numbers.
  for (var w = 0; w < widths.length; w++) {
    if (!widths[w]) {
      return widths;
    }
  }
  parts.tables.each(function() {
    var cols = $(this).find('colgroup > col');
    if (cols.length !== widths.length) {
      return;
    }
    cols.each(function(i) {
      if (!this.style.width) {
        this.style.width = widths[i] + 'px';
      }
    });
  });
  return widths;
}

// The same widths in whole pixels, or null for a table that measures zero.
//
// On each draw of a scrolling table DataTables measures the columns and writes
// them back. The browser rounds the text of a width (66.65625px reads 66.6562px),
// so a column loses 1/64 px, and the word that just fitted it breaks in two
// (#4290). Whole pixels stay the same. A Scroller table has one-line cells,
// where nothing breaks.
//
// The widest column pays for the rounding. A table that is wider than its box
// has no column with room, so there the table grows by it. In a layout that is
// fixed already the fraction is only noise: rounding that up would add 1 px on
// each pass.
function fogWholeColWidths(parts, widths) {
  var isFixed = parts.tables.hasClass('fog-table-fixed'),
    out = widths.map(isFixed ? Math.round : Math.ceil),
    widest = widths.indexOf(Math.max.apply(null, widths)),
    box = parts.body.parent()[0],
    i;
  if (!(Math.min.apply(null, widths) > 0)) {
    return null;
  }
  if (box.scrollWidth <= box.clientWidth) {
    out[widest] = widths[widest];
    for (i = 0; i < widths.length; i++) {
      out[widest] -= i === widest ? 0 : out[i] - widths[i];
    }
  }
  return out;
}

// DataTables keeps the <col> of a column that is switched off, with its width.
// The other columns take that space, so the old width would make the table too
// wide when the column comes back. Clear it, so that makeColumnsResizable()
// measures the column as a new one (#3802).
function fogForgetHiddenColWidth(settings, column, visible) {
  if (!visible) {
    settings.aoColumns[column].colEl[0].style.width = '';
  }
}

// Responsive folds a column away and brings it back the same way: the <col>
// leaves the table with its width and returns with it, and the other columns
// have taken the space. Clearing the width at the fold does not help, because
// DataTables writes a width into the <col> of a folded column too. So release
// the whole table when a column returns, and let DataTables measure (#4081).
//
// `shown` and `last` hold one boolean per column, false for a folded one.
// `last` is undefined on the first event: the table may have been drawn with
// the column folded, so every column that shows counts as returned.
function fogForgetReturnedColWidths(api, shown, last) {
  var returned = shown.some(function(on, i) {
    return on && (!last || !last[i]);
  });
  if (returned) {
    fogReleaseColWidths(api.table().node());
    api.columns.adjust();
  }
}

// `api` is the table's DataTables API, and it is optional only so that this
// stays a plain jQuery plugin any caller can use. With it, a column is
// remembered by name and the layout is saved through the table's state (so it
// follows the user); without it, resizing still works but only for this page
// load, keyed by column position.
$.fn.makeColumnsResizable = function(api) {
  return this.each(function() {
    var parts = fogTableParts(this, api),
      headers = parts.headers,
      colCount = parts.visibleHead.find('colgroup > col').length;

    // Clear every existing strip and build fresh ones, rather than skipping
    // headers that look like they already have one.
    //
    // "Already has a strip" is not a safe test here. DataTables builds the
    // visible scroll header by CLONING the real one, and a clone copies the
    // strip's markup but not its event handlers -- so the first pass (which
    // may run before the clone exists, and therefore wires the real header)
    // leaves behind dead look-alike strips in the clone. Skipping on sight of
    // one meant the visible header kept its corpses and never got a working
    // handler bound. Rebuilding is the only check a clone cannot fool.
    parts.tables.find('thead .fog-col-resizer').remove();

    // The showing header cells and the <col>s have to line up 1:1, because
    // everything below addresses a column by its colgroup position. They
    // normally do -- fogTableParts() drops the cells Responsive has hidden
    // precisely so they can. If they still disagree the mapping is not
    // trustworthy and a drag would move a different column than the one
    // grabbed, so leave the table alone rather than offer strips that quietly
    // do the wrong thing.
    if (!colCount || colCount !== headers.length) {
      // Hand the table back to the browser on the way out. A previous pass at
      // a wider window left `fog-table-fixed` on it, and a fixed layout over a
      // colgroup that no longer matches the header sizes the surviving columns
      // as equal shares of the table -- so collapsing to mobile widths made the
      // columns visibly wrong, not merely un-resizable. Dropping the class
      // (and the widths that pass wrote) restores content-based sizing; the
      // column-sizing pass on the way back out re-seeds and re-applies both.
      parts.tables.removeClass('fog-table-fixed')
        .find('colgroup > col').css('width', '');
      return;
    }

    // A column switched on since the last pass has no share of a fixed layout:
    // the other columns hold the full width, so it measures as nothing. Release
    // the table before the seeding below, so that it measures real widths
    // (#3802).
    //
    // Under 1px, not only empty: on a scrolling table DataTables measures the
    // body and writes the near-zero width (0px, 0.015625px) into the <col>
    // before this runs. A drag stops at 40px, so no user width is this small.
    //
    // A table in a tab that is not visible measures zero for every column.
    // Leave it alone: the pass that fires when the tab is shown handles it.
    if (parts.tables.hasClass('fog-table-fixed') &&
      parts.body.is(':visible') &&
      fogCurrentColWidths(parts).some(function(width) {
        return width < 1;
      })
    ) {
      fogReleaseColWidths(this);
      // Let DataTables measure: on a scrolling table it reads the rows, and the
      // header table that the seeding reads has only the headings. The
      // column-sizing event it fires runs this function again, now with no
      // fixed layout to release, and that run does the rest.
      if (api) {
        api.columns.adjust();
        return;
      }
    }

    // Seed BEFORE switching to a fixed layout, never after. A fixed layout
    // with an empty colgroup makes every column an equal share of the table,
    // so measuring at that point records five identical widths and throws away
    // the content-based sizing the table actually had. Measure what the
    // browser worked out, write it down, and only then make it authoritative.
    var seeded = fogSeedColWidths(parts),
      restored = fogRestoredColWidths(parts, seeded) ||
        (parts.scrollAll ? fogWholeColWidths(parts, seeded) : null);
    parts.tables.addClass('fog-table-fixed');
    // Put a hand-set layout back on top of the freshly measured one. This runs
    // on every column-sizing pass, so it covers the Responsive rebuild that
    // prompted it and, for free, any redraw that re-measures the table.
    if (restored) {
      fogSetCols(parts, restored);
    }

    headers.each(function(i) {
      var th = $(this);
      if (i >= headers.length - 1) {
        return;
      }
      var handle = $('<span class="fog-col-resizer"></span>').appendTo(th);
      handle.on('mousedown', function(ev) {
        // The right button opens the menu of the header.
        if (ev.which !== 1) {
          return;
        }
        // Both stops matter: the header is a sort control, so without them a
        // drag would also re-sort the table, and the browser would try to
        // text-select the heading while dragging.
        ev.preventDefault();
        ev.stopPropagation();
        // Re-seed on grab, not at wire-up time: the table may have been
        // resized, re-drawn or had a column hidden since.
        var widths = fogSeedColWidths(parts),
          startX = ev.pageX,
          startW = widths[i],
          startNextW = widths[i + 1];
        function move(e) {
          var dx = e.pageX - startX;
          // 40px floor so a column cannot be dragged away to nothing.
          if (startW + dx < 40 || startNextW - dx < 40) {
            return;
          }
          fogSetColPair(parts, i, startW + dx, startNextW - dx);
        }
        function up() {
          $(document).off('mousemove.fogcol mouseup.fogcol');
          $('body').removeClass('fog-col-resizing');
          // Remember where the drag settled, read off the colgroup rather
          // than the header cells -- the cells have not been re-measured.
          fogRememberColWidths(parts, fogCurrentColWidths(parts));
          fogSaveColWidths(api);
        }
        $('body').addClass('fog-col-resizing');
        $(document).on('mousemove.fogcol', move).on('mouseup.fogcol', up);
      });
      // Double-click the strip to size the column to its widest content, the
      // same gesture a spreadsheet uses.
      //
      // The cost is spread across the other columns rather than charged to the
      // neighbor (see fogFitColumn), so the table's total width still never
      // changes but no single column gets flattened to pay for the fit.
      handle.on('dblclick', function(ev) {
        ev.preventDefault();
        ev.stopPropagation();
        var widths = fogSeedColWidths(parts),
          want = fogNaturalColWidth(parts, i);
        if (want) {
          fogRememberColWidths(parts, fogFitColumn(parts, i, want, widths));
          fogSaveColWidths(api);
        }
      });
      // A plain click on the strip would still bubble to the sort handler.
      handle.on('click', function(ev) {
        ev.stopPropagation();
      });
    });
  });
};
// A clipped cell ends in an ellipsis, which makes the tail unreadable rather
// than merely out of the way. Give it back on hover.
//
// Done on mouseenter, and delegated at the document, rather than stamping a
// title on every cell as it is created: the check costs a layout read, and on
// a 500-row table that is thousands of reads per draw for text nobody is
// looking at. This measures exactly the one cell under the pointer.
//
// Cells holding only markup (the status badges, action buttons) have no text
// and are skipped, so they do not sprout empty tooltips.
$(document).on('mouseenter', '.fog-table-clip tbody td', function() {
  if (this.title || this.scrollWidth <= this.clientWidth) {
    return;
  }
  var txt = $(this).text().trim();
  if (txt) {
    this.title = txt;
  }
});
$.getSelectedIds = function(table) {
  var rows = table.rows({selected: true});
  return rows.ids().toArray();
};

$.registerPeerOriginConfirmation = function(table) {
  var button = $('#confirmExportOrigin');
  if (!button.length) {
    return;
  }
  var sending = false;
  function refresh() {
    button.prop('disabled', sending || !$.getSelectedIds(table).length);
  }
  table.on('select.dt deselect.dt draw.dt', refresh);
  button.on('click', function(e) {
    e.preventDefault();
    var ids = $.getSelectedIds(table);
    if (sending || !ids.length) {
      return;
    }
    sending = true;
    refresh();
    $.apiCall('post', '../management/index.php?node=' + Common.node + '&sub=confirmorigin', {
      ids: ids
    }, function(err) {
      sending = false;
      if (!err) {
        table.rows({selected: true}).deselect();
        table.ajax.reload(null, false);
      }
      refresh();
    });
  });
  refresh();
};
// $.itemSwitch(btn, ids, done) - one click on a button of
// FOGPageRender::itemSwitchButtons(): set Enabled or Replicate of the items.
//
// A button with a question (data-confirm) asks it first. The post goes to the
// page that shows the items, or to the page that the button names (data-node).
// done() runs after each answer, also after a refusal: some of the items can
// have changed.
$.itemSwitch = function(btn, ids, done) {
  function send() {
    btn.prop('disabled', true);
    // The items first. PHP drops the fields over max_input_vars, and a request
    // that lost its last fields is refused, so no item is left out in silence.
    $.apiCall('post', '../management/index.php?node=' + (btn.attr('data-node') || Common.node) + '&sub=itemswitch', {
      items: ids,
      field: btn.attr('data-field'),
      value: btn.attr('data-value')
    }, function() {
      btn.prop('disabled', false);
      done();
    });
  }
  if (!btn.attr('data-confirm')) {
    send();
    return;
  }
  bootbox.confirm(btn.attr('data-confirm'), function(ok) {
    if (ok) {
      send();
    }
  });
};
// Turns the arrow of a split button off or on. Close an open menu first:
// Bootstrap closes no menu whose arrow is off.
function fogMenuToggle(toggles, off) {
  if (off) {
    toggles.each(function() {
      var menu = window.bootstrap && bootstrap.Dropdown.getInstance(this);
      if (menu) {
        menu.hide();
      }
    });
  }
  toggles.prop('disabled', off);
}
// The buttons below a list, after the page set which ones are off
// (FOGPage::actionBox() and makeActionGroup()): the arrow is off when every
// action in its menu is off, and a button that is off says what to select. A list
// with no rows has nothing to select, so only a button's own hint shows there.
function fogSyncActionBox(table) {
  var box = $(table.table().container()).nextAll('.btn-actionbox[data-select-hint]').first(),
    // No box: the table can be missing too, and then page.info() is undefined.
    none = box.length && !table.rows({selected: true}).count() && table.page.info().recordsDisplay > 0;
  box.find('.dropdown-toggle-split').each(function() {
    var actions = $(this).siblings('.dropdown-menu').find('button.dropdown-item');
    if (actions.length) {
      fogMenuToggle($(this), !actions.filter(':enabled').length);
    }
  });
  box.find('button').each(function() {
    var btn = $(this),
      hint = this.disabled ? btn.attr('data-hint') || (none ? box.attr('data-select-hint') : '') : '';
    // A title of the page's own stays.
    if (btn.attr('title') && !btn.data('fogHint')) {
      return;
    }
    btn.data('fogHint', !!hint).attr('title', hint || null);
  });
  return box;
}
// Runs fogSyncActionBox() after the page's own handlers of the same event, in any
// order, and once now: a list that never gets an answer draws nothing. A search or
// a delete can take the ticked rows away with a draw and no deselect event, so a
// draw that changes their number calls the page's onSelect() too. So does a dialog
// that closes and turns the buttons on again: the rows can be gone by then.
function fogWatchActionBox(table, onSelect) {
  var ticked = 0;
  function sync(e) {
    setTimeout(function() {
      var selected = table.rows({selected: true}), count = selected.count();
      if (e && (e.type === 'fogreenabled' || e.type === 'draw' && count !== ticked)
        && typeof onSelect === 'function') {
        onSelect(selected);
      }
      ticked = count;
      fogSyncActionBox(table).off('fogreenabled').on('fogreenabled', sync);
    }, 0);
  }
  // preInit: the table is built only when its saved state is here.
  table.on('preInit.dt select.dt deselect.dt draw.dt', sync);
  sync();
}
// The buttons below a list that act on one or more selected rows. A search hides
// a row and leaves it selected. No button counts or takes such a row, because the
// person does not see it.
//
// node    - the <table>. It can be missing, or become a DataTable later.
// actions - a list of {button, takes, hint}. takes(tr) tells whether the action
//           does something for a row, and without it each row counts. hint says
//           why the button is off when it takes none of the selected rows.
// isBusy  - returns true while a run goes on. Every button is off then.
//
// Returns rows(takes), the DataTables rows to act on, and sync(), to call when
// isBusy() has another answer.
$.registerRowActions = function(node, actions, isBusy) {
  function rows(takes) {
    return $(node).DataTable().rows(takes && function(i, data, tr) {
      return takes(tr);
    }, {selected: true, search: 'applied'});
  }
  function sync() {
    if (!$(node).length || !$.fn.dataTable.isDataTable(node)) {
      return;
    }
    var table = $(node).DataTable(),
      seen = rows().count(),
      isHidden = !seen && table.rows({selected: true}).count() > 0;
    $.each(actions, function(i, action) {
      var count = rows(action.takes).count(),
        hint = isHidden
          ? action.button.closest('.btn-actionbox').attr('data-select-hint')
          : seen && !count && action.hint;
      action.button.prop('disabled', isBusy() || !count).attr('data-hint', hint || null);
    });
    fogSyncActionBox(table);
  }
  $(node).on('select.dt deselect.dt draw.dt', sync);
  sync();
  return {rows: rows, sync: sync};
};
// $.registerItemSwitch(table, buttons) - the item switch buttons of a list. They
// are off while no row is selected. So is the arrow that opens a menu: the items
// in it are links, and a link has no off state. A page with several lists passes
// the buttons of each one.
$.registerItemSwitch = function(table, buttons) {
  buttons = buttons || $('.btn-actionbox .item-switch');
  if (!buttons.length) {
    return;
  }
  var toggles = buttons.siblings('.dropdown-toggle');
  function refresh() {
    var off = !$.getSelectedIds(table).length;
    buttons.prop('disabled', off);
    fogMenuToggle(toggles, off);
  }
  table.on('select.dt deselect.dt draw.dt', refresh);
  buttons.on('click', function(e) {
    e.preventDefault();
    var ids = $.getSelectedIds(table);
    // A redraw can clear the selection while the menu is open.
    if (!ids.length) {
      return;
    }
    $.itemSwitch($(this), ids, function() {
      table.draw(false);
      refresh();
    });
  });
  refresh();
};
// $.itemSwitchState(prefix, d, i18n) - the two settings of an Overview pane,
// from its getOverview(): the text of each one, and the one button that
// changes it.
$.itemSwitchState = function(prefix, d, i18n) {
  var current = {isEnabled: d.enabled ? '1' : '0', toReplicate: d.replicate ? '1' : '0'};
  $(prefix + '-enabled').text(d.enabled ? i18n.enabledOn : i18n.enabledOff);
  $(prefix + '-replicate').text(d.replicate ? i18n.replicateOn : i18n.replicateOff);
  $(prefix + '-card .item-switch').each(function() {
    var btn = $(this);
    btn.toggleClass('d-none', btn.attr('data-value') === current[btn.attr('data-field')]);
  });
};
// $.registerMassEdit(opts) - wire a button to the host mass edit modal.
//
// Shared by the host list (the ticked rows) and the group page (the group's
// members, GH-1938), so the two cannot drift. The modal markup comes from
// HostManagement::massEditActions().
//
//   opts.button    the button that opens the modal
//   opts.selection function returning the POST payload naming the hosts:
//                  {hosts: [ids]} or {group: id}. Called on open AND on
//                  Update, because the selection behind the modal is live.
//                  Return null to do nothing.
//   opts.onSaved   called after a successful update
//
// The form is fetched by POST rather than GET because its "(varies)" hints
// are computed over the actual selection, and several hundred ids do not go
// in a query string.
$.registerMassEdit = function(opts) {
  var modal = $('#massEditModal'),
    holder = $('#massedit-form-holder'),
    count = $('.massedit-host-count'),
    send = $('#massEditSend'),
    dialog = $('#massEditModal .modal-dialog');

  $(opts.button).on('click', function() {
    var payload = opts.selection();
    if (!payload) {
      return;
    }

    count.text('');
    holder.html('Loading, please wait...');
    send.addClass('d-none');
    modal.modal('show');
    dialog.setLoading(true);

    Pace.track(function() {
      $.ajax({
        type: 'post',
        url: '../management/index.php?node=host&sub=masseditform',
        data: payload,
        dataType: 'json',
        success: function(data) {
          dialog.setLoading(false);
          holder.html($.parseHTML(data.msg));
          // The server counts, so a group launch shows its member count too.
          if (data.count) {
            count.text(' - ' + data.count);
          }

          var form = $('#host-massedit-form');

          send.removeClass('d-none').off('click').on('click', function(e) {
            e.stopImmediatePropagation();
            // Read the selection again HERE, for the same reason the Queue
            // Task modal does: the grid is still live behind the modal, and
            // the ids in the form are the ones the server writes.
            var current = opts.selection();
            if (!current) {
              return;
            }
            $('input[name="hosts[]"], input[name="group"]', form).remove();
            $.each(current, function(name, value) {
              $.each($.isArray(value) ? value : [value], function(i, v) {
                $('<input>').attr({
                  type: 'hidden',
                  name: $.isArray(value) ? name + '[]' : name
                }).val(v).appendTo(form);
              });
            });
            form.processForm(function(err) {
              if (err) {
                return;
              }
              $.hideModal(modal);
              if (opts.onSaved) {
                opts.onSaved();
              }
            });
          });
        },
        error: function(jqXHR, textStatus) {
          if (textStatus == 'abort') {
            return;
          }
          dialog.setLoading(false);
          // The reason goes IN the modal, and the modal stays put.
          //
          // This called modal('hide'), and Bootstrap 5 DROPS a hide() that
          // lands inside the show transition:
          //
          //   hide() { this._isShown && !this._isTransitioning && (...) }
          //
          // A refusal comes back faster than the fade takes -- the page
          // guard that used to reject this endpoint outright answered before
          // any handler ran -- so the hide was discarded and the box sat on
          // "Loading, please wait..." indefinitely, with only a toast beside
          // it to say why. Writing the reason where the person is already
          // looking needs no race won, and is what they wanted anyway.
          var reason = (jqXHR.responseJSON && $.apiErrorText(jqXHR.responseJSON))
            || jqXHR.statusText
            || 'Request failed';
          holder.html(
            '<div class="alert alert-danger mb-0">'
            + $.escapeHtml(String(reason))
            + '</div>'
          );
          $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
        }
      });
    });
  });
};
// Toasts are Bootstrap 5's own Toast component. FOG used to vendor PNotify
// 3.2.0 for this; bootstrap5.bundle.min.js already carries Toast, so the
// library was dropped rather than updated. PNotify's last release was 2020,
// it has no Bootstrap 5 styling and its icon presets stop at Font Awesome 5 --
// which is exactly why the toast icon names had to be hand-overridden at this
// call site after the FA7 migration. Owning the markup ends that class of
// problem: the icon names below are ordinary FOG source, checked by
// tests/fontawesome7-icon-names.test.php like every other icon we emit.
//
// Auto-hide delay is PNotify's default, kept so toasts live exactly as long
// as they used to.
var TOAST_DELAY = 8000;

// type -> [Bootstrap contextual suffix, icon, header theme].
//
// `warning` is genuinely new: PNotify 3 had no such type, so every warning
// $.notifyFromAPI() produced has been rendering with plain notice styling.
//
// The third field is the fix for a contrast bug worth explaining, because
// neither half of it is visible from reading the markup. `text-bg-*` picks its
// own foreground for contrast, and for warning and info Bootstrap picks DARK
// text -- so a blanket `btn-close-white` puts a white x on yellow and on cyan,
// near enough invisible. But swapping to a plain `.btn-close` only moves the
// problem: under `[data-bs-theme=dark]` Bootstrap filters `.btn-close` white
// again, so those two go invisible for anyone using FOG's dark theme instead.
//
// These backgrounds are fixed colors in BOTH themes, so the header is pinned
// to the theme its own background belongs to. That is enough for the text and
// the icon, which read their color from the scoped variables.
//
// It is NOT enough for the close button, and the reason is worth writing down
// because the markup looks correct either way: Bootstrap dims it with
// `[data-bs-theme=dark] .btn-close`, a DESCENDANT selector, so it matches any
// close button anywhere under <html data-bs-theme="dark"> and a nearer `light`
// scope does not call it off. Verified by reading the computed filter -- all
// five were identical while the title colors had scoped correctly. So a light
// header clears the filter itself, below.
var TOAST_TYPES = {
  success: ['success', 'fas fa-circle-check', 'dark'],
  error: ['danger', 'fas fa-triangle-exclamation', 'dark'],
  warning: ['warning', 'fas fa-triangle-exclamation', 'light'],
  info: ['info', 'fas fa-circle-info', 'light'],
  notice: ['secondary', 'fas fa-circle-exclamation', 'dark']
};

// One container, made on demand rather than baked into the page templates --
// toasts are raised from the login page and the management shell both, and
// neither should have to carry markup for a thing it may never show.
// Top-right is where PNotify's default stack sat. The z-index is Bootstrap's
// own (--bs-toast-zindex: 1090), which is above modals at 1055, so a toast
// raised by an action inside a modal is still visible.
function fogToastContainer() {
  var el = document.getElementById('fog-toast-container');
  if (!el) {
    el = document.createElement('div');
    el.id = 'fog-toast-container';
    el.className = 'toast-container position-fixed top-0 end-0 p-3';
    document.body.appendChild(el);
  }
  return el;
}

//
// `stay` keeps the toast until the user closes it, for a note that is too long
// to read before the countdown ends.
//
// `link` ({url, text}) adds one link under the body. The url must be a page of
// this site, `?node=...`; anything else is left out.
$.notify = function(title, body, type, stay, link) {
  type = TOAST_TYPES[type] ? type : 'success';
  link = link && String(link.url).indexOf('?node=') === 0 ? link : null;
  // De-dupe identical, still-visible notices. Repeated identical actions
  // (clicking a button several times, or several genuine updates in a row)
  // should collapse into the existing toast -- refreshing its auto-hide timer
  // and showing a running count -- instead of piling separate toasts on the
  // stack. Distinct messages still stack normally.
  var active = ($.notify._active = $.notify._active || {});
  // The link too: the same warning for two images has two links.
  var key = type + '\u0000' + (title || '') + '\u0000' + (body || '')
    + '\u0000' + (link ? link.url : '');
  var existing = active[key];
  // isConnected as well as isShown: a toast removed from the document by
  // anything other than its own hidden.bs.toast handler keeps both its `show`
  // class and its map entry, so isShown() alone stays true for an element that
  // is no longer on the page -- and every later notification with the same
  // text would then be "collapsed" onto a node nobody can see, silently. The
  // container is a direct child of body and nothing in FOG removes it today;
  // this is one condition so that stays a fact about the code rather than an
  // assumption it depends on.
  if (existing && existing.el.isConnected && existing.toast.isShown()) {
    existing.count += 1;
    existing.titleEl.textContent = (title || '') + ' (\u00d7' + existing.count + ')';
    // show() clears the pending hide timeout before rescheduling it, so this
    // restarts the countdown exactly as PNotify's queueRemove() did.
    //
    // But not while the toast is mid-transition. Bootstrap 5.3.3 keeps the
    // `showing` class for the whole SHOW fade, and hide() adds it again for
    // the whole HIDE fade (`show` stays on until the hide ends). A second
    // show() during the show fade queues a second completion callback, and
    // each one arms its own hide timer while only the last timer handle is
    // kept. dispose() clears that one; the other fires after dispose() and
    // hide() -> isShown() reads classList of a null element: "TypeError:
    // Cannot read properties of null (reading 'classList')" (#2723; two
    // identical notices inside one fade, as a double-clicked confirm
    // produces). The pending completion arms the timer once anyway, so
    // skipping show() loses no countdown.
    //
    // The hide fade is the other case: a duplicate merged into a toast that
    // is closing would be lost with it. So the toast drops its map entry at
    // hide.bs.toast (below), and a duplicate that arrives during the hide
    // fade makes a fresh toast. This guard then only ever sees the show fade.
    if (!existing.el.classList.contains('showing')) {
      existing.toast.show();
    }
    return existing.toast;
  }

  var variant = TOAST_TYPES[type][0],
    icon = TOAST_TYPES[type][1],
    // An error or a warning interrupts; anything else is a status update the
    // screen reader should announce at the next opportunity instead of cutting
    // across what is being read.
    urgent = (type === 'error' || type === 'warning');

  var el = document.createElement('div');
  el.className = 'toast fog-toast';
  // Bootstrap's toast is part transparent, so the page behind it runs through
  // the text. Inline for the same reason as the closer filter below.
  el.style.setProperty('--bs-toast-bg', 'var(--bs-body-bg)');
  el.setAttribute('role', urgent ? 'alert' : 'status');
  el.setAttribute('aria-live', urgent ? 'assertive' : 'polite');
  el.setAttribute('aria-atomic', 'true');

  var header = document.createElement('div');
  header.className = 'toast-header text-bg-' + variant;
  header.setAttribute('data-bs-theme', TOAST_TYPES[type][2]);

  var iconEl = document.createElement('i');
  iconEl.className = icon + ' me-2';
  iconEl.setAttribute('aria-hidden', 'true');

  var titleEl = document.createElement('strong');
  titleEl.className = 'me-auto';
  // textContent, not innerHTML. PNotify defaulted title_escape/text_escape to
  // false, so every toast title and body has been parsed as HTML -- including
  // $.notifyFromAPI()'s res.error, which can carry a value the user typed.
  // Nothing passes markup, so making this text-only costs nothing and closes
  // the hole rather than relying on every future caller to escape.
  titleEl.textContent = title || '';

  var closer = document.createElement('button');
  closer.type = 'button';
  closer.className = 'btn-close';
  if ('light' === TOAST_TYPES[type][2]) {
    // See the TOAST_TYPES comment: the theme scope cannot reach this one.
    // Inline rather than a stylesheet rule because fog-default-ui.min.css is
    // a committed build artifact whose compiler no longer reproduces it byte
    // for byte, so editing its source would mix an unrelated 50-byte
    // regeneration into this change. CSP allows it: style-src carries
    // 'unsafe-inline' and sets no style-src-attr.
    closer.style.filter = 'none';
  }
  closer.setAttribute('data-bs-dismiss', 'toast');
  closer.setAttribute('aria-label', 'Close');

  header.appendChild(iconEl);
  header.appendChild(titleEl);
  header.appendChild(closer);

  var bodyEl = document.createElement('div');
  bodyEl.className = 'toast-body';
  bodyEl.textContent = body || '';
  // textContent cannot carry <br/>, so a multi-line body (the importer's
  // one-line-per-row report, GH-1851) uses "\n". pre-line shows those breaks
  // and still collapses other whitespace. Inline for the same reason as the
  // closer filter above.
  bodyEl.style.whiteSpace = 'pre-line';
  // A note taller than the window scrolls, so its end can always be read.
  bodyEl.style.maxHeight = '60vh';
  bodyEl.style.overflowY = 'auto';
  if (link) {
    var linkEl = document.createElement('a');
    linkEl.href = link.url;
    linkEl.className = 'd-block mt-1';
    linkEl.textContent = link.text || link.url;
    bodyEl.appendChild(linkEl);
  }

  el.appendChild(header);
  el.appendChild(bodyEl);
  fogToastContainer().appendChild(el);

  // What $.carryToasts() carries to the next page. A closing toast drops it,
  // so only the toasts still on the screen are carried.
  el.fogNote = {
    type: type,
    title: title || '',
    text: body || '',
    stay: !!stay,
    link: link ? {url: link.url, text: link.text} : null
  };

  // Disposed and removed once it has gone, so neither the DOM nor the de-dupe
  // map grows without bound on a long-lived AJAX-navigated page. This replaces
  // PNotify's leftover-reference sweep: the element tells us when it is done
  // rather than being polled for it.
  // hide.bs.toast drops the entry as soon as the hide starts, so a duplicate
  // during the hide fade makes a fresh toast instead of merging into this one.
  // The .el check keeps a fresh toast's entry safe from this toast's events.
  el.addEventListener('hide.bs.toast', function() {
    if (active[key] && active[key].el === el) {
      delete active[key];
    }
    el.fogNote = null;
  });
  el.addEventListener('hidden.bs.toast', function() {
    if (active[key] && active[key].el === el) {
      delete active[key];
    }
    bootstrap.Toast.getInstance(el).dispose();
    el.remove();
  });

  var toast = new bootstrap.Toast(el, {delay: TOAST_DELAY, autohide: !stay});
  active[key] = {toast: toast, el: el, titleEl: titleEl, count: 1};
  toast.show();
  return toast;
};

// A toast lives in the page, so a reload right after a save took its message
// with it (#3922). The toasts on the screen go to this tab's sessionStorage and
// the next page shows them again. Call $.carryToasts() before any
// window.location that follows a message (#3973). An entry older than
// TOAST_CARRY_MAX_AGE, or one found on the sign-in page, is thrown away: it may
// belong to the user who has since signed out.
var TOAST_CARRY_KEY = 'fog.toastsOverReload';
var TOAST_CARRY_MAX_AGE = 10000;

$.carryToasts = function() {
  try {
    var notes = [];
    $('#fog-toast-container > .fog-toast').each(function() {
      if (this.fogNote) {
        notes.push(this.fogNote);
      }
    });
    window.sessionStorage.setItem(
      TOAST_CARRY_KEY,
      JSON.stringify({at: Date.now(), notes: notes})
    );
  } catch (e) {
    // Storage is blocked or full: the message is lost, the next page is not.
  }
};

$.reloadKeepingToasts = function() {
  $.carryToasts();
  window.location.reload();
};

$(function() {
  try {
    var raw = window.sessionStorage.getItem(TOAST_CARRY_KEY);
    if (raw === null) {
      return;
    }
    // Removed first, so no failure below can show it on a later page.
    window.sessionStorage.removeItem(TOAST_CARRY_KEY);
    if (document.body.classList.contains('login-page')) {
      return;
    }
    var entry = JSON.parse(raw),
      age = Date.now() - entry.at;
    if (!(age >= 0 && age <= TOAST_CARRY_MAX_AGE)) {
      return;
    }
    entry.notes.forEach(function(note) {
      $.notify(note.title, note.text, note.type, note.stay, note.link);
    });
  } catch (e) {
    // Blocked storage or an entry that is not ours: show nothing.
  }
});

// The error text of an answer. The text of an internal failure asks for a
// reference (#4543). The server log has it without the URN prefix. A dialog
// that shows the text itself uses this too.
//
// The API words that text for a program (#4556). In a problem document of a
// server fault `detail` is the same text, and the page shows its own sentence
// from the page shell. An answer of a page has that sentence already, maybe
// after a text of its own ("4 hosts were deleted, but ..."), and stays.
$.apiErrorText = function(res) {
  var text = res.error,
    own;
  if (res.code !== 'server.internal' && res.code !== 'server.database') {
    return text;
  }
  own = $('#internalErrorText').val();
  if (own && typeof text === 'string' && res.detail === text && text.indexOf(own) < 0) {
    text = own;
  }
  if (typeof res.instance === 'string' && res.instance) {
    text += '\nReference: ' + res.instance.replace(/^urn:fog:request:/, '');
  }
  return text;
};

$.notifyFromAPI = function(res, isError) {
  // A body that is not an object cannot carry a message, and the guard used
  // to be `res === undefined` -- which a STRING body walks straight past. A
  // string is exactly what arrives when an endpoint answers with HTML, the
  // shape management/index.php returned for a signed-out XHR: the sign-in
  // page at 200. Every lookup below was then undefined, `type` kept its old
  // 'success' default, and the user got a GREEN toast reading 'Bad Response'
  // while the write was silently discarded.
  //
  // statusText is not used for the reason: it is empty over HTTP/2, which has
  // no reason phrase, so it produced an empty message on exactly the servers
  // most likely to hit this.
  if (!res || typeof res !== 'object') {
    res = {
      title: 'Bad Response',
      error: (isError && isError.status)
        ? 'The server answered ' + isError.status
          + ' with no readable message.'
        : 'The server returned no readable message.'
    };
  }
  var title = res.title,
    // NOT 'success'. A response carrying none of error/info/warning/msg is
    // one that nothing could be read out of, and that is a failure whatever
    // the status line says -- the fallback at the bottom of this function
    // exists precisely for it. Each branch below overrides this, so a
    // response that does carry a message is unaffected.
    type = 'error',
    // Declared. It never was: every branch below ASSIGNED it as an implicit
    // global, and `if (!msg)` READS it -- so any response carrying none of
    // error/info/warning/msg threw ReferenceError out of the success
    // handler and took the caller's callback with it. The fallback two
    // lines down existed precisely for that case and could never run.
    //
    // The usual way in was a body jQuery did not parse as JSON (an endpoint
    // missing its Content-type header, or answering with HTML): res was then
    // a string and every lookup below undefined. The guard at the top of this
    // function now turns any non-object into a real error object, so a string
    // no longer reaches here -- but `msg` can still end up unset if an object
    // carries none of the four keys, which is what the fallback below is for.
    msg;
  if (res.error) {
    type = 'error';
    msg = $.apiErrorText(res);
  }
  if (res.info) {
    type = 'info';
    msg = res.info;
  }
  if (res.warning) {
    type = 'warning';
    msg = res.warning;
  }
  if (res.msg && res.warning) {
    // It worked, and there is something to know (#3414): show both.
    msg = res.msg.trim() + '\n' + res.warning;
  } else if (res.msg) {
    type = 'success';
    msg = res.msg;
  }
  if (!msg) {
    msg = 'Bad Response';
  }

  // A toast with a link stays, so there is time to use it.
  $.notify(
    title || 'Bad Response',
    msg,
    type,
    !!res.link,
    res.link
  );
  $.debugLog(res);
};
// opts.modal      - the confirm modal (default '#deleteModal', resolved once
//                   at page load into deleteConfirmModal).
// opts.confirmSel - its confirm button (default '#confirmDeleteModal').
// opts.noun       - what is being deleted, for the button text. Defaults to
//                   Common.node, which is the page's entity -- wrong for any
//                   grid that is not the page's own list.
//
// Parameterized because a page can carry more than one deletable grid. The
// Bearer API token card sits on the USER edit page, whose own #deleteModal
// deletes the account: sharing it meant the confirm read "Delete 1 users",
// and -- worst -- deleteConfirmButton.off('click') below tore the General
// tab's delete-user handler off, leaving that button dead until a reload.
// $.registerGeneralTab already parameterizes exactly these two selectors;
// this follows it.
//
// It asks for confirmation, not a password. It was $.reAuth, a password
// prompt, and an account from an identity provider has no password to type.
$.confirmDelete = function(count, cb, opts) {
  opts = opts || {};
  var modal = opts.modal ? $(opts.modal) : deleteConfirmModal,
    confirmBtn = opts.confirmSel ? $(opts.confirmSel) : deleteConfirmButton,
    // deleteLang is captured once at load from the default button. A custom
    // one carries its own template, so read it the first time and stash it
    // -- by the second call the text has been substituted already.
    lang = opts.confirmSel
      ? (confirmBtn.data('reauthLang')
        || confirmBtn.data('reauthLang', confirmBtn.text()).data('reauthLang'))
      : deleteLang,
    noun = opts.noun || Common.node,
    confirmed = false;

  confirmBtn.text(lang.replace('{0}', count).replace('{node}', noun + (count != 1 ? 's' : '')));
  // enable all buttons in case the modal is already being shown
  modal.setContainerDisable(false);
  modal.registerModal(
    // On show
    function(e) {
      // After a confirm in the fade-in the buttons stay off: one delete only.
      if (!confirmed) {
        modal.setContainerDisable(false);
      }
    },
    // On close
    function(e) {
      cb('closed');
    }
  );

  confirmBtn.off('click');
  confirmBtn.on('click', function(e) {
    confirmed = true;
    modal.setContainerDisable(true);
    cb(null);
  });
  modal.modal('show');
};
/**
 * Allows calling as $.funcname(element, ...args);
 */
$.cachedScript = function(url, options) {
  // Allow user to set any option except for dataType, cache, and url
  options = $.extend(options || {}, {
    dataType: 'script',
    cache: true,
    url: url
  });

  // Use $.ajax() since it is more flexible than $.getScript
  // Return the jqXHR object so we can chain callbacks
  return $.ajax(options);
};
/**
 * Copy a text to the clipboard.
 *
 * @param {string} text the text
 *
 * @return {Promise} rejected when the browser does not copy
 */
$.copyText = function(text) {
  if (navigator.clipboard && window.isSecureContext) {
    return navigator.clipboard.writeText(text);
  }
  // A FOG page is often on plain HTTP, and has no Clipboard API there. Inside
  // an open dialog: Bootstrap keeps the focus in there.
  var before = document.activeElement,
    field = $('<textarea class="visually-hidden" readonly></textarea>')
      .val(text)
      .appendTo($(before).closest('.modal')[0] || document.body),
    copied = false;
  field[0].select();
  try {
    copied = document.execCommand('copy');
  } catch (e) {
    copied = false;
  }
  field.remove();
  before.focus();
  return copied ? Promise.resolve() : Promise.reject(new Error('copy'));
};
// The Copy button of a block of code (FOGPageRender::codeBlock()). On the
// document, so that a block that comes later has it too.
$(document).on('click', '.fog-code-copy', function() {
  var button = $(this),
    label = button.find('span'),
    code = button.siblings('pre').find('code')[0];
  if (!button.data('label')) {
    button.data('label', label.text());
  }
  function say(what) {
    label.text(button.attr(what));
    clearTimeout(button.data('back'));
    button.data('back', setTimeout(function() {
      label.text(button.data('label'));
    }, 2000));
  }
  $.copyText(code.textContent).then(function() {
    say('data-copied');
  }, function() {
    // The person copies the marked code by hand.
    window.getSelection().selectAllChildren(code);
    say('data-copy-failed');
  });
});
$.finishConfirmDelete = function(modal) {
  $.hideModal(modal);
};
$.mirror = function(start, selector, regex, replace) {
  $(start).mirror(selector, regex, replace);
};
$.processForm = function(form, cb, input) {
  if (undefined === input) {
    input = ':input';
  }
  $(form).processForm(cb, input);
};
$.registerModal = function(modal, onOpen, onClose, opts) {
  $(modal).registerModal(onOpen, onClose, opts);
};
$.registerTable = function(e, onSelect, opts) {
  $(e).registerTable(onSelect, opts);
};
// The table on the Tasks tab of a host and of a group
// (FOGPageRender::taskTypeTable()): the Category filter, and the button that
// opens the whole description. The page binds the links itself, on the table
// element: a filter or a sort takes the rows out of the page and puts them back.
$.registerTaskTable = function(selector) {
  var tableNode = $(selector).get(0),
    category = $(selector + '-category'),
    table;
  // A pending host has no Tasks tab.
  if (!tableNode) {
    return;
  }
  // The value on the row, because the shown text is translated. Scoped to this
  // table by node identity -- ext.search is global. Not a column search: a saved
  // layout would keep it while the select shows "All" again.
  $.fn.dataTable.ext.search.push(function(settings, data, dataIndex) {
    if (settings.nTable !== tableNode || category.val() === 'all') {
      return true;
    }
    var row = new $.fn.dataTable.Api(settings).row(dataIndex).node();
    return row.getAttribute('data-category') === category.val();
  });
  table = $(tableNode).registerTable(null, {
    order: [],
    // Its data-order is a number, and a number is drawn on the right.
    columnDefs: [{targets: 1, type: 'string'}],
    select: false,
    // A row opens its description as a child row. Responsive owns that child
    // slot, and Scroller cuts a cell to one line.
    responsive: false,
    scroller: false,
    paging: false
  });
  category.on('change', function() {
    table.draw();
  });
  $(tableNode).on('click', '.fog-task-more', function() {
    var button = $(this),
      row = table.row(button.closest('tr')),
      open = !row.child.isShown();
    // Whole icon names: the icon audit reads the string as it is written.
    button.attr('aria-expanded', open ? 'true' : 'false')
      .find('i').attr('class', open ? 'fas fa-chevron-down' : 'fas fa-chevron-right');
    if (open) {
      row.child(button.next('template').html()).show();
    } else {
      row.child.hide();
    }
  });
};
$.setContainerDisable = function(container, disable) {
  $(container).setContainerDisable(disable);
};
$.setLoading = function(container, loading) {
  $(container).setLoading(loading);
};
$.validateForm = function(form, input) {
  if (undefined === input) {
    input = ':input';
  }
  $(form).validateForm(input);
};
// Snapin command-builder UI, shared by the snapin add / edit / list-create
// forms and the create-and-associate modal on association tabs. All of them
// wire the same pack / argTypes / .snapin-action / .cmdletN handlers and rebuild
// the hidden .snapincmd field identically.
//
// Root-scoped: call it on the form. This used to look everything up
// document-wide, which held while "each page has a single snapin form context"
// was true. The create-and-associate modal breaks that -- it injects a fetched
// form into a page that has fields of its own -- so every lookup has to stay
// inside the form it belongs to. That includes the [type=file] probe in
// updateCmdStore, which would otherwise find a file input anywhere on the page.
//
// The SUBMITTED select is matched by [name], which survives the modal's id
// namespacing because name is what the POST reads and is deliberately never
// rewritten. packTypes has no name at all -- it is a UI-only control driving
// rw/rwa and is never submitted -- so it is matched on an id suffix, which
// resolves whether or not the id has been namespaced. Which fields show for
// each Snapin Type is a rule on the field (fog.conditional.fields.js).
//
// opts.wirePackTypes - wire the packTypes -> rw/rwa handler. Every caller sets
//                      it.
$.fn.initSnapinCommandUI = function(opts) {
  opts = opts || {};
  var root = this,
    ACTION_VAL = -1,
    argTypes = root.find('[name="argTypes"]'),
    packTypes = root.find('[id$="packTypes"]');

  function updateCmdStore() {
    if (typeof root.find('.cmdlet3').val() === 'undefined') {
      return;
    }
    var cmd1 = root.find('.cmdlet1').val(),
      cmd2 = root.find('.cmdlet2').val(),
      cmd3 = root.find('.cmdlet3').val(),
      cmd4 = root.find('.cmdlet4').val(),
      test = root.find('[type="file"]');
    if (test.length < 1) {
      cmd3 = root.find('select.cmdlet3').val();
    } else {
      test = test[0].files.length;
      if (test < 1) {
        cmd3 = root.find('select.cmdlet3').val();
      } else {
        cmd3 = root.find('[type="file"]')[0].files[0].name;
      }
    }
    var snapCMD = [cmd1, cmd2, cmd3, cmd4];
    root.find('.snapincmd').val(snapCMD.join(' '));
  }
  // Allow radio to change properly but also be unset as maybe the user doesn't
  // want an action to occur after the snapin completes.
  var onRadioSelect = function() {
    var action = $(this).val();
    if (ACTION_VAL === -1) {
      ACTION_VAL = action;
    }
    if (action === ACTION_VAL) {
      $(this).prop('checked', false).trigger('change');
      ACTION_VAL = 0;
    } else {
      ACTION_VAL = action;
    }
  };
  argTypes.on('change', function() {
    var option = $('option:selected', this),
      value = option.attr('value'),
      rwarg = option.attr('rwargs'),
      args = option.attr('args'),
      rwinp = root.find('input[name=rw]'),
      rwainp = root.find('input[name=rwa]'),
      argsinp = root.find('input[name=args]');
    if (value) {
      rwinp.val(value);
    }
    rwainp.val(rwarg);
    argsinp.val(args);
    updateCmdStore();
  });
  if (opts.wirePackTypes) {
    packTypes.on('change', function() {
      var option = $('option:selected', this),
        file = option.attr('file'),
        args = option.attr('args'),
        rwinp = root.find('input[name=rw]'),
        rwainp = root.find('input[name=rwa]');
      rwinp.val(file);
      rwainp.val(args);
    });
  }
  // Setup action radio selector
  root.find('.snapin-action').on('click', onRadioSelect);
  updateCmdStore();
  root.find('.cmdlet1,.cmdlet2,.cmdlet3,.cmdlet4').on('change keyup', function(e) {
    e.preventDefault();
    updateCmdStore();
  });
  root.find('.cmdlet3').on('change blur', function() {
    updateCmdStore();
  });
  return this;
};
/**
 * Printer create-form UI, shared by the printer add page, the printer list
 * page's create modal, and the create-and-associate modal on association tabs.
 *
 * Root-scoped on purpose. The three previous copies of this (fog.printer.add.js,
 * fog.printer.list.js and fog.printer.edit.js, identical but for comment
 * wording) looked their fields up document-wide via #printertype /
 * #printercopy. That holds only while a page shows exactly
 * one printer form. The create-and-associate modal breaks the assumption twice
 * over: it injects a fetched form into a page that has fields of its own, and
 * it namespaces the fragment's ids precisely so they cannot collide -- so an id
 * lookup would find nothing. Matching on [name] instead survives that rename,
 * because `name` is what the POST reads and is deliberately never rewritten.
 *
 * Everything else here was already class-based (.printerport-input and
 * friends), and classes are untouched by namespacing; scoping them to the root
 * just stops one form reaching into another. Which type's section shows is a
 * rule on the section (fog.conditional.fields.js).
 *
 * @param {Object} opts optional: {node} the node to ask for printer info,
 *                      default 'printer'. The old copies used Common.node,
 *                      which is right on the printer pages and wrong anywhere
 *                      else -- from a host page it asked ?node=host for
 *                      getPrinterInfo and quietly got nothing, so "Copy from
 *                      existing" would have looked broken there.
 * @return {jQuery} this
 */
$.fn.initPrinterFormUI = function(opts) {
  opts = opts || {};
  var root = this,
    node = opts.node || 'printer',
    printertype = root.find('[name="printertype"]'),
    printercopy = root.find('[name="printercopy"]');

  // Nothing to wire if this root holds no printer form.
  if (!printertype.length) {
    return this;
  }

  // Copy an existing printer's settings in. Each value is written to every type
  // section's matching input by class; only the visible one is submitted. Name
  // and description are left for the admin to fill in.
  function copyFromExisting(id) {
    if (!id) {
      return;
    }
    $.getJSON(
      '../management/index.php?node=' + node + '&sub=getPrinterInfo&id=' + id,
      function(data) {
        if (!data) {
          return;
        }
        root.find('.printerport-input').val(data.port);
        root.find('.printerinf-input').val(data.file);
        root.find('.printerip-input').val(data.ip);
        root.find('.printermodel-input').val(data.model);
        root.find('.printerconfigfile-input').val(data.configFile);
        var wanted = (data.config || '').toLowerCase(),
          matched = null;
        printertype.find('option').each(function() {
          if ($(this).val().toLowerCase() === wanted) {
            matched = $(this).val();
          }
        });
        if (matched !== null) {
          printertype.val(matched).trigger('change');
        }
      }
    );
  }

  printercopy.on('change', function() {
    copyFromExisting($(this).val());
  });
  // The type sections follow their rules at once: a create modal focuses a
  // visible field next.
  if (window.FogConditionalFields) {
    window.FogConditionalFields.apply();
  }
  return this;
};
/**
 * Image create-form UI, shared by the image add page and the create modal of
 * the image list: the row "Storage pool" and the folder in front of the path.
 *
 * The server makes the row, and answers no row for a storage group with only
 * one pool. The folder is that of the chosen pool.
 *
 * @return {jQuery} this
 */
$.fn.initImagePoolUI = function() {
  var root = this,
    group = root.find('[name="storagegroup"]'),
    send = $('#send'),
    loaded = group.val(),
    asked = 0,
    // Shown at the storage group while its pools could not be read.
    unread = $('<p class="form-text" role="status"></p>')
      .text('The storage pools could not be read. The image goes to the default pool.');

  function pool() {
    return root.find('[name="storagePoolID"]');
  }
  function showPrefix(folder) {
    var path = root.find('[name="path"]');
    path.siblings('.input-group-text').remove();
    if (folder) {
      $('<span class="input-group-text mw-100 text-wrap text-break text-start"></span>')
        .text(folder.replace(/\/+$/, '') + '/')
        .insertBefore(path);
    }
  }
  function showChosen() {
    if (pool().length) {
      showPrefix(pool().find('option:selected').attr('data-path'));
    }
  }
  function load() {
    var mine = ++asked;
    loaded = group.val();
    // The pools of the other group must not be sent with this one.
    pool().closest('.row').remove();
    // A create before the answer would use the default pool, and nobody chose it.
    send.prop('disabled', true);
    $.ajax({
      url: '../management/index.php?node=image&sub=addPoolChoices',
      data: {storagegroup: loaded},
      dataType: 'json'
    }).done(function(data) {
      if (mine === asked) {
        unread.remove();
        group.closest('.row').after(data.row);
        showPrefix(data.path);
      }
    }).fail(function(jqXHR) {
      if (mine === asked) {
        loaded = null;
        showPrefix('');
        group.parent().append(unread);
        $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
      }
    }).always(function() {
      if (mine === asked) {
        send.prop('disabled', false);
      }
    });
  }

  group.on('change', load);
  root.on('change', '[name="storagePoolID"]', showChosen);
  // The modal resets its form each time it opens, and that fires no change.
  root.on('reset', function() {
    setTimeout(function() {
      if (group.val() === loaded) {
        showChosen();
      } else {
        load();
      }
    }, 0);
  });
  return this;
};
/**
 * Selector required elements.
 */
$.fn.finishReAuth = function() {
  $.hideModal(this);
};
/**
 * Copies the value of a field to another one while the user types.
 *
 * It stops when the user changes the other field, and starts again when that
 * field is empty. A value that field has at the start stays too (#3629).
 */
$.fn.mirror = function(selector, regex, replace) {
  return this.each(function() {
    var start = $(this),
      mirror = $(selector),
      follow = !mirror.val();
    // Only the user fires this one: val() below fires no event.
    mirror.on('input', function() {
      follow = false;
    });
    start.on('input change blur', function() {
      // Read here too: the reset of a form empties the field with no event.
      follow = follow || !mirror.val();
      if (!follow) {
        return;
      }
      if (regex) {
        if (typeof replace === 'undefined') {
          replace = '';
        }
        mirror.val(start.val().replace(regex, replace));
      } else {
        mirror.val(start.val());
      }
    });
  });
};
$.fn.processForm = function(cb, input) {
  if (undefined === input) {
    input = ':input';
  }
  // A conditional field's rules may still be waiting for their frame.
  if (window.FogConditionalFields) {
    window.FogConditionalFields.flush();
  }
  var form = $(this),
    opts = new FormData(form[0]),
    method = form.attr('method'),
    action = form.attr('action');
  form.setContainerDisable(true);
  // A throw in the validator must not leave the form locked with nothing
  // sent and no message (#2973). Unlock it and call cb, as the invalid path
  // does: some callers disable their own button before this runs and enable
  // it again only in cb. Show the user that nothing was saved, then let the
  // error reach the console.
  var valid;
  try {
    valid = form.validateForm(input);
  } catch (err) {
    form.setContainerDisable(false);
    $.notifyFromAPI({
      title: 'Form Check Failed',
      error: 'Nothing was saved. ' + String(err && err.message || err)
    }, true);
    if (cb && typeof cb === 'function') {
      cb(err, null);
    }
    throw err;
  }
  if (!valid) {
    form.setContainerDisable(false);
    if (cb && typeof cb === 'function') {
      cb('invalid', null);
    }
    return;
  }
  $.apiCall(method, action, opts, function(err, data) {
    form.setContainerDisable(false);
    if (!err) {
      form.removeData('fogUnsaved');
    }
    if (cb && typeof cb === 'function') {
      cb(err, data);
    }
  }, false);
};

/**
 * Wire an entity create form's #send button.
 *
 * Every add page renders a create form plus a single #send button and wired it
 * one of two ways, which this preserves via opts.mode:
 *   - 'disable' (default): disable #send, processForm(), re-enable on completion.
 *     Used by group/host/image/module/printer/snapin/storagegroup/storagenode.
 *   - 'clear': processForm(), and on success wipe every input so the form is
 *     ready for the next entry. Used by the pages meant for adding many rows in
 *     a row -- user/usergroup/role/ipxe.
 * disableFormDefaults() already prevents the form's native submit, so the
 * per-file submit->preventDefault bind is dropped as redundant. Each add page's
 * DOM (and thus #send) is torn down and rebuilt on every visit, so the click
 * bind here does not stack across navs and needs no namespace.
 *
 * @param {Object} opts optional: {mode:'disable'|'clear', selector} where
 *                       selector is the processForm validate filter (printer
 *                       passes ':input:visible' so only the shown type-section
 *                       is validated). In 'clear' mode, opts.onSuccess runs
 *                       after the clear (the iPXE script editor resets).
 * @return {jQuery} this
 */
$.fn.wireCreateForm = function(opts) {
  opts = opts || {};
  var createForm = this,
    createFormBtn = $('#send'),
    clear = (opts.mode === 'clear'),
    selector = opts.selector;
  createFormBtn.on('click', function() {
    if (clear) {
      createForm.processForm(function(err) {
        if (err) {
          return;
        }
        $(':input').val('');
        if (typeof opts.onSuccess === 'function') {
          opts.onSuccess();
        }
      }, selector);
      return;
    }
    createFormBtn.prop('disabled', true);
    createForm.processForm(function(err) {
      createFormBtn.prop('disabled', false);
    }, selector);
  });
  return this;
};

$.fn.registerModal = function(onOpen, onClose, opts) {
  var e = this;
  if (e._modalInit === undefined || !e._modalInit) {
    opts = opts || {};
    opts = $.fogDefaults(opts, {
      backdrop: true,
      keyboard: true,
      focus: true,
      show: false
    });

    e.modal(opts);
    e._modalInit = true;
  }
  e.off('show.bs.modal');
  e.off('shown.bs.modal');
  e.off('hidden.bs.modal');

  if (onOpen && typeof(onOpen) === 'function')
    e.on('shown.bs.modal', onOpen);
  if (onClose && typeof(onClose) === 'function')
    e.on('hidden.bs.modal', onClose);
};
/**
 * General modal-opener re-enable safety net.
 *
 * A common pattern in FOG: a button disables itself (and sibling buttons) right
 * before opening a modal, and only re-enables them in the modal's explicit
 * Cancel/confirm handlers. Dismissing the modal another way -- clicking the
 * backdrop or pressing ESC -- fires neither, so those openers stay stuck
 * disabled until the page is reloaded.
 *
 * This catches every dismiss path without each page having to opt in: snapshot
 * what was already disabled before a click's handlers run, note anything the
 * open newly disabled outside the modal, and re-enable exactly those when the
 * modal is hidden. Delegated on document so it also covers raw modals that
 * never went through registerModal().
 */
(function() {
  var CANDIDATES = 'button, input, select, textarea, a, .btn';
  var clickSnapshot = null;

  function isDisabled(el) {
    return el.disabled === true || $(el).hasClass('disabled');
  }

  // Capture phase: record what was ALREADY disabled before this click's
  // (bubble-phase) handlers run and possibly disable the openers.
  document.addEventListener('click', function() {
    var snap = [];
    $(CANDIDATES).each(function() {
      if (isDisabled(this)) {
        snap.push(this);
      }
    });
    clickSnapshot = snap;
    // Drop the snapshot once this click has fully resolved.
    setTimeout(function() { clickSnapshot = null; }, 0);
  }, true);

  $(document).on('show.bs.modal', '.modal', function() {
    var modal = this,
      snap = clickSnapshot || [],
      newlyDisabled = [];
    $(CANDIDATES).each(function() {
      if (!isDisabled(this)) {
        return;
      }
      if (snap.indexOf(this) !== -1) {
        return; // already disabled before this open
      }
      if (this === modal || $.contains(modal, this)) {
        return; // inside the modal itself
      }
      // A form lock manages this element: its own unlock restores the state
      // recorded before the lock. Re-enabling it here would undo that, and
      // bring back the Printer's hidden sections after a cancel (#2769).
      if ($(this).data('fogPriorDisabled') !== undefined) {
        return;
      }
      // A conditional field: fog.conditional.fields.js decides its state, and
      // would take this change for the page's own. A cell the server locked
      // would then stay enabled.
      if ($(this).data('fogDisabled') !== undefined) {
        return;
      }
      newlyDisabled.push(this);
    });
    $.data(modal, 'fogReenableOnHide', newlyDisabled);
  });

  $(document).on('hidden.bs.modal', '.modal', function() {
    var list = $.data(this, 'fogReenableOnHide') || [];
    $(list).prop('disabled', false).removeClass('disabled')
      // A list decides again for its ticked rows (fogWatchActionBox()).
      .closest('.btn-actionbox').trigger('fogreenabled');
    $.removeData(this, 'fogReenableOnHide');
  });
}());
/**
 * The focus after a dialog that came from a menu (#4552).
 *
 * The menu item that opened the dialog is hidden by the time the dialog closes,
 * so Bootstrap leaves the focus on the page body. Put it on the button that
 * opens the menu. This is on document, so it covers every dialog and also runs
 * after the dialog's own handlers.
 */
(function() {
  var remembered = null, // the toggle of the menu whose item was clicked last
    dialogs = [], // the ones on screen, from show until hidden, oldest first
    showCount = 0;

  function isOff(el) {
    return $(el).is(':disabled') || $(el).parents().addBack().is(function() {
      return this.hidden || this.style.display === 'none' || $(this).hasClass('d-none');
    });
  }

  // A dialog that was removed while it was open never fires hidden.bs.modal.
  function isInPage(dialog) {
    return document.contains(dialog.modal);
  }

  // Capture phase: before the item's own handler opens the dialog. A DataTables
  // menu has no such toggle, so a click in it forgets the last one too.
  document.addEventListener('click', function(e) {
    remembered = $(e.target).closest('.dropdown-item').closest('.btn-group')
      .children('[data-bs-toggle="dropdown"]')[0] || null;
  }, true);

  $(document).on('show.bs.modal', function(e) {
    var below;
    if (e.isDefaultPrevented()) {
      return;
    }
    // One that is closing counts until its hidden.bs.modal is here: bootbox
    // removes its dialog a moment before that.
    dialogs = dialogs.filter(function(dialog) {
      return dialog.isClosing || isInPage(dialog);
    });
    below = dialogs[dialogs.length - 1];
    // Not in $.data(): the data goes with a dialog that is removed.
    dialogs.push({modal: e.target, toggle: remembered || (below ? below.toggle : null)});
    remembered = null;
    showCount++;
  }).on('hide.bs.modal', function(e) {
    dialogs.forEach(function(dialog) {
      if (dialog.modal === e.target && !e.isDefaultPrevented()) {
        dialog.isClosing = true;
      }
    });
  }).on('hidden.bs.modal', function(e) {
    // The first one: a dialog can open again in its own hidden.bs.modal handler.
    var closed = dialogs.filter(function(dialog) {
        return dialog.modal === e.target;
      })[0],
      showsAtClose = showCount;
    dialogs = dialogs.filter(function(dialog) {
      return dialog !== closed;
    });
    if (!closed || !closed.toggle) {
      return;
    }
    // By then the list has decided which buttons are on (fogWatchActionBox()),
    // and Bootstrap has done its own focus work.
    setTimeout(function() {
      var active = document.activeElement,
        toggle = closed.toggle,
        target;
      // Not .modal.show: the class comes after the fade of the backdrop.
      if (showCount !== showsAtClose || dialogs.some(isInPage)) {
        return;
      }
      if ((active && active !== document.body && !closed.modal.contains(active))
        || !document.contains(toggle)) {
        return;
      }
      target = [toggle].concat($(toggle).parent().find('button').not('.dropdown-item').get())
        .filter(function(el) {
          return !isOff(el);
        })[0];
      if (target) {
        target.focus();
      }
    }, 150);
  });
}());
/**
 * Password show/hide toggle. Any .fog-password-toggle button flips the password
 * input in its input-group between hidden and visible, so the user can confirm
 * what they typed (e.g. the login form).
 */
$(document).on('click', '.fog-password-toggle', function(e) {
  e.preventDefault();
  var input = $(this).closest('.input-group').find('input').first(),
    icon = $(this).find('i, span').first(),
    reveal = input.attr('type') === 'password';
  input.attr('type', reveal ? 'text' : 'password');
  icon.toggleClass('fa-eye', !reveal).toggleClass('fa-eye-slash', reveal);
  $(this).attr('aria-pressed', reveal ? 'true' : 'false');
});
// DataTables is not part of the slim (unauthenticated) asset set.
if ($.fn.dataTable) {
  $.fn.dataTable.ext.order['dom-checkbox'] = function(settings, col) {
      return this.api().column(col, {order:'index'}).nodes().map(function(td, i) {
        return $('input', td).prop('checked') ? '1' : '0';
    });
  };
}
/**
 * Adaptive height for the tables that scroll in their card (#853): infinite
 * scroll (Scroller), and scroll all rows (scrollAll, #4290).
 *
 * Instead of a hard-coded scrollY, size the scroll body to the space actually
 * available between the top of the rows and the bottom of the viewport, minus
 * whatever the DataTables wrapper renders below the body (the info line) and a
 * small gap. scrollCollapse keeps small tables short; this just raises the
 * ceiling for large ones so they fill the screen rather than wasting (or
 * crowding) vertical space. Recomputed on window resize and tab show.
 */
/**
 * Draw only if the table is actually short of rows.
 *
 * Called when a re-measure has raised Scroller's page length: the taller
 * viewport wants more rows than the last request asked for. That is not the
 * same as needing them -- a grid that already holds every row the server has
 * cannot be short, however tall it gets, and on a server-side table a draw it
 * does not need is a round trip plus a re-render of every loaded row.
 *
 * The first pass runs before the initial response has landed, when the row
 * count is not knowable yet. Rather than guess, wait for that draw and ask
 * again: by then the answer is a fact. Deferred at most once -- if the reply
 * still leaves the table short, fetch, and stop.
 *
 * @param {object} dt      the DataTables API for the table
 * @param {bool}   waited  internal: this is the re-check after the deferral
 *
 * @return {void}
 */
function fogFetchIfShort(dt, waited) {
  var settings = dt.settings()[0],
    xhr = settings ? settings.jqXHR : null,
    info;
  if (!waited && xhr && xhr.readyState !== 4) {
    dt.one('draw.dt', function() {
      fogFetchIfShort(dt, true);
    });
    return;
  }
  info = dt.page.info();
  // recordsDisplay is what the server says matches the current filter. Holding
  // that many means there is nothing left to ask for.
  if (info && dt.rows().count() >= info.recordsDisplay) {
    return;
  }
  dt.draw(false);
}
/**
 * Keep a list at its place while a draw(false) waits for the server.
 *
 * DataTables marks each draw as "sorted and searched", and goes to the top on
 * the next layout of such a list, unless the draw holds its place. It forgets
 * the hold as soon as the request is sent. So a column adjust in the time of
 * the request moved the box to the top, and the rows were drawn at the old
 * place: an empty list. A draw that holds its place has no new sort and no new
 * search to show from the top, so it needs no mark. The mark stays when a sort
 * or a search still waits for its answer: this draw then brings that one too.
 *
 * @param {DataTable.Api} table the table
 *
 * @return {void}
 */
function fogHoldPlace(table) {
  var toTop = false; // a new sort or search has no answer yet
  table.on('preXhr.dt.fogHold', function(e, settings) {
    if (settings !== table.settings()[0]) {
      return; // a table inside a row of this one
    }
    if (settings._drawHold !== true) {
      toTop = toTop || settings.bSorted || settings.bFiltered;
    } else if (!toTop) {
      settings.bSorted = settings.bFiltered = false;
    }
  }).on('draw.dt.fogHold', function(e, settings) {
    if (settings === table.settings()[0]) {
      toTop = false;
    }
  });
}
/**
 * Keep the place in a list when its number of rows changes.
 *
 * A list opens at the place where the person left it, and a refresh keeps the
 * place. Scroller works that place out from the old number of rows. When rows
 * are gone since, the list said "Showing 212 to 180 of 180 entries" and could
 * show no row. When rows were added, it could show a gap. So after a change,
 * Scroller reads the place again, and goes no further than the last rows. A
 * list with pages goes to its first page when its own page is gone.
 *
 * @param {DataTable.Api} table the table
 *
 * @return {void}
 */
function fogStayInList(table) {
  var own = table.settings()[0],
    settled = null, // the number of rows that the place is right for
    kept = null; // the first row in view of a list in a hidden tab
  if (!own) {
    return; // the page of this person has no such list
  }
  function check(e, settings) {
    if (settings !== own) {
      return; // a table inside a row of this one
    }
    var info = table.page.info(),
      scroller = settings.oScroller;
    if (!info.serverSide || !info.recordsDisplay) {
      return;
    }
    if (!scroller) {
      if (info.start >= info.recordsDisplay) {
        table.draw();
      }
      return;
    }
    if (info.recordsDisplay === settled) {
      return;
    }
    // After Scroller's own work on this draw, which ends in two timers.
    setTimeout(function() {
      var place = scroller.s,
        box = scroller.dom.scroller,
        height = place.heights.row,
        count = settings.fnRecordsDisplay(),
        start = settings._iDisplayStart,
        row;
      // A hidden box has no scroll position, and Scroller forgets the place
      // when the tab opens. fogSizeScroller() comes here again then.
      if (!$(box).is(':visible')) {
        kept = kept === null ? place.topRowFloat : kept;
        return;
      }
      // A new sort or search is on its way: its own draw comes here again.
      if (!height || settings.bSorted || settings.bFiltered) {
        return;
      }
      row = Math.min(
        kept === null ? place.topRowFloat : kept,
        Math.max(0, count - Math.floor(box.clientHeight / height))
      );
      box.scrollTop = scroller._domain('virtualToPhysical', row * height);
      // Scroller asks the server only when it needs other rows. The box can be
      // at this position already, and then it sends no event of its own.
      place.ingnoreScroll = false; // Scroller's own spelling
      place.forceReposition = true;
      place.lastScrollTop = -1;
      $(box).trigger('scroll');
      // Scroller wants the rows that are here, so the place is right. If not,
      // it has asked for others, and their draw is looked at again.
      if (place.targetTop === start) {
        settled = count;
        kept = null;
      }
    }, 20);
  }
  own._fogStayInList = check;
  table.on('draw.dt.fogInList', check);
}
/**
 * Re-measure a Scroller table without a redraw, and say whether it needs one.
 *
 * Scroller sizes its scroll body from heights.row * the record count, and it
 * writes that height only during a draw. measure(false) takes a new row height
 * but leaves the body at the height from the old one. A grid whose first
 * measure saw the 33 px "No data" row, or that was drawn in a hidden tab, then
 * keeps a body shorter than its 43 px button rows, and the last row is cut off
 * (#3210: 99 px of body for 129 px of rows).
 *
 * So the answer is true only when the table has rows and its body was sized
 * with a different row height. A match needs no draw, which keeps the
 * measure(false) calls in fogSizeScroller() free of the redraws #1486 removed.
 *
 * A server-side table never gets that draw: on a server-side table a draw is
 * a full request. Scroller's own _scrollForce() rewrites the body height
 * here instead, and the rows already on the page stay as they are.
 *
 * @param {object} dt  the DataTables API for the table
 *
 * @return {bool} true when the caller must redraw
 */
function fogMeasureScroller(dt) {
  var settings = dt.settings()[0],
    scroller = settings ? settings.oScroller : null,
    heights,
    virtual;
  dt.scroller.measure(false);
  if (!scroller || !scroller.dom || !scroller.dom.force ||
    !dt.rows().count()
  ) {
    return false;
  }
  // Compare the row height Scroller last sized the body with to the one it
  // has now, not the row height before and after this call. Scroller runs its
  // own measure(false) on init, after the first rows are drawn, so by the time
  // this runs the row height has often changed already while the body still
  // has the old height. heights.virtual is row height * records as of the last
  // _scrollForce(), and it is not capped, so the compare still works past the
  // 1,000,000 px cap on the body height.
  heights = scroller.s.heights;
  virtual = heights.row * dt.page.info().recordsDisplay;
  if (Math.abs((heights.virtual || 0) - virtual) <= 0.5) {
    return false;
  }
  if (settings.oFeatures.bServerSide) {
    // Scroller's own writer, so heights.virtual and heights.scroll (which the
    // scroll position math reads) move with the body height.
    if (typeof scroller._scrollForce === 'function') {
      scroller._scrollForce();
    } else {
      heights.virtual = virtual;
      heights.scroll = Math.min(virtual, 1e6);
      scroller.dom.force.style.height =
        Math.max(heights.scroll, heights.row) + 'px';
    }
    return false;
  }
  return true;
}
/**
 * Keep the row height Scroller measured from real rows when there are none.
 *
 * Scroller's measure() takes its row height from the first rows in the
 * table. With no rows to show -- a search that matches nothing -- that is the
 * 33 px "No matching records" row. Scroller measures on every window resize,
 * and FOG on every sizing pass, so a resize during an empty search left the
 * 33 px height behind, and clearing the search cut off the last 43 px button
 * row again (#3210).
 *
 * So while the table shows no rows, measure() skips the row height if it
 * already has one from real rows. Everything else it does (the viewport, the
 * page length) runs as before. Installed once, on the prototype, the same way
 * as fogMemoizeResponsiveMeasure().
 *
 * The row height is skipped too while a details row is open. Scroller clones
 * the first rows and takes the height of the second one, which can be the
 * details row. It then sizes the scroll range as rows x that height, and the
 * list ends in blank space. Scroller measures on every window resize, a phone
 * that rotates or hides its address bar included, so the guard is here and not
 * in FOG's own callers.
 *
 * The info line is corrected for the same row. Scroller reads "Showing N" off
 * the scroll position as if everything above it were rows, so the height of a
 * details row put N past the last row ("Showing 13 to 3 of 3"). While a
 * details row is open, _info() is told the row that is at the top of the box.
 *
 * It is corrected for a short list too. Scroller computes the last row from
 * the row height it measured, so a list whose 20 rows all show could say
 * "Showing 1 to 16 of 20". When the box does not scroll and holds every row,
 * _info() is told that all of them fit.
 *
 * @return {void}
 */
function fogGuardScroller() {
  var Scroller = $.fn.dataTable ? $.fn.dataTable.Scroller : null;
  if (!Scroller || !Scroller.prototype ||
    typeof Scroller.prototype.measure !== 'function' ||
    Scroller.prototype._fogGuarded
  ) {
    return;
  }
  Scroller.prototype._fogGuarded = true;
  var original = Scroller.prototype.measure;
  Scroller.prototype.measure = function() {
    var auto = this.s.autoHeight,
      empty = !this.s.dt.aiDisplay.length,
      // Children of this body only: a table nested in a details row has its
      // own Scroller, or none.
      open = $(this.s.dt.nTBody).children('tr.child').length > 0;
    if ((empty || open) && this.s._fogRowHeight) {
      this.s.autoHeight = false;
    }
    try {
      return original.apply(this, arguments);
    } finally {
      this.s.autoHeight = auto;
      if (!empty) {
        this.s._fogRowHeight = this.s.heights.row;
      }
    }
  };
  var info = Scroller.prototype._info;
  Scroller.prototype._info = function() {
    var box = this.dom.scroller,
      state = this.s,
      scrollTop = state.lastScrollTop,
      rowFloat = state.topRowFloat,
      baseRow = state.baseRowTop,
      viewport = state.heights.viewport;
    if (box.clientHeight > 0 && box.scrollHeight <= box.clientHeight &&
      $(state.dt.nTBody).children('tr:not(.child)').length === state.dt.fnRecordsDisplay()
    ) {
      try {
        // Row 0 is first, and Scroller cuts the last row to the row count.
        state.lastScrollTop = state.baseScrollTop;
        state.topRowFloat = 0;
        state.baseRowTop = 0;
        state.heights.viewport = Infinity;
        return info.apply(this, arguments);
      } finally {
        state.lastScrollTop = scrollTop;
        state.topRowFloat = rowFloat;
        state.baseRowTop = baseRow;
        state.heights.viewport = viewport;
      }
    }
    // Most lists: nothing is open, and no row is measured.
    if (!$(this.s.dt.nTBody).children('tr.child').length) {
      return info.apply(this, arguments);
    }
    var rows = this.s.dt.nTBody.children,
      view = this.dom.scroller.getBoundingClientRect(),
      place = -1,
      first = null,
      last = this.s.lastScrollTop,
      topRow = this.s.topRowFloat,
      rect, i;
    // Read the first row off the drawn rows, not off the scroll position:
    // Scroller moves the table by its height, which holds the details too.
    // A details row belongs to the parent row above it.
    for (i = 0; i < rows.length && first === null; i++) {
      place += rows[i].classList.contains('child') ? 0 : 1;
      rect = rows[i].getBoundingClientRect();
      if (rect.bottom > view.top + 1 && rect.top < view.bottom) {
        first = this.s.dt._iDisplayStart + place;
      }
    }
    // No drawn row in view: a jump that has not been redrawn yet.
    if (first === null) {
      return info.apply(this, arguments);
    }
    try {
      // Both of Scroller's ways to the first row are pointed at it. The small
      // fractions keep its floor() from losing a row to float error. The last
      // number still counts the rows that fit in the box, the ones the details
      // push out of view included.
      this.s.lastScrollTop = this.s.baseScrollTop +
        (first - this.s.baseRowTop) * this.s.heights.row + 0.001;
      this.s.topRowFloat = first + 0.000001;
      return info.apply(this, arguments);
    } finally {
      this.s.lastScrollTop = last;
      this.s.topRowFloat = topRow;
    }
  };
}
/**
 * Measure a table's natural column widths the cheap way.
 *
 * This is a like-for-like replacement for DataTables Responsive's own
 * _resizeAuto(). The measurement is identical -- build a throwaway copy of the
 * table at width:auto inside a 1px hidden box and read offsetWidth off a row of
 * empty cells -- but it assembles that copy with native cloneNode instead of
 * walking the DataTables API cell by cell.
 *
 * That walk is the cost. On the 86-row host list the shipped version spends
 * ~105ms a call, of which only ~25ms is the layout the browser is asked for and
 * ~15ms the cloning; the remaining ~65ms is rows().every() and cells().every()
 * doing 946 individual jQuery clones. Cloning each row once, natively, gets the
 * same answer in ~30ms. Measured 4.4x on hosts, 2.8x on images and users, with
 * byte-identical minWidth vectors at 1600/1280/1024/860/700px.
 *
 * (The vector does not change with viewport width, which is not a bug in the
 * test: the copy is measured at width:auto in a 1px box, so only content and
 * CSS are inputs. That is also what makes fogMemoizeResponsiveMeasure() safe.)
 *
 * Two cases hand back to the original rather than guess:
 *
 *  - childNodeStore holding anything. When a row's details are expanded
 *    Responsive MOVES the hidden columns' nodes into the child row, so a plain
 *    cloneNode of the parent would measure cells whose content has gone
 *    elsewhere and report those columns too narrow.
 *  - auto measurement switched off, per-table or per-column, where the original
 *    deliberately leaves minWidth alone.
 *
 * @param {function} original  Responsive's own _resizeAuto, for those cases
 *
 * @return {function} a replacement to install on the prototype
 */
function fogFastResizeAuto(original) {
  return function() {
    var dt = this.s.dt,
      columns = this.s.columns,
      i;
    // Same guard as the original: with auto off it writes no minWidth at all,
    // and anything else here would invent numbers it never had.
    if (!this.c.auto || $.inArray(true, $.map(columns, function(c) {
      return c.auto;
    })) === -1) {
      return;
    }
    if (!$.isEmptyObject(this.s.childNodeStore)) {
      return original.apply(this, arguments);
    }
    var visible = dt.columns().indexes().filter(function(index) {
        return dt.column(index).visible();
      }),
      node = dt.table().node(),
      clone = node.cloneNode(false),
      probe = document.createElement('tr'),
      body = document.createElement('tbody'),
      source = node.querySelectorAll('tbody > tr'),
      cells,
      row;
    // !important, because a table with the class w-100 has width:100%
    // !important. The copy then took the fixed layout of the live table in a
    // 1px box, measured almost nothing, and no column ever folded (#3745).
    clone.style.setProperty('width', 'auto', 'important');
    clone.style.position = 'relative';
    clone.appendChild(dt.table().header().cloneNode(true));
    // The search boxes must not fold a column: its box would go with it, in
    // the middle of a search. A paged grid scrolls in its card instead, and a
    // scrolling grid never counted them (#3745).
    $(clone).find('tr.fog-colsearch-row').remove();
    if (dt.table().footer()) {
      clone.appendChild(dt.table().footer().cloneNode(true));
    }
    clone.appendChild(body);
    // The empty row whose cells are what actually gets measured. One per
    // visible column, and it goes in FIRST so its cells are the ones the table
    // layout reports against.
    for (i = 0; i < visible.count(); i++) {
      probe.appendChild(document.createElement('td'));
    }
    body.appendChild(probe);
    for (i = 0; i < source.length; i++) {
      // Responsive's own child rows are not data and would skew the widths.
      if (source[i].className.indexOf('child') === -1) {
        body.appendChild(source[i].cloneNode(true));
      }
    }
    // Undo every display/width the live table is carrying so the copy is sized
    // by its content alone -- which is the whole point of the measurement.
    cells = clone.querySelectorAll('th, td');
    for (i = 0; i < cells.length; i++) {
      cells[i].style.display = '';
      cells[i].style.width = 'auto';
      cells[i].style.minWidth = '0';
      cells[i].removeAttribute('name');
    }
    if (this.c.details && this.c.details.type === 'inline') {
      // The control column is wider with the expand affordance on it, and the
      // original adds these to its copy unconditionally too.
      clone.className += ' dtr-inline collapsed';
    }
    row = document.createElement('div');
    row.style.cssText = 'width:1px;height:1px;overflow:hidden;clear:both';
    row.appendChild(clone);
    node.parentNode.insertBefore(row, node);
    for (i = 0; i < probe.children.length; i++) {
      // s.columns is indexed by COLUMN, the probe by visible position, and the
      // two only coincide while nothing is hidden.
      columns[dt.column.index('fromVisible', i)].minWidth =
        probe.children[i].offsetWidth || 0;
    }
    row.parentNode.removeChild(row);
  };
}
/**
 * Stop DataTables Responsive re-measuring every loaded row on every adjust.
 *
 * Responsive answers `column-sizing` -- which every columns.adjust() fires --
 * by running _resizeAuto(), and _resizeAuto() deep-clones the header, the
 * footer and EVERY row of the current page into a hidden table so the browser
 * will compute each column's natural width. With Scroller the "current page"
 * is every row fetched so far, so the cost is linear in the size of the list.
 * Measured on a 86-host list: 8 calls per load at ~140ms each, of which only
 * 15ms is building the clone -- the other ~125ms is the layout the browser is
 * forced into to answer offsetWidth.
 *
 * Most of those calls cannot produce a new answer. The widths _resizeAuto()
 * reads come only from the markup it clones; it measures with the table at
 * width:auto inside a 1px hidden box, so the viewport is not an input. Five of
 * the eight calls returned a vector byte-identical to the call before them.
 *
 * So sign exactly what gets cloned -- the table node's class list, the visible
 * column set, and the header/body/footer HTML -- and when the signature is
 * unchanged, restore the previous answer instead of re-measuring. Signing the
 * markup rather than a draw counter is what keeps this correct: Responsive
 * converges over two passes, adding `dtr-control` to the first column between
 * them, and that genuinely does change the answer. A coarser key would cache
 * the pre-convergence widths and leave the column permanently 17px narrow.
 *
 * The class list is sorted before signing because addClass()/removeClass()
 * reorder the tokens without changing what renders, and that alone defeated
 * the cache twice per load.
 *
 * The signature costs ~1.5ms against the ~140ms it skips. Nothing else caches
 * it, so a stale entry cannot outlive the table.
 *
 * Dropped on window resize: the markup does not change when the browser zooms
 * or the font size does, but the metrics do.
 *
 * @return {void}
 */
function fogMemoizeResponsiveMeasure() {
  var Responsive = $.fn.dataTable ? $.fn.dataTable.Responsive : null;
  if (!Responsive || !Responsive.prototype ||
    typeof Responsive.prototype._resizeAuto !== 'function' ||
    Responsive.prototype._fogMemoized
  ) {
    return;
  }
  Responsive.prototype._fogMemoized = true;
  // Swap in the cheap measurement first, so what the memo wraps -- and what
  // runs on a cache MISS -- is the fast one. Order matters: the memo must stay
  // the outer layer or a hit would still pay for a measurement.
  var original = fogFastResizeAuto(Responsive.prototype._resizeAuto);
  Responsive.prototype._resizeAuto = function() {
    var dt = this.s ? this.s.dt : null,
      node = dt ? dt.table().node() : null,
      footer,
      signature,
      i;
    // No table to sign: fall through untouched rather than guess.
    if (!node) {
      return original.apply(this, arguments);
    }
    // A table in a hidden tab measures every column as 0 px wide. Do not keep
    // that answer: when the tab is shown, the markup is the same, so a cached
    // 0 would tell Responsive that every column fits, and none would fold
    // (#3210: the Rules tab at 375 px, 507 px of table in a 267 px body,
    // until a window resize dropped the cache).
    if (!node.offsetWidth) {
      this._fogSignature = null;
      return original.apply(this, arguments);
    }
    footer = dt.table().footer();
    signature = String(node.className).split(/\s+/).sort().join(' ') + '\u0000' +
      dt.columns().indexes().filter(function(index) {
        return dt.column(index).visible();
      }).toArray().join(',') + '\u0000' +
      dt.table().header().innerHTML + '\u0000' +
      dt.table().body().innerHTML + '\u0000' +
      (footer ? footer.innerHTML : '');
    if (this._fogSignature === signature && this._fogMinWidths) {
      for (i = 0; i < this._fogMinWidths.length; i++) {
        // s.columns is the array _resizeAuto() writes minWidth into, and is
        // what _resize() reads a moment later to pick the columns to drop.
        if (this.s.columns[i]) {
          this.s.columns[i].minWidth = this._fogMinWidths[i];
        }
      }
      return;
    }
    var result = original.apply(this, arguments);
    this._fogSignature = signature;
    this._fogMinWidths = $.map(this.s.columns, function(column) {
      return column.minWidth;
    });
    return result;
  };
  $(window).on('resize.fogresponsivememo', function() {
    $('table.dataTable').each(function() {
      if (!$.fn.dataTable.isDataTable(this)) {
        return;
      }
      var settings = $(this).DataTable().settings()[0];
      if (settings && settings._responsive) {
        settings._responsive._fogSignature = null;
      }
    });
  });
}
/**
 * Is a scrolling table already sized correctly for the box it is in?
 *
 * columns.adjust() is the expensive half of every sizing pass -- it fires
 * column-sizing, which Responsive answers by re-measuring the whole loaded
 * page of rows -- and on a normal page load DataTables has already run it
 * several times of its own accord before FOG's .app-main ResizeObserver ever
 * fires: once when Responsive is constructed, once when the first response
 * makes the body overflow, once when Responsive settles which columns fit, and
 * once at init complete. That observer also fires for HEIGHT changes, and the
 * rows rendering is a height change, so the pass it wakes was re-doing work
 * the library had already done: ~50ms on an 86-row host list, for a set of
 * widths that came out byte-identical.
 *
 * What could not be answered by asking "have the inputs changed since last
 * time" is that the library's own adjust is sometimes not the last word.
 * Below the sidebar breakpoint the vertical scrollbar appears as a CONSEQUENCE
 * of the adjust that sized the table, so DataTables leaves the body table 15px
 * wider than the viewport it sits in and the pass here is what converges it.
 * An input-based gate skipped that and left the grid with a horizontal
 * scrollbar at 860px and 700px (771px of table in a 756px body).
 *
 * So ask the question directly instead. Two things have to hold, and if they
 * do, another adjust cannot produce a different answer:
 *
 *  - the body table exactly fills the scroll body's client area, which is what
 *    goes wrong when a scrollbar appears or disappears under it;
 *  - every header cell is the same width as the body cell beneath it, which is
 *    the misalignment the whole sizing path exists to prevent.
 *
 * Both are read after the max-height write, since that is an input to whether
 * the scrollbar is there at all.
 *
 * A table with no split (a paged one) has nothing to prove either way, so it
 * says no and is adjusted as before.
 *
 * @param {object} dt the DataTables API for the table
 *
 * @return {boolean} true when an adjust would be a no-op
 */
function fogColumnsAligned(dt) {
  var container = dt.table().container(),
    scrollBody = $('div.dt-scroll-body', container)[0],
    head = $('div.dt-scroll-head table', container)[0],
    body = $('div.dt-scroll-body table', container)[0],
    headCells,
    bodyCells,
    i;
  if (!scrollBody || !head || !body) {
    return false;
  }
  // clientWidth is an integer and the table's box is not, so a pixel of slack:
  // the mismatch this is looking for is a whole scrollbar wide.
  if (Math.abs(body.getBoundingClientRect().width - scrollBody.clientWidth) > 1) {
    return false;
  }
  // The header table must match the body table too. A grid first laid out in
  // a hidden tab keeps a 0px header strip, and an empty grid has no cells to
  // catch that below: it reported aligned, the adjust was skipped, and the
  // header stayed squeezed to one character (the user edit API tab's token
  // grid, empty until a token is issued).
  if (Math.abs(head.getBoundingClientRect().width - body.getBoundingClientRect().width) > 1) {
    return false;
  }
  // No rows, or the "no matching records" placeholder (one cell spanning the
  // lot): no column boundaries to be out of line.
  if (body.querySelector('tbody td.dt-empty')) {
    return true;
  }
  headCells = head.querySelectorAll('thead tr:first-child > th, thead tr:first-child > td');
  bodyCells = body.querySelectorAll('tbody tr:first-child > th, tbody tr:first-child > td');
  if (!bodyCells.length) {
    return true;
  }
  if (headCells.length !== bodyCells.length) {
    return false;
  }
  for (i = 0; i < headCells.length; i++) {
    if (Math.abs(headCells[i].getBoundingClientRect().width -
      bodyCells[i].getBoundingClientRect().width) > 1
    ) {
      return false;
    }
  }
  return true;
}
/**
 * The top of a node in the window when nothing around it is scrolled.
 *
 * getBoundingClientRect() alone answers for the present scroll position, so a
 * height taken from it grows by the scrolled distance (#4133). The page is not
 * the only scroller: a modal scrolls by itself, and does not move with the
 * page behind it.
 *
 * @param {Element} node the node to measure
 *
 * @return {number} the top in px
 */
function fogTopUnscrolled(node) {
  var top = node.getBoundingClientRect().top;
  while (window.getComputedStyle(node).position !== 'fixed' && node.parentElement) {
    node = node.parentElement;
    top += node.scrollTop;
  }
  return top;
}
function fogSizeScroller(dt, release) {
  // dt.init() can be null for nodes the table.dataTable selector also matches
  // but that aren't fully-initialized Scroller tables (e.g. the scrollY split
  // table's cloned header). Guard it so we skip them instead of throwing on
  // null.scroller, which would abort the caller's loop before the real table.
  var init = (dt && typeof dt.init === 'function') ? dt.init() : null;
  if (!init || !(init.scroller || init.scrollAll)) {
    return; // only tables that scroll in their card
  }
  // container() is null for a table whose wrapper is not in the document
  // yet. registerTable() calls this on a setTimeout(0) right after init, and
  // a grid built into a node that is still being attached -- a DataTables
  // child row is the case that found this -- gets here before its wrapper
  // lands. Guarded for the same reason init is above: `outer` below falls
  // back to `container`, so a null one reached getBoundingClientRect() and
  // threw an uncaught TypeError out of the timeout. Skipping is right rather
  // than merely safe -- there is nothing to measure against yet, and
  // whatever attaches the node re-runs the sizing pass once it has.
  var container = dt.table().container();
  if (!container) {
    return;
  }
  var body = $('div.dt-scroll-body', container);
  if (!body.length || !body.is(':visible')) {
    return; // not rendered, or in a hidden tab
  }
  // Measure to the bottom of the CARD, not of the DataTables container.
  //
  // The container ends at the info line ("Showing 1 to 21 of 86 entries").
  // The card carries a FOOTER below that holding the toolbar -- Delete
  // selected, Mass edit, Queue Task, Add to group, Add -- and sizing the
  // scroll body against the container therefore pushed exactly that footer's
  // height off the bottom of the window. The one card on the page that is
  // supposed to fit was the one whose buttons you could not reach without
  // scrolling, and the taller the window the more rows Scroller asked for, so
  // it never came back into view on its own.
  //
  // belowBody is a DISTANCE between two edges of the same box, so it is
  // correct even while the card is currently overflowing -- which it is, at
  // the moment this runs, on every load. Falls back to the container when
  // there is no card ancestor (a bare grid in a modal or a report).
  var outer = $(container).closest('.card')[0] || container;
  var bodyRect = body[0].getBoundingClientRect(),
    belowBody = outer.getBoundingClientRect().bottom - bodyRect.bottom,
    gap = 20, // breathing room above the window bottom
    avail = window.innerHeight - fogTopUnscrolled(body[0]) - belowBody - gap;
  if (avail < 150) {
    avail = 150; // sane floor
  }
  // Several lists in one card (a remote FOG server): each one would subtract
  // the lists below it, so each gets its start height instead. Only the boxes
  // that show count: a card can hold one table in each of its tabs.
  // A list with scrollFixed (fogStartLists(), $.fogOverview.registerGrid())
  // always keeps it: its page has several cards and scrolls by itself, so a
  // list low on the page would get the floor.
  if (init.scrollFixed ||
    init.scrollAll && $('div.dt-scroll-body', outer).filter(':visible').length > 1
  ) {
    body.css('max-height', init.scrollY);
  } else {
    body.css('max-height', avail + 'px');
  }
  // A table first laid out in a hidden tab renders its rows at zero width;
  // measure() below schedules a redraw at the real (now-visible) width, but that
  // redraw can land after this call returns, so the synchronous columns.adjust()
  // sizes the header against still-stale rows and the split stays misaligned
  // until a manual resize. Re-adjust once on the first draw after the table
  // becomes visible, when the real row widths exist. One-shot per table (flagged
  // on the settings object); the resize path runs on already-aligned rows so it
  // never needs this. Bound before measure() so it catches measure()'s redraw.
  //
  // Deferred a macrotask rather than run inside the draw, for the same reason
  // the shown.bs.tab handler is: during the draw the layout is not final yet.
  // Scroller sizes its viewport for a whole page of rows before the ajax has
  // said how many there really are, so the scroll body is still overflowing at
  // that moment. DataTables reserves the scrollbar's width on the header when it
  // sees that -- a padding-right on .dt-scroll-headInner -- and it never takes
  // the reservation back on its own. One tick later the row count is settled,
  // the body no longer overflows, and the same call computes a padding of zero.
  //
  // Measured on a one-row snapin list: padding-right stuck at 15px with the body
  // not overflowing, leaving the header 15px narrower than its rows (1540 against
  // 1555) and the column boundaries walking out -5, -8, -12, -15 across four
  // columns. Invisible wherever scrollbars are the overlay kind that occupy no
  // width, which is why it shows on a desktop browser and not in headless.
  var settings = dt.settings()[0];
  if (settings && !settings._fogPostShowAdjusted) {
    settings._fogPostShowAdjusted = true;
    dt.one('draw.dt.fogScroller', function() {
      setTimeout(function() {
        // The whole sizing pass, not just columns.adjust(): the height this
        // function sets is itself an input to whether the body overflows, so
        // re-deciding the height and the columns together is what makes the
        // reservation and the actual scrollbar agree. Re-entry is safe --
        // _fogPostShowAdjusted is already set, so this does not rebind.
        fogSizeScroller(dt);
      }, 0);
    });
  }
  // Recompute Scroller's virtual viewport for the new height.
  //
  // measure() redraws unless told not to, and on a server-side table a redraw
  // is a full round trip plus a re-render of every loaded row. This function
  // runs at least three times on a normal page load -- the deferred first pass
  // below registerTable(), the one-shot post-draw re-adjust above, and the
  // .app-main ResizeObserver firing once the rows have changed the layout --
  // so honoring the default cost the host list four identical fetches of the
  // same 86 rows and ~2.4s before the grid settled, against 22ms of server
  // time. Measured 2026-08-29 on 10.255.20.1.
  //
  // measure() changes two things a redraw is needed for. One is the page
  // length: viewportRows * displayBuffer, derived from the height just set. So
  // measure without redrawing, and redraw only when the new height genuinely
  // asks for MORE rows than are already loaded. A shorter viewport needs none
  // -- the rows for it are already there. The other is the row height: a new
  // one reaches the scroll body only through a draw, so redraw when the body
  // height does not match it (fogMeasureScroller(), #3210). That draw also
  // takes the new page length, so it replaces the fetch check. This is also
  // the path that fixes a grid drawn in a hidden tab once the tab is shown.
  if (init.scroller && dt.scroller && typeof dt.scroller.measure === 'function') {
    var lenBefore = dt.page.len();
    if (fogMeasureScroller(dt)) {
      dt.draw(false);
    } else if (dt.page.len() > lenBefore) {
      fogFetchIfShort(dt);
    }
  }
  // The list was in a hidden tab until now: go to the place it was left at.
  if (settings && settings._fogStayInList) {
    settings._fogStayInList(null, settings);
  }
  // Re-sync the scrollY header/body column widths. measure() only recomputes
  // the virtual viewport height, so a table first laid out in a hidden tab
  // keeps its zero-width header/body split (header narrow, body full-width)
  // until the columns are adjusted once it becomes visible.
  //
  // Gated on fogColumnsAligned(), because this is the expensive half and most
  // calls have nothing to do -- see that function for what "nothing to do"
  // means and how it is decided.
  //
  // The colgroup widths have to be released before the adjust to let the table
  // narrow (see fogReleaseColWidths), so that is done here rather than by the
  // caller -- releasing them and then skipping the adjust would leave the
  // table on auto widths.
  if (fogColumnsAligned(dt)) {
    return;
  }
  if (release) {
    fogReleaseColWidths(dt.table().node());
  }
  dt.columns.adjust();
}
/**
 * Re-sync every initialized table to the width (and, for a table that scrolls
 * in its card, the height) it now has.
 *
 * A scrolling table is TWO tables: DataTables puts the header in its own
 * .dt-scroll-head table and pins that table's width in a style attribute, while
 * the body table is width:100%. Nothing keeps the two in step by itself, so any
 * change to the container's width leaves the header at its old pixel width and
 * the body at the new one -- and because makeColumnsResizable() has switched
 * both to table-layout:fixed over a shared set of colgroup widths, the body's
 * surplus is shared out across its columns while the header's is not. The
 * result is a header whose column boundaries no longer line up with the rows
 * beneath them. columns.adjust() re-measures and rewrites both.
 */
/**
 * Hand a table's columns back to the browser, so the next columns.adjust() is a
 * real re-measure rather than a re-run of the numbers it already had.
 *
 * makeColumnsResizable() writes explicit px widths into every colgroup and puts
 * table-layout:fixed over the top. Those widths are a floor: a table whose cols
 * add up to 1796px cannot be measured at 1546px, so adjusting into a NARROWER
 * container leaves the table its old width and it simply overflows. (Widening
 * appears to work only because the body table is width:100% and grows anyway --
 * which is the very mismatch this whole path exists to fix.)
 *
 * Nothing is lost by clearing them. The hand-set layout is remembered as
 * per-column SHARES, and the column-sizing event that columns.adjust() fires
 * runs makeColumnsResizable() again, which re-seeds against the new width and
 * re-applies those shares -- so a dragged column keeps its proportion of the
 * table across the resize.
 */
function fogReleaseColWidths(node) {
  fogTableParts(node).tables
    .removeClass('fog-table-fixed')
    .find('colgroup > col').css('width', '');
}
/**
 * Hold a scrolling table still while its container is resizing.
 *
 * DataTables pins the .dt-scroll-head table's width in a style attribute; the
 * body table is width:100%. So the instant the container's width changes the
 * body tracks it and the header does not, and makeColumnsResizable() has put
 * table-layout:fixed over a shared colgroup, so the body shares its surplus out
 * across its columns while the header does not. Nothing puts the two back in
 * step until the debounced columns.adjust() in fogBindTableAutosize() runs.
 *
 * That is a long time to be wrong. Collapsing the sidebar animates .app-main
 * over ~290ms, the 150ms debounce restarts on every frame of it, and the adjust
 * is not free -- so the host list sat with a 1246px header against a 1496px
 * body, columns up to 37px out of line, until t=735ms. It is the misalignment
 * you can watch happen: the headers stay put and the rows walk right.
 *
 * Freezing the body at the header's width for the duration is what fixes it.
 * The two candidates were measured against each other: releasing the header's
 * pinned width so it grows with the body equalises the two TOTALS (250px of
 * mismatch down to 1.5px) but leaves the columns 36.75px out, because the
 * surplus is still shared out differently in a fixed-layout header than in the
 * body -- and additionally releasing the colgroups is far worse (86px), since
 * two tables left to size themselves from their own content never agree, which
 * is the whole reason this sizing path exists. Freezing measured 0.1px.
 *
 * So nothing moves until the adjust lands, and then it moves once, correctly.
 * Cheap on purpose: this runs per animation frame, so it must not call
 * columns.adjust(), which fires column-sizing and makes Responsive re-measure
 * every loaded row.
 *
 * @param {object} dt  the DataTables API for the table
 *
 * @return {void}
 */
function fogHoldBodyWidth(dt) {
  var container = dt.table().container(),
    head = $('div.dt-scroll-head table', container),
    body = $('div.dt-scroll-body table', container);
  if (!head.length || !body.length) {
    return; // not a scrolling table: one table, no split to keep in step
  }
  body.css('width', head[0].getBoundingClientRect().width + 'px');
}
/**
 * Undo fogHoldBodyWidth(), so the adjust that follows measures the real layout
 * rather than the width we pinned to stop it flickering.
 *
 * @param {object} dt  the DataTables API for the table
 *
 * @return {void}
 */
function fogReleaseBodyWidth(dt) {
  $('div.dt-scroll-body table', dt.table().container()).css('width', '');
}
function fogAdjustAllTables() {
  if (!$.fn.dataTable || !$.fn.dataTable.isDataTable) {
    return;
  }
  // Iterate initialized tables via isDataTable() rather than the 1.10-era
  // $.fn.dataTable.tables({api:true}).every() idiom, which throws in the
  // bundled 2.x/3.x build ("tables(...).every is not a function") and silently
  // aborted the entire post-show resize path on every shown.bs.tab.
  $('table.dataTable').each(function() {
    if (!$.fn.dataTable.isDataTable(this)) {
      return;
    }
    // Whatever fogHoldBodyWidth() pinned was there to stop the body drifting
    // away from the header mid-resize. It must go before we measure, or the
    // adjust below re-derives the layout from our own placeholder.
    fogReleaseBodyWidth($(this).DataTable());
    var dt = $(this).DataTable(),
      init = (dt && typeof dt.init === 'function') ? dt.init() : null;
    // Null init: a node the table.dataTable selector matches but that isn't a
    // table of its own (the scrollY cloned header). Nothing to size.
    if (!init) {
      return;
    }
    if (init.scroller || init.scrollAll) {
      // Height as well as width, and it does its own visibility check. The
      // width release goes with it rather than happening here: it is only
      // correct paired with the adjust that follows, and fogSizeScroller() is
      // what decides whether that adjust is needed at all.
      fogSizeScroller(dt, true);
      return;
    }
    // A paged table has no scroll body to measure, but it still needs its
    // columns re-adjusted -- and one sitting in a hidden tab measures zero, so
    // adjusting it there would write the zero widths in as fact.
    if (!$(this).is(':visible')) {
      return;
    }
    fogReleaseColWidths(this);
    dt.columns.adjust();
  });
}
function fogBindTableAutosize() {
  if ($.fn.dataTable.__fogScrollerBound) {
    return; // window/tab/observer handlers only need binding once per page
  }
  $.fn.dataTable.__fogScrollerBound = true;
  var debounce,
    lastWidth = null;
  function adjustSoon() {
    // Hold the body to the header's width first, synchronously, so the pair
    // cannot drift apart while the container moves. The debounce below is what
    // keeps the expensive re-measure off the per-frame path, but it also means
    // the mismatch would otherwise be on screen for the whole of the change
    // plus 150ms plus the adjust.
    //
    // Only on a WIDTH change. This observer also fires for height changes --
    // notably when the rows first render, which is not a resize at all -- and
    // pinning there would fight the initial layout. Width is the only input to
    // the header/body mismatch.
    var main = document.querySelector('.app-main'),
      width = main ? Math.round(main.getBoundingClientRect().width) : null;
    if (width !== null && width !== lastWidth) {
      lastWidth = width;
      $('table.dataTable').each(function() {
        if ($.fn.dataTable.isDataTable(this)) {
          fogHoldBodyWidth($(this).DataTable());
        }
      });
    }
    clearTimeout(debounce);
    debounce = setTimeout(fogAdjustAllTables, 150);
  }
  $(window).on('resize.fogScroller', adjustSoon);
  // The sidebar is the other thing that changes a table's width, and it does it
  // without a window resize: AdminLTE's push-menu toggle only adds/removes
  // body.sidebar-collapse, and the content area follows via a CSS transition.
  // So watch the content box itself rather than the window -- that covers the
  // toggle, AL4's own responsive collapse at the sidebar breakpoint, and any
  // other layout change that moves the edge, without this code having to know
  // about any of them. Observing the container (whose width comes from the
  // layout, not from what we write inside it) plus the debounce above means an
  // adjust cannot feed itself: the transition's intermediate widths coalesce
  // into one pass at the settled width.
  var main = document.querySelector('.app-main');
  if (main && typeof ResizeObserver === 'function') {
    new ResizeObserver(adjustSoon).observe(main);
  }
  // In-tab tables (edit pages) measure as zero-height while hidden; size them
  // once their tab is shown. Defer a tick: inside shown.bs.tab the revealed
  // tab's layout isn't final, so a synchronous columns.adjust() sizes against
  // a stale (~zero) width and leaves the header/body split misaligned until
  // the next redraw. One macrotask later the layout is settled.
  $(document).on('shown.bs.tab.fogScroller', function () {
    setTimeout(fogAdjustAllTables, 0);
  });
}
// DataTables' default errMode alerts "DataTables warning: table id=X - Ajax
// error" and then throws away the only thing that would explain it. That text
// names neither the status nor the reason, so a report of it arrives with
// nothing to act on -- and the server's own answer (a 404 from
// FOGPage::objectNotFound, a 406 carrying a SQLSTATE, a 403, a proxy timeout)
// is discarded by the browser before anybody reads it. Two separate bug
// reports have now been narrowed by hand purely because this alert says
// nothing.
//
// The replacement shows what the server actually said and logs the whole
// untruncated response to the console, so the next report carries its own
// diagnosis. Only the Ajax half is changed: a DataTables error with no request
// behind it (a column-count mismatch, say -- see registerExportTable) still
// reports its original message.
if ($.fn.dataTable) {
  $.fn.dataTable.ext.errMode = function(settings, helpPage, message) {
    var xhr = settings ? settings.jqXHR : null,
      tableId = (settings && settings.sTableId) ? settings.sTableId : 'table',
      detail = '';

    if (xhr) {
      if (xhr.responseJSON && xhr.responseJSON.error) {
        detail = $.apiErrorText(xhr.responseJSON);
      } else if (xhr.responseText) {
        // Truncated for the toast only; the console below keeps all of it. An
        // HTML error page is worth showing the first line of -- it is usually
        // the one that names the failure.
        detail = $.trim(xhr.responseText).substring(0, 300);
      }
      detail = 'HTTP ' + xhr.status
        + (detail ? ' - ' + detail : ' (empty response body)');
    }

    if (window.console && console.error) {
      console.error('FOG: table "' + tableId + '" failed to load', {
        dataTablesMessage: message,
        status: xhr ? xhr.status : null,
        response: xhr ? (xhr.responseJSON || xhr.responseText) : null
      });
    }

    $.notify(tableId, detail || message, 'error');
  };
  fogDetailsControl();
}
/**
 * Does a cell show the arrow that opens the details of its row?
 *
 * The style sheet of Responsive draws it only while columns are folded.
 *
 * @param {Element} cell the cell
 *
 * @return {boolean}
 */
function fogHasDetailsArrow(cell) {
  var arrow;
  if (!$(cell).hasClass('dtr-control')) {
    return false;
  }
  arrow = window.getComputedStyle(cell, '::before');
  return arrow.content !== 'none' && arrow.display !== 'none';
}
/**
 * Is a click in a cell a click on the control of its details?
 *
 * In a list where a click selects no row, the whole cell is the control. In
 * any other list only the arrow is. The arrow is a ::before of the cell, so it
 * is never the target of a click: only the position tells. Its part of the
 * cell is the space up to the start of the text, and at least 24 px, which a
 * finger can hit. A link or a field in the cell keeps its own click.
 *
 * @param {object}  dt    the DataTables API for the table
 * @param {Element} cell  the cell
 * @param {Event}   event the click
 *
 * @return {boolean}
 */
function fogOnDetailsControl(dt, cell, event) {
  var width = 24,
    rtl,
    box,
    range,
    text;
  if (!fogHasDetailsArrow(cell)
    || $(event.target).closest('a, button, input, select, textarea, label', cell).length
  ) {
    return false;
  }
  // The style of a table without selection, or with selection by code only.
  if (dt.select.style() === 'api') {
    return true;
  }
  rtl = window.getComputedStyle(cell).direction === 'rtl';
  box = cell.getBoundingClientRect();
  range = document.createRange();
  range.selectNodeContents(cell);
  text = $.grep($.makeArray(range.getClientRects()), function(rect) {
    return rect.width > 0;
  })[0];
  if (text) {
    width = Math.max(width, rtl ? box.right - text.right : text.left - box.left);
  }
  return (rtl ? box.right - event.clientX : event.clientX - box.left) < width;
}
/**
 * Make the details arrow of a row open and close the details, and only that.
 *
 * Responsive makes the whole first cell of a row the control while columns are
 * folded, and Select takes a click in the same cell. A row that is selected
 * by opening its details can be deleted or tasked by mistake (#4134). On a
 * phone that cell can be the only one, so it must do both: the
 * arrow is the control, and the rest is a cell like any other. Where a click
 * selects nothing, the whole cell stays the control.
 *
 * Responsive also opens the details on Enter, but it makes the control
 * focusable before it marks the control on the rows of a new draw. A list that
 * gets its rows from the server has new rows on each draw, so the keyboard
 * never reached the control there.
 *
 * @return {void}
 */
function fogDetailsControl() {
  // Every table asks before a click selects.
  $(document).on('user-select.dt', function(e, dt, type, cell, click) {
    // The Copy button of a command in a row copies, and only that.
    if ($(click.target).closest('.fog-code-copy').length || fogOnDetailsControl(dt, cell.node(), click)) {
      e.preventDefault();
    }
  });
  var proto = ($.fn.dataTable.Responsive || {}).prototype,
    detailsInit = proto && proto._detailsInit,
    controlClass = proto && proto._controlClass;
  if (!detailsInit || !controlClass || !proto._tabIndexes) {
    return;
  }
  proto._detailsInit = function() {
    var responsive = this,
      dt = this.s.dt;
    detailsInit.apply(this, arguments);
    if (this.c.details.type !== 'inline') {
      return;
    }
    function toggle(cell) {
      var tr = $(cell).closest('tr')[0],
        row = dt.row(tr);
      // Not a row of a table inside the details.
      if (row.any() && row.node() === tr) {
        responsive._detailsDisplay(row, false);
      }
    }
    // Responsive's own two handlers, with our answer to what the control is.
    $(dt.table().body()).off('click.dtr keyup.dtr')
      .on('click.dtr', 'td.dtr-control, th.dtr-control', function(e) {
        if (fogOnDetailsControl(dt, this, e)) {
          toggle(this);
        }
      })
      .on('keyup.dtr', 'td, th', function(e) {
        // Enter on a link or a field in the cell is not for the cell.
        if (e.keyCode !== 13 || e.target !== this || !$(this).data('dtr-keyboard')) {
          return;
        }
        if (fogHasDetailsArrow(this)) {
          toggle(this);
        } else {
          $(this).trigger('click');
        }
      });
  };
  proto._controlClass = function() {
    controlClass.apply(this, arguments);
    if ($(this.s.dt.table().node()).hasClass('collapsed')) {
      this._tabIndexes();
    }
  };
}
/**
 * Suffix FOGManagerController::UNADJUSTED_SUFFIX appends to a date column's
 * key when that row's value predates this server's move to UTC.
 */
var FOG_UNADJUSTED_SUFFIX = '__unadjusted';

/**
 * Puts the "not converted" marker on the cells the server flagged.
 *
 * The flag arrives as a SIBLING key on the row -- `hostLastDeploy` plus
 * `hostLastDeploy__unadjusted` -- and the glyph is added to the cell's DOM
 * here rather than to the value on the server. That split is the whole point.
 * A DataTables cell's data is escaped into the cell, is what sorting and
 * filtering compare, and is what the CSV/Excel buttons export; markup put
 * there prints as tags and rides into the download (GH-1245, GH-1446). Adding
 * it to the DOM after the fact leaves all three untouched -- and sorting on
 * the raw value is the honest behavior anyway, because within the
 * pre-boundary era the values are mutually consistent with each other.
 *
 * rowCallback rather than a columnDefs render for the same reason: a global
 * render would also have to be the render for every column, and ten list
 * pages define their own.
 *
 * @param {object} api  the DataTables API for the table
 * @param {Node}   tr   the row's <tr>
 * @param {object} data the row's data object
 * @param {string} note the sentence to show on hover, from the payload
 *
 * @return {void}
 */
function fogMarkUnadjusted(api, tr, data, note) {
  if (!note || !data || typeof data !== 'object') {
    return;
  }
  var columns = api.settings()[0].aoColumns,
    rowIndex = api.row(tr).index(),
    suffixLen = FOG_UNADJUSTED_SUFFIX.length,
    key,
    base,
    i,
    cell;
  for (key in data) {
    if (!data[key] || key.slice(-suffixLen) !== FOG_UNADJUSTED_SUFFIX) {
      continue;
    }
    base = key.slice(0, -suffixLen);
    for (i = 0; i < columns.length; i++) {
      if (columns[i].data !== base) {
        continue;
      }
      cell = api.cell(rowIndex, i).node();
      // A hidden column -- Responsive collapsed it, or column visibility
      // turned it off -- has no node to decorate. Responsive redraws the
      // child row from the cell data, which is exactly the value without
      // the glyph, so the marker is a visible-column affordance and the
      // tooltip is where the explanation lives.
      if (!cell || $(cell).find('.fog-unadjusted').length) {
        continue;
      }
      $(cell).append(
        $('<span class="fog-unadjusted text-muted ms-1"'
          + ' data-bs-toggle="tooltip" data-container="body">*</span>')
          .attr('title', note)
      );
    }
  }
}

/**
 * Suffix FOGManagerController::DISPLAY_SUFFIX appends to a date column's key.
 * It holds the date as the viewer chose to see it (#3154).
 */
var FOG_DISPLAY_SUFFIX = '__display';

/**
 * Paints the viewer's date and time format over the date cells of a row.
 *
 * The cell DATA stays the sortable `Y-m-d H:i:s` string, so sorting,
 * filtering and the CSV/Excel export are untouched. The server sends the
 * formatted string as a SIBLING key (`hostLastDeploy__display`) and only the
 * cell's text node is replaced here, for the same reason fogMarkUnadjusted()
 * decorates the DOM and not the value. Run it BEFORE fogMarkUnadjusted() so
 * the marker is appended after the new text.
 *
 * @param {object} api  the DataTables API for the table
 * @param {Node}   tr   the row's <tr>
 * @param {object} data the row's data object
 *
 * @return {void}
 */
function fogApplyDisplayDates(api, tr, data) {
  if (!data || typeof data !== 'object') {
    return;
  }
  var columns = api.settings()[0].aoColumns,
    rowIndex = api.row(tr).index(),
    suffixLen = FOG_DISPLAY_SUFFIX.length,
    key,
    base,
    i,
    j,
    cell,
    nodes;
  for (key in data) {
    if (!data[key] || key.slice(-suffixLen) !== FOG_DISPLAY_SUFFIX) {
      continue;
    }
    base = key.slice(0, -suffixLen);
    for (i = 0; i < columns.length; i++) {
      if (columns[i].data !== base) {
        continue;
      }
      // A hidden column has no node; the Responsive child row is handled by
      // fogApplyDisplayDatesChild().
      cell = api.cell(rowIndex, i).node();
      if (!cell) {
        continue;
      }
      nodes = cell.childNodes;
      for (j = 0; j < nodes.length; j++) {
        if (nodes[j].nodeType === 3
          && $.trim(nodes[j].nodeValue) === String(data[base])) {
          nodes[j].nodeValue = data[key];
          break;
        }
      }
    }
  }
}

/**
 * The same paint for a Responsive child row, which Responsive builds from the
 * cell DATA and so shows the machine string.
 *
 * @param {object} api the DataTables API for the table
 * @param {object} row the DataTables row API Responsive passed
 *
 * @return {void}
 */
function fogApplyDisplayDatesChild(api, row) {
  var data = row.data(),
    child = row.child(),
    columns = api.settings()[0].aoColumns,
    suffixLen = FOG_DISPLAY_SUFFIX.length,
    key,
    base,
    i;
  if (!data || !child || !child.length) {
    return;
  }
  for (key in data) {
    if (!data[key] || key.slice(-suffixLen) !== FOG_DISPLAY_SUFFIX) {
      continue;
    }
    base = key.slice(0, -suffixLen);
    for (i = 0; i < columns.length; i++) {
      if (columns[i].data !== base) {
        continue;
      }
      child.find('li[data-dtr-index="' + i + '"] .dtr-data').each(function() {
        if ($.trim($(this).text()) === String(data[base])) {
          $(this).text(data[key]);
        }
      });
    }
  }
}

// Holds a draw until the saved layout of the table has arrived.
//
// A page that opens with ?search= calls search().draw() right after it made
// the table. The layout can still be on its way then, and DataTables has no
// table body to draw into: "Cannot read properties of undefined (reading
// 'replaceChildren')" (#3506). The search is kept, and the first draw, which
// DataTables does itself when the layout is there, uses it.
function fogHoldEarlyDraw(table) {
  var settings = table.settings()[0],
    draw = table.draw;
  if (!settings || settings.bInitialised) {
    return table;
  }
  table.draw = function() {
    return settings.bInitialised ? draw.apply(this, arguments) : this;
  };
  return table;
}

/**
 * Puts new columns into a layout that was saved before a list had them.
 *
 * A saved layout holds its columns by position. Without this, a new column
 * takes the place of the column that was there, and is hidden when that one was
 * hidden. The rest of the layout stays.
 *
 * @param {object} state the saved layout
 * @param {object} added {at, count, width}: the opts.addedColumns of
 *                       registerTable(). width names the column whose text went
 *                       to the new ones: its saved width is not right any more.
 *
 * @return {object} the same layout
 */
function fogAddColumnsToState(state, added) {
  if (!added || !state || !state.columns || state.fogAddedColumns === added.count) {
    return state;
  }
  var shift = function(index) {
      return index < added.at ? index : index + added.count;
    },
    i;
  if (state.fogColWidths) {
    delete state.fogColWidths[added.width];
  }
  if (state.colReorder) {
    state.colReorder = state.colReorder.map(shift);
  }
  (state.order || []).forEach(function(order) {
    order[0] = shift(order[0]);
  });
  for (i = 0; i < added.count; i++) {
    state.columns.splice(added.at + i, 0, {visible: true});
    if (state.colReorder) {
      state.colReorder.splice(added.at + i, 0, added.at + i);
    }
  }
  return state;
}

// Build optional host asset columns from server-rendered headers. The server
// also uses these keys to allowlist the fields it can fetch for the grid.
function fogHostAssetColumns(table, opts) {
  var headers = table.find('thead th[data-host-asset]');
  var keys = table.find('thead th[data-host-asset], thead th[data-host-asset-existing]').map(function() {
    return $(this).attr('data-host-asset') || $(this).attr('data-host-asset-existing');
  }).get();
  if (!keys.length) {
    return;
  }
  var baseCount = opts.columns.length;
  opts.columns = opts.columns.concat(headers.map(function() {
    return {
      data: $(this).attr('data-host-asset'),
      visible: false,
      defaultContent: '',
      searchBuilderTitle: $(this).text(),
      render: $.fn.dataTable.render.text()
    };
  }).get());

  var load = opts.stateLoadParams;
  opts.stateLoadParams = function(settings, state) {
    // Keep layouts saved before the optional columns were appended.
    if (state.columns && state.columns.length === baseCount) {
      headers.each(function(index) {
        state.columns.push({visible: false});
        if (state.colReorder) {
          state.colReorder.push(baseCount + index);
        }
      });
    }
    if (load) {
      return load.apply(this, arguments);
    }
  };

  table.off('.fogHostAssets')
    .on('preXhr.dt.fogHostAssets', function(e, settings, request) {
      var api = new $.fn.dataTable.Api(settings);
      (request.columns || []).forEach(function(column, index) {
        if (keys.indexOf(column.data) !== -1) {
          column.globalSearch = api.column(index).visible();
        }
      });
    })
    .on('column-visibility.dt.fogHostAssets', function(e, settings, index) {
      var api = new $.fn.dataTable.Api(settings);
      if (keys.indexOf(api.column(index).dataSrc()) !== -1) {
        // Fetch newly shown values, and reevaluate the current search. That
        // search can match fewer rows now, so it goes back to the first page.
        api.draw(api.search() !== '');
      }
    })
    // The server leaves a hidden column out of the query, and so out of
    // _searchtypes. The Filter panel holds only the columns of that map: a
    // saved filter on a hidden column would lose its rule and list every
    // host. Bound before the handler in registerTable() that reads the map.
    .on('xhr.dt.fogHostAssets', function(e, settings, json) {
      if (!json || !json._searchtypes) {
        return;
      }
      keys.forEach(function(key) {
        if (!(key in json._searchtypes)) {
          json._searchtypes[key] = 'string';
        }
      });
    });
}

// Group a list by a column (#4303).
//
// The person picks the column in the menu of a column header or with the
// "Group by" button. The choice is a preference, and the page loads again: a
// grouped list has pages, and page scripts keep the object that
// registerTable() returned.

/**
 * The preference that holds the column a list is grouped by.
 *
 * @param {string} tableId the id of the table
 *
 * @return {string} the key, or '' for a table with no id
 */
function fogGroupPrefKey(tableId) {
  var key = fogStateKey({sTableId: tableId});
  // ?node=host and ?node=host&sub=list are one list.
  return key && key.replace(/^(dt\.[^.]*)\.\.dataTable$/, '$1.list.dataTable') + '.group';
}

/**
 * The value of a column option, as DataTables reads it: `columns` first, then
 * the first entry of `columnDefs` that names the column by its index.
 *
 * @param {object} opts  the options of registerTable()
 * @param {number} index the index of the column
 * @param {string} name  the option
 *
 * @return {*} the value, or undefined
 */
function fogColumnOption(opts, index, name) {
  var column = (opts.columns || [])[index],
    defs = [column || {}].concat((opts.columnDefs || []).filter(function(def) {
      var targets = [].concat(def.targets);
      return targets.indexOf(index) !== -1 || targets.indexOf('_all') !== -1;
    }));
  return defs.map(function(def) {
    return def[name];
  }).filter(function(value) {
    return value !== undefined;
  })[0];
}

/**
 * The keys of the columns that a person can sort a list by, by index. A column
 * that does not sort, has no key or sorts by another column gives ''.
 *
 * @param {jQuery} node the table
 * @param {object} opts the options of registerTable()
 *
 * @return {Array}
 */
function fogGroupKeys(node, opts) {
  var columns = opts.columns || node.find('thead tr').first().children().get();
  return columns.map(function(column, i) {
    var key = fogColName({
      data: fogColumnOption(opts, i, 'data'),
      name: fogColumnOption(opts, i, 'name')
    });
    return typeof key === 'string'
      && fogColumnOption(opts, i, 'orderable') !== false
      && fogColumnOption(opts, i, 'orderData') === undefined ? key : '';
  });
}

/**
 * Whether a person can group a list: it sorts freely and it can have pages.
 *
 * @param {jQuery} node the table
 * @param {object} opts the options of registerTable()
 *
 * @return {boolean}
 */
function fogCanGroup(node, opts) {
  return !!node.attr('id')
    && opts.ordering !== false
    && opts.paging !== false
    && !opts.rowGroup
    && !opts.orderFixed
    && fogGroupKeys(node, opts).some(Boolean);
}

/**
 * Whether the server sorts a list by a column, so its groups stay whole. A
 * list with its rows in the browser sorts by each column.
 *
 * @param {object} settings the DataTables settings object
 * @param {string} key      the key of the column
 *
 * @return {boolean}
 */
function fogServerGroups(settings, key) {
  return !settings.oFeatures.bServerSide
    || (settings._fogGroupable || {})[key] !== false;
}

/**
 * Where the grouped column is now. By its key: a person can move a column.
 *
 * @param {object} settings the DataTables settings object
 *
 * @return {number} the index, or -1
 */
function fogGroupIndex(settings) {
  return settings.aoColumns.map(fogColName).indexOf(settings._fogGroup.key);
}

/**
 * A text for a comparison with no regard to case and accents, as the sort of
 * the database does. It ignores spaces at the end too.
 *
 * @param {string} text the text
 *
 * @return {string}
 */
function fogFold(text) {
  return text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/\s+$/, '');
}

/**
 * The day of a date cell, as the cell shows it.
 *
 * Not from the raw value: some lists send it in the time zone of the server.
 *
 * @param {object} settings the DataTables settings object
 * @param {object} row      the row data
 *
 * @return {string} the day, or '' when the cell is no date
 */
function fogGroupDay(settings, row) {
  var column = settings.aoColumns[fogGroupIndex(settings)],
    get = $.fn.dataTable.util.get,
    shown = row[settings._fogGroup.key + FOG_DISPLAY_SUFFIX],
    format = document.documentElement.getAttribute('data-fog-date-format'),
    value,
    parts,
    day;
  if (shown) {
    // The time after the date is left over, and moment ignores it.
    day = moment(shown, format);
    return day.isValid() ? day.format(format) : '';
  }
  // A report sends the text that it shows: a date and a time.
  value = get(column.mData)(row);
  parts = /^(\d\S*(?: \S+){0,2}?) \d{1,2}:\d\d(?::\d\d)?(?: ?[AP]M)?$/i.exec(value);
  if (!parts || !moment(parts[1], [format, 'YYYY-MM-DD'], true).isValid()
    // A renderer can show another time than the value holds.
    || column.mRender && get(column.mRender)(value, 'display', row) !== value
  ) {
    return '';
  }
  return parts[1];
}

/**
 * What the rows of one group have in common.
 *
 * @param {object} settings the DataTables settings object
 * @param {object} row      the row data
 *
 * @return {string} the day or the folded text, '' for an empty cell
 */
function fogGroupValue(settings, row) {
  var column = settings.aoColumns[fogGroupIndex(settings)],
    value = $.fn.dataTable.util.get(column.mData)(row),
    text = value === null || value === undefined ? '' : String(value);
  // Route::EMPTY_CELL, as the server sends it or as the page holds it.
  if (text.replace('&mdash;', '\u2014') === '<span class="text-muted">\u2014</span>') {
    return '';
  }
  // With no renderer the value is the HTML of the cell. A DOMParser runs
  // nothing in it.
  if (!column.mRender && /[<&]/.test(text)) {
    text = new DOMParser().parseFromString(text, 'text/html').body.textContent;
  }
  return fogGroupDay(settings, row) || fogFold(text);
}

// The sort of the grouped column of a list with its rows in the browser. The
// sort of DataTables tells accents and kinds of empty cells apart, and a group
// must stay whole.
if ($.fn.dataTable) {
  $.fn.dataTable.ext.order['fog-group'] = function(settings, index) {
    return settings.aoData.map(function(row, i) {
      // DataTables leaves a hole for a row that a script removed.
      if (!row) {
        return '';
      }
      var value = fogGroupValue(settings, row._aData) === ''
        ? '' : settings.fastData(i, index, 'sort');
      return typeof value === 'string' ? fogFold(value) : value;
    });
  };
}

/**
 * The heading of a group from the HTML of a cell.
 *
 * A checkbox or a text field stays to look at. It loses its class, name and
 * ID, or the script of the page takes it for the one in the row.
 *
 * @param {string} html what the cell shows
 *
 * @return {string}
 */
function fogGroupHeading(html) {
  if (!/<(input|select|textarea|button)\b/i.test(html)) {
    return html;
  }
  var body = new DOMParser().parseFromString(html, 'text/html').body;
  $(body).find('input, select, textarea, button').each(function() {
    var field = this;
    Array.from(field.attributes).forEach(function(attribute) {
      if (['type', 'checked', 'value'].indexOf(attribute.name) < 0) {
        field.removeAttribute(attribute.name);
      }
    });
    field.setAttribute('disabled', '');
  });
  return body.innerHTML;
}

/**
 * Puts the rows of each group together, in the order of the first one.
 *
 * The sort key of a column can be coarser than its text: "120 (24 %)" and
 * "120 (30 %)" both sort by 120.
 *
 * @param {object} settings the DataTables settings object, after a sort
 *
 * @return {void}
 */
function fogGroupRows(settings) {
  var groups = new Map();
  settings.aiDisplayMaster.forEach(function(row) {
    var value = fogGroupValue(settings, settings.aoData[row]._aData);
    if (!groups.has(value)) {
      groups.set(value, []);
    }
    groups.get(value).push(row);
  });
  settings.aiDisplayMaster = [].concat.apply([], Array.from(groups.values()));
}

/**
 * Sets the options that group a list, when the person grouped it by a column
 * that it still has.
 *
 * @param {jQuery} node the table
 * @param {object} opts the options of registerTable()
 *
 * @return {boolean} whether the list has a group
 */
function fogGroupList(node, opts) {
  var saved = document.getElementById('fog-table-groups'),
    key,
    index,
    group,
    settings;
  try {
    key = JSON.parse(saved.textContent)[fogGroupPrefKey(node.attr('id'))];
  } catch (e) {
    // No groups on this page.
  }
  index = key ? fogGroupKeys(node, opts).indexOf(key) : -1;
  if (index < 0) {
    return false;
  }
  group = {key: key, dir: 'asc'};
  // The column always sorts first (orderFixed). A click on its header would
  // add it to the order of the person as well, so DataTables does not sort by
  // that header: fogGroupTable() turns the groups around instead.
  opts.orderFixed = {pre: [[index, group.dir]]};
  if (opts.columns) {
    opts.columns = opts.columns.slice();
    opts.columns[index] = $.extend({}, opts.columns[index], {
      orderable: false,
      orderDataType: 'fog-group'
    });
  } else {
    opts.columnDefs = [
      {targets: index, orderable: false, orderDataType: 'fog-group'}
    ].concat(opts.columnDefs || []);
  }
  opts.rowGroup = {
    emptyDataGroup: '(empty)',
    dataSrc: function(row) {
      return fogGroupValue(settings, row);
    },
    // Not the second argument: RowGroup writes it as HTML, and it is the raw
    // value. The heading shows what the cell shows.
    startRender: function(rows) {
      var first = rows.indexes()[0],
        api = new $.fn.dataTable.Api(settings),
        row = api.row(first).data();
      if (fogGroupValue(settings, row) === '') {
        return '(empty)';
      }
      return $.escapeHtml(fogGroupDay(settings, row))
        || fogGroupHeading(String(api.cell(first, fogGroupIndex(settings)).render('display')));
    }
  };
  // The first moment the settings exist, before the first draw.
  // Not in the namespace that fogGroupTable() clears.
  node.off('.foggroupinit').on('preInit.dt.foggroupinit', function(e, dtSettings) {
    var loaded = dtSettings.oLoadedState;
    settings = dtSettings;
    settings._fogGroup = group;
    // The direction belongs to one column: a new group starts ascending.
    if (loaded && loaded.fogGroup === group.key && loaded.fogGroupDir === 'desc') {
      group.dir = 'desc';
    }
    fogGroupSort(new $.fn.dataTable.Api(settings));
  }).on('order.dt.foggroupinit', function(e, dtSettings) {
    if (dtSettings === settings && !settings.oFeatures.bServerSide) {
      fogGroupRows(settings);
    }
  });
  return true;
}

/**
 * Sorts a grouped list by its column first, and takes that column out of the
 * order of the person. The next draw shows it.
 *
 * @param {object} table the DataTables API for the table
 *
 * @return {void}
 */
function fogGroupSort(table) {
  var settings = table.settings()[0],
    index = fogGroupIndex(settings);
  table.order.fixed({pre: [[index, settings._fogGroup.dir]]});
  settings.aaSorting = settings.aaSorting.filter(function(entry) {
    return entry[0] !== index;
  });
}

/**
 * Wires the menus of a list that can be grouped, and the sort of its group.
 *
 * @param {object}  table   the DataTables API for the table
 * @param {boolean} grouped whether the list has a group
 *
 * @return {void}
 */
function fogGroupTable(table, grouped) {
  var settings = table.settings()[0];

  // By DataTables' own attribute, not by column().header(): see the note on
  // assocHeading(). A cell of the column search row has no such attribute.
  function columnOf(th) {
    return settings.aoColumns[Number(th.getAttribute('data-dt-column'))];
  }
  function openMenu(e, th, at) {
    var column = fogGroupColumns(table).filter(function(entry) {
      return entry.column === columnOf(th);
    })[0];
    if (!column) {
      return;
    }
    e.preventDefault();
    fogGroupMenu([{
      text: 'Group by ' + column.title,
      run: function() {
        fogGroupChoose(table, column.key);
      }
    }].concat(settings._fogGroup ? [{
      text: 'Remove grouping',
      run: function() {
        fogGroupChoose(table, '');
      }
    }] : []), th, at);
  }

  table.off('.foggroup');
  table.on('init.dt.foggroup', function() {
    if (grouped) {
      fogGroupSort(table);
    }
    // Bound here: the wrapper does not exist before.
    $(table.table().container())
      .off('.foggroup')
      .on('contextmenu.foggroup', 'thead th[data-dt-column]', function(e) {
        openMenu(e, this, {left: e.clientX, top: e.clientY});
      })
      .on('keydown.foggroup', 'thead th[data-dt-column]', function(e) {
        if (e.key === 'ContextMenu' || (e.key === 'F10' && e.shiftKey)) {
          openMenu(e, this);
        }
      })
      .on('click.foggroup keydown.foggroup', 'thead th[data-dt-column]', function(e) {
        var group = settings._fogGroup;
        if (!group || columnOf(this) !== settings.aoColumns[fogGroupIndex(settings)]
          || (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ')
        ) {
          return;
        }
        e.preventDefault();
        group.dir = group.dir === 'asc' ? 'desc' : 'asc';
        fogGroupSort(table);
        table.draw(false);
      });
  });
  if (!grouped) {
    return;
  }
  // ColReorder 2.0.3 moves the fixed order itself. This does not rely on it.
  table.on('columns-reordered.dt.foggroup', function() {
    fogGroupSort(table);
  });
  // FOGManagerController::order() skips a column that the request marks as
  // not orderable.
  table.on('preXhr.dt.foggroup', function(e, dtSettings, data) {
    var column = (data.columns || [])[fogGroupIndex(settings)];
    if (column) {
      column.orderable = true;
    }
  });
  table.on('stateSaveParams.dt.foggroup', function(e, dtSettings, data) {
    data.fogGroup = settings._fogGroup.key;
    data.fogGroupDir = settings._fogGroup.dir;
  });
  // DataTables gives a header that does not sort no tab stop.
  table.on('draw.dt.foggroup', function() {
    $(table.table().header())
      .find('th[data-dt-column="' + fogGroupIndex(settings) + '"]')
      .attr('tabindex', 0);
  });
}

/**
 * The columns that a person can group a list by now, and the column of the
 * group. That one stays when it is hidden or folded.
 *
 * @param {object} table the DataTables API for the table
 *
 * @return {Array} column (of settings.aoColumns), key and title
 */
function fogGroupColumns(table) {
  var settings = table.settings()[0],
    group = settings._fogGroup;
  return settings.aoColumns.map(function(column, i) {
    var title = $('<div>').html(column.sTitle).text().trim();
    return {
      column: column,
      key: fogColName(column),
      title: title || fogColName(column),
      sorts: column.bVisible && column.bSortable
        && column.aDataSort.length === 1 && column.aDataSort[0] === i
    };
  }).filter(function(entry) {
    return typeof entry.key === 'string' && entry.key !== ''
      && (group && entry.key === group.key
        || entry.sorts && fogServerGroups(settings, entry.key));
  });
}

/**
 * Opens the choices of the "Group by" button.
 *
 * @param {object}  table  the DataTables API for the table
 * @param {Element} button the button
 *
 * @return {void}
 */
function fogGroupToolbarMenu(table, button) {
  var group = table.settings()[0]._fogGroup,
    now = group ? group.key : '';
  fogGroupMenu(fogGroupColumns(table).concat([{key: '', title: 'None'}]).map(function(entry) {
    return {
      text: entry.title,
      checked: entry.key === now,
      run: function() {
        fogGroupChoose(table, entry.key);
      }
    };
  }), button);
}

/**
 * Opens a small menu. The arrow keys move in it, and Escape closes it and
 * gives the focus back.
 *
 * Not a `.dropdown-menu`: Bootstrap takes the arrow keys and Escape in one,
 * and throws when it has no toggle.
 *
 * @param {Array}   items  text, run and, in a list of choices, checked
 * @param {Element} opener what opened the menu
 * @param {object}  at     left and top in the window, under the opener without
 *
 * @return {void}
 */
function fogGroupMenu(items, opener, at) {
  var box = opener.getBoundingClientRect(),
    menu = $('<div class="fog-group-menu" role="menu"></div>'),
    buttons;

  function close() {
    menu.remove();
    $(document).off('.foggroupmenu');
    window.removeEventListener('scroll', closeOnScroll, true);
  }
  function closeOnScroll(e) {
    if (e.target !== menu[0]) {
      close();
    }
  }

  // An open menu closes itself on this.
  $(document).trigger('mousedown.foggroupmenu');
  items.forEach(function(item) {
    $('<button type="button" tabindex="-1"></button>')
      .attr(item.checked === undefined
        ? {role: 'menuitem'}
        : {role: 'menuitemradio', 'aria-checked': String(item.checked)})
      .text(item.text)
      .on('click', function() {
        close();
        opener.focus();
        item.run();
      })
      .appendTo(menu);
  });
  // Inside an open modal: Bootstrap keeps the focus in there.
  menu.appendTo($(opener).closest('.modal')[0] || document.body);
  at = at || {left: box.left, top: box.bottom};
  menu.css({
    left: Math.max(0, Math.min(at.left, window.innerWidth - menu.outerWidth())),
    top: Math.max(0, Math.min(at.top, window.innerHeight - menu.outerHeight()))
  });
  buttons = menu.children();
  menu.on('contextmenu', false).on('keydown', function(e) {
    var step = {ArrowDown: 1, ArrowUp: -1}[e.key];
    if (step) {
      buttons.eq((buttons.index(document.activeElement) + step) % buttons.length).focus();
    } else if (e.key === 'Escape' || e.key === 'Tab') {
      // Tab goes on from here to what comes next.
      close();
      opener.focus();
    }
    if (step || e.key === 'Escape') {
      e.preventDefault();
      e.stopPropagation();
    }
  });
  $(document).on('mousedown.foggroupmenu', function(e) {
    if (!menu[0].contains(e.target)) {
      close();
    }
  });
  window.addEventListener('scroll', closeOnScroll, true);
  (buttons.filter('[aria-checked="true"]')[0] || buttons[0]).focus();
}

/**
 * Saves the group of a list and loads the page again, on the same tab.
 *
 * @param {object} table the DataTables API for the table
 * @param {string} key   the key of the column, '' for no group
 *
 * @return {void}
 */
function fogGroupChoose(table, key) {
  var node = table.table().node(),
    group = table.settings()[0]._fogGroup,
    prefKey = fogGroupPrefKey(node.id);

  function saved(err) {
    var pane = $(node).closest('.tab-pane').attr('id');
    if (err) {
      $.notifyFromAPI(err.responseJSON, err);
      return;
    }
    if (pane) {
      history.replaceState(history.state, '', '#' + pane);
    }
    $.reloadKeepingToasts();
  }
  function save() {
    if (key) {
      fogPrefStore(prefKey, key, saved);
    } else {
      fogPrefDelete(prefKey, saved);
    }
  }

  if (key === (group ? group.key : '')) {
    return;
  }
  if (!fogHasUnsavedForm()) {
    save();
    return;
  }
  bootbox.confirm('This page has unsaved changes. Discard them?', function(ok) {
    if (ok) {
      save();
    }
  });
}

/**
 * Whether a person changed a form of the page and did not save it.
 *
 * @return {boolean}
 */
function fogHasUnsavedForm() {
  return $('#ajaxPageWrapper form').is(function() {
    return $(this).data('fogUnsaved');
  });
}
// The note is on the form, so it goes with the page. processForm() clears it,
// and so does closing the dialog that holds the form.
// Only a person's change has an originalEvent, or comes from Select2. A field
// in a list is a filter or the state of a row.
$(document).on('input change select2:select', '#ajaxPageWrapper form :input', function(e) {
  if ((e.originalEvent || e.type === 'select2:select') && !$(this).closest('.dt-container').length) {
    $(this).closest('form').data('fogUnsaved', true);
  }
}).on('hidden.bs.modal', function(e) {
  $(e.target).find('form').removeData('fogUnsaved');
});

$.fn.registerTable = function(onSelect, opts) {
  opts = opts || {};
  fogHostAssetColumns($(this), opts);

  // Idempotent; every grid calls this and only the first does any work.
  fogMemoizeResponsiveMeasure();
  fogGuardScroller();

  // Before the mode is chosen below: a grouped list has pages (#4303).
  var canGroup = fogCanGroup($(this), opts),
    grouped = canGroup && fogGroupList($(this), opts);

  // Resolved on the first rowCallback; see the note there.
  var unadjustedTable = null;

  // Which columns are Description, filled in once opts and the defaults have
  // been merged. Declared here so stateLoadCallback below closes over it --
  // that callback is defined before the answer is known and runs long after.
  var descriptionColumns = [],
    keptDescriptionColumns = [];

  // Default row count comes from FOG_VIEW_DEFAULT_SCREEN (hidden #pageLength).
  var pageLength = parseInt($('#pageLength').val());

  // That setting arrives as a STRING, and until schema step 397 a fresh
  // install seeded it as the page name 'SEARCH' -- step 17 pre-dates the
  // setting being repurposed into a row count. parseInt() answers NaN, and
  // `pageLength: NaN` is not something DataTables catches: it is only the
  // infinite-scroll branch below that ever had a fallback, so classic paging
  // took the NaN straight through. Normalize here so neither mode depends on
  // the setting being sane.
  //
  // -1 is left alone -- it is the legitimate "All" from the length menu.
  // Scroller cannot use it, but that is the branch below's problem and it
  // already handles it.
  if (isNaN(pageLength) || pageLength === 0 || pageLength < -1) {
    pageLength = 25;
  }

  // Paging style is admin-selectable via FOG_TABLE_SCROLL_MODE (hidden
  // #scrollMode). Default is infinite (virtual-scroll) when unset.
  //
  // Scroller needs one row height for all rows, and cuts each cell to one line.
  // Two things turn it off regardless of that setting:
  //  - rowGroup: grouped tables inject category header rows that Scroller's
  //    virtual row-height math can't reconcile, so any table using rowGroup is
  //    auto-paged (no per-table flag needed).
  //  - scroller:false: a table whose rows can be tall. It scrolls in its card
  //    too, with all its rows in the page at once (scrollAll below, #4290).
  //    It has pages only when the server holds the rows (serverSide), and no
  //    list of FOG does both (#4299).
  //
  // In-tab edit tables (MACs, snapins, printers, history, ...) are hidden at
  // init, where Scroller's scrollY measures a display:none table as zero width
  // and the split header/body columns start misaligned. They still use infinite
  // scroll for UI consistency with the top-level lists: the shown.bs.tab handler
  // in fogBindTableAutosize() re-measures (scroller.measure) and re-syncs the
  // columns (columns.adjust) once the tab is visible, which is the first moment
  // the real widths exist. Selection/association is unaffected by deferRender —
  // checkbox toggles POST per-row immediately ($.checkItemUpdate) and bulk
  // actions read the DataTables API (rows({selected:true})), never the DOM.
  var mayScroll =
    !opts.rowGroup &&
    (($('#scrollMode').val() || 'infinite').toLowerCase() !== 'paged');
  var infiniteScroll = mayScroll && opts.scroller !== false;
  var scrollAll =
    mayScroll &&
    opts.scroller === false &&
    !opts.serverSide &&
    opts.paging === undefined;
  var pagingMode = infiniteScroll ? 'infinite' : (scrollAll ? 'all' : 'paged');
  // The height that the scroll box starts with. Not a DataTables option. A
  // table that passes scrollFixed keeps it: see fogSizeScroller().
  var scrollHeight = opts.scrollHeight || '55vh';
  delete opts.scrollHeight;

  var defaults = {
    paging: true,
    lengthChange: true,
    // Marks any date the server flagged as predating this install's move to
    // UTC. The note itself rides the payload (see the xhr handler below), so
    // this is a no-op on an install that has not crossed the boundary and on
    // every client-side table, neither of which sends one.
    rowCallback: function(tr, data) {
      // The description is the row's tooltip rather than a column of its own
      // -- see fogDescriptionColumns(). A native `title` rather than a
      // Bootstrap tooltip on purpose: this runs for every row of every draw,
      // and a 500-row grid has no business building 500 tooltip instances for
      // text nobody may hover. The clipped-cell handler further down sets a
      // title on the CELL, which correctly wins over this one where a cell's
      // own content is what has been cut off.
      if (data && typeof data.description === 'string' && data.description) {
        tr.title = data.description;
      }
      // Reached through the callback's own `this`, which DataTables sets to
      // the table's jQuery instance, and NOT through the row: rowCallback runs
      // while the row is still DETACHED -- DataTables builds every <tr>, fires
      // this for each, and attaches the tbody afterward -- so
      // $(tr).closest('table') matches nothing and .DataTable() hands back an
      // API with no settings behind it. Reading settings()[0] off that threw
      // "Cannot read properties of undefined" on the first ajax draw of every
      // grid, and the throw aborted the draw: one row rendered, the
      // header/body split never sized, and nothing but the console said so.
      //
      // The API registerTable() holds comes first, because this.api() looks
      // the table up in DataTables' list of tables. A new table with the same
      // id takes the old one off that list, and the old one can still draw a
      // late answer: the Overview panes do that on a quick change (#3745).
      // During DataTable() itself there is no such API yet, and this.api()
      // works.
      //
      // Cached because it is otherwise a settings-array scan per row.
      if (!unadjustedTable) {
        unadjustedTable = table || this.api();
      }
      // Before the marker, so the glyph lands after the formatted text.
      fogApplyDisplayDates(unadjustedTable, tr, data);
      var note = unadjustedTable.settings()[0].fogUnadjustedNote;
      // No note means nothing to mark: an install that has not crossed the
      // boundary does not send one, and neither does a client-side table.
      if (!note) {
        return;
      }
      fogMarkUnadjusted(unadjustedTable, tr, data, note);
    },
    searching: true,
    ordering: true,
    info: true,
    // Drag a heading to move a column. Off until now, which meant the saved
    // state below had no positions to save -- "customise the layout" and
    // "remember the layout" are one feature, not two.
    colReorder: true,
    // Column order, which columns are showing, page length and sort now
    // persist per user, through the preference store rather than
    // localStorage -- see stateSaveCallback below. Searches and the row
    // SELECTION are deliberately NOT part of it; fogStripVolatileState() says
    // why. The selection in particular is put there by the Select extension
    // itself, not by anything here, so it has to be taken back out.
    stateSave: true,
    // Long enough that a layout survives a holiday. DataTables discards a
    // state older than this, which is the escape hatch if a saved layout ever
    // goes bad: it ages out rather than following someone forever.
    stateDuration: 60 * 60 * 24 * 365,
    stateSaveCallback: function(settings, data) {
      var key = fogStateKey(settings);
      var value;
      // Record WHICH COLUMN is sorted, not just its index. DataTables and
      // ColReorder disagree about which frame a saved order index is in, and
      // the sort lands on a different column after a reload once anything has
      // been dragged -- reproduced with stock DataTables 2.0.8, ColReorder
      // 2.0.3 and the library's own localStorage callbacks, so it is not
      // ours to fix here. The key survives any reordering, and fogApplyOrder()
      // puts the sort back where it belongs once the table is up.
      data.fogOrder = fogOrderKeys(settings, data.order);
      // Hand-set column widths, as each column's SHARE of the table keyed by
      // column name -- see fogColWidthStore. Absent on a table nobody has
      // resized, and JSON.stringify drops the key entirely in that case, so
      // this costs a saved state nothing until someone drags a border.
      data.fogColWidths = fogColWidthStore[settings.sTableId];
      // Separate the configured default from DataTables' current length,
      // which can come from the length menu or Scroller's viewport size.
      data.fogPaging = {mode: pagingMode, pageLength: opts.pageLength};
      // A layout with this number has the new columns (fogAddColumnsToState()).
      if (opts.addedColumns) {
        data.fogAddedColumns = opts.addedColumns.count;
      }
      value = JSON.stringify(fogStripVolatileState(data));
      if (!key || window.fogLayoutsReset) {
        return;
      }
      // Written to both. The preference is what makes the layout follow you
      // to another machine. localStorage is what a table uses when it cannot
      // read the preference. The server wins on load.
      try {
        window.localStorage.setItem(key, value);
      } catch (e) {}
      fogPrefStore(key, value);
    },
    stateLoadCallback: function(settings, callback) {
      var key = fogStateKey(settings);
      var local = null;
      // RETURN UNDEFINED, ALWAYS. DataTables waits for the callback only when
      // this function returns undefined -- `void 0 !== ret && useIt(ret)`. Any
      // other return value, null included, is taken as the state itself, so
      // the table loads "no saved layout" and the answer this function is
      // waiting for arrives too late to be used. Nothing errors; the feature
      // just silently does not work.
      if (!key) {
        callback(null);
        return;
      }
      try {
        local = window.localStorage.getItem(key);
      } catch (e) {}
      fogPrefFetch(key, function(err, value) {
        // The copy in this browser counts only when the request fails. An
        // empty answer means "no layout": it was reset, perhaps in another
        // browser, so the copy goes too (#3975).
        var raw = err ? local : value;
        if (!err && !value) {
          try {
            window.localStorage.removeItem(key);
          } catch (e) {}
        }
        if (!raw) {
          callback(null);
          return;
        }
        try {
          // Strip on the way IN as well. A value stored by an older release
          // -- or by localStorage before this shipped -- can carry a saved
          // search, and restoring one invisibly is the failure this whole
          // arrangement is written to avoid.
          var state = fogAddColumnsToState(fogStripVolatileState(JSON.parse(raw)), opts.addedColumns);
          // Both preference sources can contain a length and position from
          // before an admin changed the default or scroll mode. Old layouts
          // without paging metadata also need to use the current defaults.
          if (!state.fogPaging || state.fogPaging.mode !== pagingMode ||
              state.fogPaging.pageLength !== opts.pageLength) {
            delete state.length;
            delete state.start;
            delete state.scroller;
          }
          // Put the column widths back before the table exists, which is what
          // makes them available to the very first sizing pass: DataTables
          // waits for this callback, and makeColumnsResizable() reads the
          // store rather than the state.
          if (state.fogColWidths) {
            fogColWidthStore[settings.sTableId] = state.fogColWidths;
          }
          state = fogShowKeptDescriptionState(keptDescriptionColumns, state);
          callback(fogHideDescriptionState(descriptionColumns, state));
        } catch (e) {
          // A corrupt or truncated value means "no saved layout", not a
          // broken table. JSON.parse throwing here would otherwise take out
          // the whole grid.
          callback(null);
        }
      });
      // Asynchronous: see the note above -- undefined is what makes
      // DataTables wait for the callback rather than acting on the return.
      return;
    },
    autoWidth: false,
    responsive: true,
    lengthMenu: [
      [10, 25, 50, 100, 250, 500, -1],
      [10, 25, 50, 100, 250, 500, 'All']
    ],
    pageLength: pageLength,
    buttons: [
      {
        extend: 'selectAll',
        // Only the rows that match the search: a grid that holds all its
        // rows would also select, and then delete, the hidden ones (#3526).
        selectorModifier: {search: 'applied'},
        text: '<i class="far fa-square-check"></i> Select All'
      },
      {
        extend: 'selectNone',
        text: '<i class="far fa-square"></i> Deselect All'
      },
      searchBuilderButton,
      savedFiltersButton,
      columnSearchButton,
      // Which columns are showing has been SAVED per user since the layout
      // work -- it rides in the same state as column order, page length and
      // sort -- but nothing on a management grid ever let anyone change it.
      // The control existed only on the export and report toolbars, so the
      // preference could be restored and never set. Same definition as those
      // two, deliberately: three copies of one button that behaved
      // differently would be worse than the gap.
      {
        extend: 'colvis',
        // See the note on the export toolbar's copy of this button.
        columns: ':not(.noVis)',
        text: '<i class="fas fa-table-columns"></i> Column Visibility'
      },
      groupByButton,
      {
        // Named so the merge below can drop it from a client-side grid.
        name: 'fogRefresh',
        text: '<i class="fas fa-arrows-rotate"></i> Refresh',
        action: function(e, dt, node, config) {
          fogRefreshGrid(dt);
        }
      }
    ],
    pagingType: 'simple_numbers',
    select: {
      style: 'multi+shift'
    },
    // Length menu, buttons and search share ONE flex row, search pushed right.
    // Search used to sit on a row of its own above the buttons, which spent a
    // full line of height on one input and left the rest of that line blank.
    // .fog-dt-search lets the search box shrink to fit beside the buttons
    // (fog-default-ui.scss); flex-wrap drops it to its own line only when
    // even the shrunk box has no room.
    // .table-responsive scrolls a table that is wider than its card, as the
    // scroll body does for a scrolling grid. Without it the page scrolls
    // sideways (#3745).
    dom: "<'fog-dt-toolbar d-flex flex-wrap align-items-center gap-2'lB<'fog-dt-search ms-auto'f>><'row'<'col-sm-12'<'table-responsive't>r>><'row'<'col-sm-5'i><'col-sm-7'p>>",
    retrieve: true,
    // Bootstrap tooltips bind to elements present at init time; rows drawn by
    // DataTables (incl. Scroller redraws) arrive later, so re-init any tooltip
    // markup (e.g. the MAC vendor icon) within the table on every draw.
    drawCallback: function () {
      try {
        $(this.api().table().node())
          .find('[data-bs-toggle="tooltip"]')
          .tooltip();
      } catch (e) {}
    }
  };

  if (infiniteScroll || scrollAll) {
    // The table scrolls in its card, with no page-number bar and no length
    // menu. scrollCollapse keeps small tables (e.g. association lists in edit
    // views) from showing an empty viewport.
    defaults.scrollY = scrollHeight;
    defaults.scrollCollapse = true;
    defaults.lengthChange = false;
    defaults.dom = "<'fog-dt-toolbar d-flex flex-wrap align-items-center gap-2'B<'fog-dt-search ms-auto'f>><'row'<'col-sm-12'tr>><'row'<'col-sm-12'i>>";
  }
  if (scrollAll) {
    defaults.paging = false;
    // Not a DataTables option: it marks the table for fogSizeScroller() and
    // fogAdjustAllTables(), which read it from dt.init().
    defaults.scrollAll = true;
  }
  if (infiniteScroll) {
    // Virtual-scroll: rows load in chunks as you scroll. Scroller needs a finite
    // chunk size, so fall back when pageLength is "All" (-1) or unset.
    if (!pageLength || pageLength < 1) {
      defaults.pageLength = 50;
    }
    defaults.scroller = true;
    defaults.deferRender = true;
  }

  // Page-specific buttons, APPENDED to the shared set rather than replacing
  // it. Passing `buttons` in opts cannot do this: fogDefaults() is a shallow
  // merge, so a page that supplied its own array would silently lose Select
  // All, the search builder, saved filters, column search, column visibility
  // and Refresh. Pulled off opts for the same reason columnResize is --
  // DataTables has no such option and would only carry it around.
  if (opts.extraButtons && opts.extraButtons.length) {
    defaults.buttons = defaults.buttons.concat(opts.extraButtons);
  }
  delete opts.extraButtons;

  // A table that does not select does not get the buttons that select.
  //
  // `select: false` used to turn selection off and leave Select All and
  // Deselect All sitting in the toolbar, where they were enabled, clickable
  // and did nothing -- on 33 tables, including every report pane and the
  // read-only event logs. The buttons live in `defaults.buttons` while the
  // opt-out arrives in `opts`, so nothing connected the two.
  //
  // Dropped rather than disabled: a permanently grayed-out control still asks
  // the reader what would enable it. The PHP half of the same statement is
  // FOGPage::$selectable, which suppresses "Delete selected".
  //
  // A grid that selects one row only does not get them either: Select All
  // there picks one row by itself (#3526).
  if (opts.select === false || (opts.select && opts.select.style === 'single')) {
    defaults.buttons = defaults.buttons.filter(function(b) {
      return !b || (b.extend !== 'selectAll' && b.extend !== 'selectNone');
    });
  }

  // Column resizing is on for every table. Pulled off opts before they reach
  // DataTables, which has no such option and would only carry it around.
  var columnResize = opts.columnResize !== false;
  delete opts.columnResize;

  if (infiniteScroll) {
    // Clip overlong cells to an ellipsis rather than letting them run on.
    //
    // Scoped to Scroller tables on purpose. Scroller sizes its virtual
    // viewport from a UNIFORM row height, so rows there have to stay one line
    // -- and DataTables' own scroll CSS already forces white-space:nowrap for
    // that reason, which today means long text simply overflows its column.
    // Clipping is what turns that into something readable. A paged or grouped
    // table, and one with all its rows in the page (scrollAll), has no such
    // constraint and keeps wrapping, which is the better behavior when rows
    // are allowed to be tall.
    $(this).addClass('fog-table-clip');
  }

  opts = $.fogDefaults(opts, defaults);

  // Refresh reloads the grid's ajax source. A client-side grid (data: [],
  // filled by its own poll) has none: the button emptied it and threw
  // "Cannot read properties of null (reading 'url')". Leave it off those.
  if (!opts.ajax && Array.isArray(opts.buttons)) {
    opts.buttons = opts.buttons.filter(function(b) {
      return !b || b.name !== 'fogRefresh';
    });
  }
  if (!canGroup && Array.isArray(opts.buttons)) {
    opts.buttons = opts.buttons.filter(function(b) {
      return b !== groupByButton;
    });
  }

  // Description becomes the row tooltip on every grid, not a column on any of
  // them. Applied after the merge so it covers the columns the caller passed.
  descriptionColumns = fogDescriptionColumns(opts.columns);
  keptDescriptionColumns = fogKeptDescriptionColumns(opts.columns);

  // Teach the Filter button what each column IS, and hide from it the columns
  // it could never filter.
  //
  // Both facts have to come from the server. A server-side grid hands the
  // browser ONE PAGE, so DataTables' own type sniffing only ever sees the rows
  // that page happens to hold -- a datetime column that is empty on page one
  // sniffs as text and loses its calendar and its before/after conditions, and
  // which columns those are changes with the sort. And some displayed columns
  // are computed by the query rather than selected from a table (a group's
  // member count, a site's four counts: 'removeFromQuery'), so a rule against
  // one is dropped server-side -- better to leave it out of the picker than to
  // offer a filter that silently does nothing. The server answers both in
  // _searchtypes, keyed by column name, with false for "not searchable".
  //
  // Bound to xhr rather than applied at init because the payload is the first
  // moment either fact exists. SearchBuilder reads them when the user adds a
  // rule, which cannot happen before the table has drawn. A client-side table
  // sends no _searchtypes and is left to DataTables' sniffing, which is
  // reliable there because it has every row.
  //
  // Bound BEFORE the table is constructed, on the node rather than through
  // the API, because a table whose ajax answers synchronously fires its first
  // xhr inside the DataTable() call -- so a handler added afterward misses
  // the only response that ever carries these facts and silently does
  // nothing.
  // Namespaced 'xhr.dt.fogsb', not 'xhr.fogsb': DataTables fires its events
  // as 'xhr.dt', and jQuery only runs a handler whose namespaces cover the
  // ones triggered -- so a plain '.fogsb' handler is never called at all, and
  // silently so. The extra name is what lets the off() below remove this one
  // handler when registerTable() is re-run over a retrieved table.
  $(this).off('xhr.dt.fogsb').on('xhr.dt.fogsb', function(e, settings, json) {
    // Stashed on SETTINGS, which is the one object that is the table. A
    // DataTables Api is constructed fresh per call, so a property set on one
    // is gone by the next -- and rowCallback cannot close over the note
    // anyway, because it is defined before the first response exists and runs
    // after every one. Read before the _searchtypes guard below: a grid can
    // carry unadjusted dates whether or not the server typed its columns.
    if (json && typeof json._unadjustednote === 'string') {
      settings.fogUnadjustedNote = json._unadjustednote;
    }
    if (json && json._groupable) {
      settings._fogGroupable = json._groupable;
      // The server does not sort by this column, so a heading would come back
      // again and again.
      if (settings._fogGroup && !fogServerGroups(settings, settings._fogGroup.key)) {
        new $.fn.dataTable.Api(settings).rowGroup().disable();
      }
    }
    if (!json || !json._searchtypes) {
      return;
    }
    var types = json._searchtypes,
      columns = settings.aoColumns,
      searchable = [],
      i,
      key;
    for (i = 0; i < columns.length; i++) {
      key = columns[i].data;
      // Absent from the map means the column is not one of the server's at
      // all -- a checkbox or an action column - and false means it is one
      // the server refuses to match on.
      if (!(key in types) || types[key] === false) {
        continue;
      }
      columns[i].searchBuilderType = types[key];
      searchable.push(i);
    }
    if (settings._searchBuilder) {
      // searchBuilder.columns is a normal option; it is only being written
      // late because what belongs in it arrives with the first response.
      // SearchBuilder re-reads it every time it draws a rule's column list.
      settings._searchBuilder.c.columns = searchable;
    }

    // The other front end onto the same filtering: a row of boxes under the
    // header. Built here for the same reason the types are applied here --
    // this response is the first moment the server has said what each column
    // is, and a box whose condition list did not match its column would be
    // offering filters the server then drops.
    //
    // Rebuilt on every response rather than once: DataTables re-renders the
    // header whenever it recalculates widths, and in scrolling mode the
    // header lives in a clone, so the row cannot be assumed to have survived.
    // The values are carried across from the DataTables column state, which
    // is the thing that actually holds the search.
    var api = new $.fn.dataTable.Api(settings);
    // Stashed so the column-visibility rebuild has them; that fires with no
    // response of its own.
    settings._fogSearchTypes = types;
    fogColumnSearchRow(api, types);
    fogColumnSearchRestore(api);
    api.buttons('colsearch:name').enable();
    // Only once. This handler runs on every response, and re-applying would
    // fight a user who closed the row and then changed a page.
    if (!settings._fogAffordancesDone) {
      settings._fogAffordancesDone = true;
      fogAffordanceRestore(api, 'searchrow', function() {
        $(api.table().container()).addClass('fog-colsearch-on');
        fogColumnSearchLayout(api);
      });
    }
  });

  var table = fogHoldEarlyDraw($(this).DataTable(opts));

  fogWatchActionBox(table, onSelect);

  // Responsive builds its child rows from cell data, so the date shows the
  // machine string there; repaint it when a child row is shown (#3154).
  $(this).off('responsive-display.dt.fogdisp').on('responsive-display.dt.fogdisp', function(e, dtApi, row, showHide) {
    if (showHide) {
      fogApplyDisplayDatesChild(table, row);
    }
  });

  // Delegated off the table's container so the handlers survive the row being
  // rebuilt -- which it is on every draw, and again whenever a column is
  // shown or hidden. 'input' rather than 'change' so typing filters as you go;
  // debounced because each keystroke is a server round trip.
  //
  // Deferred, and that is the whole point of the function: with server-side
  // data DataTables does not build the wrapper until the first response has
  // arrived, so at the moment DataTable() returns, table().container() is
  // still null. Binding there binds to an EMPTY jQuery set -- silently, since
  // .on() on nothing is not an error -- and the result is a search row that
  // renders, accepts typing, and filters nothing.
  //
  // Called twice on purpose. Straight away covers registerTable() being
  // re-run over an already-initialized table (retrieve:true), where the
  // container exists and no further init event will ever fire; on init.dt
  // covers the normal first run. The .off() makes the overlap harmless.
  var columnSearchTimer = null;
  function fogBindColumnSearch() {
    var container = table.table().container();
    if (!container) {
      return;
    }
    $(container)
      .off('.fogcolsearch')
      .on('change.fogcolsearch', 'select.fog-colsearch-mode', function() {
        fogColumnSearchApply(table, $(this).closest('div.fog-colsearch'));
      })
      .on('change.fogcolsearch', 'input.fog-colsearch-input[type="date"]', function() {
        fogColumnSearchApply(table, $(this).closest('div.fog-colsearch'));
      })
      .on('input.fogcolsearch', 'input.fog-colsearch-input[type="text"]', function() {
        var group = $(this).closest('div.fog-colsearch');
        clearTimeout(columnSearchTimer);
        columnSearchTimer = setTimeout(function() {
          fogColumnSearchApply(table, group);
        }, 400);
      })
      .on('keydown.fogcolsearch', 'input.fog-colsearch-input', function(e) {
        if (e.which !== 13) {
          return;
        }
        // Enter means "now", not "also submit the form this table sits in".
        e.preventDefault();
        clearTimeout(columnSearchTimer);
        fogColumnSearchApply(table, $(this).closest('div.fog-colsearch'));
      });
  }
  fogBindColumnSearch();
  $(this)
    .off('init.dt.fogcolsearch')
    .on('init.dt.fogcolsearch', fogBindColumnSearch);

  // A hidden column's box has to go with it, and the remaining boxes have to
  // re-line-up: the header only carries cells for visible columns, so every
  // box after the hidden one would otherwise be pointed one column off.
  // column-visibility for the obvious reason; column-sizing because
  // DataTables re-renders the header (and in scrolling mode re-clones it)
  // whenever it recalculates widths, which drops anything appended to it;
  // column-reorder because dragging a heading changes which column each
  // cell position is showing, and a box left where it was would then be
  // filtering a different column than the one above it.
  // Both are cheap when nothing has changed -- the builder returns early if
  // the row it finds already describes the right columns.
  // init and draw are here for the saved layout: ColReorder applies a restored
  // column order after the first response, so the row built by the xhr handler
  // above describes the layout as it was BEFORE the restore. Without these two
  // the boxes stay pinned to that stale layout and quietly filter the wrong
  // columns for the rest of the visit.
  table.on('init.dt', function() {
    fogApplyOrder(table);
  });
  if (canGroup) {
    fogGroupTable(table, grouped);
  }
  table.on(
    'column-visibility.dt column-sizing.dt column-reorder.dt init.dt draw.dt',
    function() {
        var types = table.settings()[0]._fogSearchTypes;
        if (!types) {
            return;
        }
        fogColumnSearchRow(table, types);
        fogColumnSearchRestore(table);
    }
  );

  if (columnResize) {
    var tableNode = $(this);
    // Bound to column-sizing rather than draw: DataTables rebuilds the header
    // (and, in scroll mode, re-clones it) whenever it recalculates widths --
    // an ajax load, a tab becoming visible, a Responsive collapse -- and the
    // strips go with it. draw fires on every Scroller redraw, which would mean
    // re-measuring the header on every scroll tick for nothing.
    table.on('column-sizing.dt', function() {
      tableNode.makeColumnsResizable(table);
    });
    table.on('column-visibility.dt', function(e, settings, column, visible) {
      fogForgetHiddenColWidth(settings, column, visible);
    });
    // The columns that were folded at the last event. Kept as columns, not as
    // positions: a drag can fold one column and bring another back in the same
    // position.
    var lastFolded;
    table.on('responsive-resize.dt', function(e, api, shown) {
      var columns = api.settings()[0].aoColumns,
        last = lastFolded && columns.map(function(column) {
          return lastFolded.indexOf(column) === -1;
        });
      // Stored first: the adjust can fire this event again.
      lastFolded = columns.filter(function(column, i) {
        return !shown[i];
      });
      fogForgetReturnedColWidths(api, shown, last);
    });
    // First pass deferred: at this point an ajax table has not drawn yet and
    // the scroll header clone may not exist.
    setTimeout(function() {
      tableNode.makeColumnsResizable(table);
    }, 0);
  }

  // Keep every table sized to its container on resize, sidebar toggle and tab
  // show. Bound for paged tables too, not just Scroller ones: the header/body
  // split that goes out of alignment is created by scrollX/scrollY, but a paged
  // table still carries the fixed colgroup widths makeColumnsResizable() wrote
  // at the old container width and needs the same re-adjust.
  fogBindTableAutosize();
  if (infiniteScroll) {
    // Size the scroll body to fill the available height now, deferred so the
    // table is laid out in the DOM first.
    setTimeout(function() { fogSizeScroller(table); }, 0);
    // Measure the row height again on the first draw that has rows (#3210).
    // Scroller first measures the "No data" or "Loading" row, which is shorter
    // than a row with buttons. A grid that loads empty gets its first rows
    // from an Add, long after the sizing passes above, so this handler stays
    // bound until rows exist and then removes itself. Every later draw costs
    // only the count. A hidden grid is left to the tab-shown sizing pass.
    table.on('draw.dt.fogRowHeight', function() {
      if (!table.rows().count()) {
        return;
      }
      table.off('draw.dt.fogRowHeight');
      setTimeout(function() {
        if ($(table.table().container()).is(':visible') &&
          fogMeasureScroller(table)
        ) {
          table.draw(false);
        }
      }, 0);
    });
  } else if (scrollAll) {
    // All tables and not only this one: a second list in a card changes the
    // height of the first (see fogSizeScroller()). Again after init, because
    // the table has no wrapper to size until its saved layout has arrived.
    var sizeSoon = function() {
      setTimeout(fogAdjustAllTables, 0);
    };
    sizeSoon();
    table.on('init.dt', sizeSoon);
  }

  fogHoldPlace(table);
  fogStayInList(table);

  if (onSelect !== undefined && typeof(onSelect) === 'function') {
    table.on('select deselect', function( e, dt, type, indexes) {
      onSelect(dt.rows({selected: true}));
    });
  }

  return table;
};
/**
 * Start each list whose rows the server printed (FOGPageRender::listTable()).
 *
 * reinitialize() calls it for the page. A script calls it for a part of the
 * page that it replaced.
 *
 * @param {Element|jQuery} root where to look, the whole document without it
 *
 * @return {void}
 */
function fogStartLists(root) {
  // DataTables is not part of the slim (unauthenticated) asset set.
  if (!$.fn.dataTable) {
    return;
  }
  $('table[data-fog-list]', root || document).each(function() {
    if ($.fn.dataTable.isDataTable(this)) {
      return;
    }
    var rows = $('tbody tr', this),
      columnDefs = $('thead th', this).map(function(i) {
        // The name is what a saved layout calls the column: see fogColName().
        var def = {targets: i, name: 'c' + i},
          values = rows.map(function() {
            return $(this).children().eq(i).attr('data-order');
          }).get();
        if (values.length) {
          // Named here, because DataTables takes the key of an address for a
          // number: 40e000001 (14.0.0.1) reads as 400. A long run of digits
          // stays text, because a number that long is not exact.
          def.type = values.every(function(value) {
            return /^-?\d{1,15}$/.test(value);
          }) ? 'num' : 'string';
          // DataTables aligns a number to the right.
          def.className = 'text-start';
        }
        return def;
      }).get();
    // DataTables reads this text as HTML when it has an "&" in it.
    $('td[data-search]', this).attr('data-search', function(i, text) {
      return $.escapeHtml(text);
    });
    $(this).registerTable(null, {
      select: this.hasAttribute('data-fog-select') ? {style: 'multi+shift'} : false,
      serverSide: false,
      scroller: false,
      responsive: false,
      // Not a DataTables option: see fogSizeScroller().
      scrollFixed: true,
      order: [],
      columnDefs: columnDefs
    });
  });
}
/**
 * Build an export-list DataTable.
 *
 * Every *.export.js page built the same server-side, non-selectable table off
 * the shared exportButtons and the getExportList endpoint -- only the table's
 * column list and default sort ever differed. This owns that shared envelope so
 * each page is a single call: pass the columns (mark hidden ones with
 * visible:false, as DataTables columns support directly) and, optionally, a
 * non-default sort. The Common.search deep-link is wired the same way here that
 * every page wired it by hand.
 *
 * @param {Array}  columns DataTables column defs ({data:'x'[, visible:false]})
 * @param {Object} opts    optional overrides: {order}
 * @return {DataTable}
 */
/**
 * Register an export table.
 *
 * The columns array is POSITIONAL against the <th> row, which FOGPage::export()
 * builds from the class's $databaseFields (plus 'primac' for hosts and a
 * trailing 'associations' where getAssociationConfig() supplies one). So every
 * field must appear here, in that same order -- DataTables walks each <th>,
 * looks up aoColumns[i], and raises error 18 "Incorrect column count" when one
 * is missing. Under the default errMode that is an alert the user dismisses
 * before the page continues, so a field added to $databaseFields without a
 * matching entry here shows up as a popup on the export page, not a silent
 * omission. Add the column (visible: false is fine) whenever a field is added.
 */
$.fn.registerExportTable = function(columns, opts) {
  opts = opts || {};
  // Aisle 029: export tables render raw DB columns, several of which are
  // attacker-writable through unauthenticated surfaces (productKey via the iPXE
  // keyset path, the inventory fields, etc), and DataTables writes cell data as
  // HTML by default. Escaping here covers productKey plus the ~30 other raw
  // columns and every *.export.js page at once, instead of hand-patching one.
  // The t === 'display' guard is load-bearing: the Buttons copy export asks
  // for other types, and escaping those would put &amp;/&lt; into the copied
  // text. A column that intentionally emits markup opts out simply by
  // supplying its own render.
  columns = (columns || []).map(function(col) {
    if (!col || col.render !== undefined) {
      return col;
    }
    return $.extend({}, col, {
      render: function(d, t) {
        return t === 'display' ? $.escapeHtml(d) : d;
      }
    });
  });
  var table = this.registerTable(null, {
    buttons: exportButtons,
    order: opts.order || [[0, 'asc']],
    columns: columns,
    rowId: 'id',
    processing: true,
    serverSide: true,
    select: false,
    ajax: {
      url: '../management/index.php?node=' + Common.node + '&sub=getExportList',
      type: 'post'
    }
  });
  if (Common.search && Common.search.length > 0) {
    table.search(Common.search).draw();
  }
  return table;
};
/**
 * Register a plugin report table.
 *
 * Mirror of registerExportTable for the Reports node: same serverSide plumbing
 * and column contract, and the data comes from the report's own getList() via
 * node=report&sub=getList&f=<report>, keyed off Common.f. Every plugin report
 * JS calls this so the tables stay identical across plugins.
 *
 * THE FULL EXPORT IS OPT-IN, via opts.fullExport. "CSV (All)" posts to
 * sub=exportAll, which serves ReportManagement::reportRows() -- so a report
 * that still overrides getList() the old way would answer the button with an
 * empty file rather than an error. Defaulting it on would hand that to every
 * third-party plugin report at once; a report that has been converted asks
 * for it, and gets a CSV of the whole table instead of the page the browser
 * happens to be holding.
 *
 * @param {Array}  columns DataTables column defs ({data:'name'}, ...).
 * @param {Object} opts    Optional overrides (order, fullExport).
 * @return {Object} the DataTables API for the registered table.
 */
$.fn.registerReportTable = function(columns, opts) {
  opts = opts || {};
  var table = this.registerTable(null, {
    buttons: opts.fullExport ? reportFileButtons : reportButtons,
    order: opts.order || [[0, 'asc']],
    columns: columns,
    rowId: 'id',
    processing: true,
    serverSide: true,
    select: false,
    ajax: {
      url: '../management/index.php?node=report&sub=getList&f=' + Common.f,
      type: 'post'
    }
  });
  if (Common.search && Common.search.length > 0) {
    table.search(Common.search).draw();
  }
  return table;
};
/**
 * Build the compact hardware-vendor (OUI) icon shown next to a MAC address.
 *
 * Kept global so the per-table DataTables renders and the live input binder
 * all emit identical markup. Returns '' when the vendor is unknown, so
 * unresolved MACs stay uncluttered; the vendor name rides in the tooltip.
 *
 * @param {string} vendor resolved vendor name (server-side from the oui table)
 * @return {string} icon HTML, or '' when no vendor
 */
function macVendorIcon(vendor) {
  if (!vendor) {
    return '';
  }
  var esc = $('<div>').text(vendor).html().replace(/"/g, '&quot;');
  // fa-info-circle: a circular "info" glyph, chosen for visual consistency
  // with fog-node. It is a low-codepoint (FA 1.x) icon, so it renders from any
  // FontAwesome 4 webfont, including stale browser caches; newer glyphs like
  // fa-microchip (4.7-only) show as tofu when an older font is cached.
  // container=body keeps the tooltip from being clipped by the DataTables
  // scroll body (infinite-scroll) and from rendering under the sticky header;
  // placement=right clears the header above the first row.
  return ' <i class="fas fa-circle-info text-muted mac-vendor-icon" '
    + 'data-bs-toggle="tooltip" data-bs-placement="right" data-container="body" '
    + 'title="' + esc + '"></i>';
}
/**
 * Keeps Bootstrap's dropdown keyboard handler out of DataTables collections.
 *
 * Bootstrap 5.3 registers one keydown handler on `document`, delegated to any
 * `.dropdown-menu`. The DataTables Bootstrap 5 integration builds a button
 * collection -- Column Visibility, Export -- as `<ul class="dropdown-menu">`
 * inside `div.dt-button-collection`, with no `[data-bs-toggle="dropdown"]`
 * anywhere near it, because DataTables opens and closes the collection itself.
 *
 * On Escape, ArrowUp or ArrowDown that handler calls preventDefault() and then
 * goes looking for the toggle it assumes exists: the menu itself, a previous
 * sibling, a next sibling, and finally
 * findOne(toggle, event.delegateTarget.parentNode). The delegate target is
 * `document`, whose parentNode is null, so that last lookup calls querySelector
 * on null and throws "Illegal invocation" -- after the preventDefault has
 * already landed. Inside an open collection that is a console error on each of
 * those three keys, plus arrow keys that no longer scroll the list.
 *
 * On `window`, in the capture phase, and both halves matter. Bootstrap's
 * EventHandler passes its `isDelegated` flag straight through as
 * addEventListener's capture argument, so every delegated Bootstrap handler is
 * a CAPTURE listener on `document` -- registered when the bundle loaded, which
 * is before this file. Same node, same phase, so registration order wins and
 * `document` capture is already too late: it runs second, stops the event, and
 * Bootstrap has thrown regardless. `window` is the one position ahead of it,
 * because the propagation path starts there.
 *
 * stopPropagation() at the top of the path halts the event outright, including
 * at `body`, which is where DataTables binds the collection's own handlers.
 * That is why the key list is exactly these three: DataTables traps Tab on
 * keydown and dismisses on Escape KEYUP, so both still reach it untouched, and
 * nothing else listens for arrows in here. The default action is untouched, so
 * the arrows go back to scrolling the panel.
 *
 * A collection open inside a modal therefore takes Escape for itself: the
 * collection closes on the keyup and the modal stays, which is what you want
 * from one dismissable nested in another.
 *
 * Scoped to .dt-button-collection so a real Bootstrap dropdown -- which has a
 * toggle and works correctly -- keeps its keyboard navigation.
 */
(function () {
  var SUPPRESSED = ['Escape', 'ArrowUp', 'ArrowDown'];

  window.addEventListener('keydown', function (e) {
    if (SUPPRESSED.indexOf(e.key) === -1) {
      return;
    }
    var target = e.target;
    if (!target || !target.closest) {
      return;
    }
    var menu = target.closest('.dropdown-menu');
    if (!menu || !menu.closest('div.dt-button-collection')) {
      return;
    }
    e.stopPropagation();
  }, true);
})();

/**
 * AdminLTE's card tools, re-armed for FOG's AJAX navigation.
 *
 * adminlte4 binds them exactly once, inside its own DOMContentLoaded:
 *
 *   document.querySelectorAll('[data-lte-toggle="card-collapse"]')
 *           .forEach(el => el.addEventListener('click', ...))
 *
 * That is not delegated, and doPageLoad() replaces #ajaxPageWrapper wholesale
 * on every sidebar click -- so every card that arrives by navigation, which is
 * almost every card anyone ever sees, has a dead toggle. The three tools are
 * all bound that way: collapse, remove and maximize.
 *
 * It went unreported for as long as it did because a card that starts OPEN
 * only degrades to "cannot be collapsed", which reads as a UI nobody uses. A
 * card rendered `collapsed-card` is the loud version: its body is
 * display:none from AdminLTE's own CSS and the only thing that removes the
 * class is the listener that was never attached, so the content is
 * unreachable. That is how it was found (GH-1600).
 *
 * CAPTURE phase, deliberately. The handler has to run before the element's own
 * listener whether or not AdminLTE managed to attach one, because a card that
 * WAS present at DOMContentLoaded still carries it -- and two handlers both
 * calling toggle() would collapse and expand in the same click, leaving the
 * button looking just as dead. stopPropagation() during capture keeps the
 * event from reaching the target at all, so exactly one of the two runs and it
 * is this one. That also means the fix does not depend on script order, on
 * which cards were present when, or on AdminLTE keeping its current binding.
 *
 * Not re-running AdminLTE's own initializer after each page load: it is not
 * exported, and re-running it would re-bind the persistent chrome outside
 * #ajaxPageWrapper once per navigation.
 */
(function () {
  var METHODS = {
    'card-collapse': 'toggle',
    'card-remove': 'remove',
    'card-maximize': 'toggleMaximize'
  };
  var TOOLS = '[data-lte-toggle="card-collapse"],'
    + '[data-lte-toggle="card-remove"],'
    + '[data-lte-toggle="card-maximize"]';

  document.addEventListener('click', function (e) {
    var target = e.target;
    if (!target || !target.closest) {
      return;
    }
    var tool = target.closest(TOOLS);
    if (!tool) {
      return;
    }
    // If AdminLTE is not loaded there is nothing to take over, and swallowing
    // the click would be worse than leaving it alone -- the login page loads a
    // different, smaller asset list and has no cards at all.
    if (!window.adminlte || typeof window.adminlte.CardWidget !== 'function') {
      return;
    }
    e.preventDefault();
    e.stopPropagation();
    // The button, not e.target, which is the <i> whenever the tool carries an
    // icon. CardWidget resolves .closest('.card') either way, so this is the
    // same answer by a route that does not depend on where the click landed.
    new window.adminlte.CardWidget(tool, {})[METHODS[tool.dataset.lteToggle]]();
  }, true);
})();

/**
 * Live vendor lookup for MAC inputs on the host create/edit forms.
 *
 * Delegated on document so it covers the create modal (rendered after page
 * load) as well as the edit form. Debounced; only fires once at least a full
 * OUI prefix (6 hex chars) has been typed. The icon is dropped into a sibling
 * span so it never interferes with the input's own value.
 */
(function () {
  var macVendorTimer;
  $(document).on('input change', '.hostmac-input', function () {
    var input = $(this);
    var holder = input.nextAll('.mac-vendor-live').first();
    if (!holder.length) {
      holder = $('<span class="mac-vendor-live"></span>');
      input.after(holder);
    }
    clearTimeout(macVendorTimer);
    if ((input.val() || '').replace(/[^0-9a-fA-F]/g, '').length < 6) {
      holder.empty();
      return;
    }
    macVendorTimer = setTimeout(function () {
      $.get(
        '../management/index.php?node=host&sub=getmacman',
        {prefix: input.val()},
        function (res) {
          holder.html(macVendorIcon(res && res.vendor ? res.vendor : ''));
          holder.find('[data-bs-toggle="tooltip"]').tooltip();
        },
        'json'
      );
    }, 400);
  });
})();
$.fn.setContainerDisable = function(disabled) {
  if(disabled !== false) {
    disabled = true;
  }
  var inputs = $(this).find('input, select, button, .btn, textarea').toArray();
  // Lock records each element's own disabled state, and unlock puts it back.
  // A page disables some inputs on purpose (the Printer edit form disables
  // its hidden type sections). Unlocking everything to false after a save
  // re-enabled them, and the next save posted their stale values (#2769).
  // The record also lets a caller ask what the state was before the lock
  // (fogEditConflictSettable, #2770). Locks may overlap, so fogLockDepth
  // counts them: only the first records, only the last restores. An unlock
  // with no depth (the modal show-time unlocks) enables, as it always did.
  $.each(inputs, function(index, value) {
    var el = $(value),
      depth = el.data('fogLockDepth') || 0;
    if (disabled) {
      if (depth === 0) {
        el.data('fogPriorDisabled', !!el.prop('disabled'));
      }
      el.data('fogLockDepth', depth + 1);
      el.prop('disabled', true);
      return;
    }
    if (depth === 0) {
      el.prop('disabled', false);
      return;
    }
    if (depth > 1) {
      el.data('fogLockDepth', depth - 1);
      return;
    }
    el.prop('disabled', el.data('fogPriorDisabled'));
    el.removeData('fogPriorDisabled').removeData('fogLockDepth');
  });
  // An unlock with no record enables everything, so the conditional fields'
  // rules take their controls back.
  if (!disabled && window.FogConditionalFields) {
    window.FogConditionalFields.apply();
  }
};
$.fn.setLoading = function(loading) {
  if(loading !== false) {
    loading = true;
  }

  var loadingId = 'loadingOverlay';

  if (loading) {
    $(this).append(
      '<div class="overlay" id="' + loadingId  + '"><i class="fas fa-arrows-rotate fa-spin"></i></div>'
    );
  } else {
    $(this).children('#'+loadingId).remove();;
  }
}
$.fn.validateForm = function(input) {
  if (undefined === input) {
    input = ':input';
  }
  var scrolling = false,
    isError = false,
    form = $(this);
  form.find(input).each(function(i, e) {
    // A disabled field does not post, so it cannot be invalid. processForm()
    // locks the form first: then the state before the lock counts.
    var prior = $(e).data('fogPriorDisabled');
    if (prior === undefined ? $(e).prop('disabled') : prior) {
      $(e).removeClass('is-invalid').next('span.invalid-feedback').remove();
      return;
    }
    var isValid = true,
      invalidReason = undefined,
      // Grab the parent form-group, as we will need it to visually mark
      //   invalid fields
      parent = $(e).closest('div[class^="form-group"]'),
      required = $(e).prop('required'),
      // inputmask is not part of the slim (unauthenticated) asset set.
      // For a field with no mask, inputmask answers $(e).val(), which is
      // null for a <select> with no options. Default it to '' as the other
      // branch does, or val.length throws and the form stays locked (#2973).
      val = $.fn.inputmask
        ? ($(e).inputmask('unmaskedvalue') || '')
        : String($(e).val() || '');
    if(required) {
      if (val.length == 0) {
        isValid = false;
        invalidReason = 'Field is required';
      }
    }

    if (required || val.length > 0) {
      var minLength = $(e).attr("minlength") || "-1",
        maxLength = $(e).attr("maxlength") || "-1",
        exactLength = $(e).attr("exactlength") || "-1";

      minLength = parseInt(minLength);
      // NOT halved. This used to read `parseInt(maxLength) / 2`, which was
      // wrong in both directions and only ever reached the user as a
      // message, because no maximum is actually enforced here:
      //
      //   no maxlength at all -> makeInput() omits the attribute, the
      //     default "-1" halves to -0.5, and the password field on Create
      //     New User told you it "must be between 4 and -0.5 characters"
      //   a real maxlength    -> it was halved, so the username field
      //     claimed a limit of 25 when makeInput() had been given 50
      maxLength = parseInt(maxLength);
      exactLength = parseInt(exactLength);

      if (beEqualTo) beEqualTo = "#" + beEqualTo;

      if (beRegexTo) beRegexTo = '#' + beRegexTo;

      if (val.length < minLength) {
        isValid = false;
        if (maxLength < 0) {
          // No upper bound was declared, so do not invent one. The old
          // message named a range whose top half was meaningless.
          invalidReason = 'Field must be at least ' + minLength + ' characters';
        } else if (maxLength == minLength) {
          invalidReason = 'Field must be ' + minLength + ' characters';
        } else {
          invalidReason = 'Field must be between ' + minLength + ' and ' + maxLength +' characters';
        }
      } else if (exactLength > 0) {
        if (val.length !== exactLength) {
          isValid = false;
          invalidReason = 'Field is incomplete';
        }
      }
    }

    equalCheck: if (isValid) {
      var beEqualTo = $(e).attr("beEqualTo");
      if (!beEqualTo) break equalCheck;

      if (! $("#" + beEqualTo).length) {
        $.debugLog("Missing target " + beEqualTo + " for " + e);
        break equalCheck;
      }
      var target = $("#" + beEqualTo);
      if ($(e).val() !== target.val()) {
        isValid = false;
        invalidReason = 'Field does not match';
      }
    }

    regexCheck: if (isValid) {
      var beRegexTo = $(e).attr('beRegexTo'),
        regexID = $(e).attr('id'),
        helpMsg = $(e).attr('requirements'),
        localstr = $(e).val(),
        regex;
      if (!regexID) break regexCheck;
      if (!$('#'+regexID).length) {
        $.debugLog('Missing target ' + regexID + ' for ' + e);
        break regexCheck;
      }
      // The pattern can come from a setting (FOG_USER_VALIDPASSCHARS). One
      // that PHP accepts can still be invalid here (a++ is possessive in
      // PCRE). A throw would abort the whole validator with no message, so
      // name the cause on the field instead (#2513).
      try {
        regex = new RegExp(beRegexTo);
      } catch (err) {
        isValid = false;
        invalidReason = 'The pattern for this field is not valid. Check the setting in FOG Settings.';
        break regexCheck;
      }
      if (!regex.test(localstr)) {
        isValid = false;
        invalidReason = 'Does not meet the requirements.';
        if (helpMsg) {
          invalidReason += ' ' + helpMsg;
        }
      }
    }

    if ($(e).hasClass('is-invalid')) {
      var possibleHelpblock = $(e).next('span');
      if (possibleHelpblock.hasClass('invalid-feedback')) {
        possibleHelpblock.remove();
      }
      if (isValid) {
        $(e).removeClass('is-invalid');
      }
    } else if (!isValid) {
      $(e).addClass('is-invalid');
    }

    if (isValid) {
      return;
    }

    if (!scrolling) {
      // formFields() wraps rows in ".row mb-3", not a "form-group" div, so
      // parent can be empty. Fall back to the field itself, and skip the
      // scroll entirely if neither has an offset (e.g. inside a modal) so a
      // missing offset can't crash validation and wedge the form.
      var scrollTarget = parent.length ? parent : $(e),
        scrollOffset = scrollTarget.offset();
      if (scrollOffset) {
        scrolling = true;
        $('html, body').animate({
          scrollTop: scrollOffset.top
        }, 200);
      }
    }

    var msgBlock = '<span class="invalid-feedback">' + invalidReason + '</span>'
    $(msgBlock).insertAfter(e)
    isError = true;
  });

  return !isError;
};
// URL Variables. AKA GET variables.

function reinitialize() {
  if (typeof NodeList.prototype.forEach !== 'function') {
    NodeList.prototype.forEach = Array.prototype.forEach;
  }
  $_GET = getQueryParams();
  deleteConfirmModal = $('#deleteModal');
  deleteConfirmButton = $('#confirmDeleteModal');
  deleteLang = deleteConfirmButton.text();
  Common = {
    node: $_GET['node'],
    sub: $_GET['sub'],
    id: $_GET['id'],
    tab: $_GET['tab'],
    type: $_GET['type'],
    f: $_GET['f'],
    debug: $_GET['debug'],
    search: $_GET['search'],
    masks: {
      mac: "##:##:##:##:##:##",
      productKey: "*****-*****-*****-*****-*****",
      hostname: ""
    }
  };
  Common.iCheck = function(match) {
    match = match || 'input';
    // iCheck retired: apply native Bootstrap 5 form-check styling to
    // checkboxes/radios. Re-run after table redraws to re-style new rows.
    $(match).filter(':checkbox, :radio').addClass('form-check-input');
  };

  Common.createModalShow = function() {
    var form = $(this).find('#create-form'),
      btn = $('#send');
    form[0].reset();
    $(':input:first', this).trigger('focus');
    $(':input:not(textarea)', this).on('keypress', function(e) {
      if (e.which == 13) {
        btn.trigger('click');
      }
    });
  };

  Common.createModalHide = function() {
    // Find the form
    var form = $(this).find('#create-form');
    // Remove the errors if any.
    form.find('.is-invalid').removeClass('is-invalid');
    form.find('span.invalid-feedback').remove();
    // Unbind the keypress event.
    $(':input:not(textarea)', this).off('keypress');
  };

  /**
   * The boot-file pickers on the host, group, mass edit and settings forms.
   *
   * The text input carries the field name and is the thing that posts; the
   * select has no name at all and only writes into it. That is what makes
   * these fields degrade to a plain text box if this never runs, rather than
   * posting nothing -- and it is why the picker can offer "type it myself"
   * without the server needing a second field to read.
   *
   * Delegated and namespaced, because pages arrive by AJAX and doPageLoad()
   * runs this again on every one of them.
   */
  var setupBootFilePickers = function() {
    var MANUAL = FOG_BOOT_MANUAL;
    $(document)
      .off('change.fogBootFile')
      .on('change.fogBootFile', '.fog-bootfile-picker', function() {
        var $picker = $(this),
          $value = $('#' + $picker.data('target')),
          picked = $picker.val();
        if (!$value.length) {
          return;
        }
        if (picked === MANUAL) {
          $value.removeClass('d-none').val('').trigger('focus');
        } else {
          $value.addClass('d-none').val(picked);
        }
        // The server's "not a recognized file" note described the value the
        // form loaded with. Once you change the control it is stale.
        $picker.closest('.fog-bootfile').find('.fog-bootfile-note').remove();
      });
  };

  $.debugLog("=== DEBUG LOGGING ENABLED ===");
  setupIntegrations();
  if ($.fn.inputmask) {
    $(":input").inputmask(); // Setup all input masks
  }
  Common.iCheck(); // Setup all checkboxes
  patchSelect2SearchId(); // Must run before any .select2() init below.
  // Setup all select elements. Anchor the dropdown to its closest modal when
  // inside one: Bootstrap 5 modals add a focus-trap and their own stacking
  // context, so a Select2 dropdown appended to <body> (the default) renders
  // detached behind/below the modal and its options can't be clicked. Pinning
  // dropdownParent to the .modal keeps the dropdown inside that context.
  $('.fog-select2').each(function() {
    var $sel = $(this),
      $modal = $sel.closest('.modal');
    $sel.select2({
      width: '100%',
      dropdownParent: $modal.length ? $modal : $(document.body)
    });
  });
  setupBootFilePickers();
  setupBootFiles();
  disableFormDefaults();
  wireImportForm();
  setupPasswordReveal();
  setupUniversalSearch();
  setupInfoCard();
  setupInfoCardActions();
  setupWimReadiness();
  fogStartLists();
};

/**
 * The box "WIM imaging readiness" and its button (#3670), on the WinPE Boot
 * Media and Image edit pages and the WinPE Boot Media Overview.
 * FOG\Base\WimReadinessPage draws the empty box and answers it.
 *
 * The box loads when its tab is shown, at once when it is in no tab (the
 * Overview, #3842), and again on the event
 * fogWimReadinessLoad and after the button's post. The dialog and the plan
 * come from the same answer, so the post holds what the dialog shows. The
 * server refuses a plan that is no longer the same.
 */
function setupWimReadiness() {
  var box = $('#wim-readiness');
  if (!box.length) {
    return;
  }
  var pane = box.closest('.tab-pane'),
    tab = $('a[data-bs-toggle="tab"][href="#' + pane.attr('id') + '"]'),
    body = box.find('.card-body'),
    open = $('#wim-readiness-open'),
    modal = $('#wim-readiness-modal'),
    send = $('#wim-readiness-send'),
    plan = '',
    seq = 0;

  function show(content, data) {
    plan = data.plan || '';
    body.html(content);
    // Both strings are HTML that the server escaped.
    modal.find('.modal-body').html(data.dialog || '');
    open.toggleClass('d-none', plan === '');
  }
  function load() {
    // Only the last answer counts: an older one can arrive after it.
    var mine = ++seq;
    $.ajax({
      url: box.data('url'),
      dataType: 'json',
      cache: false,
      success: function(data) {
        if (mine === seq) {
          show(data.content, data);
        }
      },
      error: function() {
        if (mine === seq) {
          show($.escapeHtml(box.data('error')), {});
        }
      }
    });
  }

  box.on('fogWimReadinessLoad', load);
  open.on('click', function() {
    modal.modal('show');
  });
  send.on('click', function() {
    if (plan === '') {
      return;
    }
    send.prop('disabled', true);
    $.apiCall('post', box.data('send'), {plan: plan}, function() {
      // Also after a refusal: the box then shows what is true now.
      send.prop('disabled', false);
      $.hideModal(modal);
      load();
    });
  });
  if (!pane.length || pane.hasClass('active')) {
    load();
    return;
  }
  tab.one('shown.bs.tab', load);
}

/**
 * Keep the edit page's info card in step with the form under it.
 *
 * The card summarizes the record you are editing, and it used to be rendered
 * once and left alone -- so changing Max Clients on the General tab left the
 * card still showing the old number until a full page reload. It is sticky, so
 * that stale number follows you down the page.
 *
 * The mapping is declared server side (FOGPage::$noteSources) and arrives as
 * data-note-src on the note's value div, so nothing here is page-specific and
 * any edit page gets this by declaring the mapping. A note with no data-note-src
 * is left exactly as the server drew it, which is what pages want for values no
 * control on the page can change.
 *
 * Deliberately no initial repaint: until you touch a control, the server's
 * value is the truthful one. Painting on load would let a client-side reading
 * of the control quietly replace a value the server had normalized (the image
 * path, for one, comes back with its trailing slash trimmed).
 */
function setupInfoCard() {
  var card = $('#edit-info-card');
  if (!card.length) {
    return;
  }
  card.find('[data-note-src]').each(function() {
    var note = $(this),
      src = $(note.data('note-src'));
    if (!src.length) {
      return;
    }
    function read() {
      if (src.is(':checkbox')) {
        return src.prop('checked') ?
          note.data('note-on') :
          note.data('note-off');
      }
      if (src.is('select')) {
        // The pickers append " - (id)" to an option's visible text so two
        // same-named items can be told apart; data-label is the bare name,
        // which is what the server rendered into the card. Fall back to the
        // text for a hand-built select that carries no data-label.
        var opt = src.find('option:selected');
        return opt.data('label') !== undefined ? opt.data('label') : opt.text();
      }
      return src.val();
    }
    // The card is torn down and rebuilt with the page on every AJAX nav, but
    // the CONTROL may not be (a modal-injected form reuses ids), so namespace
    // the binding and clear it first rather than stacking one per visit.
    src.off('.fogInfoCard').on('input.fogInfoCard change.fogInfoCard',
      function() {
        var value = read();
        value = (value === undefined || value === null) ? '' : String(value);
        value = value.trim();
        if (value === '') {
          // Same em dash the server draws for an empty note, so clearing a
          // field looks like an empty value rather than a broken card.
          note.html('<span class="text-muted">&mdash;</span>');
          return;
        }
        note.text(value);
      });
  });
}


/**
 * The Local files tab of Kernel Update and of Initrd Update (#4206).
 *
 * KernelManagement::_bootFileTable() draws the table, the buttons and the
 * dialogs, with every text in data-i18n. getBootFileList answers the rows, not
 * escaped. The buttons act on the ticked rows, and post one file at a time.
 *
 * It lives here because the two pages have a script each and this tab is the
 * same on both. Every element is new with the page, so a page that opens by
 * AJAX binds each handler once.
 */
function setupBootFiles() {
  var wrap = $('#bootfiles'),
    node = $('#bootfile-table'),
    i18n = wrap.data('i18n') || {},
    deleteBtn = $('#bootfile-delete'),
    keepBtn = $('#bootfile-keep'),
    unkeepBtn = $('#bootfile-unkeep'),
    defaultBtn = $('#bootfile-default'),
    defaultHint = defaultBtn.attr('data-hint'),
    deleteModal = '#bootfile-delete-modal',
    defaultModal = $('#bootfile-default-modal'),
    defaultKey = $('#bootfile-default-key'),
    defaultConfirm = $('#bootfile-default-confirm'),
    // The buttons that post from the two dialogs. A run turns them off, and
    // the next opening of a dialog turns them on: a dialog that fades out can
    // still get a click.
    commits = defaultConfirm.add('#bootfile-delete-confirm'),
    // The file of the open Set as default dialog.
    asked = '',
    // The last run of posts, and whether it still runs.
    run = null,
    busy = false,
    // Where the mouse went down in the Delete dialog.
    pressed = null,
    table;

  if (!node.length) {
    return;
  }

  // Puts a name in a text. A function: a "$&" in a name is no pattern then.
  function fill(text, name) {
    return String(text).replace(/\{names?\}/, function() {
      return name;
    });
  }
  function muted(text) {
    return '<span class="text-muted">' + $.escapeHtml(text) + '</span>';
  }
  function badge(color, text) {
    return '<span class="badge text-bg-' + color + '">' + $.escapeHtml(text) + '</span>';
  }
  function sameText(row) {
    return row.same.length ? fill(i18n.same, row.same.join(', ')) : '';
  }

  // A column. text(row) is what the cell says, show(row) its markup, and sort
  // the key of the row that holds the sort value. The filter value is escaped
  // too: DataTables decodes a value with a "&" as HTML before it searches.
  function column(field, opts) {
    var text = opts.text || function(row) { return row[field]; };
    return {
      data: field,
      type: opts.type || 'string',
      // The filter value is text, also where the cell sorts by a number.
      searchBuilderType: 'string',
      render: function(value, type, row) {
        if (type === 'sort' || type === 'type') {
          return opts.sort ? row[opts.sort] : text(row);
        }
        return type === 'display' && opts.show ? opts.show(row) : $.escapeHtml(text(row));
      }
    };
  }

  // The ticked rows. With a test, only the ones that pass it.
  function ticked(test) {
    return table.rows(function(i, row) {
      return !test || test(row);
    }, {selected: true}).data().toArray();
  }
  function isKept(row) {
    return row.pinned;
  }
  function isNotKept(row) {
    return !row.pinned;
  }
  function namesOf(rows) {
    return rows.map(function(row) {
      return row.name;
    });
  }
  // Why a file cannot be deleted. bootfiledeletePost() refuses the same ones.
  function deleteHint(row) {
    var text = i18n.deleteFog;
    if (row.pinned) {
      text = i18n.deleteKept;
    } else if (row.inUse.length) {
      text = i18n.deleteUsed;
    }
    return fill(text, row.name);
  }

  function syncButtons() {
    var rows = ticked(),
      one = rows.length === 1 ? rows[0] : null,
      kept = rows.filter(isKept).length,
      locked = rows.filter(function(row) { return !row.canDelete; })[0];
    deleteBtn.prop('disabled', busy || !rows.length || !!locked)
      .attr('data-hint', locked ? deleteHint(locked) : null);
    keepBtn.prop('disabled', busy || kept === rows.length);
    unkeepBtn.prop('disabled', busy || !kept);
    defaultBtn.prop('disabled', busy || !one || !one.settings.length)
      .attr('data-hint', one && !one.settings.length ? i18n.unclassified : defaultHint);
    if (busy) {
      commits.prop('disabled', true);
    }
    fogSyncActionBox(table);
  }

  // Bound first: an answer can come while DataTables starts. A list that did
  // not load is not an empty directory. DataTables shows the reason.
  node.on('xhr.dt', function(e, settings, answer, jqXHR) {
    var api = new $.fn.dataTable.Api(settings),
      names;
    // A newer load stopped this one.
    if (jqXHR.statusText === 'abort') {
      return;
    }
    // The ticks stay. Select does that by '#' + ID, and a file name can be no
    // selector. It also ticks what was ticked when the load started, at the
    // next draw. So it must not do that for this table.
    names = namesOf(api.rows({selected: true}).data().toArray());
    api.off('preXhr.dt.dtSelect').one('draw.dt', function() {
      api.rows(function(i, row) {
        return names.indexOf(row.name) !== -1;
      }).select();
    });
    settings.oLanguage.sEmptyTable = $.escapeHtml(answer ? i18n.empty : i18n.loadFail);
    if (!answer) {
      api.clear().draw();
    }
  });
  table = node.registerTable(syncButtons, {
    columns: [
      column('name', {
        text: function(row) {
          return $.trim(row.name + ' ' + sameText(row));
        },
        show: function(row) {
          return '<code>' + $.escapeHtml(row.name) + '</code>' + (row.same.length
            ? '<br><small class="text-muted">' + $.escapeHtml(sameText(row)) + '</small>'
            : '');
        }
      }),
      column('roleLabel', {sort: 'roleOrder'}),
      column('version', {
        text: function(row) { return row.version || i18n.notReadable; },
        show: function(row) {
          return row.version ? $.escapeHtml(row.version) : muted(i18n.notReadable);
        }
      }),
      column('release', {
        text: function(row) { return row.release || row.releaseReason; },
        show: function(row) {
          return row.release ? $.escapeHtml(row.release) : muted(row.releaseReason);
        }
      }),
      column('sizeText', {type: 'num', sort: 'size'}),
      column('modified', {type: 'num', sort: 'mtime'}),
      column('inUse', {
        text: function(row) { return row.inUse.join(' '); },
        show: function(row) {
          return row.inUse.map(function(key) {
            return badge('primary', key);
          }).join(' ') || muted('—');
        }
      }),
      column('pinned', {
        text: function(row) { return row.pinned ? i18n.kept : ''; },
        show: function(row) { return row.pinned ? badge('success', i18n.kept) : muted('—'); }
      })
    ],
    order: [],
    rowId: 'name',
    // Without the buttons there is nothing to tick a row for.
    select: deleteBtn.length ? undefined : false,
    // File and In use as can have more than one line, and infinite scroll
    // cuts each cell to one.
    responsive: false,
    scroller: false,
    language: {emptyTable: $.escapeHtml(i18n.empty)},
    processing: true,
    serverSide: false,
    ajax: {
      url: '?node=kernels&sub=getBootFileList',
      type: 'get'
    }
  });

  // Posts the files to a sub, one after the other. body(name) returns the
  // fields for one file. done(refused) runs at the end.
  function send(sub, names, body, done) {
    var changed = [],
      silent = false;
    busy = true;
    syncButtons();
    run = $.postInTurn('?node=kernels&sub=' + sub, names, body, function(name, reason, answer, status) {
      if (reason === '') {
        changed.push(name);
      }
      silent = silent || status === 0;
    }, function(refused) {
      busy = false;
      if (silent) {
        $.notify(i18n.failed, i18n.noAnswer, 'error');
      }
      // A file that did not change keeps its tick, for another try.
      table.rows(function(i, row) {
        return names.indexOf(row.name) === -1 || changed.indexOf(row.name) !== -1;
      }, {selected: true}).deselect();
      syncButtons();
      // The scroll position and the search text stay.
      table.ajax.reload(function() {
        // The widths are fixed after the first draw. Measure again, so that a
        // new value does not break inside a word.
        fogReleaseColWidths(table.table().node());
        table.columns.adjust();
      }, false);
      done(refused);
    });
  }

  keepBtn.on('click', function() {
    send('bootfilekeep', namesOf(ticked(isNotKept)), function(name) {
      return {name: name, keep: 1};
    }, $.noop);
  });
  unkeepBtn.on('click', function() {
    send('bootfilekeep', namesOf(ticked(isKept)), function(name) {
      return {name: name, keep: 0};
    }, $.noop);
  });

  deleteBtn.on('click', function() {
    var names = namesOf(ticked()),
      started = false;
    $('#bootfile-delete-list').empty().append(names.map(function(name) {
      return $('<li></li>').text(name);
    }));
    $.confirmDelete(names.length, function(closed) {
      // Null is the click on Delete. It also calls when the dialog closes.
      if (closed !== null) {
        return;
      }
      // $.confirmDelete() turned every button of the dialog off. Cancel stops
      // the run, and with the focus in the dialog Esc does too.
      $('#bootfile-delete-cancel').prop('disabled', false).trigger('focus');
      // One run for each opening: $.confirmDelete() turns Delete on again when
      // the dialog has faded in.
      if (started) {
        return;
      }
      started = true;
      send('bootfiledelete', names, function(name) {
        return {name: name};
      }, function() {
        $.finishConfirmDelete(deleteModal);
      });
    }, {
      modal: deleteModal,
      confirmSel: '#bootfile-delete-confirm'
    });
  });
  // On the wrapper, so that it runs after the handler of $.confirmDelete().
  wrap.on('shown.bs.modal', deleteModal, syncButtons);
  function stopRun() {
    if (run) {
      run.stop();
    }
  }
  // Bootstrap does not hide a dialog that still fades in. Cancel, Esc and a
  // click beside the dialog stop the run then too, and the dialog closes when
  // the open request has its answer.
  $('#bootfile-delete-cancel').on('click', stopRun);
  $(deleteModal).on('hide.bs.modal', stopRun).on('keydown', function(e) {
    if (e.key === 'Escape') {
      stopRun();
    }
  }).on('mousedown', function(e) {
    pressed = e.target;
  }).on('click', function(e) {
    // As in Bootstrap, the press counts too: a drag that selects a file name
    // and ends beside the dialog does not close it.
    if (e.target === this && pressed === this) {
      stopRun();
    }
  });

  function syncDefault() {
    defaultConfirm.prop('disabled', busy || !defaultKey.val());
  }
  defaultBtn.on('click', function() {
    var row = ticked()[0],
      settings = row.settings;
    asked = row.name;
    $('#bootfile-default-question').text(fill(i18n.choose, asked));
    // One setting is chosen. With more, the user chooses.
    if (settings.length > 1) {
      settings = [{key: '', label: i18n.select}].concat(settings);
    }
    defaultKey.empty().append(settings.map(function(setting) {
      return $('<option></option>').val(setting.key).text(setting.label);
    }));
    syncDefault();
    defaultModal.modal('show');
  });
  defaultKey.on('change', syncDefault);
  defaultConfirm.on('click', function() {
    var key = defaultKey.val();
    send('bootfiledefault', [asked], function(name) {
      return {name: name, key: key};
    }, function(refused) {
      // A refusal keeps the dialog and the choice.
      if (refused.length) {
        syncDefault();
        return;
      }
      $.hideModal(defaultModal);
    });
  });
}
/**
 * The info card's one-click task buttons.
 *
 * Straight to the create endpoint. The options form at
 * ?node={node}&sub=deploy is skipped deliberately for a host -- Deploy and
 * Capture need nothing off it, and fetching it only to post it back
 * unchanged is the click this exists to remove. A group's Deploy and
 * Multi-Cast are NOT skipped: the admin picks the image every member gets
 * (#2213), so those buttons carry data-open-form, this handler ignores
 * them, and fog.group.edit.js and fog.group.overview.js open the task form
 * ($.openGroupTaskForm) instead. Everything that form's POST
 * is checked for -- a pending host, an assigned and enabled image, a
 * protected image on a capture, one image across a multicast -- is checked
 * in deployPost(), not in the form, so nothing is skipped but the rendering.
 *
 * scheduleType is the one field that must be sent: validateScheduleType()
 * throws on an absent value rather than defaulting, so an empty body would
 * come back "Invalid scheduling type".
 *
 * Every button confirms first. The list grid's equivalents do not, but there
 * you have ticked a row to get them; here you arrive on this page just by
 * clicking a host name, and one stray click would deploy over a running
 * machine -- or, from a group, over all of them. The text is built server
 * side (FOGPageRender::renderQuickTaskActions) because it is translated.
 *
 * The confirmation is the page's own modal rather than window.confirm(): the
 * browser dialog cannot be styled, ignores the dark theme, and prefixes the
 * page URL, so it reads as something outside the application. Every button
 * shares the one modal, which carries the clicked button's data-confirm as
 * its body and remembers which button opened it.
 */
function setupInfoCardActions() {
  // Guards the window between the click and the server's answer. Per button
  // rather than one flag for the card: Deploy and Capture are different
  // taskings and there is no reason firing one should block the other. The
  // button stays enabled underneath so nothing has to re-enable it on a
  // refusal; this is only about the impatient double-click, which would
  // otherwise be two identical taskings.
  var running = {};

  // Which button opened the modal. Cleared on every open so a dismissed
  // confirmation cannot be committed by the next one.
  var pending = null;

  function fire(btn) {
    var node = btn.data('node'),
      id = btn.data('id'),
      type = btn.data('type'),
      key = node + ':' + id + ':' + type;
    if (running[key]) {
      return;
    }
    running[key] = true;
    var url = '../management/index.php?node=' + encodeURIComponent(node)
      + '&sub=deploy&id=' + encodeURIComponent(id)
      + '&type=' + encodeURIComponent(type);
    // `choice` is set on the post that follows a 409 from a group whose
    // members already hold tasks (#2213).
    function post(choice) {
      var body = {scheduleType: 'instant'};
      if (choice) {
        body.conflicts = choice;
      }
      $.apiCall('post', url, body, function(err) {
        // The conflict modal holds the lock until the admin answers: the
        // re-post releases it, and so does closing the modal with no choice.
        if (err && !choice && $.groupTaskConflicts(err, post, function() {
          running[key] = false;
        })) {
          return;
        }
        // Every other outcome only needs the lock released. apiCall has
        // already drawn the toast, and there is nothing on this page to
        // repaint: the card's Last Deployed is the date the last task
        // FINISHED, which a task just queued has not.
        running[key] = false;
      });
    }
    post();
  }

  // Delegated and namespaced: the card and its modal are torn down and
  // rebuilt with the page on every AJAX nav, so a direct binding would be
  // lost on the first one and doPageLoad() would stack a new one per visit.
  // Both handlers share the one namespace so the .off() clears the pair.
  $(document)
    .off('click.fogQuickTask')
    .on('click.fogQuickTask', '.fog-quicktask:not([data-open-form])', function(e) {
      e.preventDefault();
      pending = $(this);
      // .text(), never .html(): data-confirm carries a host or group name,
      // which is admin-supplied.
      var confirmText = String(pending.data('confirm')),
        countNote = pending.attr('data-count-note');
      // A group's text names a count. Rebuild the target part from the
      // translated format with the info card's live count (kept current by
      // the host tab), else the server's own number. Count FIRST, name
      // SECOND, so a name that holds a placeholder is never rewritten.
      if (countNote) {
        var live = parseInt($('#edit-info-card [data-note-assoc="'
            + countNote + '"]').text(), 10),
          target = String(pending.attr('data-count-target')),
          at = confirmText.lastIndexOf(target),
          rebuilt;
        if (isNaN(live)) {
          live = parseInt(pending.attr('data-count'), 10);
        }
        rebuilt = String(pending.attr('data-count-format'))
          .split('%1$d').join(String(live));
        rebuilt = rebuilt.split('%2$s').join(pending.attr('data-count-name'));
        if (at >= 0) {
          confirmText = confirmText.slice(0, at) + rebuilt
            + confirmText.slice(at + target.length);
        }
      }
      $('#quicktask-confirm-text').text(confirmText);
      $('#quicktask-confirm-modal').modal('show');
    })
    .on('click.fogQuickTask', '#quicktask-confirm-go', function(e) {
      e.preventDefault();
      var btn = pending;
      // Taken before the request so a second click during the hide
      // animation has nothing left to commit.
      pending = null;
      $.hideModal('#quicktask-confirm-modal');
      if (btn) {
        fire(btn);
      }
    });
}

// Select2 builds its search inputs with neither id/name nor a label, tripping
// the browser's "form field should have an id or name" autofill advisory and the
// "no label associated with a form field" accessibility advisory. There are two
// such inputs: the dropdown search box (single selects) and the always-present
// inline search box of `multiple` selects -- rendered by two different adapters
// (select2/dropdown/search and select2/selection/search). The audits fire when
// the element is inserted into the DOM (inside Select2's render routines), so
// stamping attributes afterward on select2:open is too late, and the inline
// field never fires open at all. Instead, decorate each adapter's render() so an
// id and aria-label are present at creation time. Deliberately an id, NOT a name
// -- the field sits inside FOG forms and a name would POST a stray value.
// Idempotent: patches the shared adapter prototypes once, so it must run before
// any .select2().
function patchSelect2SearchId() {
  if (!$.fn.select2 || !$.fn.select2.amd) {
    return;
  }
  var seq = 0;
  var decorate = function(Adapter, kind) {
    if (!Adapter || Adapter.__fogIdPatched) {
      return;
    }
    var origRender = Adapter.prototype.render;
    Adapter.prototype.render = function() {
      var $rendered = origRender.apply(this, arguments);
      if (this.$search) {
        if (!this.$search.attr('id')) {
          // data-select2-id is unique per instance; fall back to a counter.
          var base = (this.$element && this.$element.attr('data-select2-id')) || (++seq);
          this.$search.attr('id', 'select2-search--' + kind + '-' + base);
        }
        if (!this.$search.attr('aria-label')) {
          var label = (this.$element
              && (this.$element.attr('aria-label') || this.$element.attr('title')))
            || this.$search.attr('placeholder')
            || 'Search';
          this.$search.attr('aria-label', label);
        }
      }
      return $rendered;
    };
    Adapter.__fogIdPatched = true;
  };
  // Use the single-string require form, which resolves synchronously and returns
  // the module. The array+callback form defers via setTimeout, so the decoration
  // would land AFTER the .select2() calls below have already captured the
  // original render() -- making the patch a no-op.
  try {
    decorate($.fn.select2.amd.require('select2/dropdown/search'), 'dropdown');
    decorate($.fn.select2.amd.require('select2/selection/search'), 'inline');
  } catch (e) {}
}
function setupIntegrations() {
  Pace.options = {
    ajax: {
      trackMethods: ['GET', 'POST', 'DELETE', 'PUT', 'PATCH']
    },
    restartOnRequestAfter: false
  };
  // Extending input mask to add our types (absent on the slim asset set)
  if ($.inputmask) {
    $.extend($.inputmask.defaults.definitions, {
      '#': {
        validator: "[A-Fa-f0-9]",
        cardinality: 1
      }
    });
    // A click past the typed text moves the cursor back to its end, and to
    // the start of an empty field. inputmask does that in a timeout, and a
    // key that comes first lands in the middle of the mask: a typed MAC then
    // lost a part (#3901). So do it in the click itself. A numeric mask puts
    // the cursor at its decimal point, so it is left alone.
    $(document)
      .off('click.fogMask')
      .on('click.fogMask', 'input', function() {
        var mask = $(this).data('_inputmask');
        if (!mask || mask.opts.isNumeric) {
          return;
        }
        var end = mask.masksets[mask.activeMasksetIndex].lastValidPosition + 1;
        if (this.selectionStart === this.selectionEnd && this.selectionStart > end) {
          this.setSelectionRange(end, end);
        }
      });
  }
}

function setupUniversalSearch() {
  var uniSearchForm = $('#universal-search-form');
  if (!uniSearchForm.length)
    return;

  var resultLimit = 5;
  // Page matches are capped separately: a short term such as "a" matches
  // most of the menu, and the records must stay in reach below them.
  var pageLimit = 10;

  // Sidebar links whose label (parent titles included, so "host" finds
  // every entry under Hosts) contains the term. Read from the rendered
  // menu at query time: it is already filtered to what this user may
  // open, and an AJAX page load may have redrawn it since setup. The
  // external RESOURCES links (target=_blank) are left out: selecting a
  // result replaces this tab, and those belong in a new one. So is the name of
  // an area: it opens the same page as the first entry below it.
  function matchSidebarPages(term) {
    var needle = $.trim(term || '').toLowerCase();
    var pages = [];
    if (!needle.length)
      return pages;
    $('.sidebar-menu a.nav-link').not('[target="_blank"], .fog-menu-name').each(function() {
      var href = $(this).attr('href');
      if (!href || href == '#')
        return;
      var parts = [$.trim($(this).children('p').text())];
      $(this).parents('ul.nav-treeview').each(function() {
        parts.unshift($.trim($(this).parent('li').children('.nav-link').children('p').text()));
      });
      var label = parts.join(' › ');
      if (label.toLowerCase().indexOf(needle) === -1)
        return;
      pages.push({text: label, url: href});
      if (pages.length >= pageLimit)
        return false;
    });
    return pages;
  }

  var uniSearchField = $('#universal-search-select');
  var baseURL = uniSearchForm.attr('action');
  var method = uniSearchForm.attr('method');

  uniSearchField.on('select2:selecting', function(e) {
    e.preventDefault();
    var url = e.params.args.data.url;
    uniSearchField.prop('disabled', true);
    window.location.href = url;
  });

  uniSearchField.select2({
    width: '100%',
    dropdownAutoWidth: true,
    minimumInputLength: 1,
    multiple: true,
    maximumSelectionSize: 1,
    ajax: {
      delay: 250,
      url: baseURL,
      type: method,
      dataType: 'json',
      cache: false,
      // Body fields, not path segments: a term may contain / ? # or %,
      // none of which survives a trip through the URL path.
      data: function(params) {
        return {q: params.term, limit: resultLimit};
      },
      processResults: function (data, params) {
        var results = [];

        var lang = data._lang;
        var id = 0;

        // Pages first: navigating is the quicker answer when the term
        // names a place rather than a record.
        var pages = matchSidebarPages(params.term);
        if (pages.length) {
          results.push({
            text: lang.Pages,
            children: $.map(pages, function(page) {
              return {id: id, text: page.text, url: page.url};
            })
          });
        }
        for (var key in data) {
          if (!data.hasOwnProperty(key)) continue;
          if (key.startsWith("_")) continue;

          var obj = data[key];
          if (obj.length == 0) continue;
          var objData = [];

          for (var i = 0; i < obj.length; i++) {
            var item = obj[i];
            objData.push({
              id: id,
              text: item.name,
              url: '../management/index.php?node='
              + (
                key != 'setting' ?
                key + '&sub=edit&id=' + item.id :
                'about&sub=settings&search=' + item.name
              )
            });
          }
          objData.push({
            id: id,
            text: "--> " + lang.AllResults,
            url: '../management/index.php?node='
            + (
              key != 'setting' ?
              key + '&sub=list&search=' :
              'about&sub=settings&search='
            )
            + data._query
          });

          results.push({
            text: $.capitalizeFirstLetter(lang[key]),
            children: objData
          });
        }
        return {
          results: results
        };
      }
    }
  });
}

function setupPasswordReveal() {
  var $fields = $(':password').not('.fakes, [name="upass"]');
  // The eye sits beside the field, and the click handler finds the field
  // through .closest('.input-group'). A field rendered without that wrapper
  // (the iPXE menu password, the PKI leaf passphrase, the host mass-edit
  // password) put the eye on its own row above the field, and the click
  // found nothing to reveal. Wrap such a field here, so every password
  // field, core or plugin, gets the same working control.
  $fields
    .filter(function() { return !$(this).parent().hasClass('input-group'); })
    .wrap('<div class="input-group"></div>');
  $fields
    .before('<span class="input-group-text"><i class="far fa-eye-slash fogpasswordeye"></i></span>');
  // These are delegated on `document`, which survives AJAX page swaps, while
  // reinitialize() (and thus this function) runs again on every AJAX page
  // load. Namespace and remove them first so they don't accumulate -- two
  // stacked click handlers would toggle the field password->text->password and
  // appear to do nothing.
  $(document)
    .off('click.fogReveal change.fogReveal mouseover.fogReveal')
    .on('click.fogReveal', '.fogpasswordeye', function(e) {
    e.preventDefault();
    if (0 == $('.showpass').val()) {
      return;
    }
    if (!$(this).hasClass('clicked')) {
      $(this)
        .addClass('clicked')
        .removeClass('fa-eye-slash')
        .addClass('fa-eye')
        .closest('.input-group')
        .find('input[type="password"]')
        .prop('type', 'text');
    } else {
      $(this)
        .removeClass('clicked')
        .addClass('fa-eye-slash')
        .removeClass('fa-eye')
        .closest('.input-group')
        .find('input[type="text"]')
        .prop('type', 'password');
    }
  }).on('change.fogReveal', ':file', function() {
    var input = $(this),
      numFiles = input.get(0).files ? input.get(0).files.length : 1,
      label = input
      .val()
      .replace(/\\/g, '/')
      .replace(/.*\//, '');
    input.trigger('fileselect', [numFiles, label]);
    /**
     * If only one file display the value in the text field.
     * Otherwise show the number of files selected.
     */
    if (numFiles == 1) {
      $('.filedisp').val(label);
    } else {
      $('.filedisp').val(numFiles + ' files selected');
    }
  }).on('click.fogReveal', 'label [data-bs-trigger="click"]', function(e) {
    // The help icon sits inside the label of its field. Without this, opening
    // the help also clicks the field, which ticks or clears a checkbox.
    e.preventDefault();
  }).on('mouseover.fogReveal', function() {
    if ($.fn.tooltip) {
      $('[data-bs-toggle="tooltip"]').tooltip({
        container: 'body'
      });
    }
  });
}

function disableFormDefaults() {
  var forms = document.querySelectorAll('form');
  forms.forEach(function(form) {
    $(form).on('submit',function(e) {
      e.preventDefault();
    });
  });
}

/**
 * Wire the CSV import form.
 *
 * Every node's import page renders the same #import-form / #import-send pair and
 * nine byte-identical *.import.js files wired it the same way: disable the send
 * button, processForm(), re-enable on completion. That wiring lives here now and
 * self-activates whenever an import form is present. disableFormDefaults() (run
 * just above in reinitialize) already prevents the form's native submit, so the
 * per-file submit->preventDefault bind is dropped as redundant. Namespaced and
 * rebound each reinitialize() so it never stacks across AJAX navs.
 */
function wireImportForm() {
  var importForm = $('#import-form'),
    importFormBtn = $('#import-send');
  if (!importForm.length || !importFormBtn.length) {
    return;
  }
  importFormBtn.off('click.fogImport').on('click.fogImport', function() {
    importFormBtn.prop('disabled', true);
    importForm.processForm(function(err) {
      importFormBtn.prop('disabled', false);
    });
  });
}

/**
 * Gets the GET params from the URL.
 */
function getQueryParams(qs) {
  var a = document.createElement('a'),
    params = {},
    tokens,
    re = /[?&]?([^=]+)=([^&]*)/g;
  a.href = (qs || document.location.href);
  qs = a.search
  qs = qs.replace(/\+/g, ' ');
  while (tokens = re.exec(qs)) {
    params[decodeURIComponent(tokens[1])] = decodeURIComponent(tokens[2]);
  }
  return params;
}

/***** AJAX PAGE LOADING *****/
var AJAX_PAGE_LOADING_ENABLED = true;

/**
 * Override jQuery XHR to abort requests before page change.
 */
$.xhrPool = { pool: [] };

$.xhrPool.abortAll = function(readsOnly) {
  // The list is emptied first: an abort runs the handlers of that request,
  // and one that starts a new request must not lose it from the list.
  var pool = this.pool, kept = [];
  this.pool = kept;
  pool.forEach(function(jqXHR) {
    if (readsOnly && jqXHR.fogMethod !== 'GET') {
      kept.push(jqXHR);
      return;
    }
    jqXHR.abort();
  });
};

$.ajaxSetup({
  beforeSend: function(jqXHR, options) { //  add connection to list
    jqXHR.fogMethod = options.type;
    $.xhrPool.pool.push(jqXHR);
  },
  complete: function(jqXHR) {
    if($.xhrPool == null) return;
    var i = $.xhrPool.pool.indexOf(jqXHR);   //  get index for current connection completed
    if (i > -1) $.xhrPool.pool.splice(i, 1); //  removes from list by index
  }
});

/**
 * Resolvable edit conflicts.
 *
 * An edit save whose changed fields another writer also changed answers
 * 409 with `conflicts`: per field its label, both values (none for a
 * secret), and two hashes. The modal asks Keep mine or Take theirs per
 * field and posts the same request again with the baseline moved:
 *
 *   Keep mine    the field's baseline becomes theirsHash. The re-post
 *                reads as a change from what is stored, and overwrites it.
 *   Take theirs  the field's baseline becomes yoursHash. The re-post reads
 *                as untouched, so the server skips the column. Once it
 *                succeeds the baseline becomes theirsHash and the input
 *                shows their value.
 *
 * A list (a role's permissions) moves its baseline list the same way,
 * rebuilt from the page's own list and the added/removed sets.
 *
 * A third writer in between answers another 409 and the modal opens again.
 * A 409 without `conflicts` (an older server) is not this, and goes to the
 * caller as before.
 */
// Call a jQuery callback option, which is a function or an array of them.
function fogCallAll(fns, ctx, args) {
  [].concat(fns || []).forEach(function(fn) {
    if (typeof fn === 'function') {
      fn.apply(ctx, args);
    }
  });
}
// A list with a {added, removed} change applied.
function fogEditConflictList(start, delta) {
  var removed = (delta && delta.removed) || [],
    out = (start || []).filter(function(n) {
      return removed.indexOf(n) < 0;
    });
  ((delta && delta.added) || []).forEach(function(n) {
    if (out.indexOf(n) < 0) {
      out.push(n);
    }
  });
  return out;
}
// Move the baseline for the re-post, one choice ('mine' or 'theirs') per
// conflict. Returns what to do once the re-post succeeds.
function fogEditConflictApply(conflicts, choices, base) {
  var after = [];
  conflicts.forEach(function(c, i) {
    var mine = choices[i] === 'mine';
    if (c.list) {
      var theirs = fogEditConflictList(base.lists[c.field], c.theirs);
      base.lists[c.field] = mine
        ? theirs
        : fogEditConflictList(base.lists[c.field], c.yours);
      return;
    }
    base.fields[c.field] = mine ? c.theirsHash : c.yoursHash;
    if (!mine) {
      after.push({conflict: c});
    }
  });
  return after;
}
// The re-post succeeded: a Take theirs field now matches what is stored.
// A field the response says it wrote keeps that hash instead (a later
// round chose Keep mine for it).
function fogEditConflictAfter(after, base, res, tab) {
  var written = (res && res.base && res.base.fields) || {};
  after.forEach(function(a) {
    var c = a.conflict;
    // A list, a secret, or an input the server could not match keeps
    // showing the user's value. Its baseline stays at yoursHash (the
    // posted list for a list), so saving that stale value again is "no
    // change" and is skipped. Moving it to theirs would make the next
    // save write the value the user chose to discard. (A list never gets
    // here: fogEditConflictApply records no move for one.)
    if (Object.prototype.hasOwnProperty.call(written, c.field)) {
      return;
    }
    var input = fogEditConflictInput(c, tab);
    if (c.secret || !fogEditConflictSettable(input)) {
      return;
    }
    if (input.is(':checkbox')) {
      // Tick the box only for a boolean pair: theirs '1' and yours '0'. A
      // checkbox can be declared on a text column (User returnlocal is
      // declared authsource), where a stored '1' is a value and not a tick:
      // ticking would clear that column on the next Update. Any other pair
      // un-ticks. A boolean column binds '0' or '1' on every page.
      input.prop('checked', c.theirs === '1' && c.yours === '0').trigger('change');
      base.fields[c.field] = c.theirsHash;
      return;
    }
    // Only when the input can really hold their value: a select needs the
    // option (a deleted image has none), and a one-line or typed input
    // can drop or refuse what it is given. Read it back, trimmed the way
    // the server compares values. Otherwise put the user's value back and
    // keep the safe fallback: the next save would post what the input
    // shows, which matches nothing and would be written.
    var old = input.val(),
      want = String(c.theirs == null ? '' : c.theirs);
    input.val(want);
    if (String(input.val() == null ? '' : input.val()).trim() !== want.trim()) {
      input.val(old);
      return;
    }
    input.trigger('change');
    fogEditConflictBootFile(input);
    base.fields[c.field] = c.theirsHash;
  });
}
// A boot-file field (kernel, init) is a text input that posts plus an
// unnamed picker that only writes forward into it (setupBootFilePickers).
// Take theirs sets the text input, so point the picker at the same file,
// or at "Enter a name manually" when the picker does not offer it, and show
// the text input in that case. Without this the picker keeps showing the
// discarded file while the form posts theirs.
// The picker's "Enter a name manually" option: FOGPage::BOOT_MANUAL_VALUE.
var FOG_BOOT_MANUAL = '__fog_manual__';
function fogEditConflictBootFile(input) {
  if (!input.hasClass('fog-bootfile-value')) {
    return;
  }
  var picker = $('#' + input.attr('id') + '-picker'),
    value = String(input.val() == null ? '' : input.val());
  if (!picker.length) {
    return;
  }
  var offered = picker.find('option').filter(function() {
    return this.value === value;
  }).length > 0;
  // change.select2 redraws the select2 box only; it does not run the
  // picker's own change handler, which would write back into the input.
  picker.val(offered ? value : FOG_BOOT_MANUAL).trigger('change.select2');
  input.toggleClass('d-none', offered);
  // The server's "not a recognized file" note is stale once the value is a
  // file the picker offers. For a name it does not offer, it still holds.
  if (offered) {
    picker.closest('.fog-bootfile').find('.fog-bootfile-note').remove();
  }
}
// Has the user changed this input from what the page loaded?
function fogEditConflictChanged(el) {
  if (el.type === 'checkbox' || el.type === 'radio') {
    return el.checked !== el.defaultChecked;
  }
  if (el.tagName === 'SELECT') {
    var some = Array.prototype.some,
      hasDefault = some.call(el.options, function(o) {
        return o.defaultSelected;
      });
    // No option marked selected (FOG's select builder emits a bare
    // <option value=""> first): the browser shows the first option, so
    // only a move off it is a change.
    if (!hasDefault && !el.multiple) {
      return el.selectedIndex > 0;
    }
    return some.call(el.options, function(o) {
      return o.selected !== o.defaultSelected;
    });
  }
  return el.value !== el.defaultValue;
}
// The tab= value of a URL, decoded, or '' when it has none or is malformed.
function fogEditConflictTab(url) {
  var m = /[?&]tab=([^&#]*)/.exec(String(url || ''));
  if (!m) {
    return '';
  }
  try {
    return decodeURIComponent(m[1]);
  } catch (e) {
    return '';
  }
}
// The form input of a conflict, or an empty set. An input declares the
// model key it writes with data-fog-field (#2748), and that is the answer:
// exactly one declared input is used, changed or not. Several declare the
// same key: no input, and the safe fallback. An input with data-fog-no-field
// is never an answer.
// With none declared, the server's guess applies: it sends every posted name
// whose value hashes to the user's value. A conflict is on a field the user
// changed, so only changed inputs count, and only exactly one of them is an
// answer: an untouched input that holds the same value is never taken for
// it. Zero or several: no input, and the safe fallback. That guess stays for
// a page or plugin that has not declared its inputs.
// tab is the tab the failed request posted. The same key can be declared in
// two tabs, so a declared input in the form whose action carries that tab=
// is looked for first; then the whole page.
// Compared by attribute and by name, never built into a selector, so no
// key or name needs escaping.
function fogEditConflictInput(c, tab) {
  var all = $(document.getElementById('ajaxPageWrapper') || document)
    .find(':input')
    .filter(function() {
      return !this.hasAttribute('data-fog-no-field');
    });
  // An input inside a hidden section is not a candidate. Printer repeats a
  // name in every type section and hides (d-none) the ones the type does not
  // use. The test starts at the parent: a boot-file text input carries d-none
  // itself and must still count. Disabled is not tested: the save disables
  // every input while the 409 is handled.
  var declared = all.filter(function() {
    return c && this.getAttribute('data-fog-field') === c.field
      && $(this).parent().closest('.d-none').length === 0;
  });
  if (tab && declared.length > 1) {
    var inTab = declared.filter(function() {
      return !!this.form
        && fogEditConflictTab(this.form.getAttribute('action')) === tab;
    });
    if (inTab.length === 1) {
      return inTab;
    }
  }
  // A single declared input outside the posted tab is still used, on
  // purpose: the declaration is explicit, so it is not a guess.
  if (declared.length) {
    return declared.length === 1 ? declared : $();
  }
  var names = (c && Array.isArray(c.inputs)) ? c.inputs : [];
  if (!names.length) {
    return $();
  }
  var found = all.filter(function() {
    return names.indexOf(this.name) >= 0 && fogEditConflictChanged(this);
  });
  return found.length === 1 ? found : $();
}
// Can Take theirs show their value in this input?
// While processForm has the form locked for the save, every input reads as
// disabled. Judge by the state recorded before the lock when there is one, so
// a field that was enabled stays settable (#2770, with #2769's record).
function fogEditConflictSettable(input) {
  if (input.length === 0 || input.is(':radio, :file, [type="password"]')) {
    return false;
  }
  // The record holds prop('disabled') only. A disabled <fieldset> ancestor is
  // not considered: only FOG Settings disables one, for a viewer, who saves
  // nothing.
  var prior = input.data('fogPriorDisabled');
  return !(prior === undefined ? input.is(':disabled') : prior);
}
// A value as the form shows it: a select's option text, else the value.
function fogEditConflictShow(input, value) {
  if (input.is('select')) {
    var opt = input.find('option').filter(function() {
      return this.value === value;
    }).first();
    if (opt.length) {
      return opt.text();
    }
  }
  return value;
}
// Fill %s, or %1$s and %2$s, in a translated label. One pass with a
// function replacer: a name holding '$&' or '%2$s' stays as typed.
function fogEditConflictFormat(str, a, b) {
  return String(str || '').replace(/%(?:([12])\$)?s/g, function(m, n) {
    return String(n === '2' ? b : a);
  });
}
// The 409 of an edit save, resolved in place. Returns false when jqXHR is
// not that 409, so the caller handles it as any other error.
//
// base    the page's baseline, which the re-post carries
// orig    the options of the request that failed; it is posted again
// giveUp  runs the caller's own error handler, for a cancel
$.editConflicts = function(jqXHR, base, orig, giveUp) {
  var res = jqXHR && jqXHR.status === 409 ? jqXHR.responseJSON : null;
  if (!res || !Array.isArray(res.conflicts) || !res.conflicts.length
    || !res.conflicts.every(function(c) {
      return c && typeof c.field === 'string';
    })) {
    return false;
  }
  // The tab the failed request posted: the same key can be declared in two
  // tabs, and only the posted tab's input is the one that conflicted.
  res.fogPostedTab = fogEditConflictTab(orig && orig.url);
  $.editConflictModal(res, function(choices) {
    var after = fogEditConflictApply(res.conflicts, choices, base),
      retry = $.extend({}, orig),
      success = orig.success;
    // After the caller's own success, so the last round's moves win.
    retry.success = function(data) {
      fogCallAll(success, this, arguments);
      fogEditConflictAfter(after, base, data, res.fogPostedTab);
    };
    // The prefilter appended fog_base to this same FormData; it appends
    // the moved baseline again on the re-post.
    if (window.FormData && retry.data instanceof FormData) {
      retry.data.delete('fog_base');
    }
    $.ajax(retry);
  }, function() {
    res.conflicts.forEach(function(c) {
      fogEditConflictInput(c, res.fogPostedTab)
        .addClass('is-invalid')
        .one('input change', function() {
          $(this).removeClass('is-invalid');
        });
    });
    giveUp();
  });
  return true;
};
// The modal: one row per field, Keep mine or Take theirs on each. Save is
// off until every row has a choice. onApply gets the choices in conflict
// order; closing it any other way calls onCancel.
//
// Stacking is as for the task conflict modal. Labels, values and names are
// admin data: they only ever go in with .text().
$.editConflictModal = function(res, onApply, onCancel) {
  var labels = res.labels || {},
    modal = $('#edit-conflict-modal'),
    applied = false,
    choices = [];
  if (!modal.length) {
    modal = $(
      '<div class="modal fade" id="edit-conflict-modal" tabindex="-1" '
      + 'role="dialog" aria-hidden="true">'
      + '<div class="modal-dialog modal-lg"><div class="modal-content">'
      + '<div class="modal-header"><h4 class="modal-title"></h4></div>'
      + '<div class="modal-body"><p class="edit-conflict-heading"></p>'
      + '<table class="table table-sm mb-0"><thead><tr><th></th><th></th>'
      + '<th></th><th></th></tr></thead><tbody></tbody></table></div>'
      + '<div class="modal-footer">'
      + '<button type="button" id="edit-conflict-cancel" '
      + 'class="btn btn-outline-secondary float-start"></button>'
      + '<button type="button" id="edit-conflict-take-all" '
      + 'class="btn btn-secondary"></button>'
      + '<button type="button" id="edit-conflict-apply" '
      + 'class="btn btn-primary"></button>'
      + '</div></div></div></div>'
    ).appendTo('body');
  }
  modal.find('.modal-title').text(labels.title || res.title || '');
  modal.find('.edit-conflict-heading').text(labels.heading || '');
  var th = modal.find('thead th');
  th.eq(0).text(labels.field || '');
  th.eq(1).text(labels.yours || '');
  th.eq(2).text(labels.theirs || '');
  var tbody = modal.find('tbody').empty();
  res.conflicts.forEach(function(c, i) {
    var input = fogEditConflictInput(c, res.fogPostedTab),
      // The form's own label names the field as the user sees it.
      label = input.length && input[0].id
        ? $('label').filter(function() {
          return this.htmlFor === input[0].id;
        }).first().text().trim()
        : '',
      who = '',
      show = function(side) {
        if (c.secret) {
          return $('<em>').text(labels.hidden || '');
        }
        if (c.list) {
          var d = c[side] || {},
            out = $('<div>');
          if ((d.added || []).length) {
            out.append($('<div>').text(
              fogEditConflictFormat(labels.added, d.added.join(', '))
            ));
          }
          if ((d.removed || []).length) {
            out.append($('<div>').text(
              fogEditConflictFormat(labels.removed, d.removed.join(', '))
            ));
          }
          return out;
        }
        return $('<span>').text(
          fogEditConflictShow(input, String(c[side] == null ? '' : c[side]))
        );
      },
      choice = function(value, text) {
        var id = 'edit-conflict-' + i + '-' + value;
        // text-nowrap: a choice label reads as one phrase, not two lines.
        return $('<div class="form-check text-nowrap">').append(
          $('<input type="radio" class="form-check-input">')
            .attr({name: 'edit-conflict-' + i, id: id, value: value}),
          $('<label class="form-check-label">').attr('for', id).text(text)
        );
      },
      stale = !c.list && (c.secret || !fogEditConflictSettable(input));
    if (c.by && c.when) {
      who = fogEditConflictFormat(labels.changedBy, c.by, c.when);
    } else if (c.by) {
      who = fogEditConflictFormat(labels.changedByNoTime, c.by);
    }
    var cell = $('<td>').append(
      choice('mine', c.secret ? labels.keepMineSecret : labels.keepMine),
      choice('theirs', c.secret ? labels.takeTheirsSecret : labels.takeTheirs)
    );
    // No yoursHash (a value the server cannot hash) means no baseline
    // that makes the server skip the column: Take theirs would overwrite.
    if (!c.list && !c.yoursHash) {
      cell.find('input[value="theirs"]').prop('disabled', true);
    }
    // Take theirs cannot change an input it cannot find or set (or a
    // permission list): say so where the choice is made.
    if (stale || c.list) {
      cell.append(
        $('<small class="text-muted d-none edit-conflict-stale">')
          .text(labels.stale || '')
      );
    }
    tbody.append(
      $('<tr>').append(
        $('<td>').append(
          $('<div>').text(label || c.label || c.field),
          who ? $('<small class="text-muted">').text(who) : null
        ),
        $('<td>').append(show('yours')),
        $('<td>').append(show('theirs')),
        cell
      )
    );
  });
  var apply = $('#edit-conflict-apply'),
    sync = function() {
      var all = true;
      tbody.find('tr').each(function() {
        var picked = $(this).find('input[type="radio"]:checked').val();
        all = all && !!picked;
        $(this).find('.edit-conflict-stale')
          .toggleClass('d-none', picked !== 'theirs');
      });
      apply.prop('disabled', !all);
    };
  $('#edit-conflict-cancel').text(labels.cancel || '');
  $('#edit-conflict-take-all').text(labels.takeAll || '');
  apply.text(labels.apply || '');
  sync();
  // Namespaced .off().on(): a repeat open must not stack handlers.
  modal
    .off('.fogEditConflict')
    .on('show.bs.modal.fogEditConflict', function() {
      modal.css('z-index', 1065);
    })
    .on('shown.bs.modal.fogEditConflict', function() {
      $('.modal-backdrop').last().css('z-index', 1060);
    })
    // The re-post starts only once the modal is fully hidden. A 409 that
    // answered inside the fade would reopen a modal Bootstrap is still
    // hiding: the show is dropped and this hide reads as a cancel.
    .on('hidden.bs.modal.fogEditConflict', function() {
      $.restoreModalBelow(modal);
      if (applied) {
        onApply(choices);
      } else {
        onCancel();
      }
    })
    .on('change.fogEditConflict', 'input[type="radio"]', sync);
  modal.find('.modal-footer').off('.fogEditConflict')
    .on('click.fogEditConflict', '#edit-conflict-take-all', function() {
      tbody.find('input[value="theirs"]:not(:disabled)').prop('checked', true);
      sync();
    })
    .on('click.fogEditConflict', '#edit-conflict-apply', function() {
      choices = [];
      tbody.find('tr').each(function() {
        choices.push($(this).find('input[type="radio"]:checked').val());
      });
      applied = true;
      $.hideModal(modal);
    })
    .on('click.fogEditConflict', '#edit-conflict-cancel', function() {
      $.hideModal(modal);
    });
  modal.modal('show');
};

/**
 * Edit baseline (#2693).
 *
 * An edit page emits <script id="fog-edit-base"> with a keyed hash of each
 * column as the page loaded it, and the lists a tab posts whole. Every POST
 * to sub=edit for that node and id carries it back as fog_base, so the
 * server writes only what this user changed from what the page showed.
 * Without this the protection is off and a save works as it did before: no
 * error. A successful save answers with `base`, the fields it wrote; only
 * those move in the stored baseline, so a tab still showing another
 * field's old value stays protected. A 409 is a conflict and goes through
 * the normal error path, and the form keeps its input.
 */
$.ajaxPrefilter(function(opts, orig, jqXHR) {
  if (opts.crossDomain || !/^post$/i.test(opts.type || '')) {
    return;
  }
  var el = document.getElementById('fog-edit-base');
  if (!el) {
    return;
  }
  var query = String(opts.url || '').split('#')[0].split('?')[1];
  if (!query) {
    return;
  }
  var params = new URLSearchParams(query);
  if (params.get('sub') !== 'edit'
    || params.get('node') !== el.getAttribute('data-node')
    || params.get('id') !== el.getAttribute('data-id')) {
    return;
  }
  var base = $(el).data('fogBase');
  if (!base) {
    try {
      base = JSON.parse(el.textContent);
    } catch (e) {
      return;
    }
    // PHP encodes an empty array as [], not {}.
    base.fields = Array.isArray(base.fields) ? {} : (base.fields || {});
    base.lists = Array.isArray(base.lists) ? {} : (base.lists || {});
    base.node = el.getAttribute('data-node');
    base.id = el.getAttribute('data-id');
    $(el).data('fogBase', base);
  }
  var json = JSON.stringify(base);
  if (window.FormData && opts.data instanceof FormData) {
    opts.data.append('fog_base', json);
  } else if (typeof opts.data === 'string'
    && String(opts.contentType).indexOf('json') < 0) {
    opts.data += (opts.data ? '&' : '') + 'fog_base=' + encodeURIComponent(json);
  } else {
    return;
  }
  jqXHR.done(function(res) {
    if (!res || !res.base) {
      return;
    }
    $.extend(base.fields, res.base.fields || {});
    $.extend(base.lists, res.base.lists || {});
  });
  // A 409 that lists its conflicts is resolved in place
  // ($.editConflicts); any other error goes to the caller as before.
  // Replaced here, before $.ajax attaches it, so the caller's handler
  // (its toast, its button reset) runs only if the admin cancels.
  var origError = opts.error;
  opts.error = function(xhr) {
    var ctx = this,
      args = arguments,
      giveUp = function() {
        fogCallAll(origError, ctx, args);
      };
    if (!$.editConflicts(xhr, base, orig, giveUp)) {
      giveUp();
    }
  };
});

/**
 * Override setInterval (to make sure all intervals can be cleared on page switch.)
 */
var intervals = [];
var realSetInterval = window.setInterval;
window.setInterval = function() {
  var params = Array.prototype.slice.call(arguments),
    handler = params.shift() || null,
    timeout = params.shift() || null;

  var interval = realSetInterval(handler, timeout, params);
  intervals.push(interval);
  return interval;
};

function clearAllIntervals(){
  while(intervals.length > 0){
    clearInterval(intervals.pop());
  }
}

/**
 * The sections of the side menu that this user closed (#4238). The page gets
 * them from the server, and fogSideMenuToggle() keeps them up to date.
 *
 * @return {Array} their keys
 */
function fogSideMenuClosed() {
  return ($('#fog-menu').attr('data-closed') || '').split(',').filter(Boolean);
}

/**
 * Opens or closes a section of the side menu, and stores it for the user.
 *
 * @param {jQuery} heading the button of the section
 *
 * @return {void}
 */
function fogSideMenuToggle(heading) {
  var key = heading.attr('data-section'),
    open = heading.attr('aria-expanded') !== 'true',
    closed = fogSideMenuClosed().filter(function(other) { return other !== key; });
  if (!open) {
    closed.push(key);
  }
  heading.attr('aria-expanded', String(open));
  $('#fog-menu').attr('data-closed', closed.join(','));
  fogPrefStore('menu.closed', closed.join(','));
}

/**
 * Says on the button of each area whether the area is open.
 *
 * @return {void}
 */
function fogSideMenuSyncArrows() {
  $('.sidebar-menu .nav-item').each(function() {
    $(this).children('button').attr('aria-expanded', String($(this).hasClass('menu-open')));
  });
}

$(document)
  .on('click', '.fog-menu-heading', function() { fogSideMenuToggle($(this)); })
  // AdminLTE opens and closes the areas. It listens on the list, so it is done
  // when the click gets here. It can close other areas too.
  .on('click', '.sidebar-menu', fogSideMenuSyncArrows);

/**
 *  Handle 'ajax-ified' links.
 *  (.ajax-page-link)
 */
(function($){
  if(!AJAX_PAGE_LOADING_ENABLED) return;

  var ajaxPageLoading = false;
  // For a timer of the old page, which runs on until the new page is here: it
  // must not reload the window meanwhile, which would drop the new page.
  $.pageLoading = function(){ return ajaxPageLoading; };
  // Back and Forward change the address before the page. True from then until
  // a page is shown: the address and the page on the screen do not agree.
  var addressMoved = false;
  // The address, without its #, of the page on the screen.
  var shownPage = pageAddress();
  // A page can also change its own address: an overview page names the
  // selected item there. It stays the page on the screen.
  var replaceState = history.replaceState;
  history.replaceState = function(){
    replaceState.apply(history, arguments);
    if(!addressMoved) shownPage = pageAddress();
  };

  // The tab that the address names (#4513). Read before the scripts of the page
  // run, because one of them can change the address. They open it at the end.
  var namedTab = window.location.hash;
  // Counts the pages: a script of an old page that loads late opens no tab.
  var pageNumber = 0;

  reinitialize();
  $(window).on('load', function(){
    if(!pageNumber) openTab(namedTab);
  });
  // For a page that draws its tabs later, from an answer of the server.
  $.openNamedTab = function(){
    if(!addressMoved) openTab(window.location.hash);
  };
  // A # that a person typed, or Back to one, on the page that is on the screen.
  // No # or a wrong name is the first tab. An address that ends in an empty #
  // is a click on a link with href="#", and changes no tab.
  $(window).on('hashchange', function(){
    var hash = window.location.hash;
    if(addressMoved) return;
    if(document.getElementById(hash.slice(1))) {
      openTab(hash);
    } else if(hash || window.location.href.indexOf('#') === -1) {
      $('#ajaxPageWrapper [data-bs-toggle="tab"]').first().tab('show');
    }
  });

  // The address names the open tab, so Back, a reload and a link open it again.
  // In place: Back goes to the page before, not through every tab.
  $(document).on('shown.bs.tab', function(event){
    var pane = $(document.getElementById(tabHash(event.target).slice(1)));
    // The address is already the one of the next page, the tab is in a dialog,
    // or another tab opened while this one faded in.
    if(addressMoved || !pane.is('.tab-pane.active') || pane.closest('.modal').length) return;
    // With tabs inside it, the open one of those: its outer tabs open with it.
    pane = pane.find('.tab-pane.active[id]').not('.modal .tab-pane').last().add(pane).last();
    history.replaceState(history.state, '', '#' + pane.attr('id'));
  });

  // The # of the pane that a tab opens.
  function tabHash(tab){
    return $(tab).attr('data-bs-target') || $(tab).attr('href') || '';
  }

  // Opens the tab of a #, its outer tabs first. A name that is not on the page
  // changes nothing: the first tab stays open.
  function openTab(hash){
    $(document.getElementById(hash.slice(1))).filter('.tab-pane')
      .parents('.tab-pane').addBack('.tab-pane').not('.active').each(function(){
        var name = '#' + this.id;
        $('[data-bs-toggle="tab"]').filter(function(){
          return tabHash(this) === name;
        }).tab('show');
      });
  }

  function pageAddress(){
    return window.location.pathname + window.location.search;
  }

  window.onpopstate = function(event){
    // Only the # changed: a jump on the page that is on the screen. A menu
    // click that still loads goes on. While Back or Forward loads, the screen
    // is about to change, so the same address loads again.
    if(!addressMoved && pageAddress() === shownPage) return;
    var target = event.state && event.state.target;
    var targetElement;
    if(target){
      targetElement = $(".ajax-page-link[href='" + target + "']");
    } else {
      // An entry without a target: the first page of this browser tab, or a
      // jump to an anchor (#) on a page that is no longer on the screen.
      target = pageAddress();
      targetElement = $('.ajax-page-link').filter(function(){
        return this.href === window.location.href.split('#')[0];
      });
    }
    addressMoved = true;
    doPageLoad(target, targetElement, false);
  };

  // Ctrl, Cmd or Shift with a click: the browser opens a new tab or window.
  function opensElsewhere(event){
    return event.ctrlKey || event.metaKey || event.shiftKey;
  }

  // Delegated so links injected after page load (e.g. plugin items swapped
  // into the sidebar on install/activate) still navigate via AJAX.
  $(document).on('click', '.ajax-page-link', function(event){
    if(opensElsewhere(event)) return;
    event.preventDefault();
    var targetElement = $(this);
    var target = targetElement.attr('href');
    doPageLoad(target, targetElement);
  });

  // The address of the page that answered, without contentOnly, when it is
  // another node or sub than the one asked for. Else null.
  function redirectedPage(asked, answered){
    if(!answered) return null;
    var from = new URL(asked, window.location.href),
      to = new URL(answered);
    if(['node', 'sub'].every(function(key){
      return (from.searchParams.get(key) || '') === (to.searchParams.get(key) || '');
    })) return null;
    to.searchParams.delete('contentOnly');
    return to.pathname + to.search;
  }

  // The entry of a page in the side menu. data-also names the other pages of an
  // entry (FOGPage::_renderMenuEntry()). The name of an area is no
  // .ajax-page-link, so it is never the entry.
  function menuEntry(page, clicked){
    var links = $('.sidebar-menu .ajax-page-link'),
      entry = links.filter(clicked).first(),
      node = page.searchParams.get('node') || 'home',
      sub = page.searchParams.get('sub');
    [
      [page.search],
      ['?node=' + node + '&sub=' + sub, node + '/' + sub],
      ['?node=' + node, node]
    ].forEach(function(names){
      if(entry.length) return;
      entry = links.filter(function(){
        return this.search === names[0] || names[1] && $(this).attr('data-also') === names[1];
      }).first();
    });
    return entry;
  }

  // Marks a page in the side menu and opens its area and its section, as
  // FOGPage::buildMainMenuItems() draws them for that page.
  function showInMenu(address, clicked){
    var page = new URL(address, window.location.href),
      entry = menuEntry(page, clicked),
      // The page of one item (sub=edit) has no entry, only an area.
      inArea = entry.length ? entry : $('.sidebar-menu .ajax-page-link').filter(function(){
        return new URL(this.href).searchParams.get('node') === page.searchParams.get('node');
      }).first();

    // AL4 treeview visibility is gated purely by the .menu-open class on the
    // parent .nav-item (CSS shows .menu-open > .nav-treeview). Collapse any open
    // branch that does not contain the page. AL4's own expand animation
    // leaves an inline "display:block" on the .nav-treeview; removing the class
    // alone would leave that inline style winning over the CSS, so strip it too.
    $(".sidebar-menu .nav-item.menu-open").each(function(){
      if($(this).find(inArea).length === 0){
        $(this).removeClass('menu-open')
          .children('.nav-treeview').removeAttr('style');
      }
    });

    // Update the sidebar. AL4: active highlights the .nav-link; parent
    // branches get .menu-open (which the CSS expands) and their own .nav-link
    // marked active so the open ancestor is visibly highlighted too.
    $(".sidebar-menu .nav-link").removeClass('active').removeAttr('aria-current');
    entry.addClass('active').attr('aria-current', 'page');
    // Clear any inline style AL4 left from a prior collapse (display:none)
    // so the CSS .menu-open rule can expand this branch.
    inArea.parents('.nav-treeview').removeAttr('style')
      .parent().addClass('menu-open').children('.nav-link').addClass('active');
    // The sections as FOGPage::menuSectionButton() draws them.
    $('.fog-menu-section').each(function(){
      var heading = $(this).children('.fog-menu-heading');
      heading.attr('aria-expanded', String(
        $(this).find(inArea).length > 0
        || fogSideMenuClosed().indexOf(heading.attr('data-section')) === -1
      ));
    });
    fogSideMenuSyncArrows();
  }

  function doPageLoad(targetPage, targetElement, shouldPushState){
    if (undefined === shouldPushState) {
      shouldPushState = true;
    }

    // Setup the loading page state...
    ajaxPageLoading = true;
    $("#ajaxPageWrapper").setLoading(true);
    $("body").addClass("scroll-lock");
    $("html, body").animate({ scrollTop: 0 }, 300);

    // Cancels an earlier page load too. The timers of the old page run on until
    // the new one is here, because the old page stays when the load fails.
    $.xhrPool.abortAll();

    // Load the page asynchronously.
    var native;
    $.ajax(targetPage, {
      method: 'GET',
      xhr: function() {
        native = $.ajaxSettings.xhr();
        return native;
      },
      headers: {
        // Stop FOG backend trying to helpful.
        // (We want HTML, not JSON.)
        'X-Requested-With': 'AjaxPageLink'
      },
      data: { 'contentOnly': true }
    }).done(function(data, status, req){
      // A signed-out response has no page assets. Let a full navigation
      // run the normal login flow before touching the current page.
      if (req.getResponseHeader('X-FOG-Stylesheets') === null) {
        // After Back the address is already the page, with its tab.
        if (addressMoved) window.location.reload();
        else window.location.assign(targetPage);
        return;
      }
      // End the old page: what it started while this one loaded, then its
      // timers, so that neither meets the new content. Reads only: a save that
      // the user started meanwhile ends, and says how it ended.
      $.xhrPool.abortAll(true);
      clearAllIntervals();
      var ajaxPageWrapper = $("#ajaxPageWrapper");
      ajaxPageWrapper.empty().html(data);

      // Set new page information
      var pageTitle = req.getResponseHeader('X-FOG-PageTitle');
      // The full page puts the server name before the title. The header does not.
      var serverName = $('.fog-server-identity').attr('data-label');
      if(pageTitle !== null) document.title = (serverName ? serverName + ' \u00b7 ' : '') + decodeURIComponent(pageTitle);
      // The page's scripts read node and sub from the address, so after a
      // redirect the address is the page that answered.
      var landed = redirectedPage(targetPage, native && native.responseURL);
      if(shouldPushState) {
        history.pushState({ target: landed || targetPage }, document.title, landed || targetPage);
      } else if(landed) {
        history.replaceState({ target: landed }, document.title, landed);
      }
      addressMoved = false;
      shownPage = pageAddress();
      namedTab = window.location.hash;
      pageNumber++;

      // Reinitialize, render and display the new page.
      reinitialize();
      renderPage(req);

      // Remove the page loading state.
      ajaxPageWrapper.setLoading(false);
      $("body").removeClass("scroll-lock");

      ajaxPageLoading = false;

      // After a redirect, the page on the screen is not the one of the link.
      showInMenu(landed || targetPage, landed ? $() : targetElement);
    }).fail(function(req, status){
      // The next page load aborted this one, and the loading state is its.
      if (status === 'abort') return;

      $("#ajaxPageWrapper").setLoading(false);
      $("body").removeClass("scroll-lock");
      ajaxPageLoading = false;

      // The page's own scripts read the node and the id from the address, so
      // the old page must not stay under another one. The reload shows the
      // page of the address, or the server's own answer to it.
      if (addressMoved) {
        window.location.reload();
        return;
      }

      var res = req.responseJSON || {};
      $.notify(
        res.title || 'Error',
        $.apiErrorText(res) || 'The page could not be loaded. Try again.',
        'error'
      );
    });
  }

  function renderPage(req){
    // Get asset version
    var assetVersion = req.getResponseHeader('X-FOG-BCacheVer');

    /** UPDATE STYLESHEETS **/
    var styles = JSON.parse(req.getResponseHeader('X-FOG-Stylesheets'));
    styles.forEach(function(value, index){
      if(styles[index] == null) { delete styles[index]; return; }
      styles[index] = styles[index] + (styles[index].indexOf("?v") === -1 ? "?ver=" + assetVersion : "");
    });

    // Determine currently loaded stylesheets
    var loadedStyles = [];
    $("link[rel='stylesheet']").each(function(index, element){
      loadedStyles.push($(element).attr('href'));
    });

    // Calculate the style delta:
    var styleDelta = {};
    // -> If a style is loaded that the current page does not need, remove it.
    for(var styleIndex in loadedStyles){
      var style = loadedStyles[styleIndex];
      if(styles.indexOf(style) === -1) styleDelta[style] = -1;
    }
    // -> If a style is not loaded and the current page needs it, add it.
    // styles[] already carries its ?ver= (added above, or sent by the
    // server); suffixing it again here produced "path?ver=N?ver=N", which
    // never matched a loaded href, so every navigation appended one more
    // copy of every stylesheet.
    for(var styleIndex in styles){
      var style = styles[styleIndex];
      if(loadedStyles.indexOf(style) === -1) styleDelta[style] = 1;
    }

    // Now act according to the style delta
    Object.keys(styleDelta).forEach(function(key){
      var value = styleDelta[key];
      switch(value){
          // Add script
        case 1:
          $("head").append("<link rel='stylesheet' type='text/css' href='" + key + "' />");
          break;
          // Remove script
        case -1:
          $("link[rel='stylesheet'][href='" + key + "']").remove();
          break;
      }
    });


    /** UPDATE SCRIPTS **/
    var scripts = JSON.parse(req.getResponseHeader('X-FOG-JavaScripts'));
    var commonScripts = JSON.parse(req.getResponseHeader('X-FOG-Common-JavaScripts'));
    // Libraries that must execute at most once per session. Defaults to empty
    // so a response from an older server (or any handler that does not send
    // the header) keeps exactly the previous behavior.
    var onceHeader = req.getResponseHeader('X-FOG-Once-JavaScripts');
    var onceScripts = onceHeader ? JSON.parse(onceHeader) : [];

    scripts.forEach(function(value, index){
      if(scripts[index] == null) { delete scripts[index]; return; }
      scripts[index] = scripts[index] + (scripts[index].indexOf("?v") === -1 ? "?ver=" + assetVersion : "");
    });

    commonScripts.forEach(function(value, index){
      if(commonScripts[index] == null) { delete commonScripts[index]; return; }
      commonScripts[index] = commonScripts[index] + (commonScripts[index].indexOf("?v") === -1 ? "?ver=" + assetVersion : "");
    });

    // Same version suffix as the other two lists, so the comparisons below are
    // against the src actually sitting in the DOM.
    onceScripts.forEach(function(value, index){
      if(onceScripts[index] == null) { delete onceScripts[index]; return; }
      onceScripts[index] = onceScripts[index] + (onceScripts[index].indexOf("?v") === -1 ? "?ver=" + assetVersion : "");
    });

    // Determine the currently loaded scripts.
    var loadedScripts = [];
    $("#scripts").find("script").each(function(index, element){
      loadedScripts.push($(element).attr('src'));
    });

    // Calculate the script delta:
    var scriptDelta = {};
    // -> If a script is loaded and it is neither common to every page nor a
    //    load-once library, remove it.
    for(var scriptIndex in loadedScripts){
      var script = loadedScripts[scriptIndex];
      if (commonScripts.indexOf(script) === -1 && onceScripts.indexOf(script) === -1) scriptDelta[script] = -1;
    }
    // -> Reload all scripts this page needs. Re-executing them is the point:
    //    FOG's page scripts are IIFEs that wire up the DOM when they run, and
    //    the DOM they wired has just been replaced, so skipping this would
    //    leave a revisited page with controls that do nothing.
    //
    //    A load-once library is the exception. It has no side effects at
    //    execution time, so a second copy buys nothing and costs a retained
    //    module graph -- ~3.5MB per re-execution for swagger-ui-bundle.js,
    //    measured with forced GC. Add it only if it is not already there.
    for(var scriptIndex in scripts){
      var script = scripts[scriptIndex];
      if (onceScripts.indexOf(script) !== -1 && loadedScripts.indexOf(script) !== -1) continue;
      scriptDelta[script] = 1;
    }

    // Now act according to the script delta:
    var lastScript = null;
    Object.keys(scriptDelta).forEach(function(key){
      var value = scriptDelta[key];
      switch(value){
          // Add script
        case 1:
          // Use a native script element rather than jQuery's .append(), which
          // strips <script> tags and re-runs them through jQuery.globalEval()
          // (an inline eval). That is blocked by Content-Security-Policy
          // script-src 'self'. Appending the element directly loads it as a
          // normal external script. async=false preserves execution order.
          var scriptEl = document.createElement("script");
          scriptEl.src = key;
          scriptEl.type = "text/javascript";
          scriptEl.async = false;
          document.getElementById("scripts").appendChild(scriptEl);
          lastScript = scriptEl;
          break;
          // Remove script
        case -1:
          $("script[src='" + key + "']").remove();
          break;
      }
    });

    // The scripts run in order, so after the last one each tab has its handlers.
    var number = pageNumber,
      hash = namedTab,
      open = function(){ if(number === pageNumber) openTab(hash); };
    if(!lastScript) {
      open();
      return;
    }
    lastScript.addEventListener('load', open);
    lastScript.addEventListener('error', open);
  }

  // The name of an area in the side menu opens the area and loads the page of
  // its first entry. In the capture phase: AdminLTE listens on the list, and
  // would close an area that is open.
  document.addEventListener('click', function(event){
    var name = event.target.closest && event.target.closest('.fog-menu-name');
    if(!name) return;
    event.stopPropagation();
    // The click does not get to Bootstrap, which closes an open menu on it.
    $('[data-bs-toggle="dropdown"].show').each(function(){
      bootstrap.Dropdown.getOrCreateInstance(this).hide();
    });
    if(opensElsewhere(event)) return;
    event.preventDefault();
    var list = $(name).closest('.nav-item').addClass('menu-open')
      .children('.nav-treeview').removeAttr('style');
    fogSideMenuSyncArrows();
    doPageLoad(name.getAttribute('href'), list.find('.ajax-page-link').filter(function(){
      return this.href === name.href;
    }));
  }, true);
})(jQuery);

// A count that opens a read-only list of what it counts (#3161, and every
// Overview pane). The shared dialog is FOGPage::overviewListModal(), echoed
// once per page.
//   opts.url     the JSON endpoint, relative to the page.
//   opts.rows    fn(json) -> array. Default json.data.
//   opts.filter  fn(row) -> bool. Optional.
//   opts.href    fn(row) -> link, or '' for a row with no page to open.
//   opts.label   fn(row) -> text. Default row.name.
//   opts.suffix  text after the count, for example ' / 12'.
//   opts.text    what the count reads as. Default String(count).
//   opts.perm    noun the dialog's data-can must name, or no button.
// The dialog title is the tile's own label, else the dialog's default.
$.overviewListCount = function(element, count, opts) {
  var target = $(element),
      list = $('#overview-list-body');
  opts = opts || {};
  count = parseInt(count, 10) || 0;
  var suffix = opts.suffix || '',
      shown = (opts.text === undefined ? String(count) : String(opts.text)),
      allowed = !opts.perm
        || (' ' + String(list.data('can') || '') + ' ').indexOf(' ' + opts.perm + ' ') !== -1;
  if (target.text() === shown + suffix
      && (count === 0 || !allowed || target.find('button').length)) {
    return;
  }
  target.empty();
  if (count > 0 && allowed) {
    $('<button type="button" class="btn btn-link p-0 align-baseline" style="font: inherit"></button>')
      .text(shown)
      .on('click', function() {
        var modal = $('#overview-list-modal'),
            body = $('#overview-list-body'),
            request = (modal.data('list-request') || 0) + 1;
        modal.data('list-request', request);
        $('#overview-list-title').text(
          target.siblings('p').first().text() || body.data('title') || ''
        );
        body.text(body.data('loading'));
        modal.modal('show');
        $.ajax({
          url: opts.url,
          dataType: 'json',
          success: function(data) {
            if (!body[0] || !document.body.contains(body[0])
                || modal.data('list-request') !== request) {
              return;
            }
            var label = opts.label || function(row) { return row.name; },
                rows = (opts.rows ? opts.rows(data) : (data && data.data)) || [];
            rows = rows.filter(function(row) {
              return !opts.filter || opts.filter(row);
            }).sort(function(a, b) {
              return String(label(a)).localeCompare(String(label(b)));
            });
            body.empty();
            if (!rows.length) {
              body.text(body.data('empty'));
              return;
            }
            var ul = $('<ul class="list-unstyled mb-0"></ul>').appendTo(body);
            rows.forEach(function(row) {
              var li = $('<li></li>').appendTo(ul),
                  href = opts.href ? opts.href(row) : '';
              if (href) {
                $('<a></a>').attr('href', href).text(label(row)).appendTo(li);
              } else {
                li.text(label(row));
              }
            });
          },
          error: function() {
            if (modal.data('list-request') === request) {
              body.text(body.data('error'));
            }
          }
        });
      })
      .appendTo(target);
  } else {
    target.text(shown);
  }
  if (suffix) {
    target.append(document.createTextNode(suffix));
  }
};

// The group member count and the group overview's online, offline and disk
// counts: one group's hosts from getOverview.
$.groupMemberCount = function(element, count, groupId, suffix, filter) {
  $.overviewListCount(element, count, {
    url: '../management/index.php?node=group&sub=getOverview&id=' + encodeURIComponent(groupId),
    rows: function(json) { return json.hosts; },
    filter: function(row) {
      if (filter === 'online' || filter === 'offline') {
        return row.ping === filter;
      }
      return filter !== 'disk' || row.diskIssue === true;
    },
    href: function(row) {
      return '?node=host&sub=edit&id=' + encodeURIComponent(row.id);
    },
    suffix: suffix
  });
};

// Sticky card actions: mark a card's action row while it is pinned to the
// bottom of the window. The pinning itself is CSS (fog-default-ui.scss,
// "Sticky card actions"); this only adds .fog-stuck, which draws the edge
// between the pinned row and the content scrolling under it.
//
// An IntersectionObserver, not a scroll listener. Its root is the window less
// its bottom pixel: a row pinned at bottom:0 then always has 1px outside the
// root, so it reads as not fully visible, while a row resting at its normal
// place inside the window reads as fully visible. Thresholds 0 and 1 report
// both edges: a row coming into view already pinned, and a row coming to rest.
// Pages and tabs arrive by AJAX, so a MutationObserver picks up new rows; the
// scan is batched to one per frame, as DataTables redraws mutate a lot.
(function() {
  if (!window.IntersectionObserver || !window.MutationObserver) {
    return;
  }
  var SEL = '.app-main .card-footer, .app-main .btn-actionbox';
  var watched = new Set();
  var io;
  function mark(entries) {
    entries.forEach(function(entry) {
      var el = entry.target;
      var root = entry.rootBounds;
      var rect = entry.boundingClientRect;
      // Only a row the CSS made sticky can be pinned: a modal-only footer,
      // or a row whose open modal set it static, is never marked.
      var stuck = !!root
        && entry.intersectionRatio < 1
        && rect.top < root.bottom
        && rect.bottom > root.bottom
        && 'sticky' === window.getComputedStyle(el).position;
      el.classList.toggle('fog-stuck', stuck);
    });
  }
  // raised: how far above the bottom of the window the rows pin. The margin
  // of an observer is fixed, so a new height needs a new one.
  function watch(raised) {
    if (io) {
      io.disconnect();
    }
    io = new IntersectionObserver(mark, {
      rootMargin: '0px 0px -' + (raised + 1) + 'px 0px',
      threshold: [0, 1]
    });
    watched.forEach(function(el) {
      io.observe(el);
    });
  }
  watch(0);
  var queued = false;
  function scan() {
    queued = false;
    watched.forEach(function(el) {
      if (!el.isConnected) {
        io.unobserve(el);
        watched.delete(el);
      }
    });
    document.querySelectorAll(SEL).forEach(function(el) {
      if (!watched.has(el) && !el.closest('.modal')) {
        watched.add(el);
        io.observe(el);
      }
    });
  }
  function queue() {
    if (!queued) {
      queued = true;
      window.requestAnimationFrame(scan);
    }
  }
  new MutationObserver(queue).observe(document.documentElement, {childList: true, subtree: true});
  queue();

  // A phone lays its keyboard over the page: the window, and with it the
  // bottom edge that a sticky row pins to, keeps its height behind the
  // keyboard. Only visualViewport shrinks, and it moves down inside the window
  // as the page scrolls. --fog-keyboard is the height still covered below it;
  // the CSS raises the rows by it (#3940).
  var vv = window.visualViewport;
  if (!vv) {
    return;
  }
  var last = 0;
  function raise() {
    var covered = window.innerHeight - vv.height;
    // Not a pinch zoom, and not the few pixels of a horizontal scroll bar.
    var gap = Math.abs(vv.scale - 1) < 0.01 && covered > 40
      ? Math.max(0, Math.round(covered - vv.offsetTop))
      : 0;
    if (gap !== last) {
      last = gap;
      document.documentElement.style.setProperty('--fog-keyboard', gap + 'px');
      watch(gap);
    }
  }
  vv.addEventListener('resize', raise);
  vv.addEventListener('scroll', raise);
})();
