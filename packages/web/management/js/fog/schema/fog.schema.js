(function($) {
    var schemaUpdateForm = $('#schema-update-form'),
        schemaUpdateBtn = $('#schema-send'),
        dbrunningShow = $('.runningdb'),
        dbstoppedShow = $('#stoppeddb'),
        completedupdt = $('#completed');

    // Prevent the screen from refreshing when the form is submitted.
    schemaUpdateForm.on('submit', function(e) {
        e.preventDefault();
    });

    // When the install/update button is clicked, perform actions.
    schemaUpdateBtn.on('click', function(e) {
        e.preventDefault();
        schemaUpdateBtn.prop('disabled', true);
        schemaUpdateForm.processForm(function(err) {
            schemaUpdateBtn.prop('disabled', false);
            // Any error keeps the panels as they were; $.apiCall() already
            // showed the message. This used to return only for a status
            // above 499, so a 403, a 409 (another update is running), a 400
            // (a step failed) or a failed form check showed "completed"
            // (#2979).
            if (err) {
                return;
            }
            dbrunningShow.addClass('d-none');
            dbstoppedShow.addClass('d-none');
            completedupdt.removeClass('d-none');
        });
    });

    // Shows the "database is not running" panel, with the reason when the
    // server gave one.
    var showDbStopped = function(data) {
        dbrunningShow.addClass('d-none');
        dbstoppedShow.removeClass('d-none');
        var dberror = $('#dberror');
        if (data && data.error) {
            dberror.text($.apiErrorText(data)).removeClass('d-none');
        } else {
            dberror.text('').addClass('d-none');
        }
    };

    // Simply checks the database for status.
    // If it's up, it will present the form, it will not continuously check
    // status once an up status is detected.
    // If it's down, it will recheck every two seconds.
    var rundbcheck = function() {
        Pace.ignore(function() {
            // The next check is scheduled when this one finishes. It used to
            // be scheduled in beforeSend, which aborted any check still in
            // flight after 2 seconds. A database host that is slow to refuse
            // then never let an answer through, and the page stayed empty.
            var running = false;
            $.ajax({
                url: '../status/dbrunning.php',
                dataType: 'json',
                // A check that never answers still ends, so complete runs
                // and the next check is scheduled.
                timeout: 10000,
                success: function(data) {
                    running = !!(data && data.running);
                    if (running) {
                        dbrunningShow.removeClass('d-none');
                        dbstoppedShow.addClass('d-none');
                    } else {
                        showDbStopped(data);
                    }
                },
                // dbrunning.php answers HTTP 500 when the database is down,
                // so jQuery calls this handler, not success. Without it the
                // page showed neither the button nor this panel: an empty
                // card with nothing to click (forum topic 18345).
                error: function(xhr) {
                    showDbStopped(xhr.responseJSON);
                },
                complete: function() {
                    if (!running) {
                        setTimeout(rundbcheck, 2000);
                    }
                }
            });
        });
    };
    rundbcheck();
})(jQuery);
