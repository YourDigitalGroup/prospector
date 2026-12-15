<?php

declare(strict_types=1);

/**
 * Prospector — front controller.
 */

require __DIR__ . '/app/bootstrap.php';

use Prospector\Api;
use Prospector\Auth;
use Prospector\Http\Controller;
use Prospector\Http\Mailroom;
use Prospector\Http\Outbox;
use Prospector\Http\Workspace;
use Prospector\Support;
use Prospector\Support\Request;
use Prospector\Support\View;

$path = Request::path();
$method = Request::method();

// The worker API is token-authenticated and stateless — no session, no CSRF,
// and it must answer before any of the HTML plumbing runs.
if (preg_match('#^/api/([a-z_]+)$#', $path, $apiMatch) === 1) {
    Api::handle($apiMatch[1]);
    exit;
}

Auth::start();

// Email sent by cron has no request to work out the site's own address from, so
// the last address a browser used is kept. Almost always a no-op.
Support\Settings::rememberPublicUrl(View::baseUrl());

// Follow-up reminder emails are only as punctual as whatever wakes the app up.
// Any signed-in page load does, once a minute at most, after the page has been
// handed to the browser — so the scheduled webhook is the main path, not the
// only one.
if (Auth::check()) {
    \Prospector\Reminders::sweepAfterResponse();
    // And replies that came back through GoHighLevel, every few minutes.
    \Prospector\Replies::sweepAfterResponse();
}

// An admin viewing as someone else can look but not change anything.
Controller::blockWritesWhileViewingAs($method, $path);

View::share([
    'currentPath' => $path,
    'currentUser' => Auth::user(),
    'csrf' => Auth::csrfToken(),
    'flash' => Controller::takeFlash(),
]);

try {
    // /leads/{id} and /leads/{id}/{action}
    // Hyphens allowed so multi-word actions like dig-apply route cleanly.
    if (preg_match('#^/leads/(\d+)(?:/([a-z-]+))?$#', $path, $m) === 1) {
        $id = (int) $m[1];
        $action = $m[2] ?? '';

        if ($action === '') {
            Controller::lead($id);
        } elseif ($action === 'edit') {
            // A form, so it answers GET as well as taking the POST.
            Controller::leadEdit($id);
        } elseif ($method === 'POST') {
            Controller::leadAction($id, $action);
        } else {
            // Actions are POST-only. A GET here is someone refreshing or going
            // back to an action URL, so show them the lead rather than a 404.
            Controller::redirect('/leads/' . $id);
        }
        exit;
    }

    // Email to a list: /emails/{id}, /emails/{id}/review, /emails/{id}/test,
    // /emails/{id}/send, /emails/{id}/item/{item}[/remove|/restore].
    if (preg_match('#^/emails/(\d+)(?:/(review|test|send|item)(?:/(\d+)(?:/(remove|restore))?)?)?$#', $path, $m) === 1) {
        $id = (int) $m[1];
        $step = $m[2] ?? '';
        $itemId = (int) ($m[3] ?? 0);
        $itemAction = $m[4] ?? '';

        match (true) {
            $step === '' => Mailroom::compose($id),
            $step === 'review' => Mailroom::review($id),
            $step === 'test' && $method === 'POST' => Mailroom::test($id),
            $step === 'send' && $method === 'POST' => Mailroom::deliver($id),
            $step === 'item' && $itemId > 0 && $itemAction === '' => Mailroom::editItem($id, $itemId),
            $step === 'item' && $itemId > 0 && $method === 'POST' => Mailroom::itemAction($id, $itemId, $itemAction),
            default => Controller::redirect('/emails/' . $id . '/review'),
        };
        exit;
    }

    if (preg_match('#^/templates/(\d+|new)$#', $path, $m) === 1) {
        Mailroom::template($m[1] === 'new' ? 0 : (int) $m[1]);
        exit;
    }

    if (preg_match('#^/runs/(\d+)$#', $path, $m) === 1) {
        Controller::run((int) $m[1]);
        exit;
    }

    match (true) {
        $path === '/' => Auth::check() ? Controller::redirect('/dashboard') : Controller::redirect('/login'),

        $path === '/login' => Controller::login(),
        $path === '/logout' => Controller::logout(),

        $path === '/dashboard' => Controller::dashboard(),
        $path === '/dashboard/act' && $method === 'POST' => Controller::dashboardAct(),

        $path === '/leads' => Controller::leads(),
        $path === '/leads/export' => Controller::leadsExport(),
        $path === '/leads/new' => Controller::leadsNew(),
        $path === '/leads/lookup' => Controller::leadsLookup(),
        $path === '/leads/import' => Controller::leadsImport(),
        // Named with real extensions so the browser and Excel both know what
        // they just downloaded.
        $path === '/leads/sample.csv' => Controller::leadsSample('csv'),
        $path === '/leads/sample.json' => Controller::leadsSample('json'),
        $path === '/leads/bulk' && $method === 'POST' => Controller::leadsBulk(),
        $path === '/attachments' && $method === 'POST' => Controller::attachmentUpload(),
        $path === '/attachments/image' && $method === 'POST' => Controller::inlineImageUpload(),

        $path === '/emails' => Mailroom::index(),
        $path === '/emails/start' && $method === 'POST' => Mailroom::start(),
        $path === '/templates' => Mailroom::templates(),
        $path === '/signature' => Mailroom::signature(),

        $path === '/runs' => Controller::runs(),
        $path === '/runs/start' && $method === 'POST' => Controller::runStart(),

        // Outreach: cadence copy, review, and sending.
        $path === '/outreach' => Outbox::index(),
        $path === '/outreach/lead' => Outbox::lead(),
        $path === '/outreach/build' && $method === 'POST' => Outbox::build(),
        $path === '/outreach/approve' && $method === 'POST' => Outbox::approve(),
        $path === '/outreach/send' && $method === 'POST' => Outbox::send(),
        $path === '/outreach/step' && $method === 'POST' => Outbox::step(),

        // The GoHighLevel workspace. /ghl is the pipeline board; the old
        // read-only summary lives on at /ghl/summary.
        $path === '/ghl' => Workspace::board(),
        $path === '/ghl/contacts' => Workspace::contacts(),
        $path === '/ghl/contact' => Workspace::contact(),
        $path === '/ghl/inbox' => Workspace::inbox(),
        $path === '/ghl/automations' => Workspace::automations(),
        $path === '/ghl/summary' => Controller::ghl(),

        $path === '/ghl/connect' && $method === 'POST' => Workspace::connectSave(),
        $path === '/ghl/connect' => Workspace::connect(),
        $path === '/ghl/disconnect' && $method === 'POST' => Workspace::disconnect(),
        $path === '/ghl/signature' && $method === 'POST' => Workspace::signature(),

        $path === '/ghl/move' && $method === 'POST' => Workspace::move(),
        $path === '/ghl/status' && $method === 'POST' => Workspace::status(),
        $path === '/ghl/note' && $method === 'POST' => Workspace::note(),
        $path === '/ghl/task' && $method === 'POST' => Workspace::task(),
        $path === '/ghl/send' && $method === 'POST' => Workspace::send(),
        $path === '/ghl/enroll' && $method === 'POST' => Workspace::enroll(),
        $path === '/ghl/rule' && $method === 'POST' => Workspace::rule(),
        $path === '/ghl/sweep' && $method === 'POST' => Workspace::sweep(),

        $path === '/settings' => Controller::settings(),
        $path === '/settings/test/anthropic' && $method === 'POST' => Controller::settingsTest('anthropic'),
        $path === '/settings/test/ghl' && $method === 'POST' => Controller::settingsTest('ghl'),
        $path === '/settings/test/email' && $method === 'POST' => Controller::settingsTest('email'),
        $path === '/settings/test/local' && $method === 'POST' => Controller::settingsTest('local'),

        $path === '/users' => Controller::users(),
        $path === '/users/save' && $method === 'POST' => Controller::usersSave(),
        $path === '/users/delete' && $method === 'POST' => Controller::usersDelete(),
        $path === '/users/view-as' && $method === 'POST' => Controller::usersViewAs(),
        $path === '/view-as/stop' && $method === 'POST' => Controller::stopViewingAs(),

        default => Controller::notFound(),
    };
} catch (\Throwable $e) {
    \Prospector\Support\Background::log('Unhandled error on ' . $path . ': ' . $e->getMessage());

    http_response_code(500);
    View::render('error_standalone', [
        'code' => 500,
        'heading' => 'Something broke',
        'message' => $e->getMessage(),
    ]);
}
