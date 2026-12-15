<?php

use Prospector\Auth;
use Prospector\Support\Clock;
use Prospector\Support\RichText;
use Prospector\Support\View;

/**
 * @var list<array<string, mixed>> $templates
 */
?>

<div class="page-head">
    <div>
        <h1>Email templates</h1>
        <div class="sub">Saved emails to start from. Details like their first name are filled in per person when it sends.</div>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-primary" href="<?= View::e(View::url('templates/new')) ?>">
            <?php $name = 'plus'; $size = 15; require dirname(__DIR__) . '/partials/icon.php'; ?>
            New template
        </a>
    </div>
</div>

<?php if ($templates === []): ?>
    <div class="card">
        <div class="empty">
            <?php $name = 'mail'; $size = 34; require dirname(__DIR__) . '/partials/icon.php'; ?>
            <h3>No templates yet</h3>
            <p>Write the emails you send again and again once — an intro, a follow-up, a proposal cover note — and pick them when you email a list.</p>
            <a class="btn btn-primary" href="<?= View::e(View::url('templates/new')) ?>">Write the first one</a>
        </div>
    </div>
<?php else: ?>
    <div class="template-grid">
        <?php foreach ($templates as $template): ?>
            <a class="card template-card" href="<?= View::e(View::url('templates/' . (int) $template['id'])) ?>">
                <div class="template-card-head">
                    <h3 class="truncate"><?= View::e($template['name']) ?></h3>
                    <?php if ((int) $template['shared'] === 1): ?><span class="badge badge-high">Shared</span><?php endif; ?>
                </div>
                <div class="template-subject truncate"><?= View::e((string) $template['subject'] ?: '(no subject)') ?></div>
                <p class="template-excerpt"><?= View::e(mb_strimwidth(RichText::toText((string) $template['body']), 0, 160, '…')) ?></p>
                <div class="template-meta">
                    <?= (int) $template['user_id'] === Auth::id() ? 'Yours' : View::e((string) ($template['owner_name'] ?? '')) ?>
                    · updated <?= View::e(Clock::relative($template['updated_at'])) ?>
                </div>
            </a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
