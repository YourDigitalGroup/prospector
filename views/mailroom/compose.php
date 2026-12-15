<?php

use Prospector\Auth;
use Prospector\Merge;
use Prospector\Support\View;

/**
 * Step 2 of emailing a list: write the one message, or start from a template.
 *
 * @var array<string, mixed>        $send
 * @var list<array<string, mixed>>  $items
 * @var int                         $ready
 * @var array<string, int>          $blocked
 * @var list<array<string, mixed>>  $templates
 * @var list<string>                $attachments
 * @var string                      $signatureHtml
 * @var int                         $edited
 */

$count = count($items);
$sendUrl = 'emails/' . (int) $send['id'];
?>

<div class="page-head">
    <div>
        <h1>Email <?= $count ?> <?= $count === 1 ? 'person' : 'people' ?></h1>
        <div class="sub">
            Each gets their own email from you to them alone. No CC, no BCC, nobody else's
            address in it, and the details you insert are filled in from their own lead.
        </div>
    </div>
    <div class="page-head-actions">
        <span class="steps" aria-label="Steps">
            <span class="step is-current">1 Write</span>
            <span class="step">2 Preview &amp; test</span>
            <span class="step">3 Send</span>
        </span>
    </div>
</div>

<?php if ($blocked !== []): ?>
    <div class="alert alert-warning">
        <?php $name = 'alert'; $size = 17; require dirname(__DIR__) . '/partials/icon.php'; ?>
        <div>
            <?= $ready ?> of <?= $count ?> can be emailed.
            <?php foreach ($blocked as $reason => $n): ?>
                <br><?= (int) $n ?> won't be — <?= View::e(lcfirst(rtrim($reason, '.'))) ?>.
            <?php endforeach; ?>
            You'll see who in the preview.
        </div>
    </div>
<?php endif; ?>

<?php if ($edited > 0): ?>
    <div class="alert alert-info">
        <?php $name = 'edit'; $size = 17; require dirname(__DIR__) . '/partials/icon.php'; ?>
        <div><?= $edited ?> <?= $edited === 1 ? 'email was' : 'emails were' ?> fixed by hand in the preview. Changes here won't touch <?= $edited === 1 ? 'it' : 'them' ?>.</div>
    </div>
<?php endif; ?>

<div class="card">
    <div class="card-head">
        <h2>Start from a template</h2>
        <a class="small" href="<?= View::e(View::url('templates')) ?>">Manage templates</a>
    </div>
    <div class="card-body">
        <?php if ($templates === []): ?>
            <p class="dim mb-0">
                No templates yet. Write this one below and press <strong>Save as a template</strong>
                to use it again, or <a href="<?= View::e(View::url('templates/new')) ?>">make one now</a>.
            </p>
        <?php else: ?>
            <form method="post" action="<?= View::e(View::url($sendUrl)) ?>" class="template-pick" data-template-pick>
                <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                <input type="hidden" name="op" value="template">
                <select name="template_id" aria-label="Template" data-template-select>
                    <option value="">Choose a template…</option>
                    <?php foreach ($templates as $template): ?>
                        <option value="<?= (int) $template['id'] ?>" <?= (int) $template['id'] === (int) ($send['template_id'] ?? 0) ? 'selected' : '' ?>>
                            <?= View::e($template['name']) ?><?= (int) $template['user_id'] !== Auth::id() ? ' — ' . View::e($template['owner_name'] ?? '') : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn">Use it</button>
                <span class="hint">Replaces the subject, message and attachments below.</span>
            </form>
        <?php endif; ?>
    </div>
</div>

<form method="post" action="<?= View::e(View::url($sendUrl)) ?>" data-busy="Building the preview…">
    <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">

    <div class="card">
        <div class="card-head"><h2>The email</h2></div>
        <div class="card-body">
            <div class="field">
                <label for="send-subject">Subject</label>
                <input type="text" id="send-subject" name="subject" maxlength="255"
                       value="<?= View::e((string) $send['subject']) ?>"
                       placeholder="A quick thought for {{contact.company_name}}">
                <div class="hint">Left blank, it's their company name.</div>
            </div>

            <?php
            $id = 'send';
            $initialBody = (string) $send['body'];
            $initialAttachments = $attachments;
            $signatureLink = View::url('signature');
            require dirname(__DIR__) . '/partials/composer.php';
            ?>

            <div class="check">
                <input type="checkbox" id="send-signature" name="signature" value="1" <?= (int) $send['signature'] === 1 ? 'checked' : '' ?>>
                <div>
                    <label for="send-signature">Add my signature</label>
                    <div class="hint"><a href="<?= View::e(View::url('signature')) ?>">Edit signature</a></div>
                </div>
            </div>
        </div>

        <div class="card-body form-actions">
            <button type="submit" class="btn btn-primary" name="op" value="save">
                Preview all <?= $count ?> <?= $count === 1 ? 'email' : 'emails' ?> &rarr;
            </button>
            <details class="save-template">
                <summary class="btn btn-ghost">Save as a template</summary>
                <div class="save-template-body">
                    <div class="field">
                        <label for="template-name">Template name</label>
                        <input type="text" id="template-name" name="template_name" maxlength="190" placeholder="Casino intro — first touch">
                    </div>
                    <div class="check">
                        <input type="checkbox" id="template-shared" name="template_shared" value="1">
                        <label for="template-shared">Share with the team</label>
                    </div>
                    <button type="submit" class="btn" name="op" value="save_template">Save template</button>
                </div>
            </details>
            <button type="submit" class="btn btn-ghost btn-danger-text" name="op" value="discard"
                    formnovalidate data-confirm-dialog="discard-confirm">Throw away</button>
        </div>
    </div>
</form>

<dialog class="sheet sheet-sm" id="discard-confirm">
    <div class="sheet-head">
        <h2>Throw this email away?</h2>
        <button type="button" class="icon-btn" data-confirm-no aria-label="Close">&times;</button>
    </div>
    <div class="sheet-body"><p>Nothing has been sent. The leads stay as they are.</p></div>
    <div class="sheet-foot">
        <button type="button" class="btn btn-delete" data-confirm-go>Throw it away</button>
        <button type="button" class="btn btn-ghost" data-confirm-no>Keep writing</button>
    </div>
</dialog>
