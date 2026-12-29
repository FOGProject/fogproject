<?php
/**
 * Read-only projection of image verification records.
 *
 * PHP version 7.4+
 */

namespace FOG\Util;

use FOG\Auth\Authorization;

class ImageVerificationOverview implements BackgroundOperationProvider
{
    /**
     * Whether the viewer may see images and the storage hosting their copies.
     *
     * @return bool
     */
    public static function allowed(): bool
    {
        return Authorization::can('syncpath.view')
            && Authorization::can('image.view')
            && Authorization::can('storagegroup.view')
            && Authorization::can('storagenode.view');
    }

    /**
     * Translated name of the operation.
     *
     * @return string
     */
    public static function label(): string
    {
        return _('Image Integrity Verification');
    }

    /**
     * Status labels shared with the existing Image Integrity page.
     *
     * @return array
     */
    public static function states(): array
    {
        $states = [];
        foreach (array_keys(ImageIntegrity::STATES) as $state) {
            $states[$state] = ImageIntegrity::label($state);
        }
        $states[ImageIntegrity::PULLING] = _('Pull recorded, activity unconfirmed');
        return $states;
    }

    /**
     * Read recorded verification without scheduling work or reading image files.
     *
     * @return array|null
     */
    public static function snapshot(): ?array
    {
        if (!self::allowed()) {
            return ['rows' => [], 'truncated' => false];
        }
        return ImageIntegrity::overviewRows(BackgroundOperationOverview::ROW_LIMIT);
    }
}
