/**
 * Boot PIN lifetime: turns "3 hours" or an exact expiry into minutes (#2638).
 *
 * The image Boot PIN tab (fog.image.edit.js) and the multicast PIN modal
 * (fog.task.list.js) both use it. The server still takes only `minutes` and
 * still enforces the maximum; this file only converts what a person picks.
 *
 * No jQuery and no DOM here, so tests/boot-pin-lifetime-calculator.test.sh
 * can require() it under plain node. Every date step uses the LOCAL getters
 * and setters: "1 month" means the same wall-clock time on the same date next
 * month in this computer's zone, and the UTC ones get that wrong across a DST
 * change or near midnight.
 *
 * Every text it returns comes from the caller (the PHP renders it with _()
 * into data- attributes), so no English literal lives here.
 */
(function (root, factory) {
    'use strict';
    if (typeof module === 'object' && module && module.exports) {
        module.exports = factory();
    } else {
        root.FogBootPinLifetime = factory();
    }
}(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    // Fixed units, in minutes. Months and years are calendar-based instead.
    // FOGPage::bootPinRequestFields() keeps the shortest length of each unit
    // to disable the ones longer than the maximum; keep the two in step.
    var FIXED = {minutes: 1, hours: 60, days: 1440, weeks: 10080},
        // Months to add per calendar unit.
        CALENDAR = {months: 1, years: 12};

    /**
     * Adds whole months, keeping the local time of day and clamping the day
     * to the target month's last day: Jan 31 + 1 month = Feb 28 (or 29).
     *
     * A fraction is dropped: setMonth() would truncate it anyway, and doing
     * it here says so.
     */
    function addMonths(now, months) {
        var d = new Date(now.getTime()),
            day = d.getDate(),
            last;
        // Day 1 first, so setMonth() cannot overflow Jan 31 into March.
        d.setDate(1);
        d.setMonth(d.getMonth() + Math.trunc(months));
        // Day 0 of the next month is the last day of this one.
        last = new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate();
        d.setDate(Math.min(day, last));
        return d;
    }

    /**
     * The lifetime a person picked, in minutes.
     *
     * @param {number|null} amount     The number typed; null or '' when empty.
     * @param {string}      unit       minutes, hours, days, weeks, months, years.
     * @param {Date|null}   expiresAt  An exact expiry; replaces amount and unit.
     * @param {Date}        now        The current time.
     * @param {number}      maxMinutes BootPin::maxMinutes().
     *
     * @return {{minutes: ?number, expires: ?Date, error: ?string}}
     *   minutes and expires are null when nothing was picked: the server then
     *   applies its default. error is null, 'past' (expiresAt is not after
     *   now), 'min' (under 1 minute) or 'max' (over maxMinutes).
     */
    function lifetime(amount, unit, expiresAt, now, maxMinutes) {
        var expires,
            minutes,
            error = null;
        if (expiresAt) {
            expires = new Date(expiresAt.getTime());
            if (!(expires.getTime() > now.getTime())) {
                return {minutes: null, expires: expires, error: 'past'};
            }
        } else if (null === amount || '' === amount) {
            return {minutes: null, expires: null, error: null};
        } else if (Object.prototype.hasOwnProperty.call(FIXED, unit)) {
            expires = new Date(now.getTime() + Number(amount) * FIXED[unit] * 60000);
        } else if (Object.prototype.hasOwnProperty.call(CALENDAR, unit)) {
            expires = addMonths(now, Number(amount) * CALENDAR[unit]);
        } else {
            return {minutes: null, expires: null, error: 'min'};
        }
        minutes = Math.ceil((expires.getTime() - now.getTime()) / 60000);
        if (isNaN(minutes)) {
            // Past the end of what a Date can hold: too long if positive.
            error = Number(amount) > 0 ? 'max' : 'min';
        } else if (minutes < 1) {
            error = 'min';
        } else if (minutes > maxMinutes) {
            error = 'max';
        }
        return {minutes: minutes, expires: expires, error: error};
    }

    /**
     * A datetime-local value ("2026-12-11T14:05") as a local Date, or null
     * when it is empty or not that shape.
     */
    function parseLocal(value) {
        var m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?/.exec(
            String(value || '')
        );
        if (!m) {
            return null;
        }
        return new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +(m[6] || 0));
    }

    function pad(n) {
        return (n < 10 ? '0' : '') + n;
    }

    /**
     * A Date as local date and short time, in the viewer's date and time
     * format. This is display text in a preview sentence, never an input, so
     * it follows the page shell's date format and hour cycle (#3154).
     */
    function formatLocal(d) {
        // No document under the node test that loads this file: the plain
        // 24-hour ISO form is the fallback.
        var root = 'undefined' !== typeof document ? document.documentElement : null,
            dateFormat = (root && root.getAttribute('data-fog-date-format')) || 'YYYY-MM-DD',
            twelve = !!root && 'h12' === root.getAttribute('data-fog-hour-cycle'),
            hours = d.getHours(),
            time;
        if (twelve) {
            time = (hours % 12 || 12) + ':' + pad(d.getMinutes())
                + (hours < 12 ? ' AM' : ' PM');
        } else {
            time = pad(hours) + ':' + pad(d.getMinutes());
        }
        return dateFormat
            .replace('YYYY', d.getFullYear())
            .replace('MM', pad(d.getMonth() + 1))
            .replace('DD', pad(d.getDate())) + ' ' + time;
    }

    /**
     * Replaces %1$s, %2$s, ... with args[0], args[1], ...
     */
    function sprintf(template, args) {
        return String(template).replace(/%(\d+)\$s/g, function (all, n) {
            return String(args[n - 1]);
        });
    }

    /**
     * The preview line for one lifetime() result.
     *
     * @param {Object} result lifetime()'s answer.
     * @param {Object} texts  The form's data- attributes: preview (with %1$s
     *                        minutes, %2$s hours, %3$s date), minutesText
     *                        and hoursText (each with %1$s, the number),
     *                        defaultText, errorPast, errorMin, errorMax.
     *
     * @return {{text: string, error: boolean}}
     */
    function describe(result, texts) {
        var errors = {past: texts.errorPast, min: texts.errorMin, max: texts.errorMax};
        if (result.error) {
            return {text: String(errors[result.error]), error: true};
        }
        if (null === result.minutes) {
            return {text: String(texts.defaultText), error: false};
        }
        return {
            text: sprintf(texts.preview, [
                sprintf(texts.minutesText, [result.minutes]),
                // Hours to one decimal place: 90 -> 1.5, 2880 -> 48.
                sprintf(texts.hoursText, [Math.round(result.minutes / 6) / 10]),
                formatLocal(result.expires)
            ]),
            error: false
        };
    }

    return {
        lifetime: lifetime,
        parseLocal: parseLocal,
        describe: describe,
        // The image PIN's Unattended deploy warning names the expiry in
        // the same format, and fills its text the same way, as the
        // preview (#2639).
        formatLocal: formatLocal,
        sprintf: sprintf
    };
}));
