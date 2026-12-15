<?php

declare(strict_types=1);

namespace Prospector\Http;

use Prospector\Auth;
use Prospector\Leads;
use Prospector\Sends;
use Prospector\Signature;
use Prospector\Support\Background;
use Prospector\Support\Database;
use Prospector\Support\Request;
use Prospector\Support\View;
use Prospector\Templates;
use Prospector\Users;

/**
 * Email to a list, templates, and the signature screen.
 *
 * The send flow is four steps, each its own page so the back button works and
 * a refresh never sends anything:
 *
 *   1. Tick leads on the list, press "Send an email". A draft is made with
 *      those people on it.
 *   2. Write it, or pick a template to start from.
 *   3. Look through every email, one at a time, exactly as each person will
 *      get it. Fix any single one, take people off, send tests.
 *   4. Send. Each goes as its own email from the sender to that one person.
 */
final class Mailroom
{
    // ------------------------------------------------------------ sends

    public static function index(): void
    {
        Controller::requireLogin();

        View::page('mailroom/index', [
            'title' => 'Emails',
            'sends' => Sends::recent(Auth::isAdmin() ? null : Auth::id()),
        ]);
    }

    /** Step 1: a draft for the ticked leads. */
    public static function start(): void
    {
        Controller::requireLogin();
        Controller::requireCsrf();

        $back = Request::input('return', '/leads');
        $ids = [];

        foreach (Request::ints('ids') as $id) {
            $lead = Leads::find($id);
            if ($lead !== null && Auth::canAccessUser((int) $lead['user_id'])) {
                $ids[] = $id;
            }
        }

        if ($ids === []) {
            Controller::flash('error', 'Tick at least one lead to email.');
            Controller::redirect($back);
        }

        $template = null;
        $templateId = Request::int('template_id');
        if ($templateId > 0) {
            $found = Templates::find($templateId);
            $template = ($found !== null && Templates::canUse($found, Auth::user())) ? $found : null;
        }

        $sendId = Sends::start(Auth::id(), $ids, $template);
        Controller::redirect('/emails/' . $sendId);
    }

    /** Step 2: write it, or start from a template. */
    public static function compose(int $id): void
    {
        $send = self::draftOrRedirect($id);

        if (Request::isPost()) {
            Controller::requireCsrf();
            $op = Request::input('op', 'save');

            if ($op === 'discard') {
                Sends::discard($id);
                Controller::flash('success', 'Draft thrown away. Nothing was sent.');
                Controller::redirect('/leads');
            }

            if ($op === 'template') {
                $template = Templates::find(Request::int('template_id'));
                if ($template === null || !Templates::canUse($template, Auth::user())) {
                    Controller::flash('error', 'That template is not available.');
                } else {
                    Sends::useTemplate($id, $template);
                    Controller::flash('success', 'Started from "' . $template['name'] . '". Change anything you like.');
                }
                Controller::redirect('/emails/' . $id);
            }

            Sends::saveMessage($id, [
                'subject' => Request::raw('subject'),
                'body' => Request::raw('body'),
                'attachments' => self::attachmentPaths(),
                'signature' => Request::bool('signature'),
            ]);

            if ($op === 'save_template') {
                $saved = Templates::save(Auth::id(), [
                    'name' => Request::raw('template_name'),
                    'subject' => Request::raw('subject'),
                    'body' => Request::raw('body'),
                    'attachments' => self::attachmentPaths(),
                    'shared' => Request::bool('template_shared'),
                ]);
                Controller::flash($saved['ok'] ? 'success' : 'error', $saved['ok']
                    ? $saved['message'] . ' It is in Templates for next time.'
                    : $saved['message']);
                Controller::redirect('/emails/' . $id);
            }

            $fresh = Sends::find($id);
            if ($fresh !== null && \Prospector\Support\RichText::isEmpty((string) $fresh['body'])) {
                Controller::flash('error', 'Write something first — the message is empty.');
                Controller::redirect('/emails/' . $id);
            }

            Controller::redirect('/emails/' . $id . '/review');
        }

        $items = Sends::items($id);
        $ready = 0;
        $blocked = [];
        foreach ($items as $item) {
            $email = Sends::render($send, $item);
            if ($email['ready']) {
                $ready++;
            } else {
                $blocked[$email['reason']] = ($blocked[$email['reason']] ?? 0) + 1;
            }
        }

        $owner = $items !== [] ? Users::find((int) $items[0]['lead']['user_id']) : Auth::user();
        $signature = Signature::forUser($owner);

        View::page('mailroom/compose', [
            'title' => 'Write the email',
            'send' => $send,
            'items' => $items,
            'ready' => $ready,
            'blocked' => $blocked,
            'templates' => Templates::visibleTo(Auth::user()),
            'attachments' => Sends::attachments($send),
            'signatureHtml' => Signature::isEmpty($signature) ? '' : Signature::html($signature),
            'edited' => count(array_filter($items, [Sends::class, 'isEdited'])),
        ]);
    }

    /** Step 3: every email, one at a time. */
    public static function review(int $id): void
    {
        $send = self::sendOrRedirect($id);
        $items = Sends::items($id, true);
        $live = array_values(array_filter($items, static fn (array $i): bool => $i['status'] !== 'removed'));

        if ($items === []) {
            Controller::flash('error', 'Nobody is on this send.');
            Controller::redirect('/emails');
        }

        // Rendered for the list so it can flag the ones that will not go, the
        // ones with a blank, and the ones fixed by hand — the things worth
        // stopping on while paging through.
        $rows = [];
        foreach ($items as $item) {
            $email = Sends::render($send, $item);
            $rows[] = ['item' => $item, 'email' => $email];
        }

        $currentId = Request::int('item');
        $index = 0;
        foreach ($rows as $i => $row) {
            if ((int) $row['item']['id'] === $currentId) {
                $index = $i;
                break;
            }
        }
        if ($currentId === 0) {
            // Land on the first one that will actually go.
            foreach ($rows as $i => $row) {
                if ($row['item']['status'] !== 'removed') {
                    $index = $i;
                    break;
                }
            }
        }

        $readyCount = count(array_filter(
            $rows,
            static fn (array $r): bool => $r['item']['status'] !== 'removed' && $r['email']['ready']
        ));

        $me = Users::find(Auth::id());

        View::page('mailroom/review', [
            'title' => (string) $send['status'] === 'draft' ? 'Preview every email' : 'Sent emails',
            'send' => $send,
            'rows' => $rows,
            'index' => $index,
            'current' => $rows[$index],
            'prev' => $index > 0 ? $rows[$index - 1]['item']['id'] : null,
            'next' => $index < count($rows) - 1 ? $rows[$index + 1]['item']['id'] : null,
            'readyCount' => $readyCount,
            'liveCount' => count($live),
            'progress' => Sends::progress($id),
            'testEmails' => trim((string) ($me['test_emails'] ?? '')) !== ''
                ? (string) $me['test_emails']
                : (string) ($me['email'] ?? ''),
            'isDraft' => (string) $send['status'] === 'draft',
        ]);
    }

    /** Fix one person's email by hand. */
    public static function editItem(int $id, int $itemId): void
    {
        $send = self::draftOrRedirect($id);
        $item = Sends::item($id, $itemId);

        if ($item === null) {
            Controller::notFound('That recipient is not on this send.');
        }

        if (Request::isPost()) {
            Controller::requireCsrf();

            if (Request::input('op') === 'reset') {
                Sends::resetItem($itemId);
                Controller::flash('success', 'Back to the shared message for ' . self::who($item['lead']) . '.');
            } else {
                $body = Request::raw('body');
                if (\Prospector\Support\RichText::isEmpty(\Prospector\Support\RichText::clean($body))) {
                    Controller::flash('error', 'That would send an empty email. Nothing was changed.');
                    Controller::redirect('/emails/' . $id . '/item/' . $itemId);
                }
                Sends::editItem($itemId, Request::raw('subject'), $body);
                Controller::flash('success', 'Saved the email to ' . self::who($item['lead']) . '. Only theirs changed.');
            }

            Controller::redirect('/emails/' . $id . '/review?item=' . $itemId);
        }

        // Start from what they would get now: the shared message with their
        // details already filled in, or their own if it was edited before.
        // Editing the finished words is the natural way to fix "Hi there" to
        // "Hi Dana" — and it is why this stays theirs alone afterwards.
        $owner = Users::find((int) $item['lead']['user_id']);
        $message = Sends::messageFor($send, $item);
        $signature = Signature::forUser($owner);
        $subject = \Prospector\Merge::render((string) $message['subject'], $item['lead'], $signature);
        $body = \Prospector\Merge::render(\Prospector\Support\RichText::clean((string) $message['body']), $item['lead'], $signature);

        View::page('mailroom/item', [
            'title' => 'Edit one email',
            'send' => $send,
            'item' => $item,
            'subject' => $subject !== '' ? $subject : \Prospector\Direct::defaultSubject($item['lead']),
            // Not "body": the icon partial on that page uses the same name.
            'itemBody' => $body,
            'edited' => Sends::isEdited($item),
        ]);
    }

    public static function itemAction(int $id, int $itemId, string $action): void
    {
        self::draftOrRedirect($id);
        Controller::requireCsrf();

        $item = Sends::item($id, $itemId);
        if ($item === null) {
            Controller::notFound('That recipient is not on this send.');
        }

        if ($action === 'remove') {
            Sends::removeItem($itemId);
            Controller::flash('success', self::who($item['lead']) . ' is off this send. Nothing will go to them.');
        } elseif ($action === 'restore') {
            Sends::restoreItem($itemId);
            Controller::flash('success', self::who($item['lead']) . ' is back on.');
        }

        Controller::redirect('/emails/' . $id . '/review?item=' . $itemId);
    }

    /** Test emails: one recipient's finished email to the addresses given. */
    public static function test(int $id): void
    {
        $send = self::sendOrRedirect($id);
        Controller::requireCsrf();

        $itemId = Request::int('item');
        $item = Sends::item($id, $itemId);
        $back = '/emails/' . $id . '/review?item=' . $itemId;

        if ($item === null) {
            Controller::flash('error', 'Pick whose details to fill the test in with.');
            Controller::redirect('/emails/' . $id . '/review');
        }

        $raw = Request::raw('test_emails');
        $parsed = Sends::parseAddresses($raw);

        if ($parsed['valid'] === []) {
            Controller::flash('error', $parsed['invalid'] !== []
                ? '"' . $parsed['invalid'][0] . '" is not an email address. No tests were sent.'
                : 'Enter at least one address to send the test to.');
            Controller::redirect($back);
        }

        Database::update('users', ['test_emails' => implode(', ', $parsed['valid'])], ['id' => Auth::id()]);

        // A test can be any one of the list, so it can be a run of them: the
        // same addresses, a different person's details each time.
        $targets = [$item];
        if (Request::input('scope') === 'all') {
            $targets = array_values(array_filter(
                Sends::items($id),
                static fn (array $i): bool => $i['status'] !== 'removed'
            ));
            $targets = array_slice($targets, 0, 10);
        }

        $sent = 0;
        $failed = [];
        foreach ($targets as $target) {
            $result = Sends::test($send, $target, $parsed['valid']);
            $sent += count($result['sent']);
            foreach ($result['failed'] as $address => $why) {
                $failed[$address] = $why;
            }
        }

        if ($sent > 0) {
            $what = count($targets) === 1
                ? 'filled in for ' . self::who($item['lead'])
                : 'one for each of the first ' . count($targets) . ' people';
            Controller::flash('success', 'Sent ' . $sent . ' test ' . ($sent === 1 ? 'email' : 'emails') . ' to '
                . implode(', ', $parsed['valid']) . ', ' . $what . '.'
                . ($parsed['invalid'] !== [] ? ' Skipped "' . implode('", "', $parsed['invalid']) . '" — not addresses.' : ''));
        }

        if ($failed !== []) {
            Controller::flash('error', 'Some tests did not go: ' . implode('; ', array_map(
                static fn (string $a, string $w): string => $a . ' — ' . $w,
                array_keys($failed),
                $failed
            )) . ' Check Settings → Email delivery.');
        }

        Controller::redirect($back);
    }

    /** Step 4: send them all, one email each. */
    public static function deliver(int $id): void
    {
        $send = self::draftOrRedirect($id);
        Controller::requireCsrf();

        $ready = 0;
        foreach (Sends::items($id) as $item) {
            $email = Sends::render($send, $item);
            if (!$email['ready']) {
                // Marked now, so the count on the page afterwards is honest and
                // the send loop does not try them.
                Database::update('email_send_items', [
                    'status' => 'failed',
                    'error' => $email['reason'],
                ], ['id' => (int) $item['id']]);
                continue;
            }
            $ready++;
        }

        if ($ready === 0) {
            Controller::flash('error', 'None of these can be sent — see the reasons beside each one.');
            Controller::redirect('/emails/' . $id . '/review');
        }

        if (!Sends::claim($id)) {
            Controller::flash('error', 'This one is already sending.');
            Controller::redirect('/emails/' . $id . '/review');
        }

        Controller::flash('success', $ready . ' ' . ($ready === 1 ? 'email is' : 'emails are')
            . ' going out now, each one to one person. This page fills in as they go.');

        $actorId = Auth::id();
        $target = View::url('emails/' . $id . '/review');

        if (!Background::canDetach()) {
            Background::extendLimits(1800);
            Sends::deliver($id, $actorId);
            Controller::redirect('/emails/' . $id . '/review');
        }

        Background::respondThenContinue('', 303, ['Location' => $target]);
        session_write_close();
        Background::extendLimits(1800);
        Sends::deliver($id, $actorId);
        exit;
    }

    // ------------------------------------------------------------ templates

    public static function templates(): void
    {
        Controller::requireLogin();

        View::page('mailroom/templates', [
            'title' => 'Email templates',
            'templates' => Templates::visibleTo(Auth::user()),
        ]);
    }

    public static function template(int $id): void
    {
        Controller::requireLogin();

        $template = $id > 0 ? Templates::find($id) : null;

        if ($id > 0 && ($template === null || !Templates::canUse($template, Auth::user()))) {
            Controller::notFound('No such template.');
        }

        $canEdit = $template === null || Templates::canEdit($template, Auth::user());

        if (Request::isPost()) {
            Controller::requireCsrf();

            if (!$canEdit) {
                Controller::forbidden('Only ' . ($template['owner_name'] ?? 'its author') . ' can change this template.');
            }

            if (Request::input('op') === 'delete' && $template !== null) {
                Templates::delete($id);
                Controller::flash('success', 'Deleted "' . $template['name'] . '".');
                Controller::redirect('/templates');
            }

            $saved = Templates::save((int) ($template['user_id'] ?? Auth::id()), [
                'name' => Request::raw('name'),
                'subject' => Request::raw('subject'),
                'body' => Request::raw('body'),
                'attachments' => self::attachmentPaths(),
                'shared' => Request::bool('shared'),
            ], $id);

            Controller::flash($saved['ok'] ? 'success' : 'error', $saved['message']);
            Controller::redirect($saved['ok'] ? '/templates' : ($id > 0 ? '/templates/' . $id : '/templates/new'));
        }

        View::page('mailroom/template', [
            'title' => $template === null ? 'New template' : (string) $template['name'],
            'template' => $template,
            'canEdit' => $canEdit,
            'attachments' => $template !== null ? Templates::attachments($template) : [],
        ]);
    }

    // ------------------------------------------------------------ signature

    public static function signature(): void
    {
        Controller::requireLogin();

        $user = Auth::user();
        if (Auth::isAdmin() && Request::int('user_id') > 0) {
            $user = Users::find(Request::int('user_id')) ?? $user;
        }

        $query = (int) $user['id'] !== Auth::id() ? ['user_id' => (int) $user['id']] : [];

        View::page('mailroom/signature', [
            'title' => 'Signature',
            'signatureUser' => $user,
            'signature' => Signature::forUser($user),
            'signatureFields' => Signature::fields(),
            'signaturePreview' => Signature::html(Signature::forUser($user)),
            'signatureAction' => View::url('ghl/signature', $query),
            'signatureReturn' => '/signature',
            'otherUsers' => Auth::isAdmin() ? Users::all(true) : [],
        ]);
    }

    // ------------------------------------------------------------ helpers

    /** @return array<string, mixed> */
    private static function sendOrRedirect(int $id): array
    {
        Controller::requireLogin();

        $send = Sends::find($id);

        if ($send === null || (!Auth::isAdmin() && (int) $send['user_id'] !== Auth::id())) {
            Controller::notFound('No such email.');
        }

        return $send;
    }

    /** A send that can still be changed. One already sent goes to its results. */
    private static function draftOrRedirect(int $id): array
    {
        $send = self::sendOrRedirect($id);

        if ((string) $send['status'] !== 'draft') {
            Controller::flash('error', 'That email has already gone out, so it cannot be changed.');
            Controller::redirect('/emails/' . $id . '/review');
        }

        return $send;
    }

    /** @param array<string, mixed> $lead */
    private static function who(array $lead): string
    {
        $name = trim((string) ($lead['decision_maker'] ?? ''));

        return $name !== '' ? $name . ' at ' . $lead['company'] : (string) $lead['company'];
    }

    /** @return list<string> */
    private static function attachmentPaths(): array
    {
        $raw = $_POST['attachments'] ?? [];

        return Templates::paths(is_array($raw) ? $raw : []);
    }
}
