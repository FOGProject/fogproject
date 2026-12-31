/* global $, Common */
$(function() {
    var page = $('#waiting-room'),
        options = $('#waiting-room-deploy-options');
    if (!page.length) {
        return;
    }

    page.on('submit', '.waiting-room-action', function(event) {
        event.preventDefault();
        $(this).processForm(function(error) {
            if (!error) {
                window.location.reload();
            }
        });
    });

    page.on('click', '.waiting-room-deploy', function() {
        var queue = $(this).closest('.waiting-room-queue'),
            hosts = queue.find('input[name="host"]:checked').map(function() {
                return this.value;
            }).get(),
            names = queue.find('input[name="host"]:checked').map(function() {
                return $(this).closest('tr').find('.waiting-host-name').text();
            }).get(),
            type = this.value;
        if (!hosts.length || (type === '8' && hosts.length < 2)) {
            options.empty().text(queue.attr('data-selection-hint'));
            return;
        }

        $.getJSON('../management/index.php?node=host&sub=deployMulti', {
            type: type,
            count: hosts.length,
            hosts: hosts.slice(0, 200),
            waitingRoom: queue.attr('data-room')
        }).done(function(reply) {
            var form, clearSplit, send;
            options.empty().append($('<p>').text(names.join(', ')), $.parseHTML(reply.msg));
            form = options.find('form');
            $.bindMulticastGeneration(form);
            Common.iCheck('#waiting-room-deploy-options input');
            hosts.forEach(function(id) {
                $('<input>', {type: 'hidden', name: 'hosts[]', value: id}).appendTo(form);
            });
            $('<button>', {
                type: 'submit',
                'class': 'btn btn-primary',
                text: options.attr('data-confirm')
            }).appendTo(form);
            clearSplit = function() {
                form.find('input[name="splitByStorageGroup"]').remove();
                $.clearSpeedSplitAnswer(form);
            };
            send = function() {
                if (!form[0].reportValidity()) {
                    return;
                }
                form.processForm(function(error) {
                    if (!error) {
                        window.location.reload();
                    } else if ($.groupTaskSplit(error, function() {
                        clearSplit();
                        $('<input>', {type: 'hidden', name: 'splitByStorageGroup', value: '1'}).appendTo(form);
                        send();
                    }, clearSplit)) {
                        return;
                    } else if (!$.groupTaskSpeedSplit(error, function(choice, ids) {
                        $.setSpeedSplitAnswer(form, choice, ids);
                        send();
                    }, clearSplit)) {
                        clearSplit();
                    }
                });
            };
            form.on('submit', function(event) {
                event.preventDefault();
                clearSplit();
                send();
            });
        }).fail(function(request) {
            options.empty().text($.apiErrorText(request.responseJSON || {}) || request.statusText);
        });
    });
});
