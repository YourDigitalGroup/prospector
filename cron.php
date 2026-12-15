<?php

declare(strict_types=1);

/**
 * Webhook entry point for the daily batch.
 *
 *   cron.php?token=SECRET             run every scheduled user, if it is time
 *   cron.php?token=SECRET&force=1     run regardless of the clock or weekday
 *   cron.php?token=SECRET&user=3      run one user
 *   cron.php?token=SECRET&wait=1      run in the foreground and print results
 *
 * The token comes from Settings → Scheduling hook. Anyone holding it can start
 * a batch, so treat the URL as a credential.
 */

require __DIR__ . '/app/bootstrap.php';

use Prospector\Automations;
use Prospector\Emails;
use Prospector\Prospector;
use Prospector\Reminders;
use Prospector\Support\Background;
use Prospector\Support\Clock;
use Prospector\Support\Crypto;
use Prospector\Support\Settings;
use Prospector\Users;

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

$token = (string) ($_GET['token'] ?? $_POST['token'] ?? '');

if (!Crypto::matches(Settings::cronToken(), $token)) {
    // Deliberately vague, and slow enough that guessing is unattractive.
    usleep(400000);
    http_response_code(403);
    echo "Forbidden.\n";
    exit;
}

$force = isset($_GET['force']) || isset($_POST['force']);
$wait = isset($_GET['wait']) || isset($_POST['wait']);
$userId = isset($_GET['user']) ? (int) $_GET['user'] : 0;

$now = Clock::local();
$targetHour = Settings::int('run_hour', 7);
$targetMinute = Settings::int('run_minute', 30);
$weekdaysOnly = Settings::bool('run_weekdays_only', true);

/**
 * The webhook is pinged on a fixed interval, so this decides which ping is the
 * real one: the window opens at the configured local time and stays open for
 * three hours. The first ping inside it starts the batch; later pings find the
 * run already done and skip. A failed run is retried by the next ping, which is
 * why the window is generous rather than exact.
 *
 * Anchoring on local time is also what makes this daylight-saving-proof — the
 * caller's UTC schedule never has to change.
 */
$withinWindow = static function () use ($now, $targetHour, $targetMinute): bool {
    $target = $now->setTime($targetHour, $targetMinute);

    return $now >= $target && $now < $target->modify('+3 hours');
};

$lines = [];
$lines[] = 'Prospector cron — ' . $now->format('D, M j Y g:i a T');

/**
 * Cadence emails first, and deliberately before every early exit below.
 *
 * A queued email is due on its day whatever the batch is doing: the delivery
 * window, the engine setting and the Anthropic key are all about researching
 * new leads, and none of them should be able to silently stall outreach that
 * a person already approved.
 *
 * Weekends are the one exception that is honoured. Sending cold email on a
 * Sunday is worse than sending it a day late, so when weekday-only delivery is
 * on, due steps wait for Monday.
 */
// Follow-up reminders first of all. Unlike outreach these ignore the weekend
// rule: holding cold email for Monday is courtesy to the recipient, but a
// reminder is someone's note to themselves, set for the time they chose.
$reminders = Reminders::sendDue();
if ($reminders['sent'] > 0 || $reminders['failed'] > 0) {
    $lines[] = sprintf('Reminders: %d sent, %d failed.', $reminders['sent'], $reminders['failed']);
    foreach ($reminders['messages'] as $message) {
        $lines[] = '  - ' . $message;
    }
    Background::log(sprintf('Cron reminders: %d sent, %d failed.', $reminders['sent'], $reminders['failed']));
}

// Replies: whoever wrote back since the last look. Read-only on the
// GoHighLevel side, so the weekend rule has nothing to say about it.
$replies = \Prospector\Replies::sweep(true);
if ($replies['found'] > 0 || $replies['errors'] !== []) {
    $lines[] = sprintf('Replies: %d new.', $replies['found']);
    foreach ($replies['errors'] as $error) {
        $lines[] = '  - ' . $error;
    }
}

if ($weekdaysOnly && Clock::isWeekend($now) && !$force) {
    $lines[] = 'Weekend — queued outreach waits for a weekday.';
} else {
    $outreach = Emails::sendDue();

    if ($outreach['sent'] > 0 || $outreach['failed'] > 0 || $outreach['held'] > 0) {
        $lines[] = sprintf(
            'Outreach: %d sent, %d failed, %d held (archived lead).',
            $outreach['sent'],
            $outreach['failed'],
            $outreach['held']
        );
        foreach ($outreach['messages'] as $message) {
            $lines[] = '  - ' . $message;
        }
        Background::log(sprintf(
            'Cron outreach: %d sent, %d failed, %d held.',
            $outreach['sent'],
            $outreach['failed'],
            $outreach['held']
        ));
    } else {
        $lines[] = 'Outreach: nothing due.';
    }

    // Catch up the state-based automation rules. Safe to re-run, so a rule
    // added today picks up leads that arrived last week without a backfill.
    $swept = Automations::sweep();
    if ($swept['enrolled'] > 0 || $swept['failed'] > 0) {
        $lines[] = sprintf(
            'Automations: %d enrolled, %d failed.',
            $swept['enrolled'],
            $swept['failed']
        );
        Background::log(sprintf(
            'Cron automations: %d enrolled, %d failed.',
            $swept['enrolled'],
            $swept['failed']
        ));
    }
}

if (!$force) {
    if ($weekdaysOnly && Clock::isWeekend($now)) {
        $lines[] = 'Weekend, and weekday-only delivery is on. Nothing to do.';
        echo implode("\n", $lines) . "\n";
        exit;
    }

    if (!$withinWindow()) {
        $lines[] = sprintf(
            'Outside the delivery window (opens %s local, stays open 3 hours). Nothing to do.',
            $now->setTime($targetHour, $targetMinute)->format('g:i a')
        );
        echo implode("\n", $lines) . "\n";
        exit;
    }
}

// Check the engine before the key: with an external worker or manual paste-in
// selected there is nothing for this endpoint to do, and no key is needed.
$engine = Settings::engine();

if ($engine !== 'api') {
    $lines[] = $engine === 'worker'
        ? 'Engine is set to the external worker, which pulls its own assignment. Nothing to do here.'
        : 'Engine is set to manual paste-in. Nothing runs on a schedule.';
    echo implode("\n", $lines) . "\n";
    exit;
}

if (Settings::anthropicKey() === '') {
    http_response_code(500);
    $lines[] = 'ERROR: no Anthropic API key configured. Set one under Settings.';
    Background::log('Cron aborted: missing Anthropic API key.');
    echo implode("\n", $lines) . "\n";
    exit;
}

// Anthropic refused this exact key on an earlier batch. Trying again every ping
// would only add another identical failure per seller; a new key lifts it.
if (Prospector::keyRefused()) {
    http_response_code(500);
    $lines[] = 'ERROR: Anthropic refused the API key on the last batch. No batch is attempted until it is '
        . 'replaced under Settings → Anthropic API.';
    Background::log('Cron held: Anthropic refused the API key.');
    echo implode("\n", $lines) . "\n";
    exit;
}

// Decide up front who is in scope so the acknowledgement is informative.
if ($userId > 0) {
    $user = Users::find($userId);
    $targets = ($user !== null && (string) $user['loop'] !== 'none') ? [$user] : [];
} else {
    $targets = Users::scheduled();
}

if ($targets === []) {
    $lines[] = 'No users are scheduled for a batch.';
    echo implode("\n", $lines) . "\n";
    exit;
}

$names = array_map(static fn (array $u): string => (string) $u['name'], $targets);
$lines[] = 'Starting batches for: ' . implode(', ', $names);

$run = static function () use ($targets, $userId, $force): array {
    if ($userId > 0) {
        $result = Prospector::runFor($targets[0], 'cron');

        return [[
            'user' => (string) $targets[0]['name'],
            'ok' => $result['ok'],
            'message' => $result['message'],
        ]];
    }

    return Prospector::runScheduled('cron', $force);
};

// Batches take minutes. Acknowledge the ping first where the host allows it so
// the caller is not left holding an open connection.
if (!$wait && Background::canDetach()) {
    $lines[] = 'Running in the background. Check the Batches screen for results.';
    Background::respondThenContinue(implode("\n", $lines) . "\n", 202);
    Background::extendLimits(3600);

    foreach ($run() as $result) {
        Background::log('Cron ' . $result['user'] . ': ' . $result['message']);
    }

    exit;
}

Background::extendLimits(3600);

foreach ($run() as $result) {
    $lines[] = ($result['ok'] ? '  ok   ' : '  FAIL ') . $result['user'] . ' — ' . $result['message'];
    Background::log('Cron ' . $result['user'] . ': ' . $result['message']);
}

echo implode("\n", $lines) . "\n";
