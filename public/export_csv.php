<?php
declare(strict_types=1);

/*
 * CSV export of the Facilities Console list (Product Backlog PB-12).
 *
 *   GET /export_csv.php?q=&building=&status=&priority=&category=&from=&to=
 *
 * Uses exactly the same filters as the console (includes/tickets.php), but exports every
 * matching ticket (all pages). Facilities Staff only.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

$user = require_login($pdo);
if (!is_console_role((string) ($user['role'] ?? ''))) {
    header('Location: index.php');
    exit;
}

$filters = console_filters_from_request($_GET);
[$filterSql, $filterParams] = console_filters_sql($filters);

$stmt = $pdo->prepare(
    'SELECT t.ticket_code, t.title, t.location, t.category, t.priority, t.status,
            t.created_at, t.updated_at, t.deleted_at, t.resolution_note,
            u_rep.full_name AS reporter_name,
            u_pic.full_name AS pic_name
     FROM tickets t
     JOIN users u_rep ON u_rep.id = t.reporter_id
     LEFT JOIN users u_pic ON u_pic.id = t.assigned_to
     WHERE 1=1' . $filterSql . '
     ORDER BY t.created_at DESC, t.id DESC'
);
$stmt->execute($filterParams);

/** Stops spreadsheet apps from running a cell as a formula (CSV injection). */
$cell = static function ($value): string {
    $text = (string) ($value ?? '');
    if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        $text = "'" . $text;
    }
    return $text;
};

$filename = 'campusops_tickets_' . date('Ymd_His') . '.csv';

// Excel-friendly format: UTF-16LE with BOM and TAB separators. Excel opens it with every value
// in its own column whatever the regional list separator is (comma or semicolon, e.g. Indonesia),
// and keeps accented characters intact.
header('Content-Type: text/csv; charset=UTF-16LE');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store');

$buffer = fopen('php://temp', 'w+');

fputcsv($buffer, [
    'Ticket ID', 'Title', 'Building / Location', 'Category', 'Priority', 'Assigned PIC',
    'Status', 'Reporter', 'Submitted', 'Last Updated', 'Resolution Note',
], "\t", '"', '\\');

while ($row = $stmt->fetch()) {
    $isDeleted = !empty($row['deleted_at']);
    fputcsv($buffer, [
        $cell($row['ticket_code']),
        $cell($isDeleted ? '(deleted by reporter)' : $row['title']),
        $cell($row['location']),
        $cell($row['category']),
        $cell($row['priority'] ?? ''),
        $cell($row['pic_name'] ?? ''),
        $cell($isDeleted ? 'Deleted by Reporter' : $row['status']),
        $cell($row['reporter_name']),
        $cell($row['created_at']),
        $cell($row['updated_at']),
        $cell($isDeleted ? '' : ($row['resolution_note'] ?? '')),
    ], "\t", '"', '\\');
}

rewind($buffer);
$csv = (string) stream_get_contents($buffer);
fclose($buffer);

echo "\xFF\xFE"; // UTF-16LE byte order mark
echo mb_convert_encoding($csv, 'UTF-16LE', 'UTF-8');
exit;
