<?php
/**
 * Records when this server began to count the deploy of a custom task type for
 * the domain rejoin (#3854). DirectoryTask::_customSince() reads the time from
 * the ledger. The agent API answers no poll before this step is there.
 *
 * The ledger's time has the zone of the session. Every connection is at UTC
 * since step 396, but not the one that ran step 396 itself: PDODB sets the
 * zone when it connects.
 */
return [
    'id' => 'gh3854-custom-deploys-count',
    'requires' => [],
    'run' => function (): array {
        return ["SET SESSION time_zone = '+00:00'"];
    },
];
