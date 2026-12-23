/**
 * Conditional form fields: show and require a field by the value of another
 * field (#3385).
 *
 * A field declares its rules in data-show-when and data-require-when. PHP
 * writes both with FOGPageRender::fieldWhen(); never write the JSON by hand.
 * docs/development/conditional-fields.md describes the rules.
 *
 *   data-show-when='{"engine":["wim"]}'
 *
 * Each key is the id of a controller, each list its accepted values. All the
 * keys must match. A hidden field keeps its value and still posts it: this
 * script never clears a field.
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

    /**
     * Do the controller values satisfy the rules?
     *
     * @param {Object} rules  controller id -> list of accepted values
     * @param {Object} values controller id -> value (a list for a
     *                        multiple select)
     *
     * @return {boolean}
     */
    function evaluate(rules, values) {
        return Object.keys(rules).every(function (id) {
            var accepted = rules[id].map(String);
            return [].concat(values[id]).some(function (value) {
                return value !== null && value !== undefined
                    && accepted.indexOf(String(value)) !== -1;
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
    var FIELDS = '[data-show-when], [data-require-when]';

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
            found = Object.keys(rules).every(function (id) {
                var el = controller(field, id);
                if (el) {
                    values[id] = FogConditionalFields.controllerValue(el);
                }
                return !!el;
            });
            return found ? FogConditionalFields.evaluate(rules, values) : otherwise;
        } catch (e) {
            console.error(attribute + ' on #' + field.id + ' is not a valid rule: ' + json);
            return otherwise;
        }
    }

    function apply() {
        $(FIELDS).each(function () {
            var field = $(this),
                shown = holds(this, 'data-show-when', true),
                required = field.data('fogRequired');
            // What the page itself said, before this script changed it.
            if (required === undefined) {
                required = field.prop('required');
                field.data('fogRequired', required);
            }
            if (this.hasAttribute('data-show-when')) {
                // One row of FOGPage::formFields() is one form group.
                field.closest('.row').toggleClass('d-none', !shown);
            }
            field.prop(
                'required',
                shown && (required || holds(this, 'data-require-when', false))
            );
        });
    }

    // Delegated: forms arrive by AJAX and in modals.
    $(document).on('change', apply);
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
