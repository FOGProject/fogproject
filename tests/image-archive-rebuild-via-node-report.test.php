<?php
/**
 * The archive and restore passes of tests/image-archive-rebuild.test.php, run
 * as a storage node (#2974, ADR 0059): every database write goes through
 * ApiArchiveWrites, signed with an enrolled key, to the real
 * NodeReportEndpoint in this process, and from there to DbArchiveWrites.
 * The same checks must hold as on the main server.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/image-archive-rebuild-via-node-report.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

putenv('FOG_ARCHIVE_VIA_API=1');
require __DIR__ . '/image-archive-rebuild.test.php';
