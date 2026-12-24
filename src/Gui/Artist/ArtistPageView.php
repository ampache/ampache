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

namespace Ampache\Gui\Artist;

use Ampache\Config\AmpConfig;
use Ampache\Gui\Partial\ExternalLinksView;
use Ampache\Gui\Partial\HeaderChip;
use Ampache\Gui\Partial\ObjectHeaderView;
use Ampache\Gui\Partial\ShareLineView;
use Ampache\Gui\View\AbstractView;
use Ampache\Module\Art\Art;
use Ampache\Module\Catalog\Catalog;
use Ampache\Module\Database\Query\Browse;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Playback\Stream_Playlist;
use Ampache\Module\Statistics\Rating;
use Ampache\Module\Statistics\Userflag;
use Ampache\Module\System\Preference;
use Ampache\Module\Util\Ui;
use Ampache\Module\Util\Upload;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\User;
use Override;

/**
 * An artist's own page: its actions and the tabbed album, track and similar-artist panes.
 */
final class ArtistPageView extends AbstractView
{
    /**
     * @param array<string, list<int>> $multiObjectIds the album lists, keyed by the heading each carries
     */
    public function __construct(
        private readonly Artist $artist,
        private readonly array $multiObjectIds,
        private readonly string $objectType,
        private readonly BrowseFactoryInterface $browseFactory,
        private readonly ?User $currentUser,
        private readonly string $webPath,
        private readonly bool $mayEdit,
        private readonly bool $mayZip,
        private readonly bool $mayUse,
        private readonly bool $mayManage,
    ) {}

    public function createBrowse(): Browse
    {
        return $this->browseFactory->create();
    }

    public function getAddToListLabel(): string
    {
        return Ui::get_add_to_list_label();
    }

    public function getArt(): string
    {
        return Art::render('artist', $this->getArtistId(), $this->getFullname(), ['width' => 384, 'height' => 384], null, true, false);
    }

    public function getArtistId(): int
    {
        return $this->artist->getId();
    }

    public function getBiographyAction(): string
    {
        return '?page=index&action=artist_info&artist=' . $this->getArtistId();
    }

    public function getExternalLinks(): ExternalLinksView
    {
        return new ExternalLinksView($this->getFullname(), '', $this->artist->mbid, 'artist', 'artist', 'b', 'artist');
    }

    public function getFullname(): string
    {
        return (string) $this->artist->get_fullname();
    }

    public function getHeader(): ObjectHeaderView
    {
        $artist = $this->artist;
        $listed = $this->isAlbumType();
        $base   = $this->getWebPath('/client') . '/artists.php?artist=' . $this->getArtistId();
        $moods  = [];
        if (AmpConfig::get('show_mood')) {
            $moods = HeaderChip::tags(
                $artist->get_moods(),
                $this->getWebPath('/client') . '/browse.php?action=mood&type=artist&show_mood='
            );
        }

        return new ObjectHeaderView(
            kind: T_('Artist'),
            title: $this->e($this->getFullname()),
            art: $this->getArt(),
            chips: HeaderChip::listOf(
                new HeaderChip((string) $artist->placeformed, title: T_('Place Formed')),
                ($artist->yearformed !== null && $artist->yearformed > 0) ? new HeaderChip((string) $artist->yearformed, true, title: T_('Year Formed')) : null,
                ($artist->album_count > 0)
                    ? new HeaderChip(
                        sprintf(nT_('%d album', '%d albums', $artist->album_count), $artist->album_count),
                        true,
                        ($listed) ? '#albums' : $base . '&action=show#albums'
                    )
                    : null,
                ($artist->song_count > 0)
                    ? new HeaderChip(
                        sprintf(nT_('%d song', '%d songs', $artist->song_count), $artist->song_count),
                        true,
                        ($listed) ? $base . '&action=show_songs' : '#albums'
                    )
                    : null,
                ($artist->time > 0) ? new HeaderChip($artist->get_f_time(), true, title: T_('Time')) : null,
            ),
            tags: HeaderChip::tags(
                $artist->get_tags(),
                $this->getWebPath('/client') . '/browse.php?action=tag&type=artist&show_tag='
            ),
            moods: $moods,
            rating: ($this->showRatings()) ? Rating::show($this->getArtistId(), 'artist') : '',
            userflag: ($this->showRatings()) ? Userflag::show($this->getArtistId(), 'artist') : '',
            globalRating: ($this->showRatings()) ? Rating::show_global_rating($this->getArtistId(), 'artist') : '',
            ratingKey: $this->getArtistId() . '_artist',
            note: ($this->showPlayedTimes())
                ? sprintf(nT_('Played %d time', 'Played %d times', $this->getPlayedTimes()), $this->getPlayedTimes())
                : '',
            links: $this->getExternalLinks()->render(),
            share: (ShareLineView::isOfferedTo($this->currentUser))
                ? new ShareLineView('artist', $this->getArtistId(), $this->artist->get_link(), $this->webPath, $this->mayUse)->render()
                : '',
            notice: ($this->artist->isEnabled()) ? '' : T_('Disabled'),
        );
    }

    /**
     * @return array<string, list<int>>
     */
    public function getMultiObjectIds(): array
    {
        return ($this->multiObjectIds === []) ? ['' => []] : $this->multiObjectIds;
    }

    public function getObjectType(): string
    {
        return $this->objectType;
    }

    public function getOwner(): ?User
    {
        $ownerId = $this->artist->get_user_owner();

        return ($ownerId > 0) ? new User($ownerId) : null;
    }

    public function getPlayedTimes(): int
    {
        return $this->artist->total_count;
    }

    /**
     * The album list honors the user's album sort preference; anything else keeps its own order.
     *
     * @return array{0: string, 1: string}
     */
    public function getSort(): array
    {
        $year = (AmpConfig::get('use_original_year')) ? 'original_year' : 'year';

        return match ((string) AmpConfig::get('album_sort')) {
            'name_asc' => ['name', 'ASC'],
            'name_desc' => ['name', 'DESC'],
            'year_asc' => [$year, 'ASC'],
            'year_desc' => [$year, 'DESC'],
            default => ['name_' . $year, 'ASC'],
        };
    }

    public function getUser(): ?User
    {
        return $this->currentUser;
    }

    public function getWebPath(): string
    {
        return $this->webPath;
    }

    public function isAlbumType(): bool
    {
        return $this->objectType === 'album' || $this->objectType === 'album_disk';
    }

    public function isAutoplayAppend(): bool
    {
        return Stream_Playlist::check_autoplay_append();
    }

    public function isAutoplayNext(): bool
    {
        return Stream_Playlist::check_autoplay_next();
    }

    public function mayDelete(): bool
    {
        return Catalog::can_remove($this->artist);
    }

    public function mayEdit(): bool
    {
        return $this->mayEdit;
    }

    public function mayManage(): bool
    {
        return $this->mayManage;
    }

    /**
     * Graphs are for the uploader or a manager.
     */
    public function maySeeGraphs(): bool
    {
        $ownerId = $this->artist->get_user_owner();

        return $this->mayManage || ($ownerId > 0 && $ownerId === $this->currentUser?->getId());
    }

    public function mayUpload(): bool
    {
        return Upload::can_upload($this->currentUser);
    }

    public function mayZip(): bool
    {
        return $this->mayZip;
    }

    /**
     * A very large artist is not offered as one click, so the queue is not filled by accident.
     */
    public function showAdd(): bool
    {
        $limit = AmpConfig::get_int('direct_play_limit');

        return $this->mayUse && ($limit <= 0 || $this->artist->song_count <= $limit);
    }

    /**
     * The biography pane replaces the cover when last.fm can supply one.
     */
    public function showBiography(): bool
    {
        return (bool) AmpConfig::get('lastfm_api_key');
    }

    /**
     * Direct play streams without touching the temporary playlist, so it needs no access level.
     */
    public function showDirectPlay(): bool
    {
        $limit = AmpConfig::get_int('direct_play_limit');

        return AmpConfig::get('directplay')
            && ($limit <= 0 || $this->artist->song_count <= $limit);
    }

    public function showGraphs(): bool
    {
        return (bool) AmpConfig::get('statistical_graphs');
    }

    public function showLabels(): bool
    {
        return (bool) AmpConfig::get('label');
    }

    /**
     * Overwriting the name from MusicBrainz needs an id to fetch and the user's opt-in.
     */
    public function showMusicbrainzUpdate(): bool
    {
        return !empty($this->artist->mbid)
            && $this->currentUser instanceof User
            && Preference::get_by_user($this->currentUser->getId(), 'mb_overwrite_name');
    }

    public function showPlayedTimes(): bool
    {
        return (bool) AmpConfig::get('show_played_times');
    }

    /**
     * The tab lists the playlists holding a song credited to this artist, as song or album artist
     */
    public function showPlaylistsTab(): bool
    {
        return true;
    }

    public function showRatings(): bool
    {
        return User::is_registered() && AmpConfig::get('ratings');
    }

    public function showRss(): bool
    {
        return (bool) AmpConfig::get('use_rss');
    }

    public function showShout(): bool
    {
        return (!AmpConfig::get('use_auth') || $this->mayUse) && AmpConfig::get('sociable');
    }

    public function showSimilar(): bool
    {
        return (bool) AmpConfig::get('show_similar');
    }

    public function showUploader(): bool
    {
        return AmpConfig::get('sociable') && $this->artist->get_user_owner() > 0;
    }

    public function showWanted(): bool
    {
        return (bool) AmpConfig::get('wanted');
    }

    #[Override]
    protected function templateFile(): string
    {
        return $this->findTemplate('artist/artist.phtml');
    }
}
