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

use Ampache\Module\Application\Broadcast\DeleteAction;
use Ampache\Module\Util\RequestParserInterface;
use Ampache\Module\Util\UiInterface;
use Ampache\Repository\Model\Broadcast;
use Ampache\Repository\Model\ModelFactoryInterface;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The broadcast rows of the rights matrix against the guards that decide them
 */
class BroadcastRightsTest extends AbstractRightsProbeTestCase
{
    #[Override]
    protected static function category(): RightCategoryEnum
    {
        return RightCategoryEnum::BROADCAST;
    }

    #[Override]
    protected static function unprobed(): array
    {
        return [
            'broadcast.start@web',
        ];
    }

    #[Override]
    protected function probes(): array
    {
        return [
            'broadcast.delete@web' => $this->deleteOnTheWeb(...),
        ];
    }

    /**
     * The broadcast stands for one of the item owner of the role; an allowed account gets the page
     */
    private function deleteOnTheWeb(): bool
    {
        $broadcast = $this->createStub(Broadcast::class);
        $broadcast->method('get_user_owner')->willReturn($this->ownerId());

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createBroadcast')->willReturn($broadcast);

        $requestParser = $this->createStub(RequestParserInterface::class);
        $requestParser->method('verifyForm')->willReturn(true);

        return $this->reachesTheHeader(
            fn(UiInterface $ui): ?ResponseInterface => new DeleteAction($requestParser, $this->config, $ui, $modelFactory)
                ->run($this->createStub(ServerRequestInterface::class), $this->gatekeeper())
        );
    }
}
