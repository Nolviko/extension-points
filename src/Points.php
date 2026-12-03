<?php

declare(strict_types=1);

namespace NolvikoExt\Points;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Points are always counted from what a member has on the forum now (threads, replies, reactions and solutions by
 * others), never booked: deleted content takes its points with it, and changed values apply to everyone at once.
 */
final class Points
{
    /** Recent points cover this many days. */
    public const DAYS = 30;

    private const VISIBLE = "t.status = 'visible' AND t.deleted_at IS NULL AND t.moved_to_thread_id IS NULL";

    private const POST = "p.status = 'visible' AND p.deleted_at IS NULL";

    /** @param array<string, mixed> $settings */
    public function __construct(private readonly Connection $db, private readonly array $settings)
    {
    }

    /**
     * @param list<int> $users
     * @return array<int, array{total: int, recent: int}> Every given member.
     */
    public function of(array $users, int $now): array
    {
        $points = array_fill_keys($users, ['total' => 0, 'recent' => 0]);
        if ($users === []) {
            return [];
        }
        $since = gmdate('Y-m-d H:i:s.000000', $now - self::DAYS * 86400);
        $forums = $this->settings['forums'];
        $except = $forums === [] ? '' : ' AND t.forum_id NOT IN (?)';
        foreach ($this->queries() as $name => [$user, $date, $from]) {
            $value = (int) $this->settings[$name];
            if ($value === 0) {
                continue;
            }
            $rows = $this->db->fetchAllAssociative(
                'SELECT ' . $user . ' AS user_id, COUNT(*) AS total, SUM(CASE WHEN ' . $date . ' >= ? THEN 1 ELSE 0 '
                    . 'END) AS recent FROM ' . $from . $except . ' AND ' . $user . ' IN (?) GROUP BY ' . $user,
                $forums === [] ? [$since, $users] : [$since, $forums, $users],
                $forums === [] ? [1 => ArrayParameterType::INTEGER]
                    : [1 => ArrayParameterType::INTEGER, 2 => ArrayParameterType::INTEGER],
            );
            foreach ($rows as $row) {
                $points[(int) $row['user_id']]['total'] += (int) $row['total'] * $value;
                $points[(int) $row['user_id']]['recent'] += (int) $row['recent'] * $value;
            }
        }

        return $points;
    }

    /** @return list<int> The next members who may be ranked: active and not banned. */
    public function members(int $after, int $limit, int $now): array
    {
        return array_map(intval(...), $this->db->fetchFirstColumn(
            "SELECT u.id FROM users u WHERE u.status = 'active' AND u.id > ? AND NOT EXISTS (SELECT 1 FROM user_bans b "
                . 'WHERE b.user_id = u.id AND b.lifted_at IS NULL AND (b.expires_at IS NULL OR b.expires_at > ?)) '
                . 'ORDER BY u.id LIMIT ' . $limit,
            [$after, gmdate('Y-m-d H:i:s.000000', $now)],
        ));
    }

    /**
     * @param list<int> $users
     * @return array<int, string> Names of those who may still be shown.
     */
    public function names(array $users, int $now): array
    {
        $names = [];
        $rows = $users === [] ? [] : $this->db->fetchAllAssociative(
            "SELECT u.id, u.username FROM users u WHERE u.id IN (?) AND u.status = 'active' AND NOT EXISTS (SELECT 1 "
                . 'FROM user_bans b WHERE b.user_id = u.id AND b.lifted_at IS NULL '
                . 'AND (b.expires_at IS NULL OR b.expires_at > ?))',
            [$users, gmdate('Y-m-d H:i:s.000000', $now)],
            [ArrayParameterType::INTEGER],
        );
        foreach ($rows as $row) {
            $names[(int) $row['id']] = (string) $row['username'];
        }

        return $names;
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> Value => member, date, rows. */
    private function queries(): array
    {
        return [
            'thread' => ['t.user_id', 't.created_at', 'threads t WHERE ' . self::VISIBLE],
            'reply' => ['p.user_id', 'p.created_at', 'posts p INNER JOIN threads t ON t.id = p.thread_id WHERE '
                . self::POST . ' AND ' . self::VISIBLE . ' AND p.id <> COALESCE(t.first_post_id, 0)'],
            'reaction' => ['p.user_id', 'r.created_at', 'post_reactions r INNER JOIN posts p ON p.id = r.post_id '
                . 'INNER JOIN threads t ON t.id = p.thread_id WHERE ' . self::POST . ' AND ' . self::VISIBLE
                . ' AND r.user_id <> p.user_id'],
            'solution' => ['p.user_id', 's.created_at', 'thread_solutions s INNER JOIN posts p ON p.id = s.post_id '
                . 'INNER JOIN threads t ON t.id = p.thread_id WHERE ' . self::POST . ' AND ' . self::VISIBLE
                . ' AND (t.user_id IS NULL OR t.user_id <> p.user_id)'],
        ];
    }
}
