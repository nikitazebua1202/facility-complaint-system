<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$user = require_login($pdo);
$currentUserId = (int) $user['id'];
$role = (string) ($user['role'] ?? 'reporter');

$isReporter = is_reporter_role($role);
$isFacilities = is_console_role($role);
$isTechnician = ($role === 'field_technician');

$ticketId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($ticketId <= 0) {
    header('Location: index.php');
    exit;
}

$errors = [];
$updated = false;
$deletedSuccess = false;
$created = isset($_GET['created']) && $_GET['created'] === '1';

// Status choices for Facilities Staff on a Valid ticket.
// Flow: Open -> (Valid) In Review [validated, priority + technician set] -> In Progress -> Resolved -> Closed;
//       Open -> (Invalid) Invalid [locked].
// Once the technician marks it Resolved, the only remaining step is Closed.
// Closed is final: the ticket is locked for everyone.
function facility_status_options(array $ticket): array
{
    if ((string) ($ticket['status'] ?? '') === 'Resolved') {
        return ['Closed'];
    }
    return ['In Review', 'In Progress', 'Resolved', 'Closed'];
}
$techStatuses = ['In Review', 'In Progress', 'Resolved'];
$allowedPriorities = TICKET_PRIORITIES;

$stmt = $pdo->prepare(
    'SELECT t.*,
            u_rep.full_name AS reporter_name,
            u_rep.email AS reporter_email,
            u_pic.full_name AS pic_name
     FROM tickets t
     JOIN users u_rep ON u_rep.id = t.reporter_id
     LEFT JOIN users u_pic ON u_pic.id = t.assigned_to
     WHERE t.id = :id
     LIMIT 1'
);
$stmt->execute(['id' => $ticketId]);
$ticket = $stmt->fetch();

if (!$ticket) {
    header('Location: index.php');
    exit;
}

// Role access guard
if ($isReporter && (int) $ticket['reporter_id'] !== $currentUserId) {
    header('Location: index.php');
    exit;
}
if ($isTechnician && (!empty($ticket['deleted_at']) || (int) ($ticket['is_valid_report'] ?? 0) !== 1 || (int) ($ticket['assigned_to'] ?? 0) !== $currentUserId)) {
    header('Location: index.php');
    exit;
}

// Once Facilities Staff has saved Valid / Invalid, that decision is locked.
//  - Valid:   priority, PIC, status and notes can still be updated.
//  - Invalid: everything is locked, including the rejection notes.
$reviewLocked = ticket_review_locked($ticket);
$isClosed = ((string) $ticket['status'] === 'Closed');

// Technicians must attach at least one "after" photo before marking a task Resolved (max 3 per ticket).
const MAX_REPAIR_PHOTOS = 3;
function repair_photo_count(PDO $pdo, int $ticketId): int
{
    try {
        $c = $pdo->prepare("SELECT COUNT(*) FROM ticket_attachments WHERE ticket_id = :t AND stage = 'repair'");
        $c->execute(['t' => $ticketId]);
        return (int) $c->fetchColumn();
    } catch (PDOException $e) {
        return 0; // database not migrated yet
    }
}

$ticketBefore = $ticket;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isReporter && isset($_POST['delete_my_ticket'])) {
        if (!empty($ticket['deleted_at'])) {
            $errors[] = 'This report has already been deleted.';
        } elseif (!ticket_is_deletable($ticket)) {
            $errors[] = 'Only reports with status Open or In Review can be deleted.';
        } else {
            $delStmt = $pdo->prepare('UPDATE tickets SET deleted_at = NOW() WHERE id = :id AND reporter_id = :uid');
            $delStmt->execute([
                'id'  => $ticketId,
                'uid' => $currentUserId,
            ]);
            $deletedSuccess = true;
            log_ticket_event($pdo, $ticketId, $currentUserId, 'deleted');
            $stmt->execute(['id' => $ticketId]);
            $ticket = $stmt->fetch();
        }
    } elseif ($isFacilities) {
        if (!empty($ticket['deleted_at'])) {
            $errors[] = 'This report was deleted by the reporter and cannot be processed.';
        } elseif ($reviewLocked && (int) $ticket['is_valid_report'] === 0) {
            $errors[] = 'This report was marked Invalid and is locked. It can no longer be changed.';
        } elseif ($isClosed) {
            $errors[] = 'This ticket is Closed and can no longer be changed.';
        } else {
            $validProcessStatuses = facility_status_options($ticket);
            // Valid tickets keep their Valid decision no matter what the form sends.
            $isValidInput = $reviewLocked ? '1' : trim((string) ($_POST['is_valid_report'] ?? ''));
            $priorityInput = trim((string) ($_POST['priority'] ?? ''));
            $assignedToInput = trim((string) ($_POST['assigned_to'] ?? ''));
            $statusInput = trim((string) ($_POST['status'] ?? ''));
            $noteInput = trim((string) ($_POST['resolution_note'] ?? ''));

            if ($isValidInput !== '1' && $isValidInput !== '0') {
                $errors[] = 'Please select whether the report is Valid or Invalid.';
            }

            $noteDb = $noteInput !== '' ? $noteInput : null;

            if ($isValidInput === '0') {
                // CR-01 / PB-18: an Invalid report must always explain why it was rejected.
                if ($noteInput === '') {
                    $errors[] = 'Rejection notes are required when a report is marked Invalid.';
                }
                if (empty($errors)) {
                    $upd = $pdo->prepare(
                        'UPDATE tickets
                         SET is_valid_report = 0,
                             priority = NULL,
                             assigned_to = NULL,
                             status = :status,
                             resolution_note = :resolution_note
                         WHERE id = :id'
                    );
                    $upd->execute([
                        'status'          => 'Invalid',
                        'resolution_note' => $noteDb,
                        'id'              => $ticketId,
                    ]);
                    $updated = true;
                }
            } elseif ($isValidInput === '1') {
                if (!in_array($priorityInput, $allowedPriorities, true)) {
                    $errors[] = 'Priority is required for a valid report.';
                }
                if ($assignedToInput === '' || !ctype_digit($assignedToInput)) {
                    $errors[] = 'Assign Technician / PIC is required for a valid report.';
                } elseif (!is_technician_id($pdo, (int) $assignedToInput)) {
                    $errors[] = 'The selected PIC is not a Field Technician. Please choose a valid technician.';
                }
                if (!in_array($statusInput, $validProcessStatuses, true)) {
                    $errors[] = 'Status is required for a valid report.';
                }

                if (empty($errors)) {
                    $upd = $pdo->prepare(
                        'UPDATE tickets
                         SET is_valid_report = 1,
                             priority = :priority,
                             assigned_to = :assigned_to,
                             status = :status,
                             resolution_note = :resolution_note
                         WHERE id = :id'
                    );
                    $upd->execute([
                        'priority'        => $priorityInput,
                        'assigned_to'     => (int) $assignedToInput,
                        'status'          => $statusInput,
                        'resolution_note' => $noteDb,
                        'id'              => $ticketId,
                    ]);
                    $updated = true;
                }
            }
        }
    } elseif ($isTechnician && $isClosed) {
        $errors[] = 'This ticket is Closed and can no longer be changed.';
    } elseif ($isTechnician) {
        $statusInput = trim((string) ($_POST['status'] ?? (string) $ticket['status']));
        $noteInput = trim((string) ($_POST['resolution_note'] ?? ''));

        if (!in_array($statusInput, $techStatuses, true)) {
            $errors[] = 'Invalid task status selected.';
        }

        [$newRepairPhotos, $photoErrors] = validate_photo_uploads('repair_photos');
        $errors = array_merge($errors, $photoErrors);
        $existingRepair = repair_photo_count($pdo, $ticketId);

        if (empty($errors) && $existingRepair + count($newRepairPhotos) > MAX_REPAIR_PHOTOS) {
            $errors[] = 'A ticket can have at most ' . MAX_REPAIR_PHOTOS . ' repair photos ('
                . $existingRepair . ' already uploaded).';
        }
        if (empty($errors) && $statusInput === 'Resolved' && $existingRepair + count($newRepairPhotos) < 1) {
            $errors[] = 'Please upload at least 1 photo of the finished repair before marking the task Resolved.';
        }

        $uploadDir = __DIR__ . '/uploads/tickets';
        if (empty($errors) && !empty($newRepairPhotos)) {
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0775, true);
            }
            if (!is_dir($uploadDir) || !is_writable($uploadDir)) {
                error_log('[CampusOps] Upload directory is not writable: ' . $uploadDir);
                $errors[] = 'The server cannot store uploaded files right now. Please contact the administrator.';
            }
        }

        if (empty($errors)) {
            $savedFiles = [];
            try {
                $pdo->beginTransaction();
                // Prepared only when photos were sent, so a plain status/notes update never touches the stage column.
                $attStmt = empty($newRepairPhotos) ? null : $pdo->prepare(
                    "INSERT INTO ticket_attachments (ticket_id, media_type, file_path, original_name, file_size, stage)
                     VALUES (:ticket_id, 'photo', :file_path, :original_name, :file_size, 'repair')"
                );
                foreach ($newRepairPhotos as $idx => $ph) {
                    $fileName = 'tck_' . $ticketId . '_repair_' . ($existingRepair + $idx + 1) . '_' . time()
                        . '_' . random_int(100, 999) . '.' . $ph['ext'];
                    if (!move_uploaded_file($ph['tmp_name'], $uploadDir . '/' . $fileName)) {
                        throw new RuntimeException('Failed to save repair photo.');
                    }
                    $savedFiles[] = $uploadDir . '/' . $fileName;
                    $attStmt->execute([
                        'ticket_id'     => $ticketId,
                        'file_path'     => 'uploads/tickets/' . $fileName,
                        'original_name' => $ph['orig_name'],
                        'file_size'     => (int) $ph['size'],
                    ]);
                }

                $pdo->prepare(
                    'UPDATE tickets
                     SET status = :status,
                         resolution_note = :resolution_note
                     WHERE id = :id'
                )->execute([
                    'status'          => $statusInput,
                    'resolution_note' => $noteInput !== '' ? $noteInput : null,
                    'id'              => $ticketId,
                ]);

                if (!empty($newRepairPhotos)) {
                    log_ticket_event($pdo, $ticketId, $currentUserId, 'repair_photos', null, (string) count($newRepairPhotos));
                }
                $pdo->commit();
                $updated = true;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                foreach ($savedFiles as $f) {
                    if (is_file($f)) {
                        @unlink($f);
                    }
                }
                error_log('[CampusOps] technician update failed: ' . $e->getMessage());
                $errors[] = (($e instanceof PDOException) && ($e->errorInfo[1] ?? 0) === 1054)
                    ? 'Database needs an update. Ask the administrator to run "php database/migrate.php".'
                    : 'Could not save the update. Please try again.';
            }
        }
    }

    if ($updated) {
        $stmt->execute(['id' => $ticketId]);
        $ticket = $stmt->fetch();
        if (!$isReporter) {
            log_ticket_changes($pdo, $ticketBefore, $ticket, $currentUserId);
        }
    }
}

$isDeleted = !empty($ticket['deleted_at']);
$reviewLocked = ticket_review_locked($ticket);
$lockedInvalid = $reviewLocked && (int) $ticket['is_valid_report'] === 0;
$isClosed = ((string) $ticket['status'] === 'Closed');
$validProcessStatuses = facility_status_options($ticket);
$isUnreviewed = ($ticket['is_valid_report'] === null || (string) $ticket['status'] === 'Open');

$canDelete = $isReporter && ticket_is_deletable($ticket);

// Only load attachments if not deleted. Reporter evidence and technician repair photos are shown separately.
$attachments = [];
$repairAttachments = [];
if (!$isDeleted) {
    try {
        $attStmt = $pdo->prepare(
            'SELECT id, media_type, file_path, original_name, stage
             FROM ticket_attachments
             WHERE ticket_id = :tid
             ORDER BY media_type ASC, id ASC'
        );
        $attStmt->execute(['tid' => $ticketId]);
    } catch (PDOException $e) {
        $attStmt = $pdo->prepare(
            "SELECT id, media_type, file_path, original_name, 'report' AS stage
             FROM ticket_attachments
             WHERE ticket_id = :tid
             ORDER BY media_type ASC, id ASC"
        );
        $attStmt->execute(['tid' => $ticketId]);
    }
    foreach ($attStmt->fetchAll() as $att) {
        if ($att['stage'] === 'repair') {
            $repairAttachments[] = $att;
        } else {
            $attachments[] = $att;
        }
    }
}
$timeline = ticket_timeline($pdo, $ticket);
$preselectResolve = isset($_GET['resolve']) && $_GET['resolve'] === '1';

$techStmt = $pdo->query("SELECT id, full_name FROM users WHERE role = 'field_technician' ORDER BY full_name ASC");
$technicians = $techStmt->fetchAll();

$validDisplay = 'Pending Review';
if (!$isUnreviewed && $ticket['is_valid_report'] !== null) {
    $validDisplay = ((int) $ticket['is_valid_report'] === 1) ? 'Valid' : 'Invalid';
}

// Keep dropdown at "-- Select Valid / Invalid --" until ticket has actually been reviewed
$currentValid = $isUnreviewed ? '' : (string) (int) $ticket['is_valid_report'];
$currentPriority = (string) ($ticket['priority'] ?? '');
$currentPic = $ticket['assigned_to'] === null ? '' : (string) (int) $ticket['assigned_to'];
$currentStatus = in_array((string) $ticket['status'], $validProcessStatuses, true)
    ? (string) $ticket['status']
    : $validProcessStatuses[0];
$currentNote = (string) ($ticket['resolution_note'] ?? '');

$activeTab = $isReporter ? 'my' : ($isTechnician ? 'tech' : 'console');
render_header('Report ' . $ticket['ticket_code'], $user, true, $activeTab);
?>
<div class="card" style="<?= $isDeleted ? 'border-color: #fca5a5; background: #fef2f2;' : '' ?>">
  <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 12px;">
    <h2 style="margin: 0; <?= $isDeleted ? 'color: #b91c1c; text-decoration: line-through;' : '' ?>">
      Report <?= htmlspecialchars((string) $ticket['ticket_code'], ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars((string) $ticket['title'], ENT_QUOTES, 'UTF-8') ?>
    </h2>
    <?php if ($isDeleted): ?>
      <span style="display: inline-block; background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; padding: 3px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 700;">
        Deleted by Reporter
      </span>
    <?php else: ?>
      <div style="display: flex; gap: 6px; flex-wrap: wrap;">
        <span class="badge <?= in_array($ticket['status'], ['In Review', 'In Progress', 'Invalid'], true) ? 'badge-orange' : '' ?>">
          <?= htmlspecialchars((string) $ticket['status'], ENT_QUOTES, 'UTF-8') ?>
        </span>
        <?php if (!empty($ticket['priority'])): ?>
          <span class="badge <?= $ticket['priority'] === 'High' ? 'badge-orange' : '' ?>" title="Priority">
            <?= htmlspecialchars((string) $ticket['priority'], ENT_QUOTES, 'UTF-8') ?>
          </span>
        <?php endif; ?>
        <?php if (!$isTechnician && $reviewLocked && (int) $ticket['is_valid_report'] === 1): ?>
          <span class="badge" style="background: #e7f6ec; color: #17663a; border-color: #a7dcb8;" title="Reviewed by Facilities Staff">&#10003; Valid</span>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>

  <?php if ($created && !$isDeleted): ?>
    <div class="alert-success">Report submitted successfully with ID <strong><?= htmlspecialchars((string) $ticket['ticket_code'], ENT_QUOTES, 'UTF-8') ?></strong> (Status: Open).</div>
  <?php endif; ?>

  <?php if ($deletedSuccess): ?>
    <div class="alert-success">Report deleted. It remains visible as cancelled in red strikethrough.</div>
  <?php endif; ?>

  <?php if ($updated): ?>
    <div class="alert-success">Report updated successfully.</div>
  <?php endif; ?>

  <?php if (!empty($errors)): ?>
    <div class="alert-error">
      <?php foreach ($errors as $error): ?>
        <div><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?php if ($isDeleted): ?>
    <p style="color: #991b1b;"><strong>Reporter:</strong> <?= htmlspecialchars((string) $ticket['reporter_name'], ENT_QUOTES, 'UTF-8') ?></p>
    <div style="margin-top: 10px; padding: 14px; border-radius: 8px; background: #fee2e2; border: 1px solid #fca5a5; color: #991b1b; font-size: 13.5px; line-height: 1.55;">
      <strong>Notice: This report has been deleted by the reporter.</strong><br>
      The content, description, and submitted media are hidden and cannot be viewed or processed.
    </div>
    <div style="margin-top: 16px;">
      <a href="index.php" class="btn btn-secondary">Back to Dashboard</a>
    </div>
  <?php else: ?>
    <p><strong>Reporter:</strong> <?= htmlspecialchars((string) $ticket['reporter_name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars((string) $ticket['reporter_email'], ENT_QUOTES, 'UTF-8') ?>)</p>
    <p><strong>Building / Location:</strong> <?= htmlspecialchars((string) $ticket['location'], ENT_QUOTES, 'UTF-8') ?></p>
    <p><strong>Category:</strong> <?= htmlspecialchars((string) $ticket['category'], ENT_QUOTES, 'UTF-8') ?></p>
    <p><strong>Review Status:</strong> <?= htmlspecialchars($validDisplay, ENT_QUOTES, 'UTF-8') ?></p>

    <?php if ($ticket['status'] !== 'Invalid'): ?>
      <p><strong>Priority:</strong> <?= htmlspecialchars((string) ($ticket['priority'] ?? 'Not set'), ENT_QUOTES, 'UTF-8') ?></p>
      <p><strong>Assigned Technician / PIC:</strong> <?= htmlspecialchars((string) ($ticket['pic_name'] ?? 'Unassigned'), ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>

    <p><strong>Description:</strong><br><?= nl2br(htmlspecialchars((string) $ticket['description'], ENT_QUOTES, 'UTF-8')) ?></p>

    <?php if (!empty($attachments)): ?>
      <div style="margin-top: 12px;">
        <strong>Submitted Evidence:</strong>
        <div style="display: flex; gap: 10px; flex-wrap: wrap; margin-top: 8px;">
          <?php foreach ($attachments as $att): ?>
            <?php if ($att['media_type'] === 'photo'): ?>
              <a href="<?= htmlspecialchars((string) $att['file_path'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" title="Open full photo">
                <img
                  src="<?= htmlspecialchars((string) $att['file_path'], ENT_QUOTES, 'UTF-8') ?>"
                  alt="<?= htmlspecialchars((string) ($att['original_name'] ?? 'Photo'), ENT_QUOTES, 'UTF-8') ?>"
                  style="width: 130px; height: 130px; object-fit: cover; border-radius: 8px; border: 1px solid #dce3eb; display: block;"
                >
              </a>
            <?php endif; ?>
          <?php endforeach; ?>
        </div>

        <?php foreach ($attachments as $att): ?>
          <?php if ($att['media_type'] === 'video'): ?>
            <div style="margin-top: 10px; max-width: 480px;">
              <video
                controls
                preload="metadata"
                style="width: 100%; border-radius: 8px; border: 1px solid #dce3eb; background: #000;"
              >
                <source src="<?= htmlspecialchars((string) $att['file_path'], ENT_QUOTES, 'UTF-8') ?>">
                Your browser does not support video playback.
              </video>
            </div>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if (!empty($repairAttachments)): ?>
      <div style="margin-top: 14px;">
        <strong>Repair Evidence (after repair):</strong>
        <div style="display: flex; gap: 10px; flex-wrap: wrap; margin-top: 8px;">
          <?php foreach ($repairAttachments as $att): ?>
            <a href="<?= htmlspecialchars((string) $att['file_path'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" title="Open full photo">
              <img
                src="<?= htmlspecialchars((string) $att['file_path'], ENT_QUOTES, 'UTF-8') ?>"
                alt="<?= htmlspecialchars((string) ($att['original_name'] ?? 'Repair photo'), ENT_QUOTES, 'UTF-8') ?>"
                style="width: 130px; height: 130px; object-fit: cover; border-radius: 8px; border: 2px solid #a7dcb8; display: block;"
              >
            </a>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>

    <?php if ($currentNote !== ''): ?>
      <div style="margin-top: 14px; padding: 12px 14px; border-radius: 8px; background: <?= $ticket['status'] === 'Invalid' ? '#fff2e7' : '#e8eff6' ?>; border: 1px solid <?= $ticket['status'] === 'Invalid' ? '#fdba74' : '#c5d6e8' ?>;">
        <strong><?= $ticket['status'] === 'Invalid' ? 'Rejection Notes:' : 'Notes / Repair Progress:' ?></strong><br>
        <div style="margin-top: 4px;"><?= nl2br(htmlspecialchars($currentNote, ENT_QUOTES, 'UTF-8')) ?></div>
      </div>
    <?php endif; ?>

    <?php if ($isReporter): ?>
      <div style="margin-top: 16px; display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="index.php" class="btn btn-secondary">Back to My Requests</a>
        <?php if ($canDelete): ?>
          <form
            method="POST"
            action=""
            style="margin: 0;"
            onsubmit="return confirm('Are you sure you want to delete this report? It will remain shown as deleted in red strikethrough.');"
          >
    <?= csrf_field() ?>
            <input type="hidden" name="delete_my_ticket" value="1">
            <button
              type="submit"
              style="background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5;"
            >
              Delete Report
            </button>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<?php if ($isFacilities && !$isDeleted && ($lockedInvalid || $isClosed)): ?>
  <div class="card">
    <h3 style="margin-top: 0;">Review, Assignment &amp; Status Update</h3>
    <div style="padding: 12px 14px; border-radius: 8px; background: #f5f7fa; border: 1px solid #dce3eb; color: #152232; font-size: 13.5px; line-height: 1.55;">
      <?php if ($lockedInvalid): ?>
        <strong>&#128274; Marked Invalid &mdash; locked.</strong><br>
        This report was reviewed as Invalid. The decision and the rejection notes can no longer be changed.
      <?php else: ?>
        <strong>&#128274; Closed &mdash; completed.</strong><br>
        This ticket has been closed. Priority, PIC, status and notes can no longer be changed.
      <?php endif; ?>
    </div>
    <div style="margin-top: 14px;">
      <a href="index.php" class="btn btn-secondary">Back to Console</a>
    </div>
  </div>

<?php elseif ($isFacilities && !$isDeleted): ?>
  <div class="card">
    <h3 style="margin-top: 0;"><?= $reviewLocked ? 'Assignment &amp; Status Update' : 'Review, Assignment &amp; Status Update' ?></h3>
    <form method="POST" action="" autocomplete="off" id="detailReviewForm" data-locked="<?= $reviewLocked ? '1' : '0' ?>">
    <?= csrf_field() ?>
      <?php if ($reviewLocked): ?>
        <input type="hidden" id="is_valid_report" name="is_valid_report" value="1">
      <?php else: ?>
        <div class="form-group">
          <label for="is_valid_report">Valid Report? *</label>
          <select id="is_valid_report" name="is_valid_report" autocomplete="off" required>
            <option value="" <?= $currentValid === '' ? 'selected' : '' ?>>-- Select Valid / Invalid --</option>
            <option value="1" <?= $currentValid === '1' ? 'selected' : '' ?>>Valid</option>
            <option value="0" <?= $currentValid === '0' ? 'selected' : '' ?>>Invalid</option>
          </select>
          <div style="font-size: 11.5px; color: #5b6d80; margin-top: 4px;">
            Once saved, the Valid / Invalid decision is locked. An Invalid report (and its notes) cannot be edited afterwards.
          </div>
        </div>
      <?php endif; ?>

      <div id="detailValidFields" style="display: <?= $currentValid === '1' ? 'block' : 'none' ?>;">
        <div class="form-group">
          <label for="priority">Priority *</label>
          <select id="priority" name="priority" autocomplete="off">
            <option value="" <?= $currentPriority === '' ? 'selected' : '' ?>>-- Select Priority --</option>
            <option value="Low" <?= $currentPriority === 'Low' ? 'selected' : '' ?>>Low</option>
            <option value="Medium" <?= $currentPriority === 'Medium' ? 'selected' : '' ?>>Medium</option>
            <option value="High" <?= $currentPriority === 'High' ? 'selected' : '' ?>>High</option>
          </select>
        </div>

        <div class="form-group">
          <label for="assigned_to">Assign Technician / PIC *</label>
          <select id="assigned_to" name="assigned_to" autocomplete="off">
            <option value="">-- Select Technician --</option>
            <?php foreach ($technicians as $tech): ?>
              <option value="<?= (int) $tech['id'] ?>" <?= $currentPic === (string) (int) $tech['id'] ? 'selected' : '' ?>>
                <?= htmlspecialchars((string) $tech['full_name'], ENT_QUOTES, 'UTF-8') ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-group">
          <label for="status">Status *</label>
          <select id="status" name="status" autocomplete="off">
            <?php foreach ($validProcessStatuses as $st): ?>
              <option value="<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>" <?= $currentStatus === $st ? 'selected' : '' ?>>
                <?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>
              </option>
            <?php endforeach; ?>
          </select>
          <?php if ((string) $ticket['status'] === 'Resolved'): ?>
            <div style="font-size: 11.5px; color: #5b6d80; margin-top: 4px;">
              The technician has resolved this ticket. Closing it is the final step &mdash; a closed ticket can no longer be changed.
            </div>
          <?php endif; ?>
        </div>
      </div>

      <div id="detailNotesGroup" class="form-group" style="display: <?= ($currentValid === '1' || $currentValid === '0') ? 'block' : 'none' ?>;">
        <label for="resolution_note" id="detail_note_label">
          <?= $currentValid === '0' ? 'Rejection Notes *' : 'Notes (Optional)' ?>
        </label>
        <textarea id="resolution_note" name="resolution_note" rows="3" placeholder="<?= $currentValid === '0' ? 'Explain why this report is rejected (e.g. duplicate of TCK-..., not a facility issue)' : 'Optional notes...' ?>"<?= $currentValid === '0' ? ' required' : '' ?>><?= htmlspecialchars($currentNote, ENT_QUOTES, 'UTF-8') ?></textarea>
      </div>

      <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <button type="submit" class="btn btn-accent">Save Changes</button>
        <a href="index.php" class="btn btn-secondary">Back to Console</a>
      </div>
    </form>
  </div>

  <script>
    (function () {
      const validSel = document.getElementById('is_valid_report');
      const validBox = document.getElementById('detailValidFields');
      const notesBox = document.getElementById('detailNotesGroup');
      const noteLbl = document.getElementById('detail_note_label');
      const prioSel = document.getElementById('priority');
      const picSel = document.getElementById('assigned_to');
      const statusSel = document.getElementById('status');
      const noteField = document.getElementById('resolution_note');

      function syncDetailFields() {
        if (!validSel) return;
        const v = validSel.value;
        if (v === '1') {
          validBox.style.display = 'block';
          notesBox.style.display = 'block';
          prioSel.required = true;
          picSel.required = true;
          statusSel.required = true;
          noteLbl.textContent = 'Notes (Optional)';
          noteField.required = false;
          noteField.placeholder = 'Optional notes...';
        } else if (v === '0') {
          validBox.style.display = 'none';
          notesBox.style.display = 'block';
          prioSel.required = false;
          picSel.required = false;
          statusSel.required = false;
          noteLbl.textContent = 'Rejection Notes *';
          noteField.required = true;
          noteField.placeholder = 'Explain why this report is rejected (e.g. duplicate of TCK-..., not a facility issue)';
        } else {
          validBox.style.display = 'none';
          notesBox.style.display = 'none';
          prioSel.required = false;
          picSel.required = false;
          statusSel.required = false;
          noteField.required = false;
        }
      }

      if (validSel) {
        validSel.addEventListener('change', syncDetailFields);
        syncDetailFields();
      }

      // First review: confirm before the decision is locked.
      const form = document.getElementById('detailReviewForm');
      if (form && form.getAttribute('data-locked') === '0') {
        form.addEventListener('submit', function (e) {
          const label = validSel.value === '0' ? 'INVALID' : 'VALID';
          const extra = validSel.value === '0' ? ' The rejection notes will also be locked.' : '';
          if (!window.confirm('Save this report as ' + label + '? This decision cannot be changed later.' + extra)) {
            e.preventDefault();
          }
        });
      }
    })();
  </script>

<?php elseif ($isTechnician && !$isDeleted && $isClosed): ?>
  <div class="card">
    <div style="padding: 12px 14px; border-radius: 8px; background: #f5f7fa; border: 1px solid #dce3eb; font-size: 13.5px;">
      <strong>&#128274; Closed &mdash; completed.</strong> This task has been closed by Facilities Staff.
    </div>
    <div style="margin-top: 14px;"><a href="index.php" class="btn btn-secondary">Back to Tasks</a></div>
  </div>

<?php elseif ($isTechnician && !$isDeleted): ?>
  <div class="card">
    <h3 style="margin-top: 0;">Update Repair Progress</h3>
    <form method="POST" action="" enctype="multipart/form-data" id="techForm">
    <?= csrf_field() ?>
      <div class="form-group">
        <label for="tech_status">Task Status</label>
        <select id="tech_status" name="status">
          <?php foreach ($techStatuses as $st): ?>
            <option value="<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>" <?= ($preselectResolve ? $st === 'Resolved' : $ticket['status'] === $st) ? 'selected' : '' ?>>
              <?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-group">
        <label for="tech_note">Repair Progress Notes (Optional)</label>
        <textarea id="tech_note" name="resolution_note" rows="3" placeholder="Update on-site repair progress..."><?= htmlspecialchars($currentNote, ENT_QUOTES, 'UTF-8') ?></textarea>
      </div>

      <?php $repairLeft = MAX_REPAIR_PHOTOS - count($repairAttachments); ?>
      <div class="form-group">
        <label for="repair_photos">
          Repair Photos (after repair)
          <span id="repairRequiredMark" style="color: #b91c1c; display: none;">*</span>
        </label>
        <?php if ($repairLeft > 0): ?>
          <input type="file" id="repair_photos" name="repair_photos[]" accept="image/jpeg,image/png,image/webp,image/gif" multiple data-max="<?= (int) $repairLeft ?>">
        <?php endif; ?>
        <div style="font-size: 11.5px; color: #5b6d80; margin-top: 4px;">
          <?= count($repairAttachments) ?> of <?= MAX_REPAIR_PHOTOS ?> uploaded. JPG, PNG, WEBP or GIF, max 8 MB each.
          At least 1 photo is required before marking the task <strong>Resolved</strong>.
        </div>
      </div>

      <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <button type="submit" class="btn btn-accent">Save Progress</button>
        <a href="index.php" class="btn btn-secondary">Back to Tasks</a>
      </div>
    </form>
  </div>

  <script>
    (function () {
      var statusSel = document.getElementById('tech_status');
      var fileInput = document.getElementById('repair_photos');
      var mark = document.getElementById('repairRequiredMark');
      var existing = <?= count($repairAttachments) ?>;
      function sync() {
        var needs = statusSel.value === 'Resolved' && existing === 0;
        mark.style.display = statusSel.value === 'Resolved' ? 'inline' : 'none';
        if (fileInput) fileInput.required = needs;
      }
      statusSel.addEventListener('change', sync);
      sync();
      if (fileInput) {
        fileInput.addEventListener('change', function () {
          var max = parseInt(fileInput.getAttribute('data-max'), 10);
          if (fileInput.files.length > max) {
            alert('You can add at most ' + max + ' more photo(s).');
            fileInput.value = '';
          }
        });
      }
      <?php if ($preselectResolve): ?>
        if (fileInput) fileInput.focus();
      <?php endif; ?>
    })();
  </script>
<?php endif; ?>

<div class="card">
  <h3 style="margin-top: 0;">Timeline</h3>
  <ol style="list-style: none; margin: 0; padding: 0;">
    <?php foreach (array_reverse($timeline) as $i => $ev): ?>
      <?php
      $dotColor = match ($ev['event']) {
          'deleted' => '#b91c1c',
          'repair_photos' => '#17663a',
          'reviewed', 'status' => '#d96612',
          default => '#173f66',
      };
      ?>
      <li style="display: flex; gap: 12px; position: relative; padding-bottom: 14px;">
        <div style="display: flex; flex-direction: column; align-items: center; flex-shrink: 0;">
          <span style="width: 11px; height: 11px; border-radius: 50%; background: <?= $dotColor ?>; margin-top: 4px;"></span>
          <?php if ($i < count($timeline) - 1): ?>
            <span style="flex: 1; width: 2px; background: #dce3eb; margin-top: 4px;"></span>
          <?php endif; ?>
        </div>
        <div style="min-width: 0;">
          <div style="font-size: 13.5px; font-weight: 600; color: #152232;"><?= htmlspecialchars($ev['text'], ENT_QUOTES, 'UTF-8') ?></div>
          <div style="font-size: 11.5px; color: #5b6d80; margin-top: 2px;">
            <?= htmlspecialchars(date('d M Y, H:i', strtotime($ev['at']) ?: time()), ENT_QUOTES, 'UTF-8') ?>
            &bull; <?= htmlspecialchars($ev['who'], ENT_QUOTES, 'UTF-8') ?>
          </div>
          <?php if ($ev['note'] !== null && $ev['note'] !== ''): ?>
            <div style="font-size: 12.5px; color: #152232; background: #f5f7fa; border-radius: 6px; padding: 6px 10px; margin-top: 6px; white-space: pre-line;"><?= htmlspecialchars($ev['note'], ENT_QUOTES, 'UTF-8') ?></div>
          <?php endif; ?>
        </div>
      </li>
    <?php endforeach; ?>
  </ol>
</div>

<?php
render_footer(true);