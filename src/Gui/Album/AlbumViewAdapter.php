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

use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\Module\Api\Ajax;
use Ampache\Module\Application\Album\DeleteAction;
use Ampache\Module\Art\Art;
use Ampache\Module\Authorization\AccessFunctionEnum;
use Ampache\Module\Authorization\AccessLevelEnum;
use Ampache\Module\Authorization\AccessTypeEnum;
use Ampache\Module\Authorization\Check\FunctionCheckerInterface;
use Ampache\Module\Authorization\GuiGatekeeperInterface;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Playback\Stream_Playlist;
use Ampache\Module\Statistics\Rating;
use Ampache\Module\Statistics\Userflag;
use Ampache\Module\Util\Ui;
use Ampache\Module\Util\ZipHandlerInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Share;

final readonly class AlbumViewAdapter implements AlbumViewAdapterInterface
{
    public function __construct(
        private ConfigContainerInterface $configContainer,
        private ModelFactoryInterface $modelFactory,
        private ZipHandlerInterface $zipHandler,
        private FunctionCheckerInterface $functionChecker,
        private GuiGatekeeperInterface $gatekeeper,
        private Browse $browse,
        private Album $album,
    ) {}

    public function canAppendNext(): bool
    {
        return Stream_Playlist::check_autoplay_append();
    }

    public function canAutoplayNext(): bool
    {
        return Stream_Playlist::check_autoplay_next();
    }

    public function canBatchDownload(): bool
    {
        return $this->functionChecker->check(AccessFunctionEnum::FUNCTION_BATCH_DOWNLOAD)
            && $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::ALLOW_ZIP_DOWNLOAD)
            && $this->zipHandler->isZipable('album');
    }

    public function canBeDeleted(): bool
    {
        return Catalog::can_remove($this->album);
    }

    public function canPostShout(): bool
    {
        return (
            $this->configContainer->isAuthenticationEnabled() === false
            || $this->gatekeeper->mayAccess(AccessTypeEnum::INTERFACE, AccessLevelEnum::USER)
        )
            && $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::SOCIABLE);
    }

    public function canShare(): bool
    {
        return $this->gatekeeper->mayAccess(AccessTypeEnum::INTERFACE, AccessLevelEnum::USER)
            && $this->configContainer->isFeatureEnabled(ConfigurationKeyEnum::SHARE);
    }

    public function canToggleState(): bool
    {
        return $this->gatekeeper->mayAccess(AccessTypeEnum::INTERFACE, AccessLevelEnum::MANAGER);
    }

    public function getAddToPlaylistIcon(): string
    {
        return Ui::get_material_symbol('playlist_add', Ui::get_add_to_list_label());
    }

    public function getAddToTemporaryPlaylistButton(): string
    {
        $albumId = $this->album->getId();

        return Ajax::button(
            '?action=basket&type=album&id=' . $albumId,
            'new_window',
            T_('Add to Temporary Playlist'),
            'add_album_' . $albumId
        );
    }

    public function getAlbumLink(): string
    {
        return $this->album->get_f_link();
    }

    public function getAlbumUrl(): string
    {
        return $this->album->get_link();
    }

    public function getAppendNextButton(): string
    {
        $albumId = $this->album->getId();

        return Ajax::button(
            '?page=stream&action=directplay&object_type=album&object_id=' . $albumId . '&append=true',
            'low_priority',
            T_('Play last'),
            'addplay_album_' . $albumId
        );
    }

    public function getArt(): string
    {
        $albumId = $this->album->getId();
        $name    = ($this->album->get_parent_fullname() !== "")
            ? '[' . scrub_out($this->album->get_parent_fullname()) . '] ' . scrub_out($this->album->get_fullname())
            : scrub_out($this->album->get_fullname());

        $size = ($this->browse->is_grid_view())
            ? ['width' => 150, 'height' => 150]
            : ['width' => 100, 'height' => 100];

        Art::display(
            'album',
            $albumId,
            $name,
            $size,
            $this->configContainer->getWebPath('/client') . '/albums.php?action=show&album=' . $albumId
        );

        return '';
    }

    public function getArtistLink(): string
    {
        return (string) $this->album->get_f_parent_link();
    }

    public function getAutoplayNextButton(): string
    {
        $albumId = $this->album->getId();

        return Ajax::button(
            '?page=stream&action=directplay&object_type=album&object_id=' . $albumId . '&playnext=true',
            'menu_open',
            T_('Play next'),
            'nextplay_album_' . $albumId
        );
    }

    public function getAverageRating(): string
    {
        $rating = $this->modelFactory->createRating(
            $this->album->getId(),
            'album'
        );

        return (string) $rating->get_average_rating();
    }

    public function getBatchDownloadIcon(): string
    {
        return Ui::get_material_symbol('folder_zip', T_('Batch download'));
    }

    public function getBatchDownloadUrl(): string
    {
        return sprintf(
            '%s/batch.php?action=album&id=%s',
            $this->configContainer->getWebPath('/client'),
            $this->album->id
        );
    }

    public function getDeletionIcon(): string
    {
        return Ui::get_material_symbol('close', T_('Delete'));
    }

    public function getDeletionUrl(): string
    {
        return sprintf(
            '%s/albums.php?action=%s&album_id=%d',
            $this->configContainer->getWebPath('/client'),
            DeleteAction::REQUEST_KEY,
            $this->album->getId()
        );
    }

    public function getDirectplayButton(): string
    {
        $albumId = $this->album->getId();

        return Ajax::button(
            '?page=stream&action=directplay&object_type=album&object_id=' . $albumId,
            'play_circle',
            T_('Play'),
            'play_album_' . $albumId
        );
    }

    public function getDisabledIcon(): string
    {
        return Ui::get_material_symbol('unpublished', T_('Disabled'));
    }

    public function getDisplayYear(): int
    {
        return ($this->configContainer->get('use_original_year') && $this->album->original_year)
            ? $this->album->original_year
            : $this->album->year;
    }

    public function getEditButtonTitle(): string
    {
        return T_('Album Edit');
    }

    public function getEditIcon(): string
    {
        return Ui::get_material_symbol('edit', T_('Edit'));
    }

    public function getGenre(): string
    {
        return $this->album->get_f_tags();
    }

    public function getId(): int
    {
        return $this->album->getId();
    }

    public function getMoods(): string
    {
        return $this->album->get_f_moods();
    }

    public function getPlayedTimes(): int
    {
        return $this->album->total_count;
    }

    public function getPlayHistoryUrl(): string
    {
        return $this->configContainer->getWebPath('/client') . '/stats.php?action=play_history&album_id=' . $this->album->getId();
    }

    public function getPostShoutIcon(): string
    {
        return Ui::get_material_symbol('comment', T_('Post Shout'));
    }

    public function getPostShoutUrl(): string
    {
        return sprintf(
            '%s/shout.php?action=show_add_shout&type=album&id=%d',
            $this->configContainer->getWebPath('/client'),
            $this->album->getId()
        );
    }

    public function getRandomToTemporaryPlaylistButton(): string
    {
        $albumId = $this->album->getId();

        return Ajax::button(
            '?action=basket&type=album_random&id=' . $albumId,
            'shuffle',
            T_('Random to Temporary Playlist'),
            'random_album_' . $albumId
        );
    }

    public function getRating(): string
    {
        return Rating::show($this->album->getId(), 'album');
    }

    public function getShareUi(): string
    {
        return Share::display_ui('album', $this->album->getId(), false);
    }

    public function getSongCount(): int
    {
        return $this->album->song_count;
    }

    public function getToggleStateButton(): string
    {
        $albumId = $this->album->getId();

        return Ajax::button(
            '?page=album&action=flip_state&album_id=' . $albumId,
            ($this->album->enabled) ? 'unpublished' : 'check_circle',
            ($this->album->enabled) ? T_('Disable') : T_('Enable'),
            'flip_album_' . $albumId
        );
    }

    public function getUserFlags(): string
    {
        return Userflag::show($this->album->getId(), 'album');
    }

    public function isDisabled(): bool
    {
        return !$this->album->enabled;
    }

    public function isEditable(): bool
    {
        return $this->gatekeeper->mayEditUpload($this->album->get_user_owner());
    }
}
