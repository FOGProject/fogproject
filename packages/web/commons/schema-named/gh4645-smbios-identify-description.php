<?php
/**
 * The description of FOG_HOST_IDENTIFY_SMBIOS says what register mode does
 * with a UUID (#4642) and what a boot from USB gets (#4645). The description
 * of step 462 speaks only of the serial. No stored value changes, and a second
 * run writes the same text.
 */
return [
    'id' => 'gh4645-smbios-identify-description',
    'run' => function (): array {
        return [
            "UPDATE `globalSettings` SET `settingDesc` = 'How much to trust the "
            . "SMBIOS identity (UUID, system serial, board serial, chassis asset "
            . "tag) a computer reports, next to its MAC address. Off: MAC only. "
            . "Log: the MAC decides and every disagreement is written to the web "
            . "server error log. Enforce: a unique firmware match wins over the "
            . "MAC. Register: Enforce, plus one rule. A computer that no host "
            . "matches does not get the host that owns its MAC when its serial "
            . "contradicts that host, or, with no serial to compare, its UUID "
            . "does. It boots as unregistered and registers as a new host with a "
            . "generated MAC that starts with 02:. Example: a USB adapter shared "
            . "between laptops. Enforce and Register also apply to a boot from "
            . "USB, which gets only the task of its own host. Run Log first and "
            . "read the log before choosing Enforce or Register.' "
            . "WHERE `settingKey` = 'FOG_HOST_IDENTIFY_SMBIOS'",
        ];
    },
];
