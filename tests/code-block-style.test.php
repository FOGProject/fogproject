<?php
/**
 * A block of code looks like a block, on every page and in both themes (#4295).
 *
 * The look is one rule for a <pre> that holds a <code>. So a command that is
 * only a <pre> does not get it. FOGPageRender::codeBlock() makes each block, and
 * code-blocks-have-copy.test.sh refuses one that a page writes by hand.
 *
 * As in card-gap.test.php, this pins the pair: the SCSS is the source, the
 * .min.css is what a browser loads, and nothing compiles one from the other.
 *
 * Usage: php tests/code-block-style.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('code-block-style');

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$scss = (string)file_get_contents($web . '/management/css/fog-default-ui.scss');
$min = (string)file_get_contents($web . '/management/css/fog-default-ui.min.css');

// The declarations of the compiled rule with exactly this selector.
$rule = static function (string $selector) use ($min): array {
    preg_match('#(?<=\})' . preg_quote($selector, '#') . '\{([^{}]*)\}#', $min, $m);
    return explode(';', $m[1] ?? '');
};
$block = 'pre:not(.microlight):has(>code)';

// The whole rule, so that the next build of the CSS cannot lose a part of it.
$t->check(
    'the SCSS has the rule of the block, with the rule of its code in it',
    false !== strpos(
        (string)preg_replace('#\s+#', ' ', $scss),
        'pre:not(.microlight):has(> code) { padding: .75rem 1rem;'
        . ' background-color: var(--fog-bg, var(--bs-tertiary-bg));'
        . ' border: 1px solid var(--bs-border-color); border-radius: .375rem;'
        . ' > code { padding: 0; background-color: transparent; color: inherit; } }'
    )
);
foreach ([
    'padding:.75rem 1rem',
    'background-color:var(--fog-bg, var(--bs-tertiary-bg))',
    'border:1px solid var(--bs-border-color)',
    'border-radius:.375rem'
] as $declaration) {
    $t->check(
        "the block has $declaration",
        in_array($declaration, $rule($block), true)
    );
}

$code = $rule($block . '>code');
foreach (['padding:0', 'color:inherit'] as $declaration) {
    $t->check(
        "the code in the block has $declaration",
        in_array($declaration, $code, true)
    );
}
$t->check(
    'the code in the block has no background',
    // Dart Sass can write transparent as rgba(0,0,0,0).
    (bool)array_intersect(
        ['background-color:transparent', 'background-color:rgba(0,0,0,0)'],
        $code
    )
);
$t->check(
    'inline code in the dark theme is as before',
    false !== strpos(
        $min,
        '[data-bs-theme=dark] body code{background-color:var(--fog-surface-2);'
        . 'color:var(--fog-warning)}'
    )
);

$t->check(
    'the shared block has the <code> directly in the <pre>',
    1 === preg_match('#<pre><code>a &lt;b&gt;</code></pre>#', \FOG\Base\FOGPage::codeBlock('a <b>'))
);
$wrap = $rule('.fog-code>pre.fog-code-wrap');
$t->check(
    'a long command wraps, and has no line break of its own',
    in_array('white-space:pre-wrap', $wrap, true) && in_array('overflow-wrap:anywhere', $wrap, true)
    && false !== strpos(\FOG\Base\FOGPage::codeBlock('a', true), '<pre class="fog-code-wrap"><code>a</code></pre>')
);

// Each block of commands: the page class, and a text that only this block has.
foreach ([
    ['FOGConfigurationPage', './installfog.sh --external-ca'],
    ['FOGConfigurationPage', '/bin/fog-offline-ca-key /mnt/vault'],
    ['StorageNodeManagement', '$command, true'],
    ['SchemaUpdaterPage', 'mysqldump --allow-keywords']
] as [$page, $marker]) {
    $source = (string)file_get_contents("$web/src/Pages/$page.php");
    $t->check(
        "$page: the shared block shows $marker",
        1 === preg_match(
            '#self::codeBlock\([^;]{0,60}' . preg_quote($marker, '#') . '#',
            $source
        )
    );
}

$t->finish();
