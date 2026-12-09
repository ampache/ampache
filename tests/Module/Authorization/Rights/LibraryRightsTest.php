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

use Ampache\Module\Api\Ajax\Handler\SongAjaxHandler;
use Ampache\Module\Api\Method\Api8\CatalogFile8Method;
use Ampache\Module\Api\Method\Api8\UpdateArt8Method;
use Ampache\Module\Api\Method\Api8\UpdateFromTags8Method;
use Ampache\Module\Api\Method\SongDeleteMethod;
use Ampache\Module\Application\Admin\Catalog\EnableDisabledAction;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Exception\ObjectNotFoundException;
use Ampache\Module\Application\Song\ConfirmDeleteAction;
use Ampache\Module\Application\Song\ShowLyricsAction;
use Ampache\Module\Application\Song\UpdateFromTagsAction;
use Ampache\Module\Catalog\SingleItemUpdaterInterface;
use Ampache\Module\Database\Search\WithdrawnFilter;
use Ampache\Module\Song\Deletion\SongDeleterInterface;
use Ampache\Module\Util\DeletionUrlResolverInterface;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Override;
use PHPUnit\Framework\MockObject\Stub;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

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
    protected static function unprobed(): array
    {
        return [
            'library.art@web',
            'library.disabled@subsonic',
        ];
    }

    #[Override]
    protected function probes(): array
    {
        $disabled = fn(): bool => WithdrawnFilter::seesWithdrawn($this->viewer?->getId());

        return [
            'library.edit@web' => fn(): bool => $this->editSong([]) !== null,
            'library.lyrics@web' => $this->saveLyrics(...),
            'library.update_from_tags@web' => $this->updateFromTags(...),
            'library.update_from_tags@api' => fn(): bool => $this->callApi(new UpdateFromTags8Method($this->privilegeChecker), []),
            'library.art@api' => fn(): bool => $this->callApi(new UpdateArt8Method($this->privilegeChecker), []),
            'library.state@web' => $this->flipState(...),
            'library.enable_disabled@web' => $this->enableDisabled(...),
            'library.delete@web' => $this->confirmDelete(...),
            'library.delete@api' => fn(): bool => $this->callApi(
                new SongDeleteMethod($this->createModelFactory(), $this->createStub(SongDeleterInterface::class)),
                ['filter' => '1']
            ),
            // the file does not exist, which an allowed account is only told once past the checks
            'library.catalog_remove@api' => fn(): bool => $this->callApi(
                new CatalogFile8Method($this->config, $this->privilegeChecker),
                ['catalog' => '1', 'file' => '/nonexistent/song.mp3', 'task' => 'remove']
            ),
            'library.disabled@web' => $disabled,
            'library.disabled@api' => $disabled,
        ];
    }

    private function confirmDelete(): bool
    {
        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('verifyForm')->willReturn(true);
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

    private function saveLyrics(): bool
    {
        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('getFromRequest')->willReturn('1');
        $requestParser->method('verifyForm')->willReturn(true);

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
}
