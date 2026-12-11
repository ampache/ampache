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

namespace Ampache\Gui\Wanted;

use Ampache\Config\ConfigContainerInterface;

/**
 * The page of a missing album, where it can be added to the wanted list; it lives in src/Gui so the structure transform sees the path
 */
final readonly class WantedPageUrlBuilder implements WantedPageUrlBuilderInterface
{
    public function __construct(
        private ConfigContainerInterface $configContainer,
    ) {}

    public function build(string $musicbrainzId, ?int $artistId): string
    {
        $url = sprintf(
            '%s/albums.php?action=show_missing&mbid=%s',
            $this->absoluteWebPath($this->configContainer->getWebPath('/client')),
            rawurlencode($musicbrainzId)
        );

        return ($artistId !== null) ? $url . '&artist=' . $artistId : $url;
    }

    /**
     * A cli run (the slskd cron) never makes web_path absolute, so the configured fallback_url stands in for it
     */
    private function absoluteWebPath(string $webPath): string
    {
        if (preg_match('#^https?://#i', $webPath) === 1) {
            return $webPath;
        }

        $fallback = rtrim((string) $this->configContainer->get('fallback_url'), '/');

        return ($fallback !== '') ? $fallback : $webPath;
    }
}
