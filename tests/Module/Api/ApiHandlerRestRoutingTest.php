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

namespace Ampache\Module\Api;

use Ampache\Config\ConfigContainerInterface;
use Ampache\Module\Authorization\Check\NetworkCheckerInterface;
use Ampache\Repository\UserRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Every documented REST path has to resolve to the RPC action docs/openapi.json maps it to.
 *
 * The REST rewrite hands `normalizeAction()` an (action, type, hasFilter) triple, so a resource missing from
 * the plural-to-singular maps (`licenses` was) turns `licenses/{id}` into an empty list and `licenses/{id}/songs`
 * into a lookup of song {id}. This derives the triple for the generic path shapes and checks the result.
 */
class ApiHandlerRestRoutingTest extends TestCase
{
    /**
     * Paths with their own rule in public/rest/.htaccess.dist, which never reach the generic shapes below
     *
     * @var array<string, string>
     */
    private const array DEDICATED_REWRITE = [
        '/playlist-folders/{playlist_folder_id}/items' => 'rewrites straight to playlist_folder_items',
        '/preferences' => 'preferences/(system|user) rewrites to {system|user}_preferences',
        '/search/{search_type}/rules' => 'handled by the {type}/(deleted|stats|search) rule',
        '/update' => 'rewritten to system_update',
    ];

    private ApiHandler $subject;

    /**
     * @return array<string, array{0: array<string, string>, 1: string, 2: array<string, string>}>
     */
    public static function pathSubResourceProvider(): array
    {
        return [
            'generator with no filter of its own' => [['action' => 'songs', 'filter' => 'playlist-generate'], '/rest/8/json/songs/playlist-generate', ['action' => 'playlist_generate']],
            'generator keeps a filter sent in the query' => [['action' => 'songs', 'filter' => '5'], '/rest/8/json/songs/playlist-generate/', ['action' => 'playlist_generate', 'filter' => '5']],
            'a real song id is untouched' => [['action' => 'songs', 'filter' => '5'], '/rest/8/json/songs/5', ['action' => 'songs', 'filter' => '5']],
            'other resources are untouched' => [['action' => 'albums', 'filter' => 'playlist-generate'], '/rest/8/json/albums/playlist-generate', ['action' => 'albums', 'filter' => 'playlist-generate']],
        ];
    }

    /**
     * @return array<string, array{0: string, 1: ?string, 2: bool, 3: string}>
     */
    public static function restRouteProvider(): array
    {
        $spec  = json_decode((string) file_get_contents(__DIR__ . '/../../../docs/openapi.json'), true);
        $cases = [];

        foreach ($spec['x-rpc-mappings'] as $route => $rpc) {
            $parts = explode(' ', (string) $route, 2);
            $verb  = count($parts) === 2 ? $parts[0] : 'GET';
            $path  = end($parts);
            if ($verb !== 'GET' || array_key_exists($path, self::DEDICATED_REWRITE) || preg_match('/action=(\w+)/', (string) $rpc, $mapped) !== 1) {
                continue;
            }

            $segments = array_values(array_filter(explode('/', $path), static fn(string $part): bool => $part !== ''));
            $isId     = static fn(string $part): bool => str_starts_with($part, '{');

            $triple = match (true) {
                count($segments) === 1 => [$segments[0], null, false],
                count($segments) === 2 && $isId($segments[1]) => [$segments[0], null, true],
                count($segments) === 3 && $isId($segments[1]) => [$segments[2], $segments[0], true],
                default => null,
            };
            if ($triple !== null) {
                $cases[$path] = [$triple[0], $triple[1], $triple[2], $mapped[1]];
            }
        }

        return $cases;
    }

    /**
     * @return array<string, array{string, string, ?string, string}>
     */
    public static function verbProvider(): array
    {
        return [
            'get keeps the action' => ['song', 'GET', null, 'song'],
            'patch edits' => ['playlist', 'PATCH', null, 'playlist_edit'],
            'delete deletes' => ['share', 'DELETE', null, 'share_delete'],
            'put creates' => ['bookmark', 'PUT', 'song', 'bookmark_create'],
            'empty action stays a ping' => ['', 'DELETE', null, ''],
            'patch a preference' => ['user_preference', 'PATCH', null, 'preference_edit'],
            'delete a preference' => ['user_preference', 'DELETE', null, 'preference_delete'],
            'get a preference' => ['user_preference', 'GET', null, 'user_preference'],
            'get the bookmark of a song' => ['bookmark', 'GET', 'song', 'get_bookmark'],
            'get a bookmark by its id' => ['bookmark', 'GET', null, 'bookmark'],
            'get the art of an album' => ['get_art', 'GET', 'album', 'get_art'],
            'post the art of an album' => ['get_art', 'POST', 'album', 'upload_art'],
            'patch the bookmark of a song' => ['bookmark', 'PATCH', 'song', 'bookmark_edit'],
        ];
    }

    public function testDedicatedRewritesAreStillDocumentedPaths(): void
    {
        $spec = json_decode((string) file_get_contents(__DIR__ . '/../../../docs/openapi.json'), true);

        foreach (array_keys(self::DEDICATED_REWRITE) as $path) {
            static::assertArrayHasKey($path, $spec['paths'], $path . ' is no longer a documented path; remove it from DEDICATED_REWRITE');
        }
    }

    public function testFoldersAreTheFolderType(): void
    {
        static::assertSame('folder', $this->subject->normalizeType('folders'));
    }

    /**
     * @param array<string, string> $input
     * @param array<string, string> $expected
     */
    #[DataProvider('pathSubResourceProvider')]
    public function testPathDecidesWhenASegmentIsASubResource(array $input, string $path, array $expected): void
    {
        static::assertSame($expected, $this->subject->normalizeRestInput($input, $path));
    }

    #[DataProvider('restRouteProvider')]
    public function testPathResolvesToItsDocumentedAction(string $action, ?string $type, bool $hasFilter, string $expected): void
    {
        $resolvedType = $type === null ? null : $this->subject->normalizeType($type);

        static::assertSame($expected, $this->subject->normalizeAction($action, $resolvedType, $hasFilter));
    }

    public function testPlaylistAddAndRemoveKeepTheTypeOfTheItem(): void
    {
        static::assertTrue($this->subject->isListEditAction('playlist_add'));
        static::assertTrue($this->subject->isListEditAction('playlist_remove'));
        static::assertFalse($this->subject->isListEditAction('playlist_edit'));
    }

    public function testQuickConnectPathsAreTheirOwnActions(): void
    {
        static::assertSame(
            ['action' => 'quickconnect_initiate'],
            $this->subject->normalizeRestInput(['action' => 'quickconnect', 'filter' => 'initiate'], '/rest/8/json/quickconnect/initiate')
        );
        static::assertSame(
            ['action' => 'quickconnect_status'],
            $this->subject->normalizeRestInput(['action' => 'quickconnect', 'filter' => 'status'], '/rest/8/json/quickconnect/status/')
        );
    }

    public function testThePathsValuesComeFirstWhenTheQueryRepeatsThem(): void
    {
        static::assertSame(
            ['version' => '8', 'action' => 'albums', 'filter' => '10032'],
            $this->subject->pathBoundParameters('version=8&action=albums&filter=10032&filter=2655&action=genres&limit=5')
        );
        static::assertSame(
            ['version' => '8', 'action' => 'albums', 'filter' => 'a b'],
            $this->subject->pathBoundParameters('version=8&action=albums&filter=a%20b&offset=2')
        );
    }

    #[DataProvider('verbProvider')]
    public function testVerbDecidesTheMethodAnActionResolvesTo(string $action, string $method, ?string $type, string $expected): void
    {
        static::assertSame($expected, $this->subject->applyRestVerb($action, $method, $type));
    }

    protected function setUp(): void
    {
        $this->subject = new ApiHandler(
            $this->createMock(StreamFactoryInterface::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(ConfigContainerInterface::class),
            $this->createMock(NetworkCheckerInterface::class),
            $this->createMock(UserRepositoryInterface::class),
            $this->createMock(ContainerInterface::class),
        );
    }
}
