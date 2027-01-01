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

namespace Ampache\Module\Art;

use Ampache\Config\AmpConfig;
use Ampache\Repository\ImageRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

class ArtFitToMaxTest extends TestCase
{
    /** @var list<array{image: ?string, width: int, height: int, mime: string}> */
    private array $stored = [];

    public function testAFormCapsTheFileOnlyWhenNothingWillScaleIt(): void
    {
        AmpConfig::set('max_upload_size', 1048576, true);

        self::assertSame(0, Art::getUploadLimit('user'));

        AmpConfig::set('album_art_max_width', null, true);
        AmpConfig::set('album_art_max_height', null, true);

        self::assertSame(1048576, Art::getUploadLimit('user'));
    }

    public function testAJpegWiderThanTheMaxIsStoredScaledDown(): void
    {
        self::assertTrue((new Art(1, 'album'))->insert($this->image(1200, 1190, 'jpeg'), 'image/jpeg'));

        self::assertSame([1024, 1015, 'image/jpeg'], $this->storedShape());
    }

    public function testAnImageStillTooHeavyAfterScalingIsRefused(): void
    {
        AmpConfig::set('max_upload_size', 100, true);

        self::assertSame('max_upload_size', (new Art(1, 'album'))->insert($this->image(1200, 1200, 'jpeg'), 'image/jpeg'));
        self::assertSame([], $this->stored);
    }

    public function testArtOverTheDecodeLimitIsRefusedUnscaled(): void
    {
        self::assertSame('check_dimensions', (new Art(1, 'album'))->insert($this->image(4100, 4100, 'jpeg'), 'image/jpeg'));
        self::assertSame([], $this->stored);
    }

    public function testArtWithinTheMaxIsStoredUntouched(): void
    {
        $source = $this->image(800, 800, 'jpeg');

        self::assertTrue((new Art(1, 'album'))->insert($source, 'image/jpeg'));

        self::assertSame($source, $this->stored[0]['image']);
    }

    public function testATallPngIsScaledByItsHeightAndKeepsItsTransparency(): void
    {
        self::assertTrue((new Art(1, 'album'))->insert($this->image(600, 2048, 'png'), 'image/png'));

        self::assertSame([300, 1024, 'image/png'], $this->storedShape());
        $stored = imagecreatefromstring((string) $this->stored[0]['image']);
        self::assertNotFalse($stored);
        self::assertSame(127, imagecolorsforindex($stored, imagecolorat($stored, 0, 0))['alpha']);
    }

    public function testATransparentGifIsStoredAsATransparentPng(): void
    {
        self::assertTrue((new Art(1, 'album'))->insert($this->image(2048, 2048, 'gif'), 'image/gif'));

        self::assertSame([1024, 1024, 'image/png'], $this->storedShape());
        $stored = imagecreatefromstring((string) $this->stored[0]['image']);
        self::assertNotFalse($stored);
        self::assertSame(127, imagecolorsforindex($stored, imagecolorat($stored, 0, 0))['alpha']);
    }

    public function testTheBoundSideLandsExactlyOnTheMax(): void
    {
        AmpConfig::set('album_art_max_width', 500, true);
        AmpConfig::set('album_art_max_height', 500, true);

        self::assertTrue((new Art(1, 'album'))->insert($this->image(531, 531, 'jpeg'), 'image/jpeg'));

        self::assertSame([500, 500, 'image/jpeg'], $this->storedShape());
    }

    public function testThePerTypeMaxDecidesTheSize(): void
    {
        AmpConfig::set('artist_art_max_width', 500, true);

        self::assertTrue((new Art(1, 'artist'))->insert($this->image(1000, 1000, 'jpeg'), 'image/jpeg'));

        self::assertSame([500, 500, 'image/jpeg'], $this->storedShape());
    }

    public function testTheUploadLimitIsCheckedOnTheScaledImage(): void
    {
        $source = $this->image(2000, 2000, 'noise');
        AmpConfig::set('max_upload_size', intdiv(strlen($source), 2), true);

        self::assertTrue((new Art(1, 'album'))->insert($source, 'image/jpeg'));
        self::assertLessThan(strlen($source), strlen((string) $this->stored[0]['image']));
    }

    protected function setUp(): void
    {
        $image = $this->createMock(ImageRepositoryInterface::class);
        $image->method('replace')->willReturnCallback(
            function (?string $data, int $width, int $height, string $mime): void {
                $this->stored[] = ['image' => $data, 'width' => $width, 'height' => $height, 'mime' => $mime];
            }
        );
        $dic = $this->createMock(ContainerInterface::class);
        $dic->method('get')->willReturnMap([
            [ImageRepositoryInterface::class, $image],
            [ArtCleanupInterface::class, $this->createMock(ArtCleanupInterface::class)],
            [LoggerInterface::class, $this->createMock(LoggerInterface::class)],
        ]);
        $GLOBALS['dic'] = $dic;
        AmpConfig::set('album_art_max_width', 1024, true);
        AmpConfig::set('album_art_max_height', 1024, true);
        AmpConfig::set('max_upload_size', 0, true);
    }

    protected function tearDown(): void
    {
        foreach (['album_art_max_width', 'album_art_max_height', 'artist_art_max_width', 'max_upload_size'] as $key) {
            AmpConfig::set($key, null, true);
        }
    }

    private function image(int $width, int $height, string $type): string
    {
        $image = imagecreatetruecolor($width, $height);
        if ($type === 'gif') {
            // a palette image, as a gif file decodes to
            $image = imagecreate($width, $height);
        }

        if ($type === 'noise') {
            // random pixels do not compress, so the jpeg is as heavy as its size allows
            for ($y = 0; $y < $height; $y += 2) {
                for ($x = 0; $x < $width; $x += 2) {
                    imagesetpixel($image, $x, $y, random_int(0, 0xFFFFFF));
                }
            }
        }

        if ($type === 'png') {
            imagealphablending($image, false);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        }

        if ($type === 'gif') {
            imagecolortransparent($image, imagecolorallocate($image, 255, 0, 255));
        }

        ob_start();
        if ($type === 'png') {
            imagesavealpha($image, true);
            imagepng($image);
        } elseif ($type === 'gif') {
            imagegif($image);
        } else {
            imagejpeg($image, null, 95);
        }

        return (string) ob_get_clean();
    }

    /**
     * @return array{int, int, string}
     */
    private function storedShape(): array
    {
        self::assertCount(1, $this->stored);
        $size = getimagesizefromstring((string) $this->stored[0]['image']);
        self::assertNotFalse($size);
        // the row must describe the stored image, not the one that was sent
        self::assertSame([$size[0], $size[1]], [$this->stored[0]['width'], $this->stored[0]['height']]);

        return [$size[0], $size[1], $this->stored[0]['mime']];
    }
}
