<?php

declare(strict_types=1);

/**
 * The rules under the email screens, without a browser.
 *
 *     php tests/emails.php
 *
 * Pictures in a message (what is kept, what is re-encoded), the email built
 * for one person (and the blanks it warns about), sending a list one email at
 * a time and never twice, test addresses, template visibility, replies, and
 * the Google listing clean-up. tests/email_sends.js covers the screens.
 *
 * Local only. It writes leads, templates and sends, and removes them after.
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use Prospector\Direct;
use Prospector\GoogleBusiness;
use Prospector\InlineImage;
use Prospector\Leads;
use Prospector\Replies;
use Prospector\Runs;
use Prospector\Sends;
use Prospector\Support\Clock;
use Prospector\Support\Database;
use Prospector\Support\RichText;
use Prospector\Support\Settings;
use Prospector\Templates;
use Prospector\Users;

$pass = 0;
$failures = [];

$check = static function (bool $ok, string $label) use (&$pass, &$failures): void {
    if ($ok) {
        $pass++;
        echo "PASS {$label}\n";

        return;
    }

    $failures[] = $label;
    echo "FAIL {$label}\n";
};

if ((int) Database::scalar('SELECT COUNT(*) FROM leads') > 200) {
    fwrite(STDERR, "Refusing to run: this looks like real data.\n");
    exit(2);
}

$savedPublic = Settings::get('public_url');
Settings::set('public_url', 'https://prospector.example.com');
$_SERVER['HTTP_HOST'] = 'prospector.example.com';
$_SERVER['SCRIPT_NAME'] = '/index.php';

$cleanup = static function (): void {
    Database::run('DELETE FROM leads');
    Database::run('DELETE FROM activities');
    Database::run('DELETE FROM email_send_items');
    Database::run('DELETE FROM email_sends');
    Database::run('DELETE FROM email_templates');
    Database::run("DELETE FROM runs WHERE vertical = 'Emails test'");
};
$cleanup();

// ------------------------------------------------------------ pictures

$png = static function (int $w, int $h): string {
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 255, 0, 76));
    ob_start();
    imagepng($im);

    return (string) ob_get_clean();
};

$stored = InlineImage::fromBytes($png(2400, 600));
$check($stored['ok'] && preg_match('#^https?://prospector\.example\.com/assets/uploads/images/[0-9a-f]{32}\.png$#', $stored['url']) === 1,
    'a picture is stored under a random name and served from the site');
$check($stored['width'] === 1200 && $stored['height'] === 300, 'a wide one is brought down to 1200px, in proportion');

// A PNG with something riding after its end: valid image, extra payload.
$polyglot = $png(40, 40) . '<?php echo "owned"; ?>';
$clean = InlineImage::fromBytes($polyglot);
$file = InlineImage::directory() . '/' . basename($clean['url']);
$check($clean['ok'] && !str_contains((string) file_get_contents($file), '<?php'), 'anything hidden in an upload does not survive the re-encode');

$jpegIm = imagecreatetruecolor(50, 50);
ob_start();
imagejpeg($jpegIm);
$jpeg = (string) ob_get_clean();
$check(str_ends_with(InlineImage::fromBytes($jpeg)['url'], '.jpg'), 'a photo stays a JPEG');

$check(!InlineImage::fromBytes('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')['ok'], 'an SVG is refused');
$check(!InlineImage::fromBytes('GIF89a not really')['ok'], 'a file that only claims to be an image is refused');
$check(InlineImage::storeData('data:image/png;base64,' . base64_encode($png(10, 10)))['ok'], 'a pasted picture (data: URI) is taken');
$check(!InlineImage::storeData('data:text/html;base64,' . base64_encode('<b>x</b>'))['ok'], 'a pasted data: URI that is not a picture is not');

$ours = $stored['url'];
$html = RichText::clean('<p>Hi</p><img src="' . $ours . '" width="600" onerror="alert(1)" style="position:fixed;width:600px">');
$check(str_contains($html, 'src="' . $ours . '"') && !str_contains($html, 'onerror') && !str_contains($html, 'position'),
    'a picture hosted here is kept, minus anything that is not a picture attribute');
$check(str_contains($html, 'max-width:100%'), 'and is never wider than the reading pane');
$check(!str_contains(RichText::clean('<img src="https://tracker.example.net/pixel.png">'), '<img'), 'a picture from another site is removed');
$check(!str_contains(RichText::clean('<img src="data:image/png;base64,AAAA">'), '<img'), 'a data: picture is removed');
$check(!str_contains(RichText::clean('<img src="https://evil.example.org/assets/uploads/images/' . basename($ours) . '">'), '<img'),
    'our path on somebody else\'s host is removed');
$check(!str_contains(RichText::clean('<img src="https://prospector.example.com/assets/uploads/images/' . str_repeat('a', 32) . '.png">'), '<img'),
    'and so is one of ours that does not exist');
$check(!RichText::isEmpty('<img src="' . $ours . '">'), 'a message that is only a picture is not empty');

// ------------------------------------------------------------ one person's email

$darren = (int) Database::first("SELECT id FROM users WHERE loop = 'client'")['id'];
$billy = (int) Database::first("SELECT id FROM users WHERE loop = 'partner'")['id'];
$scott = (int) Database::first("SELECT id FROM users WHERE role = 'admin'")['id'];
$run = Runs::start($darren, 'client', Clock::today(), 'upload', 'Emails test', '', 'test');
$lead = static fn (string $co, string $who, string $email) => Leads::create($darren, $run, [
    'company' => $co, 'decision_maker' => $who, 'email' => $email, 'email_confidence' => 'verified',
]);
$a = $lead('Aspen Hollow Casino', 'Dana Whitfield', 'dana@aspenhollow.com');
$b = $lead('Bluestem Health', 'Marcus Ode', 'mode@bluestem.org');
$c = $lead('Cedar Ridge College', 'Priya Nand', '');

$built = Direct::build(Leads::find($a), [
    'subject' => 'For {{contact.company_name}}',
    'body' => '<p>Hi {{contact.first_name}}, {{contact.frist_name}}</p><img src="' . $ours . '">',
    'signature' => false,
]);
$check($built['subject'] === 'For Aspen Hollow Casino', 'the subject is filled in for the person');
$check(str_contains($built['html'], 'Hi Dana') && str_contains($built['html'], $ours), 'so is the body, picture included');
$check($built['unresolved'] === ['contact.frist_name'], 'a misspelt variable is named, so the preview can flag it');
$check(!str_contains($built['text'], '<'), 'the plain-text part has no markup');

// ------------------------------------------------------------ sending a list

$sendId = Sends::start($darren, [$a, $b, $c, $a]);
$check(count(Sends::items($sendId)) === 3, 'a send has each person once, however often they were ticked');
Sends::saveMessage($sendId, ['subject' => 'Hello {{contact.company_name}}', 'body' => '<p>Hi {{contact.first_name}}</p>', 'signature' => true]);
$send = Sends::find($sendId);

$items = Sends::items($sendId);
$byLead = [];
foreach ($items as $item) {
    $byLead[(int) $item['lead_id']] = $item;
}

Sends::editItem((int) $byLead[$b]['id'], 'Just for Marcus', '<p>Marcus, a special note.</p>');
Sends::saveMessage($sendId, ['subject' => 'Hello again {{contact.company_name}}', 'body' => '<p>Hey {{contact.first_name}}</p>', 'signature' => true]);
$send = Sends::find($sendId);
$marcus = Sends::item($sendId, (int) $byLead[$b]['id']);
$check(Sends::messageFor($send, $marcus)['subject'] === 'Just for Marcus', 'an email fixed by hand is not undone by changing the shared one');
$dana = Sends::item($sendId, (int) $byLead[$a]['id']);
$check(Sends::render($send, $dana)['subject'] === 'Hello again Aspen Hollow Casino', 'everyone else gets the new shared message');
Sends::resetItem((int) $byLead[$b]['id']);
$check(Sends::messageFor($send, Sends::item($sendId, (int) $byLead[$b]['id']))['subject'] === 'Hello again {{contact.company_name}}', 'and a fixed one can go back to it');
Sends::editItem((int) $byLead[$b]['id'], 'Just for Marcus', '<p>Marcus, a special note.</p>');

$check(Sends::claim($sendId) && !Sends::claim($sendId), 'a send can be started once; a second press does nothing');

$calls = [];
$fake = static function (array $lead, array $message, ?int $actor) use (&$calls): array {
    $calls[] = ['to' => $lead['email'], 'subject' => $message['subject'], 'body' => $message['body']];

    return trim((string) $lead['email']) === '' ? ['ok' => false, 'message' => 'No email address on file.'] : ['ok' => true, 'message' => 'Sent.'];
};

$result = Sends::deliver($sendId, $darren, $fake);
$check($result === ['sent' => 2, 'failed' => 1], 'each pending email is sent, and failures counted');
$check(count($calls) === 3 && count(array_unique(array_map('strval', array_column($calls, 'to')))) === 3, 'one message per person, each to their own address');
$toMarcus = array_values(array_filter($calls, static fn ($x) => $x['to'] === 'mode@bluestem.org'))[0] ?? [];
$check(($toMarcus['subject'] ?? '') === 'Just for Marcus', 'the hand-fixed one goes as fixed');
$again = Sends::deliver($sendId, $darren, $fake);
$check($again === ['sent' => 0, 'failed' => 0] && count($calls) === 3, 'running the send again sends nobody anything twice');
$check(Sends::progress($sendId) === ['total' => 3, 'pending' => 0, 'sent' => 2, 'failed' => 1], 'progress adds up');
$check((string) Sends::find($sendId)['status'] === 'sent', 'and the send is marked sent');

// ------------------------------------------------------------ tests

$parsed = Sends::parseAddresses("scott@fourge.com, Darren@44i.com\nnot-an-address; scott@fourge.com");
$check($parsed['valid'] === ['scott@fourge.com', 'darren@44i.com'] && $parsed['invalid'] === ['not-an-address'],
    'test addresses: commas, new lines, duplicates and typos handled');
$check(count(Sends::parseAddresses(implode(',', array_map(static fn ($i) => "t{$i}@x.com", range(1, 20))))['valid']) === 10, 'at most ten');

$sent = [];
$send2 = Sends::start($darren, [$a]);
Sends::saveMessage($send2, ['subject' => 'Hi {{contact.company_name}}', 'body' => '<p>Hi {{contact.first_name}}</p>', 'signature' => false]);
$t = Sends::test(Sends::find($send2), Sends::items($send2)[0], ['a@x.com', 'b@x.com'],
    static function (string $to, string $subject, string $html) use (&$sent): array {
        $sent[] = compact('to', 'subject', 'html');

        return ['ok' => $to !== 'b@x.com', 'message' => 'refused'];
    });
$check(count($sent) === 2 && $sent[0]['subject'] === '[Test] Hi Aspen Hollow Casino', 'a test is the real email, marked [Test]');
$check(str_contains($sent[0]['html'], 'Hi Dana') && str_contains($sent[0]['html'], 'Dana Whitfield at Aspen Hollow Casino'), 'filled in, and says whose details were used');
$check($t['sent'] === ['a@x.com'] && isset($t['failed']['b@x.com']), 'and reports which test addresses did not take it');

// ------------------------------------------------------------ templates

$mine = Templates::save($darren, ['name' => 'Private', 'subject' => 's', 'body' => '<p>b</p>']);
$shared = Templates::save($darren, ['name' => 'Shared', 'subject' => 's', 'body' => '<p>b</p>', 'shared' => true]);
$check(!Templates::save($darren, ['name' => '', 'body' => '<p>x</p>'])['ok'], 'a template needs a name');
$names = static fn (int $uid): array => array_column(Templates::visibleTo(Users::find($uid)), 'name');
$check($names($darren) === ['Private', 'Shared'], 'Darren sees both of his');
$check($names($billy) === ['Shared'], 'Billy sees only the shared one');
$check(count($names($scott)) === 2, 'an admin sees all of them');
$check(!Templates::canEdit(Templates::find($shared['id']), Users::find($billy)), 'a shared template can only be changed by its author');

// ------------------------------------------------------------ replies

$check(Replies::timestamp('2026-12-01T15:30:00Z') === '2026-12-01 15:30:00', 'a GoHighLevel ISO date is read');
$check(Replies::timestamp(1764603000000) === gmdate('Y-m-d H:i:s', 1764603000), 'and so is epoch milliseconds');
$check(Replies::timestamp('') === null, 'an empty date is no date');

$now = Clock::now();
Replies::record($a, $now, '<p>Sounds good &mdash; call me</p>');
$fresh = Leads::find($a);
$check($fresh['reply_excerpt'] === 'Sounds good — call me' && Replies::isNew($fresh), 'a reply is recorded, as plain words, and counts as new');
$check(Replies::newCount($darren) === 1 && Replies::newCount($billy) === 0, 'it counts for its owner only');
Replies::markSeen($a, $billy);
$check(Replies::isNew(Leads::find($a)), 'someone else opening the lead does not mark it read');
Replies::markSeen($a, $darren);
$check(!Replies::isNew(Leads::find($a)) && Replies::newCount($darren) === 0, 'the owner opening it does');

Replies::record($b, '2026-01-05 10:00:00', 'Old news', true);
$check(!Replies::isNew(Leads::find($b)), 'an old reply found on the first look is history, not news');

Database::update('leads', ['last_action_at' => gmdate('Y-m-d H:i:s', time() + 60)], ['id' => $a]);
$check(!Replies::showsTag(Leads::find($a)), 'once someone gets back to them, the Replied tag goes');

// ------------------------------------------------------------ Google listings

$place = GoogleBusiness::fromPlace([
    'id' => 'ChIJ123',
    'displayName' => ['text' => 'Wapiti Ridge Casino'],
    'formattedAddress' => '4200 Ridge Rd, Sioux City, IA 51106, USA',
    'addressComponents' => [
        ['longText' => 'Sioux City', 'shortText' => 'Sioux City', 'types' => ['locality']],
        ['longText' => 'Iowa', 'shortText' => 'IA', 'types' => ['administrative_area_level_1']],
    ],
    'websiteUri' => 'wapitiridge.com',
    'googleMapsUri' => 'javascript:alert(1)',
    'rating' => 9,
    'userRatingCount' => 12,
    'businessStatus' => 'CLOSED_PERMANENTLY',
]);
$check($place['city'] === 'Sioux City' && $place['state'] === 'IA', 'a listing\'s town and state come from its address parts');
$check($place['website'] === 'https://wapitiridge.com', 'a bare website gets its https://');
$check($place['maps_url'] === '', 'a link that is not http(s) is dropped');
$check($place['rating'] === '', 'a rating outside 1–5 is dropped');
$check($place['closed'] === true, 'a closed business is marked closed');

$savedKey = Settings::get('google_places_key');
$savedAnthropic = Settings::get('anthropic_api_key');
Settings::set('google_places_key', '');
Settings::set('anthropic_api_key', '');
$none = GoogleBusiness::search('Wapiti');
$check(!$none['ok'] && str_contains($none['message'], 'Settings'), 'with no key of either kind, the lookup says what to set up');
$check(!GoogleBusiness::search('W')['ok'], 'one letter is not a search');
Settings::set('google_places_key', $savedKey);
Settings::set('anthropic_api_key', $savedAnthropic);

// ------------------------------------------------------------ done

$cleanup();
Settings::set('public_url', $savedPublic);
foreach (glob(InlineImage::directory() . '/*.{png,jpg}', GLOB_BRACE) ?: [] as $made) {
    if (filemtime($made) >= time() - 120) {
        @unlink($made);
    }
}

echo "\n{$pass} passed, " . count($failures) . " failed\n";
if ($failures !== []) {
    echo "FAILED:\n  " . implode("\n  ", $failures) . "\n";
    exit(1);
}
