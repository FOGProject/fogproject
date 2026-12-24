/**
 * Conditional form fields: show and require a field by the value of another
 * field (#3385).
 *
 * A field declares its rules in data-show-when, data-require-when and
 * data-enable-when. PHP writes them with FOGPageRender::fieldWhen(); never
 * write the JSON by hand. docs/development/conditional-fields.md describes the
 * rules.
 *
 *   data-show-when='{"engine":["wim"]}'
 *
 * Each key is the id of a controller, each list its accepted values. All the
 * keys must match. A hidden field keeps its value and still posts it: this
 * script never clears a field. A disabled field does not post.
 *
 * evaluate() and controllerValue() use no jQuery and no document, so
 * tests/conditional-fields-js.test.sh can require() them under plain node.
 */
(function (root, factory) {
    'use strict';
    if (typeof module === 'object' && module && module.exports) {
        module.exports = factory();
    } else {
        root.FogConditionalFields = factory();
    }
}(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    // Does one controller's value meet its condition? A multiple select
    // matches when one selected option does; with none selected it is ''.
    function meets(condition, value) {
        var values = [].concat(value);
        if (Array.isArray(value) && !value.length) {
            values = [''];
        }
        return values.some(function (one) {
            if (one === null || one === undefined) {
                return false;
            }
            one = String(one);
            if (Array.isArray(condition)) {
                return condition.map(String).indexOf(one) !== -1;
            }
            if (condition.not) {
                return condition.not.map(String).indexOf(one) === -1;
            }
            if (condition.min !== undefined) {
                return one.trim() !== '' && Number(one) >= condition.min;
            }
            throw new Error('Unknown condition');
        });
    }

    /**
     * Do the controller values satisfy the rules?
     *
     * @param {Object|Object[]} rules  controller id -> list of accepted values,
     *                                 {not: list} or {min: number}. A list of
     *                                 such sets means that any one may match
     * @param {Object}          values controller id -> value (a list for a
     *                                 multiple select)
     *
     * @return {boolean}
     */
    function evaluate(rules, values) {
        return [].concat(rules).some(function (set) {
            return Object.keys(set).every(function (id) {
                return meets(set[id], values[id]);
            });
        });
    }

    /**
     * The value of a controller element.
     *
     * A checkbox or a radio button is 'checked' or 'unchecked'. Another form
     * control is its form value. Any other element is its data-value: a
     * read-only controller, such as the engine on Image edit.
     *
     * @param {Element} el the controller
     *
     * @return {string|string[]|null}
     */
    function controllerValue(el) {
        if (!/^(?:input|select|textarea)$/i.test(el.tagName)) {
            return el.getAttribute('data-value');
        }
        if (el.type === 'checkbox' || el.type === 'radio') {
            return el.checked ? 'checked' : 'unchecked';
        }
        if (el.multiple && el.options) {
            return Array.prototype.filter.call(el.options, function (option) {
                return option.selected;
            }).map(function (option) {
                return option.value;
            });
        }
        return el.value;
    }

    return {evaluate: evaluate, controllerValue: controllerValue};
}));

// The page half. Absent under node, which has no jQuery.
(function ($) {
    'use strict';
    if (!$) {
        return;
    }
    var FIELDS = '[data-show-when], [data-require-when], [data-enable-when]',
        CONTROL = /^(?:input|select|textarea|button)$/i;

    // Each element's rules, parsed once: element -> attribute -> {json, sets}.
    // A changed attribute is parsed again. sets is null for a rule that cannot
    // be read.
    var parsed = new WeakMap(),
        // What one pass has already looked up: the controller values by form,
        // and each element's answers. A pass changes no value, so they hold.
        forms,
        answers,
        // The pass that is waiting for the next animation frame, 0 for none.
        frame = 0,
        nextFrame = window.requestAnimationFrame
            || function (run) { return window.setTimeout(run, 16); },
        dropFrame = window.requestAnimationFrame
            ? window.cancelAnimationFrame : window.clearTimeout;

    function report(element, attribute, json) {
        console.error(attribute + ' on #' + element.id + ' is not a valid rule: ' + json);
    }

    function ruleOf(element, attribute) {
        var json = element.getAttribute(attribute),
            all,
            entry;
        if (!json) {
            return null;
        }
        all = parsed.get(element);
        if (!all) {
            all = {};
            parsed.set(element, all);
        }
        entry = all[attribute];
        if (!entry || entry.json !== json) {
            entry = all[attribute] = {json: json, sets: null};
            try {
                entry.sets = [].concat(JSON.parse(json));
            } catch (e) {
                report(element, attribute, json);
            }
        }
        return entry;
    }

    // The value of a field's controller: in the field's own form first, then
    // in the document. A create form fetched into a modal has its ids prefixed
    // (wireCreateModal() in fog.common.js), and the form carries the prefix.
    // undefined when the controller is not on the page.
    function valueFor(field, id) {
        var form = field.closest('form') || document,
            values = forms.get(form),
            realId,
            el;
        if (!values) {
            values = {};
            forms.set(form, values);
        }
        if (!(id in values)) {
            realId = ((form !== document && form.getAttribute('data-id-prefix')) || '') + id;
            el = (form !== document && $(form).find('#' + $.escapeSelector(realId))[0])
                || document.getElementById(realId);
            values[id] = el ? FogConditionalFields.controllerValue(el) : undefined;
        }
        return values[id];
    }

    // Does the rule in this attribute hold? otherwise is the answer when the
    // field has no such rule, or when a controller is not on the page: a
    // plugin can remove a field, and that must not hide or require another.
    // A rule that cannot be read gets the same answer, and a console line, so
    // that it does not stop the other fields of the page.
    function holds(field, attribute, otherwise) {
        var rule = ruleOf(field, attribute),
            values = {},
            found;
        if (!rule || !rule.sets) {
            return otherwise;
        }
        try {
            found = rule.sets.every(function (set) {
                return Object.keys(set).every(function (id) {
                    values[id] = valueFor(field, id);
                    return values[id] !== undefined;
                });
            });
            return found ? FogConditionalFields.evaluate(rule.sets, values) : otherwise;
        } catch (e) {
            report(field, attribute, rule.json);
            rule.sets = null;
            return otherwise;
        }
    }

    // Does the rule hold on the element and on each section around it?
    function holdsUp(element, attribute) {
        var known, answer;
        if (!element || !element.getAttribute) {
            return true;
        }
        known = answers.get(element);
        if (!known) {
            known = {};
            answers.set(element, known);
        }
        answer = known[attribute];
        if (answer === undefined) {
            answer = known[attribute] = holds(element, attribute, true)
                && holdsUp(element.parentNode, attribute);
        }
        return answer;
    }

    // The page, or a plugin, owns a control's state until this script changes
    // it. The record keeps what the page said (own) and what this script wrote
    // last (wrote). A control that differs from wrote was set by somebody else
    // since, so that is the page's state now.
    function record(field, key, current) {
        var state = field.data(key);
        if (!state) {
            state = {};
            field.data(key, state);
        }
        if (state.wrote !== current) {
            state.own = current;
        }
        return state;
    }

    function setRequired(field, shown) {
        var state = record(field, 'fogRequired', !!field.prop('required'));
        state.wrote = shown && (state.own || holds(field[0], 'data-require-when', false));
        field.prop('required', state.wrote);
    }

    // Disables a control while its enable rule does not hold, and gives back
    // the page's own disabled state when it does. While a submit has the form
    // locked (setContainerDisable), the answer goes into the lock's record.
    function setEnabled(field, enabled) {
        var locked = field.data('fogLockDepth') > 0,
            current = !!(locked ? field.data('fogPriorDisabled') : field.prop('disabled')),
            state = record(field, 'fogDisabled', current);
        state.wrote = state.own || !enabled;
        if (locked) {
            field.data('fogPriorDisabled', state.wrote);
        } else if (current !== state.wrote) {
            field.prop('disabled', state.wrote);
        }
    }

    // One pass over every field of the page, at once. A pass that was waiting
    // is done by this one.
    function apply() {
        var fields, controls, sections;
        if (frame) {
            dropFrame.call(window, frame);
            frame = 0;
        }
        fields = $(FIELDS);
        if (!fields.length) {
            return;
        }
        forms = new Map();
        answers = new Map();
        controls = fields.filter(function () {
            return CONTROL.test(this.tagName);
        });
        sections = fields.not(controls);
        fields.filter('[data-show-when]').each(function () {
            // One row of FOGPage::formFields() is one form group. Any other
            // element is a section, and hides by itself.
            var target = CONTROL.test(this.tagName) ? $(this).closest('.row') : $(this);
            target.toggleClass('d-none', !holds(this, 'data-show-when', true));
        });
        controls.add(sections.find(':input')).each(function () {
            var field = $(this);
            setRequired(field, holdsUp(this, 'data-show-when'));
            if (this.closest('[data-enable-when]')) {
                setEnabled(field, holdsUp(this, 'data-enable-when'));
            }
        });
    }
    // For events that come in bursts: one pass at the next frame.
    function schedule() {
        if (!frame) {
            frame = nextFrame.call(window, function () {
                frame = 0;
                apply();
            });
        }
    }
    // Runs a waiting pass now, so that what reads the form sees its end state.
    function flush() {
        if (frame) {
            apply();
        }
    }
    // For a script that must have the rules applied at once, or must read a
    // form's end state.
    FogConditionalFields.apply = apply;
    FogConditionalFields.flush = flush;

    // Delegated: forms arrive by AJAX and in modals. 'input' follows a text or
    // a date controller while it is typed.
    $(document).on('input', schedule).on('change', apply);
    // Before anything reads the form. Capture, so no handler of the page runs
    // first.
    ['submit', 'click', 'keydown'].forEach(function (type) {
        document.addEventListener(type, flush, true);
    });
    // A reset fires no change, and fires before the fields take their old
    // values.
    $(document).on('reset', function () {
        setTimeout(apply, 0);
    });
    $(function () {
        apply();
        // A form that arrives later fires no event of its own: an AJAX page
        // load, a create modal, a tab a plugin fills. apply() adds no node,
        // so it cannot trigger itself.
        new MutationObserver(function () {
            if (!frame && document.querySelector(FIELDS)) {
                schedule();
            }
        }).observe(document.body, {childList: true, subtree: true});
    });
}(typeof jQuery !== 'undefined' ? jQuery : null));
