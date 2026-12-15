<?php

use Prospector\Auth;
use Prospector\Support\View;

/**
 * The signature editor. On its own page (/signature, under Email in the menu)
 * and on the GoHighLevel connection screen, where it started.
 *
 * @var array<string, string> $signature
 * @var array<string, array{label: string, hint?: string, placeholder?: string}> $signatureFields
 * @var string $signaturePreview
 * @var string $signatureAction where the form posts
 * @var string $signatureReturn where to come back to afterwards ('' for the default)
 */
?>
    <div class="card">
        <div class="card-head">
            <h2>Your email signature</h2>
            <span class="dim small">on email you send from Prospector</span>
        </div>
        <div class="card-body">
            <p class="dim">
                Put on the end of every email sent from Prospector — one at a time from a lead,
                or to a list. You can leave it off any single send. Cadence copy writes its own
                sign-off, so this does not touch it, and a text never gets one.
            </p>

            <form method="post" enctype="multipart/form-data"
                  action="<?= View::e($signatureAction) ?>">
                <input type="hidden" name="csrf" value="<?= View::e(Auth::csrfToken()) ?>">
                <?php if (($signatureReturn ?? '') !== ''): ?>
                    <input type="hidden" name="return" value="<?= View::e($signatureReturn) ?>">
                <?php endif; ?>

                <div class="field-grid">
                    <?php foreach ($signatureFields as $field => $spec): ?>
                        <?php $wide = $field === 'tagline'; ?>
                        <div class="field<?= $wide ? ' field-wide' : '' ?>">
                            <label for="sig-<?= View::e($field) ?>"><?= View::e($spec['label']) ?></label>
                            <input type="text" id="sig-<?= View::e($field) ?>" name="<?= View::e($field) ?>"
                                   value="<?= View::e($signature[$field] ?? '') ?>"
                                   placeholder="<?= View::e($spec['placeholder'] ?? '') ?>" maxlength="190">
                            <?php if (isset($spec['hint'])): ?>
                                <div class="hint"><?= View::e($spec['hint']) ?></div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>

                <hr class="divider">

                <div class="field">
                    <label for="sig-image">Logo or headshot</label>
                    <?php if (($signature['image'] ?? '') !== ''): ?>
                        <div class="signature-render mb">
                            <img src="<?= View::e(\Prospector\Signature::imageUrl($signature['image']) ?? '') ?>"
                                 alt="Current signature image">
                        </div>
                    <?php endif; ?>
                    <input type="file" id="sig-image" name="image"
                           accept="image/png,image/jpeg,image/gif,image/webp">
                    <?php $limits = \Prospector\Signature::limits(); ?>
                    <div class="hint">
                        PNG, JPEG, GIF or WebP, up to <?= (int) $limits['megabytes'] ?>MB. It is
                        re-saved as a PNG no bigger than <?= (int) $limits['width'] ?>&times;<?= (int) $limits['height'] ?>
                        and served from this site, because mail clients refuse embedded images and
                        will only fetch a real URL.
                    </div>
                </div>

                <div class="btn-row">
                    <button class="btn btn-primary" type="submit">Save signature</button>
                    <?php if (($signature['image'] ?? '') !== ''): ?>
                        <button class="btn btn-ghost" type="submit" name="remove_image" value="1"
                                onclick="return confirm('Remove the signature image?')">Remove image</button>
                    <?php endif; ?>
                    <?php if (\Prospector\Signature::isEmpty($signature)): ?>
                        <button class="btn" type="submit" name="use_suggested" value="1">Start from my details</button>
                    <?php endif; ?>
                </div>
            </form>

            <?php if ($signaturePreview !== ''): ?>
                <hr class="divider">
                <label>How it arrives</label>
                <div class="signature-render"><?= $signaturePreview ?></div>
            <?php endif; ?>
        </div>
    </div>

