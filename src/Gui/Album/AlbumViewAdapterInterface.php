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

namespace Ampache\Gui\Album;

interface AlbumViewAdapterInterface
{
    public function canAppendNext(): bool;

    public function canAutoplayNext(): bool;

    public function canBatchDownload(): bool;

    public function canBeDeleted(): bool;

    public function canPostShout(): bool;

    public function canShare(): bool;

    /**
     * The marker shown on a withdrawn album; only a manager ever sees a row that carries one
     */
    public function canToggleState(): bool;

    public function getAddToPlaylistIcon(): string;

    public function getAddToTemporaryPlaylistButton(): string;

    public function getAlbumLink(): string;

    public function getAlbumUrl(): string;

    public function getAppendNextButton(): string;

    public function getArt(): string;

    public function getArtistLink(): string;

    public function getAutoplayNextButton(): string;

    public function getAverageRating(): string;

    public function getBatchDownloadIcon(): string;

    public function getBatchDownloadUrl(): string;

    public function getDeletionIcon(): string;

    public function getDeletionUrl(): string;

    public function getDirectplayButton(): string;

    public function getDisabledIcon(): string;

    public function getDisplayYear(): int;

    public function getEditButtonTitle(): string;

    public function getEditIcon(): string;

    public function getGenre(): string;

    public function getId(): int;

    public function getMoods(): string;

    public function getPlayedTimes(): int;

    public function getPlayHistoryUrl(): string;

    public function getPostShoutIcon(): string;

    public function getPostShoutUrl(): string;

    public function getRandomToTemporaryPlaylistButton(): string;

    public function getRating(): string;

    public function getShareUi(): string;

    public function getSongCount(): int;

    public function getToggleStateButton(): string;

    public function getUserFlags(): string;

    public function isDisabled(): bool;

    public function isEditable(): bool;
}
