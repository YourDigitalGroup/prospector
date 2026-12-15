<?php

use Prospector\Support\View;

/**
 * @var array<string, mixed>|null $template
 * @var bool                      $canEdit
 * @var list<string>              $attachments
 */

$isNew = $template === null;
$action = View::url($isNew ? 'templates/new' : 'templates/' . (int) $template['id']);
?>

<div class="page-head">
    <div>
        <h1><?= $isNew ? 'New template' : View::e($template['name']) ?></h1>
        <div class="sub">
            <?php if ($canEdit): ?>
                Use <strong>Insert a detail about them</strong> for anything that changes per person.
            <?php else: ?>
                Shared by <?= View::e((string) ($template['owner_name'] ?? 'a teammate')) ?>. Only they can change it — use it when you email a list.
            <?php endif; ?>
        </div>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-ghost" href="<?= View::e(View::url('templates')) ?>">
            <?php $name = 'arrow-left'; $size = 15; require dirname(__DIR__) . '/partials/icon.php'; ?>
            All templates
        </a>
    </div>
</div>

<form method="post" action="<?= View::e($action) ?>">
    <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
    <fieldset class="bare" <?= $canEdit ? '' : 'disabled' ?>>
        <div class="card">
            <div class="card-body">
                <div class="field">
                    <label for="template-name">Name</label>
                    <input type="text" id="template-name" name="name" maxlength="190" required
                           value="<?= View::e((string) ($template['name'] ?? '')) ?>" placeholder="Casino intro — first touch">
                </div>
                <div class="field">
                    <label for="template-subject">Subject</label>
                    <input type="text" id="template-subject" name="subject" maxlength="255"
                           value="<?= View::e((string) ($template['subject'] ?? '')) ?>"
                           placeholder="A quick thought for {{contact.company_name}}">
                </div>
                <?php
                $id = 'template';
                $initialBody = (string) ($template['body'] ?? '');
                $initialAttachments = $attachments;
                $signatureHtml = null;
                $signatureLink = null;
                require dirname(__DIR__) . '/partials/composer.php';
                ?>
                <p class="hint">Your signature is added when it sends, so leave it out of the template.</p>
                <div class="check">
                    <input type="checkbox" id="template-shared" name="shared" value="1" <?= (int) ($template['shared'] ?? 0) === 1 ? 'checked' : '' ?>>
                    <div>
                        <label for="template-shared">Share with the team</label>
                        <div class="hint">Everyone can use it; only you can change it.</div>
                    </div>
                </div>
            </div>
            <?php if ($canEdit): ?>
                <div class="card-body form-actions">
                    <button type="submit" class="btn btn-primary" name="op" value="save">Save template</button>
                    <a class="btn btn-ghost" href="<?= View::e(View::url('templates')) ?>">Cancel</a>
                    <?php if (!$isNew): ?>
                        <button type="submit" class="btn btn-ghost btn-danger-text push-right" name="op" value="delete"
                                formnovalidate data-confirm-dialog="template-delete">Delete</button>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </fieldset>
</form>

<dialog class="sheet sheet-sm" id="template-delete">
    <div class="sheet-head">
        <h2>Delete this template?</h2>
        <button type="button" class="icon-btn" data-confirm-no aria-label="Close">&times;</button>
    </div>
    <div class="sheet-body"><p>Emails already sent from it are not affected.</p></div>
    <div class="sheet-foot">
        <button type="button" class="btn btn-delete" data-confirm-go>Delete it</button>
        <button type="button" class="btn btn-ghost" data-confirm-no>Keep it</button>
    </div>
</dialog>
