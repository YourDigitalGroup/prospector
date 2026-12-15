<?php

declare(strict_types=1);

namespace Prospector;

use Prospector\Support\Clock;
use Prospector\Support\Database;
use Prospector\Support\Settings;

/**
 * Noticing when somebody writes back.
 *
 * Email goes out through each seller's GoHighLevel sub-account, so that is
 * where replies land — in the contact's conversation. This looks there every
 * few minutes (from the scheduled webhook, and after signed-in page loads,
 * like reminders), and for each conversation whose latest message came from
 * the contact, records the reply on the lead it belongs to:
 *
 *   - a "Replied" entry on the lead's timeline with the first line of it,
 *   - reply_at on the lead, which drives the "Replied" tag on the list, the
 *     "N new replies" pill in the top bar and the top of Home,
 *   - and nothing else: no status change, no reminder ticked off. A reply can
 *     be "not interested" as easily as "call me Thursday", so what it means
 *     is the seller's call.
 *
 * Seen means the lead's owner opened the lead after the reply arrived.
 *
 * Only leads Prospector knows (matched by GoHighLevel contact id) are
 * recorded. Conversations with anyone else are left to GoHighLevel's inbox.
 */
final class Replies
{
    /** How often the conversations are looked at, at most. */
    private const EVERY_SECONDS = 300;

    private const EXCERPT = 180;

    /** Older than this when first found, a reply is recorded as already seen. */
    private const STALE_DAYS = 14;

    /**
     * Look for new replies across everyone with GoHighLevel connected.
     *
     * @param callable(array<string, mixed>): ?GoHighLevel|null $clientFor for tests
     * @return array{checked: int, found: int, errors: list<string>}
     */
    public static function sweep(bool $force = false, ?callable $clientFor = null): array
    {
        $out = ['checked' => 0, 'found' => 0, 'errors' => []];

        $last = Settings::get('replies_checked_at');
        if (!$force && $last !== '' && time() - (int) strtotime($last) < self::EVERY_SECONDS) {
            return $out;
        }
        Settings::set('replies_checked_at', Clock::now());

        $clientFor ??= static fn (array $user): ?GoHighLevel => GoHighLevel::forUser($user);

        foreach (Users::all(true) as $user) {
            $client = $clientFor($user);
            if ($client === null) {
                continue;
            }

            try {
                $result = self::sweepUser($user, $client);
                $out['checked'] += $result['checked'];
                $out['found'] += $result['found'];
            } catch (\Throwable $e) {
                $out['errors'][] = $user['name'] . ': ' . $e->getMessage();
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $user
     * @return array{checked: int, found: int}
     */
    public static function sweepUser(array $user, GoHighLevel $client): array
    {
        $listed = $client->conversations('', 100);
        if (!$listed['ok']) {
            throw new \RuntimeException($listed['error']);
        }

        $contactIds = array_values(array_filter(array_map(
            static fn (array $c): string => (string) ($c['contactId'] ?? ''),
            $listed['conversations']
        )));

        $leads = Leads::byGhlContactIds($contactIds);
        $checked = 0;
        $found = 0;

        foreach ($listed['conversations'] as $conversation) {
            $contactId = (string) ($conversation['contactId'] ?? '');
            $lead = $leads[$contactId] ?? null;

            // Only this seller's own leads: an admin's sub-account can share
            // contacts with nobody, and a lead owned by someone else is theirs.
            if ($lead === null || (int) $lead['user_id'] !== (int) $user['id']) {
                continue;
            }

            $when = self::timestamp($conversation['lastMessageDate'] ?? null);
            if ($when === null) {
                continue;
            }

            // Nothing new since the last reply we recorded.
            if (!empty($lead['reply_at']) && strcmp($when, (string) $lead['reply_at']) <= 0) {
                continue;
            }

            $checked++;
            $direction = strtolower((string) ($conversation['lastMessageDirection'] ?? ''));
            $body = (string) ($conversation['lastMessageBody'] ?? '');

            // Not every response says which way the last message went. Then
            // the thread itself is asked, newest first.
            if ($direction === '') {
                $messages = $client->messages((string) ($conversation['id'] ?? ''), 5);
                if (!$messages['ok'] || $messages['messages'] === []) {
                    continue;
                }
                $latest = self::newest($messages['messages']);
                $direction = strtolower((string) ($latest['direction'] ?? ''));
                $body = (string) ($latest['body'] ?? $body);
                $when = self::timestamp($latest['dateAdded'] ?? null) ?? $when;
            }

            if ($direction !== 'inbound') {
                continue;
            }

            if (!empty($lead['reply_at']) && strcmp($when, (string) $lead['reply_at']) <= 0) {
                continue;
            }

            // The first look at an account finds every conversation it has
            // ever had. A reply from months ago is history, not news: it goes
            // on the timeline but does not light up the "new replies" count.
            $stale = strtotime($when . ' UTC') < time() - self::STALE_DAYS * 86400;

            self::record((int) $lead['id'], $when, $body, $stale);
            $found++;
        }

        return ['checked' => $checked, 'found' => $found];
    }

    /** Note a reply on the lead and its timeline. */
    public static function record(int $leadId, string $when, string $body, bool $alreadySeen = false): void
    {
        $text = trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?? '');
        $excerpt = mb_strimwidth($text, 0, self::EXCERPT, '…');

        Database::update('leads', [
            'reply_at' => $when,
            'reply_excerpt' => $excerpt,
            'updated_at' => Clock::now(),
        ] + ($alreadySeen ? ['reply_seen_at' => $when] : []), ['id' => $leadId]);

        Leads::addActivity($leadId, null, 'reply', 'Replied' . ($excerpt !== '' ? ': ' . $excerpt : ''));
    }

    /** The owner opened the lead: whatever reply was there has been seen. */
    public static function markSeen(int $leadId, int $viewerId): void
    {
        Database::run(
            'UPDATE leads SET reply_seen_at = :now
             WHERE id = :id AND user_id = :viewer AND reply_at IS NOT NULL
               AND (reply_seen_at IS NULL OR reply_seen_at < reply_at)',
            ['now' => Clock::now(), 'id' => $leadId, 'viewer' => $viewerId]
        );
    }

    /** @param array<string, mixed> $lead */
    public static function isNew(array $lead): bool
    {
        $at = (string) ($lead['reply_at'] ?? '');

        return $at !== '' && strcmp($at, (string) ($lead['reply_seen_at'] ?? '')) > 0;
    }

    /**
     * Whether the list shows a "Replied" tag: they wrote back, and nothing
     * has been logged on our side since. Once someone calls or emails them
     * again, the conversation has moved on and the tag goes.
     *
     * @param array<string, mixed> $lead
     */
    public static function showsTag(array $lead): bool
    {
        $at = (string) ($lead['reply_at'] ?? '');

        return $at !== '' && strcmp($at, (string) ($lead['last_action_at'] ?? '')) >= 0;
    }

    /** New replies on these leads (null: everybody's, for an admin). */
    public static function newCount(?int $userId): int
    {
        $sql = 'SELECT COUNT(*) FROM leads WHERE reply_at IS NOT NULL
                AND (reply_seen_at IS NULL OR reply_seen_at < reply_at) AND archived_at IS NULL';
        $params = [];

        if ($userId !== null) {
            $sql .= ' AND user_id = :uid';
            $params['uid'] = $userId;
        }

        return (int) Database::scalar($sql, $params);
    }

    /**
     * The newest replies first, for Home.
     *
     * @return list<array<string, mixed>>
     */
    public static function recent(?int $userId, int $limit = 6): array
    {
        $sql = 'SELECT * FROM leads WHERE reply_at IS NOT NULL AND archived_at IS NULL
                AND (reply_seen_at IS NULL OR reply_seen_at < reply_at)';
        $params = [];

        if ($userId !== null) {
            $sql .= ' AND user_id = :uid';
            $params['uid'] = $userId;
        }

        return Database::all($sql . ' ORDER BY reply_at DESC LIMIT ' . (int) $limit, $params);
    }

    /**
     * After the page has gone to the browser, look for replies — at most every
     * few minutes, across everybody. Same arrangement as reminders.
     */
    public static function sweepAfterResponse(): void
    {
        $finish = function_exists('fastcgi_finish_request')
            ? 'fastcgi_finish_request'
            : (function_exists('litespeed_finish_request') ? 'litespeed_finish_request' : null);

        if ($finish === null) {
            return;
        }

        $last = Settings::get('replies_checked_at');
        if ($last !== '' && time() - (int) strtotime($last) < self::EVERY_SECONDS) {
            return;
        }

        register_shutdown_function(static function () use ($finish): void {
            try {
                $finish();
                @set_time_limit(120);
                self::sweep();
            } catch (\Throwable $e) {
                Support\Background::log('Reply sweep failed: ' . $e->getMessage());
            }
        });
    }

    /**
     * GoHighLevel dates arrive as ISO strings or as epoch milliseconds,
     * depending on the endpoint. Stored as our UTC "Y-m-d H:i:s".
     */
    public static function timestamp(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $seconds = (float) $value > 1e11 ? (int) ((float) $value / 1000) : (int) $value;

            return gmdate('Y-m-d H:i:s', $seconds);
        }

        $time = strtotime((string) $value);

        return $time === false ? null : gmdate('Y-m-d H:i:s', $time);
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @return array<string, mixed>
     */
    private static function newest(array $messages): array
    {
        usort($messages, static fn (array $a, array $b): int => strcmp(
            (string) self::timestamp($b['dateAdded'] ?? null),
            (string) self::timestamp($a['dateAdded'] ?? null)
        ));

        return $messages[0];
    }
}
