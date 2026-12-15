<?php

declare(strict_types=1);

namespace Prospector\Support;

use Prospector\Verticals;

/**
 * Idempotent schema installer. Runs on every boot; each step is a no-op once
 * applied, so deploying a new version needs no separate migration command.
 */
final class Schema
{
    public static function install(): void
    {
        $mysql = Database::driver() === 'mysql';
        $id = $mysql ? 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $fk = $mysql ? 'INT UNSIGNED' : 'INTEGER';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

        $tables = [
            "CREATE TABLE IF NOT EXISTS users (
                id {$id},
                name VARCHAR(120) NOT NULL,
                email VARCHAR(190) NOT NULL,
                role VARCHAR(20) NOT NULL DEFAULT 'user',
                password_hash VARCHAR(255) NULL,
                requires_password INTEGER NOT NULL DEFAULT 1,
                loop VARCHAR(40) NOT NULL DEFAULT 'none',
                geography VARCHAR(190) NULL,
                daily_email INTEGER NOT NULL DEFAULT 1,
                autorun INTEGER NOT NULL DEFAULT 1,
                active INTEGER NOT NULL DEFAULT 1,
                ghl_location_id VARCHAR(120) NULL,
                ghl_token TEXT NULL,
                last_login_at VARCHAR(25) NULL,
                created_at VARCHAR(25) NOT NULL,
                updated_at VARCHAR(25) NOT NULL
            ){$suffix}",

            "CREATE TABLE IF NOT EXISTS runs (
                id {$id},
                user_id {$fk} NOT NULL,
                loop VARCHAR(40) NOT NULL,
                run_date VARCHAR(10) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'running',
                trigger_source VARCHAR(20) NOT NULL DEFAULT 'cron',
                vertical VARCHAR(190) NULL,
                geography VARCHAR(190) NULL,
                lead_count INTEGER NOT NULL DEFAULT 0,
                brief_md TEXT NULL,
                error TEXT NULL,
                model VARCHAR(60) NULL,
                input_tokens INTEGER NOT NULL DEFAULT 0,
                output_tokens INTEGER NOT NULL DEFAULT 0,
                emailed_at VARCHAR(25) NULL,
                started_at VARCHAR(25) NOT NULL,
                finished_at VARCHAR(25) NULL
            ){$suffix}",

            "CREATE TABLE IF NOT EXISTS leads (
                id {$id},
                user_id {$fk} NOT NULL,
                run_id {$fk} NULL,
                company VARCHAR(190) NOT NULL,
                company_key VARCHAR(190) NOT NULL,
                contact_key VARCHAR(190) NOT NULL DEFAULT '',
                website VARCHAR(255) NULL,
                vertical VARCHAR(80) NULL,
                door VARCHAR(80) NULL,
                market VARCHAR(120) NULL,
                state VARCHAR(40) NULL,
                decision_maker VARCHAR(190) NULL,
                title VARCHAR(190) NULL,
                email VARCHAR(190) NULL,
                email_confidence VARCHAR(20) NULL,
                phone VARCHAR(60) NULL,
                direct_phone VARCHAR(60) NULL,
                linkedin VARCHAR(255) NULL,
                fit_score INTEGER NOT NULL DEFAULT 0,
                why TEXT NULL,
                hook TEXT NULL,
                evidence TEXT NULL,
                source VARCHAR(190) NULL,
                status VARCHAR(30) NOT NULL DEFAULT 'new',
                owner_note TEXT NULL,
                ghl_contact_id VARCHAR(120) NULL,
                ghl_synced_at VARCHAR(25) NULL,
                archived_at VARCHAR(25) NULL,
                created_at VARCHAR(25) NOT NULL,
                updated_at VARCHAR(25) NOT NULL
            ){$suffix}",

            // Follow-up reminders. due_at is UTC like every stored timestamp;
            // sent_at is when the email went (or a sweep's claim on it), done_at
            // is when it was dealt with — a Done press, or an action logged
            // on the lead after it came due.
            "CREATE TABLE IF NOT EXISTS reminders (
                id {$id},
                lead_id {$fk} NOT NULL,
                user_id {$fk} NOT NULL,
                due_at VARCHAR(25) NOT NULL,
                note TEXT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                error TEXT NULL,
                sent_at VARCHAR(25) NULL,
                done_at VARCHAR(25) NULL,
                created_at VARCHAR(25) NOT NULL
            ){$suffix}",

            "CREATE TABLE IF NOT EXISTS activities (
                id {$id},
                lead_id {$fk} NOT NULL,
                user_id {$fk} NULL,
                type VARCHAR(40) NOT NULL,
                body TEXT NULL,
                created_at VARCHAR(25) NOT NULL
            ){$suffix}",

            "CREATE TABLE IF NOT EXISTS settings (
                skey VARCHAR(120) NOT NULL PRIMARY KEY,
                svalue TEXT NULL,
                updated_at VARCHAR(25) NOT NULL
            ){$suffix}",

            // One row per lead per cadence step. The opening email is step 1, so
            // drafting one email and building a six-step cadence write to the
            // same place rather than to two parallel systems.
            //
            // due_on is a local date rather than a timestamp: a cadence step is
            // due on a day, and pinning it to an hour would only invent a
            // precision the sender does not have.
            // Rules that put a contact into a GoHighLevel automation without
            // anyone clicking. Per owner, because workflows belong to a
            // sub-account and Billy's do not exist in Darren's.
            //
            // The column is on_event rather than the obvious `trigger`, which is
            // a reserved word in MySQL and would need quoting in every query
            // that touches it.
            "CREATE TABLE IF NOT EXISTS automation_rules (
                id {$id},
                user_id {$fk} NOT NULL,
                workflow_id VARCHAR(120) NOT NULL,
                workflow_name VARCHAR(190) NULL,
                on_event VARCHAR(40) NOT NULL,
                event_value VARCHAR(60) NULL,
                active INTEGER NOT NULL DEFAULT 1,
                enrolled_count INTEGER NOT NULL DEFAULT 0,
                last_run_at VARCHAR(25) NULL,
                created_at VARCHAR(25) NOT NULL,
                updated_at VARCHAR(25) NOT NULL
            ){$suffix}",

            // Who is in what. Exists so a rule cannot enrol the same person
            // twice — the sweep is deliberately re-runnable, and without this it
            // would re-add everybody on every pass.
            "CREATE TABLE IF NOT EXISTS enrolments (
                id {$id},
                lead_id {$fk} NOT NULL,
                workflow_id VARCHAR(120) NOT NULL,
                workflow_name VARCHAR(190) NULL,
                source VARCHAR(20) NOT NULL DEFAULT 'manual',
                rule_id {$fk} NULL,
                removed_at VARCHAR(25) NULL,
                created_at VARCHAR(25) NOT NULL
            ){$suffix}",

            "CREATE TABLE IF NOT EXISTS emails (
                id {$id},
                lead_id {$fk} NOT NULL,
                user_id {$fk} NOT NULL,
                step INTEGER NOT NULL,
                day_offset INTEGER NOT NULL DEFAULT 0,
                purpose VARCHAR(190) NULL,
                subject VARCHAR(255) NULL,
                body TEXT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'draft',
                due_on VARCHAR(10) NULL,
                approved_at VARCHAR(25) NULL,
                sent_at VARCHAR(25) NULL,
                error TEXT NULL,
                model VARCHAR(60) NULL,
                created_at VARCHAR(25) NOT NULL,
                updated_at VARCHAR(25) NOT NULL
            ){$suffix}",

            // Saved emails to start from. Owned by whoever wrote one; shared
            // ones are offered to the whole team.
            "CREATE TABLE IF NOT EXISTS email_templates (
                id {$id},
                user_id {$fk} NOT NULL,
                name VARCHAR(190) NOT NULL,
                subject VARCHAR(255) NULL,
                body TEXT NULL,
                attachments TEXT NULL,
                shared INTEGER NOT NULL DEFAULT 0,
                created_at VARCHAR(25) NOT NULL,
                updated_at VARCHAR(25) NOT NULL
            ){$suffix}",

            // One email written once and sent to a list, one message per
            // person. Lives as a draft while it is previewed, tested and fixed.
            "CREATE TABLE IF NOT EXISTS email_sends (
                id {$id},
                user_id {$fk} NOT NULL,
                template_id {$fk} NULL,
                subject VARCHAR(255) NULL,
                body TEXT NULL,
                attachments TEXT NULL,
                signature INTEGER NOT NULL DEFAULT 1,
                status VARCHAR(20) NOT NULL DEFAULT 'draft',
                started_at VARCHAR(25) NULL,
                finished_at VARCHAR(25) NULL,
                created_at VARCHAR(25) NOT NULL,
                updated_at VARCHAR(25) NOT NULL
            ){$suffix}",

            // Who it goes to. subject/body are set only when this one person's
            // email was edited by hand, and then hold their finished email.
            "CREATE TABLE IF NOT EXISTS email_send_items (
                id {$id},
                send_id {$fk} NOT NULL,
                lead_id {$fk} NOT NULL,
                subject VARCHAR(255) NULL,
                body TEXT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                error TEXT NULL,
                sent_at VARCHAR(25) NULL,
                created_at VARCHAR(25) NOT NULL
            ){$suffix}",
        ];

        foreach ($tables as $sql) {
            Database::pdo()->exec($sql);
        }

        $indexes = [
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_users_email ON users (email)',
            'CREATE INDEX IF NOT EXISTS idx_leads_user ON leads (user_id)',
            'CREATE INDEX IF NOT EXISTS idx_leads_status ON leads (status)',
            'CREATE INDEX IF NOT EXISTS idx_leads_created ON leads (created_at)',
            // De-duplication is per company AND per person. One organisation can
            // have several people worth talking to — a marketing director and
            // the GM — and the old index on (user_id, company_key) alone made
            // the second one impossible to add.
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_leads_contact ON leads (user_id, company_key, contact_key)',
            'CREATE INDEX IF NOT EXISTS idx_runs_user_date ON runs (user_id, run_date)',
            'CREATE INDEX IF NOT EXISTS idx_activities_lead ON activities (lead_id)',
            // Unique so regenerating a cadence replaces each step in place. Two
            // step 3s for one lead is not a state worth being able to reach.
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_emails_step ON emails (lead_id, step)',
            'CREATE INDEX IF NOT EXISTS idx_emails_due ON emails (status, due_on)',
            'CREATE INDEX IF NOT EXISTS idx_emails_owner ON emails (user_id, status)',
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_enrolments_pair ON enrolments (lead_id, workflow_id)',
            'CREATE INDEX IF NOT EXISTS idx_rules_owner ON automation_rules (user_id, active)',
            // The sweep asks "what is due and not sent", the list asks "what is
            // open on this lead", the top bar asks "what is due for this person".
            'CREATE INDEX IF NOT EXISTS idx_reminders_due ON reminders (done_at, sent_at, due_at)',
            'CREATE INDEX IF NOT EXISTS idx_reminders_lead ON reminders (lead_id, done_at)',
            'CREATE INDEX IF NOT EXISTS idx_reminders_user ON reminders (user_id, done_at, due_at)',
            'CREATE INDEX IF NOT EXISTS idx_templates_owner ON email_templates (user_id)',
            'CREATE INDEX IF NOT EXISTS idx_sends_owner ON email_sends (user_id, status)',
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_send_items_pair ON email_send_items (send_id, lead_id)',
        ];

        // Columns first: an index cannot span a column that is not there yet, and
        // on an existing database contact_key is added by addColumns below.
        self::addColumns([
            ['leads', 'contact_key', "VARCHAR(190) NOT NULL DEFAULT ''"],
        ]);

        // Existing rows land with an empty contact_key, which would collide the
        // moment two of them share a company. Backfill from the email, else the
        // name, using the same precedence Leads::contactKey applies — expressed
        // in SQL so it is one statement rather than a row-by-row pass.
        if (self::needsContactKeyBackfill()) {
            Database::run(
                "UPDATE leads SET contact_key = CASE
                     WHEN email IS NOT NULL AND email <> '' THEN LOWER(TRIM(email))
                     WHEN decision_maker IS NOT NULL AND decision_maker <> '' THEN LOWER(TRIM(decision_maker))
                     ELSE ''
                 END
                 WHERE contact_key = ''"
            );
        }

        // The company-only unique index has to go before its replacement can do
        // any good — while it exists, a second person at the same company is
        // still rejected. Dropping an index that was never there is a no-op, so
        // this is safe to run on every request.
        try {
            Database::pdo()->exec('DROP INDEX ' . (Database::driver() === 'mysql'
                ? 'idx_leads_dedupe ON leads'
                : 'IF EXISTS idx_leads_dedupe'));
        } catch (\PDOException $e) {
            // MySQL has no IF EXISTS for DROP INDEX before 8.0, and after the
            // first run there is nothing to drop.
            if (!str_contains($e->getMessage(), 'check that column/key exists')
                && !str_contains($e->getMessage(), "doesn't exist")
                && !str_contains($e->getMessage(), 'no such index')) {
                throw $e;
            }
        }

        foreach ($indexes as $sql) {
            try {
                Database::pdo()->exec($sql);
            } catch (\PDOException $e) {
                // MySQL below 8.0.29 lacks IF NOT EXISTS on CREATE INDEX; a
                // duplicate-index error there means the index is already in place.
                if (!str_contains($e->getMessage(), 'Duplicate') && !str_contains($e->getMessage(), 'exists')) {
                    throw $e;
                }
            }
        }

        // CREATE TABLE IF NOT EXISTS does nothing to a table that already
        // exists, so columns added after a release need their own step. Keep
        // entries here forever: they are how an already-deployed database
        // catches up on the next request.
        self::addColumns([
            ['users', 'ghl_pipeline_id', 'VARCHAR(120) NULL'],
            // How this person's outbound email is signed off. Per user rather
            // than per install: three sellers sharing one sign-off would be
            // worse than none at all.
            ['users', 'email_signature', 'TEXT NULL'],
            // The structured signature that replaced it. The old column stays:
            // Signature::forUser falls back to it so an existing sign-off is
            // carried into the new fields rather than silently disappearing.
            ['users', 'signature_json', 'TEXT NULL'],
            // The sub-account's own From address, captured when the connection
            // is tested so the compose screen does not have to call the API to
            // say who the mail goes out as.
            ['users', 'ghl_from_email', 'VARCHAR(190) NULL'],
            // When the owner first opened this lead. Null means nobody has
            // looked at it yet, which is what the unopened-batch notice counts.
            // First open rather than last view: "has anyone worked this" is the
            // question, and a timestamp that keeps moving cannot answer it.
            ['leads', 'opened_at', 'VARCHAR(25) NULL'],
            // A dig runs in the background, so its state has to outlive the
            // request that started it.
            ['leads', 'dig_status', 'VARCHAR(20) NULL'],
            ['leads', 'dig_result', 'TEXT NULL'],
            ['leads', 'dig_message', 'TEXT NULL'],
            ['leads', 'dig_at', 'VARCHAR(25) NULL'],
            // The words the vertical arrived as, when the heading it was filed
            // under says less. "Tribal gaming" and "Riverboat casino" are both
            // Casino, and the difference between them is worth keeping.
            ['leads', 'vertical_detail', 'VARCHAR(120) NULL'],
            // The most recent logged action, copied onto the lead so the list
            // can show it without a per-row lookup. Derived from the activity
            // rows, which stay the record.
            ['leads', 'last_action', 'VARCHAR(40) NULL'],
            ['leads', 'last_action_at', 'VARCHAR(25) NULL'],
            // Which action an activity row records. The body already reads
            // well, but a column can be counted, filtered and re-derived from;
            // a sentence cannot.
            ['activities', 'action', 'VARCHAR(40) NULL'],
            // The filters this person last set on the leads list, so leaving
            // and coming back finds the list the way they left it. Per user
            // rather than per browser session: it should hold until they clear
            // it, not until they sign out.
            ['users', 'lead_filters', 'TEXT NULL'],
            // The addresses this person last sent test emails to, offered
            // again next time.
            ['users', 'test_emails', 'TEXT NULL'],
            // Replies. reply_at is the latest message from them, found in the
            // GoHighLevel conversation; reply_seen_at is when the owner opened
            // the lead after it. Newer reply than sighting = a new reply.
            ['leads', 'reply_at', 'VARCHAR(25) NULL'],
            ['leads', 'reply_seen_at', 'VARCHAR(25) NULL'],
            ['leads', 'reply_excerpt', 'TEXT NULL'],
            // The Google Business Profile picked when the lead was added.
            ['leads', 'address', 'VARCHAR(255) NULL'],
            ['leads', 'gbp_place_id', 'VARCHAR(190) NULL'],
            ['leads', 'gbp_url', 'VARCHAR(500) NULL'],
            ['leads', 'gbp_category', 'VARCHAR(120) NULL'],
            ['leads', 'gbp_rating', 'VARCHAR(10) NULL'],
            ['leads', 'gbp_reviews', 'INTEGER NULL'],
        ]);

        self::normaliseVerticals();
        self::backfillSentActions();
    }

    /**
     * Give leads already emailed or texted from Prospector their last action.
     *
     * Sends from inside the app used to write a timeline entry without setting
     * the lead's last action, so a lead Darren emailed from Prospector showed no
     * "Emailed" tag and would not count as contacted. New sends set it; this
     * catches up the ones made before, once, from the timeline they left.
     *
     * Leads::touch never moves a last action backwards, so a call logged since
     * an old email stays the one that shows.
     */
    private static function backfillSentActions(): void
    {
        if (Settings::get('sent_actions_backfilled') !== '') {
            return;
        }

        $sources = [
            'emailed' => "SELECT lead_id, MAX(created_at) AS at FROM activities
                          WHERE type = 'email' GROUP BY lead_id",
            'texted' => "SELECT lead_id, MAX(created_at) AS at FROM activities
                         WHERE type = 'note' AND body LIKE 'Texted:%' GROUP BY lead_id",
        ];

        foreach ($sources as $action => $sql) {
            foreach (Database::all($sql) as $row) {
                \Prospector\Leads::touch((int) $row['lead_id'], $action, (string) $row['at']);
            }
        }

        Settings::set('sent_actions_backfilled', Clock::now());
    }

    /**
     * Put existing leads under their loop's own vertical headings, once.
     *
     * New leads are filed on the way in, but a database that has been running
     * for months is full of the fifteen spellings this exists to collapse, and
     * the filter is built from what is actually stored. So the rows already
     * there get the same treatment — one pass, guarded by a flag, because
     * install() runs on every single request.
     *
     * Only the vertical moves. The original wording is kept in
     * vertical_detail, so nothing is lost and a bad rule can be seen for what
     * it did rather than having to be guessed at.
     *
     * Every step is idempotent, so a request that dies halfway through — before
     * the flag is written — leaves the rows it did reach already correct and
     * the next request finishes the rest. Running it again changes nothing.
     */
    private static function normaliseVerticals(): void
    {
        if (Settings::get('verticals_normalised') !== '') {
            return;
        }

        $rows = Database::all(
            "SELECT l.id, l.vertical, u.loop
             FROM leads l JOIN users u ON u.id = l.user_id
             WHERE l.vertical IS NOT NULL AND l.vertical <> ''"
        );

        foreach ($rows as $row) {
            $loop = (string) ($row['loop'] ?? '');

            if (!Verticals::manages($loop)) {
                continue;
            }

            $raw = (string) $row['vertical'];
            $canonical = Verticals::canonical($raw, $loop);

            if ($canonical === $raw) {
                continue;
            }

            Database::update('leads', [
                'vertical' => mb_substr($canonical, 0, 80),
                'vertical_detail' => mb_substr(Verticals::detail($raw, $canonical), 0, 120),
            ], ['id' => (int) $row['id']]);
        }

        Settings::set('verticals_normalised', Clock::now());
    }

    /**
     * Add columns that are missing, and leave the ones that are not alone.
     *
     * @param list<array{0: string, 1: string, 2: string}> $columns table, column, definition
     */
    /**
     * Is there anything to backfill?
     *
     * Checked rather than run unconditionally because install() runs on every
     * single request, and an UPDATE over the whole leads table on each one would
     * be a real cost for no gain. Once every row has a key this is a cheap
     * indexed-ish read that finds nothing.
     */
    private static function needsContactKeyBackfill(): bool
    {
        $row = Database::first(
            "SELECT id FROM leads
             WHERE contact_key = ''
               AND ((email IS NOT NULL AND email <> '')
                    OR (decision_maker IS NOT NULL AND decision_maker <> ''))
             LIMIT 1"
        );

        return $row !== null;
    }

    private static function addColumns(array $columns): void
    {
        foreach ($columns as [$table, $column, $definition]) {
            if (self::hasColumn($table, $column)) {
                continue;
            }

            try {
                Database::pdo()->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
            } catch (\PDOException $e) {
                // Lost a race with another request, which is fine.
                if (!str_contains($e->getMessage(), 'duplicate') && !str_contains($e->getMessage(), 'Duplicate')) {
                    throw $e;
                }
            }
        }
    }

    private static function hasColumn(string $table, string $column): bool
    {
        if (Database::driver() === 'mysql') {
            $row = Database::first(
                'SELECT COUNT(*) AS n FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c',
                ['t' => $table, 'c' => $column]
            );

            return (int) ($row['n'] ?? 0) > 0;
        }

        // PRAGMA takes no bound parameters, hence the identifier check rather
        // than a placeholder.
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
            throw new \InvalidArgumentException('Refusing to inspect a table with an unexpected name.');
        }

        foreach (Database::all("PRAGMA table_info({$table})") as $info) {
            if (($info['name'] ?? '') === $column) {
                return true;
            }
        }

        return false;
    }
}
