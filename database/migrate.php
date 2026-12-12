<?php
declare(strict_types=1);

/**
 * Idempotent upgrade script. Safe to run many times.
 *
 *   php database/migrate.php
 *
 * Brings an existing (older) database in line with database/schema.sql:
 *   - all tables use InnoDB (MyISAM silently ignores foreign keys)
 *   - users.role has exactly three roles: reporter, facilities_staff, field_technician
 *     (student / lecturer / staff become 'reporter'; admin becomes 'facilities_staff')
 *   - tickets.deleted_at exists
 *   - ticket_attachments uses media_type ('photo'|'video') + file_size
 *   - orphaned attachments are removed and the ON DELETE CASCADE foreign key is (re)created
 *   - auth_attempts table (login / reset throttling) exists
 *   - users.must_change_password exists (accounts created by Facilities Staff must set their own password)
 *   - ticket_attachments.stage exists ('report' | 'repair' after-photos from technicians)
 *   - ticket_history table (ticket timeline) exists
 *   - tickets.priority is Low / Medium / High only ('Critical' becomes 'High')
 *   - users.resolved_seen_at exists (PB-13 in-app "ticket resolved" notification)
 *   - tickets.status has no 'Assigned': validated tickets use 'In Review' (also in the ticket timeline)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../config/db.php';

function say(string $m): void { echo $m . PHP_EOL; }

function table_exists(PDO $pdo, string $t): bool
{
    $s = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t');
    $s->execute(['t' => $t]);
    return (bool) $s->fetchColumn();
}

function column(PDO $pdo, string $t, string $c): ?array
{
    $s = $pdo->prepare(
        'SELECT COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
    );
    $s->execute(['t' => $t, 'c' => $c]);
    $r = $s->fetch();
    return $r ?: null;
}

/** @return array<int,array{name:string,rule:string}> foreign keys of $t that point to $ref via $col */
function fks(PDO $pdo, string $t, string $col, string $ref): array
{
    $s = $pdo->prepare(
        'SELECT k.CONSTRAINT_NAME AS name, r.DELETE_RULE AS rule
         FROM information_schema.KEY_COLUMN_USAGE k
         JOIN information_schema.REFERENTIAL_CONSTRAINTS r
           ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
         WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = :t AND k.COLUMN_NAME = :c
           AND k.REFERENCED_TABLE_NAME = :ref'
    );
    $s->execute(['t' => $t, 'c' => $col, 'ref' => $ref]);
    return $s->fetchAll();
}

function ensure_fk(PDO $pdo, string $t, string $col, string $ref, string $name, string $rule): void
{
    $existing = fks($pdo, $t, $col, $ref);
    foreach ($existing as $fk) {
        if (strtoupper($fk['rule']) === $rule) {
            say("  ok: {$t}.{$col} -> {$ref} ON DELETE {$rule}");
            return;
        }
    }
    foreach ($existing as $fk) {
        $pdo->exec("ALTER TABLE `{$t}` DROP FOREIGN KEY `{$fk['name']}`");
        say("  dropped wrong foreign key {$fk['name']}");
    }
    $pdo->exec("ALTER TABLE `{$t}` ADD CONSTRAINT `{$name}` FOREIGN KEY (`{$col}`) REFERENCES `{$ref}`(`id`) ON DELETE {$rule}");
    say("  created: {$t}.{$col} -> {$ref} ON DELETE {$rule}");
}

try {
    foreach (['users', 'tickets', 'ticket_attachments'] as $t) {
        if (!table_exists($pdo, $t)) {
            say("Table `{$t}` is missing. Import database/schema.sql first.");
            exit(1);
        }
    }

    say('[1] Storage engine');
    foreach (['users', 'tickets', 'ticket_attachments'] as $t) {
        $engine = $pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$t}'")->fetchColumn();
        if (strtoupper((string) $engine) !== 'INNODB') {
            $pdo->exec("ALTER TABLE `{$t}` ENGINE=InnoDB");
            say("  converted {$t} from {$engine} to InnoDB");
        } else {
            say("  ok: {$t} is InnoDB");
        }
    }

    say('[2] users.role');
    $role = column($pdo, 'users', 'role');
    $targetEnum = "ENUM('reporter','facilities_staff','field_technician') NOT NULL DEFAULT 'reporter'";
    $currentType = $role ? (string) $role['COLUMN_TYPE'] : '';
    if ($role && $currentType !== "enum('reporter','facilities_staff','field_technician')") {
        // 1) temporary enum that accepts both the old and the new values
        $pdo->exec("ALTER TABLE users MODIFY role ENUM('student','lecturer','staff','admin','reporter','facilities_staff','field_technician') NOT NULL DEFAULT 'reporter'");
        // 2) move the accounts
        $toReporter = $pdo->exec("UPDATE users SET role = 'reporter' WHERE role IN ('student','lecturer','staff')");
        $toStaff = $pdo->exec("UPDATE users SET role = 'facilities_staff' WHERE role = 'admin'");
        // 3) final enum with the three roles only
        $pdo->exec("ALTER TABLE users MODIFY role {$targetEnum}");
        say("  roles set to reporter / facilities_staff / field_technician ({$toReporter} account(s) -> reporter, {$toStaff} admin -> facilities_staff)");
    } else {
        say('  ok');
    }

    say('[3] tickets.deleted_at');
    if (!column($pdo, 'tickets', 'deleted_at')) {
        $pdo->exec('ALTER TABLE tickets ADD COLUMN deleted_at DATETIME NULL DEFAULT NULL AFTER resolution_note');
        say('  added');
    } else {
        say('  ok');
    }

    say('[4] ticket_attachments columns');
    if (column($pdo, 'ticket_attachments', 'file_type') && !column($pdo, 'ticket_attachments', 'media_type')) {
        $pdo->exec("ALTER TABLE ticket_attachments CHANGE file_type media_type VARCHAR(10) NOT NULL");
        $pdo->exec("UPDATE ticket_attachments SET media_type = 'photo' WHERE media_type IN ('image', 'photo')");
        $pdo->exec("UPDATE ticket_attachments SET media_type = 'video' WHERE media_type NOT IN ('photo')");
        say('  renamed file_type -> media_type');
    }
    if (!column($pdo, 'ticket_attachments', 'media_type')) {
        $pdo->exec("ALTER TABLE ticket_attachments ADD COLUMN media_type VARCHAR(10) NOT NULL DEFAULT 'photo' AFTER ticket_id");
    }
    $pdo->exec("ALTER TABLE ticket_attachments MODIFY media_type ENUM('photo','video') NOT NULL");
    if (!column($pdo, 'ticket_attachments', 'file_size')) {
        $pdo->exec('ALTER TABLE ticket_attachments ADD COLUMN file_size INT UNSIGNED NOT NULL DEFAULT 0');
        say('  added file_size');
    }
    if (!column($pdo, 'ticket_attachments', 'original_name')) {
        $pdo->exec("ALTER TABLE ticket_attachments ADD COLUMN original_name VARCHAR(255) NOT NULL DEFAULT ''");
        say('  added original_name');
    }
    say('  ok');

    say('[5] Foreign keys (ON DELETE CASCADE for attachments)');
    // Foreign keys need identical column types on both sides.
    $idType = column($pdo, 'tickets', 'id')['COLUMN_TYPE'] ?? 'int unsigned';
    $attType = column($pdo, 'ticket_attachments', 'ticket_id')['COLUMN_TYPE'] ?? '';
    if ($attType !== $idType) {
        $pdo->exec("ALTER TABLE ticket_attachments MODIFY ticket_id {$idType} NOT NULL");
        say("  aligned ticket_attachments.ticket_id to {$idType}");
    }
    $orphans = $pdo->exec('DELETE a FROM ticket_attachments a LEFT JOIN tickets t ON t.id = a.ticket_id WHERE t.id IS NULL');
    say('  removed orphaned attachment rows: ' . (int) $orphans);
    ensure_fk($pdo, 'ticket_attachments', 'ticket_id', 'tickets', 'fk_attachments_ticket', 'CASCADE');

    $userIdType = column($pdo, 'users', 'id')['COLUMN_TYPE'] ?? 'int unsigned';
    foreach (['reporter_id' => 'NOT NULL', 'assigned_to' => 'NULL'] as $c => $nullSql) {
        $ct = column($pdo, 'tickets', $c)['COLUMN_TYPE'] ?? '';
        if ($ct !== $userIdType) {
            $pdo->exec("ALTER TABLE tickets MODIFY {$c} {$userIdType} {$nullSql}");
        }
    }
    $pdo->exec('DELETE t FROM tickets t LEFT JOIN users u ON u.id = t.reporter_id WHERE u.id IS NULL');
    $pdo->exec('UPDATE tickets t LEFT JOIN users u ON u.id = t.assigned_to SET t.assigned_to = NULL WHERE t.assigned_to IS NOT NULL AND u.id IS NULL');
    ensure_fk($pdo, 'tickets', 'reporter_id', 'users', 'fk_tickets_reporter', 'CASCADE');
    ensure_fk($pdo, 'tickets', 'assigned_to', 'users', 'fk_tickets_pic', 'SET NULL');

    say('[6] auth_attempts');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS auth_attempts (
           id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
           action VARCHAR(30) NOT NULL,
           identifier VARCHAR(190) NOT NULL,
           ip VARCHAR(45) NOT NULL,
           created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
           INDEX idx_attempts_lookup (action, identifier, ip, created_at)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    say('  ok');

    say('[7] users.must_change_password');
    if (!column($pdo, 'users', 'must_change_password')) {
        $pdo->exec('ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0 AFTER avatar_path');
        say('  added');
    } else {
        say('  ok');
    }

    say('[8] ticket_attachments.stage (repair photos)');
    if (!column($pdo, 'ticket_attachments', 'stage')) {
        $pdo->exec("ALTER TABLE ticket_attachments ADD COLUMN stage ENUM('report','repair') NOT NULL DEFAULT 'report' AFTER file_size");
        say('  added');
    } else {
        say('  ok');
    }

    say('[9] ticket_history (timeline)');
    $ticketIdType = column($pdo, 'tickets', 'id')['COLUMN_TYPE'] ?? 'int unsigned';
    $userIdType2 = column($pdo, 'users', 'id')['COLUMN_TYPE'] ?? 'int unsigned';
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS ticket_history (
           id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
           ticket_id {$ticketIdType} NOT NULL,
           user_id {$userIdType2} NULL,
           event VARCHAR(30) NOT NULL,
           old_value VARCHAR(255) NULL,
           new_value VARCHAR(255) NULL,
           note TEXT NULL,
           created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
           INDEX idx_history_ticket (ticket_id, id),
           CONSTRAINT fk_history_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
           CONSTRAINT fk_history_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    say('  ok');

    say('[10] tickets.priority (Low / Medium / High)');
    $prio = column($pdo, 'tickets', 'priority');
    if ($prio && str_contains((string) $prio['COLUMN_TYPE'], "'Critical'")) {
        $moved = $pdo->exec("UPDATE tickets SET priority = 'High' WHERE priority = 'Critical'");
        $pdo->exec("ALTER TABLE tickets MODIFY priority ENUM('Low','Medium','High') NULL");
        say("  removed 'Critical' ({$moved} ticket(s) changed to High)");
    } else {
        say('  ok');
    }

    say('[11] users.resolved_seen_at (in-app notification)');
    if (!column($pdo, 'users', 'resolved_seen_at')) {
        $pdo->exec('ALTER TABLE users ADD COLUMN resolved_seen_at DATETIME NULL DEFAULT NULL AFTER must_change_password');
        say('  added');
    } else {
        say('  ok');
    }

    say('[12] tickets.status (Assigned -> In Review)');
    $statusCol = column($pdo, 'tickets', 'status');
    if ($statusCol && str_contains((string) $statusCol['COLUMN_TYPE'], "'Assigned'")) {
        $moved = $pdo->exec("UPDATE tickets SET status = 'In Review' WHERE status = 'Assigned'");
        // Keep the timeline readable with the new name.
        $pdo->exec("UPDATE ticket_history SET new_value = 'In Review' WHERE event = 'status' AND new_value = 'Assigned'");
        $pdo->exec("UPDATE ticket_history SET old_value = 'In Review' WHERE event = 'status' AND old_value = 'Assigned'");
        $pdo->exec("ALTER TABLE tickets MODIFY status ENUM('Open','In Review','Invalid','In Progress','Resolved','Closed') NOT NULL DEFAULT 'Open'");
        say("  replaced 'Assigned' with 'In Review' ({$moved} ticket(s) changed)");
    } else {
        say('  ok');
    }

    say('Migration finished.');
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}