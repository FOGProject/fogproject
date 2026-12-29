<?php
/**
 * The commit a source archive was made from, and its Unix time.
 *
 * git archive replaces the two placeholders (export-subst in .gitattributes).
 * In a checkout they stay as they are, and VersionLabel::build() reads them as
 * "unknown". src/Base/System.php loads this file only without commit.php.
 */

define('FOG_COMMIT', '$Format:%H$');
define('FOG_COMMIT_TIME', '$Format:%ct$');
