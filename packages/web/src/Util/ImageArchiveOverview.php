<?php
/**
 * Read-only projection of native image archive generation states.
 *
 * PHP version 7.4+
 */

namespace FOG\Util;

class ImageArchiveOverview implements BackgroundOperationProvider
{
    public static function allowed(): bool
    {
        return ArchiveOperationSnapshot::allowed();
    }

    public static function label(): string
    {
        return _('Image Archive');
    }

    public static function states(): array
    {
        return [
            'pending' => _('Awaiting archive'),
            'archived' => _('Archived'),
            'broken' => _('Broken'),
            'deleting' => _('Deletion recorded'),
            'unknown' => _('Archive state unknown'),
        ];
    }

    public static function snapshot(): ?array
    {
        return ArchiveOperationSnapshot::archives();
    }
}
