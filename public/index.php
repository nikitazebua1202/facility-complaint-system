<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$user = require_login($pdo);
$currentUserId = (int) $user['id'];
$role = (string) ($user['role'] ?? 'reporter');

$defaultViewByRole = [
    'reporter'         => 'my',
    'facilities_staff' => 'console',
    'field_technician' => 'tech',
];

// Views each role may open. The first entry is the default landing view.
// Facilities Staff can also open the Technician view (read-only monitoring of all technicians' tasks).
$allowedViewsByRole = [
    'facilities_staff' => ['console', 'tech'],
];
$defaultView = $defaultViewByRole[$role] ?? 'my';
$allowedViews = $allowedViewsByRole[$role] ?? [$defaultView];
$requestedView = trim((string) ($_GET['view'] ?? ($_POST['view'] ?? '')));

if ($requestedView !== '' && !in_array($requestedView, $allowedViews, true)) {
    header('Location: index.php');
    exit;
}

$viewTab = $requestedView !== '' ? $requestedView : $defaultView;
$isReporter = ($viewTab === 'my');
$isFacilities = ($viewTab === 'console');
$isTechnician = ($viewTab === 'tech');
// Facilities Staff looking at the Technician view: sees every technician's tasks, cannot resolve them.
$isTechMonitor = ($isTechnician && is_console_role($role));

// Console filters (keyword, building, status, priority, category, submission date)
$consoleFilters = console_filters_from_request($_GET);
$qFilter = $consoleFilters['q'];
$buildingFilter = $consoleFilters['building'];
$statusFilter = $consoleFilters['status'];
$priorityFilter = $consoleFilters['priority'];
$categoryFilter = $consoleFilters['category'];
$fromFilter = $consoleFilters['from'];
$toFilter = $consoleFilters['to'];
const CONSOLE_PAGE_SIZE = 15;
$page = isset($_GET['page']) && ctype_digit((string) $_GET['page']) ? max(1, (int) $_GET['page']) : 1;
$techFilter = isset($_GET['tech']) && ctype_digit((string) $_GET['tech']) ? (int) $_GET['tech'] : 0;
$selectedId = isset($_GET['ticket_id']) ? (int) $_GET['ticket_id'] : 0;
$showFilterBar = isset($_GET['filter']) && $_GET['filter'] === '1';

$allStatuses = ['Open', 'In Review', 'Invalid', 'In Progress', 'Resolved', 'Closed'];
$allCategories = ticket_categories();

$techStmt = $pdo->query("SELECT id, full_name FROM users WHERE role = 'field_technician' ORDER BY full_name ASC");
$technicians = $techStmt->fetchAll();

$panelErrors = [];
$panelSuccess = '';

// PB-13: reporter dismisses the "ticket resolved" notification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['dismiss_resolved']) && $isReporter) {
    dismiss_resolved_notification($pdo, $currentUserId);
    header('Location: index.php');
    exit;
}

// Reporter soft-delete (allowed while the ticket is still Open or In Review)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_my_ticket'])) {
    if (!$isReporter) {
        $panelErrors[] = 'Only the reporter can delete their own request.';
    } else {
        $delTicketId = (int) ($_POST['ticket_id'] ?? 0);
        if ($delTicketId <= 0) {
            $panelErrors[] = 'Invalid request selected.';
        } else {
            $chkStmt = $pdo->prepare(
                'SELECT id, reporter_id, is_valid_report, status, deleted_at
                 FROM tickets
                 WHERE id = :id AND reporter_id = :uid
                 LIMIT 1'
            );
            $chkStmt->execute([
                'id'  => $delTicketId,
                'uid' => $currentUserId,
            ]);
            $targetTicket = $chkStmt->fetch();

            if (!$targetTicket) {
                $panelErrors[] = 'Request not found.';
            } elseif (!empty($targetTicket['deleted_at'])) {
                $panelErrors[] = 'This report has already been deleted.';
            } elseif (!ticket_is_deletable($targetTicket)) {
                $panelErrors[] = 'Only reports with status Open or In Review can be deleted.';
            } else {
                $delStmt = $pdo->prepare('UPDATE tickets SET deleted_at = NOW() WHERE id = :id AND reporter_id = :uid');
                $delStmt->execute([
                    'id'  => $delTicketId,
                    'uid' => $currentUserId,
                ]);
                $panelSuccess = 'Report deleted. It remains visible on your list as cancelled.';
            }
        }
    }
}

// Facilities Console stats (exclude soft-deleted reports from active counters)
$consoleStats = ['total_tickets' => 0, 'open_tickets' => 0, 'active_tickets' => 0, 'resolved_tickets' => 0, 'closed_tickets' => 0, 'high_priority_tickets' => 0];
if ($isFacilities) {
    $consoleStatsStmt = $pdo->query(
        "SELECT
            COUNT(*) AS total_tickets,
            SUM(CASE WHEN deleted_at IS NULL AND status = 'Open' THEN 1 ELSE 0 END) AS open_tickets,
            SUM(CASE WHEN deleted_at IS NULL AND status IN ('In Review', 'In Progress') THEN 1 ELSE 0 END) AS active_tickets,
            SUM(CASE WHEN deleted_at IS NULL AND status = 'Resolved' THEN 1 ELSE 0 END) AS resolved_tickets,
            SUM(CASE WHEN deleted_at IS NULL AND status = 'Closed' THEN 1 ELSE 0 END) AS closed_tickets,
            SUM(CASE WHEN deleted_at IS NULL AND priority = 'High' AND status NOT IN ('Resolved', 'Closed', 'Invalid') THEN 1 ELSE 0 END) AS high_priority_tickets
         FROM tickets"
    );
    $consoleStats = $consoleStatsStmt->fetch() ?: $consoleStats;
}

// PB-13: tickets resolved since the reporter last dismissed the notification
$resolvedNotice = $isReporter ? newly_resolved_tickets($pdo, $currentUserId) : [];

// Reporter (My Requests) stats (exclude deleted from active/resolved counts)
$myStats = ['total_my' => 0, 'active_my' => 0, 'resolved_my' => 0, 'awaiting_my' => 0];
if ($isReporter) {
    $myStatsStmt = $pdo->prepare(
        "SELECT
            COUNT(*) AS total_my,
            SUM(CASE WHEN deleted_at IS NULL AND status IN ('Open', 'In Review', 'In Progress') THEN 1 ELSE 0 END) AS active_my,
            SUM(CASE WHEN deleted_at IS NULL AND status IN ('Resolved', 'Closed') THEN 1 ELSE 0 END) AS resolved_my,
            SUM(CASE WHEN deleted_at IS NULL AND status = 'Open' THEN 1 ELSE 0 END) AS awaiting_my
         FROM tickets
         WHERE reporter_id = :uid"
    );
    $myStatsStmt->execute(['uid' => $currentUserId]);
    $myStats = $myStatsStmt->fetch() ?: $myStats;
}

// Technician stats
$techStats = ['assigned_count' => 0, 'in_progress_count' => 0, 'high_prio_count' => 0];
if ($isTechnician) {
    $techStatsSql = "SELECT
            COUNT(*) AS assigned_count,
            SUM(CASE WHEN status = 'In Progress' THEN 1 ELSE 0 END) AS in_progress_count,
            SUM(CASE WHEN priority = 'High' AND status NOT IN ('Resolved', 'Closed', 'Invalid') THEN 1 ELSE 0 END) AS high_prio_count
         FROM tickets
         WHERE deleted_at IS NULL
           AND is_valid_report = 1
           AND assigned_to IS NOT NULL
           AND status <> 'Invalid'";
    $techStatsParams = [];
    if (!$isTechMonitor) {
        $techStatsSql .= ' AND assigned_to = :uid';
        $techStatsParams['uid'] = $currentUserId;
    } elseif ($techFilter > 0) {
        $techStatsSql .= ' AND assigned_to = :uid';
        $techStatsParams['uid'] = $techFilter;
    }
    $techStatsStmt = $pdo->prepare($techStatsSql);
    $techStatsStmt->execute($techStatsParams);
    $techStats = $techStatsStmt->fetch() ?: $techStats;
}

// Main ticket query scoped to role
$sql = 'SELECT t.*,
               u_rep.full_name AS reporter_name,
               u_pic.full_name AS pic_name
        FROM tickets t
        JOIN users u_rep ON u_rep.id = t.reporter_id
        LEFT JOIN users u_pic ON u_pic.id = t.assigned_to
        WHERE 1=1';
$params = [];

if ($isReporter) {
    $sql .= ' AND t.reporter_id = :current_uid';
    $params['current_uid'] = $currentUserId;
} elseif ($isTechMonitor) {
    $sql .= " AND t.deleted_at IS NULL AND t.is_valid_report = 1 AND t.assigned_to IS NOT NULL AND t.status <> 'Invalid'";
    if ($techFilter > 0) {
        $sql .= ' AND t.assigned_to = :current_pic';
        $params['current_pic'] = $techFilter;
    }
} elseif ($isTechnician) {
    $sql .= " AND t.deleted_at IS NULL AND t.is_valid_report = 1 AND t.assigned_to = :current_pic AND t.status <> 'Invalid'";
    $params['current_pic'] = $currentUserId;
}

[$filterSql, $filterParams] = console_filters_sql($consoleFilters);
$sql .= $filterSql;
$params = array_merge($params, $filterParams);

// Facilities Console: paginated list
$totalTickets = 0;
$totalPages = 1;
if ($isFacilities) {
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM tickets t WHERE 1=1' . $filterSql);
    $countStmt->execute($filterParams);
    $totalTickets = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalTickets / CONSOLE_PAGE_SIZE));
    $page = min($page, $totalPages);
}

$sql .= ' ORDER BY t.created_at DESC, t.id DESC';
if ($isFacilities) {
    $sql .= ' LIMIT ' . CONSOLE_PAGE_SIZE . ' OFFSET ' . (($page - 1) * CONSOLE_PAGE_SIZE);
}

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$tickets = $stmt->fetchAll();

/** Builds a console URL keeping the current filters. */
$consoleUrl = static function (array $extra = []) use ($consoleFilters): string {
    $q = array_filter(array_merge($consoleFilters, $extra), static fn ($v) => $v !== '' && $v !== null && $v !== 1);
    return 'index.php' . ($q ? '?' . http_build_query($q) : '');
};

/** CSV export link carrying the same filters as the console list (PB-12). */
$csvQuery = http_build_query(array_filter($consoleFilters, static fn ($v) => $v !== ''));
$csvExportUrl = 'export_csv.php' . ($csvQuery !== '' ? '?' . $csvQuery : '');

$firstName = explode(' ', trim((string) $user['full_name']))[0] ?? 'User';

$pageHeadingMap = [
    'console' => 'Facilities Console',
    'my'      => 'My Requests',
    'tech'    => 'Technician Tasks',
];

render_header($pageHeadingMap[$viewTab] ?? 'My Requests', $user, true, $viewTab);
?>

<?php if ($isReporter): ?>
  <!-- ==================== REPORTER: MY REQUESTS ==================== -->
  <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 12px; margin-bottom: 18px;">
    <div>
      <div style="font-size: 11px; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: #5b6d80;">Service Request Portal</div>
      <h1 style="margin: 4px 0 4px; font-size: 26px; color: #152232;">How can we help today?</h1>
      <div style="font-size: 13.5px; color: #5b6d80;">Report a campus facility issue and follow its progress from request to resolution.</div>
    </div>
    <a href="ticket_create.php" class="btn btn-accent">+ Report an issue</a>
  </div>

  <?php if (!empty($resolvedNotice)): ?>
    <!-- PB-13: in-app notification for newly resolved tickets -->
    <div role="status" style="display: flex; justify-content: space-between; align-items: flex-start; gap: 14px; flex-wrap: wrap; background: #e8f3ec; border: 1px solid #b7dcc4; border-left: 4px solid #1f6b3a; border-radius: 10px; padding: 14px 16px; margin-bottom: 16px;">
      <div style="flex: 1; min-width: 240px;">
        <div style="font-size: 14.5px; font-weight: 700; color: #1f6b3a;">
          <?= count($resolvedNotice) === 1 ? 'Your request has been resolved' : count($resolvedNotice) . ' of your requests have been resolved' ?>
        </div>
        <div style="font-size: 12.5px; color: #1f4d30; margin: 2px 0 6px;">The facility should be ready to use again. Open a request to read the resolution notes.</div>
        <ul style="margin: 0; padding-left: 18px; font-size: 13px; color: #152232;">
          <?php foreach (array_slice($resolvedNotice, 0, 5) as $rn): ?>
            <li style="margin: 2px 0;">
              <a href="ticket_detail.php?id=<?= (int) $rn['id'] ?>" style="color: #173f66; font-weight: 600;"><?= htmlspecialchars((string) $rn['ticket_code'], ENT_QUOTES, 'UTF-8') ?></a>
              &mdash; <?= htmlspecialchars((string) $rn['title'], ENT_QUOTES, 'UTF-8') ?>
              <span style="color: #5b6d80; font-size: 12px;">(resolved <?= htmlspecialchars(format_ticket_date((string) $rn['resolved_at']), ENT_QUOTES, 'UTF-8') ?>)</span>
            </li>
          <?php endforeach; ?>
          <?php if (count($resolvedNotice) > 5): ?>
            <li style="margin: 2px 0; color: #5b6d80;">and <?= count($resolvedNotice) - 5 ?> more&hellip;</li>
          <?php endif; ?>
        </ul>
      </div>
      <form method="POST" action="index.php" style="margin: 0;">
        <?= csrf_field() ?>
        <input type="hidden" name="dismiss_resolved" value="1">
        <button type="submit" style="padding: 6px 14px; font-size: 12.5px;">Got it</button>
      </form>
    </div>
  <?php endif; ?>

  <?php if ($panelSuccess !== ''): ?>
    <div class="alert-success"><?= htmlspecialchars($panelSuccess, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif; ?>

  <?php if (!empty($panelErrors)): ?>
    <div class="alert-error">
      <?php foreach ($panelErrors as $err): ?>
        <div><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <div class="card" style="padding: 16px 20px;">
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 16px;">
      <div>
        <div style="font-size: 22px; font-weight: 700; color: #173f66;"><?= (int) $myStats['total_my'] ?></div>
        <div style="font-size: 12px; color: #5b6d80; margin-top: 2px;">Total requests</div>
      </div>
      <div>
        <div style="font-size: 22px; font-weight: 700; color: #d96612;"><?= (int) $myStats['active_my'] ?></div>
        <div style="font-size: 12px; color: #5b6d80; margin-top: 2px;">In progress</div>
      </div>
      <div>
        <div style="font-size: 22px; font-weight: 700; color: #173f66;"><?= (int) $myStats['resolved_my'] ?></div>
        <div style="font-size: 12px; color: #5b6d80; margin-top: 2px;">Resolved</div>
      </div>
      <div>
        <div style="font-size: 22px; font-weight: 700; color: #152232;"><?= (int) $myStats['awaiting_my'] ?></div>
        <div style="font-size: 12px; color: #5b6d80; margin-top: 2px;">Awaiting review</div>
      </div>
    </div>
  </div>

  <div class="card">
    <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 14px;">
      <div>
        <h2 style="margin: 0; font-size: 17px; color: #152232;">My submitted requests</h2>
        <div style="font-size: 12.5px; color: #5b6d80;">Track updates and repair progress. Reports with status Open or In Review can be deleted.</div>
      </div>
      <a href="index.php?filter=<?= $showFilterBar ? '0' : '1' ?>" class="btn btn-secondary">Filter</a>
    </div>

    <?php if ($showFilterBar || $buildingFilter !== '' || $statusFilter !== ''): ?>
      <form method="GET" action="index.php" style="display: grid; grid-template-columns: 1fr 180px auto; gap: 8px; align-items: end; margin-bottom: 16px; padding-bottom: 14px; border-bottom: 1px solid #dce3eb;">
        <input type="hidden" name="filter" value="1">
        <div>
          <label for="my_building">Building / Location</label>
          <input type="text" id="my_building" name="building" placeholder="e.g. Science Block" value="<?= htmlspecialchars($buildingFilter, ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <div>
          <label for="my_status">Status</label>
          <select id="my_status" name="status">
            <option value="">All statuses</option>
            <?php foreach ($allStatuses as $st): ?>
              <option value="<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>" <?= $statusFilter === $st ? 'selected' : '' ?>>
                <?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div style="display: flex; gap: 6px;">
          <button type="submit">Apply</button>
          <a href="index.php" class="btn btn-secondary">Reset</a>
        </div>
      </form>
    <?php endif; ?>

    <?php if (empty($tickets)): ?>
      <div style="padding: 24px; text-align: center; color: #5b6d80; background: #f5f7fa; border-radius: 8px;">
        You haven't submitted any requests matching this view yet.
      </div>
    <?php else: ?>
      <div style="display: flex; flex-direction: column; gap: 10px;">
        <?php foreach ($tickets as $t): ?>
          <?php
          $isDeleted = !empty($t['deleted_at']);
          $canDelete = ticket_is_deletable($t);

          $hasNote = isset($t['resolution_note']) && trim((string) $t['resolution_note']) !== '';
          if ($isDeleted) {
              $latestNoteText = 'Report deleted by you before review.';
          } elseif ($hasNote) {
              $latestNoteText = (string) $t['resolution_note'];
          } elseif ($t['status'] === 'Invalid') {
              $latestNoteText = 'Marked as invalid by Facilities Staff.';
          } elseif ((int) ($t['is_valid_report'] ?? 0) === 1) {
              $latestNoteText = 'Validated. Assigned to ' . ($t['pic_name'] ?? 'Technician') . '.';
          } else {
              $latestNoteText = 'Awaiting facilities review.';
          }
          ?>
          <div style="display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; padding: 14px 16px; border: 1px solid <?= $isDeleted ? '#fca5a5' : '#dce3eb' ?>; border-radius: 10px; background: <?= $isDeleted ? '#fef2f2' : '#ffffff' ?>;">
            <?php if ($isDeleted): ?>
              <div style="min-width: 220px; flex: 1; color: #b91c1c;">
                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                  <span style="font-size: 15px; font-weight: 700; color: #b91c1c; text-decoration: line-through;">
                    <?= htmlspecialchars((string) $t['title'], ENT_QUOTES, 'UTF-8') ?>
                  </span>
                  <span style="display: inline-block; background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; padding: 2px 9px; border-radius: 999px; font-size: 11.5px; font-weight: 700;">
                    Deleted
                  </span>
                </div>
                <div style="font-size: 12.5px; color: #b91c1c; text-decoration: line-through; margin-top: 4px;">
                  <?= htmlspecialchars((string) $t['location'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars((string) $t['category'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <div style="font-size: 11.5px; color: #b91c1c; text-decoration: line-through; margin-top: 4px;">
                  <?= htmlspecialchars((string) $t['ticket_code'], ENT_QUOTES, 'UTF-8') ?> &bull; Submitted <?= htmlspecialchars(format_ticket_date($t['created_at'] ?? null), ENT_QUOTES, 'UTF-8') ?>
                </div>
              </div>

              <div style="max-width: 340px; text-align: left;">
                <div style="font-size: 10px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: #b91c1c;">Status</div>
                <div style="font-size: 12.5px; color: #b91c1c; font-weight: 600; margin-top: 2px;">
                  <?= htmlspecialchars($latestNoteText, ENT_QUOTES, 'UTF-8') ?>
                </div>
              </div>
            <?php else: ?>
              <a
                href="ticket_detail.php?id=<?= (int) $t['id'] ?>"
                style="min-width: 220px; flex: 1; text-decoration: none; color: inherit; display: block;"
              >
                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                  <span style="font-size: 15px; font-weight: 700; color: #152232;"><?= htmlspecialchars((string) $t['title'], ENT_QUOTES, 'UTF-8') ?></span>
                  <span class="badge <?= in_array($t['status'], ['In Review', 'In Progress', 'Invalid'], true) ? 'badge-orange' : '' ?>">
                    <?= htmlspecialchars((string) $t['status'], ENT_QUOTES, 'UTF-8') ?>
                  </span>
                  <?php if (!empty($t['priority']) && $t['status'] !== 'Invalid'): ?>
                    <?php
                    $prioStyles = [
                        'Low'      => 'background:#e8f3ec;color:#1f6b3a;border:1px solid #b7dcc4;',
                        'Medium'   => 'background:#e8eff6;color:#173f66;border:1px solid #c5d6e8;',
                        'High'     => 'background:#fee2e2;color:#b91c1c;border:1px solid #fca5a5;',
                    ];
                    ?>
                    <span
                      class="badge badge-priority"
                      title="Priority"
                      style="<?= $prioStyles[(string) $t['priority']] ?? '' ?>"
                    ><?= htmlspecialchars((string) $t['priority'], ENT_QUOTES, 'UTF-8') ?></span>
                  <?php endif; ?>
                </div>
                <div style="font-size: 12.5px; color: #5b6d80; margin-top: 4px;">
                  <?= htmlspecialchars((string) $t['location'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars((string) $t['category'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <div style="font-size: 11.5px; color: #5b6d80; margin-top: 4px;">
                  <?= htmlspecialchars((string) $t['ticket_code'], ENT_QUOTES, 'UTF-8') ?> &bull; Submitted <?= htmlspecialchars(format_ticket_date($t['created_at'] ?? null), ENT_QUOTES, 'UTF-8') ?>
                </div>
              </a>

              <div style="display: flex; align-items: center; gap: 14px; flex-wrap: wrap;">
                <div style="max-width: 300px; text-align: left;">
                  <div style="font-size: 10px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: #5b6d80;">
                    <?= $t['status'] === 'Invalid' ? 'Review Note' : 'Latest Note' ?>
                  </div>
                  <div style="font-size: 12.5px; color: #152232; margin-top: 2px;">
                    <?= htmlspecialchars($latestNoteText, ENT_QUOTES, 'UTF-8') ?>
                  </div>
                </div>

                <?php if ($canDelete): ?>
                  <form
                    method="POST"
                    action="index.php"
                    style="margin: 0;"
                    onsubmit="return confirm('Are you sure you want to delete this report? It will remain shown as deleted in red strikethrough.');"
                  >
    <?= csrf_field() ?>
                    <input type="hidden" name="delete_my_ticket" value="1">
                    <input type="hidden" name="ticket_id" value="<?= (int) $t['id'] ?>">
                    <button
                      type="submit"
                      style="background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; padding: 6px 12px; font-size: 12px; border-radius: 7px;"
                    >
                      Delete
                    </button>
                  </form>
                <?php endif; ?>
              </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

<?php elseif ($isTechnician): ?>
  <!-- ==================== FIELD TECHNICIAN: TECHNICIAN TASKS ==================== -->
  <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 12px; margin-bottom: 18px;">
    <div>
      <div style="font-size: 11px; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: #5b6d80;">Technician Workspace</div>
      <?php if ($isTechMonitor): ?>
        <h1 style="margin: 4px 0 4px; font-size: 26px; color: #152232;">All technician tasks</h1>
        <div style="font-size: 13.5px; color: #5b6d80;">Validated tasks assigned to Field Technicians &bull; <?= count($tickets) ?> tasks. View only &mdash; tasks are resolved by the assigned technician.</div>
      <?php else: ?>
        <h1 style="margin: 4px 0 4px; font-size: 26px; color: #152232;">Today's assigned work</h1>
        <div style="font-size: 13.5px; color: #5b6d80;">Validated tasks assigned to <?= htmlspecialchars((string) $user['full_name'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= count($tickets) ?> tasks.</div>
      <?php endif; ?>
    </div>
    <span class="badge"><?= $isTechMonitor ? 'MONITORING VIEW' : 'ON SHIFT' ?></span>
  </div>

  <?php if ($isTechMonitor): ?>
    <form method="GET" action="index.php" style="display: flex; gap: 8px; align-items: end; flex-wrap: wrap; margin-bottom: 14px;">
      <input type="hidden" name="view" value="tech">
      <div style="min-width: 220px;">
        <label for="tech">Technician</label>
        <select id="tech" name="tech">
          <option value="">All technicians</option>
          <?php foreach ($technicians as $tech): ?>
            <option value="<?= (int) $tech['id'] ?>" <?= $techFilter === (int) $tech['id'] ? 'selected' : '' ?>>
              <?= htmlspecialchars((string) $tech['full_name'], ENT_QUOTES, 'UTF-8') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <button type="submit">Filter</button>
      <a href="index.php?view=tech" class="btn btn-secondary">Reset</a>
    </form>
  <?php endif; ?>

  <?php if ($panelSuccess !== ''): ?>
    <div class="alert-success"><?= htmlspecialchars($panelSuccess, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif; ?>

  <?php if (!empty($panelErrors)): ?>
    <div class="alert-error">
      <?php foreach ($panelErrors as $err): ?>
        <div><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <div class="card" style="padding: 14px 20px;">
    <div style="display: flex; flex-wrap: wrap; gap: 28px; align-items: center;">
      <div>
        <span style="font-size: 18px; font-weight: 700; color: #173f66;"><?= (int) $techStats['assigned_count'] ?></span>
        <span style="font-size: 12.5px; color: #5b6d80; margin-left: 4px;">Assigned tasks</span>
      </div>
      <div>
        <span style="font-size: 18px; font-weight: 700; color: #d96612;"><?= (int) $techStats['in_progress_count'] ?></span>
        <span style="font-size: 12.5px; color: #5b6d80; margin-left: 4px;">In progress</span>
      </div>
      <div>
        <span style="font-size: 18px; font-weight: 700; color: #173f66;"><?= (int) $techStats['high_prio_count'] ?></span>
        <span style="font-size: 12.5px; color: #5b6d80; margin-left: 4px;">High priority</span>
      </div>
    </div>
  </div>

  <div>
    <div style="display: flex; flex-direction: column; gap: 12px;">
      <?php if (empty($tickets)): ?>
        <div class="card" style="text-align: center; padding: 36px 20px; color: #5b6d80;">
          <?= $isTechMonitor ? 'No validated tasks assigned to technicians right now.' : 'No validated tasks assigned to you right now.' ?>
        </div>
      <?php else: ?>
        <?php $idx = 1; foreach ($tickets as $t): ?>
          <div class="card" style="margin-bottom: 0;">
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
              <span style="font-size: 20px; font-weight: 700; color: #173f66;"><?= str_pad((string) $idx++, 2, '0', STR_PAD_LEFT) ?></span>
              <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                <?php if (!empty($t['priority'])): ?>
                  <span class="badge <?= $t['priority'] === 'High' ? 'badge-orange' : '' ?>">
                    <?= htmlspecialchars((string) $t['priority'], ENT_QUOTES, 'UTF-8') ?>
                  </span>
                <?php endif; ?>
                <span class="badge <?= in_array($t['status'], ['In Review', 'In Progress'], true) ? 'badge-orange' : '' ?>">
                  <?= htmlspecialchars((string) $t['status'], ENT_QUOTES, 'UTF-8') ?>
                </span>
              </div>
            </div>

            <div style="font-size: 11px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: #5b6d80; margin-top: 8px;">
              <?= htmlspecialchars((string) $t['ticket_code'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars((string) $t['category'], ENT_QUOTES, 'UTF-8') ?>
            </div>

            <h3 style="margin: 4px 0 8px; font-size: 17px; color: #152232;">
              <a href="ticket_detail.php?id=<?= (int) $t['id'] ?>" style="color: inherit; text-decoration: none;">
                <?= htmlspecialchars((string) $t['title'], ENT_QUOTES, 'UTF-8') ?>
              </a>
            </h3>

            <div style="background: #f5f7fa; border-radius: 8px; padding: 8px 12px; font-size: 12.5px; color: #152232; margin-bottom: 8px;">
              <span style="font-size: 11px; color: #5b6d80; display: block;">Service location</span>
              <strong><?= htmlspecialchars((string) $t['location'], ENT_QUOTES, 'UTF-8') ?></strong>
            </div>

            <div style="font-size: 13px; color: #5b6d80; line-height: 1.5; margin-bottom: 12px;">
              <?= htmlspecialchars((string) $t['description'], ENT_QUOTES, 'UTF-8') ?>
            </div>

            <div style="border: 1px solid #dce3eb; border-radius: 8px; padding: 10px 12px; background: #fafbfd; margin-bottom: 12px;">
              <div style="font-size: 11px; font-weight: 700; color: #173f66; margin-bottom: 3px;">Repair progress</div>
              <div style="font-size: 12.5px; color: #5b6d80;">
                <?= htmlspecialchars((string) ($t['resolution_note'] !== null && $t['resolution_note'] !== '' ? $t['resolution_note'] : 'No progress note recorded yet.'), ENT_QUOTES, 'UTF-8') ?>
              </div>
            </div>

            <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; border-top: 1px solid #eef2f6; padding-top: 10px;">
              <div style="font-size: 12px; color: #5b6d80;">
                PIC: <strong><?= htmlspecialchars((string) ($t['pic_name'] ?? 'Unassigned'), ENT_QUOTES, 'UTF-8') ?></strong>
              </div>
              <div style="display: flex; gap: 8px;">
                <a href="ticket_detail.php?id=<?= (int) $t['id'] ?>" class="btn btn-secondary" style="padding: 6px 12px; font-size: 12.5px;"><?= $isTechMonitor ? 'View details' : 'View &amp; update' ?></a>
                <?php if (!$isTechMonitor && $t['status'] !== 'Resolved' && $t['status'] !== 'Closed'): ?>
                  <a href="ticket_detail.php?id=<?= (int) $t['id'] ?>&amp;resolve=1" class="btn btn-accent" style="padding: 6px 12px; font-size: 12.5px;" title="Upload a repair photo and mark this task Resolved">Mark resolved</a>
                <?php endif; ?>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

  </div>

<?php else: ?>
  <!-- ==================== FACILITIES STAFF: FACILITIES CONSOLE ==================== -->
  <div style="display: flex; justify-content: space-between; align-items: flex-end; flex-wrap: wrap; gap: 12px; margin-bottom: 18px;">
    <div>
      <div style="font-size: 11px; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: #5b6d80;">Live Operations</div>
      <h1 style="margin: 4px 0 4px; font-size: 24px; color: #152232;">Good morning, <?= htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8') ?></h1>
      <div style="font-size: 13.5px; color: #5b6d80;">Here's what needs the team's attention today.</div>
    </div>
    <span class="badge">&bull; Live &bull; Updated just now</span>
  </div>

  <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 14px; margin-bottom: 20px;">
    <div class="card" style="margin-bottom: 0;">
      <div style="font-size: 12.5px; color: #5b6d80; font-weight: 500;">Open requests</div>
      <div style="font-size: 26px; font-weight: 700; margin-top: 6px; color: #173f66;"><?= str_pad((string) (int) $consoleStats['open_tickets'], 2, '0', STR_PAD_LEFT) ?></div>
      <div style="font-size: 12px; color: #5b6d80; margin-top: 4px;">Awaiting review & triage</div>
    </div>
    <div class="card" style="margin-bottom: 0;">
      <div style="font-size: 12.5px; color: #5b6d80; font-weight: 500;">In progress</div>
      <div style="font-size: 26px; font-weight: 700; margin-top: 6px; color: #d96612;"><?= str_pad((string) (int) $consoleStats['active_tickets'], 2, '0', STR_PAD_LEFT) ?></div>
      <div style="font-size: 12px; color: #d96612; margin-top: 4px;">Active technician work</div>
    </div>
    <div class="card" style="margin-bottom: 0;">
      <div style="font-size: 12.5px; color: #5b6d80; font-weight: 500;">Resolved</div>
      <div style="font-size: 26px; font-weight: 700; margin-top: 6px; color: #173f66;"><?= str_pad((string) (int) $consoleStats['resolved_tickets'], 2, '0', STR_PAD_LEFT) ?></div>
      <div style="font-size: 12px; color: #5b6d80; margin-top: 4px;">Repaired, waiting to be closed</div>
    </div>
    <div class="card" style="margin-bottom: 0;">
      <div style="font-size: 12.5px; color: #5b6d80; font-weight: 500;">Closed</div>
      <div style="font-size: 26px; font-weight: 700; margin-top: 6px; color: #17663a;"><?= str_pad((string) (int) $consoleStats['closed_tickets'], 2, '0', STR_PAD_LEFT) ?></div>
      <div style="font-size: 12px; color: #5b6d80; margin-top: 4px;">Completed &amp; closed</div>
    </div>
    <div class="card" style="margin-bottom: 0;">
      <div style="font-size: 12.5px; color: #5b6d80; font-weight: 500;">High priority</div>
      <div style="font-size: 26px; font-weight: 700; margin-top: 6px; color: #d96612;"><?= str_pad((string) (int) $consoleStats['high_priority_tickets'], 2, '0', STR_PAD_LEFT) ?></div>
      <div style="font-size: 12px; color: #5b6d80; margin-top: 4px;">High priority, still open</div>
    </div>
  </div>

  <?php if ($panelSuccess !== ''): ?>
    <div class="alert-success"><?= htmlspecialchars($panelSuccess, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif; ?>
  <?php if (!empty($panelErrors)): ?>
    <div class="alert-error">
      <?php foreach ($panelErrors as $err): ?>
        <div><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <style>
    .console-ticket { border-radius: 9px; border: 1px solid #dce3eb; background: #ffffff; }
    .console-ticket[open] { border-color: #173f66; background: #f8fbff; }
    .console-ticket.is-deleted { border-color: #fca5a5; background: #fef2f2; }
    .console-ticket.is-deleted[open] { border-color: #b91c1c; }
    .console-ticket > summary { list-style: none; cursor: pointer; padding: 14px; }
    .console-ticket > summary::-webkit-details-marker { display: none; }
    .console-ticket-actions { display: flex; justify-content: flex-end; gap: 8px; padding: 0 14px 14px; }
  </style>

  <div class="card" style="margin-bottom: 0;">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 12px;">
      <div>
        <h2 style="margin: 0; font-size: 17px; color: #152232;">Active requests</h2>
        <div style="font-size: 12.5px; color: #5b6d80;"><?= $totalTickets ?> requests matching current view &bull; click a request to open it</div>
      </div>
      <span class="badge">All tickets</span>
    </div>

    <form method="GET" action="index.php" style="display: flex; flex-wrap: wrap; gap: 8px; align-items: end; margin-bottom: 14px;">
      <div style="flex: 1 1 220px;">
        <label for="q">Search</label>
        <input type="search" id="q" name="q" maxlength="100" placeholder="Ticket ID or building/room" value="<?= htmlspecialchars($qFilter, ENT_QUOTES, 'UTF-8') ?>">
      </div>
      <div style="flex: 1 1 180px;">
        <label for="building">Building / Location</label>
        <input type="text" id="building" name="building" placeholder="e.g. Building A" value="<?= htmlspecialchars($buildingFilter, ENT_QUOTES, 'UTF-8') ?>">
      </div>
      <div style="flex: 0 1 150px;">
        <label for="status">Status</label>
        <select id="status" name="status">
          <option value="">All statuses</option>
          <?php foreach ($allStatuses as $st): ?>
            <option value="<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>" <?= $statusFilter === $st ? 'selected' : '' ?>>
              <?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div style="flex: 0 1 140px;">
        <label for="priority">Priority</label>
        <select id="priority" name="priority">
          <option value="">All priorities</option>
          <?php foreach (TICKET_PRIORITIES as $pr): ?>
            <option value="<?= htmlspecialchars($pr, ENT_QUOTES, 'UTF-8') ?>" <?= $priorityFilter === $pr ? 'selected' : '' ?>>
              <?= htmlspecialchars($pr, ENT_QUOTES, 'UTF-8') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div style="flex: 0 1 170px;">
        <label for="category">Category</label>
        <select id="category" name="category">
          <option value="">All categories</option>
          <?php foreach ($allCategories as $cat): ?>
            <option value="<?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>" <?= $categoryFilter === $cat ? 'selected' : '' ?>>
              <?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div style="flex: 0 1 145px;">
        <label for="from">Submitted from</label>
        <input type="date" id="from" name="from" value="<?= htmlspecialchars($fromFilter, ENT_QUOTES, 'UTF-8') ?>">
      </div>
      <div style="flex: 0 1 145px;">
        <label for="to">Submitted to</label>
        <input type="date" id="to" name="to" value="<?= htmlspecialchars($toFilter, ENT_QUOTES, 'UTF-8') ?>">
      </div>
      <div style="display: flex; gap: 6px;">
        <button type="submit">Filter</button>
        <a href="index.php" class="btn btn-secondary">Reset</a>
        <a
          href="<?= htmlspecialchars($csvExportUrl, ENT_QUOTES, 'UTF-8') ?>"
          class="btn btn-secondary"
          title="Download every ticket matching the current filters (all pages) as a CSV file"
        >Export CSV</a>
      </div>
    </form>

    <?php if (empty($tickets)): ?>
      <div style="padding: 24px; text-align: center; color: #5b6d80; background: #f5f7fa; border-radius: 8px;">
        No tickets match the current filters.
      </div>
    <?php else: ?>
      <div style="display: flex; flex-direction: column; gap: 10px;" id="consoleTicketList">
        <?php foreach ($tickets as $t): ?>
          <?php
          $tDeleted = !empty($t['deleted_at']);
          $tPriority = (string) ($t['priority'] ?? '');
          ?>
          <details class="console-ticket <?= $tDeleted ? 'is-deleted' : '' ?>" <?= $selectedId === (int) $t['id'] ? 'open' : '' ?>>
            <summary>
              <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 10px;">
                <div>
                  <?php if ($tDeleted): ?>
                    <div style="font-size: 14.5px; font-weight: 700; color: #b91c1c; text-decoration: line-through;">
                      <?= htmlspecialchars((string) $t['title'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                    <div style="font-size: 12px; color: #b91c1c; margin-top: 4px;">
                      <strong><?= htmlspecialchars((string) $t['ticket_code'], ENT_QUOTES, 'UTF-8') ?></strong> &bull; Reporter: <?= htmlspecialchars((string) $t['reporter_name'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                    <div style="font-size: 11.5px; color: #b91c1c; font-weight: 600; margin-top: 3px;">
                      Notice: Report deleted by reporter (content hidden)
                    </div>
                  <?php else: ?>
                    <div style="font-size: 14.5px; font-weight: 700; color: #152232;"><?= htmlspecialchars((string) $t['title'], ENT_QUOTES, 'UTF-8') ?></div>
                    <div style="font-size: 12px; color: #5b6d80; margin-top: 4px;">
                      <?= htmlspecialchars((string) $t['location'], ENT_QUOTES, 'UTF-8') ?> &bull; <?= htmlspecialchars((string) $t['category'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                    <div style="font-size: 11.5px; color: #5b6d80; margin-top: 4px;">
                      <strong><?= htmlspecialchars((string) $t['ticket_code'], ENT_QUOTES, 'UTF-8') ?></strong> &bull; Reporter: <?= htmlspecialchars((string) $t['reporter_name'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                  <?php endif; ?>
                </div>

                <div style="display: flex; gap: 6px; flex-wrap: wrap; justify-content: flex-end; flex-shrink: 0;">
                  <?php if ($tDeleted): ?>
                    <span style="display: inline-block; background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; padding: 3px 9px; border-radius: 999px; font-size: 11.5px; font-weight: 700;">
                      Deleted by Reporter
                    </span>
                  <?php else: ?>
                    <span class="badge <?= in_array($t['status'], ['In Review', 'In Progress', 'Invalid'], true) ? 'badge-orange' : '' ?>">
                      <?= htmlspecialchars((string) $t['status'], ENT_QUOTES, 'UTF-8') ?>
                    </span>
                    <?php if ($tPriority !== ''): ?>
                      <span class="badge <?= $tPriority === 'High' ? 'badge-orange' : '' ?>" title="Priority">
                        <?= htmlspecialchars($tPriority, ENT_QUOTES, 'UTF-8') ?>
                      </span>
                    <?php endif; ?>
                  <?php endif; ?>
                </div>
              </div>
            </summary>
            <div class="console-ticket-actions">
              <a href="ticket_detail.php?id=<?= (int) $t['id'] ?>" class="btn btn-accent" style="padding: 6px 14px; font-size: 12.5px;">View ticket details &rarr;</a>
            </div>
          </details>
        <?php endforeach; ?>
      </div>

      <?php if ($totalPages > 1): ?>
        <?php
        $firstShown = ($page - 1) * CONSOLE_PAGE_SIZE + 1;
        $lastShown = min($page * CONSOLE_PAGE_SIZE, $totalTickets);
        $winStart = max(1, $page - 2);
        $winEnd = min($totalPages, $page + 2);
        $pgStyle = 'padding: 5px 11px; font-size: 12.5px; min-width: 34px; text-align: center;';
        ?>
        <nav style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-top: 14px;" aria-label="Pagination">
          <div style="font-size: 12.5px; color: #5b6d80;">Showing <?= $firstShown ?>&ndash;<?= $lastShown ?> of <?= $totalTickets ?></div>
          <div style="display: flex; gap: 4px; flex-wrap: wrap;">
            <?php if ($page > 1): ?>
              <a class="btn btn-secondary" style="<?= $pgStyle ?>" href="<?= htmlspecialchars($consoleUrl(['page' => $page - 1]), ENT_QUOTES, 'UTF-8') ?>">&larr; Prev</a>
            <?php endif; ?>
            <?php for ($pg = $winStart; $pg <= $winEnd; $pg++): ?>
              <?php if ($pg === $page): ?>
                <span class="btn" style="<?= $pgStyle ?> cursor: default;" aria-current="page"><?= $pg ?></span>
              <?php else: ?>
                <a class="btn btn-secondary" style="<?= $pgStyle ?>" href="<?= htmlspecialchars($consoleUrl(['page' => $pg]), ENT_QUOTES, 'UTF-8') ?>"><?= $pg ?></a>
              <?php endif; ?>
            <?php endfor; ?>
            <?php if ($page < $totalPages): ?>
              <a class="btn btn-secondary" style="<?= $pgStyle ?>" href="<?= htmlspecialchars($consoleUrl(['page' => $page + 1]), ENT_QUOTES, 'UTF-8') ?>">Next &rarr;</a>
            <?php endif; ?>
          </div>
        </nav>
      <?php endif; ?>

      <script>
        // Only one request open at a time.
        (function () {
          var list = document.getElementById('consoleTicketList');
          if (!list) return;
          list.addEventListener('toggle', function (e) {
            if (!e.target.open) return;
            list.querySelectorAll('details[open]').forEach(function (d) { if (d !== e.target) d.open = false; });
          }, true);
        })();
      </script>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php
render_footer(true);