<?php
/**
 * CaptureFacts::parse() keeps only what the capture report may say (#4025).
 *
 * THE RISK. A computer on the network sends the text, and it goes into the
 * image record. Bad structure drops the whole document. An unknown word is
 * "not known", and the rest stays.
 *
 * No database: tests/capture-facts-checkout-db.test.php runs the real
 * checkout and the SQL.
 *
 * Usage: php tests/capture-facts.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Util\CaptureFacts;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('capture-facts');
$t = new FogChecks();

$send = static function ($doc) {
    return CaptureFacts::parse(base64_encode(is_string($doc) ? $doc : (string)json_encode($doc)));
};
$part = static function (array $more = []) {
    return array_merge([
        'number' => 1, 'size' => 104857600, 'fs' => 'vfat', 'encryption' => 'none',
        'method' => 'used', 'reason' => '', 'resize' => false, 'encrypted' => false
    ], $more);
};
$disk = static function (array $parts, array $more = []) {
    return array_merge(['number' => 1, 'size' => 512110190592, 'partitions' => $parts], $more);
};
$doc = static function (array $disks) {
    return ['v' => 1, 'disks' => $disks];
};
// The document with one partition, and what is kept of a field of it.
$kept = static function (string $field, $value) use ($send, $part, $disk, $doc) {
    $got = $send($doc([$disk([$part([$field => $value])])]));
    return null === $got ? 'dropped' : $got['disks'][0]['partitions'][0][$field];
};
$without = static function (array $row, string $field) {
    unset($row[$field]);
    return $row;
};

// ------------------------------------------------------------ a good document

$luks = $part([
    'number' => 3, 'size' => 510000000000, 'fs' => null, 'encryption' => 'luks',
    'method' => 'raw', 'reason' => 'it is LUKS version 1', 'encrypted' => true
]);
$good = [$disk([$part(), $luks]), $disk([], ['number' => 2, 'size' => null])];
$t->check('a good document is kept as it is', ['disks' => $good] === $send($doc($good)));
$t->check(
    'other keys are removed, at each level',
    ['disks' => [$disk([$part()])]]
        === $send(['x' => 1] + $doc([$disk([$part(['x' => 1])], ['x' => ['y' => 1]])]))
);

// ------------------------------------------------------------- the whole post

$t->check('an empty post is dropped', null === CaptureFacts::parse(''));
$t->check('text that is not base64 is dropped', null === CaptureFacts::parse('*' . base64_encode((string)json_encode($doc($good)))));
$t->check('text that is not JSON is dropped', null === $send('{"v":1,'));
$t->check('invalid UTF-8 is dropped', null === $send(str_replace('vfat', "\xff", (string)json_encode($doc($good)))));
foreach (['null', '1', '"x"', '[]', '{}'] as $text) {
    $t->check("$text is dropped", null === $send($text));
}
// 49152 bytes are 65536 characters of base64, and three more are too many.
$text = (string)json_encode($doc($good));
$t->check('65536 characters are read', null !== $send(str_pad($text, 49152)));
$t->check('65540 characters are dropped', null === $send(str_pad($text, 49153)));
$deep = static function (int $levels) use ($doc, $good) {
    return ['x' => json_decode(str_repeat('[', $levels) . str_repeat(']', $levels))] + $doc($good);
};
// The values of a partition are the sixth level, so none of them is a list.
$t->check('a depth of 6 is read', null !== $send($deep(4)));
$t->check('a depth of 7 is dropped', null === $send($deep(5)));
$t->check('a list as the value of a partition is dropped', 'dropped' === $kept('fs', ['ntfs']));
foreach ([2, 0, '1', 1.5, true, null] as $version) {
    $t->check('version ' . json_encode($version) . ' is dropped', null === $send(['v' => $version] + $doc($good)));
}
$t->check('no version is dropped', null === $send(['disks' => $good]));

// ------------------------------------------------------- disks and partitions

$disks = static function (int $count) use ($disk) {
    return array_map(static function (int $number) use ($disk) {
        return $disk([], ['number' => $number]);
    }, range(1, $count));
};
$parts = static function (int $count) use ($part) {
    return array_map(static function (int $number) use ($part) {
        return $part(['number' => $number]);
    }, range(1, $count));
};
foreach ([[], null, 'x', 5, ['a' => $disk([])], ['x'], [null]] as $bad) {
    $t->check('disks ' . json_encode($bad) . ' is dropped', null === $send(['v' => 1, 'disks' => $bad]));
}
$t->check('no disks is dropped', null === $send(['v' => 1]));
$t->check('64 disks are read', 64 === count($send($doc($disks(64)))['disks'] ?? []));
$t->check('65 disks are dropped', null === $send($doc($disks(65))));
foreach ([null, 'x', 5, ['a' => $part()], ['x'], [null]] as $bad) {
    $t->check(
        'partitions ' . json_encode($bad) . ' is dropped',
        null === $send($doc([['partitions' => $bad] + $disk([])]))
    );
}
$t->check('no partitions key is dropped', null === $send($doc([$without($disk([]), 'partitions')])));
$t->check('128 partitions of a disk are read', null !== $send($doc([$disk($parts(128))])));
$t->check('129 partitions of a disk are dropped', null === $send($doc([$disk($parts(129))])));
// Short rows: 513 full ones do not fit in the post.
$short = static function (array $counts) use ($doc) {
    $disks = [];
    foreach ($counts as $at => $count) {
        $rows = [];
        for ($number = 1; $number <= $count; ++$number) {
            $rows[] = ['number' => $number, 'size' => null];
        }
        $disks[] = ['number' => $at + 1, 'size' => null, 'partitions' => $rows];
    }
    return $doc($disks);
};
$t->check('512 partitions in all are read', null !== $send($short([128, 128, 128, 128])));
$t->check('513 partitions in all are dropped', null === $send($short([128, 128, 128, 128, 1])));

// ---------------------------------------------------------- number and size

foreach ([1, 999] as $number) {
    $t->check("partition $number is read", $number === $kept('number', $number));
}
foreach ([0, 1000, -1, '1', 1.5, true, null, [1]] as $number) {
    $shown = json_encode($number);
    $t->check("partition number $shown is dropped", 'dropped' === $kept('number', $number));
    $t->check("disk number $shown is dropped", null === $send($doc([$disk([], ['number' => $number])])));
}
foreach (['number', 'size'] as $field) {
    $t->check("a partition with no $field is dropped", null === $send($doc([$disk([$without($part(), $field)])])));
    $t->check("a disk with no $field is dropped", null === $send($doc([$without($disk([]), $field)])));
}
$t->check('a partition number twice on a disk is dropped', null === $send($doc([$disk([$part(), $part()])])));
$t->check('a disk number twice is dropped', null === $send($doc([$disk([]), $disk([])])));
$t->check(
    'one partition number on two disks is read',
    null !== $send($doc([$disk([$part()]), $disk([$part()], ['number' => 2])]))
);
foreach ([1, 9007199254740991, null] as $size) {
    $t->check('size ' . json_encode($size) . ' is read', $size === $kept('size', $size));
}
foreach ([0, -1, 9007199254740992, '5', 1.5, true, []] as $size) {
    $shown = json_encode($size);
    $t->check("partition size $shown is dropped", 'dropped' === $kept('size', $size));
    $t->check("disk size $shown is dropped", null === $send($doc([$disk([], ['size' => $size])])));
}

// ------------------------------------------------- the words, and "not known"

foreach (['ntfs', 'LVM2_member', str_repeat('a', 32), null] as $fs) {
    $t->check('fs ' . json_encode($fs) . ' is read', $fs === $kept('fs', $fs));
}
foreach (['', str_repeat('a', 33), 'a b', "ntfs\n", '<b>', 5, true] as $fs) {
    $t->check('fs ' . json_encode($fs) . ' is null', null === $kept('fs', $fs));
}
foreach (['bitlocker', 'luks', 'none', 'unknown'] as $word) {
    $t->check("encryption $word is read", $word === $kept('encryption', $word));
}
foreach (['LUKS', '', 'x', null, 0, true] as $word) {
    $t->check('encryption ' . json_encode($word) . ' is unknown', 'unknown' === $kept('encryption', $word));
}
foreach (['used', 'raw', 'mixed', 'uuid'] as $word) {
    $t->check("method $word is read", $word === $kept('method', $word));
}
foreach (['RAW', '', 'x', null, 0, true] as $word) {
    $t->check('method ' . json_encode($word) . ' is null', null === $kept('method', $word));
}
foreach (['resize', 'encrypted'] as $field) {
    foreach ([true, false] as $flag) {
        $t->check("$field " . json_encode($flag) . ' is read', $flag === $kept($field, $flag));
    }
    foreach ([1, 0, 'true', '', null] as $flag) {
        $t->check("$field " . json_encode($flag) . ' is null', null === $kept($field, $flag));
    }
}
$t->check(
    'a partition with only its number and size has the other values as not known',
    [
        'number' => 1, 'size' => null, 'fs' => null, 'encryption' => 'unknown',
        'method' => null, 'reason' => '', 'resize' => null, 'encrypted' => null
    ] === ($send($short([1]))['disks'][0]['partitions'][0] ?? null)
);

// ----------------------------------------------------------------- the reason

$t->check('a reason with other letters is read', "d\u{e9}j\u{e0} \u{1f600}" === $kept('reason', "d\u{e9}j\u{e0} \u{1f600}"));
$t->check(
    'control and format characters become a space',
    'a b c d e f' === $kept('reason', "a\nb\x00c\x7fd\u{202e}e\u{200b}f")
);
$t->check('300 characters are read', str_repeat("\u{e9}", 300) === $kept('reason', str_repeat("\u{e9}", 300)));
$t->check('301 characters are cut to 300', str_repeat("\u{e9}", 300) === $kept('reason', str_repeat("\u{e9}", 301)));
foreach ([null, 5, true] as $reason) {
    $t->check('reason ' . json_encode($reason) . ' is empty', '' === $kept('reason', $reason));
}

// ------------------------------------------------------------- what is stored

// Sent as UTF-8, 48000 bytes fit in the post. Stored as ASCII they are longer.
$long = static function (int $count) use ($part, $disk, $doc) {
    $rows = [];
    for ($number = 1; $number <= $count; ++$number) {
        $rows[] = $part(['number' => $number, 'reason' => str_repeat("\u{e9}", 300)]);
    }
    return (string)json_encode($doc([$disk($rows)]), JSON_UNESCAPED_UNICODE);
};
$t->check('a result below 60000 bytes is read', null !== $send($long(30)));
$t->check(
    'a result above 60000 bytes is dropped, though the post is not too long',
    strlen(base64_encode($long(32))) <= 65536 && null === $send($long(32))
);

$t->finish();
