<?php
/**
 * Read-only projection of native image restore requests.
 *
 * PHP version 7.4+
 */

namespace FOG\Util;

class ImageRestoreOverview implements BackgroundOperationProvider
{
    public static function allowed(): bool
    {
        return ArchiveOperationSnapshot::allowed();
    }

    public static function label(): string
    {
        return _('Image Restore');
    }

    public static function states(): array
    {
        return [
            'queued' => _('Queued'),
            'running' => _('Reconstruction recorded, activity unconfirmed'),
            'placing' => _('Placement recorded, activity unconfirmed'),
            'done' => _('Restored'),
            'failed' => _('Failed'),
            'unknown' => _('Restore state unknown'),
        ];
    }

    public static function snapshot(): ?array
    {
        return ArchiveOperationSnapshot::restores();
    }
}
