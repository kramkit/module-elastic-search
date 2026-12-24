define([
    'jquery',
    'Magento_Ui/js/modal/confirm'
], function ($, confirm) {
    'use strict';

    return function (config, element) {
        const studio = $(element);
        const editor = studio.find('.kk-studio-rule-form');
        const action = editor.find('[data-role="studio-action"]');
        const match = editor.find('[data-role="studio-match"]');

        function updateEditor() {
            const selectedAction = action.val();
            const anySearch = match.val() === 'all';
            const stopWord = selectedAction === 'stop';
            const phrase = editor.find('[data-role="studio-match-phrase"]');
            const value = editor.find('[data-role="studio-value"]');

            phrase.prop('hidden', anySearch)
                .find('input').prop('required', !anySearch).prop('disabled', anySearch);
            value.prop('hidden', stopWord)
                .find('textarea').prop('required', !stopWord).prop('disabled', stopWord);
            editor.find('[data-role="studio-stop-help"]').prop('hidden', !stopWord);
            editor.find('[data-role="studio-weight"]').prop('hidden', !['boost', 'bury', 'boost_filter', 'bury_filter'].includes(selectedAction));
            value.find('[data-action]').each(function () {
                this.hidden = !this.dataset.action.split(' ').includes(selectedAction);
            });
        }

        if (editor.length) {
            const actionValue = editor.find('#kk-studio-action-value')[0];

            action.add(match).on('change', updateEditor);
            editor.on('click', '[data-role="studio-condition-example"]', function () {
                const example = this.dataset.example;
                const start = actionValue.selectionStart;
                const end = actionValue.selectionEnd;
                if (actionValue.value.length - (end - start) + example.length <= actionValue.maxLength) {
                    actionValue.setRangeText(example, start, end, 'select');
                    actionValue.dispatchEvent(new Event('input', {bubbles: true}));
                }
                actionValue.focus();
            });

            updateEditor();
        }

        studio.on('click', '[data-role="studio-confirm"]', function () {
            const form = this.form;
            const message = $('<div>').text(this.dataset.confirm).html();
            const operation = this.dataset.operation;

            confirm({
                title: this.dataset.title,
                content: message,
                actions: {
                    confirm: function () {
                        $('<input>', {type: 'hidden', name: 'operation', value: operation}).appendTo(form);
                        form.submit();
                    }
                }
            });
        });
    };
});
