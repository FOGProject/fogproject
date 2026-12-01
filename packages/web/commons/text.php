<?php
/**
 * This file holds the few $foglang entries that are not translations.
 *
 * It used to be a central translation table: one `$foglang['Key'] = _('...')`
 * line for each string, read back with `self::$foglang['Key']`. Gettext
 * already deduplicates identical msgids, so the table added nothing, and a
 * string built with sprintf() from fragments in it could not be translated as
 * a sentence. Core code now calls _() with the literal string where it is
 * used. Do not add new keys here.
 *
 * What is left, and why:
 *
 *  - The `Language` map holds the native display name of each language. It is
 *    data, not a translation, so it is never passed through _().
 *  - `Export`, `Import` and `PleaseSelect` stay for plugins built before the
 *    plugins stopped reading them. An installed plugin keeps reading
 *    `self::$foglang['Export']` (and the others) after a core update, so
 *    removing the keys would turn their labels into empty strings.
 *
 * FOGBase::$foglang is bound to this array and stays for the same reason.
 *
 * PHP version 7.4+
 *
 * @category Redirect
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
// Kept for plugins built before they stopped reading these keys.
$foglang['Export'] = _('Export');
$foglang['Import'] = _('Import');
$foglang['PleaseSelect'] = _('Please select an option');
// Language menu options.
$foglang['Language']['zh'] = '中文';
$foglang['Language']['en'] = 'English';
$foglang['Language']['es'] = 'Español';
$foglang['Language']['fr'] = 'Français';
$foglang['Language']['de'] = 'Deutsch';
$foglang['Language']['it'] = 'Italiano';
$foglang['Language']['pt'] = 'Português';
$foglang['Language']['eu'] = 'Euskal';
$foglang['Language']['ja'] = '日本語';
$foglang['Language']['pl'] = 'Polski';
