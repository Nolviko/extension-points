<?php

declare(strict_types=1);

namespace NolvikoExt\Points;

use RuntimeException;
use Throwable;

/** The settings (2026-12-03) in one JSON file in the extension's private storage, read without the database. */
final class Settings
{
    /** Name => [type, default, min, max]. */
    public const FIELDS = [
        'thread' => ['int', 5, 0, 1000],
        'reply' => ['int', 1, 0, 1000],
        'reaction' => ['int', 2, 0, 1000],
        'solution' => ['int', 10, 0, 1000],
        'size' => ['int', 25, 5, 100],
        'profile' => ['bool', true],
        'menu' => ['bool', true],
    ];

    /** @var array<string, bool|int|string|list<int>>|null */
    private ?array $data = null;

    public function __construct(private readonly string $directory)
    {
    }

    /** @return array<string, bool|int|string|list<int>> With `forums`: forums that give no points. */
    public function data(): array
    {
        if ($this->data !== null) {
            return $this->data;
        }
        try {
            $file = $this->directory . '/settings.json';
            $raw = is_file($file) && !is_link($file) ? json_decode((string) file_get_contents($file), true, 4) : null;
        } catch (Throwable) {
            $raw = null;
        }
        $data = [];
        foreach (self::FIELDS as $name => $field) {
            $value = is_array($raw) ? ($raw[$name] ?? $field[1]) : $field[1];
            $data[$name] = match ($field[0]) {
                'bool' => $value === true,
                'int' => max($field[2], min($field[3], is_int($value) ? $value : $field[1])),
                default => is_string($value) ? $value : '',
            };
        }

        $data['forums'] = self::forums(is_array($raw) ? ($raw['forums'] ?? []) : []);

        return $this->data = $data;
    }

    /** @param array<string, mixed> $input The submitted form. */
    public function save(array $input): void
    {
        $data = $this->data();
        foreach (self::FIELDS as $name => $field) {
            $value = is_string($input[$name] ?? null) ? trim($input[$name]) : '';
            $data[$name] = match ($field[0]) {
                'bool' => $value === '1',
                'int' => max($field[2], min($field[3], (int) $value)),
                default => mb_substr((string) preg_replace('/[\x00-\x1f\x7f]/', '', $value), 0, 500),
            };
        }
        $data['forums'] = self::forums($input['forums'] ?? []);
        $file = $this->directory . '/settings.json';
        $temporary = $file . '.' . bin2hex(random_bytes(6));
        if (
            @file_put_contents($temporary, json_encode($data, JSON_THROW_ON_ERROR), LOCK_EX) === false
            || !@chmod($temporary, 0600) || !@rename($temporary, $file)
        ) {
            @unlink($temporary);
            throw new RuntimeException('settings_unwritable');
        }
        $this->data = $data;
    }

    /** @return list<int> */
    private static function forums(mixed $raw): array
    {
        $forums = [];
        foreach (is_array($raw) ? $raw : [] as $forum) {
            if (is_scalar($forum) && preg_match('/^[1-9][0-9]{0,17}$/D', (string) $forum) === 1) {
                $forums[(int) $forum] = (int) $forum;
            }
        }

        return array_slice(array_values($forums), 0, 200);
    }
}
