<?php

declare(strict_types=1);

/**
 * vim:set softtabstop=4 shiftwidth=4 expandtab:
 *
 * LICENSE: GNU Affero General Public License, version 3 (AGPL-3.0-or-later)
 * Copyright Ampache.org, 2001-2026
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 */

namespace Ampache\Module\WebDav;

use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\Search\WithdrawnFilter;
use Ampache\Module\System\Core;
use Ampache\Repository\Model\Media;
use Ampache\Repository\Model\WithdrawableInterface;
use Override;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\File;

/**
 * This class wrap Ampache songs to WebDAV files.
 */
class WebDavFile extends File
{
    public function __construct(private readonly Media $libitem) {}

    /**
     * A WebDAV read is a download: a disabled song is held back from all but a manager, as in play/
     */
    public static function isHeldBack(Media $media): bool
    {
        return $media instanceof WithdrawableInterface
            && !$media->isEnabled()
            && !WithdrawnFilter::seesWithdrawn(Core::get_global('user')?->getId() ?? -1);
    }

    /**
     * @return resource|null
     * @throws NotFound
     */
    public function get()
    {
        //debug_event(self::class, 'File get ' . $this->libitem->file, 5);
        $user_id = Core::get_global('user')?->getId() ?? -1;
        if (self::isHeldBack($this->libitem)) {
            throw new NotFound(self::class . ' The media is disabled');
        }

        // Only media associated to a local catalog is supported
        if (property_exists($this->libitem, 'catalog') && $this->libitem->catalog !== null) {
            if (!Catalog::has_access($this->libitem->catalog, $user_id)) {
                debug_event(self::class, "Catalog associated to the media is outside the user's catalog_filter.", 3);

                return null;
            }

            $catalog = Catalog::create_from_id($this->libitem->catalog);
            if (
                $catalog instanceof Catalog
                && $catalog->get_type() === 'local'
                && (property_exists($this->libitem, 'file') && $this->libitem->file !== null)
            ) {
                $filepointer = fopen(Core::conv_lc_file($this->libitem->file), 'r');

                if (!is_resource($filepointer)) {
                    debug_event(self::class, 'ERROR: unable to open file ' . $this->libitem->file, 3);

                    return null;
                }

                return $filepointer;
            }

            debug_event(self::class, 'Catalog associated to the media is not local. This is currently unsupported.', 3);
        } else {
            debug_event(self::class, 'No catalog associated to the media.', 3);
        }

        return null;
    }

    public function getETag(): string
    {
        return md5($this->libitem->getMediaType()->value . "_" . ($this->libitem->id ?? 0) . "_" . ($this->libitem->update_time ?? time()));
    }

    public function getName(): string
    {
        if (property_exists($this->libitem, 'file')) {
            return pathinfo((string) $this->libitem->file, PATHINFO_BASENAME);
        }

        return '';
    }

    #[Override]
    public function getSize(): int
    {
        return $this->libitem->size ?? 0;
    }
}
