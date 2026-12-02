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
 * Page.php loads this file, CodeMirror and its shell mode on the node only.
 * A user without postdownload.edit gets a read-only editor and no buttons.
 */
(function($) {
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
            errorBox = pane.find('.postdownload-error'),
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
        groupSel.on('change', function() {
            var wanted = String(groupSel.val());
            if (wanted === groupNow) {
                return;
            }
            confirmDiscard(function() {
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
                        list.empty();
                        $.each(res.files || [], function(i, file) {
                            addItem(file);
                        });
                        name = null;
                        hash = '';
                        cm.setValue('');
                        cm.clearHistory();
                        cm.markClean();
                        showCurrent();
                        load(entry);
                    },
                    error: function(jqXHR) {
                        groupSel.val(groupNow);
                        $.notifyFromAPI(jqXHR.responseJSON, jqXHR);
                    }
                });
            });
            // The confirm was declined: keep the open group selected.
            if (isDirty()) {
                groupSel.val(groupNow);
            }
        });

        cm.on('change', function() {
            cm.save();
            schedule();
            showCurrent();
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
                        // The file changed on the server since it was opened.
                        if (err.status === 409) {
                            bootbox.confirm(i18n.conflict, function(ok) {
                                if (ok) {
                                    load(saving);
                                }
                            });
                        }
                        return;
                    }
                    hash = data.hash;
                    cm.markClean();
                    showCurrent();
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
            bootbox.confirm(
                i18n.confirmDelete.replace('%s', function() {
                    return doomed;
                }),
                function(ok) {
                    if (!ok) {
                        return;
                    }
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
                }
            );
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
                if (name === null && errorBox.hasClass('d-none')) {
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
