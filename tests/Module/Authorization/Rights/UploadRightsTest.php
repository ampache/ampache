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

use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Edit\EditObjectAction;
use Ampache\Module\Api\Method\Api8\Upload8Method;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Upload\DefaultAction;
use Ampache\Module\Database\Query\BrowseFactoryInterface;
use Ampache\Module\Song\UploaderRefilingResolver;
use Ampache\Module\Util\AjaxUriRetrieverInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Module\Util\Upload;
use Ampache\Repository\LabelRepositoryInterface;
use Ampache\Repository\Model\LibraryItemLoaderInterface;
use Ampache\Repository\Model\Song;
use Ampache\Repository\Model\User;
use Ampache\Repository\ShareRepositoryInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;

/**
 * The upload rows of the rights matrix against the guards that decide them
 */
class UploadRightsTest extends AbstractRightsProbeTestCase
{
    #[Override]
    protected static function category(): RightCategoryEnum
    {
        return RightCategoryEnum::UPLOAD;
    }

    #[Override]
    protected static function unprobed(): array
    {
        return [
            'upload.new_genres@web',
        ];
    }

    #[Override]
    protected static function unprobedGuards(): array
    {
        return [
            'upload.send@web' => [
                Upload::class . '::process' => 'loads the upload catalog with Catalog::create_from_id(), straight from the database, before its check is told apart',
            ],
            // refileWithTheResolver() still runs it for the uploader, the one account it filters
            'upload.refile@web' => [
                UploaderRefilingResolver::class . '::resolve' => 'only an uploader below content manager goes through it, a content manager files the song past it',
            ],
        ];
    }

    #[Override]
    protected function probes(): array
    {
        return [
            'upload.send@web' => $this->showUploadPage(...),
            'upload.send@api' => $this->uploadThroughApi(...),
            'upload.refile@web' => fn(): bool => $this->agreeing(
                fn(): bool => (int) ($this->editSong(['artist' => '99'])['artist'] ?? 0) === 99,
                $this->refileWithTheResolver(...),
            ),
        ];
    }

    /**
     * Saves the edit dialog of an uploaded song with the real refiling resolver, filing it under an artist the
     * viewer uploaded; true once the song was saved under that artist
     */
    private function refileWithTheResolver(): bool
    {
        $saved = null;
        $song  = $this->createStub(Song::class);
        $song->method('get_user_owner')->willReturn($this->ownerId());
        $song->method('update')->willReturnCallback(static function (array $data) use (&$saved): int {
            $saved = $data;

            return 1;
        });

        $loader = $this->createStub(LibraryItemLoaderInterface::class);
        $loader->method('load')->willReturn($song);

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn(['type' => 'song_row', 'id' => '1']);
        $request->method('getParsedBody')->willReturn(['id' => '1', 'artist' => '99']);

        $factory = new Psr17Factory();
        $action  = new EditObjectAction(
            $this->config,
            $this->createStub(LabelRepositoryInterface::class),
            $loader,
            new NullLogger(),
            $factory,
            $this->createStub(ShareRepositoryInterface::class),
            $this->createStub(BrowseFactoryInterface::class),
            $factory,
            new UploaderRefilingResolver(new NullLogger())
        );

        $this->withRow('artist', ['id' => 99, 'user' => self::VIEWER, 'name' => 'Uploaded'], fn(): ?ResponseInterface => $action->run($request, $this->gatekeeper()));

        return (int) ($saved['artist'] ?? 0) === 99;
    }

    private function showUploadPage(): bool
    {
        ob_start();
        try {
            new DefaultAction($this->config, $this->createStub(UiInterface::class), $this->createStub(AjaxUriRetrieverInterface::class))
                ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper());
        } catch (AccessDeniedException) {
            return false;
        } finally {
            ob_end_clean();
        }

        return true;
    }

    /**
     * A refused account gets an error answer; an allowed one goes on to ask for the file it did not send
     */
    private function uploadThroughApi(): bool
    {
        // ApiHandler answers a request without a session before any method is reached
        if (!$this->viewer instanceof User) {
            return false;
        }

        try {
            new Upload8Method(new NullLogger())->handle(
                $this->createStub(GatekeeperInterface::class),
                new Psr17Factory()->createResponse(),
                $this->createStub(ApiOutputInterface::class),
                [],
                $this->viewer,
                8
            );
        } catch (RequestParamMissingException) {
            return true;
        }

        return false;
    }
}
