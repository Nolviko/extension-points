<?php

declare(strict_types=1);

namespace NolvikoExt\Points\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use NolvikoExt\Points\Points;
use NolvikoExt\Points\Ranking;
use PHPUnit\Framework\TestCase;

final class PointsTest extends TestCase
{
    private const NOW = 1800000000;

    private Connection $db;

    protected function setUp(): void
    {
        foreach (['Settings', 'Points', 'Ranking'] as $file) {
            require_once dirname(__DIR__) . '/src/' . $file . '.php';
        }
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach (
            [
                'CREATE TABLE users (id INTEGER, username TEXT, status TEXT)',
                'CREATE TABLE user_bans (user_id INTEGER, lifted_at TEXT, expires_at TEXT)',
                'CREATE TABLE threads (id INTEGER, user_id INTEGER, forum_id INTEGER, first_post_id INTEGER, '
                    . 'status TEXT, deleted_at TEXT, moved_to_thread_id INTEGER, created_at TEXT)',
                'CREATE TABLE posts (id INTEGER, user_id INTEGER, thread_id INTEGER, status TEXT, deleted_at TEXT, '
                    . 'created_at TEXT)',
                'CREATE TABLE post_reactions (user_id INTEGER, post_id INTEGER, created_at TEXT)',
                'CREATE TABLE thread_solutions (thread_id INTEGER, post_id INTEGER, created_at TEXT)',
            ] as $sql
        ) {
            $this->db->executeStatement($sql);
        }
        $old = gmdate('Y-m-d H:i:s', self::NOW - 90 * 86400);
        $new = gmdate('Y-m-d H:i:s', self::NOW - 86400);
        $thread = fn(int $id, int $forum, string $status, string $at): int|string => $this->db->insert('threads', [
            'id' => $id, 'user_id' => 1, 'forum_id' => $forum, 'first_post_id' => $id * 10, 'status' => $status,
            'created_at' => $at]);
        $post = fn(int $id, int $user, int $thread, string $status = 'visible'): int|string => $this->db->insert(
            'posts',
            ['id' => $id, 'user_id' => $user, 'thread_id' => $thread, 'status' => $status, 'created_at' => $new],
        );
        $thread(1, 1, 'visible', $old);
        $thread(2, 1, 'deleted', $new);
        $thread(3, 2, 'visible', $new);
        foreach ([[10, 1, 1], [11, 2, 1], [12, 1, 1], [30, 1, 3], [31, 2, 3], [20, 1, 2], [21, 2, 2]] as $row) {
            $post(...$row);
        }
        $post(13, 2, 1, 'deleted');
        foreach ([[2, 10], [1, 10], [1, 11], [1, 13]] as [$user, $id]) {
            $this->db->insert('post_reactions', ['user_id' => $user, 'post_id' => $id, 'created_at' => $new]);
        }
        $this->db->insert('thread_solutions', ['thread_id' => 1, 'post_id' => 11, 'created_at' => $new]);
        $this->db->insert('thread_solutions', ['thread_id' => 3, 'post_id' => 30, 'created_at' => $new]);
    }

    public function testOnlyVisibleContentAndOthersReactionsCount(): void
    {
        $points = $this->points([])->of([1, 2, 3], self::NOW);

        // Member 1: two threads (one old), one reply, one reaction by another; own reaction and solution do not count.
        self::assertSame(['total' => 2 * 1000 + 100 + 10, 'recent' => 1000 + 100 + 10], $points[1]);
        // Member 2: two replies, one reaction, one solution; the deleted reply and thread do not count.
        self::assertSame(['total' => 2 * 100 + 10 + 1, 'recent' => 2 * 100 + 10 + 1], $points[2]);
        self::assertSame(['total' => 0, 'recent' => 0], $points[3]);
    }

    public function testForumsWithoutPointsAreLeftOut(): void
    {
        $points = $this->points([2])->of([1, 2], self::NOW);

        self::assertSame(1000 + 100 + 10, $points[1]['total']);
        self::assertSame(100 + 10 + 1, $points[2]['total']);
    }

    public function testWalkRanksEveryoneInStepsAndLeavesBannedMembersOut(): void
    {
        for ($id = 1; $id <= 450; ++$id) {
            $this->db->insert('users', ['id' => $id, 'username' => 'u' . $id, 'status' => 'active']);
        }
        $this->db->insert('threads', ['id' => 9, 'user_id' => 450, 'forum_id' => 1, 'status' => 'visible',
            'created_at' => gmdate('Y-m-d H:i:s', self::NOW)]);
        $this->db->insert('threads', ['id' => 8, 'user_id' => 449, 'forum_id' => 1, 'status' => 'visible',
            'created_at' => gmdate('Y-m-d H:i:s', self::NOW)]);
        $this->db->insert('user_bans', ['user_id' => 449]);
        $directory = sys_get_temp_dir() . '/points-' . bin2hex(random_bytes(6));
        mkdir($directory);
        try {
            $ranking = new Ranking($directory);
            // A deadline in the past: one step of 200 members per call.
            $ranking->walk($this->points([]), 'v', self::NOW, 0);
            self::assertSame([], $ranking->shown()['total']);
            $ranking->walk($this->points([]), 'v', self::NOW, 0);
            $ranking->walk($this->points([]), 'v', self::NOW, 0);
            self::assertSame([1 => 2110, 450 => 1000, 2 => 211], $ranking->shown()['total']);

            $this->db->executeStatement('DELETE FROM threads');
            $ranking->walk($this->points([]), 'v', self::NOW + 10, PHP_INT_MAX);
            self::assertCount(3, $ranking->shown()['total'], 'The pause between walks holds.');
            $ranking->walk($this->points([]), 'changed', self::NOW + 20, PHP_INT_MAX);
            self::assertSame([], $ranking->shown()['total']);
        } finally {
            array_map(unlink(...), glob($directory . '/*') ?: []);
            rmdir($directory);
        }
    }

    public function testEqualPointsKeepTheOlderMemberFirst(): void
    {
        self::assertSame([2 => 9, 3 => 5, 7 => 5], Ranking::best([7 => 5, 3 => 5, 2 => 9]));
    }

    /** @param list<int> $forums */
    private function points(array $forums): Points
    {
        return new Points($this->db, ['thread' => 1000, 'reply' => 100, 'reaction' => 10, 'solution' => 1,
            'forums' => $forums]);
    }
}
