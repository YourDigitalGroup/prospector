<?php

use Prospector\Auth;
use Prospector\Leads;
use Prospector\Support\Clock;
use Prospector\Support\View;

/**
 * @var list<array<string, mixed>> $leads
 * @var array<string, mixed> $filters
 * @var int $total
 * @var int $page
 * @var int $pages
 * @var array{verticals: list<string>, doors: list<string>} $facets
 * @var list<array<string, mixed>> $owners
 * @var bool $ghlReady
 * @var list<array<string, mixed>> $workflows
 * @var list<array<string, mixed>> $emailTemplates
 * @var string $csrf
 */

$isAdmin = Auth::isAdmin();

// Everything that should survive pagination and the CSV export link.
$query = array_filter([
    'q' => $filters['search'] ?? '',
    'status' => $filters['status'] ?? '',
    'vertical' => $filters['vertical'] ?? '',
    'door' => $filters['door'] ?? '',
    'min_score' => $filters['min_score'] ?? '',
    'in_ghl' => $filters['in_ghl'] ?? '',
    'sort' => $filters['sort'] ?? '',
    'owner' => $isAdmin ? ($filters['user_id'] ?? '') : '',
    'archived' => $filters['archived'] ?? '',
    'run_id' => !empty($filters['run_id']) ? $filters['run_id'] : '',
    'unopened' => !empty($filters['unopened']) ? '1' : '',
    'contacted' => $filters['contacted'] ?? '',
    'due' => !empty($filters['due_for']) ? '1' : '',
    'replied' => !empty($filters['replied']) ? '1' : '',
], static fn ($v): bool => $v !== '' && $v !== null);

// The one-click "who have I been in touch with" switch. It keeps every other
// filter, and carries f=1 so it sticks like anything set in the panel — this is
// a way of working the list, not a one-off look.
$contactedOn = ($filters['contacted'] ?? '') === '1';
$contactedToggle = array_diff_key($query, ['contacted' => true, 'page' => true]) + ['f' => '1'];
if (!$contactedOn) {
    $contactedToggle['contacted'] = '1';
}

// "Clear filters" should only appear when something is actually narrowing the
// list — the default sort order does not count.
$narrowing = $query;
if (($narrowing['sort'] ?? '') === 'newest') {
    unset($narrowing['sort']);
}
$hasFilters = $narrowing !== [];

$returnTo = '/leads' . ($query !== [] ? '?' . http_build_query($query) : '');
?>

<?php if (empty($filters['unopened'])): ?>
    <?php $showOwners = $isAdmin; require __DIR__ . '/partials/notices.php'; ?>
<?php endif; ?>

<div class="page-head">
    <div>
        <h1><?= !empty($filters['due_for']) ? 'Follow-ups due' : (!empty($filters['replied']) ? 'New replies' : 'Leads') ?></h1>
        <div class="sub">
            <?= number_format($total) ?> <?= $total === 1 ? 'lead' : 'leads' ?> match
            <?php if (!empty($filters['replied'])): ?>
                — people who wrote back since their lead was last opened. Open one to read it; it drops off this list.
            <?php elseif (!empty($filters['due_for'])): ?>
                — reminders you set that have come due. Log a call or email, or mark one done, and it drops off.
            <?php elseif (($filters['contacted'] ?? '') === '1'): ?>
                — ones you have called, emailed, texted or met
            <?php elseif (($filters['contacted'] ?? '') === '0'): ?>
                — nobody has been in touch yet
            <?php endif; ?>
            <?php if (!empty($filters['archived_only'])): ?>
                — archived only
            <?php elseif (!empty($filters['include_archived'])): ?>
                (including archived)
            <?php endif; ?>
        </div>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-primary" href="<?= View::e(View::url('leads/new')) ?>">
            <?php $name = 'plus'; $size = 15; require __DIR__ . '/partials/icon.php'; ?>
            New lead
        </a>
        <a class="btn" href="<?= View::e(View::url('leads/import')) ?>">
            <?php $name = 'list'; $size = 15; require __DIR__ . '/partials/icon.php'; ?>
            Upload leads
        </a>
        <a class="btn" href="<?= View::e(View::url('leads/export', $query)) ?>">
            <?php $name = 'download'; $size = 15; require __DIR__ . '/partials/icon.php'; ?>
            Export CSV
        </a>
        <a class="btn btn-contacted<?= $contactedOn ? ' is-on' : '' ?>"
           href="<?= View::e(View::url('leads', $contactedToggle)) ?>"
           aria-pressed="<?= $contactedOn ? 'true' : 'false' ?>"
           title="<?= $contactedOn ? 'Show every lead again' : 'Only the leads you have called, emailed, texted or met' ?>">
            <?php $name = 'check'; $size = 15; require __DIR__ . '/partials/icon.php'; ?>
            <?= $contactedOn ? 'Contacted only' : 'Show contacted' ?>
        </a>
        <?php if ($hasFilters): ?>
            <a class="btn btn-ghost" href="<?= View::e(View::url('leads', ['clear' => '1'])) ?>">Clear filters</a>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <?php require __DIR__ . '/partials/filters_toggle.php'; ?>
    <form method="get" action="<?= View::e(View::url('leads')) ?>" class="filters collapsible" id="filters">
        <?php /* Marks a submission as coming from this panel, which is what
                 makes the filters stick until cleared. Links that open the list
                 pre-filtered — the unopened pill, a batch, a dashboard tile —
                 do not carry it, so a one-off look does not replace them. */ ?>
        <input type="hidden" name="f" value="1">
        <div class="field grow">
            <label for="f-q">Search</label>
            <input type="search" id="f-q" name="q" value="<?= View::e($filters['search'] ?? '') ?>"
                   placeholder="Company, person, market, evidence">
        </div>

        <?php if ($isAdmin): ?>
            <div class="field">
                <label for="f-owner">Owner</label>
                <select id="f-owner" name="owner" data-autosubmit>
                    <option value="">Everyone</option>
                    <?php foreach ($owners as $owner): ?>
                        <option value="<?= (int) $owner['id'] ?>"
                            <?= (int) ($filters['user_id'] ?? 0) === (int) $owner['id'] ? 'selected' : '' ?>>
                            <?= View::e($owner['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>

        <div class="field">
            <label for="f-status">Status</label>
            <select id="f-status" name="status" data-autosubmit>
                <option value="">Any status</option>
                <?php foreach (Leads::STATUSES as $key => $label): ?>
                    <option value="<?= View::e($key) ?>" <?= ($filters['status'] ?? '') === $key ? 'selected' : '' ?>>
                        <?= View::e($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <?php if ($facets['verticals'] !== []): ?>
            <div class="field">
                <label for="f-vertical">Vertical</label>
                <select id="f-vertical" name="vertical" data-autosubmit>
                    <option value="">All verticals</option>
                    <?php foreach ($facets['verticals'] as $vertical): ?>
                        <option value="<?= View::e($vertical) ?>" <?= ($filters['vertical'] ?? '') === $vertical ? 'selected' : '' ?>>
                            <?= View::e($vertical) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>

        <?php if ($facets['doors'] !== []): ?>
            <div class="field">
                <label for="f-door">Buyer door</label>
                <select id="f-door" name="door" data-autosubmit>
                    <option value="">All doors</option>
                    <?php foreach ($facets['doors'] as $door): ?>
                        <option value="<?= View::e($door) ?>" <?= ($filters['door'] ?? '') === $door ? 'selected' : '' ?>>
                            <?= View::e($door) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>

        <div class="field">
            <label for="f-score">Min fit</label>
            <select id="f-score" name="min_score" data-autosubmit>
                <option value="">Any score</option>
                <?php foreach ([70, 75, 80, 85, 90] as $score): ?>
                    <option value="<?= $score ?>" <?= (string) ($filters['min_score'] ?? '') === (string) $score ? 'selected' : '' ?>>
                        <?= $score ?>+
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="field">
            <label for="f-ghl">GoHighLevel</label>
            <select id="f-ghl" name="in_ghl" data-autosubmit>
                <option value="">Any</option>
                <option value="yes" <?= ($filters['in_ghl'] ?? '') === 'yes' ? 'selected' : '' ?>>Pushed</option>
                <option value="no" <?= ($filters['in_ghl'] ?? '') === 'no' ? 'selected' : '' ?>>Not pushed</option>
            </select>
        </div>

        <div class="field">
            <label for="f-sort">Sort</label>
            <select id="f-sort" name="sort" data-autosubmit>
                <?php
                $sorts = [
                    'newest' => 'Newest first',
                    'score' => 'Highest fit',
                    'status' => 'By status',
                    'company' => 'Company A–Z',
                    'oldest' => 'Oldest first',
                ];
                foreach ($sorts as $key => $label): ?>
                    <option value="<?= View::e($key) ?>" <?= ($filters['sort'] ?? 'newest') === $key ? 'selected' : '' ?>>
                        <?= View::e($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="field">
            <label for="f-unopened">Opened</label>
            <select id="f-unopened" name="unopened" data-autosubmit>
                <option value="">Any</option>
                <option value="1" <?= !empty($filters['unopened']) ? 'selected' : '' ?>>Not opened yet</option>
            </select>
        </div>

        <div class="field">
            <label for="f-contacted">Contacted</label>
            <select id="f-contacted" name="contacted" data-autosubmit>
                <option value="">Anyone</option>
                <option value="1" <?= ($filters['contacted'] ?? '') === '1' ? 'selected' : '' ?>>Contacted</option>
                <option value="0" <?= ($filters['contacted'] ?? '') === '0' ? 'selected' : '' ?>>Not yet contacted</option>
            </select>
        </div>

        <div class="field">
            <label for="f-archived">Archived</label>
            <select id="f-archived" name="archived" data-autosubmit>
                <option value="">Hidden</option>
                <option value="1" <?= ($filters['archived'] ?? '') === '1' ? 'selected' : '' ?>>Included</option>
                <option value="only" <?= ($filters['archived'] ?? '') === 'only' ? 'selected' : '' ?>>Only archived</option>
            </select>
        </div>

        <button type="submit" class="btn">Apply</button>
    </form>

    <?php if ($leads === []): ?>
        <div class="empty">
            <?php $name = 'inbox'; $size = 32; require __DIR__ . '/partials/icon.php'; ?>
            <h3>No leads match</h3>
            <p>
                <?php if ($hasFilters): ?>
                    Loosen a filter, or clear them all to see everything delivered so far.
                <?php else: ?>
                    Nothing has been delivered yet. Batches run automatically each weekday morning, or you
                    can start one now from the Batches screen — or add someone you have already spoken to.
                <?php endif; ?>
            </p>
            <?php if ($hasFilters): ?>
                <a class="btn" href="<?= View::e(View::url('leads', ['clear' => '1'])) ?>">Clear filters</a>
            <?php else: ?>
                <a class="btn btn-primary" href="<?= View::e(View::url('leads/new')) ?>">Add a lead by hand</a>
                <a class="btn" href="<?= View::e(View::url('runs')) ?>">Go to batches</a>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <?php /* No confirm attribute on the form itself. Every button in the bulk
                 bar submits this one form — mark, log, push, archive, delete — so
                 a form-level confirm asked "Delete for good?" before all of them.
                 It lives on the Delete button, and only that button asks. */ ?>
        <form method="post" action="<?= View::e(View::url('leads/bulk')) ?>" data-bulk-form>
            <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
            <input type="hidden" name="return" value="<?= View::e($returnTo) ?>">

            <?php /* Marking a lead is a choice between seven things, so it stays a
                     dropdown. Everything else is one thing you either want or do not,
                     and burying "push to GoHighLevel" as the eighth option of a select
                     made it a three-click job to do something that should be one. */ ?>
            <div class="bulkbar hidden" data-bulk-bar>
                <span class="count" data-bulk-count>0 leads selected</span>

                <span class="bulk-group">
                    <select name="bulk_action" aria-label="Mark the selected leads as">
                        <option value="">Choose an action…</option>
                        <?php foreach (Leads::STATUSES as $key => $label): ?>
                            <option value="<?= View::e($key) ?>">Mark <?= View::e(strtolower($label)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-sm">Apply</button>
                </span>

                <?php /* Logging what you did to a selection, which is how it
                         actually happens — you work down a list making calls,
                         then tick the ones you got through to. Its own picker
                         rather than more entries in the one above: a
                         disposition and an action are different things and
                         mixing them in one menu invites setting the wrong one. */ ?>
                <span class="bulk-group">
                    <select name="log_action" aria-label="Log what you did to the selected leads">
                        <option value="">Log what you did…</option>
                        <?php foreach (Leads::ACTIONS as $key => $label): ?>
                            <option value="<?= View::e($key) ?>"><?= View::e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-sm" name="bulk_action" value="log">Log</button>
                </span>

                <?php if ($ghlReady): ?>
                    <?php /* type=button, not submit: this one opens the composer
                             rather than posting the bulk form. */ ?>
                    <button type="button" class="btn btn-sm btn-send" data-open-dialog="bulk-compose">
                        <?php $name = 'mail'; $size = 14; require __DIR__ . '/partials/icon.php'; ?>
                        Send an email
                    </button>

                    <button type="submit" class="btn btn-sm btn-ghl" name="bulk_action" value="ghl"
                            data-busy="Pushing…">
                        <?php $name = 'link'; $size = 14; require __DIR__ . '/partials/icon.php'; ?>
                        Push to GoHighLevel
                    </button>
                <?php endif; ?>

                <?php if ($workflows !== []): ?>
                    <span class="bulk-group">
                        <select name="workflow_id" aria-label="Which automation" data-enrol-picker
                                onchange="this.form.workflow_name.value = this.options[this.selectedIndex].text">
                            <option value="">Add to an automation…</option>
                            <?php foreach ($workflows as $workflow): ?>
                                <option value="<?= View::e($workflow['id'] ?? '') ?>">
                                    <?= View::e($workflow['name'] ?? 'Untitled workflow') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <input type="hidden" name="workflow_name" value="">
                        <button type="submit" class="btn btn-sm" name="bulk_action" value="enrol">Add</button>
                    </span>
                <?php elseif ($isAdmin): ?>
                    <span class="dim small">
                        Filter to one owner to add leads to their automations —
                        workflows belong to a sub-account.
                    </span>
                <?php endif; ?>

                <?php if (!empty($filters['archived_only']) || !empty($filters['include_archived'])): ?>
                    <button type="submit" class="btn btn-sm" name="bulk_action" value="restore">
                        <?php $name = 'unarchive'; $size = 14; require __DIR__ . '/partials/icon.php'; ?>
                        Unarchive
                    </button>
                <?php endif; ?>

                <button type="submit" class="btn btn-sm" name="bulk_action" value="archive">
                    <?php $name = 'archive'; $size = 14; require __DIR__ . '/partials/icon.php'; ?>
                    Archive
                </button>

                <button type="submit" class="btn btn-sm btn-delete" name="bulk_action" value="delete"
                        data-confirm-dialog="bulk-delete-confirm">
                    <?php $name = 'trash'; $size = 14; require __DIR__ . '/partials/icon.php'; ?>
                    Delete
                </button>
            </div>

            <?php /* The select-all in the table header is gone on a phone, because
                     the header row is. Without this there is no way to pick every
                     lead on the screen at the size where tapping forty checkboxes
                     is the least appealing. */ ?>
            <label class="select-all mobile-only">
                <input type="checkbox" data-check-all class="check-box"
                       aria-label="Select every lead on this page">
                Select all <?= count($leads) ?> on this page
            </label>

            <div class="table-scroll">
                <table class="data compact">
                    <thead>
                    <tr>
                        <th class="shrink">
                            <input type="checkbox" data-check-all aria-label="Select all leads on this page"
                                   class="check-box">
                        </th>
                        <th class="shrink">Fit</th>
                        <th class="cell-compact"></th>
                        <th>Company</th>
                        <th>Contact</th>
                        <th>Market</th>
                        <th>Why them</th>
                        <th>Status</th>
                        <?php if ($isAdmin): ?><th>Owner</th><?php endif; ?>
                        <th class="right nowrap">Delivered</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($leads as $lead): ?>
                        <tr<?= $lead['archived_at'] !== null ? ' style="opacity:.6"' : '' ?>>
                            <td class="shrink">
                                <input type="checkbox" name="ids[]" value="<?= (int) $lead['id'] ?>" data-check-row
                                       aria-label="Select <?= View::e($lead['company']) ?>"
                                       class="check-box">
                            </td>
                            <td class="shrink"><?php $value = $lead['fit_score']; require __DIR__ . '/partials/score.php'; ?></td>

                            <?php /* The phone row. A deliberate one-liner rather than the
                                     desktop cells squeezed down: company, then who, then
                                     nothing else. Hidden above 720px, where the real columns
                                     take over. Writing it out beats hiding six cells and
                                     digging one name back out of a seventh with selectors
                                     that break the moment a column is renamed. */ ?>
                            <td class="cell-compact">
                                <a href="<?= View::e(View::url('leads/' . $lead['id'])) ?>">
                                    <?php if ($lead['opened_at'] === null): ?>
                                        <span class="unopened-dot" title="Nobody has opened this yet"></span>
                                    <?php endif; ?>
                                    <span class="compact-name"><?= View::e($lead['company']) ?></span>
                                    <?php if (!empty($lead['decision_maker'])): ?>
                                        <span class="compact-sub"><?= View::e($lead['decision_maker']) ?></span>
                                    <?php endif; ?>
                                </a>
                                <?php if ($lead['ghl_contact_id'] !== null): ?>
                                    <span class="badge badge-high" title="In GoHighLevel">GHL</span>
                                <?php endif; ?>
                                <?php /* The last action has to be here too. The status cell it
                                         also lives in is one of the ones the one-line phone row
                                         replaces, so without this it is invisible on exactly the
                                         screen the list gets worked from. */ ?>
                                <?php if (\Prospector\Replies::showsTag($lead)): ?>
                                    <span class="tag-reply tag-trailing<?= \Prospector\Replies::isNew($lead) ? ' is-new' : '' ?>" title="<?= View::e((string) ($lead['reply_excerpt'] ?? '')) ?>">Replied · <?= View::e(Leads::sinceLabel((string) $lead['reply_at'])) ?></span>
                                <?php endif; ?>
                                <?php if (!empty($lead['last_action'])): ?>
                                    <span class="tag-action tag-trailing" title="<?= View::e(Leads::actionLabel((string) $lead['last_action'])) ?>, <?= View::e(Clock::display((string) $lead['last_action_at'], 'M j, Y')) ?>"><?= View::e(Leads::actionShort((string) $lead['last_action']) . ' · ' . Leads::sinceLabel((string) $lead['last_action_at'])) ?></span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <div class="cell-primary">
                                    <?php if ($lead['opened_at'] === null): ?>
                                        <span class="unopened-dot" title="Nobody has opened this yet"></span>
                                    <?php endif; ?>
                                    <a href="<?= View::e(View::url('leads/' . $lead['id'])) ?>"><?= View::e($lead['company']) ?></a>
                                    <?php if ($lead['ghl_contact_id'] !== null): ?>
                                        <span class="badge badge-high" title="In GoHighLevel">GHL</span>
                                    <?php endif; ?>
                                </div>
                                <div class="cell-sub">
                                    <?= View::e($lead['vertical'] ?? '—') ?>
                                    <?php if (!empty($lead['door'])): ?> · <?= View::e($lead['door']) ?><?php endif; ?>
                                </div>
                            </td>
                            <td>
                                <?php if (!empty($lead['decision_maker'])): ?>
                                    <div><?= View::e($lead['decision_maker']) ?></div>
                                <?php else: ?>
                                    <div class="muted">Not named</div>
                                <?php endif; ?>
                                <?php if (!empty($lead['decision_maker']) && !empty($lead['title'])): ?>
                                    <?php /* Only when there is one — an empty title line was
                                             pushing everything below it down on leads without. */ ?>
                                    <div class="cell-sub"><?= View::e($lead['title']) ?></div>
                                <?php endif; ?>
                                <?php /* The last thing done, under who it was done to — after the
                                         title rather than between it and the name it belongs to.
                                         Built on one line: a pill laid out across several lines of
                                         template carries dozens of spaces inside it, which is where
                                         the uneven gaps came from. */ ?>
                                <?php if (!empty($lead['last_action']) || !empty($lead['next_reminder_at']) || \Prospector\Replies::showsTag($lead)): ?>
                                    <div class="tag-row"><?php if (\Prospector\Replies::showsTag($lead)): ?><span class="tag-reply<?= \Prospector\Replies::isNew($lead) ? ' is-new' : '' ?>" title="<?= View::e((string) ($lead['reply_excerpt'] ?? '')) ?>">Replied · <?= View::e(Leads::sinceLabel((string) $lead['reply_at'])) ?></span><?php endif; ?><?php if (!empty($lead['last_action'])): ?><span class="tag-action" title="<?= View::e(Clock::display((string) $lead['last_action_at'], 'M j, Y')) ?>"><?= View::e(Leads::actionLabel((string) $lead['last_action']) . ' · ' . Leads::sinceLabel((string) $lead['last_action_at'])) ?></span><?php endif; ?><?php if (!empty($lead['next_reminder_at'])): ?><?php $reminderDue = \Prospector\Reminders::isDue(['due_at' => $lead['next_reminder_at']]); ?> <span class="tag-reminder<?= $reminderDue ? ' is-due' : '' ?>" title="Follow-up reminder"><?= View::e(($reminderDue ? 'Follow up now' : 'Follow up ' . Clock::display((string) $lead['next_reminder_at'], 'D M j'))) ?></span><?php endif; ?></div>
                                <?php endif; ?>
                                <?php if (!empty($lead['email'])): ?>
                                    <div class="cell-sub">
                                        <a href="mailto:<?= View::e($lead['email']) ?>"><?= View::e($lead['email']) ?></a>
                                        <?php if (!empty($lead['email_confidence'])): ?>
                                            <span class="badge badge-<?= View::e($lead['email_confidence']) ?>">
                                                <?= View::e($lead['email_confidence']) ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>

                                <?php if (\Prospector\Enrich::isThin($lead)): ?>
                                    <form method="post" class="inline-form"
                                          action="<?= View::e(View::url('leads/' . $lead['id'] . '/dig')) ?>">
                                        <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                                        <button class="linkish" type="submit"
                                                title="Search business sources for a work email or phone">
                                            <?php $name = 'search'; $size = 12; require __DIR__ . '/partials/icon.php'; ?>
                                            Dig for details
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </td>
                            <td class="nowrap"><?= View::e($lead['market'] ?? '—') ?></td>
                            <td class="cell-clip small dim"><?= View::e(mb_strimwidth((string) ($lead['why'] ?? ''), 0, 150, '…')) ?></td>
                            <td class="nowrap">
                                <span class="badge badge-<?= View::e($lead['status']) ?>">
                                    <?= View::e(Leads::statusLabel((string) $lead['status'])) ?>
                                </span>
                            </td>
                            <?php if ($isAdmin): ?>
                                <td class="nowrap small dim"><?= View::e($lead['owner_name']) ?></td>
                            <?php endif; ?>
                            <td class="right nowrap small muted"><?= View::e(Clock::display((string) $lead['created_at'], 'M j')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </form>

        <?php /* Both dialogs sit outside the bulk form: a <form> inside a <form>
                 is invalid and the browser silently drops the inner one, which
                 would post the compose fields to the bulk endpoint. They pick up
                 the ticked leads through app.js instead. */ ?>
        <?php /* "Send an email" asks one question — which template — and then
                 hands over to the email screens, where every email is
                 previewed, tested and fixed before anything goes. */ ?>
        <dialog class="sheet sheet-sm" id="bulk-compose">
            <form method="post" action="<?= View::e(View::url('emails/start')) ?>" data-bulk-recipients>
                <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                <input type="hidden" name="return" value="<?= View::e($returnTo) ?>">

                <div class="sheet-head">
                    <h2>Email <span data-bulk-recipient-count>the selected leads</span></h2>
                    <button type="button" class="icon-btn" data-close-dialog aria-label="Close">&times;</button>
                </div>

                <div class="sheet-body">
                    <p class="hint">
                        One email each, from you to that person alone. You'll see every one
                        before it goes, and can test and fix them first.
                    </p>
                    <fieldset class="bare template-choices">
                        <legend>Start from</legend>
                        <label class="template-choice">
                            <input type="radio" name="template_id" value="0" checked>
                            <span><strong>A blank email</strong><span class="dim">Write it from scratch</span></span>
                        </label>
                        <?php foreach ($emailTemplates as $template): ?>
                            <label class="template-choice">
                                <input type="radio" name="template_id" value="<?= (int) $template['id'] ?>">
                                <span>
                                    <strong><?= View::e($template['name']) ?></strong>
                                    <span class="dim truncate"><?= View::e((string) $template['subject'] ?: '(no subject)') ?></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                    <?php if ($emailTemplates === []): ?>
                        <p class="hint mb-0">No templates yet — <a href="<?= View::e(View::url('templates/new')) ?>">make one</a>, or save the one you write as a template.</p>
                    <?php endif; ?>
                </div>

                <div class="sheet-foot">
                    <button type="submit" class="btn btn-send">
                        <?php $name = 'mail'; $size = 15; require __DIR__ . '/partials/icon.php'; ?>
                        Next: write &amp; preview
                    </button>
                    <button type="button" class="btn btn-ghost" data-close-dialog>Cancel</button>
                </div>
            </form>
        </dialog>

        <dialog class="sheet sheet-sm" id="bulk-delete-confirm">
            <div class="sheet-head">
                <h2>Delete for good?</h2>
                <button type="button" class="icon-btn" data-confirm-no aria-label="Close">&times;</button>
            </div>
            <div class="sheet-body">
                <p>
                    <strong data-confirm-count>These leads</strong> and everything on them —
                    notes, timeline, drafted email — go permanently. This cannot be undone.
                </p>
                <p class="hint">
                    Archive instead if you only want them out of the working list; an archived
                    lead keeps its history and can be brought back.
                </p>
            </div>
            <div class="sheet-foot">
                <button type="button" class="btn btn-delete" data-confirm-go>Delete permanently</button>
                <button type="button" class="btn btn-ghost" data-confirm-no>Keep them</button>
            </div>
        </dialog>

        <?php if ($pages > 1): ?>
            <div class="pagination">
                <?php if ($page > 1): ?>
                    <a href="<?= View::e(View::url('leads', $query + ['page' => $page - 1])) ?>">Previous</a>
                <?php endif; ?>

                <?php
                $start = max(1, $page - 2);
                $end = min($pages, $start + 4);
                for ($i = $start; $i <= $end; $i++): ?>
                    <?php if ($i === $page): ?>
                        <span class="is-current"><?= $i ?></span>
                    <?php else: ?>
                        <a href="<?= View::e(View::url('leads', $query + ['page' => $i])) ?>"><?= $i ?></a>
                    <?php endif; ?>
                <?php endfor; ?>

                <?php if ($page < $pages): ?>
                    <a href="<?= View::e(View::url('leads', $query + ['page' => $page + 1])) ?>">Next</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
