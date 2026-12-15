<?php

use Prospector\Auth;
use Prospector\Support\View;

/**
 * @var array<string, mixed>       $signatureUser
 * @var list<array<string, mixed>> $otherUsers
 */
?>

<div class="page-head">
    <div>
        <h1>Signature<?= (int) $signatureUser['id'] !== Auth::id() ? ' — ' . View::e($signatureUser['name']) : '' ?></h1>
        <div class="sub">Added to the end of every email you send from Prospector.</div>
    </div>
    <?php if ($otherUsers !== []): ?>
        <div class="page-head-actions">
            <form method="get" action="<?= View::e(View::url('signature')) ?>" class="inline-form">
                <select name="user_id" aria-label="Whose signature" onchange="this.form.submit()">
                    <?php foreach ($otherUsers as $other): ?>
                        <option value="<?= (int) $other['id'] ?>" <?= (int) $other['id'] === (int) $signatureUser['id'] ? 'selected' : '' ?>><?= View::e($other['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <noscript><button class="btn btn-sm" type="submit">Show</button></noscript>
            </form>
        </div>
    <?php endif; ?>
</div>

<?php require dirname(__DIR__) . '/partials/signature_form.php'; ?>
