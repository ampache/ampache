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
use Ampache\Repository\Model\PlaylistFolder;
use Ampache\Repository\Model\User;
use Ampache\Repository\PlaylistFolderRepository;
use Mockery;
use Psr\Log\NullLogger;

/**
 * Folder names are unique per parent, a folder never moves under itself, and a list is in at most one folder.
 */
class PlaylistFolderWriteDatabaseTest extends SearchDatabaseTestCase
{
    public function testAFolderCannotBeMovedUnderSomeoneElsesFolder(): void
    {
        $mine   = (int) $this->repo()->create($this->user(), 'Mine');
        $theirs = (int) $this->repo()->create($this->user(), 'Theirs');

        self::assertFalse($this->repo()->update($mine, null, $theirs));
    }

    public function testAFolderCannotBeRenamedOntoASiblingNorMovedIntoItsOwnSubtree(): void
    {
        $user  = $this->user();
        $repo  = $this->repo();
        $one   = (int) $repo->create($user, 'One');
        $two   = (int) $repo->create($user, 'Two');
        $child = (int) $repo->create($user, 'Child', $one);

        self::assertFalse($repo->update($two, 'one'));
        self::assertFalse($repo->update($one, null, $child), 'moving under a descendant would detach the subtree');
        self::assertFalse($repo->update($one, null, $one));
        self::assertTrue($repo->update($child, null, PlaylistFolder::ROOT));
        self::assertSame(0, (int) self::$pdo->query('SELECT `parent` FROM `playlist_folder` WHERE `id` = ' . $child)->fetchColumn());
    }

    public function testAListCannotBeFiledInSomeoneElsesFolder(): void
    {
        $owner  = $this->user();
        $other  = $this->user();
        $folder = (int) $this->repo()->create($owner, 'Owned');

        self::assertFalse($this->repo()->place($other, 701, 'playlist', $folder));
    }

    public function testAListIsInOneFolderAtATimeAndRootMeansNoRow(): void
    {
        $user = $this->user();
        $repo = $this->repo();
        $a    = (int) $repo->create($user, 'A');
        $b    = (int) $repo->create($user, 'B');

        $repo->place($user, 700, 'playlist', $a);
        $repo->place($user, 700, 'playlist', $b);
        self::assertSame($b, $repo->getPlacement($user, 700, 'playlist')['folder']);
        self::assertSame(1, (int) self::$pdo->query("SELECT COUNT(*) FROM `playlist_folder_map` WHERE `object_id` = 700 AND `object_type` = 'playlist' AND `user` = " . $user->getId())->fetchColumn());

        $repo->place($user, 700, 'playlist', null);
        self::assertNull($repo->getPlacement($user, 700, 'playlist'));
    }

    public function testANonEmptyFolderIsNotDeletedAndAnEmptyOneIs(): void
    {
        $user   = $this->user();
        $repo   = $this->repo();
        $parent = (int) $repo->create($user, 'Parent');
        $child  = (int) $repo->create($user, 'Child', $parent);
        $filed  = (int) $repo->create($user, 'Filed');
        $repo->place($user, 702, 'playlist', $filed);

        self::assertFalse($repo->delete($parent), 'a subfolder keeps it');
        self::assertFalse($repo->delete($filed), 'a filed list keeps it');
        self::assertTrue($repo->delete($child));
        self::assertTrue($repo->delete($parent));
    }

    public function testGarbageCollectionRehomesDanglingFoldersAndDropsPlacementsOfDeletedLists(): void
    {
        $user   = $this->user();
        $repo   = $this->repo();
        $folder = (int) $repo->create($user, 'Dangling');
        self::$pdo->exec('UPDATE `playlist_folder` SET `parent` = 990070 WHERE `id` = ' . $folder);
        $playlist = self::insert('playlist', ['name' => 'Alive', 'user' => $user->getId(), 'type' => 'private']);
        self::$pdo->exec(sprintf("INSERT INTO `playlist_folder_map` (`user`, `folder`, `object_id`, `object_type`, `sort_order`) VALUES (%1\$d, 990071, %2\$d, 'playlist', 1), (%1\$d, 0, 990072, 'playlist', 2)", $user->getId(), $playlist));

        $repo->collectGarbage();

        self::assertSame(0, (int) self::$pdo->query('SELECT `parent` FROM `playlist_folder` WHERE `id` = ' . $folder)->fetchColumn());
        self::assertSame(0, (int) self::$pdo->query('SELECT `folder` FROM `playlist_folder_map` WHERE `object_id` = ' . $playlist)->fetchColumn(), 'a placement in a missing folder is re-homed to the root');
        self::assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM `playlist_folder_map` WHERE `object_id` = 990072')->fetchColumn());
    }

    public function testHidingIsPerViewerAndDeletingTheFolderLeavesNoHideRow(): void
    {
        $owner  = $this->user();
        $viewer = $this->user();
        $other  = $this->user();
        $repo   = $this->repo();
        $folder = (int) $repo->create($owner, 'Hideable', PlaylistFolder::ROOT, null, 'public');

        $repo->hide($viewer->getId(), $folder);
        $repo->hide($viewer->getId(), $folder);

        self::assertSame([$folder], array_map(static fn(PlaylistFolder $f): int => $f->getId(), $repo->getHiddenFolders($viewer->getId())));
        self::assertSame([], $repo->getHiddenFolders($other->getId()));
        self::assertContains($folder, array_map(static fn(PlaylistFolder $f): int => $f->getId(), $repo->getPublicRootFolders($viewer->getId())), 'hiding only marks a folder');

        $repo->delete($folder);
        $repo->collectGarbage();
        self::assertSame(0, (int) self::$pdo->query('SELECT COUNT(*) FROM `playlist_folder_hide` WHERE `folder` = ' . $folder)->fetchColumn());
    }

    public function testItemCountsAndPlacedIdsExcludeTheRootWhereAsked(): void
    {
        $user = $this->user();
        $repo = $this->repo();
        $one  = (int) $repo->create($user, 'Counted');
        $repo->place($user, 720, 'playlist', $one);
        $repo->place($user, 721, 'playlist', $one);
        $repo->place($user, 722, 'playlist', PlaylistFolder::ROOT, 5);

        self::assertSame(2, $repo->getItemCounts($user->getId())[$one]);
        self::assertEqualsCanonicalizing([720, 721], $repo->getPlacedObjectIds($user, 'playlist'));
    }

    public function testPlacementsAreOrderedAndFoldersAndListsShareOnePositionSpace(): void
    {
        $user   = $this->user();
        $repo   = $this->repo();
        $parent = (int) $repo->create($user, 'Space');
        $repo->place($user, 710, 'playlist', $parent);
        $sub = (int) $repo->create($user, 'Sub', $parent);
        $repo->place($user, 711, 'playlist', $parent);

        $orders = [
            (int) self::$pdo->query("SELECT `sort_order` FROM `playlist_folder_map` WHERE `object_id` = 710 AND `user` = " . $user->getId())->fetchColumn(),
            (int) self::$pdo->query('SELECT `sort_order` FROM `playlist_folder` WHERE `id` = ' . $sub)->fetchColumn(),
            (int) self::$pdo->query("SELECT `sort_order` FROM `playlist_folder_map` WHERE `object_id` = 711 AND `user` = " . $user->getId())->fetchColumn(),
        ];

        self::assertSame($orders, array_unique($orders));
        self::assertSame([710, 711], array_column($repo->getPlacements($user, $parent), 'object_id'));
    }

    public function testReadabilityWalksTheChainOfVisibility(): void
    {
        $owner  = $this->user();
        $viewer = $this->user();
        $repo   = $this->repo();
        $outer  = (int) $repo->create($owner, 'Outer', PlaylistFolder::ROOT, null, 'public');
        $inner  = (int) $repo->create($owner, 'Inner', $outer, null, 'public');
        $repo->update($outer, null, null, null, 'private');

        self::assertTrue($repo->isReadableBy($inner, $owner->getId()));
        self::assertFalse($repo->isReadableBy($inner, $viewer->getId()), 'a public folder under a private one is not reachable');

        $repo->update($outer, null, null, null, 'public');
        self::assertTrue($repo->isReadableBy($inner, $viewer->getId()));
    }

    public function testSiblingsMayNotShareANameIgnoringCaseButCousinsMay(): void
    {
        $user = $this->user();
        $repo = $this->repo();
        $a    = $repo->create($user, 'Rock');
        $b    = $repo->create($user, 'Jazz');

        self::assertNotNull($a);
        self::assertNull($repo->create($user, 'rock'), 'case-insensitive sibling clash');
        self::assertNotNull($repo->create($user, 'Rock', $b), 'same name under another parent is fine');
        self::assertNotNull($repo->create($this->user(), 'Rock'), 'another user has their own namespace');
    }

    protected function setUp(): void
    {
        // a list must exist to be filed
        foreach ([700, 701, 702, 710, 711, 720, 721, 722] as $id) {
            self::$pdo->exec('INSERT IGNORE INTO `playlist` (`id`, `name`, `user`) VALUES (' . $id . ", 'List " . $id . "', 1)");
        }
    }

    private function repo(): PlaylistFolderRepository
    {
        return new PlaylistFolderRepository(new DbaDatabaseConnection(), new NullLogger());
    }

    private function user(): User
    {
        $id   = self::insert('user', ['username' => 'pf' . uniqid(), 'password' => 'x']);
        $user = Mockery::mock(User::class);
        $user->shouldReceive('getId')->andReturn($id);
        $user->username = 'pf';

        return $user;
    }
}
