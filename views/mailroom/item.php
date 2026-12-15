<?php

use Prospector\Support\View;

/**
 * Fix one person's email. Starts from exactly what they would get — their
 * details already filled in — and stays theirs afterwards.
 *
 * @var array<string, mixed> $send
 * @var array<string, mixed> $item
 * @var string               $subject
 * @var string               $itemBody
 * @var bool                 $edited
 */

$lead = $item['lead'];
$who = trim((string) ($lead['decision_maker'] ?? '')) !== ''
    ? $lead['decision_maker'] . ' at ' . $lead['company']
    : (string) $lead['company'];
$base = 'emails/' . (int) $send['id'];
?>

<div class="page-head">
    <div>
        <h1>Edit the email to <?= View::e($who) ?></h1>
        <div class="sub">Only this person's email changes. Their details are already filled in, so edit the words as they'll read them.</div>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-ghost" href="<?= View::e(View::url($base . '/review', ['item' => (int) $item['id']])) ?>">
            <?php $name = 'arrow-left'; $size = 15; require dirname(__DIR__) . '/partials/icon.php'; ?>
            Back to the preview
        </a>
    </div>
</div>

<form method="post" action="<?= View::e(View::url($base . '/item/' . (int) $item['id'])) ?>">
    <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
    <div class="card">
        <div class="card-body">
            <div class="field">
                <label>To</label>
                <div class="readonly-value"><?= View::e((string) ($lead['email'] ?? '') ?: 'No email address') ?></div>
            </div>
            <div class="field">
                <label for="item-subject">Subject</label>
                <input type="text" id="item-subject" name="subject" maxlength="255" value="<?= View::e($subject) ?>">
            </div>
            <?php
            $id = 'item';
            $initialBody = $itemBody;
            $initialAttachments = null;
            $hideAttachments = true;
            $signatureHtml = null;
            $signatureLink = null;
            require dirname(__DIR__) . '/partials/composer.php';
            ?>
            <p class="hint">Attachments and the signature come from the shared email.</p>
        </div>
        <div class="card-body form-actions">
            <button type="submit" class="btn btn-primary" name="op" value="save">Save this email</button>
            <?php if ($edited): ?>
                <button type="submit" class="btn btn-ghost" name="op" value="reset">Go back to the shared message</button>
            <?php endif; ?>
            <a class="btn btn-ghost" href="<?= View::e(View::url($base . '/review', ['item' => (int) $item['id']])) ?>">Cancel</a>
        </div>
    </div>
</form>
