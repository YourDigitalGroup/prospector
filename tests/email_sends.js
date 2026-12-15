/**
 * Emailing a list, end to end, the way Darren would do it.
 *
 *     node tests/email_sends.js
 *
 * Starts its own copy of the app with stand-ins for GoHighLevel, Mailgun and
 * Google Places (tests/mock_*.py), so it needs nothing running first and
 * reaches nothing real. Covers:
 *
 *   - a template with a merge variable and a pasted picture,
 *   - ticking leads, Send an email, choosing that template,
 *   - paging through every email, fixing one, taking one off,
 *   - test emails to several addresses with a lead's details filled in,
 *   - the send: one message per person, to them alone, as previewed,
 *   - a reply coming back and showing up on Home, the list and the top bar,
 *   - finding a business on Google when adding a lead,
 *   - and that nobody else can open or start someone's send.
 *
 * Settings, all optional:
 *   PLAYWRIGHT_CHROMIUM     a Chromium binary to use   (Playwright's own)
 *
 * Local only. It signs in with the seeded dev accounts and writes leads.
 */

const { chromium } = require('playwright');
const { execFileSync, spawn } = require('child_process');
const path = require('path');
const http = require('http');

const REPO = path.resolve(__dirname, '..');
const APP_PORT = 8151;
const GHL_PORT = 8851;
const MAIL_PORT = 8852;
const PLACES_PORT = 8853;
const CLAUDE_PORT = 8854;
const BASE = `http://127.0.0.1:${APP_PORT}`;

const ENV = {
  ...process.env,
  PROSPECTOR_GHL_BASE: `http://127.0.0.1:${GHL_PORT}`,
  PROSPECTOR_MAILGUN_BASE: `http://127.0.0.1:${MAIL_PORT}`,
  PROSPECTOR_PLACES_BASE: `http://127.0.0.1:${PLACES_PORT}`,
  ANTHROPIC_BASE_URL: `http://127.0.0.1:${CLAUDE_PORT}`,
};

let pass = 0;
const failures = [];
const check = (ok, label) => {
  if (ok) { pass++; console.log(`PASS ${label}`); return; }
  failures.push(label);
  console.log(`FAIL ${label}`);
};

const php = (code) => execFileSync('php', ['-r',
  'require "app/bootstrap.php";'
  + ' use Prospector\\Support\\Database; use Prospector\\Support\\Settings; use Prospector\\Leads;'
  + ' use Prospector\\Runs; use Prospector\\Support\\Clock; use Prospector\\Users; use Prospector\\Replies; '
  + code], { cwd: REPO, env: ENV }).toString().trim();
const json = (code) => JSON.parse(php(code));

const getJson = (port, p) => new Promise((resolve, reject) => {
  http.get({ host: '127.0.0.1', port, path: p }, (res) => {
    let raw = '';
    res.on('data', (c) => { raw += c; });
    res.on('end', () => { try { resolve(JSON.parse(raw)); } catch (e) { reject(e); } });
  }).on('error', reject);
});
const postJson = (port, p, body) => new Promise((resolve, reject) => {
  const raw = JSON.stringify(body);
  const req = http.request({ host: '127.0.0.1', port, path: p, method: 'POST', headers: { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(raw) } }, (res) => {
    let out = '';
    res.on('data', (c) => { out += c; });
    res.on('end', () => resolve(out));
  });
  req.on('error', reject);
  req.end(raw);
});

const waitFor = async (port) => {
  for (let i = 0; i < 50; i++) {
    const up = await new Promise((resolve) => {
      const req = http.get({ host: '127.0.0.1', port, path: '/' }, (res) => { res.resume(); resolve(true); });
      req.on('error', () => resolve(false));
    });
    if (up) return;
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error(`Nothing answered on port ${port}`);
};

if (Number(php('echo Database::scalar("SELECT COUNT(*) FROM leads");')) > 200) {
  console.error('Refusing to run: this looks like real data.');
  process.exit(2);
}

// What this changes, put back afterwards.
const saved = json(`
  $d = Database::first("SELECT * FROM users WHERE loop = 'client'");
  echo json_encode([
    'darren' => (int) $d['id'],
    'ghl_token' => Users::ghlToken($d),
    'ghl_location_id' => (string) ($d['ghl_location_id'] ?? ''),
    'ghl_from_email' => (string) ($d['ghl_from_email'] ?? ''),
    'signature_json' => (string) ($d['signature_json'] ?? ''),
    'settings' => [
      'mail_transport' => Settings::get('mail_transport'),
      'mailgun_domain' => Settings::get('mailgun_domain'),
      'mailgun_api_key' => Settings::get('mailgun_api_key'),
      'google_places_key' => Settings::get('google_places_key'),
      'anthropic_api_key' => Settings::get('anthropic_api_key'),
      'public_url' => Settings::get('public_url'),
    ],
  ]);
`);

const cleanup = () => php(`
  Database::run("DELETE FROM leads"); Database::run("DELETE FROM activities"); Database::run("DELETE FROM reminders");
  Database::run("DELETE FROM email_send_items"); Database::run("DELETE FROM email_sends"); Database::run("DELETE FROM email_templates");
  Database::run("DELETE FROM runs WHERE vertical = 'Email test'");
  Database::run("UPDATE users SET test_emails = NULL");
`);

const restore = () => php(`
  $s = json_decode(${JSON.stringify(JSON.stringify(saved))}, true);
  Users::update($s['darren'], ['ghl_token' => $s['ghl_token'], 'ghl_location_id' => $s['ghl_location_id']]);
  Database::update('users', ['ghl_from_email' => $s['ghl_from_email'] ?: null, 'signature_json' => $s['signature_json'] ?: null], ['id' => $s['darren']]);
  foreach ($s['settings'] as $k => $v) { Settings::set($k, (string) $v); }
`);

cleanup();
const ids = json(`
  $d = ${saved.darren};
  Users::update($d, ['ghl_token' => 'pit-mock-token', 'ghl_location_id' => 'loc_44i_demo']);
  Database::update('users', ['ghl_from_email' => 'darren@44i.com',
    'signature_json' => json_encode(['name' => 'Darren Pierce', 'title' => 'Director of Growth', 'company' => '44i', 'phone' => '(605) 555-0100'])], ['id' => $d]);
  Settings::set('mail_transport', 'mailgun'); Settings::set('mailgun_domain', 'fourge.com'); Settings::set('mailgun_api_key', 'key-good-test');
  Settings::set('google_places_key', 'AIza-good-test'); Settings::set('anthropic_api_key', '');
  Settings::set('public_url', '${BASE}');
  $r = Runs::start($d, "client", Clock::today(), "upload", "Email test", "", "test");
  $mk = fn ($co, $who, $email, $conf = 'verified') => Leads::create($d, $r, ["company" => $co, "decision_maker" => $who, "email" => $email, "email_confidence" => $conf, "fit_score" => 80]);
  echo json_encode([
    'darren' => $d,
    'a' => $mk("Aspen Hollow Casino", "Dana Whitfield", "dana@aspenhollow.com"),
    'b' => $mk("Bluestem Health", "Marcus Ode", "mode@bluestem.org", "pattern"),
    'c' => $mk("Cedar Ridge College", "Priya Nand", "pnand@cedarridge.edu"),
    'd' => $mk("Driftless Ag Supply", "Sam Kerr", ""),
  ]);
`);

// SHOTS=/some/dir saves a screenshot at each step, for looking at by eye.
const shot = async (page, name) => {
  if (process.env.SHOTS) await page.screenshot({ path: path.join(process.env.SHOTS, name + '.png'), fullPage: false });
};

const procs = [];
const start = (cmd, args) => {
  const p = spawn(cmd, args, { cwd: REPO, env: ENV, stdio: 'ignore' });
  procs.push(p);
  return p;
};

(async () => {
  start('python3', ['tests/mock_ghl.py', '--port', String(GHL_PORT)]);
  start('python3', ['tests/mock_mailgun.py', String(MAIL_PORT)]);
  start('python3', ['tests/mock_places.py', String(PLACES_PORT)]);
  start('python3', ['tests/mock_anthropic.py', String(CLAUDE_PORT)]);
  start('php', ['-S', `127.0.0.1:${APP_PORT}`, '-t', '.', 'bin/serve.php']);
  await Promise.all([GHL_PORT, MAIL_PORT, PLACES_PORT, CLAUDE_PORT, APP_PORT].map(waitFor));

  const launch = process.env.PLAYWRIGHT_CHROMIUM ? { executablePath: process.env.PLAYWRIGHT_CHROMIUM } : {};
  const browser = await chromium.launch(launch);

  const signIn = async (email, password, options = {}) => {
    const context = await browser.newContext({ viewport: { width: 1360, height: 960 }, ...options });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    page.on('dialog', (d) => d.accept());
    await page.goto(BASE + '/login');
    await page.fill('input[name=email]', email);
    if (password) await page.fill('input[name=password]', password);
    await page.click('button[type=submit]');
    await page.waitForLoadState('networkidle');
    return { context, page, errors };
  };

  // Paste a small picture into a composer, the way the clipboard hands one over.
  const pastePicture = (page, selector) => page.evaluate(async (sel) => {
    const editor = document.querySelector(sel);
    editor.focus();
    const canvas = document.createElement('canvas');
    canvas.width = 320; canvas.height = 120;
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#ff004c'; ctx.fillRect(0, 0, 320, 120);
    const blob = await new Promise((r) => canvas.toBlob(r, 'image/png'));
    const dt = new DataTransfer();
    dt.items.add(new File([blob], 'shot.png', { type: 'image/png' }));
    editor.dispatchEvent(new ClipboardEvent('paste', { clipboardData: dt, bubbles: true, cancelable: true }));
  }, selector);

  const { context, page, errors } = await signIn('darren@44i.com');

  // ------------------------------------------------- the menu

  check(await page.locator('.nav-item', { hasText: 'Templates' }).count() === 1
    && await page.locator('.nav-item', { hasText: 'Signature' }).count() === 1
    && await page.locator('.nav-item', { hasText: 'Emails' }).count() === 1,
  'Email has its own place in the menu: Emails, Templates, Signature');

  await page.goto(BASE + '/signature');
  check(await page.locator('#sig-name').count() === 1, 'the signature can be edited from its own page');
  await page.fill('#sig-title', 'Director of Growth, 44i');
  await page.click('button:has-text("Save signature")');
  await page.waitForLoadState('networkidle');
  check(new URL(page.url()).pathname === '/signature', 'saving it comes back to the signature page');
  check((await page.locator('.signature-render').first().innerText()).includes('Director of Growth, 44i'), 'and shows how it arrives');

  // ------------------------------------------------- a template, with a picture pasted in

  await page.goto(BASE + '/templates/new');
  await page.fill('#template-name', 'Casino intro');
  await page.fill('#template-subject', 'A thought for {{contact.company_name}}');
  await page.click('#template-editor');
  await page.keyboard.type('Hi ');
  await page.selectOption('#template-merge', '{{contact.first_name}}');
  await page.click('#template-editor');
  await page.keyboard.press('End');
  await page.keyboard.type(', here is what I mentioned.');
  await pastePicture(page, '#template-editor');
  await page.waitForFunction(() => {
    const img = document.querySelector('#template-editor img');
    return img && !img.hasAttribute('data-pending');
  }, null, { timeout: 8000 }).catch(() => {});
  const pasted = await page.locator('#template-editor img').getAttribute('src').catch(() => '');
  check(/\/assets\/uploads\/images\/[0-9a-f]{32}\.png$/.test(pasted || ''), 'a pasted picture is uploaded and lands in the message');
  await page.check('#template-shared');
  await page.click('button[name=op][value=save]');
  await page.waitForLoadState('networkidle');
  check(new URL(page.url()).pathname === '/templates', 'the template saves');
  check((await page.locator('.template-card').innerText()).includes('Casino intro'), 'and is listed');
  await shot(page, '0-templates');
  const storedBody = php('echo Database::scalar("SELECT body FROM email_templates");');
  check(storedBody.includes('{{contact.first_name}}') && /<img [^>]*src="http:\/\/127\.0\.0\.1:8151\/assets\/uploads\/images\//.test(storedBody),
    'the stored template keeps the variable and the hosted picture');

  // ------------------------------------------------- tick, Send an email, choose the template

  await page.goto(BASE + '/leads?clear=1');
  for (const id of [ids.a, ids.b, ids.c, ids.d]) {
    await page.check(`[data-check-row][value="${id}"]`);
  }
  await page.click('[data-open-dialog="bulk-compose"]');
  check(await page.locator('#bulk-compose').isVisible(), 'Send an email asks which template to start from');
  check((await page.locator('#bulk-compose h2').innerText()).includes('4 leads'), 'and knows four are ticked');
  await shot(page, '1-choose-template');
  await page.locator('.template-choice', { hasText: 'Casino intro' }).click();
  await page.click('#bulk-compose button[type=submit]');
  await page.waitForLoadState('networkidle');
  const sendId = Number((new URL(page.url()).pathname.match(/^\/emails\/(\d+)$/) || [])[1] || 0);
  check(sendId > 0, 'a draft is made and the write step opens');
  await shot(page, '2-compose');
  check((await page.inputValue('#send-subject')) === 'A thought for {{contact.company_name}}', 'the template filled the subject');
  check((await page.locator('#send-editor').innerHTML()).includes('{{contact.first_name}}'), 'and the message');
  check((await page.locator('.alert-warning').innerText()).includes('3 of 4 can be emailed'), 'it says up front that one of the four has no address');

  await page.click('button[name=op][value=save]');
  await page.waitForLoadState('networkidle');
  check(new URL(page.url()).pathname === `/emails/${sendId}/review`, 'Preview opens the review');

  // ------------------------------------------------- paging through every email

  const frameText = async () => page.frameLocator('.email-frame').locator('body').innerText();
  const frameHtml = async () => page.frameLocator('.email-frame').locator('body').innerHTML();
  check(await page.locator('.recipient').count() === 4, 'every recipient is listed');
  check((await page.locator('.envelope').innerText()).includes('dana@aspenhollow.com'), 'the first is Dana, alone on the To line');
  check((await page.locator('.envelope-subject').innerText()) === 'A thought for Aspen Hollow Casino', 'with her company in the subject');
  check((await frameText()).includes('Hi Dana, here is what I mentioned.'), 'and her first name in the greeting');
  check((await frameHtml()).includes('/assets/uploads/images/'), 'with the picture in the body');
  check((await frameText()).includes('Director of Growth, 44i'), 'and the signature on the end');
  await shot(page, '3-review');

  await page.keyboard.press('ArrowRight');
  await page.waitForLoadState('networkidle');
  check((await frameText()).includes('Hi Marcus'), 'the right arrow goes to the next person, filled in for them');
  check((await page.locator('.recipient.is-current .rflag').innerText()) === 'Guessed address', 'a guessed address is flagged');

  const noEmail = page.locator('.recipient', { hasText: 'Sam Kerr' });
  check((await noEmail.locator('.rflag').innerText()) === "Won't send", 'the lead with no address says it will not be sent');

  // Fix one person's email by hand.
  await page.locator('.recipient', { hasText: 'Priya Nand' }).click();
  await page.waitForLoadState('networkidle');
  await page.click('a:has-text("Edit this one")');
  await page.waitForLoadState('networkidle');
  const itemText = await page.locator('#item-editor').innerText();
  if (process.env.KEEP) console.log('ITEM EDITOR:', JSON.stringify(itemText), JSON.stringify(await page.locator('#item-editor').innerHTML()));
  check(itemText.includes('Hi Priya'), 'editing one starts from her finished email');
  await page.click('#item-editor');
  await page.keyboard.press('End');
  await page.keyboard.type(' Congratulations on the new campus.');
  await page.click('button[name=op][value=save]');
  await page.waitForLoadState('networkidle');
  check((await frameText()).includes('Congratulations on the new campus.'), 'the fix shows in her preview');
  check((await page.locator('.recipient.is-current .rflag').innerText()) === 'Edited', 'and she is marked as edited');

  // Take Marcus off.
  await page.locator('.recipient', { hasText: 'Marcus Ode' }).click();
  await page.waitForLoadState('networkidle');
  await page.click('button:has-text("Take off this send")');
  await page.waitForLoadState('networkidle');
  check((await page.locator('.recipient.is-current .rflag').innerText()) === 'Taken off', 'someone can be taken off the send');

  // ------------------------------------------------- tests to several addresses

  await page.locator('.recipient', { hasText: 'Dana Whitfield' }).click();
  await page.waitForLoadState('networkidle');
  await getJson(MAIL_PORT, '/__reset').catch(() => {});
  await page.fill('#test-emails', 'scott@fourge.com, darren@44i.com');
  await page.click('button[name=scope][value=one]');
  await page.waitForLoadState('networkidle');
  let mail = await getJson(MAIL_PORT, '/__messages');
  check(mail.length === 2, 'a test goes to each address given');
  check(mail.every((m) => String(m.subject).startsWith('[Test] A thought for Aspen Hollow Casino')), 'marked [Test], with Dana\'s details filled in');
  check(mail.every((m) => String(m.html || '').includes('Hi Dana')), 'and the body filled in for her');
  check((await page.locator('#test-emails').inputValue()).includes('scott@fourge.com'), 'the addresses are remembered for next time');

  await getJson(MAIL_PORT, '/__reset').catch(() => {});
  await page.click('button[name=scope][value=all]');
  await page.waitForLoadState('networkidle');
  mail = await getJson(MAIL_PORT, '/__messages');
  const subjects = mail.map((m) => m.subject).sort();
  check(mail.length === 6, 'one test per person on the send, to each address (3 people × 2)');
  check(subjects.some((s) => s.includes('Cedar Ridge College')) && subjects.some((s) => s.includes('Driftless Ag Supply')),
    'each filled in with a different person\'s details');
  check(!subjects.some((s) => s.includes('Bluestem')), 'and nobody who was taken off');

  // ------------------------------------------------- send

  check((await page.locator('.send-card').innerText()).includes('2 separate emails'), 'the send says two separate emails will go');
  await page.click('.send-card button[type=submit]');
  check(await page.locator('#send-confirm').isVisible(), 'and asks once before sending');
  await page.click('#send-confirm [data-confirm-go]');
  await page.waitForLoadState('networkidle');
  await page.waitForTimeout(800);
  await page.reload();
  check((await page.locator('h1').innerText()).trim() === 'Sent', 'the page turns into the record of what went');
  await shot(page, '4-sent');

  const state = await getJson(GHL_PORT, '/__state');
  const sent = Object.values(state.messages).flat().filter((m) => m.direction === 'outbound' && m.subject && m.subject.startsWith('A thought for'));
  const to = sent.map((m) => m.emailTo).sort();
  check(sent.length === 2, 'exactly two emails reached GoHighLevel');
  check(JSON.stringify(to) === JSON.stringify(['dana@aspenhollow.com', 'pnand@cedarridge.edu']), 'one to Dana and one to Priya — each to one person');
  check(sent.every((m) => !/bluestem|driftless/i.test(m.html + m.emailTo)), 'nobody else\'s address or details in either');
  const priya = sent.find((m) => m.emailTo === 'pnand@cedarridge.edu');
  if (process.env.KEEP) console.log('SENT:', JSON.stringify(sent.map((m) => ({ to: m.emailTo, html: m.html })), null, 1));
  check(priya && priya.html.includes('Congratulations on the new campus.') && priya.html.includes('Hi Priya'), 'Priya got the email as it was fixed for her');
  check(sent.every((m) => m.html.includes('/assets/uploads/images/')), 'and both carry the picture');
  const items = json(`echo json_encode(Database::all("SELECT lead_id, status FROM email_send_items WHERE send_id = ${sendId} ORDER BY lead_id"));`);
  const statusOf = (id) => (items.find((i) => Number(i.lead_id) === id) || {}).status;
  check(statusOf(ids.a) === 'sent' && statusOf(ids.c) === 'sent' && statusOf(ids.b) === 'removed' && statusOf(ids.d) === 'failed',
    'each recipient is marked: sent, sent, taken off, and not sent (no address)');
  check(php(`echo Database::scalar("SELECT last_action FROM leads WHERE id = ${ids.a}");`) === 'emailed', 'Dana\'s lead now shows as emailed');

  const again = await page.request.post(BASE + `/emails/${sendId}/send`, {
    form: { csrf: await page.locator('input[name=csrf]').first().inputValue().catch(() => '') },
  });
  const afterAgain = await getJson(GHL_PORT, '/__state');
  const sentAgain = Object.values(afterAgain.messages).flat().filter((m) => m.direction === 'outbound' && m.subject && m.subject.startsWith('A thought for'));
  check(sentAgain.length === 2 && again.status() < 500, 'sending again does nothing: it already went');

  // ------------------------------------------------- a template in the one-off dialog

  await page.goto(BASE + `/leads/${ids.c}`);
  await page.click('a[data-open-dialog="compose"]').catch(() => {});
  if (await page.locator('#send-template').count()) {
    await page.selectOption('#send-template', { label: 'Casino intro' });
    check((await page.inputValue('#compose #send-subject')) === 'A thought for {{contact.company_name}}', 'the one-off Send email dialog can start from a template too');
    check((await page.locator('#send-editor').innerHTML()).includes('/assets/uploads/images/'), 'picture and all');
  } else {
    check(false, 'the one-off Send email dialog offers templates');
  }

  // ------------------------------------------------- a reply comes back

  const contactA = php(`echo Database::scalar("SELECT ghl_contact_id FROM leads WHERE id = ${ids.a}");`);
  await postJson(GHL_PORT, '/__inbound', { contactId: contactA, body: 'Thanks Darren — Thursday works. Call me.', date: new Date().toISOString() });
  const found = json('echo json_encode(Replies::sweep(true));');
  check(found.found === 1, 'the sweep finds the reply in the GoHighLevel conversation');
  await page.goto(BASE + '/dashboard');
  check((await page.locator('.dash-replies').innerText()).includes('Thursday works'), 'Home leads with it: they wrote back');
  check((await page.locator('.pill-reply').innerText()).includes('1'), 'the top bar says 1 new reply');
  await shot(page, '5-home-reply');
  await page.goto(BASE + '/leads?clear=1');
  check(await page.locator('.tag-reply.is-new').count() >= 1, 'the lead shows a Replied tag on the list');
  await page.goto(BASE + '/leads?replied=1');
  check((await page.locator('h1').innerText()) === 'New replies' && (await page.locator('.content').innerText()).includes('Aspen Hollow'), 'the pill opens the new replies');
  await page.goto(BASE + `/leads/${ids.a}`);
  check((await page.locator('.content').innerText()).includes('Replied: Thanks Darren'), 'the reply is on the lead\'s timeline');
  await page.goto(BASE + '/dashboard');
  check(await page.locator('.pill-reply').count() === 0 && await page.locator('.dash-replies').count() === 0, 'opening the lead clears it');

  // A conversation that does not say which way it went is asked directly.
  const contactC = php(`echo Database::scalar("SELECT ghl_contact_id FROM leads WHERE id = ${ids.c}");`);
  await postJson(GHL_PORT, '/__inbound', { contactId: contactC, body: 'Not right now, thanks.', date: Date.now(), withDirection: false });
  check(json('echo json_encode(Replies::sweep(true));').found === 1, 'a reply with no direction on the conversation is still found, from the thread (and an epoch date is read)');
  check(json('echo json_encode(Replies::sweep(true));').found === 0, 'and is not counted twice');

  // ------------------------------------------------- finding it on Google

  // With an Anthropic key, saving a lead starts a dig straight away.
  php('Settings::set("anthropic_api_key", "sk-ant-mock-test");');
  await page.goto(BASE + '/leads/new');
  await page.fill('#f-company', 'Wapiti Ridge Casino');
  await page.fill('[data-gbp-near]', 'Sioux City');
  await page.click('[data-gbp-find]');
  await page.waitForSelector('.gbp-result', { timeout: 8000 }).catch(() => {});
  check(await page.locator('.gbp-result').count() === 2, 'Find on Google lists the matching listings');
  check((await page.locator('.gbp-result').nth(1).innerText()).includes('Closed'), 'a closed listing says so');
  await shot(page, '6-gbp');
  await page.locator('.gbp-result').first().locator('button').click();
  check((await page.inputValue('#f-website')) === 'https://wapitiridgecasino.com/', 'picking one fills the website');
  check((await page.inputValue('#f-phone')) === '(712) 555-0142', 'the phone');
  check((await page.inputValue('#f-market')) === 'Sioux City' && (await page.inputValue('#f-state')) === 'IA', 'the town and state');
  check(await page.locator('[data-gbp-picked]').isVisible(), 'and says it is linked to that listing');
  await page.click('button[type=submit]:has-text("Save lead")');
  await page.waitForLoadState('networkidle');
  const newLead = json('echo json_encode(Database::first("SELECT * FROM leads WHERE company = \'Wapiti Ridge Casino\'"));');
  check(newLead && newLead.address === '4200 Ridge Rd, Sioux City, IA 51106, USA' && newLead.gbp_rating === '4.3'
    && Number(newLead.gbp_reviews) === 812 && newLead.gbp_url === 'https://maps.google.com/?cid=1234567890',
  'the listing is kept on the lead: address, rating, reviews, Maps link');
  check((await page.locator('.content').innerText()).includes('4200 Ridge Rd'), 'and shown on the lead page');
  check((await page.locator('.alert-success').innerText()).includes('Digging for their contact details'), 'saving says a dig has started');
  let digStatus = '';
  for (let i = 0; i < 40; i++) {
    digStatus = php(`echo Database::scalar("SELECT COALESCE(dig_status, '') FROM leads WHERE id = ${newLead.id}");`);
    if (digStatus !== '' && digStatus !== 'running') break;
    await new Promise((r) => setTimeout(r, 250));
  }
  check(digStatus === 'done', 'and it runs to the end on its own' + (digStatus !== 'done' ? ` (status: ${digStatus || 'none'})` : ''));
  php('Settings::set("anthropic_api_key", "");');

  await page.goto(BASE + '/leads/new');
  await page.fill('[data-gbp-q]', 'nothing like this');
  await page.click('[data-gbp-find]');
  await page.waitForFunction(() => /no listing/i.test(document.querySelector('[data-gbp-status]').textContent), null, { timeout: 5000 }).catch(() => {});
  check(/no listing/i.test(await page.locator('[data-gbp-status]').innerText()), 'a search that finds nothing says so');
  php('Settings::set("google_places_key", "AIza-bad-key");');
  await page.click('[data-gbp-find]');
  await page.waitForFunction(() => /Google said/.test(document.querySelector('[data-gbp-status]').textContent), null, { timeout: 5000 }).catch(() => {});
  check((await page.locator('[data-gbp-status]').innerText()).includes('Check the Google Places key'), 'a refused key says where to fix it');

  // ------------------------------------------------- a phone

  await page.setViewportSize({ width: 390, height: 800 });
  await page.goto(BASE + `/emails/${sendId}/review`);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  await shot(page, '7-phone-review');
  check(overflow <= 0, 'the email record fits a phone' + (overflow > 0 ? ` (${overflow}px over)` : ''));
  check(errors.length === 0, 'no script errors as Darren' + (errors.length ? ' — ' + errors.join('; ') : ''));
  await context.close();

  // ------------------------------------------------- nobody else's

  const billy = await signIn('billy@44idigital.com');
  const notHis = await billy.page.goto(BASE + `/emails/${sendId}/review`);
  check(notHis.status() === 404, 'Billy cannot open Darren\'s email');
  await billy.page.goto(BASE + '/leads/new');
  const token = await billy.page.locator('input[name=csrf]').first().inputValue();
  await billy.page.request.post(BASE + '/emails/start', { form: { csrf: token, 'ids[]': String(ids.a) } });
  check(Number(php(`echo Database::scalar("SELECT COUNT(*) FROM email_sends WHERE user_id <> ${ids.darren}");`)) === 0, 'and cannot start one with Darren\'s leads');
  await billy.page.goto(BASE + '/templates');
  check((await billy.page.locator('.content').innerText()).includes('Casino intro'), 'a shared template is offered to Billy');
  const tplId = php('echo Database::scalar("SELECT id FROM email_templates");');
  await billy.page.goto(BASE + `/templates/${tplId}`);
  check(await billy.page.locator('fieldset[disabled]').count() === 1, 'but only Darren can change it');
  await billy.context.close();

  await browser.close();
})().catch((error) => {
  console.error(error);
  failures.push('crashed: ' + error.message);
}).finally(() => {
  for (const p of procs) { try { p.kill(); } catch (e) { /* gone */ } }
  try { restore(); } catch (e) { console.error('Could not restore settings: ' + e.message); }
  if (!process.env.KEEP) { try { cleanup(); } catch (e) { /* best effort */ } }
  console.log(`\n${pass} passed, ${failures.length} failed`);
  if (failures.length) {
    console.log('FAILED:\n  ' + failures.join('\n  '));
    process.exit(1);
  }
});
