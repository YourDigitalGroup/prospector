<?php

use Prospector\Sends;
use Prospector\Support\Clock;
use Prospector\Support\View;

/**
 * Step 3: every email, one at a time, exactly as each person gets it.
 *
 * Left, everybody on the send, flagged where it is worth stopping: won't go,
 * has a blank, fixed by hand, taken off. Right, the selected person's email,
 * rendered by the same code as the real send, with the way to fix it, take
 * them off, or send a test. After sending, the same screen shows who got
 * theirs.
 *
 * @var array<string, mixed>       $send
 * @var list<array{item: array<string, mixed>, email: array<string, mixed>}> $rows
 * @var int                        $index
 * @var array{item: array<string, mixed>, email: array<string, mixed>} $current
 * @var int|null                   $prev
 * @var int|null                   $next
 * @var int                        $readyCount
 * @var int                        $liveCount
 * @var array{total: int, pending: int, sent: int, failed: int} $progress
 * @var string                     $testEmails
 * @var bool                       $isDraft
 */

$sendId = (int) $send['id'];
$base = 'emails/' . $sendId;
$item = $current['item'];
$email = $current['email'];
$lead = $item['lead'];
$removed = $item['status'] === 'removed';
$sending = (string) $send['status'] === 'sending';
$who = trim((string) ($lead['decision_maker'] ?? '')) !== '' ? (string) $lead['decision_maker'] : (string) $lead['company'];
?>

<?php if ($sending): ?>
    <?php /* Fills in as each one goes. A plain refresh rather than script, so it
             works anywhere and stops by itself once the send is done. */ ?>
    <meta http-equiv="refresh" content="4">
<?php endif; ?>

<div class="page-head">
    <div>
        <h1><?= $isDraft ? 'Preview every email' : ($sending ? 'Sending…' : 'Sent') ?></h1>
        <div class="sub">
            <?php if ($isDraft): ?>
                <?= $readyCount ?> <?= $readyCount === 1 ? 'email' : 'emails' ?> ready to go, each to one person.
                Page through them, fix anything, and send a test before you send.
            <?php else: ?>
                <?= $progress['sent'] ?> of <?= $progress['total'] ?> sent<?= $progress['failed'] > 0 ? ', ' . $progress['failed'] . ' not sent' : '' ?><?= $progress['pending'] > 0 ? ', ' . $progress['pending'] . ' still to go' : '' ?>.
                <?php if (!empty($send['finished_at'])): ?>Finished <?= View::e(Clock::relative($send['finished_at'])) ?>.<?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
    <div class="page-head-actions">
        <?php if ($isDraft): ?>
            <span class="steps" aria-label="Steps">
                <a class="step" href="<?= View::e(View::url($base)) ?>">1 Write</a>
                <span class="step is-current">2 Preview &amp; test</span>
                <span class="step">3 Send</span>
            </span>
        <?php else: ?>
            <a class="btn btn-ghost" href="<?= View::e(View::url('emails')) ?>">All emails</a>
        <?php endif; ?>
    </div>
</div>

<?php if (!$isDraft && $progress['total'] > 0): ?>
    <div class="send-progress" role="progressbar" aria-valuemin="0" aria-valuemax="<?= $progress['total'] ?>" aria-valuenow="<?= $progress['sent'] + $progress['failed'] ?>">
        <span class="send-progress-sent" style="width:<?= round(100 * $progress['sent'] / $progress['total'], 1) ?>%"></span>
        <span class="send-progress-failed" style="width:<?= round(100 * $progress['failed'] / $progress['total'], 1) ?>%"></span>
    </div>
<?php endif; ?>

<div class="review">
    <aside class="card review-list" aria-label="Recipients">
        <div class="card-head">
            <h2><?= $liveCount ?> <?= $liveCount === 1 ? 'recipient' : 'recipients' ?></h2>
        </div>
        <ol class="recipients">
            <?php foreach ($rows as $i => $row): ?>
                <?php
                $r = $row['item'];
                $e = $row['email'];
                $l = $r['lead'];
                $flag = match (true) {
                    $r['status'] === 'removed' => ['off', 'Taken off'],
                    $r['status'] === 'sent' => ['sent', 'Sent'],
                    $r['status'] === 'failed' => ['bad', 'Not sent'],
                    $r['status'] === 'sending' => ['wait', 'Sending'],
                    !$e['ready'] => ['bad', "Won't send"],
                    $e['unresolved'] !== [] => ['warn', 'Has a blank'],
                    $e['guessed'] => ['warn', 'Guessed address'],
                    Sends::isEdited($r) => ['edit', 'Edited'],
                    default => null,
                };
                ?>
                <li>
                    <a class="recipient<?= $i === $index ? ' is-current' : '' ?><?= $r['status'] === 'removed' ? ' is-off' : '' ?>"
                       href="<?= View::e(View::url($base . '/review', ['item' => (int) $r['id']])) ?>"
                       <?= $i === $index ? 'aria-current="true"' : '' ?>>
                        <span class="recipient-main">
                            <span class="recipient-name truncate"><?= View::e(trim((string) ($l['decision_maker'] ?? '')) ?: (string) $l['company']) ?></span>
                            <span class="recipient-sub truncate"><?= View::e(trim((string) ($l['decision_maker'] ?? '')) !== '' ? (string) $l['company'] : ((string) ($l['email'] ?? '') ?: 'No email')) ?></span>
                        </span>
                        <?php if ($flag !== null): ?>
                            <span class="rflag rflag-<?= $flag[0] ?>"><?= View::e($flag[1]) ?></span>
                        <?php endif; ?>
                    </a>
                </li>
            <?php endforeach; ?>
        </ol>
    </aside>

    <section class="review-main">
        <div class="card">
            <div class="card-head review-head">
                <div class="review-pager">
                    <?php if ($prev !== null): ?>
                        <a class="btn btn-sm" href="<?= View::e(View::url($base . '/review', ['item' => $prev])) ?>" data-key-prev>&larr; Previous</a>
                    <?php else: ?>
                        <span class="btn btn-sm is-disabled" aria-disabled="true">&larr; Previous</span>
                    <?php endif; ?>
                    <span class="review-count"><?= $index + 1 ?> of <?= count($rows) ?></span>
                    <?php if ($next !== null): ?>
                        <a class="btn btn-sm" href="<?= View::e(View::url($base . '/review', ['item' => $next])) ?>" data-key-next>Next &rarr;</a>
                    <?php else: ?>
                        <span class="btn btn-sm is-disabled" aria-disabled="true">Next &rarr;</span>
                    <?php endif; ?>
                </div>

                <?php if ($isDraft): ?>
                    <div class="btn-row">
                        <?php if (!$removed): ?>
                            <a class="btn btn-sm" href="<?= View::e(View::url($base . '/item/' . (int) $item['id'])) ?>">
                                <?php $name = 'edit'; $size = 14; require dirname(__DIR__) . '/partials/icon.php'; ?>
                                Edit this one
                            </a>
                        <?php endif; ?>
                        <form method="post" action="<?= View::e(View::url($base . '/item/' . (int) $item['id'] . '/' . ($removed ? 'restore' : 'remove'))) ?>" class="inline-form">
                            <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                            <button type="submit" class="btn btn-sm btn-ghost"><?= $removed ? 'Put back on' : 'Take off this send' ?></button>
                        </form>
                    </div>
                <?php endif; ?>
            </div>

            <div class="card-body">
                <?php if ($removed): ?>
                    <div class="alert alert-info mb-sm"><div>Taken off — nothing will be sent to <?= View::e($who) ?>.</div></div>
                <?php elseif ($item['status'] === 'failed'): ?>
                    <div class="alert alert-error mb-sm"><div>Not sent: <?= View::e((string) $item['error']) ?></div></div>
                <?php elseif ($item['status'] === 'sent'): ?>
                    <div class="alert alert-success mb-sm"><div>Sent <?= View::e(Clock::relative($item['sent_at'])) ?>.</div></div>
                <?php elseif (!$email['ready']): ?>
                    <div class="alert alert-error mb-sm"><div>Won't be sent: <?= View::e($email['reason']) ?> <a href="<?= View::e(View::url('leads/' . (int) $lead['id'])) ?>">Open the lead</a></div></div>
                <?php endif; ?>

                <?php if ($email['unresolved'] !== [] && !$removed): ?>
                    <div class="alert alert-warning mb-sm">
                        <div>
                            <strong>{{<?= View::e(implode('}}, {{', $email['unresolved'])) ?>}}</strong>
                            <?= count($email['unresolved']) === 1 ? "isn't a detail Prospector knows" : "aren't details Prospector knows" ?>,
                            so <?= count($email['unresolved']) === 1 ? 'it' : 'they' ?> would arrive exactly like that. Fix the spelling in the message.
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($isDraft && Sends::isEdited($item)): ?>
                    <p class="hint mb-sm">Edited by hand — changes to the shared message won't touch this one.</p>
                <?php endif; ?>

                <dl class="envelope">
                    <dt>From</dt><dd><?= View::e($email['from'] !== '' ? $email['from'] : 'The GoHighLevel sub-account') ?></dd>
                    <dt>To</dt>
                    <dd>
                        <?= View::e($email['to'] !== '' ? $email['to'] : 'No email address') ?> <span class="dim">· only them</span>
                        <?php if ($email['guessed']): ?>
                            <span class="badge badge-pattern" title="Worked out from the company's email format, never confirmed. It may bounce.">Guessed address</span>
                        <?php endif; ?>
                    </dd>
                    <dt>Subject</dt><dd class="envelope-subject"><?= View::e($email['subject']) ?></dd>
                    <?php if ($email['attachments'] !== []): ?>
                        <dt>Files</dt>
                        <dd>
                            <?php foreach ($email['attachments'] as $url): ?>
                                <a class="attach-chip" href="<?= View::e($url) ?>" target="_blank" rel="noopener"><?= View::e(rawurldecode(basename($url))) ?></a>
                            <?php endforeach; ?>
                        </dd>
                    <?php endif; ?>
                </dl>

                <?php /* Sandboxed with nothing allowed: the email is shown, never
                         run. srcdoc keeps it on this page with no extra route. */ ?>
                <iframe class="email-frame" sandbox title="The email to <?= View::e($who) ?>"
                        srcdoc="<?= View::e('<!doctype html><html><head><meta charset="utf-8"><base target="_blank"><style>body{margin:0;padding:18px 20px;background:#fff;color:#1d2330}img{max-width:100%;height:auto}</style></head><body>' . (string) $email['html'] . '</body></html>') ?>"></iframe>
            </div>
        </div>

        <?php if ($isDraft): ?>
            <div class="grid grid-2 review-actions">
                <div class="card">
                    <div class="card-head"><h2>Send a test</h2></div>
                    <form method="post" action="<?= View::e(View::url($base . '/test')) ?>" class="card-body">
                        <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                        <input type="hidden" name="item" value="<?= (int) $item['id'] ?>">
                        <div class="field">
                            <label for="test-emails">Send to</label>
                            <textarea id="test-emails" name="test_emails" rows="2" placeholder="you@fourge.com, darren@44i.com"><?= View::e($testEmails) ?></textarea>
                            <div class="hint">Up to 10 addresses, separated by commas or new lines.</div>
                        </div>
                        <div class="btn-row">
                            <button type="submit" class="btn" name="scope" value="one">Test with <?= View::e($who) ?>'s details</button>
                            <?php if ($liveCount > 1): ?>
                                <button type="submit" class="btn btn-ghost" name="scope" value="all"
                                        title="One test per person, so you can see the details change">
                                    One for each of the first <?= min(10, $liveCount) ?>
                                </button>
                            <?php endif; ?>
                        </div>
                        <p class="hint mb-0">
                            Marked [Test], and sent through Prospector's own mail so nothing lands in
                            anyone's GoHighLevel conversations.
                        </p>
                    </form>
                </div>

                <div class="card send-card">
                    <div class="card-head"><h2>Send</h2></div>
                    <div class="card-body">
                        <p class="send-sum">
                            <strong><?= $readyCount ?></strong> separate <?= $readyCount === 1 ? 'email' : 'emails' ?>,
                            each from you to one person.
                            <?php $skipped = $liveCount - $readyCount; if ($skipped > 0): ?>
                                <br><span class="dim"><?= $skipped ?> on the list can't be sent and will be skipped.</span>
                            <?php endif; ?>
                        </p>
                        <form method="post" action="<?= View::e(View::url($base . '/send')) ?>">
                            <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                            <button type="submit" class="btn btn-send btn-lg" data-confirm-dialog="send-confirm" <?= $readyCount === 0 ? 'disabled' : '' ?>>
                                <?php $name = 'mail'; $size = 16; require dirname(__DIR__) . '/partials/icon.php'; ?>
                                Send <?= $readyCount ?> <?= $readyCount === 1 ? 'email' : 'emails' ?>
                            </button>
                        </form>
                    </div>
                </div>
            </div>

            <dialog class="sheet sheet-sm" id="send-confirm">
                <div class="sheet-head">
                    <h2>Send <?= $readyCount ?> <?= $readyCount === 1 ? 'email' : 'emails' ?> now?</h2>
                    <button type="button" class="icon-btn" data-confirm-no aria-label="Close">&times;</button>
                </div>
                <div class="sheet-body">
                    <p>Each goes as its own email, from you to one person. This can't be undone.</p>
                </div>
                <div class="sheet-foot">
                    <button type="button" class="btn btn-send" data-confirm-go>Send them</button>
                    <button type="button" class="btn btn-ghost" data-confirm-no>Not yet</button>
                </div>
            </dialog>
        <?php endif; ?>
    </section>
</div>
