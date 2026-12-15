<?php

declare(strict_types=1);

namespace Prospector\Http;

use Prospector\Auth;
use Prospector\Attachment;
use Prospector\Automations;
use Prospector\Claude;
use Prospector\Direct;
use Prospector\Emails;
use Prospector\Enrich;
use Prospector\GoHighLevel;
use Prospector\LeadForm;
use Prospector\LeadImport;
use Prospector\Leads;
use Prospector\LocalModel;
use Prospector\Mailer;
use Prospector\Merge;
use Prospector\Outreach;
use Prospector\Reminders;
use Prospector\Prospector;
use Prospector\Runs;
use Prospector\Support\Background;
use Prospector\Support\Clock;
use Prospector\Support\Database;
use Prospector\Support\Request;
use Prospector\Support\Settings;
use Prospector\Support\View;
use Prospector\Users;

final class Controller
{
    private const PER_PAGE = 40;

    // ---------------------------------------------------------------- auth

    public static function login(): void
    {
        if (Auth::check()) {
            self::redirect('/dashboard');
        }

        $email = '';
        $error = null;
        $needsPassword = false;

        if (Request::isPost()) {
            if (!Auth::verifyCsrf(Request::raw('csrf'))) {
                $error = 'Your session expired. Try again.';
            } else {
                $email = Request::input('email');
                $result = Auth::attempt($email, Request::raw('password'));

                if ($result['ok']) {
                    self::redirect('/dashboard');
                }

                $error = $result['error'] ?? 'Sign-in failed.';
                $needsPassword = (bool) ($result['needs_password'] ?? false);
            }
        }

        View::render('login', [
            'error' => $error,
            'email' => $email,
            'needsPassword' => $needsPassword,
            'csrf' => Auth::csrfToken(),
        ]);
    }

    public static function logout(): void
    {
        Auth::logout();
        self::redirect('/login');
    }

    // ----------------------------------------------------------- dashboard

    public static function dashboard(): void
    {
        self::requireLogin();

        // A seller sees their own; an admin the team, or one seller by ?owner=.
        $scope = self::scopeUserId();

        $todaysRuns = [];
        $users = Auth::isAdmin() ? Users::all(true) : [Auth::user()];
        foreach ($users as $user) {
            if ($user === null || !Users::isRunnableLoop((string) $user['loop'])) {
                continue;
            }
            $todaysRuns[] = [
                'user' => $user,
                'run' => Runs::forUserOnDate((int) $user['id'], Clock::today()),
            ];
        }

        View::page('dashboard', [
            'title' => 'Home',
            // Not "scope": the view renderer uses that name for its own
            // variables, and the page would silently get those instead.
            'scopeUser' => $scope,
            'queue' => \Prospector\Dashboard::queue($scope),
            'replies' => \Prospector\Replies::recent($scope),
            'board' => \Prospector\Dashboard::scoreboard($scope),
            'upcoming' => \Prospector\Dashboard::upcoming($scope),
            'funnel' => \Prospector\Dashboard::funnel($scope),
            'owners' => Auth::isAdmin() ? array_values(array_filter(
                Users::all(true),
                static fn (array $u): bool => Users::isRunnableLoop((string) $u['loop'])
            )) : [],
            'todaysRuns' => $todaysRuns,
            'scheduleText' => Mailer::scheduleDescription(),
            'digest' => \Prospector\Notices::digest($scope),
        ]);
    }

    /**
     * The queue's inline buttons: log an action, set the suggested follow-up,
     * snooze a due one, or mark it done — without leaving Home.
     *
     * Answers the page's script with JSON, including the week's numbers so the
     * scoreboard can move as the work is done. Without JavaScript the buttons
     * are ordinary forms, and this redirects back with a message instead.
     */
    public static function dashboardAct(): void
    {
        self::requireLogin();
        self::requireCsrf();

        $wantsJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
        $reply = static function (bool $ok, string $message, array $extra = []) use ($wantsJson): never {
            if ($wantsJson) {
                header('Content-Type: application/json');
                http_response_code($ok ? 200 : 422);
                echo json_encode(['ok' => $ok, 'message' => $message] + $extra);
                exit;
            }
            self::flash($ok ? 'success' : 'error', $message);
            self::redirect('/dashboard');
        };

        $lead = Leads::find(Request::int('lead_id'));
        if ($lead === null || !Auth::canAccessUser((int) $lead['user_id'])) {
            $reply(false, 'That lead could not be found.');
        }

        $leadId = (int) $lead['id'];
        $actorId = (int) Auth::id();
        $op = Request::input('op');

        // Anything acting on a reminder may only touch a reminder on this lead,
        // and only one the person set unless they are an admin.
        $reminder = null;
        if (in_array($op, ['snooze', 'done'], true)) {
            $reminder = Reminders::find(Request::int('reminder_id'));
            if ($reminder === null || (int) $reminder['lead_id'] !== $leadId
                || ((int) $reminder['user_id'] !== $actorId && !Auth::isAdmin())) {
                $reply(false, 'That follow-up could not be found.');
            }
        }

        $scope = self::scopeUserId();
        $score = static fn (): array => \Prospector\Dashboard::scoreboard($scope);

        switch ($op) {
            case 'log':
                $action = Request::input('log_action');
                if (!Leads::logAction($leadId, $action, null, $actorId)) {
                    $reply(false, 'Pick what you did first.');
                }
                $suggest = Reminders::followUpFor($action);
                $reply(true, Leads::actionLabel($action) . ' — logged for ' . (string) $lead['company'] . '.', [
                    'suggest' => $suggest === null ? null : ['label' => $suggest['label'], 'preset' => 'follow:' . $action],
                    'score' => $score(),
                ]);

            case 'remind':
                $preset = Request::input('preset');
                $follow = str_starts_with($preset, 'follow:') ? Reminders::followUpFor(substr($preset, 7)) : null;
                $due = $follow !== null ? Reminders::fromLocal($follow['date'], $follow['time']) : null;
                if ($due === null) {
                    $reply(false, 'That follow-up time did not make sense.');
                }
                Reminders::create($leadId, $actorId, $due);
                $reply(true, 'Follow-up set for ' . Clock::display($due, 'l \\a\\t g:ia') . '.', ['score' => $score()]);

            case 'snooze':
                $due = Reminders::snooze((int) $reminder['id'], 2);
                $reply(true, 'Moved to ' . Clock::display((string) $due, 'l \\a\\t g:ia') . '.', ['score' => $score()]);

            case 'done':
                Reminders::done((int) $reminder['id']);
                $reply(true, 'Follow-up done.', ['score' => $score()]);
        }

        $reply(false, 'Nothing to do.');
    }

    // --------------------------------------------------------------- leads

    public static function leads(): void
    {
        self::requireLogin();

        self::rememberLeadFilters();

        $filters = self::leadFilters();
        $page = max(1, Request::int('page', 1));
        $offset = ($page - 1) * self::PER_PAGE;

        $total = Leads::count($filters);
        $leads = Leads::search($filters, self::PER_PAGE, $offset);

        View::page('leads', [
            'title' => 'Leads',
            'leads' => $leads,
            'filters' => $filters,
            'total' => $total,
            'page' => $page,
            'perPage' => self::PER_PAGE,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
            'facets' => Leads::facets(self::scopeUserId()),
            'owners' => Auth::isAdmin() ? Users::all() : [],
            // Scoped the same way the workflow list is. An admin filtered to
            // Darren is working in Darren's account, and gating the bulk actions
            // on the admin's own connection — which they usually do not have —
            // hid actions that would have worked perfectly well.
            'ghlReady' => GoHighLevel::forUser(self::scopedOwner()) !== null,
            'workflows' => self::workflowsForBulk(),
            // Offered when "Send an email" is pressed on ticked leads.
            'emailTemplates' => \Prospector\Templates::visibleTo(Auth::user()),
            'digest' => \Prospector\Notices::digest(self::scopeUserId()),
        ]);
    }

    /**
     * Keep the leads list filtered the way this person left it.
     *
     * Three cases, decided by how the list was reached:
     *
     *   - From the filter panel (it carries f=1): remember what it says.
     *   - Bare /leads, with nothing in the query at all: if something is
     *     remembered, redirect to it, so the address bar, pagination, the
     *     export link and the bulk bar's return address all see the same
     *     filters the list is showing.
     *   - Anything else — "6 unopened", "see this batch", a dashboard tile, a
     *     search from the top bar: show what was asked for and leave the
     *     remembered filters alone. Those are one-off looks; if they stuck,
     *     one click on the unopened pill would leave the list showing only
     *     unopened leads every time it was opened afterwards.
     *
     * Clear filters (clear=1) forgets them.
     */
    private static function rememberLeadFilters(): void
    {
        $userId = Auth::id();

        if ($userId === null) {
            return;
        }

        // Viewing as someone shows their remembered filters but never changes
        // them: what Darren comes back to should be what he left.
        $readOnly = Auth::isViewingAs();

        if (Request::input('clear') === '1') {
            if ($readOnly) {
                self::redirect('/leads?f=0');
            }
            Users::clearLeadFilters($userId);
            self::redirect('/leads');
        }

        if (Request::input('f') === '1') {
            if (!$readOnly) {
                Users::saveLeadFilters($userId, $_GET);
            }

            return;
        }

        if ($_GET !== []) {
            return;
        }

        $saved = Users::leadFilters($userId);

        // An owner filter only means anything to an admin. If someone stops
        // being one, a remembered owner would otherwise be quietly ignored on
        // every visit; drop it instead.
        if (!Auth::isAdmin()) {
            unset($saved['owner']);
        }

        if ($saved !== []) {
            self::redirect('/leads?' . http_build_query($saved));
        }
    }

    /**
     * Whose GoHighLevel account the current screen is working in.
     *
     * @return array<string, mixed>|null
     */
    private static function scopedOwner(): ?array
    {
        $scope = self::scopeUserId();

        return $scope !== null ? Users::find($scope) : Auth::user();
    }

    /**
     * Automations offered in the bulk bar.
     *
     * A workflow belongs to one GoHighLevel sub-account, so there is no single
     * list that works across owners: offering Billy's automations for Darren's
     * leads would fail one row at a time. So the list comes from whichever
     * account the screen is actually scoped to — an admin filtered to Darren
     * gets Darren's, and an admin looking at everybody gets their own, which is
     * usually nothing. That is the honest answer: you cannot bulk-enrol across
     * sub-accounts, and an empty list says so by leaving the option out.
     *
     * @return list<array<string, mixed>>
     */
    private static function workflowsForBulk(): array
    {
        $client = GoHighLevel::forUser(self::scopedOwner());
        if ($client === null) {
            return [];
        }

        $result = $client->workflows();

        return $result['ok'] ? $result['workflows'] : [];
    }

    public static function lead(int $id): void
    {
        self::requireLogin();

        $lead = Leads::find($id);
        if ($lead === null) {
            self::notFound('That lead does not exist.');
        }

        if (!Auth::canAccessUser((int) $lead['user_id'])) {
            self::forbidden();
        }

        // Opening a lead is what marks it opened. Only for its owner — see the
        // note on markOpened.
        // Not when an admin is viewing as the owner: they have not seen it.
        if (!Auth::isViewingAs()) {
            Leads::markOpened($id, Auth::id());
            // Opening the lead is reading the reply: the count clears.
            \Prospector\Replies::markSeen($id, Auth::id());
        }

        self::renderLead($lead);
    }

    /**
     * Render the lead screen. Shared by the normal view and by a dig, which
     * needs to show its findings on the same page rather than redirecting.
     *
     * @param array<string, mixed> $lead
     * @param array<string, mixed> $extra
     */
    private static function renderLead(array $lead, array $extra = []): void
    {
        $id = (int) $lead['id'];
        $digState = Leads::digState($lead);
        $owner = Users::find((int) $lead['user_id']);

        // Templates for the Send email dialog, as data its script fills from.
        $templates = array_map(static fn (array $t): array => [
            'id' => (int) $t['id'],
            'name' => (string) $t['name'],
            'subject' => (string) $t['subject'],
            'body' => (string) $t['body'],
            'attachments' => array_map(
                static fn (string $p): array => ['path' => $p, 'name' => basename($p)],
                \Prospector\Templates::attachments($t)
            ),
        ], \Prospector\Templates::visibleTo(Auth::user()));

        View::page('lead', array_merge([
            'emailTemplates' => $templates,
            'title' => (string) $lead['company'],
            'lead' => $lead,
            'activities' => Leads::activities($id),
            'reminders' => Reminders::openFor($id),
            'reminderPresets' => Reminders::presets(),
            'owners' => Auth::isAdmin() ? Users::all() : [],
            'ghlReady' => GoHighLevel::forUser($owner) !== null,
            // Everything the compose box needs to explain itself before anyone
            // types: whether this owner can send at all, whether this lead can
            // be reached each way, and how it will be signed.
            'sendAs' => $owner,
            'canSend' => Direct::available($owner),
            'canEmail' => Direct::reachable($lead, 'Email'),
            'canText' => Direct::reachable($lead, 'SMS'),
            'signature' => Direct::signature($owner),
            'signatureHtml' => \Prospector\Signature::html(Direct::signature($owner)),
            'fromAddress' => Direct::fromAddress($owner),
            'defaultSubject' => Direct::defaultSubject($lead),
            'run' => $lead['run_id'] !== null ? Runs::find((int) $lead['run_id']) : null,
            'digStatus' => $digState['status'],
            'dig' => $digState['findings'],
            'digMessage' => $digState['message'],
            'opener' => Emails::forStep($id, 1),
            'cadenceSteps' => Outreach::steps(),
            'deliverable' => Outreach::deliverability($lead),
            'unverifiedEmail' => Outreach::isUnverified($lead),
            'enrolments' => Automations::enrolmentsFor($id),
        ] + self::conversationFor($lead), $extra));
    }

    /**
     * The GoHighLevel thread and workflow list for a lead.
     *
     * Both are live API calls, so they are only made when there is a contact to
     * ask about and a connection to ask over. A lead that has never been pushed
     * has nothing to show, and calling anyway would just slow the page down to
     * render an empty box.
     *
     * @param array<string, mixed> $lead
     * @return array<string, mixed>
     */
    private static function conversationFor(array $lead): array
    {
        $blank = ['thread' => [], 'threadError' => null, 'workflows' => []];

        if (($lead['ghl_contact_id'] ?? null) === null) {
            return $blank;
        }

        $client = GoHighLevel::forUser(Users::find((int) $lead['user_id']));
        if ($client === null) {
            return $blank;
        }

        $thread = $client->threadFor((string) $lead['ghl_contact_id'], 30);
        $workflows = $client->workflows();

        return [
            'thread' => $thread['messages'],
            'threadError' => $thread['ok'] ? null : $thread['error'],
            'workflows' => $workflows['ok'] ? $workflows['workflows'] : [],
        ];
    }

    public static function leadAction(int $id, string $action): void
    {
        self::requireLogin();
        self::requireCsrf();

        $lead = Leads::find($id);
        if ($lead === null) {
            self::notFound('That lead does not exist.');
        }
        if (!Auth::canAccessUser((int) $lead['user_id'])) {
            self::forbidden();
        }

        $back = Request::input('return', '/leads/' . $id);

        switch ($action) {
            case 'status':
                $status = Request::input('status');
                $note = Request::input('note');
                if (Leads::setStatus($id, $status, $note !== '' ? $note : null, Auth::id())) {
                    self::flash('success', 'Marked as ' . Leads::statusLabel($status) . '.');
                } else {
                    self::flash('error', 'That status is not valid.');
                }
                break;

            case 'log':
                // What was done, as opposed to what the lead now is. Logged as
                // many times as it happens; the disposition is left alone.
                $logged = Request::input('log_action');
                if (Leads::logAction($id, $logged, Request::input('log_note'), Auth::id())) {
                    self::flash('success', Leads::actionLabel($logged) . ' — logged.');

                    // Offer the next follow-up while it is front of mind — unless
                    // one is already waiting, in which case the plan exists.
                    $waiting = (int) Database::scalar(
                        'SELECT COUNT(*) FROM reminders WHERE lead_id = :id AND user_id = :uid AND done_at IS NULL',
                        ['id' => $id, 'uid' => (int) Auth::id()]
                    );
                    if ($waiting === 0 && Reminders::followUpFor($logged) !== null) {
                        self::redirect('/leads/' . $id . '?followup=' . rawurlencode($logged) . '#reminders');
                    }
                } else {
                    self::flash('error', 'Pick what you did first.');
                }
                break;

            case 'remind':
                // A preset is resolved now, at the moment it is pressed — not
                // from dates printed into the page, which would make "tomorrow"
                // mean today for anyone who left the lead open overnight. The
                // custom row carries what was typed. Both are business time.
                $preset = Reminders::presets()[Request::input('preset')] ?? null;
                // The suggestion offered after logging an action: "follow:called".
                if ($preset === null && str_starts_with(Request::input('preset'), 'follow:')) {
                    $preset = Reminders::followUpFor(substr(Request::input('preset'), 7));
                }
                $dueAt = $preset !== null
                    ? Reminders::fromLocal($preset['date'], $preset['time'])
                    : Reminders::fromLocal(Request::input('remind_date'), Request::input('remind_time'));

                if ($dueAt === null) {
                    self::flash('error', 'Pick a day for the reminder.');
                    break;
                }

                if (strtotime($dueAt) <= strtotime(Clock::now())) {
                    self::flash('error', 'That time has already passed — pick one in the future.');
                    break;
                }

                Reminders::create($id, (int) Auth::id(), $dueAt, Request::input('remind_note'));
                self::flash('success', 'Reminder set for ' . Clock::display($dueAt, 'l, M j \\a\\t g:ia') . '. It will be emailed to you then.');
                break;

            case 'reminder-done':
                $reminder = Reminders::find(Request::int('reminder_id'));

                // Only a reminder on this lead, and only your own unless you
                // are an admin — the lead check above does not cover whose
                // reminder it is.
                if ($reminder === null || (int) $reminder['lead_id'] !== $id
                    || ((int) $reminder['user_id'] !== Auth::id() && !Auth::isAdmin())) {
                    self::flash('error', 'That reminder could not be found.');
                    break;
                }

                Reminders::done((int) $reminder['id']);
                self::flash('success', Reminders::isDue($reminder) ? 'Follow-up marked done.' : 'Reminder cancelled.');
                break;

            case 'note':
                $note = Request::input('note');
                if ($note === '') {
                    self::flash('error', 'Write something first.');
                } else {
                    Leads::addActivity($id, Auth::id(), 'note', $note);
                    self::flash('success', 'Note added.');
                }
                break;

            case 'archive':
                Leads::archive($id, Auth::id());
                self::flash('success', 'Lead archived.');
                $back = Request::input('return', '/leads');
                break;

            case 'restore':
                Leads::restore($id, Auth::id());
                self::flash('success', 'Lead restored.');
                break;

            case 'delete':
                // Deleting the lead we are looking at means the return URL is
                // about to 404, so this one ignores it and goes to the list.
                if (Leads::delete($id)) {
                    self::flash('success', $lead['company'] . ' deleted.');
                } else {
                    self::flash('error', 'That lead was already gone.');
                }
                self::redirect('/leads');

                // no break — redirect() exits

            case 'reassign':
                if (!Auth::isAdmin()) {
                    self::forbidden();
                }
                Leads::reassign($id, Request::int('owner_id'), Auth::id());
                self::flash('success', 'Owner updated.');
                break;

            case 'ghl':
                $result = self::pushLeadToGhl($id);
                self::flash($result['ok'] ? 'success' : 'error', $result['message']);
                break;

            case 'reply':
                self::replyToLead($lead);
                break;

            case 'enrol':
                $result = Automations::enrol(
                    $lead,
                    Request::input('workflow_id'),
                    Request::input('workflow_name'),
                    'manual',
                    null,
                    Auth::id()
                );
                self::flash($result['ok'] ? 'success' : 'error', $result['message']);
                break;

            case 'unenrol':
                $result = Automations::remove($lead, Request::input('workflow_id'), Auth::id());
                self::flash($result['ok'] ? 'success' : 'error', $result['message']);
                break;

            case 'dig':
                self::startDig($id, $lead);

                return;

            case 'dig-apply':
                self::applyDig($id, $lead);
                Leads::clearDig($id);
                break;

            case 'dig-dismiss':
                Leads::clearDig($id);
                break;

            default:
                self::flash('error', 'Unknown action.');
        }

        self::redirect($back);
    }

    /**
     * Start a dig and get out of the browser's way.
     *
     * A dig takes 30-60 seconds. Held open, that outlasts the request timeout on
     * shared hosting — the connection dies, and the half-finished POST leaves
     * the browser sitting on /leads/{id}/dig, which is a 404 on a GET. So the
     * response goes out first and the work happens after it.
     *
     * @param array<string, mixed> $lead
     */
    private static function startDig(int $id, array $lead, ?string $then = null): never
    {
        Leads::startDig($id);

        $back = View::url(ltrim($then ?? '/leads/' . $id, '/'));

        if (!Background::canDetach()) {
            // No FastCGI to hand the response to, so run it inline and hope the
            // host is patient. Still redirects, so a refresh cannot re-post.
            Background::extendLimits(300);
            $dug = Enrich::dig($lead);
            Leads::finishDig($id, $dug['ok'], $dug['findings'], $dug['message']);
            self::redirect($then ?? '/leads/' . $id);
        }

        // 303 so the browser follows with a GET — the lead page then polls.
        Background::respondThenContinue('', 303, ['Location' => $back]);

        // The session lock would otherwise block every poll request for the
        // whole dig, which would look exactly like the hang this replaces.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        Background::extendLimits(600);

        try {
            $dug = Enrich::dig($lead);
            Leads::finishDig($id, $dug['ok'], $dug['findings'], $dug['message']);
            Background::log('Dig for lead ' . $id . ': ' . $dug['message']);
        } catch (\Throwable $e) {
            Leads::finishDig($id, false, [], 'The dig failed: ' . $e->getMessage());
            Background::log('Dig for lead ' . $id . ' failed: ' . $e->getMessage());
        }

        exit;
    }

    /**
     * Write the fields the rep ticked. Values travel in hidden inputs from the
     * findings panel, so only what was shown can be applied — and each one is
     * recorded on the timeline with the URL it came from, because in six weeks
     * "where did this address come from" is the question that matters.
     *
     * @param array<string, mixed> $lead
     */
    private static function applyDig(int $id, array $lead): void
    {
        $map = Enrich::fieldMap();
        $chosen = [];
        $noteLines = [];

        foreach ($map as $label => $column) {
            $key = str_replace(' ', '_', $label);

            if (!Request::bool('apply_' . $key)) {
                continue;
            }

            $value = trim(Request::raw('value_' . $key));
            if ($value === '') {
                continue;
            }

            $chosen[$column] = $value;

            $source = trim(Request::raw('source_' . $key));
            $noteLines[] = ucfirst($label) . ': ' . $value
                . ($source !== '' ? ' — found at ' . $source : ' — no source recorded');
        }

        if ($chosen === []) {
            self::flash('error', 'Nothing was ticked, so nothing changed.');

            return;
        }

        // An email arriving from a dig carries its confidence with it. Without
        // one it is treated as unverified, which keeps it out of the
        // GoHighLevel email field until someone confirms it.
        if (isset($chosen['email'])) {
            $confidence = Request::input('confidence_email');
            $chosen['email_confidence'] = in_array($confidence, ['verified', 'high', 'pattern'], true)
                ? $confidence
                : 'pattern';
            $noteLines[] = 'Email confidence: ' . $chosen['email_confidence'];
        }

        Leads::updateFields($id, $chosen);
        Leads::addActivity(
            $id,
            Auth::id(),
            'note',
            "Contact details added by a dig:\n" . implode("\n", $noteLines)
        );

        self::flash('success', 'Saved ' . implode(', ', array_keys($chosen)) . '.');
    }

    /**
     * Reply to a lead in the GoHighLevel thread.
     *
     * Deliberately not routed through the cadence: this is a person typing an
     * answer to something that came back, which has nothing to do with the
     * approved sequence and should not disturb it.
     *
     * @param array<string, mixed> $lead
     */
    /**
     * Send one message to a lead, written on the spot.
     *
     * The rules all live in Direct — who may send, who can be reached, what
     * happens when the lead is not in GoHighLevel yet. This reads the form and
     * reports the answer.
     *
     * @param array<string, mixed> $lead
     */
    private static function replyToLead(array $lead): void
    {
        $result = Direct::send($lead, [
            'channel' => Request::input('channel'),
            'to' => Request::input('to'),
            'subject' => Request::input('subject'),
            'body' => Request::raw('body'),
            'attachments' => self::attachmentPaths(),
        ], Auth::id());

        self::flash($result['ok'] ? 'success' : 'error', $result['message']);
    }

    /**
     * Attachment paths from the compose form, kept only if the file is really
     * there. The form posts paths rather than files, because the files were
     * uploaded while the message was being written.
     *
     * @return list<string>
     */
    private static function attachmentPaths(): array
    {
        $posted = $_POST['attachments'] ?? [];

        if (!is_array($posted)) {
            return [];
        }

        $paths = [];

        foreach ($posted as $path) {
            if (is_string($path) && Attachment::exists($path)) {
                $paths[] = $path;
            }
        }

        return array_slice($paths, 0, Attachment::MAX_FILES);
    }

    /**
     * Take one attachment and answer with where it went.
     *
     * Its own endpoint because the file is uploaded while the message is still
     * being written: posting the whole compose form to add a file would throw
     * away the draft, and a 10MB upload riding along with every send attempt is
     * a slow way to discover a typo in the subject line.
     */
    public static function attachmentUpload(): void
    {
        self::requireLogin();
        self::requireCsrf();

        $file = $_FILES['file'] ?? null;

        if (!is_array($file)) {
            self::json(['ok' => false, 'message' => 'No file arrived.'], 400);
        }

        $stored = Attachment::store($file);

        self::json($stored, $stored['ok'] ? 200 : 422);
    }

    /**
     * A picture for the body of an email: picked with the toolbar button,
     * dropped on the message, or pasted (which arrives as a data: URI, since
     * that is what the clipboard gives a page).
     */
    public static function inlineImageUpload(): void
    {
        self::requireLogin();
        self::requireCsrf();

        $file = $_FILES['file'] ?? null;
        $data = Request::raw('data');

        if (is_array($file)) {
            $stored = \Prospector\InlineImage::store($file);
        } elseif ($data !== '') {
            $stored = \Prospector\InlineImage::storeData($data);
        } else {
            self::json(['ok' => false, 'message' => 'No picture arrived.'], 400);
        }

        self::json($stored, $stored['ok'] ? 200 : 422);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function json(array $payload, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($payload);
        exit;
    }

    public static function leadsBulk(): void
    {
        self::requireLogin();
        self::requireCsrf();

        $ids = Request::ints('ids');
        $action = Request::input('bulk_action');
        $back = Request::input('return', '/leads');

        if ($ids === [] || $action === '') {
            self::flash('error', 'Pick at least one lead and an action.');
            self::redirect($back);
        }

        $done = 0;
        $deleted = 0;
        $failed = 0;
        $messages = [];

        // Enrolling needs a workflow picked; without one there is nothing to
        // add anybody to, and every row would fail identically.
        $workflowId = Request::input('workflow_id');
        if ($action === 'enrol' && $workflowId === '') {
            self::flash('error', 'Pick an automation to add them to.');
            self::redirect($back);
        }

        // Same again for logging: without an action picked there is nothing to
        // record, and saying so once beats failing every row with the same
        // reason and reporting it as a count.
        $logAction = Request::input('log_action');
        if ($action === 'log' && !array_key_exists($logAction, Leads::ACTIONS)) {
            self::flash('error', 'Pick what you did before logging it.');
            self::redirect($back);
        }

        foreach ($ids as $id) {
            $lead = Leads::find($id);
            if ($lead === null || !Auth::canAccessUser((int) $lead['user_id'])) {
                $failed++;
                continue;
            }

            if ($action === 'archive') {
                Leads::archive($id, Auth::id());
                $done++;
            } elseif ($action === 'restore') {
                Leads::restore($id, Auth::id());
                $done++;
            } elseif ($action === 'delete') {
                if (Leads::delete($id)) {
                    $deleted++;
                } else {
                    $failed++;
                }
            } elseif ($action === 'enrol') {
                $result = Automations::enrol(
                    $lead,
                    $workflowId,
                    Request::input('workflow_name'),
                    'manual',
                    null,
                    Auth::id()
                );
                if ($result['ok']) {
                    $done++;
                } else {
                    $failed++;
                    $messages[$result['message']] = true;
                }
            } elseif ($action === 'ghl') {
                $result = self::pushLeadToGhl($id);
                if ($result['ok']) {
                    $done++;
                } else {
                    $failed++;
                    $messages[$result['message']] = true;
                }
            } elseif ($action === 'log') {
                if (Leads::logAction($id, $logAction, Request::input('log_note'), Auth::id())) {
                    $done++;
                } else {
                    $failed++;
                }
            } elseif (array_key_exists($action, Leads::STATUSES)) {
                Leads::setStatus($id, $action, null, Auth::id());
                $done++;
            } else {
                $failed++;
            }
        }

        // "Deleted" and "updated" are different enough that reporting them as
        // one number would be misleading about what just happened.
        $summary = $deleted > 0
            ? $deleted . ' ' . ($deleted === 1 ? 'lead' : 'leads') . ' deleted'
            : $done . ' ' . ($done === 1 ? 'lead' : 'leads') . ' updated';

        if ($failed > 0) {
            $summary .= ', ' . $failed . ' skipped';
            if ($messages !== []) {
                $summary .= ' (' . implode('; ', array_slice(array_keys($messages), 0, 2)) . ')';
            }
        }

        self::flash($done + $deleted > 0 ? 'success' : 'error', $summary . '.');
        self::redirect($back);
    }

    /**
     * Upload a lead list: CSV or JSON, parsed and shown back before anything is
     * stored. Three states on one route — empty form, preview, commit.
     *
     * Uploads deliberately do NOT apply the fit-score floor. That floor exists
     * to stop a research engine padding a batch to hit a number; a person
     * uploading a file has already made that judgement.
     */
    /**
     * Add one lead by hand.
     *
     * The third door into the leads table, next to the daily batch and the
     * uploader, and the one for a lead that came out of a conversation — met
     * at a conference, passed on by a client, phoned in. LeadForm holds the
     * field list and the rules; this only decides whose it is, where it hangs,
     * and where you go next.
     */
    /**
     * Edit a lead that already exists — the same form as adding one, filled in.
     */
    public static function leadEdit(int $id): void
    {
        self::requireLogin();

        $lead = Leads::find($id);
        if ($lead === null) {
            self::notFound('That lead does not exist.');
        }
        if (!Auth::canAccessUser((int) $lead['user_id'])) {
            self::forbidden();
        }

        $render = static function (array $values, array $errors) use ($lead): void {
            View::page('leads_edit', [
                'title' => 'Edit ' . (string) $lead['company'],
                'lead' => $lead,
                'groups' => LeadForm::editGroups(),
                'values' => $values,
                'errors' => $errors,
            ]);
        };

        if (!Request::isPost()) {
            $render(LeadForm::fromLead($lead), []);

            return;
        }

        self::requireCsrf();

        $values = LeadForm::read(static fn (string $field): string => Request::raw($field));
        $result = Leads::edit($id, $values, Auth::id());

        if (!$result['ok']) {
            $render($values, $result['errors']);

            return;
        }

        $count = count($result['changed']);
        self::flash('success', $count === 0 ? 'Nothing had changed.' : 'Saved — ' . $count . ' ' . ($count === 1 ? 'field' : 'fields') . ' updated.');
        self::redirect('/leads/' . $id);
    }

    public static function leadsNew(): void
    {
        self::requireLogin();

        $owners = Auth::isAdmin() ? Users::all() : [];

        $render = static function (array $values, array $errors, int $targetUserId) use ($owners): void {
            View::page('leads_new', [
                'title' => 'New lead',
                'owners' => $owners,
                'groups' => LeadForm::groups(),
                'values' => $values,
                'errors' => $errors,
                'targetUserId' => $targetUserId,
                // A listing picked before the save failed stays picked.
                'gbp' => self::postedListing(),
            ]);
        };

        if (!Request::isPost()) {
            // importTarget reads user_id from the query too, so "save and add
            // another" comes back still pointed at the same person's account.
            $render(LeadForm::blank(), [], (int) self::importTarget()['id']);

            return;
        }

        self::requireCsrf();

        $owner = self::importTarget();
        $ownerId = (int) $owner['id'];
        $values = LeadForm::read(static fn (string $field): string => Request::raw($field));
        $checked = LeadForm::validate($values);

        if ($checked['errors'] !== []) {
            $render($values, $checked['errors'], $ownerId);

            return;
        }

        // Say which record it collides with rather than just refusing. Two
        // people at one company are fine; the same person twice is not, and
        // when it happens the useful thing is a way to get to the first one.
        $clash = Leads::findDuplicate($ownerId, $checked['lead']);

        if ($clash !== null) {
            $who = trim((string) ($clash['decision_maker'] ?? ''));
            $render(
                $values,
                ['company' => ($who !== '' ? $who : 'Somebody with no name')
                    . ' at ' . (string) $clash['company'] . ' is already on file for '
                    . (string) $owner['name'] . ' — lead #' . (int) $clash['id'] . '.'],
                $ownerId
            );

            return;
        }

        $loop = (string) $owner['loop'];
        if (!Users::isRunnableLoop($loop)) {
            $loop = 'partner';
        }

        $runId = Runs::handEntered($ownerId, $loop, Clock::today());
        $id = Leads::create($ownerId, $runId, $checked['lead']);

        if ($id === 0) {
            self::flash('error', 'That lead could not be saved. Nothing was stored.');
            $render($values, [], $ownerId);

            return;
        }

        Runs::recount($runId);
        Leads::addActivity($id, Auth::id(), 'created', 'Added by hand by ' . (string) (Auth::user()['name'] ?? 'someone'));

        // The Google listing picked on the form, kept as context on the lead.
        $listing = self::postedListing();
        if ($listing['name'] !== '') {
            Leads::attachListing($id, $listing);
            Leads::addActivity($id, Auth::id(), 'note', 'Linked to the Google listing for ' . $listing['name']
                . ($listing['address'] !== '' ? ' (' . $listing['address'] . ')' : ''));
        }

        // Deliberately after the lead exists: setStatus writes its own activity
        // entry and fires the disposition automations, which is exactly what
        // should happen when someone records a lead they have already spoken to.
        if ($checked['status'] !== 'new') {
            Leads::setStatus($id, $checked['status'], null, Auth::id());
        }

        $label = trim((string) ($checked['lead']['decision_maker'] ?? '')) !== ''
            ? (string) $checked['lead']['decision_maker'] . ' at ' . (string) $checked['lead']['company']
            : (string) $checked['lead']['company'];

        // Entering a stack of cards after an event is the normal case, so
        // "save and add another" comes back to an empty form rather than
        // making someone navigate back for each one.
        // Then dig: whatever is missing — the decision maker, their email, a
        // direct line, LinkedIn — is looked for straight away, in the
        // background, and offered on the lead page to accept or not. Nothing
        // is written to the lead without somebody accepting it.
        $fresh = Leads::find($id);
        $dig = $fresh !== null && \Prospector\Support\Settings::anthropicKey() !== '' && Request::raw('no_dig') === '';

        if (Request::raw('and_another') !== '') {
            self::flash('success', 'Saved ' . $label . '.' . ($dig ? ' Digging for their details in the background.' : '') . ' Next one.');
            $next = '/leads/new' . ($ownerId !== Auth::id() ? '?user_id=' . $ownerId : '');
            $dig ? self::startDig($id, $fresh, $next) : self::redirect($next);
        }

        self::flash('success', 'Added ' . $label . '.' . ($dig ? ' Digging for their contact details now — results appear here in a minute.' : ''));
        $dig ? self::startDig($id, $fresh) : self::redirect('/leads/' . $id);
    }

    /**
     * The Google listing posted with the new-lead form, cleaned.
     *
     * @return array{name: string, place_id: string, maps_url: string, category: string, rating: string, reviews: int, address: string}
     */
    private static function postedListing(): array
    {
        $raw = $_POST['gbp'] ?? [];
        $raw = is_array($raw) ? $raw : [];
        $get = static fn (string $k, int $max = 255): string => mb_substr(trim((string) ($raw[$k] ?? '')), 0, $max);

        $maps = $get('maps_url', 500);
        $rating = (float) $get('rating');

        return [
            'name' => $get('name'),
            'place_id' => preg_match('/^[A-Za-z0-9_-]{1,190}$/', $get('place_id')) === 1 ? $get('place_id') : '',
            'maps_url' => preg_match('#^https://(www\.)?(google\.[a-z.]+|maps\.google\.[a-z.]+|maps\.app\.goo\.gl|goo\.gl)/#i', $maps) === 1 ? $maps : '',
            'category' => $get('category', 120),
            'rating' => $rating >= 1 && $rating <= 5 ? (string) $rating : '',
            'reviews' => max(0, (int) $get('reviews')),
            'address' => $get('address'),
        ];
    }

    /** Find Google listings for the new-lead form. Answers JSON. */
    public static function leadsLookup(): void
    {
        self::requireLogin();

        $result = \Prospector\GoogleBusiness::search(Request::raw('q'), Request::raw('near'));
        self::json($result, $result['ok'] ? 200 : 422);
    }

    public static function leadsImport(): void
    {
        self::requireLogin();

        $owners = Auth::isAdmin() ? Users::all() : [];

        $render = static function (array $extra) use ($owners): void {
            View::page('leads_import', array_merge([
                'title' => 'Upload leads',
                'owners' => $owners,
                'rows' => [],
                'problems' => [],
                'columns' => [],
                'ignored' => [],
                'raw' => '',
                'targetUserId' => Auth::id(),
                'sendEmail' => false,
                'fields' => LeadImport::fields(),
                'mode' => 'update',
                'modes' => self::importModes(),
                'preview' => null,
            ], $extra));
        };

        if (!Request::isPost()) {
            $render([]);

            return;
        }

        self::requireCsrf();

        $target = self::importTarget();
        $sendEmail = Request::bool('send_email');
        $mode = self::importMode();

        // Second pass: the rows have already been parsed and shown, and the
        // hidden field carries exactly what the preview displayed.
        if (Request::raw('confirm') === '1') {
            /** @var mixed $decoded */
            $decoded = json_decode(Request::raw('parsed'), true);
            $rows = is_array($decoded) ? $decoded : [];

            if ($rows === []) {
                self::flash('error', 'Nothing was imported — the confirmed list was empty.');
                self::redirect('/leads/import');
            }

            $result = self::storeImported($target, $rows, $sendEmail, $mode);
            $landed = $result['stored'] + $result['updated'];

            self::flash($landed > 0 ? 'success' : 'error', $result['message']);
            self::redirect($landed > 0 ? '/leads' : '/leads/import');
        }

        // First pass: read the file if one came, otherwise the pasted box.
        $raw = '';
        $fromFile = false;
        $upload = $_FILES['file'] ?? null;

        if (is_array($upload) && (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $size = (int) ($upload['size'] ?? 0);
            if ($size > 2 * 1024 * 1024) {
                self::flash('error', 'That file is larger than 2MB. Split it, or paste the rows instead.');
                self::redirect('/leads/import');
            }
            $contents = @file_get_contents((string) $upload['tmp_name']);
            $raw = $contents === false ? '' : $contents;
            $fromFile = trim($raw) !== '';
        }

        if (trim($raw) === '') {
            $raw = Request::raw('raw');
        }

        $parsed = LeadImport::parse($raw);

        $render([
            'rows' => $parsed['rows'],
            'problems' => $parsed['problems'],
            'columns' => $parsed['columns'],
            'ignored' => $parsed['ignored'],
            'mode' => $mode,
            // What each row would actually do, worked out against what is
            // already on file. Nothing is written until this has been seen.
            'preview' => self::previewImport($target, $parsed['rows'], $mode),
            // Only echo back what was typed. Replaying an uploaded file into the
            // textarea would be unreadable for anything but a tiny list.
            'raw' => $fromFile ? '' : $raw,
            'targetUserId' => (int) $target['id'],
            'sendEmail' => $sendEmail,
        ]);
    }

    /**
     * Whose leads these become. An admin may import for anyone; everyone else
     * imports for themselves whatever they post.
     *
     * @return array<string, mixed>
     */
    private static function importTarget(): array
    {
        $self = Auth::user();

        if ($self === null) {
            self::redirect('/login');
        }

        if (!Auth::isAdmin()) {
            return $self;
        }

        $requested = Request::int('user_id', 0);
        if ($requested <= 0) {
            return $self;
        }

        return Users::find($requested) ?? $self;
    }

    /**
     * @param array<string, mixed> $user
     * @param list<mixed>          $rows
     * @return array{stored: int, skipped: int, message: string}
     */
    /**
     * The three things an upload can do with a row that is already on file.
     *
     * @return array<string, string>
     */
    public static function importModes(): array
    {
        return [
            'update' => 'Update them with whatever the file says',
            'fill' => 'Only fill in blanks, keep what is already there',
            'skip' => 'Leave them alone',
        ];
    }

    private static function importMode(): string
    {
        $mode = Request::input('mode', 'update');

        return array_key_exists($mode, self::importModes()) ? $mode : 'update';
    }

    /**
     * Work out, before anything is written, what each row would actually do.
     *
     * The whole point of this screen is that nothing lands unseen, and that
     * matters far more now that a row can change a record rather than only
     * adding one. An upload that silently rewrote forty leads would be a bad
     * afternoon; an upload that shows "12 new, 23 updated, 5 unchanged" and
     * names the fields it would touch is a decision somebody can make.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{rows: list<array<string, mixed>>, new: int, updated: int, unchanged: int, fields: int}
     */
    private static function previewImport(array $user, array $rows, string $mode): array
    {
        $userId = (int) $user['id'];
        $out = [];
        $new = 0;
        $updated = 0;
        $unchanged = 0;
        $fields = 0;

        // Keyed by the row's own position, never appended: the table reads
        // these back by index, and a verdict sitting beside the wrong row is
        // worse than no verdict at all.
        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                continue;
            }

            $existing = Leads::matchFor($userId, $row);

            if ($existing === null) {
                $new++;
                $out[$index] = ['row' => $row, 'verdict' => 'new', 'existing' => null, 'changes' => []];
                continue;
            }

            $changes = Leads::changesFor($existing, $row, $mode);

            if ($changes === []) {
                $unchanged++;
                $out[$index] = ['row' => $row, 'verdict' => 'unchanged', 'existing' => $existing, 'changes' => []];
                continue;
            }

            $updated++;
            $fields += count($changes);
            $out[$index] = ['row' => $row, 'verdict' => 'updated', 'existing' => $existing, 'changes' => $changes];
        }

        return ['rows' => $out, 'new' => $new, 'updated' => $updated, 'unchanged' => $unchanged, 'fields' => $fields];
    }

    /**
     * @param array<string, mixed> $user
     * @param list<mixed>          $rows
     * @return array{stored: int, updated: int, skipped: int, message: string}
     */
    private static function storeImported(array $user, array $rows, bool $sendEmail, string $mode): array
    {
        // An upload still gets a run row to hang the leads off, and a user
        // with no loop can still be uploaded to.
        $loop = (string) $user['loop'];
        if (!Users::isRunnableLoop($loop)) {
            $loop = 'partner';
        }

        $runId = Runs::start(
            (int) $user['id'],
            $loop,
            Clock::today(),
            'upload',
            'Uploaded list',
            '',
            'upload'
        );

        $userId = (int) $user['id'];
        $actorId = Auth::id();
        $stored = 0;
        $updated = 0;
        $fields = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            if (!is_array($row) || trim((string) ($row['company'] ?? '')) === '') {
                $skipped++;
                continue;
            }

            // Matched first, so the decision about an existing lead is made
            // once and the same way the preview made it.
            $existing = Leads::matchFor($userId, $row);

            if ($existing !== null) {
                $changes = Leads::changesFor($existing, $row, $mode);

                if ($changes === []) {
                    $skipped++;
                    continue;
                }

                $fields += Leads::applyChanges((int) $existing['id'], $changes, $actorId);
                $updated++;
                continue;
            }

            $id = Leads::create($userId, $runId, $row);

            if ($id > 0) {
                $stored++;
                Leads::addActivity($id, $actorId, 'created', 'Added from an uploaded list');
            } else {
                // matchFor missed it but create still refused — the in-file
                // key collided with something matchFor does not reach. Counted
                // rather than silently dropped.
                $skipped++;
            }
        }

        $brief = "## Uploaded list\n\n"
            . '- Imported by: ' . (string) (Auth::user()['name'] ?? 'unknown') . "\n"
            . '- Added: ' . $stored . "\n"
            . '- Updated: ' . $updated . ' (' . $fields . " fields)\n"
            . '- Left alone: ' . $skipped . "\n";

        Runs::finish($runId, [
            'status' => ($stored + $updated) > 0 ? 'success' : 'partial',
            'lead_count' => $stored,
            'brief_md' => $brief,
        ]);

        $emailNote = '';
        if ($sendEmail && $stored > 0) {
            $run = Runs::find($runId);
            if ($run !== null) {
                $mail = Mailer::sendDailyBrief($user, $run, Leads::forRun($runId));
                if ($mail['ok']) {
                    Runs::markEmailed($runId);
                    $emailNote = ' Emailed to ' . (string) $user['email'] . '.';
                } else {
                    $emailNote = ' The email failed: ' . $mail['message'];
                }
            }
        }

        $parts = [];
        if ($stored > 0) {
            $parts[] = 'Added ' . $stored . ' ' . ($stored === 1 ? 'lead' : 'leads');
        }
        if ($updated > 0) {
            $parts[] = 'updated ' . $updated . ' ' . ($updated === 1 ? 'lead' : 'leads')
                . ' (' . $fields . ' ' . ($fields === 1 ? 'field' : 'fields') . ')';
        }

        if ($parts === []) {
            $message = $mode === 'skip'
                ? 'Nothing changed — all ' . $skipped . ' were already on file for ' . (string) $user['name'] . '.'
                : 'Nothing changed — all ' . $skipped . ' were already on file and the file had nothing new to add.';
        } else {
            $message = ucfirst(implode(', ', $parts)) . ' for ' . (string) $user['name'] . '.'
                . ($skipped > 0 ? ' ' . $skipped . ' left alone.' : '')
                . $emailNote;
        }

        return ['stored' => $stored, 'updated' => $updated, 'skipped' => $skipped, 'message' => $message];
    }

    public static function leadsExport(): void
    {
        self::requireLogin();

        $filters = self::leadFilters();
        $leads = Leads::search($filters, 5000);

        $filename = 'prospector-leads-' . Clock::today() . '.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $out = fopen('php://output', 'w');
        if ($out === false) {
            exit;
        }

        // First and last name sit beside the whole name rather than replacing
        // it. A lead stores one `decision_maker` string because that is how
        // names arrive, but everything downstream — a mail merge, a GoHighLevel
        // import, a spreadsheet sorted by surname — wants the parts. Splitting
        // here rather than asking every source to supply three fields.
        fputcsv($out, [
            'Company', 'Website', 'Vertical', 'Door', 'Market', 'State',
            'Decision maker', 'First name', 'Last name',
            'Title', 'Email', 'Email confidence', 'Direct phone',
            'Main phone', 'LinkedIn', 'Fit score', 'Why them', 'Opening hook',
            'Status', 'Owner', 'In GoHighLevel', 'Delivered',
        ]);

        foreach ($leads as $lead) {
            // The same split the email merge variables use, so a column in the
            // export and a {{contact.first_name}} in a send cannot disagree
            // about where someone's first name ends.
            $names = Merge::splitName((string) $lead['decision_maker']);

            fputcsv($out, [
                $lead['company'],
                $lead['website'],
                $lead['vertical'],
                $lead['door'],
                $lead['market'],
                $lead['state'],
                $lead['decision_maker'],
                $names['first'],
                $names['last'],
                $lead['title'],
                $lead['email'],
                $lead['email_confidence'],
                $lead['direct_phone'],
                $lead['phone'],
                $lead['linkedin'],
                $lead['fit_score'],
                $lead['why'],
                $lead['hook'],
                Leads::statusLabel((string) $lead['status']),
                $lead['owner_name'],
                $lead['ghl_contact_id'] !== null ? 'yes' : 'no',
                Clock::display((string) $lead['created_at'], 'Y-m-d'),
            ]);
        }

        fclose($out);
        exit;
    }

    /**
     * Hand back an example import file — the fastest way to answer "what
     * columns does it want?" is to let someone open one and look.
     *
     * The rows come from LeadImport so the headers are always the real field
     * names, and both formats are built from the same data: a CSV and a JSON
     * download of the same file describe the same thing.
     */
    public static function leadsSample(string $format): void
    {
        self::requireLogin();

        $rows = LeadImport::sample();

        if ($format === 'json') {
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="prospector-sample-leads.json"');

            // Blank strings are dropped rather than shipped as "": an example
            // should show what an omitted field looks like, which is omitted.
            $clean = array_map(
                static fn (array $row): array => array_filter(
                    $row,
                    static fn (string|int $value): bool => $value !== '' && $value !== null
                ),
                $rows
            );

            echo json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        }

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="prospector-sample-leads.csv"');

        $out = fopen('php://output', 'w');
        if ($out === false) {
            exit;
        }

        // The BOM is what makes Excel open a UTF-8 CSV without mangling it, and
        // this file exists to be opened in Excel.
        fwrite($out, "\xEF\xBB\xBF");

        fputcsv($out, array_keys($rows[0]));
        foreach ($rows as $row) {
            fputcsv($out, array_values($row));
        }

        fclose($out);
        exit;
    }

    // ---------------------------------------------------------------- runs

    public static function runs(): void
    {
        self::requireLogin();

        View::page('runs', [
            'title' => 'Batches',
            'runs' => Runs::recent(self::scopeUserId(), 60),
            'loopUsers' => self::runnableUsers(),
            'scheduleText' => Mailer::scheduleDescription(),
            'canDetach' => Background::canDetach(),
        ]);
    }

    public static function run(int $id): void
    {
        self::requireLogin();

        $run = Runs::find($id);
        if ($run === null) {
            self::notFound('That batch does not exist.');
        }
        if (!Auth::canAccessUser((int) $run['user_id'])) {
            self::forbidden();
        }

        View::page('run', [
            'title' => Runs::loopLabel((string) $run['loop']) . ' — ' . Clock::display((string) $run['started_at'], 'M j, Y'),
            'run' => $run,
            'leads' => Leads::forRun($id),
        ]);
    }

    public static function runStart(): void
    {
        self::requireLogin();
        self::requireCsrf();

        $userId = Request::int('user_id', Auth::id());

        if (!Auth::canAccessUser($userId)) {
            self::forbidden();
        }

        $user = Users::find($userId);
        if ($user === null) {
            self::flash('error', 'No such user.');
            self::redirect('/runs');
        }

        if ((string) $user['loop'] === 'none') {
            self::flash('error', $user['name'] . ' has no loop assigned. Set one on the Users screen first.');
            self::redirect('/runs');
        }

        if (Settings::anthropicKey() === '') {
            self::flash('error', 'Add an Anthropic API key under Settings before running a batch.');
            self::redirect('/settings');
        }

        if (Runs::isRunning($userId)) {
            self::flash('error', 'A batch is already running for ' . $user['name'] . '.');
            self::redirect('/runs');
        }

        $sendEmail = Request::bool('send_email');

        // Research takes minutes. Hand the browser a redirect immediately where
        // the host allows it, then keep working.
        if (Background::canDetach()) {
            self::flash(
                'success',
                'Batch started for ' . $user['name'] . '. It takes a few minutes — this page will show '
                . 'the result when it finishes.'
            );

            Background::respondThenContinue('', 302, ['Location' => View::url('runs')]);
            Background::extendLimits(1800);

            $result = Prospector::runFor($user, 'manual', $sendEmail);
            Background::log('Manual run for ' . $user['name'] . ': ' . $result['message']);
            exit;
        }

        Background::extendLimits(1800);
        $result = Prospector::runFor($user, 'manual', $sendEmail);
        self::flash($result['ok'] ? 'success' : 'error', $user['name'] . ': ' . $result['message']);
        self::redirect($result['run_id'] !== null ? '/runs/' . $result['run_id'] : '/runs');
    }

    // ------------------------------------------------------- gohighlevel

    public static function ghl(): void
    {
        self::requireLogin();

        $user = Auth::user();
        $viewUserId = Auth::isAdmin() ? Request::int('user_id', 0) : Auth::id();
        $viewUser = $viewUserId > 0 ? Users::find($viewUserId) : $user;
        $client = GoHighLevel::forUser($viewUser);

        $contacts = [];
        $opportunities = [];
        $error = null;
        $connection = null;

        if ($client === null) {
            $error = 'GoHighLevel is not connected yet. Add a private integration token and location ID '
                . (Auth::isAdmin() ? 'under Settings.' : '— ask Scott to set it up.');
        } else {
            $connection = $client->testConnection();

            if ($connection['ok']) {
                $search = Request::input('q');
                $contactResult = $client->contacts(25, $search);
                if ($contactResult['ok']) {
                    $contacts = $contactResult['contacts'];
                } else {
                    $error = $contactResult['error'];
                }

                $oppResult = $client->opportunities(25);
                if ($oppResult['ok']) {
                    $opportunities = $oppResult['opportunities'];
                } elseif ($error === null) {
                    $error = $oppResult['error'];
                }
            } else {
                $error = $connection['message'];
            }
        }

        View::page('ghl', [
            'title' => 'GoHighLevel',
            'contacts' => $contacts,
            'opportunities' => $opportunities,
            'error' => $error,
            'connection' => $connection,
            'viewUser' => $viewUser,
            'owners' => Auth::isAdmin() ? Users::all() : [],
            'pending' => Leads::count([
                'user_id' => self::scopeUserId(),
                'in_ghl' => 'no',
                'open_only' => true,
            ]),
        ]);
    }

    // ----------------------------------------------------------- settings

    public static function settings(): void
    {
        self::requireLogin();

        if (!Auth::isAdmin()) {
            self::forbidden('Only an admin can change settings.');
        }

        if (Request::isPost()) {
            self::requireCsrf();
            self::saveSettings();
            self::redirect('/settings');
        }

        View::page('settings', [
            'title' => 'Settings',
            'settings' => Settings::all(),
            'cronUrl' => View::url('cron.php', ['token' => Settings::cronToken()]),
            'canDetach' => Background::canDetach(),
            'envKey' => is_string(getenv('ANTHROPIC_API_KEY')) && getenv('ANTHROPIC_API_KEY') !== '',
            'workerToken' => Settings::workerToken(),
            'digModel' => Enrich::model(),
            'outreachModel' => Outreach::model(),
            'workerLastSeen' => Settings::get('worker_last_seen'),
            'workerStale' => self::workerIsStale(),
            'scheduleText' => Mailer::scheduleDescription(),
            'timezone' => Clock::timezoneName(),
        ]);
    }

    private static function saveSettings(): ?array
    {
        $values = [
            'mail_from_email' => Request::input('mail_from_email'),
            'mail_from_name' => Request::input('mail_from_name'),
            'mail_transport' => in_array(Request::input('mail_transport'), ['smtp', 'mailgun'], true)
                ? Request::input('mail_transport') : 'mail',
            // The sending domain as Mailgun names it. A pasted URL is cut down to
            // the domain, since "https://fourge.com/" is not a domain Mailgun has.
            'mailgun_domain' => strtolower(trim((string) preg_replace('#^https?://|/.*$#i', '', Request::input('mailgun_domain')))),
            'mailgun_region' => Request::input('mailgun_region') === 'eu' ? 'eu' : 'us',
            'smtp_host' => Request::input('smtp_host'),
            'smtp_port' => (string) Request::int('smtp_port', 587),
            'smtp_secure' => Request::input('smtp_secure'),
            'smtp_username' => Request::input('smtp_username'),
            'ghl_location_id' => Request::input('ghl_location_id'),
            'ghl_pipeline_id' => Request::input('ghl_pipeline_id'),
            'ghl_stage_id' => Request::input('ghl_stage_id'),
            'ghl_auto_push' => Request::bool('ghl_auto_push') ? '1' : '0',
            'run_hour' => (string) max(0, min(23, Request::int('run_hour', 7))),
            'run_minute' => (string) max(0, min(59, Request::int('run_minute', 30))),
            'run_weekdays_only' => Request::bool('run_weekdays_only') ? '1' : '0',
            'batch_size' => (string) max(1, min(25, Request::int('batch_size', 10))),
            'min_fit_score' => (string) max(0, min(100, Request::int('min_fit_score', 70))),
            'weekly_touch_goal' => (string) max(1, min(500, Request::int('weekly_touch_goal', 25))),
            'effort' => in_array(Request::input('effort'), ['low', 'medium', 'high', 'xhigh', 'max'], true)
                ? Request::input('effort')
                : 'high',
            'engine' => in_array(Request::input('engine'), ['api', 'worker', 'manual'], true)
                ? Request::input('engine')
                : 'api',
            'dig_model' => in_array(Request::input('dig_model'), Enrich::MODELS, true)
                ? Request::input('dig_model')
                : 'claude-sonnet-5',
            'outreach_model' => in_array(Request::input('outreach_model'), Outreach::MODELS, true)
                ? Request::input('outreach_model')
                : 'claude-sonnet-5',
            // Normalised on the way in so however the address was typed, what
            // is stored is what gets called.
            'local_model_url' => LocalModel::normaliseUrl(Request::input('local_model_url')),
            'local_model_name' => trim(Request::input('local_model_name')),
        ];

        // Secrets are only written when a new value is typed, so an empty field
        // never wipes a working credential. Trimmed: a key copied from a console
        // often brings a trailing space or line break, and Anthropic rejects
        // the whole thing as invalid.
        $keyNotice = null;
        foreach (['anthropic_api_key', 'smtp_password', 'ghl_token', 'local_model_key', 'mailgun_api_key', 'google_places_key'] as $secret) {
            $new = trim(Request::raw($secret));
            if ($new === '') {
                continue;
            }

            // A new Anthropic key is checked before it replaces the old one. One
            // Anthropic refuses is not saved — it could only ever fail, and it
            // would do so at 7:30 tomorrow, unattended, for every seller.
            if ($secret === 'anthropic_api_key') {
                $check = Claude::checkKey($new);
                if ($check['rejected']) {
                    $keyNotice = ['error', 'That key was not saved. ' . $check['message']];
                    continue;
                }
                $keyNotice = $check['ok']
                    ? ['success', 'Settings saved. Anthropic accepted the new key.']
                    : ['success', 'Settings saved. ' . $check['message'] . ' — it will be checked on the next batch.'];
                Settings::forget('anthropic_key_rejected');
            }

            $values[$secret] = $new;
        }

        if (Request::bool('clear_google_places_key')) {
            $values['google_places_key'] = '';
        }

        if (Request::bool('clear_ghl_token')) {
            $values['ghl_token'] = '';
        }

        Settings::setMany($values);
        self::flash($keyNotice[0] ?? 'success', $keyNotice[1] ?? 'Settings saved.');

        return $keyNotice;
    }

    public static function settingsTest(string $what): void
    {
        self::requireLogin();
        if (!Auth::isAdmin()) {
            self::forbidden();
        }
        self::requireCsrf();

        // The test buttons live inside the settings form, so a click carries
        // whatever was just typed. Save it before testing — otherwise pasting a
        // key and pressing Test would check the previous one.
        if (Request::input('run_hour') !== '') {
            $notice = self::saveSettings();

            // A key that was just refused was not saved, so testing now would
            // test the old one and hide the refusal behind its result.
            if (($notice[0] ?? '') === 'error') {
                self::redirect('/settings');
            }
        }

        switch ($what) {
            case 'anthropic':
                try {
                    $result = (new Claude(Settings::get('model', 'claude-opus-5')))->testConnection();
                } catch (\Throwable $e) {
                    $result = ['ok' => false, 'message' => $e->getMessage()];
                }

                // A key that works lifts the hold on scheduled batches; one that
                // does not, and comes from the server's environment, says so —
                // replacing it in Settings would change nothing.
                if ($result['ok']) {
                    Settings::forget('anthropic_key_rejected');
                } elseif (Settings::anthropicKeySource() === 'environment') {
                    $result['message'] .= ' This is the key from the server\'s ANTHROPIC_API_KEY environment variable,'
                        . ' which overrides the one saved here — it has to be changed on the server.';
                }
                break;

            case 'ghl':
                $client = GoHighLevel::forUser(null);
                $result = $client === null
                    ? ['ok' => false, 'message' => 'Add a token and location ID first.']
                    : $client->testConnection();
                break;

            case 'local':
                $local = LocalModel::configured();
                $result = $local === null
                    ? ['ok' => false, 'message' => 'Add the server address and a model name first.']
                    : $local->test();
                break;

            case 'email':
                $to = Request::input('test_email');
                if ($to === '') {
                    $to = (string) (Auth::user()['email'] ?? '');
                }
                $result = Mailer::sendTest($to);
                break;

            default:
                $result = ['ok' => false, 'message' => 'Unknown test.'];
        }

        self::flash($result['ok'] ? 'success' : 'error', $result['message']);
        self::redirect('/settings');
    }

    // -------------------------------------------------------------- users

    public static function users(): void
    {
        self::requireLogin();
        if (!Auth::isAdmin()) {
            self::forbidden('Only an admin can manage users.');
        }

        View::page('users', [
            'title' => 'Users',
            'users' => Users::all(),
            'loops' => Users::LOOPS,
        ]);
    }

    public static function usersSave(): void
    {
        self::requireLogin();
        if (!Auth::isAdmin()) {
            self::forbidden();
        }
        self::requireCsrf();

        $id = Request::int('id');
        $email = Request::input('email');
        $name = Request::input('name');

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            self::flash('error', 'A name and a valid email address are both required.');
            self::redirect('/users');
        }

        $existing = Users::findByEmail($email);
        if ($existing !== null && (int) $existing['id'] !== $id) {
            self::flash('error', 'Another account already uses ' . $email . '.');
            self::redirect('/users');
        }

        $data = [
            'name' => $name,
            'email' => $email,
            'role' => Request::input('role') === 'admin' ? 'admin' : 'user',
            'loop' => Request::input('loop'),
            'geography' => Request::input('geography'),
            'requires_password' => Request::bool('requires_password') ? 1 : 0,
            'daily_email' => Request::bool('daily_email') ? 1 : 0,
            'autorun' => Request::bool('autorun') ? 1 : 0,
            'active' => Request::bool('active') ? 1 : 0,
            'ghl_location_id' => Request::input('ghl_location_id'),
        ];

        $password = Request::raw('password');
        if ($password !== '') {
            $data['password'] = $password;
        }

        $ghlToken = Request::raw('ghl_token');
        if ($ghlToken !== '' || Request::bool('clear_ghl_token')) {
            $data['ghl_token'] = Request::bool('clear_ghl_token') ? '' : $ghlToken;
        }

        if ($id > 0) {
            // Never let an admin lock themselves out of their own account.
            if ($id === Auth::id()) {
                $data['role'] = 'admin';
                $data['active'] = 1;
            }
            Users::update($id, $data);
            self::flash('success', $name . ' updated.');
        } else {
            if ($password === '' && $data['requires_password'] === 1) {
                self::flash('error', 'Set a password, or turn off "requires password" for email-only sign-in.');
                self::redirect('/users');
            }
            Users::create($data);
            self::flash('success', $name . ' added.');
        }

        self::redirect('/users');
    }

    public static function usersDelete(): void
    {
        self::requireLogin();
        if (!Auth::isAdmin()) {
            self::forbidden();
        }
        self::requireCsrf();

        $id = Request::int('id');

        if ($id === Auth::id()) {
            self::flash('error', 'You cannot delete the account you are signed in with.');
            self::redirect('/users');
        }

        $user = Users::find($id);
        if ($user === null) {
            self::flash('error', 'No such user.');
            self::redirect('/users');
        }

        Users::delete($id);
        self::flash('success', $user['name'] . ' and their leads were removed.');
        self::redirect('/users');
    }

    /**
     * See Prospector exactly as one of the team does: their Home, their leads,
     * their counts, their GoHighLevel account. Read-only — see
     * blockWritesWhileViewingAs().
     */
    public static function usersViewAs(): void
    {
        self::requireLogin();
        self::requireCsrf();

        $id = Request::int('id');
        $reason = Auth::cannotViewAs($id);
        if ($reason !== null || !Auth::viewAs($id)) {
            self::flash('error', $reason ?? 'Could not switch to that view.');
            self::redirect('/users');
        }

        self::redirect('/dashboard');
    }

    public static function stopViewingAs(): void
    {
        self::requireCsrf();

        if (!Auth::isViewingAs()) {
            self::redirect('/dashboard');
        }

        $name = (string) (Auth::user()['name'] ?? '');
        Auth::stopViewingAs();
        if ($name !== '') {
            self::flash('success', 'Back to your own view. You were viewing as ' . $name . '.');
        }

        self::redirect('/users');
    }

    /**
     * While an admin views as someone, nothing is saved.
     *
     * Anything changed from that view would be recorded under the other
     * person's name — a call logged as Darren's that Darren never made, a
     * reminder set in his inbox — and that is worse than having to switch
     * back to do it. So every POST except the way out is turned away here,
     * once, rather than trusted to each handler.
     */
    public static function blockWritesWhileViewingAs(string $method, string $path): void
    {
        if ($method !== 'POST' || $path === '/view-as/stop' || !Auth::isViewingAs()) {
            return;
        }

        $name = (string) (Auth::user()['name'] ?? 'them');
        $message = 'You are viewing as ' . $name . ', so nothing can be changed. Switch back to make changes.';

        if (Request::wantsJson()) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'message' => $message]);
            exit;
        }

        self::flash('error', $message);
        $back = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $self = rtrim(View::baseUrl(), '/') . '/';
        self::redirect($back !== '' && str_starts_with($back, $self) ? $back : '/dashboard');
    }

    // ------------------------------------------------------------ helpers

    /**
     * A worker that has stopped checking in usually means the machine is asleep,
     * which otherwise shows up only as leads quietly not arriving.
     */
    private static function workerIsStale(): bool
    {
        if (Settings::engine() !== 'worker') {
            return false;
        }

        $seen = Settings::get('worker_last_seen');
        if ($seen === '') {
            return false;
        }

        $timestamp = strtotime($seen . ' UTC');

        return $timestamp !== false && $timestamp < time() - 36 * 3600;
    }

    /** @return array{ok: bool, message: string} */
    private static function pushLeadToGhl(int $leadId): array
    {
        $lead = Leads::find($leadId);
        if ($lead === null) {
            return ['ok' => false, 'message' => 'Lead not found.'];
        }

        $owner = Users::find((int) $lead['user_id']);
        $client = GoHighLevel::forUser($owner);

        if ($client === null) {
            return ['ok' => false, 'message' => 'GoHighLevel is not connected. Add a token and location ID under Settings.'];
        }

        $result = $client->pushLead($lead);

        if (!$result['ok']) {
            Leads::addActivity($leadId, Auth::id(), 'ghl_error', 'GoHighLevel push failed: ' . $result['message']);

            return ['ok' => false, 'message' => $lead['company'] . ': ' . $result['message']];
        }

        $contactId = (string) ($result['contact_id'] ?? '');
        Leads::markSyncedToGhl($leadId, $contactId);
        Leads::addActivity($leadId, Auth::id(), 'ghl', 'Pushed to GoHighLevel (contact ' . $contactId . ')');

        if (Settings::get('ghl_pipeline_id') !== '' && Settings::get('ghl_stage_id') !== '') {
            $opp = $client->createOpportunity($contactId, $lead);
            if ($opp['ok']) {
                Leads::addActivity($leadId, Auth::id(), 'ghl', 'Opportunity created in GoHighLevel');
            }
        }

        return ['ok' => true, 'message' => $lead['company'] . ' pushed to GoHighLevel.'];
    }

    /** @return array<string, mixed> */
    private static function leadFilters(): array
    {
        // Three states, not two: hiding archived leads is the default, but
        // "only archived" is how you find something to unarchive without
        // wading through the working list.
        $archived = Request::input('archived');
        if (!in_array($archived, ['1', 'only'], true)) {
            $archived = '';
        }

        $filters = [
            'search' => Request::input('q'),
            'status' => Request::input('status'),
            'vertical' => Request::input('vertical'),
            'door' => Request::input('door'),
            'min_score' => Request::input('min_score'),
            'in_ghl' => Request::input('in_ghl'),
            'sort' => Request::input('sort', 'newest'),
            'archived' => $archived,
            'include_archived' => $archived !== '',
            'archived_only' => $archived === 'only',
            'run_id' => Request::int('run_id'),
            'unopened' => Request::input('unopened') === '1',
            // '1' for leads someone has been in touch with, '0' for the ones
            // nobody has yet.
            'contacted' => in_array(Request::input('contacted'), ['0', '1'], true) ? Request::input('contacted') : '',
            // Follow-ups due for whoever is looking. A one-off view from the
            // top bar, never remembered — it changes by the hour.
            'due_for' => Request::input('due') === '1' ? Auth::id() : null,
            // New replies, from the top bar. One-off like due_for.
            'replied' => Request::input('replied') === '1',
            // Whose reminders the rows' follow-up tags describe.
            'viewer_id' => Auth::id(),
        ];

        if (Auth::isAdmin()) {
            $owner = Request::int('owner');
            $filters['user_id'] = $owner > 0 ? $owner : null;
        } else {
            $filters['user_id'] = Auth::id();
        }

        return $filters;
    }

    /** Admins see everything; everyone else is scoped to their own leads. */
    private static function scopeUserId(): ?int
    {
        if (!Auth::isAdmin()) {
            return Auth::id();
        }

        $owner = Request::int('owner');

        return $owner > 0 ? $owner : null;
    }

    /** @return list<array<string, mixed>> */
    private static function runnableUsers(): array
    {
        if (Auth::isAdmin()) {
            return array_values(array_filter(
                Users::all(true),
                static fn (array $u): bool => (string) $u['loop'] !== 'none'
            ));
        }

        $user = Auth::user();

        return ($user !== null && (string) $user['loop'] !== 'none') ? [$user] : [];
    }

    public static function requireLogin(): void
    {
        if (!Auth::check()) {
            Auth::start();
            $_SESSION['intended'] = Request::path();
            self::redirect('/login');
        }
    }

    /** Public so the other HTTP controllers can use the one implementation. */
    public static function requireCsrf(): void
    {
        if (!Auth::verifyCsrf(Request::raw('csrf'))) {
            http_response_code(419);
            View::render('error_standalone', [
                'code' => 419,
                'heading' => 'Session expired',
                'message' => 'Reload the page and try that again.',
            ]);
            exit;
        }
    }

    public static function flash(string $type, string $message): void
    {
        Auth::start();
        $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
    }

    /** @return list<array{type: string, message: string}> */
    public static function takeFlash(): array
    {
        Auth::start();
        /** @var list<array{type: string, message: string}> $flash */
        $flash = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);

        return $flash;
    }

    public static function redirect(string $path): never
    {
        $url = str_starts_with($path, 'http') ? $path : View::url(ltrim($path, '/'));
        header('Location: ' . $url);
        exit;
    }

    public static function notFound(string $message = 'Page not found.'): never
    {
        http_response_code(404);
        if (Auth::check()) {
            View::page('error', ['code' => 404, 'heading' => 'Not found', 'message' => $message, 'title' => 'Not found']);
        } else {
            View::render('error_standalone', ['code' => 404, 'heading' => 'Not found', 'message' => $message]);
        }
        exit;
    }

    public static function forbidden(string $message = 'You do not have access to that.'): never
    {
        http_response_code(403);
        View::page('error', ['code' => 403, 'heading' => 'Not allowed', 'message' => $message, 'title' => 'Not allowed']);
        exit;
    }
}
