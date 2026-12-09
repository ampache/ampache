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
use Ampache\Module\Api\Method\Api8\Upload8Method;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Application\Exception\AccessDeniedException;
use Ampache\Module\Application\Upload\DefaultAction;
use Ampache\Module\Util\AjaxUriRetrieverInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\User;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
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
    protected function probes(): array
    {
        return [
            'upload.send@web' => $this->showUploadPage(...),
            'upload.send@api' => $this->uploadThroughApi(...),
            'upload.refile@web' => fn(): bool => (int) ($this->editSong(['artist' => '99'])['artist'] ?? 0) === 99,
        ];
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
