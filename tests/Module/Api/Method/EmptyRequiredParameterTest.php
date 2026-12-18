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

namespace Ampache\Module\Api\Method;

use Ampache\Config\AmpConfig;
use Ampache\Config\ConfigContainerInterface;
use Ampache\Config\ConfigurationKeyEnum;
use Ampache\MockeryTestCase;
use Ampache\Module\Api\Authentication\GatekeeperInterface;
use Ampache\Module\Api\Method\Exception\RequestParamMissingException;
use Ampache\Module\Api\Output\ApiOutputInterface;
use Ampache\Module\Authorization\Check\PrivilegeCheckerInterface;
use Ampache\Repository\Model\User;
use Mockery;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;
use ReflectionNamedType;

class EmptyRequiredParameterTest extends MockeryTestCase
{
    private mixed $demoMode;
    private mixed $mailEnable;

    /**
     * @return array<string, array{0: class-string, 1: int, 2: string, 3: list<string>}>
     */
    public static function handlerProvider(): array
    {
        $cases = [
            [DemocraticMethod::class, 6, ['method']],
            [GenreAlbumsMethod::class, 6, ['filter']],
            [GenreArtistsMethod::class, 6, ['filter']],
            [GenreMethod::class, 6, ['filter']],
            [GenreSongsMethod::class, 6, ['filter']],
            [GetLyricsMethod::class, 6, ['filter']],
            [IndexMethod::class, 6, ['type']],
            [ListMethod::class, 6, ['type']],
            [LabelArtistsMethod::class, 6, ['filter']],
            [LabelMethod::class, 6, ['filter']],
            [LicenseMethod::class, 6, ['filter']],
            [LicenseSongsMethod::class, 6, ['filter']],
            [LiveStreamMethod::class, 6, ['filter']],
            [LiveStreamDeleteMethod::class, 6, ['filter']],
            [LiveStreamEditMethod::class, 6, ['filter']],
            [LostPasswordMethod::class, 6, ['auth']],
            [PlayerMethod::class, 6, ['filter']],
            [PlaylistCreateMethod::class, 6, ['name']],
            [PlaylistDeleteMethod::class, 6, ['filter']],
            [PlaylistEditMethod::class, 6, ['filter']],
            [PlaylistHashMethod::class, 6, ['filter']],
            [PlaylistMethod::class, 6, ['filter']],
            [PlaylistSongsMethod::class, 6, ['filter']],
            [PodcastEditMethod::class, 6, ['filter']],
            [PodcastEpisodeDeleteMethod::class, 6, ['filter']],
            [PodcastEpisodeMethod::class, 6, ['filter']],
            [PodcastMethod::class, 6, ['filter']],
            [PreferenceDeleteMethod::class, 6, ['filter']],
            [GetBookmarkMethod::class, 6, ['filter', 'type']],
            [GetExternalMetadataMethod::class, 6, ['type', 'filter']],
            [GetSimilarMethod::class, 6, ['type', 'filter']],
            [LiveStreamCreateMethod::class, 6, ['name', 'codec', 'url', 'catalog']],
            [PodcastCreateMethod::class, 6, ['url', 'catalog']],
            [PreferenceCreateMethod::class, 6, ['filter', 'type', 'default', 'category']],
            [PreferenceEditMethod::class, 6, ['filter', 'value']],
            [LocalplayMethod::class, 6, ['command']],
            [PlaylistRemoveSongMethod::class, 6, ['filter']],
            [Api6\Flag6Method::class, 6, ['type', 'id', 'flag']],
            [Api6\GetArt6Method::class, 6, ['id', 'type']],
            [Api6\PlaylistAdd6Method::class, 6, ['filter', 'id', 'object_type']],
            [Api6\PlaylistAddSong6Method::class, 6, ['filter', 'song']],
            [Api6\GetIndexes6Method::class, 6, ['type']],
            [Api5\Followers5Method::class, 5, ['username']],
            [Api5\Following5Method::class, 5, ['username']],
            [Api5\GetIndexes5Method::class, 5, ['type']],
            [Api5\LabelArtists5Method::class, 5, ['filter']],
            [Api5\LicenseSongs5Method::class, 5, ['filter']],
            [Api5\Localplay5Method::class, 5, ['command']],
            [Api5\PlaylistCreate5Method::class, 5, ['name']],
            [Api5\PlaylistEdit5Method::class, 5, ['filter']],
            [Api5\GetArt5Method::class, 5, ['id', 'type']],
            [Api5\GetBookmark5Method::class, 5, ['filter', 'type']],
            [Api5\GetSimilar5Method::class, 5, ['type', 'filter']],
            [Api5\PlaylistAddSong5Method::class, 5, ['filter', 'song']],
            [Api5\PreferenceCreate5Method::class, 5, ['filter', 'type', 'default', 'category']],
            [Api5\PreferenceEdit5Method::class, 5, ['filter', 'value']],
            [Api5\Flag5Method::class, 5, ['type', 'id', 'flag']],
        ];

        $provided = [];
        foreach ($cases as [$class, $version, $params]) {
            foreach ($params as $param) {
                $short                                      = substr(strrchr($class, '\\'), 1);
                $provided[sprintf('%s %s', $short, $param)] = [$class, $version, $param, $params];
            }
        }

        return $provided;
    }

    /**
     * @param class-string $class
     * @param list<string> $params
     */
    #[DataProvider(methodName: 'handlerProvider')]
    public function testEmptyValueIsMissingBelowApi8(string $class, int $version, string $param, array $params): void
    {
        AmpConfig::set('mail_enable', true, true);
        AmpConfig::set('demo_mode', false, true);

        $input = ['api_format' => 'json', 'auth' => 'some-auth'];
        foreach ($params as $name) {
            $input[$name] = '1';
        }
        $input[$param] = '';

        try {
            $this->invoke($class, $input, $version);
            $this->fail('expected RequestParamMissingException');
        } catch (RequestParamMissingException $exception) {
            $this->assertSame(sprintf('Bad Request: %s', $param), $exception->getMessage());
        }
    }

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->mailEnable = AmpConfig::get('mail_enable');
        $this->demoMode   = AmpConfig::get('demo_mode');
    }

    #[Override]
    protected function tearDown(): void
    {
        AmpConfig::set('mail_enable', $this->mailEnable, true);
        AmpConfig::set('demo_mode', $this->demoMode, true);

        parent::tearDown();
    }

    /**
     * @param class-string $class
     * @param array<string, string> $input
     */
    private function invoke(string $class, array $input, int $version): void
    {
        $privilege = Mockery::mock(PrivilegeCheckerInterface::class);
        $privilege->shouldReceive('check')->andReturnTrue();

        $config = Mockery::mock(ConfigContainerInterface::class);
        $config->shouldReceive('get')->andReturnUsing(static fn(mixed $key): bool => $key !== ConfigurationKeyEnum::SIMPLE_USER_MODE);
        $config->shouldReceive('getBool')->andReturnTrue();
        $config->shouldReceive('getInt')->andReturn(1);
        $config->shouldReceive('getArray')->andReturn([]);

        $arguments = [];
        $reflected = new ReflectionClass($class);
        foreach ($reflected->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type        = $parameter->getType();
            $name        = ($type instanceof ReflectionNamedType) ? $type->getName() : '';
            $arguments[] = match (true) {
                $name === PrivilegeCheckerInterface::class => $privilege,
                $name === ConfigContainerInterface::class => $config,
                $name !== '' && !$type->isBuiltin() => Mockery::mock($name)->shouldIgnoreMissing(),
                default => $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : '',
            };
        }

        $user         = Mockery::mock(User::class)->shouldIgnoreMissing();
        $user->access = 100;

        /** @var MethodInterface $subject */
        $subject = $reflected->newInstanceArgs($arguments);
        $subject->handle(
            Mockery::mock(GatekeeperInterface::class)->shouldIgnoreMissing(),
            Mockery::mock(ResponseInterface::class)->shouldIgnoreMissing(),
            Mockery::mock(ApiOutputInterface::class)->shouldIgnoreMissing(),
            $input,
            $user,
            $version
        );
    }
}
