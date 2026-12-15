<?php

use Prospector\GoogleBusiness;
use Prospector\Support\View;

/**
 * "Find it on Google" on the new-lead form.
 *
 * Search for the business, pick the right listing, and its details fill the
 * blanks below; the listing itself rides along in hidden fields and is kept on
 * the lead. Sits inside the lead form, so its own inputs are named gbp_* and
 * the Enter key searches rather than saving the lead.
 *
 * @var array<string, string> $gbp the picked listing, kept across a failed save
 */

$gbp = $gbp ?? [];
$picked = trim((string) ($gbp['name'] ?? '')) !== '';
$available = GoogleBusiness::available();
?>
<div class="card gbp-card" data-gbp data-endpoint="<?= View::e(View::url('leads/lookup')) ?>">
    <div class="card-head">
        <h2>Find it on Google</h2>
        <span class="dim small">
            <?= GoogleBusiness::hasPlacesKey() ? 'Google Business Profiles' : ($available ? 'searched on the web' : '') ?>
        </span>
    </div>
    <div class="card-body">
        <?php if (!$available): ?>
            <p class="dim mb-0">
                Looking up the business's Google listing needs a Google Places API key or an Anthropic key —
                <a href="<?= View::e(View::url('settings')) ?>#google">add one under Settings</a>.
            </p>
        <?php else: ?>
            <p class="hint mt-0">
                Pick the right listing and its website, phone and town fill in the blanks below. The listing
                stays on the lead, and once you save, Prospector digs for the decision maker's details.
            </p>
            <div class="gbp-search">
                <input type="search" name="gbp_q" data-gbp-q aria-label="Business name"
                       placeholder="Business name — e.g. Wapiti Ridge Casino" autocomplete="off">
                <input type="text" name="gbp_near" data-gbp-near aria-label="Town or state"
                       placeholder="Town or state (optional)" autocomplete="off">
                <button type="button" class="btn" data-gbp-find>
                    <?php $name = 'search'; $size = 15; require __DIR__ . '/icon.php'; ?>
                    Find
                </button>
            </div>
            <div class="gbp-status" data-gbp-status role="status" aria-live="polite"></div>
            <ul class="gbp-results" data-gbp-results></ul>
        <?php endif; ?>

        <div class="gbp-picked" data-gbp-picked <?= $picked ? '' : 'hidden' ?>>
            <?php $name = 'check'; $size = 16; require __DIR__ . '/icon.php'; ?>
            <span>Linked to <strong data-gbp-picked-name><?= View::e((string) ($gbp['name'] ?? '')) ?></strong> on Google</span>
            <button type="button" class="linkish" data-gbp-unlink>Unlink</button>
        </div>

        <?php foreach (['name', 'place_id', 'maps_url', 'category', 'rating', 'reviews', 'address'] as $key): ?>
            <input type="hidden" name="gbp[<?= $key ?>]" data-gbp-field="<?= $key ?>" value="<?= View::e((string) ($gbp[$key] ?? '')) ?>">
        <?php endforeach; ?>
    </div>
</div>
