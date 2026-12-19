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

use Ampache\MockeryTestCase;

/**
 * Enforces the broad rules of the API8 standards (ampache.org docs, api-standards) over docs/openapi.json.
 * The exceptions below are the "Known exceptions" table of that page; a new one has to be added to both.
 */
class Api8StandardsTest extends MockeryTestCase
{
    /** lists of records that carry no total_count or md5 */
    private const array BARE_LISTS = [
        'DemocraticSongsResponse',
        'LocalplaySongsResponse',
        'NowPlayingResponse',
        'PreferencesResponse',
        'SearchRulesResponse',
        'ShoutsResponse',
        'SonicMatchResponse',
        'TimelineResponse',
        'UsersResponse',
    ];

    /** date-like names that carry a free-form tag value, or are 0 for a perpetual session, rather than a plain date */
    private const array FREE_FORM_DATES = [
        'HandshakeResponse.session_expire',
        'PingResponse.session_expire',
        'QuickConnectStatusResponse.session_expire',
        'SongTagObject.release_date',
    ];

    /** the only fields documented as ISO 8601; every other date or time field is epoch seconds */
    private const array ISO_DATES = [
        'add',
        'build_date',
        'clean',
        'last_played',
        'pubdate',
        'sync_date',
        'update',
    ];

    /** objects whose own `total_count` is a play count, not a list size */
    private const array ITEM_TOTAL_COUNT = [
        'DeletedPodcastEpisodeObject',
        'DeletedSongObject',
        'DeletedVideoObject',
    ];

    /** reads that end in an id but answer with the list of one parent's children */
    private const array LIST_UNDER_AN_ID = [
        '/catalogs/{catalog_id}/browse/albums/{album_id}',
        '/catalogs/{catalog_id}/browse/artists/{artist_id}',
        '/catalogs/{catalog_id}/browse/podcasts/{podcast_id}',
        '/folders/{folder_id}',
    ];
    /** schema.property pairs that are an id but not a string */
    private const array NON_STRING_IDS = [
        'LocalplaySongObject.id',
        'CollectionItemObject.track_id',
    ];

    /** @var array<string, mixed>|null */
    private ?array $spec = null;

    public function testASingleItemIsAFlatObjectWithNoListMetadata(): void
    {
        $wrong = [];
        foreach ($this->spec()['paths'] as $path => $item) {
            $segments = explode('/', rtrim((string) $path, '/'));
            if (!str_starts_with((string) end($segments), '{') || in_array($path, self::LIST_UNDER_AN_ID, true)) {
                continue;
            }
            $schema = $item['get']['responses']['200']['content']['application/json']['schema'] ?? null;
            if ($schema === null) {
                continue;
            }
            $properties = $this->resolveProperties($schema);
            $keyed      = count($properties) === 1 && $this->resolve(reset($properties))['type'] === 'array';
            if (array_key_exists('total_count', $properties) || $keyed) {
                $wrong[] = $path;
            }
        }

        self::assertSame([], $wrong, 'a single item is not a list of one and has no total_count');
    }

    public function testDatesAreEpochExceptTheDocumentedIsoFields(): void
    {
        $wrong = [];
        foreach ($this->properties() as $schema => $properties) {
            foreach ($properties as $name => $definition) {
                if (!$this->isDateName($name) || in_array($schema . '.' . $name, self::FREE_FORM_DATES, true)) {
                    continue;
                }
                $expected = in_array($name, self::ISO_DATES, true) ? 'string' : 'integer';
                if (($definition['type'] ?? null) !== $expected) {
                    $wrong[] = $schema . '.' . $name . ' should be ' . $expected;
                }
            }
        }

        self::assertSame([], $wrong);
    }

    public function testEveryIdIsAString(): void
    {
        $wrong = [];
        foreach ($this->properties() as $schema => $properties) {
            foreach ($properties as $name => $definition) {
                if (!$this->isIdName($name) || str_ends_with($schema, 'Request')) {
                    continue;
                }
                if (($definition['type'] ?? null) !== 'string' && !in_array($schema . '.' . $name, self::NON_STRING_IDS, true)) {
                    $wrong[] = $schema . '.' . $name;
                }
            }
        }

        self::assertSame([], $wrong, 'an id must be a string; list a real exception in the standards page and here');
    }

    public function testEveryListEnvelopeCarriesBothTotalCountAndMd5(): void
    {
        $wrong = [];
        foreach ($this->schemas() as $name => $schema) {
            $properties = $this->resolveProperties($schema);
            if (!array_key_exists('total_count', $properties)) {
                continue;
            }
            if (in_array($name, self::ITEM_TOTAL_COUNT, true)) {
                continue;
            }
            $required = $schema['required'] ?? [];
            if (
                !str_ends_with($name, 'Response')
                || ($properties['total_count']['type'] ?? null) !== 'integer'
                || ($properties['md5']['type'] ?? null) !== 'string'
                || !in_array('total_count', $required, true)
                || !in_array('md5', $required, true)
            ) {
                $wrong[] = $name;
            }
        }

        self::assertSame([], $wrong, 'only a list response has total_count, and then with md5');
    }

    public function testEveryListIsAnEnvelopeUnlessItIsADocumentedBareList(): void
    {
        $bare = [];
        foreach ($this->schemas() as $name => $schema) {
            $properties = $this->resolveProperties($schema);
            if (array_key_exists('total_count', $properties) || count($properties) !== 1) {
                continue;
            }
            if ($this->resolve(reset($properties))['type'] === 'array' && str_ends_with($name, 'Response')) {
                $bare[] = $name;
            }
        }
        sort($bare);
        $expected = self::BARE_LISTS;
        sort($expected);

        self::assertSame($expected, $bare, 'a list answers with total_count and md5; a bare list is a documented exception');
    }

    public function testEveryWriterThatEchoesAnItemAnswersWithTheFlatObject(): void
    {
        $wrong = [];
        foreach ($this->spec()['paths'] as $path => $item) {
            foreach (['put', 'patch'] as $verb) {
                $schema = $item[$verb]['responses']['200']['content']['application/json']['schema'] ?? null;
                if ($schema === null) {
                    continue;
                }
                $properties = $this->resolveProperties($schema);
                if (array_key_exists('total_count', $properties)) {
                    $wrong[] = $verb . ' ' . $path;
                }
            }
        }

        self::assertSame([], $wrong);
    }

    public function testListedIdExceptionsAreStillNotStrings(): void
    {
        $properties = $this->properties();
        $stale      = [];
        foreach (self::NON_STRING_IDS as $pair) {
            [$schema, $name] = explode('.', $pair);
            if (($properties[$schema][$name]['type'] ?? 'string') === 'string') {
                $stale[] = $pair;
            }
        }

        self::assertSame([], $stale, 'these are exceptions no more; remove them from NON_STRING_IDS and the standards page');
    }

    private function isDateName(string $name): bool
    {
        return preg_match('/(_date|_time)$|^(date|time|timestamp|last_[a-z]+|pubdate|update|add|clean|session_expire)$/', $name) === 1;
    }

    private function isIdName(string $name): bool
    {
        return $name === 'id' || str_ends_with($name, '_id');
    }

    /**
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function properties(): array
    {
        $result = [];
        foreach ($this->schemas() as $name => $schema) {
            $result[$name] = $this->resolveProperties($schema);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, array<string, mixed>>
     */
    private function resolve(array $schema): array
    {
        while (isset($schema['$ref'])) {
            $schema = $this->schemas()[basename((string) $schema['$ref'])];
        }

        return $schema;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, array<string, mixed>>
     */
    private function resolveProperties(array $schema): array
    {
        $schema     = $this->resolve($schema);
        $properties = $schema['properties'] ?? [];
        foreach ($schema['allOf'] ?? [] as $part) {
            $properties += $this->resolveProperties($part);
        }

        return $properties;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function schemas(): array
    {
        return $this->spec()['components']['schemas'];
    }

    /**
     * @return array<string, mixed>
     */
    private function spec(): array
    {
        if ($this->spec === null) {
            $this->spec = json_decode((string) file_get_contents(__DIR__ . '/../../../docs/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
        }

        return $this->spec;
    }
}
