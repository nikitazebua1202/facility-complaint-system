<?php
declare(strict_types=1);

/*
 * Ticket helpers shared by several pages:
 *   - ticket timeline (ticket_history)
 *   - photo upload validation (reporter evidence / technician repair photos)
 *   - Facilities Console filters (list, pagination)
 * Loaded automatically by includes/auth.php.
 */

// ---------------------------------------------------------------- timeline

/** Records one timeline event. Never breaks the page if the table is missing (run database/migrate.php). */
function log_ticket_event(
    PDO $pdo,
    int $ticketId,
    ?int $userId,
    string $event,
    ?string $oldValue = null,
    ?string $newValue = null,
    ?string $note = null
): void {
    try {
        $pdo->prepare(
            'INSERT INTO ticket_history (ticket_id, user_id, event, old_value, new_value, note)
             VALUES (:t, :u, :e, :o, :n, :note)'
        )->execute([
            't'    => $ticketId,
            'u'    => $userId,
            'e'    => $event,
            'o'    => $oldValue !== null ? mb_substr($oldValue, 0, 255) : null,
            'n'    => $newValue !== null ? mb_substr($newValue, 0, 255) : null,
            'note' => $note,
        ]);
    } catch (PDOException $e) {
        error_log('[CampusOps] ticket history not saved (run database/migrate.php): ' . $e->getMessage());
    }
}

/**
 * Compares a ticket before/after an update and logs every field that changed.
 * Both rows must come from the same SELECT (with pic_name).
 */
function log_ticket_changes(PDO $pdo, array $before, array $after, int $userId): void
{
    $ticketId = (int) $after['id'];

    $oldValid = $before['is_valid_report'];
    $newValid = $after['is_valid_report'];
    if ($oldValid === null && $newValid !== null) {
        log_ticket_event($pdo, $ticketId, $userId, 'reviewed', null, (int) $newValid === 1 ? 'Valid' : 'Invalid');
    }

    if ((string) $before['status'] !== (string) $after['status']) {
        log_ticket_event($pdo, $ticketId, $userId, 'status', (string) $before['status'], (string) $after['status']);
    }

    if ((string) ($before['priority'] ?? '') !== (string) ($after['priority'] ?? '') && !empty($after['priority'])) {
        log_ticket_event($pdo, $ticketId, $userId, 'priority', $before['priority'] ?: null, (string) $after['priority']);
    }

    if ((string) ($before['assigned_to'] ?? '') !== (string) ($after['assigned_to'] ?? '') && !empty($after['assigned_to'])) {
        log_ticket_event($pdo, $ticketId, $userId, 'pic', $before['pic_name'] ?: null, (string) ($after['pic_name'] ?? ''));
    }

    if ((string) ($before['resolution_note'] ?? '') !== (string) ($after['resolution_note'] ?? '') && !empty($after['resolution_note'])) {
        log_ticket_event($pdo, $ticketId, $userId, 'note', null, null, (string) $after['resolution_note']);
    }
}

/**
 * Timeline entries for one ticket, oldest first, each with a readable 'text'.
 * Tickets created before the timeline existed get a synthetic "submitted" entry.
 */
function ticket_timeline(PDO $pdo, array $ticket): array
{
    try {
        $stmt = $pdo->prepare(
            'SELECT h.*, u.full_name, u.role
             FROM ticket_history h
             LEFT JOIN users u ON u.id = h.user_id
             WHERE h.ticket_id = :t
             ORDER BY h.created_at ASC, h.id ASC'
        );
        $stmt->execute(['t' => (int) $ticket['id']]);
        $rows = $stmt->fetchAll();
    } catch (PDOException $e) {
        $rows = [];
    }

    $hasCreated = false;
    foreach ($rows as $r) {
        if ($r['event'] === 'created') {
            $hasCreated = true;
            break;
        }
    }
    if (!$hasCreated) {
        array_unshift($rows, [
            'event'      => 'created',
            'old_value'  => null,
            'new_value'  => null,
            'note'       => null,
            'created_at' => $ticket['created_at'],
            'full_name'  => $ticket['reporter_name'] ?? null,
            'role'       => null,
        ]);
    }

    $out = [];
    foreach ($rows as $r) {
        $old = (string) ($r['old_value'] ?? '');
        $new = (string) ($r['new_value'] ?? '');
        switch ($r['event']) {
            case 'created':
                $text = 'Report submitted';
                break;
            case 'reviewed':
                $text = 'Reviewed as ' . $new;
                break;
            case 'status':
                $text = 'Status changed: ' . $old . ' → ' . $new;
                break;
            case 'priority':
                $text = $old === '' ? 'Priority set to ' . $new : 'Priority changed: ' . $old . ' → ' . $new;
                break;
            case 'pic':
                $text = $old === '' ? 'Assigned to ' . $new : 'Reassigned: ' . $old . ' → ' . $new;
                break;
            case 'note':
                $text = 'Notes updated';
                break;
            case 'repair_photos':
                $text = 'Uploaded ' . $new . ' repair photo' . ($new === '1' ? '' : 's');
                break;
            case 'deleted':
                $text = 'Report deleted by reporter';
                break;
            default:
                $text = ucfirst((string) $r['event']);
        }

        $who = $r['full_name'] !== null ? (string) $r['full_name'] : 'Former user';
        if (!empty($r['role'])) {
            $who .= ' (' . role_label((string) $r['role']) . ')';
        }

        $out[] = [
            'event' => (string) $r['event'],
            'text'  => $text,
            'note'  => $r['note'] !== null ? (string) $r['note'] : null,
            'who'   => $who,
            'at'    => (string) $r['created_at'],
        ];
    }
    return $out;
}

// ---------------------------------------------------------------- uploads

/** Allowed photo types (same as the report form). */
const PHOTO_MIMES = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
    'image/gif'  => 'gif',
];

/**
 * Validates a multi-file photo input (e.g. name="repair_photos[]").
 * Returns [list of valid files, list of error messages]. Max 8 MB per photo.
 */
function validate_photo_uploads(string $field): array
{
    $valid = [];
    $errors = [];
    if (!isset($_FILES[$field]) || !is_array($_FILES[$field]['name'] ?? null)) {
        return [$valid, $errors];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $count = count($_FILES[$field]['name']);
    for ($i = 0; $i < $count; $i++) {
        $err = (int) ($_FILES[$field]['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $orig = (string) ($_FILES[$field]['name'][$i] ?? 'photo');
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            $errors[] = 'A photo is larger than the server upload limit (' . ini_get('upload_max_filesize') . ').';
            continue;
        }
        if ($err !== UPLOAD_ERR_OK) {
            $errors[] = 'One of the photos failed to upload. Please try again.';
            continue;
        }
        $tmp = (string) ($_FILES[$field]['tmp_name'][$i] ?? '');
        $size = (int) ($_FILES[$field]['size'][$i] ?? 0);
        if ($size > 8 * 1024 * 1024) {
            $errors[] = 'Each photo must be 8 MB or smaller (' . $orig . ').';
            continue;
        }
        $mime = $finfo->file($tmp);
        if (!is_string($mime) || !isset(PHOTO_MIMES[$mime])) {
            $errors[] = 'Only JPG, PNG, WEBP, or GIF images are allowed (' . $orig . ').';
            continue;
        }
        $valid[] = ['tmp_name' => $tmp, 'orig_name' => $orig, 'ext' => PHOTO_MIMES[$mime], 'size' => $size];
    }
    return [$valid, $errors];
}

// ---------------------------------------------------------------- Facilities Console filters

/** Ticket priorities (single source of truth for filters and validation). */
const TICKET_PRIORITIES = ['Low', 'Medium', 'High'];

/**
 * Reads the console filters from the query string:
 * keyword (Ticket ID or building/room), building, status, priority, category and date range.
 * Shared by the Facilities Console list and the CSV export (PB-10, PB-12).
 */
function console_filters_from_request(array $src): array
{
    $statuses = ['Open', 'In Review', 'Invalid', 'In Progress', 'Resolved', 'Closed'];
    $isDate = static fn (string $d): bool => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;

    $status = trim((string) ($src['status'] ?? ''));
    $priority = trim((string) ($src['priority'] ?? ''));
    $category = trim((string) ($src['category'] ?? ''));
    $from = trim((string) ($src['from'] ?? ''));
    $to = trim((string) ($src['to'] ?? ''));

    return [
        'q'        => mb_substr(trim((string) ($src['q'] ?? '')), 0, 100),
        'building' => trim((string) ($src['building'] ?? '')),
        'status'   => in_array($status, $statuses, true) ? $status : '',
        'priority' => in_array($priority, TICKET_PRIORITIES, true) ? $priority : '',
        'category' => in_array($category, ticket_categories(), true) ? $category : '',
        'from'     => $isDate($from) ? $from : '',
        'to'       => $isDate($to) ? $to : '',
    ];
}

/** SQL fragment (starting with " AND ...") and params for the console filters, on alias t. */
function console_filters_sql(array $f): array
{
    $sql = '';
    $params = [];
    if (($f['q'] ?? '') !== '') {
        // Keyword search by Ticket ID or Building/Room (PB-10)
        $sql .= ' AND (t.ticket_code LIKE :q_code OR t.location LIKE :q_location)';
        $params['q_code'] = '%' . $f['q'] . '%';
        $params['q_location'] = '%' . $f['q'] . '%';
    }
    if ($f['building'] !== '') {
        $sql .= ' AND t.location LIKE :building';
        $params['building'] = '%' . $f['building'] . '%';
    }
    if ($f['status'] !== '') {
        $sql .= ' AND t.status = :status';
        $params['status'] = $f['status'];
    }
    if (($f['priority'] ?? '') !== '') {
        $sql .= ' AND t.priority = :priority';
        $params['priority'] = $f['priority'];
    }
    if (($f['category'] ?? '') !== '') {
        $sql .= ' AND t.category = :category';
        $params['category'] = $f['category'];
    }
    if ($f['from'] !== '') {
        $sql .= ' AND t.created_at >= :date_from';
        $params['date_from'] = $f['from'] . ' 00:00:00';
    }
    if ($f['to'] !== '') {
        $sql .= ' AND t.created_at < DATE_ADD(:date_to, INTERVAL 1 DAY)';
        $params['date_to'] = $f['to'];
    }
    return [$sql, $params];
}

// ---------------------------------------------------------------- in-app notification (PB-13)

/**
 * The reporter's tickets that became Resolved after the reporter last dismissed the notification.
 * Uses the ticket timeline (status -> Resolved). Returns [] if the database is not migrated yet.
 *
 * @return array<int, array{id:int|string, ticket_code:string, title:string, resolved_at:string}>
 */
function newly_resolved_tickets(PDO $pdo, int $reporterId): array
{
    try {
        $seenStmt = $pdo->prepare('SELECT resolved_seen_at FROM users WHERE id = :id');
        $seenStmt->execute(['id' => $reporterId]);
        $seenAt = $seenStmt->fetchColumn();
        $seenAt = ($seenAt === false || $seenAt === null) ? null : (string) $seenAt;

        $sql = "SELECT t.id, t.ticket_code, t.title, MAX(h.created_at) AS resolved_at
                FROM tickets t
                JOIN ticket_history h ON h.ticket_id = t.id AND h.event = 'status' AND h.new_value = 'Resolved'
                WHERE t.reporter_id = :uid AND t.deleted_at IS NULL
                GROUP BY t.id, t.ticket_code, t.title";
        $params = ['uid' => $reporterId];
        if ($seenAt !== null) {
            $sql .= ' HAVING MAX(h.created_at) > :seen';
            $params['seen'] = $seenAt;
        }
        $sql .= ' ORDER BY resolved_at DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        error_log('[CampusOps] resolved notification unavailable (run database/migrate.php): ' . $e->getMessage());
        return [];
    }
}

/** Hides the current "ticket resolved" notification for this reporter (PB-13). */
function dismiss_resolved_notification(PDO $pdo, int $reporterId): void
{
    try {
        $pdo->prepare('UPDATE users SET resolved_seen_at = NOW() WHERE id = :id')->execute(['id' => $reporterId]);
    } catch (PDOException $e) {
        error_log('[CampusOps] could not dismiss resolved notification: ' . $e->getMessage());
    }
}


// ---------------------------------------------------------------- display helpers

/** Formats a ticket timestamp for lists, e.g. "12 Dec 2026, 14:05" (PB-04). */
function format_ticket_date(?string $value): string
{
    if ($value === null || $value === '') {
        return '-';
    }
    $ts = strtotime($value);
    return $ts === false ? '-' : date('d M Y, H:i', $ts);
}