<?php

declare(strict_types=1);

namespace NolvikoExt\Points;

use RuntimeException;
use Throwable;

/**
 * The best members, kept in a file. A background walk over all members (a few hundred per step) collects the next
 * ranking, which replaces the shown one when the walk is complete.
 */
final class Ranking
{
    public const KEEP = 150;

    public const STEP = 200;

    /** A new walk starts this long after the last one ended. */
    public const PAUSE = 900;

    public function __construct(private readonly string $directory)
    {
    }

    /** @return array{at: int, total: array<int, int>, recent: array<int, int>} Member => points, best first. */
    public function shown(): array
    {
        return self::clean($this->read('ranking'));
    }

    /** Runs steps until the deadline (hrtime) or the end of the walk; one walker at a time. */
    public function walk(Points $points, string $version, int $now, int $deadline): void
    {
        $shown = $this->read('ranking');
        $state = $this->read('walk');
        $fresh = ($shown['version'] ?? null) === $version && (int) ($shown['at'] ?? 0) > $now - self::PAUSE;
        if ($fresh && $state === []) {
            return;
        }
        $lock = fopen($this->directory . '/walk.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        try {
            $state = $this->read('walk');
            $next = self::clean(($state['version'] ?? null) === $version ? $state : []);
            $cursor = ($state['version'] ?? null) === $version ? (int) ($state['cursor'] ?? 0) : 0;
            do {
                $members = $points->members($cursor, self::STEP, $now);
                foreach ($points->of($members, $now) as $user => $value) {
                    foreach (['total', 'recent'] as $list) {
                        if ($value[$list] > 0) {
                            $next[$list][$user] = $value[$list];
                        }
                    }
                }
                foreach (['total', 'recent'] as $list) {
                    $next[$list] = self::best($next[$list]);
                }
                $cursor = $members === [] ? $cursor : $members[count($members) - 1];
                if (count($members) < self::STEP) {
                    $this->write('ranking', ['version' => $version, 'at' => $now, 'total' => $next['total'],
                        'recent' => $next['recent']]);
                    $this->write('walk', []);

                    return;
                }
            } while (hrtime(true) < $deadline);
            $this->write('walk', ['version' => $version, 'cursor' => $cursor, 'total' => $next['total'],
                'recent' => $next['recent']]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param array<int, int> $list
     * @return array<int, int>
     */
    public static function best(array $list): array
    {
        uksort($list, static fn(int $a, int $b): int => [$list[$b], $a] <=> [$list[$a], $b]);

        return array_slice($list, 0, self::KEEP, true);
    }

    /**
     * @param array<string, mixed> $raw
     * @return array{at: int, total: array<int, int>, recent: array<int, int>}
     */
    private static function clean(array $raw): array
    {
        $lists = [];
        foreach (['total', 'recent'] as $name) {
            $lists[$name] = [];
            foreach (is_array($raw[$name] ?? null) ? $raw[$name] : [] as $user => $value) {
                if (is_int($user) && is_int($value) && $user > 0 && $value > 0) {
                    $lists[$name][$user] = $value;
                }
            }
        }

        return ['at' => (int) ($raw['at'] ?? 0), 'total' => $lists['total'], 'recent' => $lists['recent']];
    }

    /** @return array<string, mixed> */
    private function read(string $name): array
    {
        try {
            $file = $this->directory . '/' . $name . '.json';
            $raw = is_file($file) && !is_link($file) ? json_decode((string) file_get_contents($file), true, 4) : null;
        } catch (Throwable) {
            $raw = null;
        }

        return is_array($raw) ? $raw : [];
    }

    /** @param array<string, mixed> $data */
    private function write(string $name, array $data): void
    {
        $file = $this->directory . '/' . $name . '.json';
        $temporary = $file . '.' . bin2hex(random_bytes(6));
        if (
            @file_put_contents($temporary, json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX) === false
            || !@rename($temporary, $file)
        ) {
            @unlink($temporary);
            throw new RuntimeException('ranking_unwritable');
        }
    }
}
