<?php
/**
 * The role and user group Site Grants tabs mark a granted site as
 * associated (#2556).
 *
 * getItemsList() selects the association column as
 *
 *     IF(`<owner column>` = '<owner id>', 'associated', 'dissociated')
 *         AS `<owner>Assoc`
 *
 * and both names broke on RoleManagement::getSitesList() and
 * UserGroupManagement::getSitesList():
 *
 * - The owner column is looked up as `<owner>ID` in the join table's
 *   fields. SiteRoleGrant names it `grantroleID` and SiteUserGroupGrant
 *   `grantusergroupID`, so the lookup missed and fell back to the grant
 *   row's own primary key. That compared a grant id with an owner id.
 * - Each page asked for the alias `siteAssoc`. A Role owner emits
 *   `roleAssoc` and a UserGroup owner `usergroupAssoc`, so the column read
 *   a key no row carries and every row came back with association "".
 *
 * Display only: neither name takes part in which sites an owner grants.
 *
 * Section 1 runs getItemsList()'s own owner-column lookup, cut from the
 * source, against the join table's real field map. Section 2 reads the
 * page's alias. Neither needs a boot or a database.
 *
 * Usage: php tests/role-site-grants-association.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$src = $root . '/packages/web/src';
$failures = [];

/**
 * Read a file, or stop.
 *
 * @param string $path absolute path
 *
 * @return string
 */
function rsgRead($path)
{
    $text = file_get_contents($path);
    if (false === $text) {
        fwrite(STDERR, "FAIL: cannot read $path\n");
        exit(1);
    }
    return $text;
}

/**
 * The block that opens at $from, through its matching close brace.
 *
 * @param string $text source text
 * @param int    $from offset of a `{`
 *
 * @return string the inside of the block
 */
function rsgBlock($text, $from)
{
    $depth = 0;
    for ($i = $from, $n = strlen($text); $i < $n; $i++) {
        if ('{' === $text[$i]) {
            $depth++;
        } elseif ('}' === $text[$i] && 0 === --$depth) {
            return substr($text, $from + 1, $i - $from - 1);
        }
    }
    fwrite(STDERR, "FAIL: unbalanced block at offset $from\n");
    exit(1);
}

/**
 * A model's $databaseFields, read from its source.
 *
 * @param string $file model source path
 *
 * @return array friendly name => column
 */
function rsgFields($file)
{
    $text = rsgRead($file);
    if (!preg_match('#\$databaseFields = \[(.*?)\];#s', $text, $m)) {
        fwrite(STDERR, "FAIL: no \$databaseFields in $file\n");
        exit(1);
    }
    preg_match_all("#'([^']+)'\s*=>\s*'([^']+)'#", $m[1], $pairs);
    return array_combine($pairs[1], $pairs[2]);
}

/*
 * 1. getItemsList() finds the owner column of a grant table.
 *
 * The lookup is the body of the first `if ($secondary) {` after
 * `$secondRID = '';`. It reads $secvars and $itemassocID and sets
 * $secondRID, so it runs here unchanged.
 */
$ctl = rsgRead($src . '/Base/FOGController.php');
$anchor = strpos($ctl, "\$secondRID = '';");
$open = false === $anchor
    ? false
    : strpos($ctl, 'if ($secondary) {', $anchor);
if (false === $open) {
    fwrite(STDERR, "FAIL: cannot find the owner-column lookup in getItemsList()\n");
    exit(1);
}
$lookup = rsgBlock($ctl, strpos($ctl, '{', $open));
$resolve = function ($secvars, $itemassocID) use ($lookup) {
    // $secondRID lives inside the eval'd code, so static analysis does not
    // narrow it to its '' seed.
    return eval("\$secondRID = '';\n" . $lookup . "\nreturn \$secondRID;");
};

$srg = rsgFields($src . '/Items/SiteRoleGrant.php');
$sugg = rsgFields($src . '/Items/SiteUserGroupGrant.php');
$cases = [
    // The bug: each owner lists sites through its own grant table.
    'Role owner, siteRoleGrants' => [$srg, 'roleID', 'srgRoleID'],
    'UserGroup owner, siteUserGroupGrants' => [
        $sugg,
        'usergroupID',
        'suggGroupID'
    ],
    // The other end, already right, must stay right.
    'Site owner, siteRoleGrants' => [$srg, 'siteID', 'srgSiteID'],
];
foreach ($cases as $label => $case) {
    list($fields, $ownerID, $want) = $case;
    $got = $resolve($fields, $ownerID);
    if ($got !== $want) {
        $failures[] = "$label: IF() compares `$got`, want `$want`";
    }
}

/*
 * 2. Each getSitesList() reads the alias getItemsList() emits.
 *
 * getItemsList() names it strtolower(shortName(owner)) . 'Assoc'. The owner
 * of RoleManagement is Role; of UserGroupManagement, UserGroup.
 */
$pages = [
    'RoleManagement' => 'roleAssoc',
    'UserGroupManagement' => 'usergroupAssoc'
];
foreach ($pages as $class => $want) {
    $page = rsgRead($src . '/Pages/' . $class . '.php');
    $at = strpos($page, 'function getSitesList(');
    if (false === $at) {
        fwrite(STDERR, "FAIL: cannot find $class::getSitesList()\n");
        exit(1);
    }
    $body = rsgBlock($page, strpos($page, '{', $at));
    if (!preg_match("#'db' => '([A-Za-z]+Assoc)'#", $body, $m)) {
        $failures[] = "$class::getSitesList() declares no association column";
    } elseif ($want !== $m[1]) {
        $failures[] = "$class::getSitesList() reads `{$m[1]}`; its owner emits `$want`";
    }
}

if ($failures) {
    fwrite(STDERR, 'FAIL (' . count($failures) . "):\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok  role and user group Site Grants tabs read the owner column and alias\n";
exit(0);
