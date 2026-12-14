<?php
/**
 * BPLO REST API — Station Announcements (JSON CRUD)
 * Endpoint: /public/bplo/api/announcements.php[?id=<int>]
 *
 * HTTP methods: GET (read list/single), POST (create), PUT/PATCH (update),
 * DELETE (remove). Announcements are station-only; bplo_users are never
 * deleted here (governance rule: BPLO accounts are non-deletable).
 *
 * Authentication: X-API-Key header validated via hash_equals() against
 * API_SECRET_KEY (.env), or an active BPLO session + X-CSRF-Token header.
 * Every mutation is logged to activity_logs with actor_type = 'bplo_user'.
 * All writes use PDO prepared statements (ATTR_EMULATE_PREPARES = false).
 *
 * @pattern Structural — Facade (uses api_guard middleware)
 * @pattern Creational — Singleton (DatabaseConnection via getDB())
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/includes/api_guard.php';
require_once dirname(__DIR__, 3) . '/includes/audit_logger.php';
require_once dirname(__DIR__, 3) . '/includes/functions.php';
require_once dirname(__DIR__, 3) . '/includes/notifications.php';

// Enforce allowed HTTP methods + JSON responses + JSON Content-Type on mutating methods.
requireHttpMethod(['GET', 'POST', 'PUT', 'PATCH', 'DELETE']);

// API Key authentication (or session + CSRF for browser clients). Returns 401 when missing/invalid.
$auth = requireApiAuth('bplo');
$pdo = getDB();
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$actorId = (int) ($auth['user']['id'] ?? 0);

if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
    if ($auth['auth_type'] === 'api_key') {
        $configuredActorId = trim((string) ($_ENV['API_ACTOR_USER_ID'] ?? getenv('API_ACTOR_USER_ID') ?: ''));
        if ($configuredActorId === '') {
            $configuredActorId = trim((string) ($_ENV['BPLO_API_ACTOR_ID'] ?? getenv('BPLO_API_ACTOR_ID') ?: ''));
        }

        if ($configuredActorId !== '') {
            $validatedActorId = filter_var(
                $configuredActorId,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($validatedActorId === false) {
                apiError('The configured BPLO API actor ID must be a positive integer.', 500);
            }
            $actorId = (int) $validatedActorId;
        } else {
            initSession();
            $sessionUser = $_SESSION['bplo_user'] ?? null;
            $actorId = is_array($sessionUser) ? (int) ($sessionUser['id'] ?? 0) : 0;
            if ($actorId <= 0) {
                apiError(
                    'A BPLO API actor ID must be configured or an authenticated BPLO session must be present.',
                    403
                );
            }
        }
    } elseif ($actorId <= 0) {
        apiError('The authenticated BPLO user ID is missing.', 403);
    }

    $actorStmt = $pdo->prepare(
        'SELECT id FROM bplo_users WHERE id = :id AND is_active = 1 LIMIT 1'
    );
    $actorStmt->execute([':id' => $actorId]);
    if ($actorStmt->fetchColumn() === false) {
        apiError(
            $auth['auth_type'] === 'api_key'
                ? 'The configured or session BPLO API actor is not an active BPLO user.'
                : 'The authenticated BPLO user is no longer active.',
            403
        );
    }
}

$idInput = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

header('Content-Type: application/json; charset=utf-8');

/**
 * Fetch announcements columns compatibly with schema variants.
 */
function announcementColumns(PDO $pdo): array
{
    $cols = [];
    $stmt = $pdo->query('SHOW COLUMNS FROM `announcements`');
    if ($stmt) {
        foreach ($stmt->fetchAll() as $col) {
            $cols[] = strtolower((string) $col['Field']);
        }
    }
    return $cols;
}

// ---------------------------------------------------------------------------
// GET — Read (list or single record by ?id=)
// ---------------------------------------------------------------------------
if ($method === 'GET') {
    $annCols = announcementColumns($pdo);
    $hasTargetAudience = in_array('target_audience', $annCols, true);
    $hasPublishedAt = in_array('published_at', $annCols, true);
    $orderCol = $hasPublishedAt ? 'a.published_at' : 'a.created_at';

    if ($idInput !== false && $idInput !== null && $idInput > 0) {
        $stmt = $pdo->prepare(
            'SELECT a.id, a.title, a.body, a.target_audience, a.target_station_id,
                    a.created_by_bplo_id, a.created_at, ' . ($hasPublishedAt ? 'a.published_at,' : 'a.created_at AS published_at,') . '
                    bu.full_name AS author_name, bu.email AS author_email
             FROM announcements a
             LEFT JOIN bplo_users bu ON bu.id = a.created_by_bplo_id
             WHERE a.id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $idInput]);
        $record = $stmt->fetch();
        if ($record === false) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Announcement not found.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        apiSuccess(['announcement' => $record], 200);
    }

    $stmt = $pdo->query(
        'SELECT a.id, a.title, a.body, a.target_audience, a.target_station_id,
                a.created_by_bplo_id, a.created_at, ' . ($hasPublishedAt ? 'a.published_at,' : 'a.created_at AS published_at,') . '
                bu.full_name AS author_name, bu.email AS author_email
         FROM announcements a
         LEFT JOIN bplo_users bu ON bu.id = a.created_by_bplo_id'
        . ($hasTargetAudience ? " WHERE a.target_audience = 'stations_only'" : '')
        . ' ORDER BY ' . $orderCol . ' DESC, a.id DESC'
    );
    apiSuccess(['announcements' => $stmt->fetchAll()], 200);
}

// ---------------------------------------------------------------------------
// POST — Create (validate JSON payload, insert new announcement)
// ---------------------------------------------------------------------------
if ($method === 'POST') {
    $payload = getJsonInput(true);
    $title = trim((string) ($payload['title'] ?? ''));
    $body = trim((string) ($payload['body'] ?? $payload['message'] ?? ''));
    $targetAudience = (string) ($payload['target_audience'] ?? 'stations_only');

    $errors = [];
    if ($title === '' || strlen($title) > 180) {
        $errors[] = 'title is required and must be 180 characters or fewer.';
    }
    if ($body === '') {
        $errors[] = 'body is required.';
    }
    if (!in_array($targetAudience, ['stations_only', 'all'], true)) {
        $errors[] = 'target_audience must be stations_only or all.';
    }
    if ($errors !== []) {
        apiError('Validation failed.', 400, $errors);
    }

    $stmt = $pdo->prepare(
        'INSERT INTO announcements
            (title, body, target_audience, created_by_bplo_id, published_at, created_at)
         VALUES
            (:title, :body, :target_audience, :created_by_bplo_id, NOW(), NOW())'
    );
    $stmt->execute([
        ':title'             => $title,
        ':body'              => $body,
        ':target_audience'   => $targetAudience,
        ':created_by_bplo_id'=> $actorId > 0 ? $actorId : null,
    ]);
    $newId = (int) $pdo->lastInsertId();

    logActivity(
        $pdo,
        'bplo_user',
        $actorId,
        'API: Announcement Created',
        sprintf('Created station announcement #%d: %s via %s auth.', $newId, $title, $auth['auth_type'])
    );

    http_response_code(201);
    echo json_encode([
        'success' => true,
        'data'    => ['id' => $newId, 'title' => $title, 'body' => $body, 'target_audience' => $targetAudience],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------------------------------------------------------------------------
// PUT / PATCH — Update existing announcement by ?id=
// ---------------------------------------------------------------------------
if ($method === 'PUT' || $method === 'PATCH') {
    if ($idInput === false || $idInput === null || $idInput <= 0) {
        apiError('Announcement ID is required (?id=).', 400);
    }

    $payload = getJsonInput(true);
    $title = isset($payload['title']) ? trim((string) $payload['title']) : null;
    $body = isset($payload['body']) || isset($payload['message']) ? trim((string) ($payload['body'] ?? $payload['message'] ?? '')) : null;
    $targetAudience = isset($payload['target_audience']) ? (string) $payload['target_audience'] : null;

    $errors = [];
    if ($title !== null && ($title === '' || strlen($title) > 180)) {
        $errors[] = 'title must be 180 characters or fewer.';
    }
    if ($body !== null && $body === '') {
        $errors[] = 'body must not be empty.';
    }
    if ($targetAudience !== null && !in_array($targetAudience, ['stations_only', 'all'], true)) {
        $errors[] = 'target_audience must be stations_only or all.';
    }
    if ($errors !== []) {
        apiError('Validation failed.', 400, $errors);
    }

    $stmt = $pdo->prepare('SELECT id FROM announcements WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $idInput]);
    if ($stmt->fetch() === false) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Announcement not found.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $sets = [];
    $params = [':id' => $idInput];
    if ($title !== null) {
        $sets[] = 'title = :title';
        $params[':title'] = $title;
    }
    if ($body !== null) {
        $sets[] = 'body = :body';
        $params[':body'] = $body;
    }
    if ($targetAudience !== null) {
        $sets[] = 'target_audience = :target_audience';
        $params[':target_audience'] = $targetAudience;
    }

    if ($sets !== []) {
        $update = $pdo->prepare('UPDATE announcements SET ' . implode(', ', $sets) . ' WHERE id = :id');
        $update->execute($params);
    }

    logActivity(
        $pdo,
        'bplo_user',
        $actorId,
        'API: Announcement Updated',
        sprintf('Updated station announcement #%d via %s auth.', $idInput, $auth['auth_type'])
    );

    apiSuccess(['announcement' => ['id' => $idInput, 'updated' => true]], 200);
}

// ---------------------------------------------------------------------------
// DELETE — Delete announcement by ?id= (bplo_users never deletable here)
// ---------------------------------------------------------------------------
if ($method === 'DELETE') {
    if ($idInput === false || $idInput === null || $idInput <= 0) {
        apiError('Announcement ID is required (?id=).', 400);
    }

    try {
        $deletedAnnouncement = deleteStationAnnouncementAndNotifications($pdo, $idInput, $actorId);
    } catch (Throwable $e) {
        error_log('Station announcement API deletion failed: ' . $e->getMessage());
        apiError('Unable to delete the announcement and its station notifications.', 500);
    }

    if ($deletedAnnouncement === null) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Announcement not found.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    apiSuccess([
        'announcement' => [
            'id' => $deletedAnnouncement['id'],
            'deleted' => true,
            'notifications_deleted' => $deletedAnnouncement['notifications_deleted'],
        ],
    ], 200);
}
