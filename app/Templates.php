<?php

declare(strict_types=1);

namespace Prospector;

use Prospector\Support\Clock;
use Prospector\Support\Database;
use Prospector\Support\RichText;

/**
 * Saved emails to start from.
 *
 * Each belongs to whoever wrote it. Ticking "share with the team" offers it
 * to everyone; only its author (or an admin) can change it, so a shared
 * template does not shift under somebody halfway through a send. A send
 * copies the template's words when it is chosen, for the same reason: editing
 * a template afterwards never changes an email already being prepared.
 */
final class Templates
{
    /**
     * The templates this person can use: their own, and everyone's shared
     * ones. An admin sees all of them.
     *
     * @return list<array<string, mixed>>
     */
    public static function visibleTo(array $user): array
    {
        $rows = Database::all(
            'SELECT t.*, u.name AS owner_name FROM email_templates t
             LEFT JOIN users u ON u.id = t.user_id
             ORDER BY t.name'
        );

        return array_values(array_filter(
            $rows,
            static fn (array $t): bool => self::canUse($t, $user)
        ));
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        return Database::first(
            'SELECT t.*, u.name AS owner_name FROM email_templates t
             LEFT JOIN users u ON u.id = t.user_id WHERE t.id = :id',
            ['id' => $id]
        );
    }

    /** @param array<string, mixed> $template */
    public static function canUse(array $template, array $user): bool
    {
        return (string) ($user['role'] ?? '') === 'admin'
            || (int) $template['user_id'] === (int) $user['id']
            || (int) $template['shared'] === 1;
    }

    /** @param array<string, mixed> $template */
    public static function canEdit(array $template, array $user): bool
    {
        return (string) ($user['role'] ?? '') === 'admin' || (int) $template['user_id'] === (int) $user['id'];
    }

    /**
     * @param array{name?: string, subject?: string, body?: string, attachments?: list<string>, shared?: bool} $values
     * @return array{ok: bool, id: int, message: string}
     */
    public static function save(int $userId, array $values, int $id = 0): array
    {
        $name = trim((string) ($values['name'] ?? ''));
        $subject = mb_substr(trim((string) ($values['subject'] ?? '')), 0, 255);
        $body = RichText::clean((string) ($values['body'] ?? ''));

        if ($name === '') {
            return ['ok' => false, 'id' => $id, 'message' => 'Give the template a name, so it can be found in the list.'];
        }

        if (RichText::isEmpty($body) && $subject === '') {
            return ['ok' => false, 'id' => $id, 'message' => 'A template needs a subject or some words in it.'];
        }

        $row = [
            'name' => mb_substr($name, 0, 190),
            'subject' => $subject,
            'body' => $body,
            'attachments' => json_encode(self::paths($values['attachments'] ?? [])),
            'shared' => !empty($values['shared']) ? 1 : 0,
            'updated_at' => Clock::now(),
        ];

        if ($id > 0) {
            Database::update('email_templates', $row, ['id' => $id]);

            return ['ok' => true, 'id' => $id, 'message' => 'Saved "' . $row['name'] . '".'];
        }

        $id = Database::insert('email_templates', $row + ['user_id' => $userId, 'created_at' => Clock::now()]);

        return ['ok' => true, 'id' => $id, 'message' => 'Saved "' . $row['name'] . '".'];
    }

    public static function delete(int $id): void
    {
        Database::run('DELETE FROM email_templates WHERE id = :id', ['id' => $id]);
        Database::run('UPDATE email_sends SET template_id = NULL WHERE template_id = :id', ['id' => $id]);
    }

    /**
     * Stored attachment paths, kept only if the file is still there.
     *
     * @param array<string, mixed> $template
     * @return list<string>
     */
    public static function attachments(array $template): array
    {
        $paths = json_decode((string) ($template['attachments'] ?? '[]'), true);

        return self::paths(is_array($paths) ? $paths : []);
    }

    /**
     * @param mixed $paths
     * @return list<string>
     */
    public static function paths(mixed $paths): array
    {
        if (!is_array($paths)) {
            return [];
        }

        return array_values(array_slice(array_filter(
            array_map('strval', $paths),
            static fn (string $p): bool => Attachment::exists($p)
        ), 0, Attachment::MAX_FILES));
    }
}
