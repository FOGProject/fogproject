<?php
/**
 * The two actions of a stuck landing, as page subs (#2961).
 *
 * Confirm branch copy and Use primary copy decide which copy of an image
 * replication keeps. The risk is a route that a viewer reaches, or that a
 * GET runs. The rules pinned:
 *
 *  1. Both subs need image.edit on GET and on POST, the permission of the
 *     image save, through the real resolver. A viewer reaches neither.
 *  2. A GET never does the work: each sub has a base method that answers 405
 *     through _postOnly(), and the work sits in the Post method.
 *  3. Each Post method runs inside _generationSub(), which checks the
 *     signed-in user and the CSRF token, then the site scope of the image,
 *     then runs the work. Each writes one audit row.
 *  4. Each Post method calls its ImageSource method, which is a conditional
 *     UPDATE (image-source-db pins it), and answers 409 when it changed
 *     nothing.
 *
 * Usage: php tests/image-newest-copy-subs.test.php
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

use FOG\Auth\Authorization;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('image-newest-copy-subs');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
$page = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Pages/ImageManagement.php'
);

/**
 * The body of one method of the page, from its signature to the next
 * method's docblock.
 *
 * @param string $page The source.
 * @param string $name The method name.
 *
 * @return string
 */
function methodBody($page, $name)
{
    $start = strpos($page, 'function ' . $name . '(');
    if (false === $start) {
        return '';
    }
    $end = strpos($page, "\n    /**", $start);
    return substr($page, $start, false === $end ? null : $end - $start);
}

foreach (['confirmnewestcopy' => 'confirmLanding', 'useprimarycopy' => 'usePrimaryCopy'] as $sub => $work) {
    $t->check(
        "$sub needs image.edit on POST",
        'image.edit' === Authorization::resolvePagePermission('image', $sub, true)
    );
    $t->check(
        "$sub needs image.edit on GET too, so a viewer reaches nothing",
        'image.edit' === Authorization::resolvePagePermission('image', $sub, false)
    );
    $base = methodBody($page, $sub);
    $t->check(
        "$sub is a base method that answers 405 and does no work",
        false !== strpos($base, '$this->_postOnly(')
        && false === strpos($base, 'ImageSource::')
    );
    $post = methodBody($page, $sub . 'Post');
    $t->check(
        "{$sub}Post hands ImageSource::$work to the one shared action",
        false !== strpos($post, "[ImageSource::class, '$work']")
        && false !== strpos($post, '$this->_newestCopyAction(')
    );
}
$action = methodBody($page, '_newestCopyAction');
$t->check(
    'the shared action runs in _generationSub (auth, CSRF, scope)',
    false !== strpos($action, '$this->_generationSub(')
);
$t->check(
    'the shared action calls the ImageSource method, answers 409 when nothing changed, and records an audit row',
    false !== strpos($action, '$action($id, $group)')
    && false !== strpos($action, 'HTTP_CONFLICT')
    && false !== strpos($action, 'Audit::record(')
);

// 5. The actions are shown only to a user with image.edit. The page's
// answer is built under image.view, so the check sits where the answer and
// the modals are built, not only on the sub.
$answerSrc = methodBody($page, 'getImagePrimaryStoragegroups');
$t->check(
    "the page's answer carries `stuck` only for image.edit, and the badge text for every viewer",
    1 === preg_match(
        "/if \(null !== \\\$stuck && Authorization::can\('image\.edit'\)\) \{\s*\\\$answer\['stuck'\]/",
        $answerSrc
    )
    && false !== strpos($answerSrc, "_('Newest copy: %s (landing not confirmed)')")
);
$t->check(
    "the page's answer holds only `newest` and `stuck`",
    1 === preg_match("/\\\$answer = \[\s*'newest' => [^;]*\];/", $answerSrc)
    && 1 === substr_count($answerSrc, "\$answer['")
    && 1 === substr_count($answerSrc, 'json_encode(')
);
$modals = substr($page, (int)strpos($page, "// The two confirmations of a stuck landing"), 1100);
$t->check(
    'both confirmation modals are echoed only under image.edit',
    1 === preg_match(
        "/Authorization::can\('image\.edit'\)\) \{\s*echo \\\$this->_newestCopyModal\(\s*'image-newest-confirm-modal'.*'image-newest-primary-modal'/s",
        $modals
    )
);
$t->check(
    '_generationSub checks auth and CSRF first',
    1 === preg_match(
        '/function _generationSub\([^)]*\)\s*\{\s*self::checkAuthAndCSRF\(\);/',
        $page
    )
);

$t->finish();
