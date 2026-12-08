/**
 * The post-download and post-init script editor (#2322).
 *
 * ?node=postdownload. Each tab (one root) has a list of script files, one
 * CodeMirror editor in shell mode, and a panel that lists the errors and
 * warnings of the script. The check runs on the server
 * (?node=postdownload&sub=checkscript) while the administrator types.
 *
 * Every write posts the hash of the content the editor opened. The server
 * answers 409 when the file changed since, and the editor offers to load
 * the new version.
 *
 * The History button opens a card for the open script: the stored versions
 * of it in the chosen storage group (gethistory), a line diff of one version
 * against the editor text (getrevision), and the buttons that restore a
 * version (restorescript) or delete one or all of them (purgehistory). The
 * script text of a version is drawn with text(), never as markup.
 *
 * Page.php loads this file, CodeMirror and its shell mode on the node only.
 * A user without postdownload.edit gets a read-only editor and no write
 * buttons. The History card is for every viewer, and the server refuses a
 * restore or a delete from anyone without the permission.
 */
(function($) {
    // A diff of more lines than this on either side is not computed. The
    // table of the diff has one cell for each pair of lines.
    var MAX_DIFF_LINES = 5000,
        // Unchanged lines shown around each change.
        DIFF_CONTEXT = 3;

    /**
     * The line diff of two texts: a longest common subsequence of lines.
     *
     * The common start and end are cut off first, so the table covers only
     * the lines between them.
     *
     * @param {string} from The older text.
     * @param {string} to   The newer text.
     *
     * @return {Array|null} Items of {t, s}: t is ' ' (in both), '-' (only
     *                      in from) or '+' (only in to). null when either
     *                      side has more than MAX_DIFF_LINES lines left after
     *                      the shared start and end are cut off.
     */
    function lineDiff(from, to) {
        var a = String(from).split('\n'),
            b = String(to).split('\n'),
            start = 0,
            endA = a.length,
            endB = b.length,
            out = [],
            i,
            j,
            n,
            m,
            w,
            table;

        while (start < endA && start < endB && a[start] === b[start]) {
            start++;
        }
        while (endA > start && endB > start && a[endA - 1] === b[endB - 1]) {
            endA--;
            endB--;
        }
        n = endA - start;
        m = endB - start;
        // The cap is on the lines between the shared start and end, which is
        // what the table covers. A long file with a small change is compared.
        if (n > MAX_DIFF_LINES || m > MAX_DIFF_LINES) {
            return null;
        }
        for (i = 0; i < start; i++) {
            out.push({t: ' ', s: a[i]});
        }
        w = m + 1;
        table = new Uint16Array((n + 1) * w);
        for (i = n - 1; i >= 0; i--) {
            for (j = m - 1; j >= 0; j--) {
                table[i * w + j] = a[start + i] === b[start + j]
                    ? table[(i + 1) * w + j + 1] + 1
                    : Math.max(table[(i + 1) * w + j], table[i * w + j + 1]);
            }
        }
        i = 0;
        j = 0;
        while (i < n && j < m) {
            if (a[start + i] === b[start + j]) {
                out.push({t: ' ', s: a[start + i]});
                i++;
                j++;
            } else if (table[(i + 1) * w + j] >= table[i * w + j + 1]) {
                out.push({t: '-', s: a[start + i]});
                i++;
            } else {
                out.push({t: '+', s: b[start + j]});
                j++;
            }
        }
        while (i < n) {
            out.push({t: '-', s: a[start + i]});
            i++;
        }
        while (j < m) {
            out.push({t: '+', s: b[start + j]});
            j++;
        }
        for (i = endA; i < a.length; i++) {
            out.push({t: ' ', s: a[i]});
        }
        return out;
    }
    // A TEST SEAM ONLY. tests/postdownload-line-diff.test.php loads this file
    // in node and calls the function through it. Nothing in the page reads it.
    $.postdownloadLineDiff = lineDiff;

    // Wait this long after the last keystroke before the check runs.
    var CHECK_DELAY = 400,
        BASE_URL = '../management/index.php?node=postdownload&sub=',
        // The same rule as StorageScripts::validName().
        NAME_RULE = /^[A-Za-z0-9_][A-Za-z0-9._-]{0,127}$/,
        // The line classes of the check, shared with the iPXE editor.
        LINE_CLASS = {
            error: 'ipxe-line-error',
            warning: 'ipxe-line-warning'
        };

    function format(text, value) {
        return String(text || '').replace('%d', value);
    }

    /**
     * Makes the editor of one tab.
     *
     * @param {jQuery} pane The tab pane, with data-root and data-entry.
     *
     * @return {Object} The tab's start() hook
     */
    function makeEditor(pane) {
        var textarea = pane.find('textarea.postdownload-script'),
            root = String(pane.data('root')),
            entry = String(pane.data('entry')),
            i18n = textarea.data('i18n') || {},
            list = pane.find('.postdownload-files'),
            label = pane.find('.postdownload-current'),
            saveBtn = pane.find('.postdownload-save'),
            deleteBtn = pane.find('.postdownload-delete'),
            newBtn = pane.find('.postdownload-new'),
            groupSel = pane.find('.postdownload-group'),
            nodeLabel = pane.find('.postdownload-node'),
            importBtn = pane.find('.postdownload-import'),
            // Whether the open group's scripts are in the script store. A
            // group that is not shows the Import button and no files.
            imported = String(pane.attr('data-imported')) !== '0',
            errorBox = pane.find('.postdownload-error'),
            // The History card. The restore and delete buttons exist only
            // for a user with postdownload.edit, so their handlers below do
            // nothing for anyone else.
            histBtn = pane.find('.postdownload-history-open'),
            card = pane.find('.postdownload-history'),
            revList = card.find('.postdownload-revisions'),
            histStatus = card.find('.postdownload-history-status'),
            diffBox = card.find('.postdownload-diff'),
            closeBtn = card.find('.postdownload-history-close'),
            restoreBtn = card.find('.postdownload-restore'),
            purgeOneBtn = card.find('.postdownload-purge-one'),
            purgeAllBtn = card.find('.postdownload-purge-all'),
            actionNames = (textarea.data('i18n') || {}).actions || {},
            // The version open in the card (the answer of getrevision), and
            // the number of the newest history request.
            shown = null,
            historySeq = 0,
            diffTimer = null,
            // The group the open file belongs to. The server checks it on
            // every request; this only keeps the select in step.
            groupNow = String(groupSel.val()),
            cm = CodeMirror.fromTextArea(textarea[0], {
                mode: 'shell',
                lineNumbers: true,
                readOnly: textarea.prop('readonly') || textarea.prop('disabled'),
                indentUnit: 4
            }),
            panel = $('<div class="postdownload-check mt-2" aria-live="polite"></div>'),
            head = $('<div class="d-flex align-items-center gap-2 mb-1"></div>'),
            summary = $('<span class="ipxe-script-check-summary me-auto"></span>'),
            prevBtn = $('<button type="button" class="btn btn-sm btn-outline-secondary"></button>')
                .attr('title', i18n.previous)
                .attr('aria-label', i18n.previous)
                .append('<i class="fas fa-chevron-up"></i>'),
            nextBtn = $('<button type="button" class="btn btn-sm btn-outline-secondary"></button>')
                .attr('title', i18n.next)
                .attr('aria-label', i18n.next)
                .append('<i class="fas fa-chevron-down"></i>'),
            problemList = $('<ul class="list-unstyled mb-0 ipxe-script-check-list"></ul>'),
            // The file open now, and the hash its content had on the server.
            name = null,
            hash = '',
            problems = [],
            current = -1,
            marked = [],
            timer = null,
            request = null,
            // Only the answer to the newest request is drawn.
            sequence = 0;

        head.append(summary, prevBtn, nextBtn);
        panel.append(head, problemList).insertAfter(cm.getWrapperElement());

        function unmark() {
            $.each(marked, function(i, mark) {
                cm.removeLineClass(mark.handle, 'background', mark.cls);
            });
            marked = [];
        }
        function mark(line, cls) {
            var handle = cm.getLineHandle(line - 1);
            if (!handle) {
                return;
            }
            cm.addLineClass(handle, 'background', cls);
            marked.push({handle: handle, cls: cls});
        }
        function goTo(line) {
            var index = Math.max(0, Math.min(line - 1, cm.lineCount() - 1));
            cm.focus();
            cm.setCursor({line: index, ch: 0});
            cm.scrollIntoView({line: index, ch: 0}, 60);
        }
        function select(index) {
            if (!problems.length) {
                return;
            }
            current = (index + problems.length) % problems.length;
            problemList.children().removeClass('active')
                .eq(current).addClass('active');
            goTo(problems[current].line);
        }
        function draw(result) {
            var errors = result.errors || [],
                warnings = result.warnings || [];
            unmark();
            problemList.empty();
            problems = $.map(errors, function(p) {
                return $.extend({kind: 'error'}, p);
            }).concat($.map(warnings, function(p) {
                return $.extend({}, p, {kind: 'warning'});
            })).sort(function(a, b) {
                return a.line - b.line;
            });
            current = -1;
            prevBtn.prop('disabled', problems.length < 2);
            nextBtn.prop('disabled', problems.length < 1);
            if (!problems.length) {
                summary.text(i18n.none).attr('class', 'ipxe-script-check-summary me-auto text-success');
                return;
            }
            summary.empty().attr('class', 'ipxe-script-check-summary me-auto');
            if (errors.length) {
                summary.append(
                    $('<span class="badge text-bg-danger me-1"></span>')
                        .text(format(i18n.errors, errors.length))
                );
            }
            if (warnings.length) {
                summary.append(
                    $('<span class="badge text-bg-warning"></span>')
                        .text(format(i18n.warnings, warnings.length))
                );
            }
            $.each(problems, function(index, p) {
                var isError = p.kind === 'error',
                    item = $('<li class="ipxe-script-check-item"></li>')
                        .addClass(isError ? 'text-danger' : 'text-warning-emphasis'),
                    link = $('<a href="#" class="ms-2"></a>')
                        .text(format(i18n.gotoLine, p.line))
                        .on('click', function(e) {
                            e.preventDefault();
                            e.stopPropagation();
                            select(index);
                        });
                mark(p.line, isError ? LINE_CLASS.error : LINE_CLASS.warning);
                item.append(
                    $(isError
                        ? '<i class="fas fa-circle-xmark me-1"></i>'
                        : '<i class="fas fa-triangle-exclamation me-1"></i>'),
                    $('<span></span>').text(p.message),
                    link
                ).on('click', function() {
                    select(index);
                });
                problemList.append(item);
            });
        }
        function check() {
            var mine = ++sequence;
            if (request) {
                request.abort();
            }
            request = $.ajax({
                type: 'POST',
                url: BASE_URL + 'checkscript',
                dataType: 'json',
                data: {content: cm.getValue()},
                success: function(result) {
                    if (mine === sequence) {
                        draw(result || {});
                    }
                },
                error: function(jqXHR, status) {
                    if (mine !== sequence || status === 'abort') {
                        return;
                    }
                    unmark();
                    problemList.empty();
                    problems = [];
                    prevBtn.prop('disabled', true);
                    nextBtn.prop('disabled', true);
                    summary.text(i18n.failed)
                        .attr('class', 'ipxe-script-check-summary me-auto text-muted');
                },
                complete: function() {
                    if (mine === sequence) {
                        request = null;
                    }
                }
            });
        }
        function schedule() {
            clearTimeout(timer);
            timer = setTimeout(function() {
                // The page may have gone by AJAX navigation (ADR 0012).
                if (!document.body.contains(cm.getWrapperElement())) {
                    return;
                }
                check();
            }, CHECK_DELAY);
        }

        // The list item of a file.
        function item(file) {
            return list.children().filter(function() {
                return $(this).data('name') === file;
            });
        }
        function addItem(file) {
            return $('<a href="#" class="list-group-item list-group-item-action postdownload-file"></a>')
                .data('name', file)
                .text(file)
                .appendTo(list);
        }
        function showCurrent() {
            list.children().removeClass('active');
            item(name).addClass('active');
            label.text(name || '');
            if (!cm.isClean()) {
                label.append(' ', $('<span class="badge text-bg-warning"></span>').text(i18n.unsaved));
            }
            // FOS sources the entry script on every deploy. It cannot be
            // deleted.
            deleteBtn.toggle(name !== null && name !== entry);
            histBtn.prop('disabled', name === null);
        }
        function isDirty() {
            return name !== null && !cm.isClean();
        }
        // Loads a file into the editor, with its hash.
        function load(file) {
            $.ajax({
                type: 'GET',
                url: BASE_URL + 'getfile',
                dataType: 'json',
                cache: false,
                data: {root: root, name: file, group: groupNow},
                success: function(res) {
                    name = res.name;
                    hash = res.hash;
                    cm.setValue(res.content);
                    cm.clearHistory();
                    cm.markClean();
                    cm.refresh();
                    showCurrent();
                    // The server's check of the new text.
                    check();
                    refreshOpenHistory();
                },
                error: function(jqXHR) {
                    $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
                }
            });
        }
        // Runs next() when the editor holds no unsaved change, or when the
        // user agrees to drop it.
        function confirmDiscard(next) {
            if (!isDirty()) {
                next();
                return;
            }
            bootbox.confirm(i18n.discard, function(ok) {
                if (ok) {
                    next();
                }
            });
        }
        function open(file) {
            confirmDiscard(function() {
                load(file);
            });
        }
        // A write the server refused with 409: the file changed on the node
        // since it was opened. Offers to load the new version. Used by a
        // save and by a restore.
        function offerReloadOnConflict(err, file) {
            if (err.status !== 409) {
                return;
            }
            bootbox.confirm(i18n.conflict, function(ok) {
                if (ok) {
                    load(file);
                }
            });
        }
        // Asks a question that names the script (%s in the message), and
        // runs next() on yes. Used by a delete, a restore and the two
        // history deletes.
        function confirmNamed(message, file, next) {
            bootbox.confirm(
                message.replace('%s', function() {
                    return file;
                }),
                function(ok) {
                    if (ok) {
                        next();
                    }
                }
            );
        }
        // Hands the page's own nodes to the handlers below.
        list.on('click', '.postdownload-file', function(e) {
            e.preventDefault();
            var file = $(this).data('name');
            if (file !== name) {
                open(file);
            }
        });
        list.children().each(function() {
            $(this).data('name', $(this).attr('data-name'));
        });

        // A new storage group: ask for its files, then open its entry
        // script. The unsaved-changes confirm is the one a file switch uses.
        // On a refusal the select goes back to the group that is open.
        // wantedGroup is the group to list. A group that is not in the script
        // store shows the Import button and no file.
        function listGroup(wanted) {
            $.ajax({
                type: 'GET',
                url: BASE_URL + 'getfilelist',
                dataType: 'json',
                cache: false,
                data: {root: root, group: wanted},
                success: function(res) {
                    groupNow = wanted;
                    groupSel.val(wanted);
                    errorBox.addClass('d-none').text('');
                    nodeLabel.text(res.node || '');
                    imported = res.imported !== false;
                    importBtn.toggleClass('d-none', imported);
                    list.empty();
                    $.each(res.files || [], function(i, file) {
                        addItem(file);
                    });
                    name = null;
                    hash = '';
                    cm.setValue('');
                    cm.clearHistory();
                    cm.markClean();
                    // The history is of one group. Close it, as the
                    // open file is gone.
                    closeHistory();
                    showCurrent();
                    if (imported) {
                        load(entry);
                    }
                },
                error: function(jqXHR) {
                    groupSel.val(groupNow);
                    $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
                }
            });
        }
        groupSel.on('change', function() {
            var wanted = String(groupSel.val());
            if (wanted === groupNow) {
                return;
            }
            confirmDiscard(function() {
                listGroup(wanted);
            });
            // The confirm was declined: keep the open group selected.
            if (isDirty()) {
                groupSel.val(groupNow);
            }
        });
        // Imports the open group's scripts from its master node, then lists
        // them.
        importBtn.on('click', function() {
            importBtn.prop('disabled', true);
            $.apiCall(
                'POST',
                BASE_URL + 'pullfrommaster',
                {root: root, group: groupNow},
                function(err) {
                    importBtn.prop('disabled', false);
                    if (err) {
                        return;
                    }
                    listGroup(groupNow);
                }
            );
        });

        cm.on('change', function() {
            cm.save();
            schedule();
            showCurrent();
            // The diff is against the text in the editor.
            if (shown !== null) {
                clearTimeout(diffTimer);
                diffTimer = setTimeout(function() {
                    if (document.body.contains(cm.getWrapperElement())) {
                        renderDiff();
                    }
                }, CHECK_DELAY);
            }
        });
        prevBtn.on('click', function() {
            select(current < 0 ? problems.length - 1 : current - 1);
        });
        nextBtn.on('click', function() {
            select(current + 1);
        });

        saveBtn.on('click', function() {
            if (name === null) {
                return;
            }
            var saving = name;
            saveBtn.prop('disabled', true);
            $.apiCall(
                'POST',
                BASE_URL + 'save',
                {
                    root: root,
                    name: saving,
                    content: cm.getValue(),
                    hash: hash,
                    group: groupNow
                },
                function(err, data) {
                    saveBtn.prop('disabled', false);
                    if (err) {
                        offerReloadOnConflict(err, saving);
                        return;
                    }
                    hash = data.hash;
                    cm.markClean();
                    showCurrent();
                    // The save added a version (and maybe a baseline).
                    refreshOpenHistory();
                }
            );
        });

        newBtn.on('click', function() {
            confirmDiscard(function() {
                bootbox.prompt({
                    title: i18n.newPrompt,
                    callback: function(value) {
                        if (value === null) {
                            return;
                        }
                        if (!NAME_RULE.test(value) || value.indexOf('..') !== -1) {
                            $.notify(i18n.newPrompt, i18n.invalidName, 'error');
                            return false;
                        }
                        $.apiCall(
                            'POST',
                            BASE_URL + 'newscript',
                            {root: root, name: value, group: groupNow},
                            function(err) {
                                if (err) {
                                    return;
                                }
                                addItem(value);
                                load(value);
                            }
                        );
                    }
                });
            });
        });

        deleteBtn.on('click', function() {
            if (name === null || name === entry) {
                return;
            }
            var doomed = name;
            confirmNamed(i18n.confirmDelete, doomed, function() {
                $.apiCall(
                    'POST',
                    BASE_URL + 'removescript',
                    {root: root, name: doomed, hash: hash, group: groupNow},
                    function(err) {
                        if (err) {
                            return;
                        }
                        item(doomed).remove();
                        // Nothing is unsaved now: the file is gone.
                        cm.markClean();
                        load(entry);
                    }
                );
            });
        });

        // ----- History (#2322 phase 2) -----

        // The buttons that act on the open version.
        function setActions() {
            restoreBtn.prop(
                'disabled',
                shown === null || shown.action === 'delete' || !shown.hash
            );
            purgeOneBtn.prop('disabled', shown === null);
        }
        // Draws the diff of the open version against the editor text. Every
        // line is set with text(), so script content is never read as markup.
        function renderDiff() {
            var diff,
                keep = [],
                changed = false,
                last = -1,
                i,
                k;

            diffBox.empty();
            if (shown === null) {
                diffBox.text(i18n.historyPick);
                return;
            }
            diff = lineDiff(shown.content, cm.getValue());
            if (diff === null) {
                diffBox.text(i18n.tooLarge);
                return;
            }
            $.each(diff, function(index, line) {
                if (line.t === ' ') {
                    return;
                }
                changed = true;
                for (k = Math.max(0, index - DIFF_CONTEXT);
                    k <= Math.min(diff.length - 1, index + DIFF_CONTEXT);
                    k++) {
                    keep[k] = true;
                }
            });
            if (!changed) {
                diffBox.text(i18n.same);
                return;
            }
            for (i = 0; i < diff.length; i++) {
                if (!keep[i]) {
                    continue;
                }
                if (last !== -1 && i !== last + 1) {
                    diffBox.append($('<div class="text-muted"></div>').text('...'));
                }
                diffBox.append(
                    $('<div></div>')
                        .addClass(diff[i].t === '-' ? 'text-danger' : (diff[i].t === '+' ? 'text-success' : ''))
                        .text(diff[i].t + ' ' + diff[i].s)
                );
                last = i;
            }
        }
        function revisionItem(r) {
            return $('<a href="#" class="list-group-item list-group-item-action postdownload-revision"></a>')
                .data('id', r.id)
                .append(
                    $('<div class="d-flex justify-content-between"></div>').append(
                        $('<span></span>').text(actionNames[r.action] || r.action),
                        $('<small class="text-muted font-monospace"></small>').text(r.hash || '-')
                    ),
                    $('<small class="text-muted"></small>').text(r.time + ' - ' + r.user)
                );
        }
        // Lists the stored versions of the open script in the open group.
        // An open History card follows the file: reload its list after a
        // load or a save. A closed card is loaded when it is opened.
        function refreshOpenHistory() {
            if (!card.hasClass('d-none')) {
                loadHistory();
            }
        }
        function loadHistory() {
            var mine = ++historySeq,
                asked = name;

            shown = null;
            revList.empty();
            histStatus.text('');
            renderDiff();
            setActions();
            if (asked === null) {
                return;
            }
            $.ajax({
                type: 'GET',
                url: BASE_URL + 'gethistory',
                dataType: 'json',
                cache: false,
                data: {root: root, name: asked, group: groupNow},
                success: function(res) {
                    var revisions = (res && res.revisions) || [];
                    if (mine !== historySeq) {
                        return;
                    }
                    histStatus.text(revisions.length ? '' : i18n.historyEmpty);
                    $.each(revisions, function(i, r) {
                        revList.append(revisionItem(r));
                    });
                },
                error: function(jqXHR) {
                    if (mine !== historySeq) {
                        return;
                    }
                    histStatus.text(i18n.historyLoadFailed);
                    $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
                }
            });
        }
        function closeHistory() {
            historySeq++;
            shown = null;
            card.addClass('d-none');
        }
        // Opens one version and diffs it against the editor.
        function showRevision(id, el) {
            var mine = ++historySeq;

            $.ajax({
                type: 'GET',
                url: BASE_URL + 'getrevision',
                dataType: 'json',
                cache: false,
                data: {id: id, group: groupNow},
                success: function(res) {
                    if (mine !== historySeq) {
                        return;
                    }
                    shown = res;
                    revList.children().removeClass('active');
                    el.addClass('active');
                    renderDiff();
                    setActions();
                },
                error: function(jqXHR) {
                    $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
                }
            });
        }
        // Runs a delete of history, after a confirm that names what goes.
        function purge(message, data) {
            confirmNamed(message, name, function() {
                $.apiCall(
                    'POST',
                    BASE_URL + 'purgehistory',
                    $.extend({group: groupNow}, data),
                    function(err) {
                        if (!err) {
                            loadHistory();
                        }
                    }
                );
            });
        }

        histBtn.on('click', function() {
            if (name === null) {
                return;
            }
            card.removeClass('d-none');
            loadHistory();
        });
        closeBtn.on('click', closeHistory);
        revList.on('click', '.postdownload-revision', function(e) {
            e.preventDefault();
            showRevision($(this).data('id'), $(this));
        });
        restoreBtn.on('click', function() {
            if (shown === null || name === null) {
                return;
            }
            var target = name,
                id = shown.id;

            confirmNamed(i18n.confirmRestore, target, function() {
                $.apiCall(
                    'POST',
                    BASE_URL + 'restorescript',
                    {id: id, group: groupNow, hash: hash},
                    function(err) {
                        if (err) {
                            offerReloadOnConflict(err, target);
                            return;
                        }
                        // load() fetches the restored text and its hash,
                        // and refreshes the open History card.
                        load(target);
                    }
                );
            });
        });
        purgeOneBtn.on('click', function() {
            if (shown !== null && name !== null) {
                purge(i18n.confirmPurgeOne, {id: shown.id});
            }
        });
        purgeAllBtn.on('click', function() {
            if (name !== null) {
                purge(i18n.confirmPurgeAll, {root: root, name: name, all: 1});
            }
        });

        // The textarea could be resized; the editor keeps that.
        if (typeof ResizeObserver !== 'undefined') {
            new ResizeObserver(function() {
                cm.refresh();
            }).observe(cm.getWrapperElement());
        }

        return {
            // Opens the entry script, once, when the tab first shows.
            start: function() {
                cm.refresh();
                // A tab whose group could not be listed shows its error
                // instead of a load that would fail the same way.
                if (name === null && errorBox.hasClass('d-none') && imported) {
                    load(entry);
                }
            }
        };
    }

    $(function() {
        var root = $('#postdownload-editor');
        if (!root.length || typeof CodeMirror === 'undefined') {
            return;
        }
        var editors = {};
        root.find('.tab-pane[data-root]').each(function() {
            var pane = $(this);
            editors[pane.data('root')] = makeEditor(pane);
        });
        // A hidden editor is measured as zero high, so it needs a refresh
        // when its tab shows. The first show also opens the entry script.
        root.find('[data-bs-toggle="tab"]').on('shown.bs.tab', function() {
            var target = $($(this).data('bs-target')).data('root');
            if (editors[target]) {
                editors[target].start();
            }
        });
        var active = root.find('.tab-pane.active').data('root');
        if (editors[active]) {
            editors[active].start();
        }
    });
})(jQuery);
