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

    // The controller of a field: in the field's own form first, then in the
    // document. A create form fetched into a modal has its ids prefixed
    // (wireCreateModal() in fog.common.js), and the form carries the prefix.
    function controller(field, id) {
        var form = $(field).closest('form'),
            realId = (form.attr('data-id-prefix') || '') + id;
        return form.find('#' + $.escapeSelector(realId))[0]
            || document.getElementById(realId);
    }

    // Does the rule in this attribute hold? otherwise is the answer when the
    // field has no such rule, or when a controller is not on the page: a
    // plugin can remove a field, and that must not hide or require another.
    // A rule that cannot be read gets the same answer, and a console line, so
    // that it does not stop the other fields of the page.
    function holds(field, attribute, otherwise) {
        var json = field.getAttribute(attribute),
            values = {},
            rules,
            found;
        if (!json) {
            return otherwise;
        }
        try {
            rules = JSON.parse(json);
            found = [].concat(rules).every(function (set) {
                return Object.keys(set).every(function (id) {
                    var el = controller(field, id);
                    if (el) {
                        values[id] = FogConditionalFields.controllerValue(el);
                    }
                    return !!el;
                });
            });
            return found ? FogConditionalFields.evaluate(rules, values) : otherwise;
        } catch (e) {
            console.error(attribute + ' on #' + field.id + ' is not a valid rule: ' + json);
            return otherwise;
        }
    }

    // Does the rule hold on the element and on each section around it?
    function holdsUp(element, attribute) {
        for (; element && element.getAttribute; element = element.parentNode) {
            if (!holds(element, attribute, true)) {
                return false;
            }
        }
        return true;
    }

    // Disables a control while its enable rule does not hold, and gives back
    // the page's own disabled state when it does. While a submit has the form
    // locked (setContainerDisable), the answer goes into the lock's record.
    function enable(field, enabled) {
        var locked = field.data('fogLockDepth') > 0,
            own = field.data('fogDisabled');
        if (own === undefined) {
            own = !!(locked ? field.data('fogPriorDisabled') : field.prop('disabled'));
            field.data('fogDisabled', own);
        }
        if (locked) {
            field.data('fogPriorDisabled', own || !enabled);
        } else if (field.prop('disabled') !== (own || !enabled)) {
            field.prop('disabled', own || !enabled);
        }
    }

    function apply() {
        var fields = $(FIELDS),
            controls = fields.filter(function () {
                return CONTROL.test(this.tagName);
            }),
            sections = fields.not(controls);
        fields.filter('[data-show-when]').each(function () {
            // One row of FOGPage::formFields() is one form group. Any other
            // element is a section, and hides by itself.
            var target = CONTROL.test(this.tagName) ? $(this).closest('.row') : $(this);
            target.toggleClass('d-none', !holds(this, 'data-show-when', true));
        });
        controls.add(sections.find(':input')).each(function () {
            var field = $(this),
                required = field.data('fogRequired');
            // What the page itself said, before this script changed it.
            if (required === undefined) {
                required = field.prop('required');
                field.data('fogRequired', required);
            }
            field.prop(
                'required',
                holdsUp(this, 'data-show-when')
                    && (required || holds(this, 'data-require-when', false))
            );
            if (field.closest('[data-enable-when]').length) {
                enable(field, holdsUp(this, 'data-enable-when'));
            }
        });
    }
    // For a script that must have the rules applied at once, and for tests.
    FogConditionalFields.apply = apply;

    // Delegated: forms arrive by AJAX and in modals. 'input' follows a text or
    // a date controller while it is typed.
    $(document).on('change input', apply);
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
            if (document.querySelector(FIELDS)) {
                apply();
            }
        }).observe(document.body, {childList: true, subtree: true});
    });
}(typeof jQuery !== 'undefined' ? jQuery : null));
