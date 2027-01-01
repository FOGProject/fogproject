<?php
/**
 * Read-only sources for Storage Sync Overview.
 *
 * PHP version 7.4+
 */

namespace FOG\Util;

interface BackgroundOperationProvider
{
    /**
     * Whether the current viewer may see this operation.
     *
     * @return bool
     */
    public static function allowed(): bool;

    /**
     * Translated name of the operation.
     *
     * @return string
     */
    public static function label(): string;

    /**
     * Translated labels keyed by provider-specific status codes.
     *
     * @return array
     */
    public static function states(): array;

    /**
     * Read normalized rows within the viewer's object scopes.
     *
     * @return array|null Rows, a truncation flag and optional counts and next
     *                    planned check, or null on read failure.
     */
    public static function snapshot(): ?array;
}
