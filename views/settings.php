<?php

use Prospector\Support\Settings;
use Prospector\Support\View;

/**
 * @var array<string, string> $settings
 * @var string $cronUrl
 * @var bool $canDetach
 * @var bool $envKey
 * @var string $scheduleText
 * @var string $timezone
 * @var string $csrf
 * @var array<string, mixed>|null $currentUser
 */

$secretSet = static fn (string $key): bool => Settings::hasSecret($key);
?>

<div class="page-head">
    <div>
        <h1>Settings</h1>
        <div class="sub">API keys, delivery schedule, email and GoHighLevel. Only admins see this screen.</div>
    </div>
</div>

<form method="post" action="<?= View::e(View::url('settings')) ?>">
    <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">

    <div class="grid grid-2">
        <div class="stack">
            <div class="card">
                <div class="card-head"><h2>What runs the batch</h2></div>
                <div class="card-body">
                    <div class="field">
                        <label for="engine">Engine</label>
                        <select id="engine" name="engine">
                            <option value="api" <?= ($settings['engine'] ?? 'api') === 'api' ? 'selected' : '' ?>>
                                Anthropic API — Prospector does the research itself
                            </option>
                            <option value="worker" <?= ($settings['engine'] ?? '') === 'worker' ? 'selected' : '' ?>>
                                External worker — another machine researches and posts results back
                            </option>
                            <option value="manual" <?= ($settings['engine'] ?? '') === 'manual' ? 'selected' : '' ?>>
                                Manual — a person runs the loop and imports the result
                            </option>
                        </select>
                        <div class="hint">
                            With <strong>worker</strong> or <strong>manual</strong> selected, the morning cron does
                            not call the paid API — so nothing is spent unless you choose the API engine.
                        </div>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-head">
                    <h2>Batch worker</h2>
                    <?php if ($workerLastSeen !== ''): ?>
                        <span class="pill"><span class="dot <?= $workerStale ? 'warn' : 'ok' ?>"></span>
                            <?= View::e(\Prospector\Support\Clock::relative($workerLastSeen)) ?></span>
                    <?php else: ?>
                        <span class="pill"><span class="dot"></span> Never checked in</span>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <?php if ($workerStale): ?>
                        <div class="alert alert-warning">
                            <?php $name = 'alert'; $size = 16; require __DIR__ . '/partials/icon.php'; ?>
                            <div>
                                The worker has not checked in since
                                <?= View::e(\Prospector\Support\Clock::display($workerLastSeen)) ?>.
                                If that machine is asleep or offline, no batches are being produced.
                            </div>
                        </div>
                    <?php endif; ?>

                    <div class="field">
                        <label>Worker token</label>
                        <div class="mono" style="background:var(--surface-3);padding:9px 11px;border-radius:7px;overflow-wrap:anywhere">
                            <?= View::e($workerToken) ?>
                        </div>
                        <div class="hint">
                            Goes in the worker's <code>config.json</code> as <code>worker_token</code>, alongside
                            <code>"prospector_url": "<?= View::e(View::baseUrl()) ?>"</code>.
                            Treat it as a credential — it can read assignments and write leads.
                        </div>
                    </div>

                    <?php if (($settings['worker_engine'] ?? '') !== ''): ?>
                        <dl class="kv">
                            <dt>Last engine</dt>
                            <dd><code><?= View::e($settings['worker_engine']) ?></code></dd>
                            <dt>Machine</dt>
                            <dd><?= View::e($settings['worker_label'] ?? '—') ?></dd>
                        </dl>
                    <?php endif; ?>

                    <p class="hint">
                        Setup instructions are in <code>worker/README.md</code>. The worker only makes outbound
                        HTTPS calls, so nothing on its network needs to be exposed.
                    </p>
                </div>
            </div>

            <div class="card">
                <div class="card-head">
                    <h2>Anthropic API</h2>
                    <?php if (($secretSet('anthropic_api_key') || $envKey) && \Prospector\Prospector::keyRefused()): ?>
                        <span class="pill"><span class="dot bad"></span> Refused by Anthropic</span>
                    <?php elseif ($secretSet('anthropic_api_key') || $envKey): ?>
                        <span class="pill"><span class="dot ok"></span> Key set</span>
                    <?php else: ?>
                        <span class="pill"><span class="dot bad"></span> Missing</span>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <?php if (\Prospector\Prospector::keyRefused()): ?>
                        <?php /* Said here, where the fix is, rather than only on a failed
                                 batch somewhere else. */ ?>
                        <div class="alert alert-error">
                            <?php $name = 'alert'; $size = 16; require __DIR__ . '/partials/icon.php'; ?>
                            <div>
                                Anthropic refused this key on the last batch (<em>invalid x-api-key</em>), so
                                scheduled batches are on hold. Paste a new key from
                                <strong>console.anthropic.com → API keys</strong> below and save — it is checked
                                with Anthropic before it is kept, and batches resume on their own.
                                <?php if ($envKey): ?>
                                    <br><strong>The key in use comes from the server's
                                    <code>ANTHROPIC_API_KEY</code> environment variable</strong>, which overrides
                                    this screen — that is the one to replace.
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ($envKey): ?>
                        <div class="alert alert-info">
                            <?php $name = 'check'; $size = 16; require __DIR__ . '/partials/icon.php'; ?>
                            <div>An <code>ANTHROPIC_API_KEY</code> environment variable is set on this server, and
                                it takes priority over anything entered here.</div>
                        </div>
                    <?php endif; ?>

                    <div class="field">
                        <label for="dig_model">Model for "Dig for contact details"</label>
                        <select id="dig_model" name="dig_model">
                            <?php foreach (\Prospector\Enrich::MODELS as $option): ?>
                                <option value="<?= View::e($option) ?>" <?= $digModel === $option ? 'selected' : '' ?>>
                                    <?= View::e($option) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="hint">
                            A dig is a lookup, not open-ended research, and it is paid for per click.
                            Sonnet is the default and is well clear of what the task needs; Haiku is
                            cheaper again if the results hold up. Each dig reports what it cost.
                        </div>
                    </div>

                    <div class="field">
                        <label for="outreach_model">Model for outreach email copy</label>
                        <select id="outreach_model" name="outreach_model">
                            <?php foreach (\Prospector\Outreach::MODELS as $option): ?>
                                <?php $isLocal = $option === \Prospector\Outreach::LOCAL; ?>
                                <option value="<?= View::e($option) ?>"
                                    <?= $outreachModel === $option ? 'selected' : '' ?>
                                    <?= $isLocal && !\Prospector\LocalModel::isConfigured() ? 'disabled' : '' ?>>
                                    <?= View::e(\Prospector\Outreach::modelLabel($option)) ?><?=
                                        $isLocal && !\Prospector\LocalModel::isConfigured() ? ' — set it up above' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="hint">
                            One call per lead writes the whole cadence, and there is no web search
                            involved, so this is the cheapest thing here — a six-email cadence costs
                            well under a cent on any of the hosted models, and nothing at all on the
                            local one. Pick on how the copy reads, not on price: this is the writing
                            everyone actually sees.
                        </div>
                    </div>

                    <div class="field">
                        <label for="anthropic_api_key">API key</label>
                        <input type="password" id="anthropic_api_key" name="anthropic_api_key"
                               autocomplete="new-password"
                               placeholder="<?= $secretSet('anthropic_api_key') ? 'Saved — type a new key to replace it' : 'sk-ant-…' ?>">
                        <div class="hint">
                            Stored encrypted. Get one from console.anthropic.com. This is what pays for the
                            daily research.
                        </div>
                    </div>

                    <div class="field-row">
                        <div class="field">
                            <label for="effort">Research depth</label>
                            <select id="effort" name="effort">
                                <?php foreach (['low' => 'Low — fastest, cheapest', 'medium' => 'Medium', 'high' => 'High (recommended)', 'xhigh' => 'Extra high', 'max' => 'Max — slowest, most thorough'] as $key => $label): ?>
                                    <option value="<?= View::e($key) ?>" <?= ($settings['effort'] ?? 'high') === $key ? 'selected' : '' ?>>
                                        <?= View::e($label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="hint">Higher digs through more sources per batch and costs more.</div>
                        </div>
                        <div class="field">
                            <label>Model</label>
                            <input type="text" value="<?= View::e($settings['model'] ?? 'claude-opus-5') ?>" disabled>
                            <div class="hint">Set in config.php.</div>
                        </div>
                    </div>
                </div>
                <div class="card-foot">
                    <button type="submit" class="btn btn-sm" formaction="<?= View::e(View::url('settings/test/anthropic')) ?>"
                            formmethod="post">
                        Test the API key
                    </button>
                </div>
            </div>

            <div class="card">
                <div class="card-head">
                    <h2>Local model</h2>
                    <span class="dim small">account-wide · admin only</span>
                </div>
                <div class="card-body">
                    <p class="dim">
                        Any OpenAI-compatible server — Ollama, LM Studio, llama.cpp, vLLM. One
                        machine for the whole account rather than a copy per person: it is one box
                        on one network, and four copies of the address is four ways for it to be
                        wrong. Only an admin can see or change this.
                    </p>

                    <div class="field">
                        <label for="local_model_url">Server address</label>
                        <input type="text" id="local_model_url" name="local_model_url"
                               value="<?= View::e($settings['local_model_url'] ?? '') ?>"
                               placeholder="http://mac-mini.local:11434/v1" spellcheck="false">
                        <div class="hint">
                            Ollama listens on <code>:11434/v1</code>, LM Studio on
                            <code>:1234/v1</code>. Paste it however you have it — the scheme and a
                            trailing <code>/chat/completions</code> are sorted out on save. The
                            machine has to be reachable from this server, so a address like
                            <code>localhost</code> only works if the model runs on the web host.
                        </div>
                    </div>

                    <div class="field">
                        <label for="local_model_name">Model</label>
                        <input type="text" id="local_model_name" name="local_model_name"
                               value="<?= View::e($settings['local_model_name'] ?? '') ?>"
                               placeholder="qwen3:8b" spellcheck="false">
                        <div class="hint">Exactly as the server names it — <code>ollama list</code> prints them.</div>
                    </div>

                    <div class="field">
                        <label for="local_model_key">API key <span class="muted" style="font-weight:500">(optional)</span></label>
                        <input type="password" id="local_model_key" name="local_model_key"
                               autocomplete="new-password"
                               placeholder="<?= $secretSet('local_model_key') ? 'Saved — type a new key to replace it' : 'Most local servers need none' ?>">
                        <div class="hint">
                            Stored encrypted and never shown again. Ollama needs no key; LM Studio
                            and anything behind a proxy usually do. Leaving it blank is a valid
                            setup, not a missing one.
                        </div>
                    </div>
                </div>
                <div class="card-foot">
                    <button type="submit" class="btn btn-sm" formaction="<?= View::e(View::url('settings/test/local')) ?>"
                            formmethod="post" data-busy="Asking the model…">
                        Test the connection
                    </button>
                    <span class="dim small" style="margin-left:auto">
                        A cold model can take a minute to load on the first call.
                    </span>
                </div>
            </div>

            <div class="card">
                <div class="card-head"><h2>Daily schedule</h2></div>
                <div class="card-body">
                    <div class="field-row">
                        <div class="field">
                            <label for="run_hour">Hour</label>
                            <select id="run_hour" name="run_hour">
                                <?php for ($h = 0; $h < 24; $h++): ?>
                                    <option value="<?= $h ?>" <?= (int) ($settings['run_hour'] ?? 7) === $h ? 'selected' : '' ?>>
                                        <?= date('g a', mktime($h, 0) ?: 0) ?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="run_minute">Minute</label>
                            <select id="run_minute" name="run_minute">
                                <?php foreach ([0, 15, 30, 45] as $m): ?>
                                    <option value="<?= $m ?>" <?= (int) ($settings['run_minute'] ?? 30) === $m ? 'selected' : '' ?>>
                                        :<?= str_pad((string) $m, 2, '0', STR_PAD_LEFT) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label>Timezone</label>
                            <input type="text" value="<?= View::e($timezone) ?>" disabled>
                            <div class="hint">Set in config.php.</div>
                        </div>
                    </div>

                    <div class="check">
                        <input type="checkbox" id="run_weekdays_only" name="run_weekdays_only" value="1"
                            <?= ($settings['run_weekdays_only'] ?? '1') === '1' ? 'checked' : '' ?>>
                        <div>
                            <label for="run_weekdays_only">Weekdays only</label>
                            <div class="hint">
                                Skips Saturday and Sunday. A lead delivered on a weekend just ages before
                                anyone can call it.
                            </div>
                        </div>
                    </div>

                    <div class="field-row">
                        <div class="field">
                            <label for="batch_size">Leads per batch</label>
                            <input type="number" id="batch_size" name="batch_size" min="1" max="25"
                                   value="<?= View::e($settings['batch_size'] ?? '10') ?>">
                        </div>
                        <div class="field">
                            <label for="min_fit_score">Minimum fit score</label>
                            <input type="number" id="min_fit_score" name="min_fit_score" min="0" max="100"
                                   value="<?= View::e($settings['min_fit_score'] ?? '70') ?>">
                            <div class="hint">Anything below this is dropped rather than padding the batch.</div>
                        </div>
                    </div>

                    <div class="field">
                        <label for="weekly_touch_goal">Weekly touch goal, per seller</label>
                        <input type="number" id="weekly_touch_goal" name="weekly_touch_goal" min="1" max="500"
                               style="max-width: 9rem"
                               value="<?= View::e($settings['weekly_touch_goal'] ?? '25') ?>">
                        <div class="hint">Calls, emails and texts each seller aims for in a week — the ring on Home.
                            The team view adds them up.</div>
                    </div>

                    <div class="alert alert-info mt">
                        <?php $name = 'clock'; $size = 16; require __DIR__ . '/partials/icon.php'; ?>
                        <div>Currently delivering at <strong><?= View::e($scheduleText) ?></strong>.</div>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-head">
                    <h2>Scheduling hook</h2>
                    <span class="pill"><?= $canDetach ? 'Background capable' : 'Foreground only' ?></span>
                </div>
                <div class="card-body">
                    <p class="dim small">
                        Something has to wake the app each morning. Two options — either is enough on its own.
                    </p>

                    <div class="field">
                        <label>1. cPanel cron job (recommended)</label>
                        <div class="mono" style="background:var(--surface-3);padding:9px 11px;border-radius:7px;overflow-x:auto">
                            30 7 * * 1-5 /usr/local/bin/php <?= View::e(dirname(__DIR__)) ?>/bin/daily.php
                        </div>
                        <div class="hint">
                            Set the cron time in the server's own timezone so it lands on
                            <?= View::e($scheduleText) ?>. The script re-checks the clock before it runs anything.
                        </div>
                    </div>

                    <div class="field">
                        <label>2. Webhook URL</label>
                        <div class="mono" style="background:var(--surface-3);padding:9px 11px;border-radius:7px;overflow-wrap:anywhere">
                            <?= View::e($cronUrl) ?>
                        </div>
                        <div class="hint">
                            Hit this from any external scheduler. The included GitHub Actions workflow uses it —
                            add the URL as the <code>PROSPECTOR_CRON_URL</code> repository secret. Keep the token
                            private: anyone with this URL can trigger a batch.
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="stack">
            <div class="card">
                <div class="card-head">
                    <h2>Email delivery</h2>
                    <?php if (($settings['mail_from_email'] ?? '') !== ''): ?>
                        <span class="pill"><span class="dot ok"></span> From set</span>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <div class="field-row">
                        <div class="field">
                            <label for="mail_from_email">From address</label>
                            <input type="email" id="mail_from_email" name="mail_from_email"
                                   value="<?= View::e($settings['mail_from_email'] ?? '') ?>"
                                   placeholder="prospector@44i.com">
                            <div class="hint">Use an address on a domain this server is allowed to send for.</div>
                        </div>
                        <div class="field">
                            <label for="mail_from_name">From name</label>
                            <input type="text" id="mail_from_name" name="mail_from_name"
                                   value="<?= View::e($settings['mail_from_name'] ?? 'Prospector') ?>">
                        </div>
                    </div>

                    <div class="field">
                        <label for="mail_transport">How to send</label>
                        <select id="mail_transport" name="mail_transport">
                            <option value="mail" <?= ($settings['mail_transport'] ?? 'mail') === 'mail' ? 'selected' : '' ?>>
                                Server mail (simplest on cPanel)
                            </option>
                            <option value="smtp" <?= ($settings['mail_transport'] ?? '') === 'smtp' ? 'selected' : '' ?>>
                                SMTP (more reliable delivery)
                            </option>
                            <option value="mailgun" <?= ($settings['mail_transport'] ?? '') === 'mailgun' ? 'selected' : '' ?>>
                                Mailgun
                            </option>
                        </select>
                        <div class="hint">
                            Server mail from shared hosting is often filed as spam or quietly dropped. If reminders or
                            briefs are not arriving, send through Mailgun or a real mailbox over SMTP.
                        </div>
                    </div>

                    <?php /* Only the fields for the chosen way of sending are shown —
                             app.js hides the others. Without JavaScript every set
                             stays visible, which is untidy but still works. */ ?>
                    <fieldset data-transport="mailgun">
                        <legend class="small dim">Mailgun</legend>
                        <div class="field-row">
                            <div class="field">
                                <label for="mailgun_domain">Sending domain</label>
                                <input type="text" id="mailgun_domain" name="mailgun_domain"
                                       value="<?= View::e($settings['mailgun_domain'] ?? '') ?>" placeholder="fourge.com"
                                       autocomplete="off">
                                <div class="hint">Exactly as it appears under Sending → Domains in Mailgun.</div>
                            </div>
                            <div class="field">
                                <label for="mailgun_region">Region</label>
                                <select id="mailgun_region" name="mailgun_region">
                                    <option value="us" <?= ($settings['mailgun_region'] ?? 'us') !== 'eu' ? 'selected' : '' ?>>US</option>
                                    <option value="eu" <?= ($settings['mailgun_region'] ?? '') === 'eu' ? 'selected' : '' ?>>EU</option>
                                </select>
                                <div class="hint">Where the domain was created. Most are US.</div>
                            </div>
                        </div>
                        <div class="field">
                            <label for="mailgun_api_key">API key</label>
                            <input type="password" id="mailgun_api_key" name="mailgun_api_key" autocomplete="new-password"
                                   placeholder="<?= $secretSet('mailgun_api_key') ? 'Saved — type a new key to replace it' : 'key-… or a sending key' ?>">
                            <div class="hint">
                                A sending key for this domain (Sending → Domain settings → Sending keys) is enough, and
                                safer than the account's private key. Stored encrypted. Leave the From address above
                                blank to send as prospector@ the sending domain, or keep it on that same domain — an
                                address on another domain sent through this one is what gets filed as spam.
                            </div>
                        </div>
                    </fieldset>

                    <fieldset data-transport="smtp">
                        <legend class="small dim">SMTP</legend>
                        <div class="field-row">
                            <div class="field">
                                <label for="smtp_host">SMTP host</label>
                                <input type="text" id="smtp_host" name="smtp_host"
                                       value="<?= View::e($settings['smtp_host'] ?? '') ?>" placeholder="mail.44i.com">
                            </div>
                            <div class="field">
                                <label for="smtp_port">Port</label>
                                <input type="number" id="smtp_port" name="smtp_port"
                                       value="<?= View::e($settings['smtp_port'] ?? '587') ?>">
                            </div>
                            <div class="field">
                                <label for="smtp_secure">Encryption</label>
                                <select id="smtp_secure" name="smtp_secure">
                                    <option value="tls" <?= ($settings['smtp_secure'] ?? 'tls') === 'tls' ? 'selected' : '' ?>>STARTTLS</option>
                                    <option value="ssl" <?= ($settings['smtp_secure'] ?? '') === 'ssl' ? 'selected' : '' ?>>SSL</option>
                                    <option value="none" <?= ($settings['smtp_secure'] ?? '') === 'none' ? 'selected' : '' ?>>None</option>
                                </select>
                            </div>
                        </div>

                        <div class="field-row">
                            <div class="field">
                                <label for="smtp_username">SMTP username</label>
                                <input type="text" id="smtp_username" name="smtp_username"
                                       value="<?= View::e($settings['smtp_username'] ?? '') ?>" autocomplete="off">
                            </div>
                            <div class="field">
                                <label for="smtp_password">SMTP password</label>
                                <input type="password" id="smtp_password" name="smtp_password" autocomplete="new-password"
                                       placeholder="<?= $secretSet('smtp_password') ? 'Saved — type a new one to replace it' : '' ?>">
                            </div>
                        </div>
                    </fieldset>
                </div>
                <div class="card-foot">
                    <div class="row">
                        <input type="email" name="test_email" placeholder="<?= View::e($currentUser['email'] ?? '') ?>"
                               style="width:210px" aria-label="Send a test email to">
                        <button type="submit" class="btn btn-sm" formaction="<?= View::e(View::url('settings/test/email')) ?>"
                                formmethod="post">
                            Send a test
                        </button>
                    </div>
                </div>
            </div>

            <div class="card" id="google">
                <div class="card-head">
                    <h2>Google Business Profile lookup</h2>
                    <?php if ($secretSet('google_places_key')): ?>
                        <span class="pill"><span class="dot ok"></span> Key saved</span>
                    <?php else: ?>
                        <span class="pill"><span class="dot warn"></span> Using web search</span>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <p class="dim">
                        When someone adds a lead, <strong>Find it on Google</strong> looks up the business's
                        listing so they can pick the right one. With a Google Places API key it reads Google's own
                        listing data — instant and exact, about 3 cents a search. Without one, Claude finds the
                        listing with web search instead: it works, but takes half a minute.
                    </p>
                    <div class="field">
                        <label for="google_places_key">Google Places API key</label>
                        <input type="password" id="google_places_key" name="google_places_key" autocomplete="new-password"
                               placeholder="<?= $secretSet('google_places_key') ? 'Saved — type a new key to replace it' : 'AIza…' ?>">
                        <div class="hint">
                            In Google Cloud Console: enable <strong>Places API (New)</strong>, then create an API key
                            under Credentials and restrict it to that API.
                        </div>
                    </div>
                    <?php if ($secretSet('google_places_key')): ?>
                        <div class="check">
                            <input type="checkbox" id="clear_google_places_key" name="clear_google_places_key" value="1">
                            <label for="clear_google_places_key">Remove the key and use web search</label>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card">
                <div class="card-head">
                    <h2>GoHighLevel</h2>
                    <?php if ($secretSet('ghl_token') && ($settings['ghl_location_id'] ?? '') !== ''): ?>
                        <span class="pill"><span class="dot ok"></span> Connected</span>
                    <?php else: ?>
                        <span class="pill"><span class="dot bad"></span> Not set up</span>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <div class="field">
                        <label for="ghl_token">Private integration token</label>
                        <input type="password" id="ghl_token" name="ghl_token" autocomplete="new-password"
                               placeholder="<?= $secretSet('ghl_token') ? 'Saved — type a new token to replace it' : 'pit-…' ?>">
                        <div class="hint">
                            GoHighLevel → Settings → Private Integrations. Scopes needed:
                            <code>contacts.readonly</code>, <code>contacts.write</code>,
                            <code>opportunities.readonly</code>, <code>opportunities.write</code>,
                            <code>locations.readonly</code>.
                        </div>
                    </div>

                    <div class="field">
                        <label for="ghl_location_id">Location ID</label>
                        <input type="text" id="ghl_location_id" name="ghl_location_id"
                               value="<?= View::e($settings['ghl_location_id'] ?? '') ?>">
                        <div class="hint">The sub-account these leads belong to.</div>
                    </div>

                    <div class="field-row">
                        <div class="field">
                            <label for="ghl_pipeline_id">Pipeline ID <span class="muted" style="font-weight:500">(optional)</span></label>
                            <input type="text" id="ghl_pipeline_id" name="ghl_pipeline_id"
                                   value="<?= View::e($settings['ghl_pipeline_id'] ?? '') ?>">
                        </div>
                        <div class="field">
                            <label for="ghl_stage_id">Stage ID <span class="muted" style="font-weight:500">(optional)</span></label>
                            <input type="text" id="ghl_stage_id" name="ghl_stage_id"
                                   value="<?= View::e($settings['ghl_stage_id'] ?? '') ?>">
                        </div>
                    </div>
                    <div class="hint">
                        With both filled in, pushing a lead also opens an opportunity in that stage.
                    </div>

                    <div class="check mt">
                        <input type="checkbox" id="clear_ghl_token" name="clear_ghl_token" value="1">
                        <div>
                            <label for="clear_ghl_token">Disconnect</label>
                            <div class="hint">Clears the saved token when you save.</div>
                        </div>
                    </div>
                </div>
                <div class="card-foot">
                    <button type="submit" class="btn btn-sm" formaction="<?= View::e(View::url('settings/test/ghl')) ?>"
                            formmethod="post">
                        Test the connection
                    </button>
                </div>
            </div>

            <div class="card">
                <div class="card-head"><h2>Sign-in security</h2></div>
                <div class="card-body">
                    <p class="dim small">
                        Billy and Darren sign in with their email address alone — no password. That is
                        convenient, and it does mean anyone who knows the address and the site URL can
                        read their leads. If that stops being an acceptable trade, turn on
                        <strong>requires password</strong> for them on the
                        <a href="<?= View::e(View::url('users')) ?>">Users</a> screen; they already have
                        <code>44i123</code> set, so nothing else needs changing.
                    </p>
                    <p class="dim small">
                        Change the default password on every account before this goes anywhere public.
                    </p>
                </div>
            </div>
        </div>
    </div>

    <div class="row mt">
        <button type="submit" class="btn btn-primary">Save settings</button>
        <span class="muted small">Secrets already saved stay put unless you type a replacement.</span>
    </div>
</form>
