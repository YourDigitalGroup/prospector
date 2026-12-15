<?php

use Prospector\Auth;
use Prospector\Support\Clock;
use Prospector\Support\View;

/**
 * Emails sent to a list, and drafts still being prepared.
 *
 * @var list<array<string, mixed>> $sends
 */
?>

<div class="page-head">
    <div>
        <h1>Emails</h1>
        <div class="sub">To email a list, tick leads on the Leads screen and press <strong>Send an email</strong>.</div>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-ghost" href="<?= View::e(View::url('templates')) ?>">Templates</a>
        <a class="btn btn-primary" href="<?= View::e(View::url('leads')) ?>">
            <?php $name = 'list'; $size = 15; require dirname(__DIR__) . '/partials/icon.php'; ?>
            Pick leads to email
        </a>
    </div>
</div>

<div class="card">
    <?php if ($sends === []): ?>
        <div class="empty">
            <?php $name = 'mail'; $size = 34; require dirname(__DIR__) . '/partials/icon.php'; ?>
            <h3>Nothing sent to a list yet</h3>
            <p>Tick the leads you want on the Leads screen, press Send an email, pick a template, then look through every email before it goes.</p>
        </div>
    <?php else: ?>
        <div class="card-body tight">
            <div class="table-scroll">
                <table class="data">
                    <thead>
                    <tr>
                        <th>Subject</th>
                        <?php if (Auth::isAdmin()): ?><th>By</th><?php endif; ?>
                        <th>To</th>
                        <th>Status</th>
                        <th>When</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($sends as $send): ?>
                        <?php
                        $status = (string) $send['status'];
                        $link = View::url('emails/' . (int) $send['id'] . ($status === 'draft' ? '' : '/review'));
                        ?>
                        <tr>
                            <td><a class="cell-primary" href="<?= View::e($link) ?>"><?= View::e(trim((string) $send['subject']) !== '' ? (string) $send['subject'] : '(no subject yet)') ?></a></td>
                            <?php if (Auth::isAdmin()): ?><td class="nowrap"><?= View::e((string) ($send['owner_name'] ?? '')) ?></td><?php endif; ?>
                            <td class="nowrap"><?= (int) $send['recipients'] ?> <?= (int) $send['recipients'] === 1 ? 'person' : 'people' ?></td>
                            <td class="nowrap">
                                <?php if ($status === 'draft'): ?>
                                    <span class="badge badge-neutral">Draft</span>
                                <?php elseif ($status === 'sending'): ?>
                                    <span class="badge badge-contacted">Sending</span>
                                <?php else: ?>
                                    <span class="badge badge-signed"><?= (int) $send['sent_count'] ?> sent</span>
                                    <?php if ((int) $send['failed_count'] > 0): ?>
                                        <span class="badge badge-not_interested"><?= (int) $send['failed_count'] ?> not sent</span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td class="nowrap small muted"><?= View::e(Clock::relative($send['finished_at'] ?? $send['updated_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</div>
