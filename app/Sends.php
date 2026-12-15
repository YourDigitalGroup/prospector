<?php

declare(strict_types=1);

namespace Prospector;

use Prospector\Support\Clock;
use Prospector\Support\Database;
use Prospector\Support\RichText;

/**
 * One email, written once, sent to a list — as separate emails.
 *
 * Every recipient gets their own message, from the sender to them alone: no
 * CC, no BCC, nobody else's address anywhere in it, and merge variables filled
 * in from their own record. That is what Direct::send already does for one
 * lead; this is the list around it.
 *
 * A send starts as a draft with its recipients attached, and stays one while
 * it is written, previewed one email at a time, tested and fixed. Fixing one
 * person's email stores that person's finished email on their row, so later
 * changes to the shared message do not undo it (the preview says which ones
 * were edited by hand). Nothing goes until "Send" is pressed, and then each
 * row is sent and marked in turn, so a page refresh mid-send shows exactly
 * who has had theirs.
 */
final class Sends
{
    /**
     * Start a draft for these leads.
     *
     * @param list<int> $leadIds already checked for access by the caller
     */
    public static function start(int $userId, array $leadIds, ?array $template = null): int
    {
        $now = Clock::now();

        $id = Database::insert('email_sends', [
            'user_id' => $userId,
            'template_id' => $template !== null ? (int) $template['id'] : null,
            'subject' => $template !== null ? (string) $template['subject'] : '',
            'body' => $template !== null ? (string) $template['body'] : '',
            'attachments' => json_encode($template !== null ? Templates::attachments($template) : []),
            'signature' => 1,
            'status' => 'draft',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (array_values(array_unique($leadIds)) as $leadId) {
            Database::insert('email_send_items', [
                'send_id' => $id,
                'lead_id' => $leadId,
                'status' => 'pending',
                'created_at' => $now,
            ]);
        }

        return $id;
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        return Database::first(
            'SELECT s.*, u.name AS owner_name FROM email_sends s
             LEFT JOIN users u ON u.id = s.user_id WHERE s.id = :id',
            ['id' => $id]
        );
    }

    /**
     * Recent sends, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function recent(?int $userId, int $limit = 50): array
    {
        $where = $userId !== null ? 'WHERE s.user_id = :uid' : '';
        $params = $userId !== null ? ['uid' => $userId] : [];

        return Database::all(
            "SELECT s.*, u.name AS owner_name,
                    (SELECT COUNT(*) FROM email_send_items i WHERE i.send_id = s.id AND i.status <> 'removed') AS recipients,
                    (SELECT COUNT(*) FROM email_send_items i WHERE i.send_id = s.id AND i.status = 'sent') AS sent_count,
                    (SELECT COUNT(*) FROM email_send_items i WHERE i.send_id = s.id AND i.status = 'failed') AS failed_count
             FROM email_sends s LEFT JOIN users u ON u.id = s.user_id
             {$where}
             ORDER BY s.id DESC LIMIT " . (int) $limit,
            $params
        );
    }

    /**
     * Who it is going to, each with their lead, in the order they were picked
     * (by company, so paging through the preview has some shape to it).
     *
     * @return list<array<string, mixed>>
     */
    public static function items(int $sendId, bool $includeRemoved = false): array
    {
        $rows = Database::all(
            'SELECT i.* FROM email_send_items i
             JOIN leads l ON l.id = i.lead_id
             WHERE i.send_id = :id ' . ($includeRemoved ? '' : "AND i.status <> 'removed'") . '
             ORDER BY l.company, i.id',
            ['id' => $sendId]
        );

        $out = [];
        foreach ($rows as $row) {
            $lead = Leads::find((int) $row['lead_id']);
            if ($lead === null) {
                continue;
            }
            $row['lead'] = $lead;
            $out[] = $row;
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    public static function item(int $sendId, int $itemId): ?array
    {
        $row = Database::first(
            'SELECT * FROM email_send_items WHERE id = :id AND send_id = :send',
            ['id' => $itemId, 'send' => $sendId]
        );

        if ($row === null) {
            return null;
        }

        $lead = Leads::find((int) $row['lead_id']);
        if ($lead === null) {
            return null;
        }
        $row['lead'] = $lead;

        return $row;
    }

    /**
     * The message this item will be sent: the shared one, or this person's
     * own if somebody fixed theirs by hand.
     *
     * @param array<string, mixed> $send
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    public static function messageFor(array $send, array $item): array
    {
        $edited = self::isEdited($item);

        return [
            'channel' => 'Email',
            'subject' => $edited ? (string) $item['subject'] : (string) $send['subject'],
            'body' => $edited ? (string) $item['body'] : (string) $send['body'],
            'attachments' => self::attachments($send),
            'signature' => (int) $send['signature'] === 1,
        ];
    }

    /**
     * The finished email for one recipient, plus whether it can go at all.
     *
     * @param array<string, mixed> $send
     * @param array<string, mixed> $item
     * @return array{subject: string, body: string, text: string, html: ?string, attachments: list<string>, unresolved: list<string>, guessed: bool, ready: bool, reason: string, to: string, from: string}
     */
    public static function render(array $send, array $item): array
    {
        $lead = $item['lead'];
        $owner = Users::find((int) $lead['user_id']);
        $built = Direct::build($lead, self::messageFor($send, $item), $owner);

        $available = Direct::available($owner);
        $reachable = $available['ok'] ? Direct::reachable($lead, 'Email') : $available;

        return $built + [
            // Inferred from the company's email format, never confirmed. Not a
            // reason to hold it back — but worth a look while paging through.
            'guessed' => Outreach::isUnverified($lead),
            'ready' => $reachable['ok'],
            'reason' => $reachable['reason'],
            'to' => trim((string) ($lead['email'] ?? '')),
            'from' => Direct::fromAddress($owner),
        ];
    }

    /** @param array<string, mixed> $item */
    public static function isEdited(array $item): bool
    {
        return $item['body'] !== null && (string) $item['body'] !== '';
    }

    /**
     * @param array<string, mixed> $send
     * @return list<string>
     */
    public static function attachments(array $send): array
    {
        $paths = json_decode((string) ($send['attachments'] ?? '[]'), true);

        return Templates::paths(is_array($paths) ? $paths : []);
    }

    /**
     * Save the shared message.
     *
     * @param array{subject?: string, body?: string, attachments?: list<string>, signature?: bool} $values
     */
    public static function saveMessage(int $sendId, array $values): void
    {
        Database::update('email_sends', [
            'subject' => mb_substr(trim((string) ($values['subject'] ?? '')), 0, 255),
            'body' => RichText::clean((string) ($values['body'] ?? '')),
            'attachments' => json_encode(Templates::paths($values['attachments'] ?? [])),
            'signature' => !empty($values['signature']) ? 1 : 0,
            'updated_at' => Clock::now(),
        ], ['id' => $sendId]);
    }

    /**
     * Start from a template: its words replace the shared message.
     *
     * @param array<string, mixed> $template
     */
    public static function useTemplate(int $sendId, array $template): void
    {
        Database::update('email_sends', [
            'template_id' => (int) $template['id'],
            'subject' => (string) $template['subject'],
            'body' => (string) $template['body'],
            'attachments' => json_encode(Templates::attachments($template)),
            'updated_at' => Clock::now(),
        ], ['id' => $sendId]);
    }

    /** Fix one person's email by hand. Stores their finished email. */
    public static function editItem(int $itemId, string $subject, string $body): void
    {
        Database::update('email_send_items', [
            'subject' => mb_substr(trim($subject), 0, 255),
            'body' => RichText::clean($body),
        ], ['id' => $itemId]);
    }

    /** Back to the shared message for this person. */
    public static function resetItem(int $itemId): void
    {
        Database::update('email_send_items', ['subject' => null, 'body' => null], ['id' => $itemId]);
    }

    public static function removeItem(int $itemId): void
    {
        Database::update('email_send_items', ['status' => 'removed'], ['id' => $itemId]);
    }

    public static function restoreItem(int $itemId): void
    {
        Database::update('email_send_items', ['status' => 'pending'], ['id' => $itemId]);
    }

    public static function discard(int $sendId): void
    {
        Database::run('DELETE FROM email_send_items WHERE send_id = :id', ['id' => $sendId]);
        Database::run('DELETE FROM email_sends WHERE id = :id', ['id' => $sendId]);
    }

    /**
     * Mark a draft as sending, once. False if it was not a draft any more —
     * a double-click or a second tab — so the caller does not send twice.
     */
    public static function claim(int $sendId): bool
    {
        $now = Clock::now();
        $changed = Database::run(
            "UPDATE email_sends SET status = 'sending', started_at = :now, updated_at = :now
             WHERE id = :id AND status = 'draft'",
            ['now' => $now, 'id' => $sendId]
        );

        return $changed->rowCount() === 1;
    }

    /**
     * Send every pending email, one at a time, marking each as it goes.
     *
     * Each item is claimed with a conditional update before it is sent, so if
     * two of these ever ran at once (a retried request), nobody would get the
     * same email twice.
     *
     * @return array{sent: int, failed: int}
     */
    public static function deliver(int $sendId, ?int $actorId, ?callable $sendOne = null): array
    {
        $send = self::find($sendId);
        if ($send === null) {
            return ['sent' => 0, 'failed' => 0];
        }

        $sendOne ??= static fn (array $lead, array $message, ?int $actor): array => Direct::send($lead, $message, $actor);

        $sent = 0;
        $failed = 0;

        foreach (self::items($sendId) as $item) {
            if ($item['status'] !== 'pending') {
                continue;
            }

            $claimed = Database::run(
                "UPDATE email_send_items SET status = 'sending' WHERE id = :id AND status = 'pending'",
                ['id' => (int) $item['id']]
            );
            if ($claimed->rowCount() !== 1) {
                continue;
            }

            // Re-read: the lead may have changed (a corrected address) since
            // the list was loaded.
            $lead = Leads::find((int) $item['lead_id']) ?? $item['lead'];
            $message = self::messageFor($send, $item);

            try {
                $result = $sendOne($lead, $message, $actorId);
            } catch (\Throwable $e) {
                $result = ['ok' => false, 'message' => $e->getMessage()];
            }

            Database::update('email_send_items', [
                'status' => $result['ok'] ? 'sent' : 'failed',
                'error' => $result['ok'] ? null : (string) $result['message'],
                'sent_at' => $result['ok'] ? Clock::now() : null,
            ], ['id' => (int) $item['id']]);

            $result['ok'] ? $sent++ : $failed++;
        }

        Database::update('email_sends', [
            'status' => 'sent',
            'finished_at' => Clock::now(),
            'updated_at' => Clock::now(),
        ], ['id' => $sendId]);

        return ['sent' => $sent, 'failed' => $failed];
    }

    /**
     * Counts for the progress view.
     *
     * @return array{total: int, pending: int, sent: int, failed: int}
     */
    public static function progress(int $sendId): array
    {
        $rows = Database::all(
            "SELECT status, COUNT(*) AS n FROM email_send_items WHERE send_id = :id AND status <> 'removed' GROUP BY status",
            ['id' => $sendId]
        );

        $out = ['total' => 0, 'pending' => 0, 'sent' => 0, 'failed' => 0];
        foreach ($rows as $row) {
            $n = (int) $row['n'];
            $out['total'] += $n;
            $key = in_array($row['status'], ['pending', 'sending'], true) ? 'pending' : (string) $row['status'];
            if (isset($out[$key])) {
                $out[$key] += $n;
            }
        }

        return $out;
    }

    /**
     * Test emails: this recipient's finished email, sent to the addresses
     * given instead of to them.
     *
     * They go out through Prospector's own mail (Settings → Email delivery),
     * not the seller's GoHighLevel account: a test sent through GoHighLevel
     * would need a contact for every test address, cluttering the CRM, and
     * would land in the conversation history as though it were real outreach.
     * The content is built by the same code as the real send; the subject is
     * marked [Test], and a note at the top says whose details filled it in.
     *
     * @param list<string> $addresses
     * @param array<string, mixed> $send
     * @param array<string, mixed> $item
     * @return array{sent: list<string>, failed: array<string, string>}
     */
    public static function test(array $send, array $item, array $addresses, ?callable $mail = null): array
    {
        $mail ??= static fn (string $to, string $subject, string $html): array => Mailer::send($to, '', $subject, $html);

        $email = self::render($send, $item);
        $lead = $item['lead'];
        $who = trim((string) ($lead['decision_maker'] ?? '')) !== ''
            ? $lead['decision_maker'] . ' at ' . $lead['company']
            : (string) $lead['company'];

        $note = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:12px;color:#555;background:#fff7d6;'
            . 'border:1px solid #f0dc8a;border-radius:6px;padding:8px 12px;margin-bottom:18px;">'
            . 'Test email from Prospector. Filled in with the details of <strong>'
            . htmlspecialchars($who, ENT_QUOTES, 'UTF-8') . '</strong>'
            . ($email['to'] !== '' ? ' (' . htmlspecialchars($email['to'], ENT_QUOTES, 'UTF-8') . ')' : '')
            . '. The real one goes from ' . htmlspecialchars($email['from'] !== '' ? $email['from'] : 'the GoHighLevel sub-account', ENT_QUOTES, 'UTF-8')
            . '.</div>';

        $files = '';
        if ($email['attachments'] !== []) {
            $files = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:12px;color:#555;margin-top:18px;'
                . 'border-top:1px dashed #ccc;padding-top:10px;">Attached to the real email:<br>';
            foreach ($email['attachments'] as $url) {
                $files .= '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
                    . htmlspecialchars(rawurldecode(basename($url)), ENT_QUOTES, 'UTF-8') . '</a><br>';
            }
            $files .= '</div>';
        }

        $sent = [];
        $failed = [];

        foreach ($addresses as $address) {
            $result = $mail($address, '[Test] ' . $email['subject'], $note . (string) $email['html'] . $files);
            if (!empty($result['ok'])) {
                $sent[] = $address;
            } else {
                $failed[$address] = (string) ($result['message'] ?? $result['error'] ?? 'not sent');
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /**
     * Test addresses from a free-text box: commas, spaces or new lines.
     *
     * @return array{valid: list<string>, invalid: list<string>}
     */
    public static function parseAddresses(string $raw, int $max = 10): array
    {
        $valid = [];
        $invalid = [];

        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $part) {
            $part = strtolower(trim($part));
            if ($part === '') {
                continue;
            }
            if (filter_var($part, FILTER_VALIDATE_EMAIL) === false) {
                $invalid[] = $part;
                continue;
            }
            if (!in_array($part, $valid, true)) {
                $valid[] = $part;
            }
        }

        return ['valid' => array_slice($valid, 0, $max), 'invalid' => $invalid];
    }
}
