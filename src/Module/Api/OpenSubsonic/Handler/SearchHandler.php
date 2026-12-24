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

namespace Ampache\Module\Api\OpenSubsonic\Handler;

use Ampache\Module\Api\OpenSubsonic\MusicFolderResolverInterface;
use Ampache\Module\Api\OpenSubsonic\OpenSubsonicResponseHandlerInterface;
use Ampache\Module\Api\OpenSubsonic_Json_Data;
use Ampache\Module\Api\OpenSubsonic_Xml_Data;
use Ampache\Module\Api\SubsonicApiApplication;
use Ampache\Module\Database\Query\Search;
use Ampache\Repository\Model\User;

final class SearchHandler implements SearchHandlerInterface
{
    public function __construct(
        private readonly MusicFolderResolverInterface $musicFolderResolver,
        private readonly OpenSubsonicResponseHandlerInterface $responseHandler,
        private readonly OpenSubsonic_Json_Data $openSubsonicJsonData,
        private readonly OpenSubsonic_Xml_Data $openSubsonicXmlData,
    ) {}

    /**
     * search
     *
     * https://opensubsonic.github.io/docs/endpoints/search/
     * @param array<string, mixed> $input
     */
    public function search(array $input, User $user): void
    {
        $data = [
            'type' => 'song',
            'operator' => 'and',
            'weight' => true,
        ];

        $rule_count = 1;

        $artist = $input['artist'] ?? '';
        if ($artist) {
            $data['rule_' . $rule_count]               = 'artist';
            $data['rule_' . $rule_count . '_operator'] = 2; // starts with
            $data['rule_' . $rule_count . '_input']    = $artist;
            $rule_count++;
        }

        $album = $input['album'] ?? '';
        if ($album) {
            $data['rule_' . $rule_count]               = 'album';
            $data['rule_' . $rule_count . '_operator'] = 2; // starts with
            $data['rule_' . $rule_count . '_input']    = $album;
            $rule_count++;
        }

        $title = $input['title'] ?? '';
        if ($title) {
            $data['rule_' . $rule_count]               = 'title';
            $data['rule_' . $rule_count . '_operator'] = 2; // starts with
            $data['rule_' . $rule_count . '_input']    = $title;
            $rule_count++;
        }

        $anywhere = $input['any'] ?? '';
        if ($anywhere) {
            $data['rule_' . $rule_count]               = 'anywhere';
            $data['rule_' . $rule_count . '_operator'] = 2; // starts with
            $data['rule_' . $rule_count . '_input']    = $anywhere;
            $rule_count++;
        }

        $newerThan = (int) ($input['newerThan'] ?? 0);
        if ($newerThan > 0) {
            $data['rule_' . $rule_count]               = 'added';
            $data['rule_' . $rule_count . '_operator'] = 1; // after
            $data['rule_' . $rule_count . '_input']    = date('Y-m-d\TH:i', (int) ($newerThan / 1000)); // e.g. 2025-08-12T10:15
            $rule_count++;
        }

        // a disabled song is dropped on output, so an admin would get short pages if the search kept it
        $data['rule_' . $rule_count]               = 'enabled';
        $data['rule_' . $rule_count . '_operator'] = 0;

        $search_sql = Search::prepare($data, $user);
        $query      = Search::query($search_sql);
        $results    = $query['results'];
        $total      = $query['count'];

        $offset  = (int) ($input['offset'] ?? 0);
        $count   = SubsonicApiApplication::pageSize($input, 'count', 20);
        $results = array_slice($results, $offset, $count);

        $format = (string) ($input['f'] ?? 'xml');
        if ($format === 'xml') {
            $response = $this->responseHandler->addXmlResponse(__FUNCTION__);
            $response = $this->openSubsonicXmlData->addSearchResult($response, $results, $offset, $total);
        } else {
            $response = $this->responseHandler->addJsonResponse(__FUNCTION__);
            $response = $this->openSubsonicJsonData->addSearchResult($response, $results, $offset, $total);
        }
        $this->responseHandler->responseOutput($input, __FUNCTION__, $response);
    }

    /**
     * search2
     *
     * Returns a listing of files matching the given search criteria. Supports paging through the result.
     * https://opensubsonic.github.io/docs/endpoints/search2/
     * @param array<string, mixed> $input
     */
    public function search2(array $input, User $user): void
    {
        $query   = $input['query'] ?? '';
        $results = $this->doSearch($query, $input, $user);

        $format = (string) ($input['f'] ?? 'xml');
        if ($format === 'xml') {
            $response = $this->responseHandler->addXmlResponse(__FUNCTION__);
            $response = $this->openSubsonicXmlData->addSearchResult2($response, $results['artists'], $results['albums'], $results['songs']);
        } else {
            $response = $this->responseHandler->addJsonResponse(__FUNCTION__);
            $response = $this->openSubsonicJsonData->addSearchResult2($response, $results['artists'], $results['albums'], $results['songs']);
        }
        $this->responseHandler->responseOutput($input, __FUNCTION__, $response);
    }

    /**
     * search3 [OS]
     *
     * Returns albums, artists and songs matching the given search criteria. Supports paging through the result.
     * https://opensubsonic.github.io/docs/endpoints/search3/
     * @param array<string, mixed> $input
     */
    public function search3(array $input, User $user): void
    {
        $query   = $input['query'] ?? '';
        $results = $this->doSearch($query, $input, $user);

        $format = (string) ($input['f'] ?? 'xml');
        if ($format === 'xml') {
            $response = $this->responseHandler->addXmlResponse(__FUNCTION__);
            $response = $this->openSubsonicXmlData->addSearchResult3($response, $results['artists'], $results['albums'], $results['songs']);
        } else {
            $response = $this->responseHandler->addJsonResponse(__FUNCTION__);
            $response = $this->openSubsonicJsonData->addSearchResult3($response, $results['artists'], $results['albums'], $results['songs']);
        }
        $this->responseHandler->responseOutput($input, __FUNCTION__, $response);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, int[]>
     */
    private function doSearch(string $query, array $input, User $user): array
    {
        $artists = [];
        $albums  = [];
        $songs   = [];

        $artistCount   = $input['artistCount'] ?? 20;
        $artistOffset  = $input['artistOffset'] ?? 0;
        $albumCount    = $input['albumCount'] ?? 20;
        $albumOffset   = $input['albumOffset'] ?? 0;
        $songCount     = $input['songCount'] ?? 20;
        $songOffset    = $input['songOffset'] ?? 0;
        $musicFolderId = $this->musicFolderResolver->musicFolderId($input, $user);

        $original = unhtmlentities($query);
        $query    = SubsonicApiApplication::parseSearchQuery($original);
        if ($artistCount > 0) {
            $data             = [];
            $data['limit']    = $artistCount;
            $data['offset']   = $artistOffset;
            $data['type']     = 'artist';
            $data['operator'] = 'or';
            $data['weight']   = true;
            $ruleCount        = 1;
            foreach ($query as $token) {
                $data['rule_' . $ruleCount . '_input']    = $token['value'];
                $data['rule_' . $ruleCount . '_operator'] = $token['operator'];
                $data['rule_' . $ruleCount]               = 'title';
                $ruleCount++;
            }
            if ($musicFolderId !== 0) {
                $data['catalog_id'] = $musicFolderId;
            }
            $artists = Search::run($data, $user);
        }

        if ($albumCount > 0) {
            $data             = [];
            $data['limit']    = $albumCount;
            $data['offset']   = $albumOffset;
            $data['type']     = 'album';
            $data['operator'] = 'or';
            $data['weight']   = true;
            $ruleCount        = 1;
            foreach ($query as $token) {
                $data['rule_' . $ruleCount . '_input']    = $token['value'];
                $data['rule_' . $ruleCount . '_operator'] = $token['operator'];
                $data['rule_' . $ruleCount]               = 'title';
                $ruleCount++;
            }
            if ($musicFolderId !== 0) {
                $data['catalog_id'] = $musicFolderId;
            }
            $albums = Search::run($data, $user);
        }

        if ($songCount > 0) {
            $data                     = [];
            $data['limit']            = $songCount;
            $data['offset']           = $songOffset;
            $data['type']             = 'song';
            $data['operator']         = 'and';
            $data['group_1_operator'] = 'or';
            $data['weight']           = true;
            $ruleCount                = 1;
            foreach ($query as $token) {
                $data['rule_' . $ruleCount . '_input']    = $token['value'];
                $data['rule_' . $ruleCount . '_operator'] = $token['operator'];
                $data['rule_' . $ruleCount . '_group']    = 1;
                $data['rule_' . $ruleCount]               = 'title';
                $ruleCount++;
            }
            // a disabled song is dropped on output, so an admin would get short pages if the search kept it
            $data['rule_' . $ruleCount]               = 'enabled';
            $data['rule_' . $ruleCount . '_operator'] = 0;
            if ($musicFolderId !== 0) {
                $data['catalog_id'] = $musicFolderId;
            }
            $songs = Search::run($data, $user);
        }

        return [
            'artists' => $artists,
            'albums' => $albums,
            'songs' => $songs,
        ];
    }
}
