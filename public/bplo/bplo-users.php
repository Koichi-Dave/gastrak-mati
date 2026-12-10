<?php
/**
 * BPLO Portal — Module 7.1: BPLO User Accounts Management
 * Owner: Developer 3 (Dave)
 *
 * Every BPLO account holds full Administrator privileges (no separate restricted role).
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/audit_logger.php';

$bploUser = requireBplo();
$pdo = getDB();

/**
 * Generate a secure random >= 8-character alphanumeric password containing
 * at least one letter and one digit.
 */
function generateBploTempPassword(int $length = 12): string
{
    $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    $digits = '23456789';
    $all = $letters . $digits;

    $chars = [
        $letters[random_int(0, strlen($letters) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
    ];

    for ($i = 2; $i < $length; $i++) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }

    // Fisher-Yates shuffle using CSPRNG
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }

    return implode('', $chars);
}

/**
 * Inspect bplo_users columns to stay compatible with schema variants.
 *
 * @return array<int, string>
 */
function getBploUserColumns(PDO $pdo): array
{
    $stmt = $pdo->query('SHOW COLUMNS FROM `bplo_users`');
    return $stmt ? array_map(static fn(array $c): string => strtolower((string) $c['Field']), $stmt->fetchAll()) : [];
}

$bploCols = getBploUserColumns($pdo);
$hasStatusCol = in_array('status', $bploCols, true);
$hasIsActiveCol = in_array('is_active', $bploCols, true);
$hasRoleCol = in_array('role', $bploCols, true);
$hasCreatedByCol = in_array('created_by', $bploCols, true);
$hasFailedLoginCol = in_array('failed_login_attempts', $bploCols, true);
$hasFailedShortCol = in_array('failed_attempts', $bploCols, true);

$isRowActive = static function (array $row) use ($hasStatusCol, $hasIsActiveCol): bool {
    if ($hasStatusCol && isset($row['status'])) {
        return strtolower((string) $row['status']) === 'active';
    }
    if ($hasIsActiveCol) {
        return !empty($row['is_active']);
    }
    return true;
};

$errors = [];
$fullNameInput = '';
$emailInput = '';

if (isPost()) {
    $token = $_POST['csrf_token'] ?? null;
    $postAction = (string) ($_POST['action'] ?? '');

    if (!verifyCsrfToken($token)) {
        $errors[] = 'Invalid security token. Please refresh the page and try again.';
    } elseif ($postAction === 'create') {
        $fullNameInput = trim((string) ($_POST['full_name'] ?? ''));
        $emailInput = strtolower(trim((string) ($_POST['email'] ?? '')));

        if ($fullNameInput === '' || strlen($fullNameInput) > 120) {
            $errors[] = 'Full Name is required and must be 120 characters or fewer.';
        }
        if ($emailInput === '' || !filter_var($emailInput, FILTER_VALIDATE_EMAIL) || strlen($emailInput) > 150) {
            $errors[] = 'A valid BPLO email address is required.';
        }

        if ($errors === []) {
            $dupStmt = $pdo->prepare('SELECT id FROM bplo_users WHERE email = :email LIMIT 1');
            $dupStmt->execute([':email' => $emailInput]);
            if ($dupStmt->fetch()) {
                $errors[] = 'An account with that email address already exists.';
            }
        }

        if ($errors === []) {
            $tempPass = generateBploTempPassword(12);
            $passwordHash = password_hash($tempPass, PASSWORD_DEFAULT);

            $insertCols = ['full_name', 'email', 'password_hash', 'must_change_password'];
            $insertVals = [':full_name', ':email', ':password_hash', '1'];
            $params = [
                ':full_name'     => $fullNameInput,
                ':email'         => $emailInput,
                ':password_hash' => $passwordHash,
            ];

            if ($hasRoleCol) {
                $insertCols[] = 'role';
                $insertVals[] = ':role';
                $params[':role'] = 'super_admin';
            }
            if ($hasStatusCol) {
                $insertCols[] = 'status';
                $insertVals[] = ':status';
                $params[':status'] = 'Active';
            }
            if ($hasIsActiveCol) {
                $insertCols[] = 'is_active';
                $insertVals[] = '1';
            }
            if ($hasCreatedByCol) {
                $insertCols[] = 'created_by';
                $insertVals[] = ':created_by';
                $params[':created_by'] = (int) $bploUser['id'];
            }

            $sql = sprintf(
                'INSERT INTO bplo_users (%s) VALUES (%s)',
                implode(', ', $insertCols),
                implode(', ', $insertVals)
            );
            $insertStmt = $pdo->prepare($sql);
            $insertStmt->execute($params);
            $newUserId = (int) $pdo->lastInsertId();

            logActivity(
                $pdo,
                'bplo_user',
                (int) $bploUser['id'],
                'BPLO Admin Created',
                sprintf('Created BPLO Administrator #%d: %s (%s) with temporary password.', $newUserId, $fullNameInput, $emailInput)
            );

            $_SESSION['_bplo_temp_password_notice'] = [
                'type'      => 'created',
                'full_name' => $fullNameInput,
                'email'     => $emailInput,
                'password'  => $tempPass,
            ];

            setFlash('success', "BPLO Administrator account created for {$fullNameInput}.");
            redirect(BASE_URL . '/bplo/bplo-users.php');
        }
    } elseif ($postAction === 'toggle_status') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        if ($targetId <= 0) {
            $errors[] = 'Invalid BPLO account selected.';
        } else {
            $stmt = $pdo->prepare('SELECT * FROM bplo_users WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $targetId]);
            $target = $stmt->fetch();

            if (!$target) {
                $errors[] = 'Target BPLO account was not found.';
            } else {
                $currentlyActive = $isRowActive($target);
                $willDeactivate = $currentlyActive;

                if ($willDeactivate && $targetId === (int) $bploUser['id']) {
                    $errors[] = 'You cannot deactivate your own currently signed-in BPLO account.';
                } elseif ($willDeactivate) {
                    $activeConds = [];
                    if ($hasStatusCol) {
                        $activeConds[] = "status = 'Active'";
                    } elseif ($hasIsActiveCol) {
                        $activeConds[] = 'is_active = 1';
                    }
                    $activeWhere = $activeConds !== [] ? implode(' AND ', $activeConds) : '1 = 1';
                    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM bplo_users WHERE {$activeWhere} AND id != :id");
                    $countStmt->execute([':id' => $targetId]);
                    $otherActiveCount = (int) $countStmt->fetchColumn();

                    if ($otherActiveCount === 0) {
                        $errors[] = 'Cannot deactivate the last remaining Active BPLO Administrator account.';
                    }
                }

                if ($errors === []) {
                    $newActive = !$currentlyActive;
                    $setParts = [];
                    $params = [':id' => $targetId];

                    if ($hasStatusCol) {
                        $setParts[] = 'status = :status';
                        $params[':status'] = $newActive ? 'Active' : 'Deactivated';
                    }
                    if ($hasIsActiveCol) {
                        $setParts[] = 'is_active = :is_active';
                        $params[':is_active'] = $newActive ? 1 : 0;
                    }

                    if ($setParts !== []) {
                        $updateStmt = $pdo->prepare('UPDATE bplo_users SET ' . implode(', ', $setParts) . ' WHERE id = :id');
                        $updateStmt->execute($params);
                    }

                    $newLabel = $newActive ? 'Active' : 'Deactivated';
                    logActivity(
                        $pdo,
                        'bplo_user',
                        (int) $bploUser['id'],
                        'BPLO Admin Status Updated',
                        sprintf('Set BPLO account #%d (%s) status to %s.', $targetId, (string) $target['email'], $newLabel)
                    );

                    setFlash('success', "Account {$target['email']} is now {$newLabel}.");
                    redirect(BASE_URL . '/bplo/bplo-users.php');
                }
            }
        }
    } elseif ($postAction === 'unlock') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        if ($targetId <= 0) {
            $errors[] = 'Invalid BPLO account selected.';
        } else {
            $stmt = $pdo->prepare('SELECT id, email FROM bplo_users WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $targetId]);
            $target = $stmt->fetch();

            if (!$target) {
                $errors[] = 'Target BPLO account was not found.';
            } else {
                $setParts = ['locked_until = NULL'];
                if ($hasFailedLoginCol) {
                    $setParts[] = 'failed_login_attempts = 0';
                }
                if ($hasFailedShortCol) {
                    $setParts[] = 'failed_attempts = 0';
                }

                $updateStmt = $pdo->prepare('UPDATE bplo_users SET ' . implode(', ', $setParts) . ' WHERE id = :id');
                $updateStmt->execute([':id' => $targetId]);

                logActivity(
                    $pdo,
                    'bplo_user',
                    (int) $bploUser['id'],
                    'BPLO Lockout Cleared',
                    sprintf('Cleared login lockout for BPLO account #%d (%s).', $targetId, (string) $target['email'])
                );

                setFlash('success', "Login lockout cleared for {$target['email']}.");
                redirect(BASE_URL . '/bplo/bplo-users.php');
            }
        }
    } elseif ($postAction === 'reset_password') {
        $targetId = (int) ($_POST['user_id'] ?? 0);
        if ($targetId <= 0) {
            $errors[] = 'Invalid BPLO account selected.';
        } else {
            $stmt = $pdo->prepare('SELECT id, full_name, email FROM bplo_users WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $targetId]);
            $target = $stmt->fetch();

            if (!$target) {
                $errors[] = 'Target BPLO account was not found.';
            } else {
                $tempPass = generateBploTempPassword(12);
                $passwordHash = password_hash($tempPass, PASSWORD_DEFAULT);

                $setParts = [
                    'password_hash = :password_hash',
                    'must_change_password = 1',
                    'locked_until = NULL',
                ];
                if ($hasFailedLoginCol) {
                    $setParts[] = 'failed_login_attempts = 0';
                }
                if ($hasFailedShortCol) {
                    $setParts[] = 'failed_attempts = 0';
                }

                $updateStmt = $pdo->prepare('UPDATE bplo_users SET ' . implode(', ', $setParts) . ' WHERE id = :id');
                $updateStmt->execute([
                    ':password_hash' => $passwordHash,
                    ':id'            => $targetId,
                ]);

                logActivity(
                    $pdo,
                    'bplo_user',
                    (int) $bploUser['id'],
                    'BPLO Temp Password Reset',
                    sprintf('Issued temporary password reset for BPLO account #%d (%s).', $targetId, (string) $target['email'])
                );

                $_SESSION['_bplo_temp_password_notice'] = [
                    'type'      => 'reset',
                    'full_name' => (string) $target['full_name'],
                    'email'     => (string) $target['email'],
                    'password'  => $tempPass,
                ];

                setFlash('success', "Temporary password reset issued for {$target['email']}.");
                redirect(BASE_URL . '/bplo/bplo-users.php');
            }
        }
    }
}

$oneTimeNotice = $_SESSION['_bplo_temp_password_notice'] ?? null;
unset($_SESSION['_bplo_temp_password_notice']);

$usersStmt = $pdo->query('SELECT * FROM bplo_users ORDER BY id ASC');
$bploUsersList = $usersStmt ? $usersStmt->fetchAll() : [];

$activeCount = 0;
foreach ($bploUsersList as $u) {
    if ($isRowActive($u)) {
        $activeCount++;
    }
}

$pageTitle = 'BPLO User Accounts';
$activeNav = 'bplo-users';
require __DIR__ . '/_layout_top.php';
?>

<?php if ($oneTimeNotice !== null && is_array($oneTimeNotice)): ?>
  <div class="bplo-temp-pass-box" role="status">
    <strong>
      <?= ($oneTimeNotice['type'] ?? '') === 'reset'
          ? 'One-Time Temporary Password Reset Issued'
          : 'One-Time Temporary Password Generated' ?>
    </strong>
    <div>
      Copy and securely share this temporary password for
      <strong><?= e((string) $oneTimeNotice['full_name']) ?></strong>
      (<?= e((string) $oneTimeNotice['email']) ?>). It is shown only once:
    </div>
    <div class="bplo-temp-pass-code"><?= e((string) $oneTimeNotice['password']) ?></div>
  </div>
<?php endif; ?>

<?php if ($errors !== []): ?>
  <div class="alert alert-danger" role="alert">
    <ul style="margin:0; padding-left:18px;">
      <?php foreach ($errors as $err): ?>
        <li><?= e($err) ?></li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php endif; ?>

<!-- Create BPLO Administrator -->
<section class="bplo-card">
  <div class="bplo-card-header">
    <h2 class="bplo-card-title">Create BPLO Administrator</h2>
    <span class="bplo-badge badge-active">Full Administrator Privileges</span>
  </div>

  <p class="text-muted" style="margin-top:0;">
    Every BPLO account holds full Administrator access. A random alphanumeric temporary password
    (&ge; 8 characters) is generated automatically and must be changed on first sign-in.
  </p>

  <form method="post" action="">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="create">

    <div class="bplo-form-grid">
      <div class="form-group" style="margin-bottom:0;">
        <label class="form-label" for="full_name">Full Name</label>
        <input
          class="form-control"
          type="text"
          id="full_name"
          name="full_name"
          maxlength="120"
          value="<?= e($fullNameInput) ?>"
          placeholder="e.g. Engr. Maria Clara Santos"
          required
        >
      </div>

      <div class="form-group" style="margin-bottom:0;">
        <label class="form-label" for="email">BPLO Email Address</label>
        <input
          class="form-control"
          type="email"
          id="email"
          name="email"
          maxlength="150"
          value="<?= e($emailInput) ?>"
          placeholder="e.g. bplo.staff@mati.gov.ph"
          required
        >
      </div>

      <div>
        <button class="btn btn-primary" type="submit" style="width:100%;">
          Create Administrator Account
        </button>
      </div>
    </div>
  </form>
</section>

<!-- BPLO Administrators Directory -->
<section class="bplo-card">
  <div class="bplo-card-header">
    <h2 class="bplo-card-title">BPLO Administrator Accounts (<?= e((string) count($bploUsersList)) ?>)</h2>
    <span class="text-muted"><?= e((string) $activeCount) ?> Active &middot; Account deletion disabled (audit preservation)</span>
  </div>

  <?php if ($bploUsersList === []): ?>
    <div class="bplo-empty-state">No BPLO accounts found.</div>
  <?php else: ?>
    <div class="bplo-table-wrap">
      <table class="bplo-table">
        <thead>
            <tr>
              <th style="width:16%; white-space: nowrap;">Full Name</th>
              <th style="width:20%; white-space: nowrap;">Email</th>
              <th style="width:9%; white-space: nowrap;">Status</th>
              <th style="width:11%; white-space: nowrap;">Password Gate</th>
              <th style="width:11%; white-space: nowrap;">Lockout Status</th>
              <th style="width:14%; white-space: nowrap;">Last Login</th>
              <th style="width:19%; white-space: nowrap; padding-right: 20px;">Governance Actions</th>
            </tr>
        </thead>
        <tbody>
          <?php foreach ($bploUsersList as $row): ?>
            <?php
              $rowId = (int) $row['id'];
              $rowActive = $isRowActive($row);
              $isSelf = ($rowId === (int) $bploUser['id']);
              $isLastActive = ($rowActive && $activeCount <= 1);
              $mustChange = !empty($row['must_change_password']);
              $lockedUntil = $row['locked_until'] ?? null;
              $isLockedNow = !empty($lockedUntil) && strtotime((string) $lockedUntil) > time();
              $failedAttempts = (int) ($row['failed_login_attempts'] ?? $row['failed_attempts'] ?? 0);
              $lastLogin = $row['last_login_at'] ?? null;
            ?>
            <tr>
              <td>
                <strong><?= e((string) $row['full_name']) ?></strong>
                <?php if ($isSelf): ?>
                  <span class="bplo-badge badge-submitted" style="margin-left:6px;">You</span>
                <?php endif; ?>
              </td>
              <td style="word-break: break-word;"><?= e((string) $row['email']) ?></td>
              <td style="white-space: nowrap;">
                <span class="bplo-badge <?= $rowActive ? 'badge-active' : 'badge-inactive' ?>">
                  <?= $rowActive ? 'Active' : 'Deactivated' ?>
                </span>
              </td>
              <td style="white-space: nowrap;">
                <?php if ($mustChange): ?>
                  <span class="bplo-badge badge-under-review">Must Change Password</span>
                <?php else: ?>
                  <span class="bplo-badge badge-updated">Cleared</span>
                <?php endif; ?>
              </td>
              <td style="white-space: nowrap;">
                <?php if ($isLockedNow): ?>
                  <span class="bplo-badge badge-outdated">
                    Locked until <?= e(date('M j, g:i A', strtotime((string) $lockedUntil))) ?>
                  </span>
                <?php elseif ($failedAttempts > 0): ?>
                  <span class="bplo-badge badge-under-review">
                    <?= e((string) $failedAttempts) ?> failed attempt(s)
                  </span>
                <?php else: ?>
                  <span class="bplo-badge badge-active">Unlocked</span>
                <?php endif; ?>
              </td>
              <td style="white-space:nowrap;">
                <?= !empty($lastLogin) ? e(date('M j, Y g:i A', strtotime((string) $lastLogin))) : 'Never' ?>
              </td>
              <td style="padding-right: 20px;">
                <div class="bplo-inline-actions">
                  <?php if (!$isSelf && !$isLastActive): ?>
                    <form method="post" action="" style="display:inline;">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="toggle_status">
                      <input type="hidden" name="user_id" value="<?= e((string) $rowId) ?>">
                      <button
                        type="submit"
                        class="bplo-btn-sm <?= $rowActive ? 'bplo-btn-sm-danger' : 'bplo-btn-sm-success' ?>"
                        data-confirm="<?= e(($rowActive ? 'Deactivate' : 'Reactivate') . ' account ' . $row['email'] . '?') ?>"
                        style="white-space: nowrap;"
                      >
                        <?= $rowActive ? 'Deactivate' : 'Activate' ?>
                      </button>
                    </form>
                  <?php elseif ($rowActive): ?>
                    <span class="text-muted" style="font-size:0.76rem;">
                      <?= $isSelf ? 'Self-protected' : 'Last active' ?>
                    </span>
                  <?php endif; ?>

                  <?php if ($isLockedNow || $failedAttempts > 0): ?>
                    <form method="post" action="" style="display:inline;">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="unlock">
                      <input type="hidden" name="user_id" value="<?= e((string) $rowId) ?>">
                      <button
                        type="submit"
                        class="bplo-btn-sm bplo-btn-sm-warning"
                        data-confirm="<?= e('Clear login lockout for ' . $row['email'] . '?') ?>"
                        style="white-space: nowrap;"
                      >
                        Clear Lockout
                      </button>
                    </form>
                  <?php endif; ?>

                  <form method="post" action="" style="display:inline;">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="reset_password">
                    <input type="hidden" name="user_id" value="<?= e((string) $rowId) ?>">
                      <button
                        type="submit"
                        class="bplo-btn-sm"
                        data-confirm="<?= e('Generate a new temporary password and enforce reset for ' . $row['email'] . '?') ?>"
                        style="white-space: nowrap;"
                      >
                        Reset Temp Password
                      </button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<?php require __DIR__ . '/_layout_bottom.php'; ?>
