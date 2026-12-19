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

namespace Ampache\Database;

use Ampache\Module\Database\DbaDatabaseConnection;
use Ampache\Repository\CollectionRepository;
use Ampache\Repository\Model\User;
use Mockery;
use Psr\Log\NullLogger;

/**
 * A collection is an ordered list whose positions stay dense and whose members are addressed by row id.
 */
class CollectionWriteDatabaseTest extends SearchDatabaseTestCase
{
    public function testAUserSeesTheirOwnPublicAndCollaboratedCollectionsOnly(): void
    {
        $me      = $this->user();
        $other   = $this->user();
        $own     = $this->collection(['user' => $me->getId(), 'type' => 'private']);
        $public  = $this->collection(['user' => $other->getId(), 'type' => 'public']);
        $shared  = $this->collection(['user' => $other->getId(), 'type' => 'private', 'collaborate' => (string) $me->getId()]);
        $hidden  = $this->collection(['user' => $other->getId(), 'type' => 'private']);
        $similar = $this->collection(['user' => $other->getId(), 'type' => 'private', 'collaborate' => $me->getId() . '0']);

        $visible = $this->repo()->getByUser($me);

        self::assertEqualsCanonicalizing([$own, $public, $shared], array_intersect($visible, [$own, $public, $shared, $hidden, $similar]));
        self::assertNotContains($hidden, $visible);
        self::assertNotContains($similar, $visible, 'a collaborator id that merely starts with this user id is not this user');
    }

    public function testDeletingACollectionRemovesItsMembersAndFolderPlacement(): void
    {
        $id   = $this->collection();
        $repo = $this->repo();
        $repo->addItem($id, 10, 'song');
        self::$pdo->exec(sprintf("INSERT INTO `playlist_folder_map` (`user`, `folder`, `object_id`, `object_type`, `sort_order`) VALUES (1, 0, %d, 'collection', 1)", $id));

        $repo->delete($id);

        self::assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM `collection_map` WHERE `collection` = ' . $id)->fetchColumn());
        self::assertSame(0, (int) self::$pdo->query("SELECT COUNT(*) FROM `playlist_folder_map` WHERE `object_type` = 'collection' AND `object_id` = " . $id)->fetchColumn());
        self::assertNull($repo->findById($id));
    }

    public function testDuplicatesAreAllowedUnlessUniqueIsAsked(): void
    {
        $id   = $this->collection();
        $repo = $this->repo();

        self::assertTrue($repo->addItem($id, 10, 'song'));
        self::assertTrue($repo->addItem($id, 10, 'song'));
        self::assertFalse($repo->addItem($id, 10, 'song', true));
        self::assertTrue($repo->addItem($id, 10, 'album', true), 'the same id of another type is a different object');
        self::assertSame(3, $repo->getItemCount($id));
    }

    public function testMembersAppendInOrderAndTheCountFollows(): void
    {
        $id   = $this->collection();
        $repo = $this->repo();
        $repo->addItem($id, 10, 'song');
        $repo->addItem($id, 11, 'album');
        $repo->addItem($id, 12, 'artist');

        self::assertSame([1, 2, 3], array_column($repo->getItems($id), 'track'));
        self::assertSame(3, (int) self::$pdo->query('SELECT `last_count` FROM `collection` WHERE `id` = ' . $id)->fetchColumn());
        self::assertSame(3, $repo->getItemCount($id));
    }

    public function testRemovingByObjectTakesEveryDuplicateButNoOtherType(): void
    {
        $id   = $this->collection();
        $repo = $this->repo();
        $repo->addItem($id, 10, 'song');
        $repo->addItem($id, 10, 'song');
        $repo->addItem($id, 10, 'album');

        $repo->removeItem($id, 10, 'song');

        self::assertSame(['album'], array_column($repo->getItems($id), 'object_type'));
    }

    public function testRemovingByRowIdTakesOneOfTwoDuplicatesAndRenumberingIsDense(): void
    {
        $id   = $this->collection();
        $repo = $this->repo();
        foreach ([10, 11, 10, 12] as $objectId) {
            $repo->addItem($id, $objectId, 'song');
        }

        $rows = $repo->getItems($id);
        $repo->removeItemById($id, $rows[0]['id']);
        $repo->regenerateTrackNumbers($id);

        $left = $repo->getItems($id);
        self::assertSame([11, 10, 12], array_column($left, 'object_id'));
        self::assertSame([1, 2, 3], array_column($left, 'track'));
    }

    public function testReplaceAtANumberSwapsOnlyThatPosition(): void
    {
        $id   = $this->collection();
        $repo = $this->repo();
        foreach ([10, 11, 12] as $objectId) {
            $repo->addItem($id, $objectId, 'song');
        }

        $repo->replaceTrackAtNumber($id, 99, 'album', 2);

        $items = $repo->getItems($id);
        self::assertSame([10, 99, 12], array_column($items, 'object_id'));
        self::assertSame(['song', 'album', 'song'], array_column($items, 'object_type'));
    }

    public function testSetTrackNumberCannotReachAnotherCollectionsMember(): void
    {
        $mine   = $this->collection();
        $theirs = $this->collection();
        $repo   = $this->repo();
        $repo->addItem($theirs, 10, 'song');
        $mapId = $repo->getItems($theirs)[0]['id'];

        $repo->setTrackNumber($mapId, 50, $mine);

        self::assertSame(1, $repo->getItems($theirs)[0]['track']);
    }

    public function testUpdateTouchesOnlyTheGivenFieldsAndAnEmptyTypeUnpins(): void
    {
        $id   = $this->collection(['object_type' => 'song', 'type' => 'public']);
        $repo = $this->repo();

        $repo->update($id, 'Renamed');
        $row = self::$pdo->query('SELECT `name`, `type`, `object_type` FROM `collection` WHERE `id` = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        self::assertSame(['name' => 'Renamed', 'type' => 'public', 'object_type' => 'song'], $row);

        $repo->update($id, null, null, '');
        self::assertNull(self::$pdo->query('SELECT `object_type` FROM `collection` WHERE `id` = ' . $id)->fetchColumn());
    }

    /**
     * @param array<string, int|string|null> $columns
     */
    private function collection(array $columns = []): int
    {
        return self::insert('collection', $columns + ['name' => 'C' . uniqid(), 'user' => 1, 'type' => 'private', 'date' => 1, 'last_update' => 1]);
    }

    private function repo(): CollectionRepository
    {
        return new CollectionRepository(new DbaDatabaseConnection(), new NullLogger());
    }

    private function user(): User
    {
        $id   = self::insert('user', ['username' => 'cu' . uniqid(), 'password' => 'x']);
        $user = Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn($id);

        return $user;
    }
}
