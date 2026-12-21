<?php
// Path-filter proof (#3219): a no-op named step that touches the schema
// paths, so CI runs the mariadb:11.8 and mysql:8.0.13 legs. Not for merge.
return [
    'id' => 'gh3219-ci-proof-noop',
    'requires' => [],
    'run' => function (): array {
        return [];
    },
];
