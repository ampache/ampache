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

namespace Ampache\Module\Authorization\Rights;

use Ampache\Gui\Artist\RecommendedArtistsView;
use Ampache\Gui\Browse\ListRenderer\CollectionItemsListRenderer;
use Ampache\Gui\Browse\ListRenderer\GenreListRenderer;
use Ampache\Gui\Browse\ListRenderer\PlaylistMediaListRenderer;
use Ampache\Gui\Browse\ListRenderer\SongListRenderer;
use Ampache\Gui\Edit\AbstractEditFormRenderer;
use Ampache\Gui\Edit\Renderer\SongEditFormRenderer;
use Ampache\Gui\GuiFactoryInterface;
use Ampache\Gui\Song\SongViewAdapter;
use Ampache\Module\Album\Deletion\AlbumDeleterInterface;
use Ampache\Module\Album\Deletion\AlbumDiskDeleterInterface;
use Ampache\Module\Api\Ajax\Handler\AlbumAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\ArtistAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\IndexAjaxHandler;
use Ampache\Module\Api\Ajax\Handler\SongAjaxHandler;
use Ampache\Module\Api\Edit\RefreshUpdatedAction;
use Ampache\Module\Api\Method\Api4\CatalogFile4Method;
use Ampache\Module\Api\Method\Api4\UpdateArt4Method;
use Ampache\Module\Api\Method\Api4\UpdateArtistInfo4Method;
use Ampache\Module\Api\Method\Api4\UpdateFromTags4Method;
use Ampache\Module\Api\Method\Api5\CatalogFile5Method;
use Ampache\Module\Api\Method\Api5\UpdateArt5Method;
use Ampache\Module\Api\Method\Api5\UpdateArtistInfo5Method;
use Ampache\Module\Api\Method\Api5\UpdateFromTags5Method;
use Ampache\Module\Api\Method\Api8\CatalogFile8Method;
use Ampache\Module\Api\Method\Api8\CatalogFolder8Method;
use Ampache\Module\Api\Method\Api8\UpdateArt8Method;
use Ampache\Module\Api\Method\Api8\UpdateArtistInfo8Method;
use Ampache\Module\Api\Method\Api8\UpdateFromTags8Method;
use Ampache\Module\Api\Method\SongDeleteMethod;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Application\Admin\Catalog\EnableDisabledAction;
use Ampache\Module\Application\Admin\Catalog\ShowDisabledAction;
use Ampache\Module\Application\Admin\Export\ExportAction;
use Ampache\Module\Application\Admin\Export\ShowAction as ExportShowAction;
use Ampache\Module\Application\Album\ConfirmDeleteAction as AlbumConfirmDeleteAction;
use Ampache\Module\Application\Album\ConfirmDeleteDiskAction;
use Ampache\Module\Application\Album\UpdateDiskFromTagsAction;
use Ampache\Module\Application\Album\UpdateFromTagsAction as AlbumUpdateFromTagsAction;
use Ampache\Module\Application\ApplicationActionInterface;
use Ampache\Module\Application\Artist\ConfirmDeleteAction as ArtistConfirmDeleteAction;
use Ampache\Module\Application\Artist\UpdateFromMusicBrainzAction;
use Ampache\Module\Application\Artist\UpdateFromTagsAction as ArtistUpdateFromTagsAction;
use Ampache\Module\Application\Browse\TagAction;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Exception\ObjectNotFoundException;
use Ampache\Module\Application\Folder\ConfirmDeleteAction as FolderConfirmDeleteAction;
use Ampache\Module\Application\Folder\DeleteAction as FolderDeleteAction;
use Ampache\Module\Application\Song\ConfirmDeleteAction;
use Ampache\Module\Application\Song\ShowLyricsAction;
use Ampache\Module\Application\Song\UpdateFromTagsAction;
use Ampache\Module\Art\Collector\ArtCollectorInterface;
use Ampache\Module\Artist\Deletion\ArtistDeleterInterface;
use Ampache\Module\Catalog\Export\CatalogExporterInterface;
use Ampache\Module\Catalog\Export\CatalogExportFactoryInterface;
use Ampache\Module\Catalog\SingleItemUpdaterInterface;
use Ampache\Module\Database\Query\Query;
use Ampache\Module\Database\Search\WithdrawnFilter;
use Ampache\Module\Folder\Deletion\FolderDeleterInterface;
use Ampache\Module\LastFm\Exception\LastFmQueryFailedException;
use Ampache\Module\LastFm\LastFmQueryInterface;
use Ampache\Module\Song\Deletion\SongDeleterInterface;
use Ampache\Module\Util\DeletionUrlResolverInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\AlbumRepositoryInterface;
use Ampache\Repository\ArtistRepositoryInterface;
use Ampache\Repository\FolderRepositoryInterface;
use Ampache\Repository\Model\Album;
use Ampache\Repository\Model\AlbumDisk;
use Ampache\Repository\Model\Artist;
use Ampache\Repository\Model\Folder;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\Model\Wanted;
use Ampache\Repository\SongRepositoryInterface;
use Closure;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The library rows of the rights matrix against the guards that decide them
 */
class LibraryRightsTest extends AbstractRightsProbeTestCase
{
    #[Override]
    protected static function category(): RightCategoryEnum
    {
        return RightCategoryEnum::LIBRARY;
    }

    #[Override]
    protected static function interfaceUnprobed(): array
    {
        return [
            RecommendedArtistsView::class . '::renderRow' => self::RENDERS_A_ROW,
            SongListRenderer::class . '::getSongs' => 'loads each song of the list from the database before leaving the disabled ones out',
            TagAction::class . '::createGenreFormView' => 'builds the genre form of the browse page, counting the videos of the database',
            GenreListRenderer::class . '::renderRow' => self::RENDERS_A_ROW,
            Wanted::class . '::show_action_buttons' => 'prints the buttons of a wanted album it reads from the database',
            IndexAjaxHandler::class . '::createSongListPanelView' => 'builds the panel of the songs it is handed, each loaded from the database',
        ];
    }

    #[Override]
    protected static function unprobed(): array
    {
        return [
            'library.art@web',
            'library.disabled@subsonic',
            'library.tags@web',
            'library.file_path@web',
            'library.wanted@web',
        ];
    }

    #[Override]
    protected function interfaceProbes(): array
    {
        return [
            // the check is shared by every edit form, so one of them stands for the abstract class
            AbstractEditFormRenderer::class . '::mayDisable' => fn(): bool => $this->viewAnswers(SongEditFormRenderer::class . '::mayDisable'),
            CollectionItemsListRenderer::class . '::isVisible' => fn(): bool => $this->viewAnswers(CollectionItemsListRenderer::class . '::isVisible', given: [$this->disabledSong()]),
            PlaylistMediaListRenderer::class . '::isVisible' => fn(): bool => $this->viewAnswers(PlaylistMediaListRenderer::class . '::isVisible', given: [$this->disabledSong()]),
        ];
    }

    #[Override]
    protected function probes(): array
    {
        $disabled = fn(): bool => WithdrawnFilter::seesWithdrawn($this->viewer?->getId());

        return [
            'library.edit@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->editSong([]) !== null,
                $this->refreshTheEditedRow(...),
                fn(): bool => $this->updatesTheSong(static fn() => Song::update_title('Title', 1)),
                fn(): bool => $this->updatesTheSong(static fn() => Song::update_comment('Comment', 1)),
            ),
            'library.lyrics@web' => $this->saveLyrics(...),
            'library.update_from_tags@web' => fn(): bool => $this->agreeing(
                $this->updateFromTags(...),
                fn(): bool => $this->updatesFromTags(AlbumUpdateFromTagsAction::class, 'createAlbum', Album::class, 'album_id'),
                fn(): bool => $this->updatesFromTags(UpdateDiskFromTagsAction::class, 'createAlbumDisk', AlbumDisk::class, 'album_disk'),
                fn(): bool => $this->updatesFromTags(ArtistUpdateFromTagsAction::class, 'createArtist', Artist::class, 'artist'),
            ),
            'library.update_from_tags@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->updateFromTagsThroughApi(fn(): bool => $this->callApi(new UpdateFromTags8Method($this->privilegeChecker), ['filter' => '1', 'type' => 'album'])),
                fn(): bool => $this->updateFromTagsThroughApi(fn(): bool => $this->callApi(new UpdateFromTags5Method(new Psr17Factory(), $this->privilegeChecker), ['id' => '1', 'type' => 'album'])),
                fn(): bool => $this->updateFromTagsThroughApi(fn(): bool => $this->callPrintingApi(new UpdateFromTags4Method(), ['id' => '1', 'type' => 'album'])),
            ),
            'library.art@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->gatherArtThroughApi(fn(ApiOutputInterface $output): bool => $this->callApi(new UpdateArt8Method($this->privilegeChecker), ['filter' => '1', 'type' => 'album', 'auth' => ''], $output)),
                fn(): bool => $this->gatherArtThroughApi(fn(ApiOutputInterface $output): bool => $this->callApi(new UpdateArt5Method($this->privilegeChecker, new Psr17Factory()), ['id' => '1', 'type' => 'album', 'auth' => ''], $output)),
                fn(): bool => $this->gatherArtThroughApi(fn(): bool => $this->callPrintingApi(new UpdateArt4Method(), ['id' => '1', 'type' => 'album'])),
            ),
            'library.state@web' => fn(): bool => $this->agreeing(
                $this->flipState(...),
                fn(): bool => $this->flipsTheStateOf(AlbumAjaxHandler::class, 'album'),
                fn(): bool => $this->flipsTheStateOf(ArtistAjaxHandler::class, 'artist'),
                fn(): bool => $this->updatesTheState(AlbumRepositoryInterface::class, 'setSongsEnabled', static fn() => Album::update_enabled(false, 1)),
                fn(): bool => $this->updatesTheState(ArtistRepositoryInterface::class, 'setChildrenEnabled', static fn() => Artist::update_enabled(false, 1)),
            ),
            'library.enable_disabled@web' => fn(): bool => $this->agreeing(
                $this->enableDisabled(...),
                fn(): bool => $this->opensThePage(ShowDisabledAction::class),
            ),
            'library.delete@web' => fn(): bool => $this->agreeing(
                $this->confirmDelete(...),
                $this->confirmDeleteOfAnAlbum(...),
                $this->confirmDeleteOfADisk(...),
                $this->confirmDeleteOfAnArtist(...),
            ),
            'library.delete@api' => $this->deleteThroughApi(...),
            'library.catalog_remove@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->removeFromCatalogThroughApi(fn(string $file): bool => $this->callApi(new CatalogFile8Method($this->config, $this->privilegeChecker), ['catalog' => '1', 'file' => $file, 'task' => 'remove'])),
                fn(): bool => $this->removeFromCatalogThroughApi(fn(string $file): bool => $this->callApi(new CatalogFile5Method($this->config, $this->privilegeChecker, new Psr17Factory()), ['catalog' => '1', 'file' => $file, 'task' => 'remove'])),
                fn(): bool => $this->removeFromCatalogThroughApi(fn(string $file): bool => $this->callPrintingApi(new CatalogFile4Method(), ['catalog' => '1', 'file' => $file, 'task' => 'remove'])),
                fn(): bool => $this->removeFromCatalogThroughApi(fn(string $file): bool => $this->callApi($this->build(CatalogFolder8Method::class), ['catalog' => '1', 'folder' => dirname($file), 'task' => 'remove'])),
            ),
            'library.disabled@web' => fn(): bool => $this->agreeing(
                $disabled,
                $this->browseKeepsTheDisabled(...),
                fn(): bool => $this->withRow('artist', ['id' => 1, 'name' => 'Artist', 'enabled' => 0], fn(): bool => new Artist(1)->isVisible($this->viewer)),
            ),
            'library.disabled@api' => $disabled,
            'library.artist_info@web' => fn(): bool => $this->opensThePage(UpdateFromMusicBrainzAction::class),
            'library.artist_info@api' => fn(): bool => $this->agreeing(
                fn(): bool => $this->updateArtistInfoThroughApi(fn(ModelFactoryInterface $modelFactory): bool => $this->callApi($this->build(UpdateArtistInfo8Method::class, ['modelFactory' => $modelFactory]), ['filter' => '1'])),
                fn(): bool => $this->updateArtistInfoThroughApi(fn(ModelFactoryInterface $modelFactory): bool => $this->callApi($this->build(UpdateArtistInfo5Method::class, ['modelFactory' => $modelFactory]), ['id' => '1'])),
                fn(): bool => $this->updateArtistInfoThroughApi(fn(): bool => $this->callPrintingApi(new UpdateArtistInfo4Method(), ['id' => '1'])),
            ),
            'library.folder_delete@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->isLetThrough(fn(): ?ResponseInterface => $this->build(FolderDeleteAction::class)->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())),
                $this->confirmDeleteOfAFolder(...),
            ),
            'library.song_stats@web' => fn(): bool => $this->viewAnswers(SongViewAdapter::class . '::canDisplayStats'),
            'library.export@web' => fn(): bool => $this->agreeing(
                fn(): bool => $this->opensThePage(ExportShowAction::class),
                $this->exportCatalog(...),
            ),
        ];
    }

    /**
     * Whether a browse of songs leaves the disabled ones in, the filter built for the viewer
     */
    private function browseKeepsTheDisabled(): bool
    {
        $query = new Query(null, false);
        if ($this->viewer instanceof User) {
            $query->set_user_id($this->viewer);
        }

        $query->set_type('song');
        $sql = (string) new ReflectionMethod(Query::class, '_get_filter_sql')->invoke($query);

        return !str_contains($sql, WithdrawnFilter::condition('song'));
    }

    private function confirmDelete(): bool
    {
        $requestParser = $this->validForm();
        $requestParser->method('getFromRequest')->willReturn('1');

        $deleted = false;
        $deleter = $this->createStub(SongDeleterInterface::class);
        $deleter->method('delete')->willReturnCallback(static function () use (&$deleted): bool {
            $deleted = true;

            return true;
        });

        $action = new ConfirmDeleteAction(
            $requestParser,
            $this->config,
            $this->createStub(UiInterface::class),
            $this->createModelFactory(),
            $deleter,
            $this->createStub(DeletionUrlResolverInterface::class)
        );

        return $this->isLetThrough(fn(): ?ResponseInterface => $action->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())) && $deleted;
    }

    private function confirmDeleteOfADisk(): bool
    {
        $deleted = false;
        $deleter = $this->createStub(AlbumDiskDeleterInterface::class);
        $deleter->method('delete')->willReturnCallback(static function () use (&$deleted): bool {
            $deleted = true;

            return false;
        });

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createAlbumDisk')->willReturn($this->ownedBy(AlbumDisk::class));
        $modelFactory->method('createAlbum')->willReturn($this->ownedBy(Album::class));

        return $this->confirmsTheDeletion(ConfirmDeleteDiskAction::class, ['modelFactory' => $modelFactory, 'albumDiskDeleter' => $deleter], $deleted);
    }

    private function confirmDeleteOfAFolder(): bool
    {
        $deleted = false;
        $deleter = $this->createStub(FolderDeleterInterface::class);
        $deleter->method('delete')->willReturnCallback(static function () use (&$deleted): void {
            $deleted = true;
        });

        $folder               = $this->ownedBy(Folder::class);
        $folder->object_count = 0;

        $folderRepository = $this->createStub(FolderRepositoryInterface::class);
        $folderRepository->method('findById')->willReturn($folder);

        return $this->confirmsTheDeletion(FolderConfirmDeleteAction::class, ['folderRepository' => $folderRepository, 'folderDeleter' => $deleter], $deleted);
    }

    private function confirmDeleteOfAnAlbum(): bool
    {
        $deleted = false;
        $deleter = $this->createStub(AlbumDeleterInterface::class);
        $deleter->method('delete')->willReturnCallback(static function () use (&$deleted): void {
            $deleted = true;
        });

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createAlbum')->willReturn($this->ownedBy(Album::class));

        return $this->confirmsTheDeletion(AlbumConfirmDeleteAction::class, ['modelFactory' => $modelFactory, 'albumDeleter' => $deleter], $deleted);
    }

    private function confirmDeleteOfAnArtist(): bool
    {
        $deleted = false;
        $deleter = $this->createStub(ArtistDeleterInterface::class);
        $deleter->method('remove')->willReturnCallback(static function () use (&$deleted): void {
            $deleted = true;
        });

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createArtist')->willReturn($this->ownedBy(Artist::class));

        return $this->confirmsTheDeletion(ArtistConfirmDeleteAction::class, ['modelFactory' => $modelFactory, 'artistDeleter' => $deleter], $deleted);
    }

    /**
     * Whether a deletion page of the library got its item to the deleter
     *
     * @param class-string<ApplicationActionInterface> $action
     * @param array<string, mixed> $built constructor arguments by parameter name
     */
    private function confirmsTheDeletion(string $action, array $built, bool &$deleted): bool
    {
        $requestParser = $this->validForm();
        $requestParser->method('getFromRequest')->willReturn('1');

        return $this->isLetThrough(
            fn(): ?ResponseInterface => $this->build($action, [...$built, 'requestParser' => $requestParser])
                ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
        ) && $deleted;
    }

    /**
     * A factory handing out that song, or one uploaded by the item owner of the current role
     */
    private function createModelFactory(?Song $song = null): ModelFactoryInterface
    {
        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createSong')->willReturn($song ?? $this->createSong());

        return $modelFactory;
    }

    /**
     * A song uploaded by the item owner of the current role, that the viewer may see
     */
    private function createSong(): Song&Stub
    {
        $song = $this->createStub(Song::class);
        $song->method('isNew')->willReturn(false);
        $song->method('get_user_owner')->willReturn($this->ownerId());
        $song->method('getCatalogId')->willReturn(1);
        $song->method('getId')->willReturn(1);
        $song->method('isShownTo')->willReturn(true);
        $song->method('get_lyrics')->willReturn([]);

        return $song;
    }

    /**
     * A deleter telling whether the song reached it, which only happens past the check
     *
     * @param-out bool $deleted
     */
    private function createSongDeleter(?bool &$deleted): SongDeleterInterface
    {
        $deleted = false;
        $deleter = $this->createStub(SongDeleterInterface::class);
        $deleter->method('delete')->willReturnCallback(static function () use (&$deleted): bool {
            $deleted = true;

            return true;
        });

        return $deleter;
    }

    private function deleteThroughApi(): bool
    {
        $deleter = $this->createSongDeleter($deleted);

        return $this->callApi(new SongDeleteMethod($this->createModelFactory(), $deleter), ['filter' => '1']) && $deleted;
    }

    private function disabledSong(): Song
    {
        $song          = $this->createStub(Song::class);
        $song->enabled = false;

        return $song;
    }

    /**
     * An allowed account gets the confirmation, here that no song was picked
     */
    private function enableDisabled(): bool
    {
        $confirmed = false;
        $ui        = $this->createStub(UiInterface::class);
        $ui->method('showConfirmation')->willReturnCallback(static function () use (&$confirmed): void {
            $confirmed = true;
        });

        return $this->isLetThrough(
            fn(): ?ResponseInterface => new EnableDisabledAction($ui, $this->config)->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
        ) && $confirmed;
    }

    /**
     * The catalog is only exported past the check; the action ends the output buffer it finds, so it gets one
     */
    private function exportCatalog(): bool
    {
        $exported = false;
        $exporter = $this->createStub(CatalogExporterInterface::class);
        $exporter->method('export')->willReturnCallback(static function () use (&$exported): void {
            $exported = true;
        });

        $exportFactory = $this->createStub(CatalogExportFactoryInterface::class);
        $exportFactory->method('createFromExportType')->willReturn($exporter);

        $level = ob_get_level();
        ob_start();
        try {
            return $this->isLetThrough(
                fn(): ?ResponseInterface => $this->build(ExportAction::class, ['catalogExportFactory' => $exportFactory])
                    ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
            ) && $exported;
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    /**
     * The handler answers with the new state button, or with nothing at all when it refuses
     */
    private function flipState(): bool
    {
        // the ajax endpoint needs a session, so nobody signed in never reaches the handler
        if (!$this->viewer instanceof User) {
            return false;
        }

        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturn('flip_state');

        ob_start();
        try {
            new SongAjaxHandler($requestParser)->handle($this->viewer);
        } finally {
            $output = (string) ob_get_clean();
        }

        return str_contains($output, 'button_flip_state');
    }

    /**
     * The handler of an album or artist answers with the new state button, or with nothing when it refuses
     *
     * @param class-string $handler
     */
    private function flipsTheStateOf(string $handler, string $type): bool
    {
        // the ajax endpoint needs a session, so nobody signed in never reaches the handler
        if (!$this->viewer instanceof User) {
            return false;
        }

        $viewer        = $this->viewer;
        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturnCallback(static function (string $name): string {
            if ($name === 'action') {
                return 'flip_state';
            }

            return '1';
        });

        ob_start();
        try {
            $this->withRow($type, ['id' => 1, 'name' => 'Item', 'enabled' => 1], fn() => $this->build($handler, ['requestParser' => $requestParser])->handle($viewer));
        } finally {
            $output = (string) ob_get_clean();
        }

        return str_contains($output, 'button_flip_state_' . $type);
    }

    /**
     * The art of an existing album is only searched for past the check; the stubbed search finds none, which the
     * method answers with an error of its own, so it judges every error itself
     *
     * @param Closure(ApiOutputInterface): bool $call calls the method with the output given
     */
    private function gatherArtThroughApi(Closure $call): bool
    {
        $searched  = false;
        $collector = $this->createStub(ArtCollectorInterface::class);
        $collector->method('collect')->willReturnCallback(static function () use (&$searched): array {
            $searched = true;

            return [];
        });
        $this->provide([ArtCollectorInterface::class => $collector]);

        return $this->withRow('album', ['id' => 1, 'name' => 'Album'], fn(): bool => $call($this->createStub(ApiOutputInterface::class))) && $searched;
    }

    /**
     * A stub of a library item uploaded by the item owner of the current role
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T&Stub
     */
    private function ownedBy(string $class): object
    {
        $item = $this->createStub($class);
        $item->method('isNew')->willReturn(false);
        $item->method('get_user_owner')->willReturn($this->ownerId());
        $item->method('getId')->willReturn(1);

        return $item;
    }

    /**
     * The row of a song is only drawn again past the check of the edit dialog, where it is stopped
     */
    private function refreshTheEditedRow(): bool
    {
        $drawn      = false;
        $guiFactory = $this->createStub(GuiFactoryInterface::class);
        $guiFactory->method('createSongRowView')->willReturnCallback(static function () use (&$drawn): never {
            $drawn = true;

            throw new LogicException('stopped at the row');
        });

        $loader = $this->createStub(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturn($this->createSong());

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['type' => 'song_row', 'id' => '1']);
        $request->method('getParsedBody')->willReturn(['id' => '1']);

        try {
            $this->build(RefreshUpdatedAction::class, ['libraryItemLoader' => $loader, 'guiFactory' => $guiFactory])->run($request, $this->gatekeeper());
        } catch (LogicException) {
            return $drawn;
        }

        return $drawn;
    }

    /**
     * A song of an existing file in a local catalog is only removed past the checks
     *
     * @param Closure(string): bool $call calls the method on the file given
     */
    private function removeFromCatalogThroughApi(Closure $call): bool
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'song');
        $this->provide([SongDeleterInterface::class => $this->createSongDeleter($deleted)]);

        $songRepository = $this->createStub(SongRepositoryInterface::class);
        $songRepository->method('findIdByFile')->willReturn(1);
        $songRepository->method('getRow')->willReturn(['id' => 1, 'file' => $file, 'album' => 1]);
        $songRepository->method('getIdsByFilePrefix')->willReturn([1]);
        $this->provide([SongRepositoryInterface::class => $songRepository]);

        try {
            return $this->withRow('catalog', ['id' => 1, 'catalog_type' => 'local', 'gather_types' => 'music'], fn(): bool => $call($file)) && $deleted;
        } finally {
            unlink($file);
        }
    }

    private function saveLyrics(): bool
    {
        $requestParser = $this->validForm();
        $requestParser->method('getFromRequest')->willReturn('1');

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn(['lyrics_action' => 'save', 'lyrics' => 'la la']);

        ob_start();
        try {
            new ShowLyricsAction($requestParser, $this->createStub(UiInterface::class), $this->createModelFactory())
                ->run($request, $this->gatekeeper());
        } catch (AccessDeniedException|ObjectNotFoundException) {
            return false;
        } finally {
            ob_end_clean();
        }

        return true;
    }

    /**
     * The artist is only looked up on last.fm past the check; last.fm failing still leaves the method its answer
     *
     * @param Closure(ModelFactoryInterface): bool $call calls the method built with the model factory given
     */
    private function updateArtistInfoThroughApi(Closure $call): bool
    {
        $asked  = false;
        $lastFm = $this->createStub(LastFmQueryInterface::class);
        $lastFm->method('getLastFmResults')->willReturnCallback(static function () use (&$asked): never {
            $asked = true;

            throw new LastFmQueryFailedException();
        });
        $this->provide([LastFmQueryInterface::class => $lastFm]);

        $artist = $this->createStub(Artist::class);
        $artist->method('isNew')->willReturn(false);

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createArtist')->willReturn($artist);

        // the information itself is read from the artist the model builds, not from the factory
        return $this->withRow('artist', ['id' => 1, 'name' => 'Artist'], fn(): bool => $call($modelFactory)) && $asked;
    }

    private function updateFromTags(): bool
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['song_id' => '1']);

        $updater = $this->createStub(SingleItemUpdaterInterface::class);
        $updater->method('update')->willReturn('');

        ob_start();
        try {
            new UpdateFromTagsAction($this->createModelFactory(), $this->createStub(UiInterface::class), $this->config, $updater)
                ->run($request, $this->gatekeeper());
        } catch (AccessDeniedException) {
            return false;
        } finally {
            ob_end_clean();
        }

        return true;
    }

    /**
     * The songs of an existing album are only read again past the check
     *
     * @param Closure(): bool $call calls the method
     */
    private function updateFromTagsThroughApi(Closure $call): bool
    {
        $read           = false;
        $songRepository = $this->createStub(SongRepositoryInterface::class);
        $songRepository->method('getByAlbum')->willReturnCallback(static function () use (&$read): array {
            $read = true;

            return [];
        });
        $this->provide([SongRepositoryInterface::class => $songRepository]);

        return $this->withRow('album', ['id' => 1, 'name' => 'Album'], $call) && $read;
    }

    /**
     * Whether a page updating an album, a disk or an artist from its tags got as far as the update
     *
     * @param class-string<ApplicationActionInterface> $action
     * @param class-string $itemClass
     */
    private function updatesFromTags(string $action, string $create, string $itemClass, string $parameter): bool
    {
        $updated = false;
        $updater = $this->createStub(SingleItemUpdaterInterface::class);
        $updater->method('update')->willReturnCallback(static function () use (&$updated): string {
            $updated = true;

            return '';
        });

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method($create)->willReturn($this->ownedBy($itemClass));

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn([$parameter => '1']);

        ob_start();
        try {
            $this->build($action, ['modelFactory' => $modelFactory, 'singleItemUpdater' => $updater])->run($request, $this->gatekeeper());
        } catch (AccessDeniedException) {
            return false;
        } finally {
            ob_end_clean();
        }

        return $updated;
    }

    /**
     * Whether a field of a song uploaded by the item owner of the role reached the repository past the song's check
     *
     * @param Closure(): mixed $update
     */
    private function updatesTheSong(Closure $update): bool
    {
        $written        = false;
        $songRepository = $this->createStub(SongRepositoryInterface::class);
        $songRepository->method('findOwnerId')->willReturn($this->ownerId());
        $songRepository->method('setField')->willReturnCallback(static function () use (&$written): bool {
            $written = true;

            return true;
        });
        $songRepository->method('setDataField')->willReturnCallback(static function () use (&$written): bool {
            $written = true;

            return true;
        });
        $this->provide([SongRepositoryInterface::class => $songRepository]);

        // the owner of each song is kept for the whole run, and every case hands its own
        new ReflectionProperty(Song::class, '_owner_cache')->setValue(null, []);
        $update();

        return $written;
    }

    /**
     * Whether an album or artist got its new state written to the repository past the model's check
     *
     * @param class-string $repository
     * @param Closure(): mixed $update
     */
    private function updatesTheState(string $repository, string $method, Closure $update): bool
    {
        $written = false;
        $stub    = $this->createStub($repository);
        $stub->method($method)->willReturnCallback(static function () use (&$written): void {
            $written = true;
        });
        $this->provide([$repository => $stub]);
        $update();

        return $written;
    }
}
