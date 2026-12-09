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

use Ampache\Gui\Browse\ListRenderer\VideoListRenderer;
use Ampache\Module\Api\Method\VideoMethod;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Repository\Model\ModelFactoryInterface;
use Ampache\Repository\Model\Video;
use Override;

/**
 * The video rows of the rights matrix against the guards that decide them
 */
class VideoRightsTest extends AbstractRightsProbeTestCase
{
    #[Override]
    protected static function category(): RightCategoryEnum
    {
        return RightCategoryEnum::VIDEO;
    }

    #[Override]
    protected static function interfaceUnprobed(): array
    {
        return [
            VideoListRenderer::class . '::renderRow' => self::RENDERS_A_ROW,
        ];
    }

    #[Override]
    protected static function unprobed(): array
    {
        return [
            'video.see@web',
            'video.see@subsonic',
            'video.delete@web',
        ];
    }

    #[Override]
    protected function probes(): array
    {
        return [
            'video.see@api' => $this->seeThroughApi(...),
            'video.edit@web' => fn(): bool => $this->saveTheEditDialog('video_row', $this->createStub(Video::class)),
        ];
    }

    /**
     * The video is only listed past the check; a refused account gets an error answer instead
     */
    private function seeThroughApi(): bool
    {
        $shown  = false;
        $output = $this->createStub(ApiOutputInterface::class);
        $output->method('videos')->willReturnCallback(static function () use (&$shown): string {
            $shown = true;

            return '';
        });

        $video = $this->createStub(Video::class);
        $video->method('isNew')->willReturn(false);

        $modelFactory = $this->createStub(ModelFactoryInterface::class);
        $modelFactory->method('createVideo')->willReturn($video);

        return $this->callApi(new VideoMethod($this->config, $modelFactory), ['filter' => '1', 'auth' => ''], $output) && $shown;
    }
}
