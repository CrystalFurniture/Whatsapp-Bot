<?php
declare(strict_types=1);

/**
 * The bot's own state in one local SQLite file (data/bot.sqlite): messages received, replies to send,
 * registered numbers. Nothing here touches the ERP database.
 * Needs the pdo_sqlite extension (started with -d extension=pdo_sqlite; php.ini is not changed).
 */
final class BotStore
{
    private PDO $pdo;

    public function __construct(string $file)
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('pdo_sqlite is not loaded: start PHP with -d extension=pdo_sqlite');
        }
        if ($file !== ':memory:' && !is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        $this->pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS inbound (
                wamid        TEXT PRIMARY KEY,           -- Meta message id: a repeated delivery is stored once
                phone        TEXT NOT NULL,
                name         TEXT,
                type         TEXT,
                body         TEXT,
                wa_timestamp INTEGER,
                received_at  INTEGER NOT NULL,
                status       TEXT NOT NULL DEFAULT 'pending',
                reply_kind   TEXT,
                processed_at INTEGER,
                duration_ms  INTEGER,
                error        TEXT
            );
            CREATE INDEX IF NOT EXISTS inbound_status ON inbound (status, received_at);
            CREATE INDEX IF NOT EXISTS inbound_phone  ON inbound (phone, received_at);

            CREATE TABLE IF NOT EXISTS outbound (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                inbound_wamid   TEXT,
                phone           TEXT NOT NULL,
                kind            TEXT,
                body            TEXT NOT NULL,
                status          TEXT NOT NULL DEFAULT 'pending',
                attempts        INTEGER NOT NULL DEFAULT 0,
                next_attempt_at INTEGER NOT NULL,
                wamid           TEXT,
                error           TEXT,
                created_at      INTEGER NOT NULL,
                updated_at      INTEGER NOT NULL,
                buttons         TEXT                     -- JSON reply buttons; NULL = plain text
            );
            CREATE INDEX IF NOT EXISTS outbound_due ON outbound (status, next_attempt_at);
            CREATE INDEX IF NOT EXISTS outbound_wamid ON outbound (wamid);
            CREATE INDEX IF NOT EXISTS outbound_phone ON outbound (phone, kind, created_at);

            CREATE TABLE IF NOT EXISTS senders (
                phone      TEXT PRIMARY KEY,             -- digits with country code, e.g. 919876543210
                name       TEXT NOT NULL,
                kind       TEXT NOT NULL,                -- dealer | employee
                active     INTEGER NOT NULL DEFAULT 1,
                note       TEXT,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            );
        SQL);
        // Files made before reply buttons existed.
        $cols = array_column($this->pdo->query('PRAGMA table_info(outbound)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('buttons', $cols, true)) {
            $this->pdo->exec('ALTER TABLE outbound ADD COLUMN buttons TEXT');
        }
    }

    // ---- inbound ----

    /** @return bool true when new, false when this message id was already stored (duplicate delivery) */
    public function addInbound(array $m, int $now): bool
    {
        $st = $this->pdo->prepare('INSERT OR IGNORE INTO inbound (wamid, phone, name, type, body, wa_timestamp, received_at)
                                   VALUES (?, ?, ?, ?, ?, ?, ?)');
        $st->execute([$m['wamid'], $m['phone'], $m['name'], $m['type'], $m['body'], $m['timestamp'], $now]);
        return $st->rowCount() === 1;
    }

    public function pendingInbound(int $limit = 20): array
    {
        $st = $this->pdo->prepare("SELECT * FROM inbound WHERE status = 'pending' ORDER BY received_at, rowid LIMIT ?");
        $st->execute([$limit]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function finishInbound(string $wamid, string $status, ?string $replyKind, int $durationMs, ?string $error, int $now): void
    {
        $this->pdo->prepare('UPDATE inbound SET status = ?, reply_kind = ?, duration_ms = ?, error = ?, processed_at = ? WHERE wamid = ?')
            ->execute([$status, $replyKind, $durationMs, $error, $now, $wamid]);
    }

    public function countInboundSince(string $phone, int $since): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM inbound WHERE phone = ? AND received_at >= ?');
        $st->execute([$phone, $since]);
        return (int) $st->fetchColumn();
    }

    public function getInbound(string $wamid): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM inbound WHERE wamid = ?');
        $st->execute([$wamid]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    // ---- outbound ----

    public function queueOutbound(?string $inboundWamid, string $phone, string $kind, string $body, int $now, array $buttons = []): int
    {
        $this->pdo->prepare('INSERT INTO outbound (inbound_wamid, phone, kind, body, next_attempt_at, created_at, updated_at, buttons)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$inboundWamid, $phone, $kind, $body, $now, $now, $now,
                $buttons ? json_encode($buttons, JSON_UNESCAPED_UNICODE) : null]);
        return (int) $this->pdo->lastInsertId();
    }

    public function dueOutbound(int $now, int $limit = 20): array
    {
        $st = $this->pdo->prepare("SELECT * FROM outbound WHERE status IN ('pending', 'retry') AND next_attempt_at <= ? ORDER BY id LIMIT ?");
        $st->execute([$now, $limit]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function markOutbound(int $id, string $status, int $attempts, int $nextAttemptAt, ?string $wamid, ?string $error, int $now): void
    {
        $this->pdo->prepare('UPDATE outbound SET status = ?, attempts = ?, next_attempt_at = ?, wamid = ?, error = ?, updated_at = ? WHERE id = ?')
            ->execute([$status, $attempts, $nextAttemptAt, $wamid, $error, $now, $id]);
    }

    /** Delivery status from Meta. Only moves forward (sent -> delivered -> read); "failed" always wins. */
    public function applyStatus(string $wamid, string $status, ?string $error, int $now): void
    {
        $rank = ['sent' => 1, 'delivered' => 2, 'read' => 3];
        if ($status === 'failed') {
            $this->pdo->prepare("UPDATE outbound SET status = 'failed', error = ?, updated_at = ? WHERE wamid = ?")
                ->execute([$error, $now, $wamid]);
            return;
        }
        if (!isset($rank[$status])) {
            return;
        }
        $lower = array_keys(array_filter($rank, fn($r) => $r < $rank[$status]));
        if (!$lower) {
            return;   // "sent" is already recorded when Meta accepts the message
        }
        $in = implode(',', array_fill(0, count($lower), '?'));
        $this->pdo->prepare("UPDATE outbound SET status = ?, updated_at = ? WHERE wamid = ? AND status IN ($in)")
            ->execute(array_merge([$status, $now, $wamid], $lower));
    }

    public function repliedRecently(string $phone, string $kind, int $since): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM outbound WHERE phone = ? AND kind = ? AND created_at >= ? LIMIT 1');
        $st->execute([$phone, $kind, $since]);
        return (bool) $st->fetchColumn();
    }

    public function recentOutbound(int $limit = 10): array
    {
        $st = $this->pdo->prepare('SELECT * FROM outbound ORDER BY id DESC LIMIT ?');
        $st->execute([$limit]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---- registered numbers ----

    public function sender(string $phone): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM senders WHERE phone = ?');
        $st->execute([$phone]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function saveSender(string $phone, string $name, string $kind, bool $active, ?string $note, int $now): void
    {
        $this->pdo->prepare('INSERT INTO senders (phone, name, kind, active, note, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)
                             ON CONFLICT(phone) DO UPDATE SET name = excluded.name, kind = excluded.kind, active = excluded.active,
                                                             note = excluded.note, updated_at = excluded.updated_at')
            ->execute([$phone, $name, $kind, $active ? 1 : 0, $note, $now, $now]);
    }

    public function setSenderActive(string $phone, bool $active, int $now): bool
    {
        $st = $this->pdo->prepare('UPDATE senders SET active = ?, updated_at = ? WHERE phone = ?');
        $st->execute([$active ? 1 : 0, $now, $phone]);
        return $st->rowCount() === 1;
    }

    public function senders(): array
    {
        return $this->pdo->query('SELECT * FROM senders ORDER BY kind, name')->fetchAll(PDO::FETCH_ASSOC);
    }
}
