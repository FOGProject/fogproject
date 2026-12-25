/**
 * The iPXE menu script editor (#2260).
 *
 * Turns the params textarea into a CodeMirror editor with line numbers, and
 * checks the labels and gotos while the administrator types. The check runs
 * on the server (?node=ipxe&sub=checkscript), the same IpxeScriptCheck the
 * save runs, so the editor and the save never disagree.
 *
 * A panel under the editor lists each error and warning. A click on one
 * moves the cursor to its line. A duplicate label also links to the first
 * definition, and both lines are marked. Previous and Next step through the
 * list. The panel stays until the script is correct.
 *
 * A password check left in the script, with the menu password on, is
 * warned about. When it is new against the stored item, a box shows too:
 * the save is refused until the box is ticked (#2260).
 *
 * The textarea stays in the form and posts as before: every change is
 * copied back to it, because processForm() reads the form with FormData and
 * never fires the submit event CodeMirror listens for.
 *
 * Page.php loads this file and CodeMirror on the ipxe node only. Without
 * CodeMirror, ipxeScriptEditor() leaves the plain textarea and returns null.
 */
(function($) {
    // Wait this long after the last keystroke before the check runs.
    var CHECK_DELAY = 400,
        CHECK_URL = '../management/index.php?node=ipxe&sub=checkscript',
        // The line classes, per kind of problem.
        LINE_CLASS = {
            error: 'ipxe-line-error',
            first: 'ipxe-line-first',
            warning: 'ipxe-line-warning'
        };

    function format(text, value) {
        return String(text || '').replace('%d', value);
    }

    /**
     * Makes the editor on the first matched textarea.
     *
     * @return {Object|null} {recheck(), reset()} or null without CodeMirror
     */
    $.fn.ipxeScriptEditor = function() {
        var textarea = this.first();
        if (!textarea.length || typeof CodeMirror === 'undefined') {
            return null;
        }
        var form = textarea.closest('form'),
            i18n = textarea.data('i18n') || {},
            cm = CodeMirror.fromTextArea(textarea[0], {
                lineNumbers: true,
                readOnly: textarea.prop('readonly') || textarea.prop('disabled'),
                indentUnit: 4
            }),
            panel = $('<div class="ipxe-script-check mt-2" aria-live="polite"></div>'),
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
            list = $('<ul class="list-unstyled mb-0 ipxe-script-check-list"></ul>'),
            // The box that keeps a password check in the script on purpose.
            // It is in the form, so the save posts it; the server refuses
            // the save without it (#2260). Shown only with such a warning.
            // It is a confirmation, not a column of the entry, so it opts out
            // of the edit conflict declaration (#2748).
            keepBox = $('<input class="form-check-input" type="checkbox" name="keeplegacypassword" value="1" data-fog-no-field=""/>'),
            keep = $('<label class="form-check mt-1 mb-0 ipxe-script-check-keep"></label>')
                .append(keepBox, $('<span class="form-check-label"></span>').text(i18n.keepLegacy))
                .hide(),
            // The problems shown, in line order, and the one last moved to.
            problems = [],
            current = -1,
            // The marked line handles, so the marks can be removed.
            marked = [],
            timer = null,
            request = null,
            // Only the answer to the newest request is drawn.
            sequence = 0;

        head.append(summary, prevBtn, nextBtn);
        panel.append(head, list).insertAfter(cm.getWrapperElement());
        // The box is in a row of its own, after the script's row. The script's
        // row hides for a submenu and for WinPE media, and the save can still
        // ask for this box while it is hidden (WinPE media on an entry whose
        // script holds a password check).
        var scriptRow = textarea.closest('.row');
        if (scriptRow.length) {
            keep = $('<div class="row mb-3"><div class="col-sm-9 offset-sm-3"></div></div>')
                .children().append(keep.show()).end()
                .hide()
                .insertAfter(scriptRow);
        } else {
            panel.append(keep);
        }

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
        // Makes a problem the current one, so Previous and Next go on from
        // it, and moves to the given line (its own, unless a link says).
        function select(index, line) {
            if (!problems.length) {
                return;
            }
            current = (index + problems.length) % problems.length;
            list.children().removeClass('active')
                .eq(current).addClass('active');
            goTo(line || problems[current].line);
        }
        function lineLink(text, index, line) {
            return $('<a href="#" class="ipxe-script-check-line"></a>')
                .text(text)
                .on('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    select(index, line);
                });
        }
        // Copies text. navigator.clipboard needs a secure page, and a FOG
        // server is often reached over plain HTTP, so execCommand backs it.
        function copyText(text) {
            if (navigator.clipboard && window.isSecureContext) {
                return navigator.clipboard.writeText(text);
            }
            var temp = $('<textarea class="visually-hidden" readonly></textarea>')
                .val(text)
                .appendTo(document.body);
            temp[0].select();
            var ok = false;
            try {
                ok = document.execCommand('copy');
            } catch (e) {
                ok = false;
            }
            temp.remove();
            return ok ? $.Deferred().resolve().promise() : $.Deferred().reject().promise();
        }
        // The replacements a warning suggests (#2445), each with its label
        // and a Copy button. Never applied to the script: the
        // administrator pastes what fits.
        function fixList(fixes) {
            if (!fixes || !fixes.length) {
                return $();
            }
            var box = $('<div class="ipxe-script-check-fixes ms-4 mt-1"></div>');
            $.each(fixes, function(i, fix) {
                var copyBtn = $('<button type="button" class="btn btn-sm btn-outline-secondary ms-2"></button>')
                        .attr('title', i18n.copy)
                        .attr('aria-label', i18n.copy)
                        .append('<i class="fas fa-copy me-1"></i>', $('<span></span>').text(i18n.copy));
                copyBtn.on('click', function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    $.when(copyText(fix.text)).then(function() {
                        copyBtn.find('span').text(i18n.copied);
                    }, function() {
                        copyBtn.find('span').text(i18n.copyFailed);
                    }).always(function() {
                        setTimeout(function() {
                            copyBtn.find('span').text(i18n.copy);
                        }, 2000);
                    });
                });
                box.append(
                    $('<div class="d-flex align-items-center flex-wrap mb-1"></div>').append(
                        $('<span class="me-2 text-body-secondary"></span>')
                            .text(fix.kind === 'line' ? i18n.fixLine : i18n.fixAddress),
                        $('<code class="ipxe-script-check-fix"></code>').text(fix.text),
                        copyBtn
                    )
                );
            });
            return box;
        }
        function draw(result) {
            var errors = result.errors || [],
                warnings = result.warnings || [];
            unmark();
            list.empty();
            // The server says whether the save would ask: a password check
            // that is new against the stored item. Otherwise the box is
            // cleared, so a later one is a new decision.
            if (!result.confirm) {
                keepBox.prop('checked', false);
            }
            keep.toggle(!!result.confirm);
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
                    links = $('<span class="ms-2"></span>')
                        .append(lineLink(format(i18n.gotoLine, p.line), index, p.line));
                mark(p.line, isError ? LINE_CLASS.error : LINE_CLASS.warning);
                if (p.first) {
                    mark(p.first, LINE_CLASS.first);
                    links.append(' · ', lineLink(format(i18n.firstLine, p.first), index, p.first));
                }
                item.append(
                    $(isError
                        ? '<i class="fas fa-circle-xmark me-1"></i>'
                        : '<i class="fas fa-triangle-exclamation me-1"></i>'),
                    $('<span class="ipxe-script-check-message"></span>')
                        .text(p.fixes && p.fixes.length && p.brief ? p.brief : p.message),
                    links,
                    fixList(p.fixes)
                ).on('click', function() {
                    // A drag that selects the text, to copy it, is not a
                    // click on the problem: moving to the line would drop
                    // the selection (#2445).
                    var sel = window.getSelection ? window.getSelection() : null;
                    if (sel && !sel.isCollapsed && this.contains(sel.anchorNode)) {
                        return;
                    }
                    select(index);
                });
                list.append(item);
            });
        }
        function check() {
            var mine = ++sequence,
                data = {
                    params: cm.getValue(),
                    ownid: Common.id || 0,
                    ipxe: form.find('[name="ipxe"]').val() || '',
                    parentmenu: form.find('[name="parentmenu"]').val() || ''
                };
            // A submenu's params are never emitted, so the save shows it no
            // warnings; the check does the same. Sent as the form sends the
            // checkbox: present only when ticked.
            if (form.find('[name="submenu"]').is(':checked')) {
                data.submenu = 1;
            }
            // A new menu password turns on the warning for a password check
            // left in the script. Only the flag goes, never the password.
            if (form.find('[name="menupassword"]').val()) {
                data.newpassword = 1;
            }
            if (request) {
                request.abort();
            }
            request = $.ajax({
                type: 'POST',
                url: CHECK_URL,
                dataType: 'json',
                data: data,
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
                    list.empty();
                    problems = [];
                    // The save still runs its own check and may ask for the
                    // box, so the box must be reachable without this one.
                    keep.show();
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

        cm.on('change', function() {
            cm.save();
            schedule();
        });
        // The name and the parent decide which labels the menu already
        // defines around this item; the submenu box decides the warnings.
        form.find('[name="ipxe"], [name="parentmenu"], [name="submenu"]')
            .on('change', schedule);
        // The password field decides the legacy password warning (#2260).
        form.find('[name="menupassword"]').on('input', schedule);
        prevBtn.on('click', function() {
            select(current < 0 ? problems.length - 1 : current - 1);
        });
        nextBtn.on('click', function() {
            select(current + 1);
        });
        // The textarea could be resized; the editor keeps that.
        if (typeof ResizeObserver !== 'undefined') {
            new ResizeObserver(function() {
                cm.refresh();
            }).observe(cm.getWrapperElement());
        }
        // An editor in a hidden modal waits for reset() on show: the modal
        // reset changes the value, and the change runs the check. An editor
        // whose row a rule hides checks at once, for the keep box.
        if (!textarea.closest('.modal').not('.show').length) {
            check();
        }

        return {
            // Checks again now: a save can set or remove the stored menu
            // password, which decides the legacy password warning.
            recheck: schedule,
            // Takes the textarea's value again, after a form reset or a clear.
            reset: function() {
                cm.setValue(textarea.val());
                cm.clearHistory();
                cm.refresh();
            }
        };
    };
})(jQuery);
