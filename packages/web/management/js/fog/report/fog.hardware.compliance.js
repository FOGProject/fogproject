(function () {
    'use strict';

    function setup() {
        const editor = document.querySelector('[data-compliance-editor]');
        if (!editor) {
            return;
        }
        const alternatives = editor.querySelector('[data-alternatives]');
        const alternativeTemplate = editor.querySelector('[data-alternative-template]');
        const ruleTemplate = editor.querySelector('[data-rule-template]');
        let nextAlternative = alternatives.children.length;
        let nextRule = 16;

        function limitOperators(row) {
            const metric = row.querySelector('select[name$="[metric]"]').value;
            const operator = row.querySelector('select[name$="[op]"]');
            const numeric = metric === 'fos_ram' || metric === 'agent_ram';
            Array.from(operator.options).forEach(function (option) {
                option.disabled = metric === 'link' ? option.value !== 'min'
                    : !numeric && (option.value === 'min' || option.value === 'max');
            });
            if (operator.selectedOptions[0].disabled) {
                operator.value = metric === 'link' ? 'min' : 'eq';
            }
        }

        function clone(template, alternative, rule) {
            const node = template.content.firstElementChild.cloneNode(true);
            node.querySelectorAll('[name]').forEach(function (field) {
                field.name = field.name.replace('ALT', alternative).replace('RULE', rule);
            });
            return node;
        }

        editor.querySelectorAll('[data-rule]').forEach(limitOperators);
        editor.addEventListener('change', function (event) {
            if (event.target.matches('select[name$="[metric]"]')) {
                limitOperators(event.target.closest('[data-rule]'));
            }
        });
        editor.addEventListener('click', function (event) {
            const button = event.target.closest('button');
            if (!button) {
                return;
            }
            const alternative = button.closest('[data-alternative]');
            if (button.matches('[data-add-alternative]') && alternatives.children.length < 8) {
                const index = String(nextAlternative++);
                const node = clone(alternativeTemplate, index, '0');
                node.dataset.alternative = index;
                alternatives.append(node);
                node.querySelector('input').focus();
            } else if (button.matches('[data-add-rule]')) {
                const rules = alternative.querySelector('[data-rules]');
                if (rules.children.length < 16) {
                    const row = clone(ruleTemplate, alternative.dataset.alternative, String(nextRule++));
                    limitOperators(row);
                    rules.append(row);
                    row.querySelector('select').focus();
                }
            } else if (button.matches('[data-remove-alternative]')) {
                alternative.remove();
                editor.querySelector('[data-add-alternative]').focus();
            } else if (button.matches('[data-remove-rule]')) {
                button.closest('[data-rule]').remove();
                alternative.querySelector('[data-add-rule]').focus();
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', setup);
    } else {
        setup();
    }
}());
