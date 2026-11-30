<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/record-validation.php';
require __DIR__ . '/case-selection.php';
require __DIR__ . '/block-identities.php';
require __DIR__ . '/edit-permissions.php';
require __DIR__ . '/instructor-recovery.php';

function validateContactNumberInput($value, string $label = 'Contact number'): void
{
    $contactNumber = trim((string)($value ?? ''));
    if ($contactNumber !== '' && !preg_match('/^\d{11}$/', $contactNumber)) {
        respond(['ok' => false, 'message' => $label . ' must contain exactly 11 digits.'], 422);
    }
}

function messageContainsInappropriateLanguage(string $message): bool
{
    $normalized = strtolower(trim($message));
    $terms = [
        'asshole', 'bastard', 'bitch', 'bullshit', 'dick', 'fuck', 'fucking',
        'gago', 'gagi', 'gaga', 'pakyu', 'putangina', 'putang ina', 'puta',
        'shit', 'tanga', 'bobo', 'ulol',
    ];
    foreach ($terms as $term) {
        if (preg_match('/(?<![a-z])' . preg_quote($term, '/') . '(?![a-z])/i', $normalized)) return true;
    }
    return false;
}

function rejectInappropriateMessage(string $message): void
{
    if (messageContainsInappropriateLanguage($message)) {
        respond([
            'ok' => false,
            'code' => 'inappropriate_message',
            'message' => 'Please revise your message. Inappropriate language is not allowed.',
        ], 422);
    }
}

function ensureInstructorCaseAccess(array $user, array $case): void
{
    if ($user['role'] === 'instructor' && (string)($case['instructor_uid'] ?? '') !== (string)$user['user_uid']) {
        respond(['ok' => false, 'message' => 'This clinical record is assigned to another instructor.'], 403);
    }
}

function normalizedCaseNumber(string $value): string
{
    $value = strtoupper(trim($value));
    return preg_replace('/[^A-Z0-9]+/', '-', $value) ?? $value;
}

function caseNumbersMatch(string $requested, string $stored): bool
{
    $requested = normalizedCaseNumber($requested);
    $stored = normalizedCaseNumber($stored);
    if ($requested === '' || $stored === '') return false;
    return $requested === $stored;
}

function instructorOwnsEditRequest(PDO $pdo, array $request, string $instructorUid): bool
{
    $identity = json_decode((string)($request['record_identity'] ?? ''), true);
    if (is_array($identity) && $identity) {
        [$where, $params] = caseMutationSelection('resolve', $identity, (string)$request['student_id']);
        $stmt = $pdo->prepare("SELECT instructor_uid FROM case_records WHERE $where LIMIT 2");
        $stmt->execute($params);
        $matches = $stmt->fetchAll();
        return count($matches) === 1 && (string)$matches[0]['instructor_uid'] === $instructorUid;
    }
    $numbers = json_decode((string)($request['case_numbers'] ?? ''), true);
    if (!is_array($numbers) || !$numbers) return false;
    $numbers = array_unique(array_map('strval', $numbers));
    $cases = $pdo->prepare("SELECT case_no,instructor_uid FROM case_records WHERE student_id=? AND REPLACE(LOWER(TRIM(procedure_key)), '-', ' ')=? AND archived_at IS NULL");
    $cases->execute([$request['student_id'], editPermissionProcedure((string)$request['procedure_key'])]);
    $matched = 0;
    foreach ($cases->fetchAll() as $case) {
        $number = (string)$case['case_no'];
        $matchesRequestedCase = false;
        foreach ($numbers as $requestedNumber) {
            if (caseNumbersMatch((string)$requestedNumber, $number)) {
                $matchesRequestedCase = true;
                break;
            }
        }
        if (!$matchesRequestedCase) continue;
        // Never expose a request containing another instructor's case.
        if ((string)$case['instructor_uid'] !== $instructorUid) return false;
        $matched++;
    }
    return $matched === count($numbers);
}

function normalizeCaseRoleValue(string $value): string
{
    $value = preg_replace('/\s+/', '', trim($value)) ?? '';
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function clinicalRoleForProcedure(string $procedure): ?string
{
    $normalized = strtolower(trim((string)(preg_replace('/[^a-z0-9]+/i', ' ', $procedure) ?? '')));
    if (in_array($normalized, ['delivery handled', 'iv insertion', 'internal exam', 'internal examination', 'ie', 'i e'], true)) return 'handle';
    if (in_array($normalized, ['delivery assisted', 'suturing', 'perineal suturing'], true)) return 'assist';
    return null;
}

function clinicalRoleLabel(string $role): string
{
    return $role === 'assist' ? 'Assist' : 'Handle';
}

function resolveCaseRoleGroup(PDO $pdo, string $studentId, string $academicYear): ?array
{
    $stmt = $pdo->prepare("SELECT a.block_id,b.label AS block_label,y.label AS academic_year
        FROM student_block_assignments a
        JOIN student_blocks b ON b.id=a.block_id AND b.archived_at IS NULL
        JOIN school_years y ON y.id=b.school_year_id AND y.archived_at IS NULL
        WHERE a.student_id=? AND a.archived_at IS NULL
        ORDER BY (y.label=?) DESC,(y.status='active') DESC,y.start_year DESC
        LIMIT 1");
    $stmt->execute([$studentId, $academicYear]);
    $group = $stmt->fetch();
    return $group ?: null;
}

function resolveCaseRoleContext(PDO $pdo, string $studentId, string $academicYear, string $caseNo, string $patientName, string $procedure): ?array
{
    $role = clinicalRoleForProcedure($procedure);
    $caseKey = normalizeCaseRoleValue($caseNo);
    $patientKey = normalizeCaseRoleValue($patientName);
    if ($role === null || ($caseKey === '' && $patientKey === '')) return null;

    $group = resolveCaseRoleGroup($pdo, $studentId, $academicYear);
    if (!$group) return null;

    return [
        'role' => $role,
        'case_key' => $caseKey,
        'case_no' => trim($caseNo),
        'patient_key' => $patientKey,
        'patient_name' => trim($patientName),
        'block_id' => (int)$group['block_id'],
        'block_label' => (string)$group['block_label'],
        'academic_year' => (string)$group['academic_year'],
    ];
}

function getActiveCaseRoleRecords(PDO $pdo, array $context): array
{
    $stmt = $pdo->prepare("SELECT c.id,c.student_id,c.student_name,c.procedure_key,c.procedure_name,c.case_no,c.patient_name
        FROM case_records c
        JOIN student_block_assignments a ON a.student_id=c.student_id AND a.archived_at IS NULL
        JOIN student_blocks b ON b.id=a.block_id AND b.archived_at IS NULL
        WHERE a.block_id=? AND c.academic_year=? AND c.archived_at IS NULL
        ORDER BY c.created_at ASC,c.id ASC");
    $stmt->execute([$context['block_id'], $context['academic_year']]);

    $records = [];
    foreach ($stmt->fetchAll() as $record) {
        $matchesCaseNo = $context['case_key'] !== ''
            && normalizeCaseRoleValue((string)($record['case_no'] ?? '')) === $context['case_key'];
        $matchesPatientName = $context['patient_key'] !== ''
            && normalizeCaseRoleValue((string)($record['patient_name'] ?? '')) === $context['patient_key'];
        if (!$matchesCaseNo && !$matchesPatientName) continue;
        $role = clinicalRoleForProcedure((string)($record['procedure_key'] ?? ''))
            ?? clinicalRoleForProcedure((string)($record['procedure_name'] ?? ''));
        if ($role === null) continue;
        $record['clinical_role'] = $role;
        $record['case_role_match'] = $matchesCaseNo && $matchesPatientName
            ? 'case_no_and_patient_name'
            : ($matchesCaseNo ? 'case_no' : 'patient_name');
        $records[] = $record;
    }
    return $records;
}

function findCaseRoleConflict(array $records, string $role, string $studentId): ?array
{
    foreach ($records as $record) {
        if (($record['clinical_role'] ?? '') === $role && (string)$record['student_id'] !== $studentId) return $record;
    }
    return null;
}

function caseRoleLockNames(array $context): array
{
    $identities = [];
    if ($context['case_key'] !== '') $identities[] = 'case_no:' . $context['case_key'];
    if ($context['patient_key'] !== '') $identities[] = 'patient_name:' . $context['patient_key'];
    $lockNames = array_map(static function (string $identity) use ($context): string {
        return 'midwife-case-role-' . substr(hash('sha256', implode('|', [
            $context['block_id'],
            $context['academic_year'],
            $context['role'],
            $identity,
        ])), 0, 40);
    }, $identities);
    sort($lockNames, SORT_STRING);
    return array_values(array_unique($lockNames));
}

function acquireCaseRoleLocks(PDO $pdo, array $lockNames): bool
{
    $acquired = [];
    foreach ($lockNames as $lockName) {
        $stmt = $pdo->prepare('SELECT GET_LOCK(?, 5)');
        $stmt->execute([$lockName]);
        if ((int)$stmt->fetchColumn() !== 1) {
            releaseCaseRoleLocks($pdo, array_reverse($acquired));
            return false;
        }
        $acquired[] = $lockName;
    }
    return true;
}

function releaseCaseRoleLocks(PDO $pdo, array $lockNames): void
{
    foreach ($lockNames as $lockName) {
        $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->execute([$lockName]);
    }
}

function caseRoleConflictPayload(array $context): array
{
    $roleLabel = clinicalRoleLabel((string)$context['role']);
    return [
        'ok' => false,
        'code' => 'case_role_unavailable',
        'role' => $context['role'],
        'role_label' => $roleLabel,
        'case_no' => $context['case_no'],
        'message' => 'Another student is already assigned for this patient.',
    ];
}

const PORTAL_BACKUP_TABLES = [
    'procedures',
    'students',
    'instructor_accounts',
    'school_years',
    'student_blocks',
    'student_block_assignments',
    'case_records',
    'case_comments',
    'edit_requests',
    'edit_permissions',
    'notification_history',
    'chat_messages',
    'school_year_archives',
    'school_year_archive_procedures',
    'school_year_archive_records',
    'system_meta',
    'audit_trail',
];

function databaseTableExists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    $stmt->execute([$table]);
    return (bool)$stmt->fetchColumn();
}

function databaseTableColumns(PDO $pdo, string $table): array
{
    $rows = $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll();
    return array_map(static fn(array $row): string => (string)$row['Field'], $rows);
}

function schoolYearsWithBlocks(PDO $pdo): array
{
    $years = $pdo->query("SELECT y.id,y.label,y.status,y.created_at,COUNT(DISTINCT b.id) AS block_count,COUNT(DISTINCT s.student_id) AS student_count FROM school_years y LEFT JOIN student_blocks b ON b.school_year_id=y.id AND b.archived_at IS NULL LEFT JOIN student_block_assignments a ON a.block_id=b.id AND a.archived_at IS NULL LEFT JOIN students s ON s.student_id=a.student_id AND s.archived_at IS NULL WHERE y.archived_at IS NULL GROUP BY y.id,y.label,y.status,y.created_at,y.start_year ORDER BY y.start_year DESC")->fetchAll();
    $blocks = $pdo->prepare("SELECT b.id,b.label,y.label AS school_year,b.status,b.created_at,COUNT(DISTINCT s.student_id) AS student_count, COUNT(DISTINCT c.id) AS record_count FROM student_blocks b JOIN school_years y ON y.id=b.school_year_id LEFT JOIN student_block_assignments a ON a.block_id=b.id AND a.archived_at IS NULL LEFT JOIN students s ON s.student_id=a.student_id AND s.archived_at IS NULL LEFT JOIN case_records c ON c.student_id=s.student_id AND c.archived_at IS NULL AND (c.academic_year=y.label OR YEAR(c.date_time_performed) BETWEEN y.start_year AND y.start_year+1) WHERE b.school_year_id=? AND b.archived_at IS NULL GROUP BY b.id,b.label,y.label,b.status,b.created_at ORDER BY b.label");
    foreach ($years as &$year) {
        $blocks->execute([$year['id']]);
        $year['blocks'] = $blocks->fetchAll();
    }
    unset($year);
    return $years;
}

function createPortalBackup(PDO $pdo, array $user): array
{
    $tables = [];
    foreach (PORTAL_BACKUP_TABLES as $table) {
        if (!databaseTableExists($pdo, $table)) continue;
        $tables[$table] = $pdo->query("SELECT * FROM `$table`")->fetchAll();
    }
    audit($pdo, $user, 'export_backup', 'system');
    return [
        'app' => 'midwife-clinical-portal',
        'format_version' => 2,
        'exported_at' => gmdate('c'),
        'tables' => $tables,
    ];
}

function restorePortalBackup(PDO $pdo, array $snapshot, array $user): void
{
    if (($snapshot['app'] ?? '') !== 'midwife-clinical-portal' || !is_array($snapshot['tables'] ?? null)) {
        respond(['ok' => false, 'message' => 'The selected file is not a valid MIDWIFE database backup.'], 422);
    }
    $backupTables = $snapshot['tables'];
    $restoreTables = array_values(array_filter(PORTAL_BACKUP_TABLES, static fn(string $table): bool => array_key_exists($table, $backupTables)));
    if (!$restoreTables) respond(['ok' => false, 'message' => 'The backup does not contain portal records.'], 422);

    $pdo->beginTransaction();
    try {
        foreach (PORTAL_BACKUP_TABLES as $table) {
            if (!in_array($table, $restoreTables, true) || !databaseTableExists($pdo, $table)) continue;
            $allowedColumns = array_flip(databaseTableColumns($pdo, $table));
            foreach ((array)$backupTables[$table] as $row) {
                if (!is_array($row)) continue;
                if ($table === 'system_meta' && ($row['meta_key'] ?? '') === PORTAL_STARTUP_KEY) continue;
                $row = array_intersect_key($row, $allowedColumns);
                if (!$row) continue;
                $columns = array_keys($row);
                $quotedColumns = implode(',', array_map(static fn(string $column): string => "`$column`", $columns));
                $placeholders = implode(',', array_fill(0, count($columns), '?'));
                // Merge backups safely: existing primary/unique-key rows remain
                // untouched, while rows not present locally are restored.
                $stmt = $pdo->prepare("INSERT IGNORE INTO `$table` ($quotedColumns) VALUES ($placeholders)");
                $stmt->execute(array_values($row));
            }
        }
        migrateLegacyCredentials($pdo);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    audit($pdo, $user, 'restore_backup', 'system', '', ['exported_at' => (string)($snapshot['exported_at'] ?? '')]);
}

$parts = pathParts();
$resource = $parts[0] ?? 'health';
$id = $parts[1] ?? '';
$action = $parts[2] ?? '';
$method = $_SERVER['REQUEST_METHOD'];
$data = input();

try {
    if ($resource === 'health') respond(['ok' => true, 'service' => 'MIDWIFE Clinical Portal API']);
    if ($resource === 'auth' && $method === 'POST' && $action === '' && in_array($id, ['instructor-forgot-password', 'instructor-verify-code', 'instructor-reset-password'], true)) {
        handleInstructorRecovery($pdo, $config, $id, $data);
    }

    if ($resource === 'backup') {
        $user = currentUser($pdo, ['admin']);
        if ($method === 'GET') respond(['ok' => true, 'backup' => createPortalBackup($pdo, $user)]);
        if ($method === 'POST' && $id === 'restore') {
            if (($data['confirmation'] ?? '') !== 'RESTORE') {
                respond(['ok' => false, 'message' => 'Type RESTORE to confirm merging this database backup.'], 422);
            }
            restorePortalBackup($pdo, (array)($data['backup'] ?? []), $user);
            respond(['ok' => true]);
        }
        respond(['ok' => false, 'message' => 'Backup endpoint not found.'], 404);
    }

    if ($resource === 'sync-state' && $method === 'GET') {
        $user = currentUser($pdo, ['admin', 'instructor', 'student']);
        if (($_GET['scope'] ?? '') === 'dashboard') {
            // The dashboard counter refresh only depends on these tables. Keep
            // this single compact check separate from the full portal sync.
            $row = $pdo->query("SELECT
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM students) AS students,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM instructor_accounts) AS instructors,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM school_years) AS school_years,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM case_records) AS records,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM edit_requests) AS pending_requests")->fetch();
            respond(['ok' => true, 'version' => hash('sha256', implode('|', $row ?: []))]);
        }
        if (($_GET['scope'] ?? '') === 'instructor') {
            // Instructor live refresh needs these teaching-data tables, but not
            // notification or audit history. Keep it to one database round trip.
            $row = $pdo->query("SELECT
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM students) AS students,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM instructor_accounts) AS instructors,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM school_years) AS school_years,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM student_blocks) AS blocks,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM student_block_assignments) AS assignments,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM case_records) AS records,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(COALESCE(archived_at, created_at)), '')) FROM case_comments) AS comments,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM edit_requests) AS edit_requests,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM edit_permissions) AS edit_permissions,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(created_at), '')) FROM chat_messages) AS messages")->fetch();
            respond(['ok' => true, 'version' => hash('sha256', implode('|', $row ?: []))]);
        }
        if (($_GET['scope'] ?? '') === 'student') {
            // A student only needs changes to their own records, assignments,
            // feedback, and edit requests. This avoids scanning portal-wide data.
            $studentId = (string)$user['user_uid'];
            $stmt = $pdo->prepare("SELECT
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM students WHERE student_id=?) AS student,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM student_block_assignments WHERE student_id=?) AS assignments,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM case_records WHERE student_id=?) AS records,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(COALESCE(cc.archived_at, cc.created_at)), '')) FROM case_comments cc JOIN case_records c ON c.id=cc.case_id WHERE c.student_id=?) AS comments,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM edit_requests WHERE student_id=?) AS edit_requests,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(updated_at), '')) FROM edit_permissions WHERE student_id=?) AS edit_permissions,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(b.updated_at), '')) FROM student_blocks b JOIN student_block_assignments a ON a.block_id=b.id WHERE a.student_id=?) AS blocks,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(y.updated_at), '')) FROM school_years y JOIN student_block_assignments a ON a.school_year_id=y.id WHERE a.student_id=?) AS school_years");
            $stmt->execute(array_fill(0, 8, $studentId));
            $row = $stmt->fetch();
            respond(['ok' => true, 'version' => hash('sha256', implode('|', $row ?: []))]);
        }
        $parts = [];
        foreach ([
            ['students', 'updated_at'],
            ['instructor_accounts', 'updated_at'],
            ['school_years', 'updated_at'],
            ['student_blocks', 'updated_at'],
            ['student_block_assignments', 'updated_at'],
            ['case_records', 'updated_at'],
            ['case_comments', 'COALESCE(archived_at,created_at)'],
            ['edit_requests', 'updated_at'],
            ['edit_permissions', 'updated_at'],
            ['notification_history', 'created_at'],
            ['chat_messages', 'created_at'],
            ['audit_trail', 'created_at'],
        ] as [$table, $timestampColumn]) {
            $row = $pdo->query("SELECT COUNT(*) AS row_count, COALESCE(MAX($timestampColumn), '') AS latest FROM $table")->fetch();
            $parts[] = $table . ':' . ($row['row_count'] ?? 0) . ':' . ($row['latest'] ?? '');
        }
        respond(['ok' => true, 'version' => hash('sha256', implode('|', $parts))]);
    }

    if ($resource === 'dashboard-stats' && $method === 'GET') {
        currentUser($pdo, ['admin', 'instructor']);
        $counts = $pdo->query("SELECT
            (SELECT COUNT(*) FROM students WHERE archived_at IS NULL) AS students,
            (SELECT COUNT(*) FROM instructor_accounts WHERE archived_at IS NULL AND status = 'active') AS instructors,
            (SELECT COUNT(*) FROM case_records WHERE archived_at IS NULL) AS records,
            (SELECT COUNT(*) FROM school_years WHERE archived_at IS NULL) AS school_years,
            (SELECT COUNT(*) FROM edit_requests WHERE archived_at IS NULL AND reviewer_dismissed_at IS NULL AND student_dismissed_at IS NULL AND status = 'pending') AS pending_requests")->fetch() ?: [];
        respond(['ok' => true, 'counts' => array_map('intval', $counts)]);
    }

    if ($resource === 'instructor-directory' && $method === 'GET') {
        currentUser($pdo, ['admin', 'instructor', 'student']);
        $rows=$pdo->query("SELECT account_uid AS id,username,display_name,profile_photo,role_title,status FROM instructor_accounts WHERE archived_at IS NULL AND status='active' ORDER BY display_name")->fetchAll();
        respond(['ok'=>true,'accounts'=>$rows]);
    }

    if ($resource === 'school-year-directory' && $method === 'GET') {
        currentUser($pdo, ['admin', 'instructor']);
        $rows = schoolYearsWithBlocks($pdo);
        respond(['ok'=>true,'years'=>$rows]);
    }

    if ($resource === 'block-directory' && $method === 'GET') {
        currentUser($pdo, ['admin', 'instructor']);
        $year=trim((string)($_GET['school_year']??''));
        $stmt=$pdo->prepare("SELECT b.id,b.label,y.label AS school_year,b.status,b.created_at,COUNT(DISTINCT s.student_id) AS student_count, COUNT(DISTINCT c.id) AS record_count FROM student_blocks b JOIN school_years y ON y.id=b.school_year_id LEFT JOIN student_block_assignments a ON a.block_id=b.id AND a.archived_at IS NULL LEFT JOIN students s ON s.student_id=a.student_id AND s.archived_at IS NULL LEFT JOIN case_records c ON c.student_id=s.student_id AND c.archived_at IS NULL AND (c.academic_year=y.label OR YEAR(c.date_time_performed) BETWEEN y.start_year AND y.start_year+1) WHERE b.archived_at IS NULL ".($year !== '' ? 'AND y.label=?' : '')." GROUP BY b.id,b.label,y.label,b.status,b.created_at,y.start_year ORDER BY y.start_year DESC,b.label");
        $stmt->execute($year !== '' ? [$year] : []);
        respond(['ok'=>true,'blocks'=>$stmt->fetchAll()]);
    }

    if ($resource === 'assignment-directory' && $method === 'GET') {
        currentUser($pdo, ['admin', 'instructor']);
        $year=trim((string)($_GET['school_year']??''));
        $blockId=trim((string)($_GET['block_id']??''));
        $stmt=$pdo->prepare("SELECT DISTINCT s.student_id,s.student_name,s.parent_name,s.contact_number,s.parent_contact,y.label AS registered_school_year,b.id AS block_id,b.label AS block_label FROM student_block_assignments a JOIN students s ON s.student_id=a.student_id JOIN student_blocks b ON b.id=a.block_id JOIN school_years y ON y.id=b.school_year_id WHERE a.archived_at IS NULL AND s.archived_at IS NULL ".($blockId !== '' ? 'AND b.id=?' : ($year !== '' ? 'AND y.label=?' : ''))." ORDER BY s.student_name");
        $stmt->execute($blockId !== '' ? [$blockId] : ($year !== '' ? [$year] : []));
        respond(['ok'=>true,'students'=>$stmt->fetchAll()]);
    }

    if ($resource === 'auth' && $id === 'session' && $method === 'GET') {
        $user = currentUser($pdo, ['admin', 'instructor', 'student'], true);
        $payload = ['ok' => true, 'role' => $user['role'], 'user_uid' => $user['user_uid'], 'expires_at' => $user['expires_at']];
        if ($user['role'] === 'student') $payload['must_change_password'] = (bool)$user['must_change_password'];
        if ($user['role'] === 'admin') {
            $admin = $pdo->prepare('SELECT must_change_pin FROM admins WHERE id=? AND archived_at IS NULL');
            $admin->execute([$user['user_uid']]);
            $payload['must_change_pin'] = (bool)$admin->fetchColumn();
        }
        respond($payload);
    }

    if ($resource === 'auth' && $id === 'admin-pin' && $method === 'PATCH') {
        $user = currentUser($pdo, ['admin'], true);
        requireFields($data, ['current_pin', 'new_pin']);
        $currentPin = (string)$data['current_pin'];
        $newPin = (string)$data['new_pin'];
        if (!preg_match('/^\d{6,12}$/', $newPin)) {
            respond(['ok' => false, 'message' => 'New PIN must contain 6 to 12 digits.'], 422);
        }
        $admin = $pdo->prepare('SELECT pin_number FROM admins WHERE id=? AND archived_at IS NULL');
        $admin->execute([$user['user_uid']]);
        $storedPin = (string)$admin->fetchColumn();
        if (!passwordMatches($currentPin, $storedPin)) {
            respond(['ok' => false, 'message' => 'Current PIN is incorrect.'], 403);
        }
        $update = $pdo->prepare('UPDATE admins SET pin_number=?, must_change_pin=0 WHERE id=? AND archived_at IS NULL');
        $update->execute([password_hash($newPin, PASSWORD_DEFAULT), $user['user_uid']]);
        $sessions = $pdo->prepare('UPDATE api_sessions SET revoked_at=NOW() WHERE role=\'admin\' AND user_uid=? AND token_hash<>? AND revoked_at IS NULL');
        $sessions->execute([$user['user_uid'], hash('sha256', bearerToken())]);
        audit($pdo, $user, 'change_pin', 'admin', (string)$user['user_uid']);
        respond(['ok' => true]);
    }

    if ($resource === 'auth' && $id === 'student-password' && $method === 'PATCH') {
        $user = currentUser($pdo, ['student'], true);
        requireFields($data, ['new_password']);
        $newPassword = (string)$data['new_password'];
        if (!credentialIsStrong($newPassword, 6)) respond(['ok'=>false,'message'=>'New password must contain at least 6 characters.'],422);
        if ($newPassword === 'midwife' . $user['user_uid']) respond(['ok'=>false,'message'=>'Choose a password different from your default password.'],422);
        $pdo->beginTransaction();
        $credential = $pdo->prepare('SELECT password FROM students WHERE student_id=? AND archived_at IS NULL FOR UPDATE');
        $credential->execute([$user['user_uid']]);
        $storedPassword = (string)$credential->fetchColumn();
        // Only a signed-in, forced-default-password session may skip re-entry.
        $initialChange = !empty($user['must_change_password'])
            && passwordMatches('midwife' . $user['user_uid'], $storedPassword);
        if (!$initialChange && !passwordMatches((string)($data['current_password'] ?? ''), $storedPassword)) {
            $pdo->rollBack();
            respond(['ok'=>false,'message'=>'Current password is incorrect.'],403);
        }
        $update = $pdo->prepare('UPDATE students SET password=? WHERE student_id=? AND archived_at IS NULL');
        $update->execute([password_hash($newPassword, PASSWORD_DEFAULT), $user['user_uid']]);
        $tokenHash = hash('sha256', bearerToken());
        $pdo->prepare('UPDATE api_sessions SET must_change_password=0 WHERE token_hash=?')->execute([$tokenHash]);
        $pdo->prepare("UPDATE api_sessions SET revoked_at=NOW() WHERE role='student' AND user_uid=? AND token_hash<>? AND revoked_at IS NULL")->execute([$user['user_uid'], $tokenHash]);
        audit($pdo, $user, 'change_password', 'student', (string)$user['user_uid']);
        $pdo->commit();
        respond(['ok'=>true]);
    }

    if ($resource === 'auth' && $id === 'instructor-password' && $method === 'PATCH') {
        $user = currentUser($pdo, ['instructor'], true);
        requireFields($data, ['current_password', 'new_password']);
        $currentPassword = (string)$data['current_password'];
        $newPassword = (string)$data['new_password'];
        if (!credentialIsStrong($newPassword, 6)) respond(['ok' => false, 'message' => 'New password must contain at least 6 characters.'], 422);
        $pdo->beginTransaction();
        $credential = $pdo->prepare("SELECT password FROM instructor_accounts WHERE account_uid=? AND archived_at IS NULL AND status='active' FOR UPDATE");
        $credential->execute([$user['user_uid']]);
        if (!passwordMatches($currentPassword, (string)$credential->fetchColumn())) {
            $pdo->rollBack();
            respond(['ok' => false, 'message' => 'Current password is incorrect.'], 403);
        }
        $update = $pdo->prepare("UPDATE instructor_accounts SET password=? WHERE account_uid=? AND archived_at IS NULL AND status='active'");
        $update->execute([password_hash($newPassword, PASSWORD_DEFAULT), $user['user_uid']]);
        $sessions = $pdo->prepare("UPDATE api_sessions SET revoked_at=NOW() WHERE role='instructor' AND user_uid=? AND token_hash<>? AND revoked_at IS NULL");
        $sessions->execute([$user['user_uid'], hash('sha256', bearerToken())]);
        if (portalTableExists($pdo, 'instructor_password_resets')) {
            $pdo->prepare('UPDATE instructor_password_resets SET used_at=NOW() WHERE instructor_uid=? AND used_at IS NULL')->execute([$user['user_uid']]);
        }
        $pdo->commit();
        audit($pdo, $user, 'change_password', 'instructor', (string)$user['user_uid']);
        respond(['ok' => true]);
    }

    if ($resource === 'auth' && $method === 'POST' && $id !== 'logout') {
        $role = $id;
        $identity = '';
        if ($role === 'student') {
            requireFields($data, ['student_id', 'password']);
            $identity = (string)$data['student_id'];
            $stmt = $pdo->prepare('SELECT student_id AS uid, student_id, student_name, parent_name, contact_number, parent_contact, profile_photo, password FROM students WHERE student_id = ? AND archived_at IS NULL');
            $stmt->execute([$data['student_id']]);
        } elseif ($role === 'instructor') {
            requireFields($data, ['username', 'password']);
            $identity = (string)$data['username'];
            $stmt = $pdo->prepare('SELECT account_uid AS uid, account_uid AS id, username, display_name, contact_number, profile_photo, role_title AS role, password FROM instructor_accounts WHERE username = ? AND archived_at IS NULL AND status = \'active\'');
            $stmt->execute([$data['username']]);
        } elseif ($role === 'admin') {
            requireFields($data, ['pin_number']);
            $identity = 'administrator';
            $stmt = $pdo->query('SELECT CAST(id AS CHAR) AS uid, pin_number, must_change_pin FROM admins WHERE archived_at IS NULL ORDER BY id LIMIT 1');
        } else respond(['ok' => false, 'message' => 'Unknown authentication role.'], 404);
        if (loginIsLocked($pdo, $role, $identity)) {
            respond(['ok' => false, 'message' => 'Too many failed attempts. Please try again in 15 minutes.'], 429);
        }
        $row = $stmt->fetch();
        $credential = $role === 'admin' ? (string)$data['pin_number'] : (string)$data['password'];
        $stored = $role === 'admin' ? ($row['pin_number'] ?? '') : ($row['password'] ?? '');
        if (!$row || !passwordMatches($credential, $stored)) {
            recordLoginFailure($pdo, $role, $identity);
            respond(['ok' => false, 'message' => 'Invalid credentials.'], 401);
        }
        clearLoginFailures($pdo, $role, $identity);
        unset($row['password'], $row['pin_number']);
        $token = createSession($pdo, $role, (string)$row['uid'], (int)$config['session_hours']);
        respond(['ok' => true, 'token' => $token, 'role' => $role, 'user' => $row]);
    }

    if ($resource === 'auth' && $id === 'logout' && $method === 'POST') {
        $token = bearerToken();
        if ($token !== '') {
            $stmt = $pdo->prepare('UPDATE api_sessions SET revoked_at = NOW() WHERE token_hash = ?');
            $stmt->execute([hash('sha256', $token)]);
        }
        respond(['ok' => true]);
    }

    if ($resource === 'students') {
        $user = currentUser($pdo, ['admin', 'instructor', 'student']);
        if ($method === 'GET') {
            if ($id !== '') {
                if ($user['role']==='student' && $user['user_uid']!==$id) respond(['ok'=>false,'message'=>'Access denied.'],403);
                // Include the current assignment so profile screens can render the
                // academic year and block even when opened outside the roster flow.
                $stmt=$pdo->prepare("SELECT s.student_id,s.student_name,s.parent_name,s.contact_number,s.parent_contact,s.profile_photo,s.status,s.archived_at,s.created_at,
                    (SELECT y.label FROM student_block_assignments a JOIN student_blocks b ON b.id=a.block_id AND b.archived_at IS NULL JOIN school_years y ON y.id=b.school_year_id AND y.archived_at IS NULL WHERE a.student_id=s.student_id AND a.archived_at IS NULL ORDER BY (y.status='active') DESC,y.start_year DESC LIMIT 1) AS registered_school_year,
                    (SELECT b.label FROM student_block_assignments a JOIN student_blocks b ON b.id=a.block_id AND b.archived_at IS NULL JOIN school_years y ON y.id=b.school_year_id AND y.archived_at IS NULL WHERE a.student_id=s.student_id AND a.archived_at IS NULL ORDER BY (y.status='active') DESC,y.start_year DESC LIMIT 1) AS block_label
                    FROM students s WHERE s.student_id=?");$stmt->execute([$id]);
                respond(['ok'=>true,'student'=>$stmt->fetch()?:null]);
            }
            if ($user['role']==='student') respond(['ok'=>false,'message'=>'Access denied.'],403);
            $archived = ($_GET['archived'] ?? '0') === '1';
            $studentState = $archived ? 's.archived_at IS NOT NULL' : 's.archived_at IS NULL';
            $stmt = $pdo->prepare("SELECT DISTINCT s.student_id,s.student_name,s.parent_name,s.contact_number,s.parent_contact,s.profile_photo,s.status,s.archived_at,s.created_at,
                (SELECT y.label FROM student_block_assignments a JOIN student_blocks b ON b.id=a.block_id AND b.archived_at IS NULL JOIN school_years y ON y.id=b.school_year_id AND y.archived_at IS NULL WHERE a.student_id=s.student_id AND a.archived_at IS NULL ORDER BY (y.status='active') DESC,y.start_year DESC LIMIT 1) AS registered_school_year,
                (SELECT b.label FROM student_block_assignments a JOIN student_blocks b ON b.id=a.block_id AND b.archived_at IS NULL JOIN school_years y ON y.id=b.school_year_id AND y.archived_at IS NULL WHERE a.student_id=s.student_id AND a.archived_at IS NULL ORDER BY (y.status='active') DESC,y.start_year DESC LIMIT 1) AS block_label
                FROM students s WHERE ".$studentState." ORDER BY s.student_name");
            $stmt->execute();
            respond(['ok' => true, 'students' => $stmt->fetchAll()]);
        }
        if ($method === 'POST' && $id === '') {
            if (!in_array($user['role'], ['admin', 'instructor'], true)) respond(['ok'=>false,'message'=>'Access denied.'],403);
            requireFields($data, ['student_id', 'student_name', 'password']); // Password is the student's initial login credential.
            if (!credentialIsStrong((string)$data['password'], 6)) respond(['ok'=>false,'message'=>'Initial password must contain at least 6 characters.'],422);
            // Account creation and enrollment must succeed together. Previously
            // a failed second HTTP request left an account outside the roster.
            $pdo->beginTransaction();
            $block = null;
            if (isset($data['block_id'])) {
                $blockStmt = $pdo->prepare('SELECT b.id,b.school_year_id FROM student_blocks b JOIN school_years y ON y.id=b.school_year_id WHERE b.id=? AND b.archived_at IS NULL AND y.archived_at IS NULL FOR UPDATE');
                $blockStmt->execute([$data['block_id']]);
                $block = $blockStmt->fetch();
                if (!$block) {
                    $pdo->rollBack();
                    respond(['ok'=>false,'message'=>'The selected block is unavailable. Refresh the roster and try again.'],422);
                }
            }
            $stmt = $pdo->prepare('INSERT INTO students (student_id, student_name, password, parent_name, contact_number, parent_contact) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute([$data['student_id'], $data['student_name'], password_hash((string)$data['password'], PASSWORD_DEFAULT), '', '', null]);
            if ($block) {
                $assignment = $pdo->prepare('INSERT INTO student_block_assignments (student_id,block_id,school_year_id,assigned_by) VALUES (?,?,?,?)');
                $assignment->execute([$data['student_id'], $block['id'], $block['school_year_id'], $user['user_uid']]);
            }
            audit($pdo, $user, 'create', 'student', (string)$data['student_id']);
            $pdo->commit();
            respond(['ok' => true, 'student_id' => $data['student_id']], 201);
        }
        if ($method === 'PATCH' && $id !== '' && in_array($action, ['archive', 'restore'], true)) {
            if (!in_array($user['role'], ['admin', 'instructor'], true)) respond(['ok'=>false,'message'=>'Access denied.'],403);
            $pdo->beginTransaction();
            try {
                $sql = $action === 'archive'
                    ? 'UPDATE students SET archived_at = NOW(), status = \'archived\' WHERE student_id = ? AND archived_at IS NULL'
                    : 'UPDATE students SET archived_at = NULL, status = \'active\' WHERE student_id = ? AND archived_at IS NOT NULL';
                $stmt = $pdo->prepare($sql);
                $stmt->execute([$id]);
                $accountChanged = $stmt->rowCount() > 0;
                $assignmentChanged = 0;
                if ($accountChanged && $action === 'archive') {
                    $sessions = $pdo->prepare("UPDATE api_sessions SET revoked_at = NOW() WHERE role = 'student' AND user_uid = ? AND revoked_at IS NULL");
                    $sessions->execute([$id]);
                }
                if ($action === 'restore') {
                    // Restore the student's previous active-school-year placement as
                    // part of the same operation. This also repairs legacy removals
                    // where only the assignment was archived.
                    $assignments = $pdo->prepare(
                        "UPDATE student_block_assignments a
                         JOIN student_blocks b ON b.id = a.block_id AND b.archived_at IS NULL
                         JOIN school_years y ON y.id = b.school_year_id AND y.archived_at IS NULL
                         SET a.archived_at = NULL
                         WHERE a.student_id = ? AND a.archived_at IS NOT NULL"
                    );
                    $assignments->execute([$id]);
                    $assignmentChanged = $assignments->rowCount();
                }
                $changed = $accountChanged || $assignmentChanged > 0;
                if ($changed) {
                    audit($pdo, $user, $action, 'student', $id, [
                        'account_status' => $action === 'archive' ? 'paused' : 'active',
                        'assignments_restored' => $assignmentChanged,
                    ]);
                }
                $pdo->commit();
                respond([
                    'ok' => $changed,
                    'account_status' => $action === 'archive' ? 'paused' : 'active',
                    'assignments_restored' => $assignmentChanged,
                ]);
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
        }
        if ($method === 'PATCH' && $id !== '' && $action === 'delete') {
            if (!in_array($user['role'], ['admin', 'instructor'], true)) respond(['ok'=>false,'message'=>'Access denied.'],403);
            $studentStmt = $pdo->prepare('SELECT student_id FROM students WHERE student_id=? AND archived_at IS NOT NULL');
            $studentStmt->execute([$id]);
            if (!$studentStmt->fetchColumn()) respond(['ok'=>false,'message'=>'Archived student not found.'],404);
            $pdo->beginTransaction();
            try {
                $pdo->prepare('DELETE FROM notification_history WHERE student_id=? OR request_id IN (SELECT id FROM edit_requests WHERE student_id=?)')->execute([$id, $id]);
                $pdo->prepare('DELETE FROM case_comments WHERE case_id IN (SELECT id FROM case_records WHERE student_id=?)')->execute([$id]);
                $pdo->prepare('DELETE FROM case_records WHERE student_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM edit_permissions WHERE student_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM edit_requests WHERE student_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM chat_messages WHERE student_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM student_block_assignments WHERE student_id=?')->execute([$id]);
                $pdo->prepare("DELETE FROM api_sessions WHERE role='student' AND user_uid=?")->execute([$id]);
                $stmt = $pdo->prepare('DELETE FROM students WHERE student_id=? AND archived_at IS NOT NULL');
                $stmt->execute([$id]);
                $deleted = $stmt->rowCount() > 0;
                if ($deleted) audit($pdo, $user, 'delete_permanently', 'student', $id);
                $pdo->commit();
                respond(['ok'=>$deleted]);
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
        }
        if ($method === 'PATCH' && $id !== '' && $action === '') {
            if (!in_array($user['role'], ['admin', 'instructor'], true) && !($user['role'] === 'student' && $user['user_uid'] === $id)) respond(['ok'=>false,'message'=>'Access denied.'],403);
            if (array_key_exists('contact_number', $data)) validateContactNumberInput($data['contact_number']);
            if (array_key_exists('parent_contact', $data)) validateContactNumberInput($data['parent_contact'], 'Parent/Guardian contact');
            $fields=[];$params=[];foreach(['student_name','parent_name','contact_number','parent_contact','profile_photo'] as $field){if(array_key_exists($field,$data)){$fields[]="$field=?";$params[]=$data[$field];}}
            $passwordChanged = false;
            if(!empty($data['password'])){
                $newPassword = (string)$data['password'];
                if (!credentialIsStrong($newPassword, 6)) respond(['ok'=>false,'message'=>'New password must contain at least 6 characters.'],422);
                if ($user['role'] === 'student' && $newPassword === 'midwife' . $id) respond(['ok'=>false,'message'=>'Choose a password different from your default password.'],422);
                if ($user['role'] === 'student') {
                    requireFields($data, ['current_password']);
                    $credentialStmt = $pdo->prepare('SELECT password FROM students WHERE student_id=? AND archived_at IS NULL');
                    $credentialStmt->execute([$id]);
                    if (!passwordMatches((string)$data['current_password'], (string)$credentialStmt->fetchColumn())) {
                        respond(['ok'=>false,'message'=>'Current password is incorrect.'],403);
                    }
                }
                $fields[]='password=?';$params[]=password_hash($newPassword,PASSWORD_DEFAULT);$passwordChanged = true;
            }
            if(!$fields)respond(['ok'=>false,'message'=>'No student changes supplied.'],422);$params[]=$id;$stmt=$pdo->prepare('UPDATE students SET '.implode(',',$fields).' WHERE student_id=? AND archived_at IS NULL');$stmt->execute($params);
            if ($passwordChanged) {
                $sessions = $pdo->prepare('UPDATE api_sessions SET revoked_at=NOW() WHERE role=\'student\' AND user_uid=? AND token_hash<>? AND revoked_at IS NULL');
                $sessions->execute([$id, hash('sha256', bearerToken())]);
            }
            audit($pdo,$user,$passwordChanged ? 'change_password' : 'update','student',$id);respond(['ok'=>true,'password_changed'=>$passwordChanged]);
        }
    }

    if ($resource === 'instructors') {
        $user = currentUser($pdo, ['admin', 'student', 'instructor']);
        if ($method === 'GET') {
            $summaryOnly = ($_GET['summary'] ?? '0') === '1';
            $columns = $summaryOnly
                ? 'account_uid AS id, username, display_name, status, created_at'
                : 'account_uid AS id, username, display_name, contact_number, profile_photo, role_title AS role, status, archived_at, created_at';
            $rows = $pdo->query("SELECT $columns FROM instructor_accounts WHERE archived_at IS NULL ORDER BY display_name")->fetchAll();
            if ($user['role'] === 'admin' && columnExists($pdo, 'instructor_accounts', 'email')) {
                $emails = $pdo->query('SELECT account_uid,email FROM instructor_accounts')->fetchAll(PDO::FETCH_KEY_PAIR);
                foreach ($rows as &$row) $row['email'] = $emails[$row['id']] ?? '';
                unset($row);
            }
            respond(['ok' => true, 'accounts' => $rows]);
        }
        if ($method === 'POST' && $id === '') {
            if ($user['role'] !== 'admin') respond(['ok'=>false,'message'=>'Access denied.'],403);
            requireFields($data, ['username', 'password', 'display_name']);
            try { $email = instructorRecoveryEmail($data['email'] ?? ''); }
            catch (InvalidArgumentException $error) { respond(['ok'=>false,'message'=>$error->getMessage()],422); }
            validateContactNumberInput($data['contact_number'] ?? null);
            $uid = 'ins_' . bin2hex(random_bytes(8));
            $stmt = $pdo->prepare('INSERT INTO instructor_accounts (account_uid, username, password, display_name, contact_number, role_title, email) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$uid, $data['username'], password_hash((string)$data['password'], PASSWORD_DEFAULT), $data['display_name'], $data['contact_number'] ?? null, $data['role'] ?? 'Clinical Instructor', $email]);
            audit($pdo, $user, 'create', 'instructor', $uid);
            respond(['ok' => true, 'id' => $uid], 201);
        }
        if ($method === 'PATCH' && $id !== '' && $action === '') {
            $fields=[];$params=[];
            if ($user['role'] === 'instructor' && $user['user_uid'] !== $id) respond(['ok'=>false,'message'=>'Access denied.'],403);
            if ($user['role'] === 'student') respond(['ok'=>false,'message'=>'Access denied.'],403);
            $resetRecovery = $user['role'] === 'admin' && (array_key_exists('email', $data) || array_key_exists('status', $data) || !empty($data['password']));
            if ($user['role'] === 'admin' && array_key_exists('email', $data)) {
                try { $email = instructorRecoveryEmail($data['email']); }
                catch (InvalidArgumentException $error) { respond(['ok'=>false,'message'=>$error->getMessage()],422); }
                $fields[]='email=?'; $params[]=$email;
                $fields[]='email_verified_at=NULL';
            }
            $allowedFields = $user['role'] === 'admin'
                ? ['username'=>'username','display_name'=>'display_name','contact_number'=>'contact_number','profile_photo'=>'profile_photo','role'=>'role_title','status'=>'status']
                : ['contact_number'=>'contact_number','profile_photo'=>'profile_photo'];
            foreach ($allowedFields as $inputKey=>$column) {
                if ($inputKey === 'contact_number' && array_key_exists($inputKey, $data)) validateContactNumberInput($data[$inputKey]);
                if (array_key_exists($inputKey,$data)) {$fields[]="$column=?";$params[]=$data[$inputKey];}
            }
            if ($user['role'] === 'admin' && !empty($data['password'])) {$fields[]='password=?';$params[]=password_hash((string)$data['password'],PASSWORD_DEFAULT);}
            if (!$fields) respond(['ok'=>false,'message'=>'No instructor changes supplied.'],422);
            $pdo->beginTransaction();
            $params[]=$id;$stmt=$pdo->prepare('UPDATE instructor_accounts SET '.implode(',',$fields).' WHERE account_uid=? AND archived_at IS NULL');$stmt->execute($params);
            if ($resetRecovery && portalTableExists($pdo, 'instructor_password_resets')) {
                $pdo->prepare('UPDATE instructor_password_resets SET used_at=NOW() WHERE instructor_uid=? AND used_at IS NULL')->execute([$id]);
            }
            $pdo->commit();
            audit($pdo,$user,'update','instructor',$id);respond(['ok'=>$stmt->rowCount()>=0]);
        }
    }

    if ($resource === 'school-years') {
        $user = currentUser($pdo, ['admin', 'instructor']);
        if ($method === 'GET') {
            $rows = schoolYearsWithBlocks($pdo);
            respond(['ok' => true, 'years' => $rows]);
        }
        if ($method === 'POST') {
            if ($user['role'] !== 'admin') respond(['ok'=>false,'message'=>'Access denied.'],403);
            requireFields($data, ['label']);
            if (!preg_match('/^(\d{4})-(\d{4})$/', (string)$data['label'], $m) || (int)$m[2] !== (int)$m[1] + 1) respond(['ok' => false, 'message' => 'Use a consecutive YYYY-YYYY school year.'], 422);
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE school_years SET status='inactive' WHERE archived_at IS NULL AND status='active'")->execute();
            $stmt = $pdo->prepare('INSERT INTO school_years (label, start_year, end_year, status, created_by) VALUES (?, ?, ?, \'active\', ?)');
            $stmt->execute([$data['label'], $m[1], $m[2], $user['user_uid']]);
            $schoolYearId = (string)$pdo->lastInsertId();
            $pdo->commit();
            audit($pdo, $user, 'create', 'school_year', $schoolYearId, ['label' => $data['label']]);
            respond(['ok' => true, 'id' => $schoolYearId], 201);
        }
        if ($method === 'PATCH' && $id !== '') {
            if ($user['role'] !== 'admin') respond(['ok'=>false,'message'=>'Access denied.'],403);
            $nextStatus = strtolower(trim((string)($data['status'] ?? '')));
            if (!in_array($nextStatus, ['active', 'inactive'], true)) respond(['ok' => false, 'message' => 'Invalid academic year status.'], 422);
            if ($nextStatus === 'inactive') {
                respond(['ok' => false, 'message' => 'One academic year must remain active. Activate another academic year to switch.'], 422);
            } else {
                $pdo->beginTransaction();
                // Serialize switches and validate the target before deactivating any year.
                $years = $pdo->query('SELECT id FROM school_years WHERE archived_at IS NULL ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
                if (!in_array((string)$id, array_map('strval', $years), true)) {
                    $pdo->rollBack();
                    respond(['ok' => false, 'message' => 'Academic year not found.'], 404);
                }
                $pdo->prepare("UPDATE school_years SET status='inactive' WHERE archived_at IS NULL AND status='active' AND id<>?")->execute([$id]);
                $stmt = $pdo->prepare("UPDATE school_years SET status='active' WHERE id=? AND archived_at IS NULL");
                $stmt->execute([$id]);
                $pdo->commit();
            }
            audit($pdo, $user, 'update', 'school_year', $id, ['status' => $nextStatus]);
            respond(['ok' => $stmt->rowCount() >= 0]);
        }
    }

    if ($resource === 'blocks') {
        $user = currentUser($pdo, ['admin', 'instructor']);
        if ($user['role'] === 'admin') {
            try {
                ensureBlockIdentities($pdo);
            } catch (Throwable $error) {
                error_log('Block identity repair: ' . $error->getMessage());
                respond(['ok' => false, 'block_repair_required' => true, 'message' => $error instanceof PDOException
                    ? 'The database could not finish repairing block IDs. Check database ALTER permissions and the server error log.'
                    : $error->getMessage()]);
            }
        }
        if ($method === 'GET') {
            $year = trim((string)($_GET['school_year'] ?? ''));
            $stmt = $pdo->prepare('SELECT b.id, b.label, y.label AS school_year, b.status, b.created_at, COUNT(DISTINCT s.student_id) AS student_count, COUNT(DISTINCT c.id) AS record_count FROM student_blocks b JOIN school_years y ON y.id=b.school_year_id LEFT JOIN student_block_assignments a ON a.block_id=b.id AND a.archived_at IS NULL LEFT JOIN students s ON s.student_id=a.student_id AND s.archived_at IS NULL LEFT JOIN case_records c ON c.student_id=s.student_id AND c.archived_at IS NULL AND (c.academic_year=y.label OR YEAR(c.date_time_performed) BETWEEN y.start_year AND y.start_year+1) WHERE b.archived_at IS NULL '.($year !== '' ? 'AND y.label=?' : '').' GROUP BY b.id,b.label,y.label,b.status,b.created_at,y.start_year ORDER BY y.start_year DESC,b.label');
            $stmt->execute($year !== '' ? [$year] : []);
            respond(['ok' => true, 'blocks' => $stmt->fetchAll()]);
        }
        if ($method === 'POST') {
            if (!in_array($user['role'], ['admin', 'instructor'], true)) respond(['ok'=>false,'message'=>'Access denied.'],403);
            requireFields($data, ['label', 'school_year']);
            $stmt = $pdo->prepare('INSERT INTO student_blocks (school_year_id, label, created_by) SELECT id, ?, ? FROM school_years WHERE label=? AND archived_at IS NULL');
            $stmt->execute([$data['label'], $user['user_uid'], $data['school_year']]);
            $blockId = (string)$pdo->lastInsertId();
            if ($stmt->rowCount() > 0) audit($pdo, $user, 'create', 'student_block', $blockId, ['label' => $data['label'], 'school_year' => $data['school_year']]);
            respond(['ok' => $stmt->rowCount() > 0, 'id' => $blockId], 201);
        }
        if ($method === 'PATCH' && $id !== '') {
            if (!in_array($user['role'], ['admin', 'instructor'], true)) respond(['ok'=>false,'message'=>'Access denied.'],403);
            requireFields($data, ['label']);
            $stmt = $pdo->prepare('UPDATE student_blocks SET label=? WHERE id=? AND archived_at IS NULL');
            $stmt->execute([$data['label'], $id]);
            if ($stmt->rowCount() > 0) audit($pdo, $user, 'update', 'student_block', $id, ['label' => $data['label']]);
            respond(['ok' => $stmt->rowCount() > 0]);
        }
    }

    if ($resource === 'assignments') {
        $user = currentUser($pdo, ['admin', 'instructor']);
        if ($method === 'GET') {
            $year = trim((string)($_GET['school_year'] ?? ''));
            $blockId = trim((string)($_GET['block_id'] ?? ''));
            if (($_GET['unassigned'] ?? '0') === '1') {
                $stmt = $pdo->prepare('SELECT DISTINCT s.student_id,s.student_name,s.parent_name,s.contact_number,s.parent_contact FROM students s WHERE s.archived_at IS NULL AND NOT EXISTS (SELECT 1 FROM student_block_assignments a JOIN student_blocks b ON b.id=a.block_id JOIN school_years y ON y.id=b.school_year_id WHERE a.student_id=s.student_id AND a.archived_at IS NULL AND y.label=?) ORDER BY s.student_name');
                $stmt->execute([$year]);
                respond(['ok' => true, 'students' => $stmt->fetchAll()]);
            }
            $stmt = $pdo->prepare('SELECT DISTINCT s.student_id,s.student_name,s.parent_name,s.contact_number,s.parent_contact,y.label AS registered_school_year,b.id AS block_id,b.label AS block_label FROM student_block_assignments a JOIN students s ON s.student_id=a.student_id JOIN student_blocks b ON b.id=a.block_id JOIN school_years y ON y.id=b.school_year_id WHERE a.archived_at IS NULL AND s.archived_at IS NULL '.($blockId !== '' ? 'AND b.id=?' : ($year !== '' ? 'AND y.label=?' : '')).' ORDER BY s.student_name');
            $stmt->execute($blockId !== '' ? [$blockId] : ($year !== '' ? [$year] : []));
            respond(['ok' => true, 'students' => $stmt->fetchAll()]);
        }
        if ($method === 'POST') {
            if (!in_array($user['role'], ['admin', 'instructor'], true)) respond(['ok'=>false,'message'=>'Access denied.'],403);
            requireFields($data, ['student_id', 'block_id']);
            $stmt = $pdo->prepare('INSERT INTO student_block_assignments (student_id, block_id, school_year_id, assigned_by) SELECT ?, b.id, b.school_year_id, ? FROM student_blocks b WHERE b.id=? AND b.archived_at IS NULL ON DUPLICATE KEY UPDATE block_id=VALUES(block_id), assigned_by=VALUES(assigned_by), archived_at=NULL, updated_at=NOW()');
            $stmt->execute([$data['student_id'], $user['user_uid'], $data['block_id']]);
            if ($stmt->rowCount() === 0) respond(['ok'=>false,'message'=>'The selected block is unavailable.'],422);
            audit($pdo, $user, 'assign', 'student_block', (string)$data['student_id'], ['block_id' => $data['block_id']]);
            respond(['ok' => true]);
        }
        if ($method === 'PATCH' && $id !== '' && $action === 'archive') {
            if (!in_array($user['role'], ['admin', 'instructor'], true)) respond(['ok'=>false,'message'=>'Access denied.'],403);
            $stmt = $pdo->prepare('UPDATE student_block_assignments SET archived_at=NOW() WHERE student_id=? AND archived_at IS NULL');
            $stmt->execute([$id]);
            if ($stmt->rowCount() > 0) audit($pdo, $user, 'unassign', 'student_block', $id);
            respond(['ok' => true]);
        }
    }

    if ($resource === 'case-comments') {
        $user = currentUser($pdo, ['admin', 'instructor', 'student']);
        $caseId = trim((string)($_GET['case_id'] ?? ''));
        if ($method === 'GET') {
            if ($caseId === '') respond(['ok' => false, 'message' => 'case_id is required.'], 422);
            $identity = [];
            $identityJson = trim((string)($_GET['record_identity'] ?? ''));
            if ($identityJson !== '') {
                $decodedIdentity = json_decode($identityJson, true);
                if (is_array($decodedIdentity)) $identity = $decodedIdentity;
            }
            if ($identity !== []) {
                [$commentWhere, $commentParams] = caseMutationSelection($caseId, $identity);
                $caseStmt = $pdo->prepare("SELECT * FROM case_records WHERE $commentWhere LIMIT 2");
                $caseStmt->execute($commentParams);
                $matches = $caseStmt->fetchAll();
                if (count($matches) > 1) respond(['ok' => false, 'message' => 'Multiple records match this selection.'], 409);
                $case = $matches[0] ?? false;
            } else {
                $caseStmt = $pdo->prepare('SELECT * FROM case_records WHERE id=? LIMIT 2');
                $caseStmt->execute([$caseId]);
                $matches = $caseStmt->fetchAll();
                if (count($matches) > 1) respond(['ok'=>false,'message'=>'Record identity is required to load these comments.'],409);
                $case = $matches[0] ?? false;
            }
            if (!$case) respond(['ok' => false, 'message' => 'Case not found.'], 404);
            if ($user['role'] === 'student' && $user['user_uid'] !== $case['student_id']) respond(['ok' => false, 'message' => 'Access denied.'], 403);
            ensureInstructorCaseAccess($user, $case);

            $caseId = (string)$case['id'];
            $commentScope = caseCommentScope($case);
            $idCount = $pdo->prepare('SELECT COUNT(*) FROM case_records WHERE id=?');
            $idCount->execute([$caseId]);
            $uniqueCaseId = (int)$idCount->fetchColumn() === 1;
            // Only legacy comments with an unambiguous owner may be adopted.
            if ($uniqueCaseId) {
                $pdo->prepare('UPDATE case_comments SET record_scope=? WHERE case_id=? AND record_scope IS NULL')->execute([$commentScope, $caseId]);
            }
            $legacy = trim((string)($case['teacher_remarks'] ?? ''));
            $legacyExistsStmt = $pdo->prepare('SELECT id FROM case_comments WHERE record_scope=? AND comment_text=? LIMIT 1');
            $legacyExistsStmt->execute([$commentScope, $legacy]);
            if ($uniqueCaseId && !$legacyExistsStmt->fetchColumn() && $legacy !== '' && !preg_match('/^(none|n\/?a|not applicable|null|undefined|-)$/i', $legacy) && !isSupersededCommentSource($pdo, $commentScope, 'legacy-case:'.$caseId)) {
                $legacyStmt = $pdo->prepare("INSERT IGNORE INTO case_comments (case_id,author_uid,author_name,author_role,comment_text,source_key,record_scope) VALUES (?,?,?,?,?,?,?)");
                $legacyStmt->execute([$caseId,$case['instructor_uid'] ?: null,$case['instructor_name'] ?: 'Not assigned','instructor',$legacy,'legacy-case:'.$caseId,$commentScope]);
            }

            $requestStmt = $pdo->prepare("SELECT id,procedure_key,case_numbers,rejection_remarks,rejected_at FROM edit_requests WHERE student_id=? AND status='rejected' AND rejection_remarks IS NOT NULL");
            $requestStmt->execute([$case['student_id']]);
            $insertRequestComment = $pdo->prepare("INSERT IGNORE INTO case_comments (case_id,author_uid,author_name,author_role,comment_text,source_key,created_at,record_scope) VALUES (?,?,?,?,?,?,COALESCE(?,NOW()),?)");
            $normalizeCommentKey = static function ($value): string {
                return preg_replace('/[^a-z0-9]+/i', '', strtolower(trim((string)$value))) ?? '';
            };
            $caseProcedureKey = $normalizeCommentKey($case['procedure_key']);
            $caseNumberKey = trim((string)$case['case_no']);
            foreach ($requestStmt->fetchAll() as $request) {
                if ($normalizeCommentKey($request['procedure_key']) !== $caseProcedureKey) continue;
                $numbers = json_decode((string)$request['case_numbers'], true); if (!is_array($numbers)) $numbers=[];
                $numberKeys = array_map(static fn($number) => trim((string)$number), $numbers);
                $numberMatches = in_array($caseNumberKey, $numberKeys, true);
                if (!$numberMatches) continue;
                $remark = trim((string)$request['rejection_remarks']);
                if ($remark === '' || preg_match('/^(none|n\/?a|not applicable|null|undefined|-)$/i', $remark)) continue;
                $existingRequestComment = $pdo->prepare('SELECT id FROM case_comments WHERE record_scope=? AND comment_text=? AND created_at=? LIMIT 1');
                $existingRequestComment->execute([$commentScope, $remark, $request['rejected_at']]);
                if ($existingRequestComment->fetchColumn() !== false) continue;
                $requestSource = 'edit-request:'.$request['id'].':'.hash('sha256', $commentScope.json_encode($request));
                if (isSupersededCommentSource($pdo, $commentScope, $requestSource)) continue;
                $insertRequestComment->execute([$caseId,null,$case['instructor_name'] ?: 'Not assigned','instructor',$remark,$requestSource,$request['rejected_at'],$commentScope]);
            }

            // Clean up existing multi-comment records as they are opened.
            $pdo->beginTransaction();
            pruneCaseFeedback($pdo, $case, $user);
            $pdo->commit();
            $archived = ($_GET['archived'] ?? '0') === '1';
            $stmt = $pdo->prepare('SELECT id,case_id,author_uid,author_name,author_role,comment_text,created_at,archived_at FROM case_comments WHERE record_scope=? AND '.($archived ? 'archived_at IS NOT NULL' : 'archived_at IS NULL').' ORDER BY created_at DESC,id DESC');
            $stmt->execute([$commentScope]); respond(['ok'=>true,'comments'=>$stmt->fetchAll()]);
        }
        if ($method === 'PATCH' && $id !== '' && in_array($action, ['archive','restore'], true)) {
            $ownerStmt=$pdo->prepare('SELECT c.student_id,c.instructor_uid FROM case_comments m JOIN case_records c ON c.id=m.case_id WHERE m.id=?');$ownerStmt->execute([$id]);$ownerRecord=$ownerStmt->fetch();$owner=$ownerRecord['student_id'] ?? null;
            if (!$ownerRecord) respond(['ok'=>false,'message'=>'Comment not found.'],404);
            if ($user['role']==='student' && $user['user_uid']!==$owner) respond(['ok'=>false,'message'=>'Access denied.'],403);
            ensureInstructorCaseAccess($user, $ownerRecord);
            $sql=$action==='archive'?'UPDATE case_comments SET archived_at=NOW(),archived_by=? WHERE id=? AND archived_at IS NULL':'UPDATE case_comments SET archived_at=NULL,archived_by=NULL WHERE id=? AND archived_at IS NOT NULL';
            $stmt=$pdo->prepare($sql);$stmt->execute($action==='archive'?[$user['user_uid'],$id]:[$id]);audit($pdo,$user,$action,'case_comment',$id);respond(['ok'=>$stmt->rowCount()>0]);
        }
        if ($method === 'PATCH' && $id === 'resolve' && $action === 'delete') {
            if ($user['role'] !== 'student') respond(['ok'=>false,'message'=>'Access denied.'],403);
            $identity = is_array($data['record_identity'] ?? null) ? $data['record_identity'] : [];
            $commentText = trim((string)($data['comment_text'] ?? ''));
            if ($commentText === '') respond(['ok'=>false,'message'=>'Comment text is required.'],422);
            [$resolveWhere, $resolveParams] = caseMutationSelection('resolve', $identity, $user['role'] === 'student' ? $user['user_uid'] : null);
            $caseStmt = $pdo->prepare("SELECT * FROM case_records WHERE $resolveWhere LIMIT 2");
            $caseStmt->execute($resolveParams);
            $matches = $caseStmt->fetchAll();
            if (count($matches) > 1) respond(['ok'=>false,'message'=>'Multiple records match this comment.'],409);
            $case = $matches[0] ?? false;
            if (!$case) respond(['ok'=>false,'message'=>'Clinical record not found or access is denied.'],404);

            $commentScope = caseCommentScope($case);
            requireUniqueFeedbackScope($pdo, $case);
            $commentStmt = $pdo->prepare('SELECT id,source_key FROM case_comments WHERE record_scope=? AND comment_text=? AND archived_at IS NULL');
            $commentStmt->execute([$commentScope,$commentText]);
            $matchingComments = $commentStmt->fetchAll();
            $pdo->beginTransaction();
            try {
                $changed = false;
                foreach ($matchingComments as $matchingComment) {
                    $deleteStmt = $pdo->prepare('DELETE FROM case_comments WHERE id=? AND record_scope=? AND comment_text=? AND archived_at IS NULL');
                    $deleteStmt->execute([$matchingComment['id'],$commentScope,$commentText]);
                    if (!$deleteStmt->rowCount()) continue;
                    $changed = true;
                    $sourceKey = (string)($matchingComment['source_key'] ?? '');
                    if (strpos($sourceKey, 'edit-request:') === 0) {
                        // A legacy request may cover multiple cases. Suppress only
                        // this record's imported comment, leaving other cases intact.
                        audit($pdo,$user,'supersede_comment_source','case_comment',hash('sha256',$commentScope.$sourceKey),[]);
                    }
                }
                $mirrorCleared = clearCaseFeedbackMirror($pdo, $case, $commentText);
                $changed = $changed || $mirrorCleared;
                if ($changed) audit($pdo,$user,'delete_permanently','case_comment',(string)$case['id'],['comment_text'=>$commentText]);
                $pdo->commit();
                respond(['ok'=>$changed]);
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
        }
        if ($method === 'PATCH' && $id !== '' && $action === 'delete') {
            // Student deletion is a single operation. Requiring a separate archive
            // request first made active comments impossible to remove when that
            // intermediate request failed or was blocked by the old owner lookup.
            $allowActiveDelete = $user['role'] === 'student';
            $archiveFilter = $allowActiveDelete ? '' : ' AND m.archived_at IS NOT NULL';
            $ownerStmt=$pdo->prepare('SELECT m.* FROM case_comments m WHERE m.id=?'.$archiveFilter);
            $ownerStmt->execute([$id]);
            $commentMatches=$ownerStmt->fetchAll();
            if (count($commentMatches) > 1) respond(['ok'=>false,'message'=>'Record identity is required to delete this comment.'],409);
            $comment=$commentMatches[0] ?? false;
            if (!$comment) respond(['ok'=>false,'message'=>$allowActiveDelete ? 'Comment not found.' : 'Archived comment not found.'],404);
            // Imported cases may share an ID; authorize against the same scope
            // used when loading comments, never an arbitrary joined case.
            $caseStmt = $pdo->prepare('SELECT * FROM case_records WHERE id=?');
            $caseStmt->execute([$comment['case_id']]);
            $commentCases = $caseStmt->fetchAll();
            $scope = (string)($comment['record_scope'] ?? '');
            $matchingCases = $scope === '' ? $commentCases : array_values(array_filter(
                $commentCases,
                static fn($record) => caseCommentScope($record) === $scope
            ));
            if (count($matchingCases) !== 1) respond(['ok'=>false,'message'=>'Unable to identify the clinical record for this comment.'],409);
            $commentCase = $matchingCases[0];
            $comment['student_id'] = (string)$commentCase['student_id'];
            $comment['instructor_uid'] = $commentCase['instructor_uid'];
            if ($user['role']==='student' && $user['user_uid']!==$comment['student_id']) respond(['ok'=>false,'message'=>'Access denied.'],403);
            ensureInstructorCaseAccess($user, $comment);
            $pdo->beginTransaction();
            try {
                $deleteFilter = $allowActiveDelete ? '' : ' AND archived_at IS NOT NULL';
                $stmt=$pdo->prepare('DELETE FROM case_comments WHERE id=? AND record_scope <=> ?'.$deleteFilter);
                $stmt->execute([$id,$comment['record_scope']]);
                $deleted = $stmt->rowCount() > 0;
                $sourceKey = (string)($comment['source_key'] ?? '');
                // Review comments are also mirrored in case_records.teacher_remarks.
                // Clear the mirror when it contains the deleted comment so the GET
                // endpoint cannot recreate that same comment after deletion.
                if ($deleted && ($sourceKey === '' || strpos($sourceKey, 'legacy-case:') === 0)) {
                    clearCaseFeedbackMirror($pdo, $commentCase, (string)$comment['comment_text']);
                }
                if ($deleted && strpos($sourceKey, 'edit-request:') === 0) {
                    audit($pdo,$user,'supersede_comment_source','case_comment',hash('sha256',caseCommentScope($commentCase).$sourceKey),[]);
                }
                if ($deleted) audit($pdo,$user,'delete_permanently','case_comment',$id);
                $pdo->commit();
                respond(['ok'=>$deleted]);
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
        }
    }
    if ($resource === 'case-role-availability' && $method === 'GET') {
        $user = currentUser($pdo, ['student']);
        $caseNo = trim((string)($_GET['case_no'] ?? ''));
        $patientName = trim((string)($_GET['patient_name'] ?? ''));
        $procedureKey = trim((string)($_GET['procedure_key'] ?? ''));
        if ($caseNo === '' || $patientName === '' || $procedureKey === '') respond(['ok' => false, 'message' => 'case_no, patient_name, and procedure_key are required.'], 422);

        $context = resolveCaseRoleContext(
            $pdo,
            $user['user_uid'],
            trim((string)($_GET['academic_year'] ?? '')),
            $caseNo,
            $patientName,
            $procedureKey,
        );
        $role = clinicalRoleForProcedure($procedureKey);
        if ($context === null) {
            respond([
                'ok' => true,
                'enforced' => false,
                'available' => true,
                'role' => $role,
                'role_label' => $role === null ? null : clinicalRoleLabel($role),
            ]);
        }

        $records = getActiveCaseRoleRecords($pdo, $context);
        $ownedByCurrentStudent = false;
        foreach ($records as $record) {
            if (($record['clinical_role'] ?? '') === $context['role'] && (string)$record['student_id'] === $user['user_uid']) {
                $ownedByCurrentStudent = true;
                break;
            }
        }
        $conflict = findCaseRoleConflict($records, $context['role'], $user['user_uid']);
        $conflictPayload = $conflict ? caseRoleConflictPayload($context) : null;
        respond([
            'ok' => true,
            'enforced' => true,
            'available' => $conflict === null,
            'role' => $context['role'],
            'role_label' => clinicalRoleLabel($context['role']),
            'case_no' => $caseNo,
            'patient_name' => $patientName,
            'owned_by_current_student' => $conflict === null && $ownedByCurrentStudent,
            'message' => $conflictPayload['message'] ?? '',
        ]);
    }

    if ($resource === 'cases') {
        $user = currentUser($pdo, ['admin', 'instructor', 'student']);
        if ($method === 'GET') {
            $archived = ($_GET['archived'] ?? '0') === '1';
            $conditions = [$archived ? 'c.archived_at IS NOT NULL' : 'c.archived_at IS NULL']; $params = [];
            if ($user['role'] === 'student') { $conditions[] = 'c.student_id=?'; $params[] = $user['user_uid']; }
            elseif (!empty($_GET['student_id'])) { $conditions[] = 'c.student_id=?'; $params[] = $_GET['student_id']; }
            if (!empty($_GET['school_year'])) { $conditions[] = 'c.academic_year=?'; $params[] = $_GET['school_year']; }
            $annualYear = trim((string)($_GET['annual_year'] ?? ''));
            if ($annualYear !== '' && preg_match('/^(\d{4})\s*-\s*(\d{4})$/', $annualYear, $yearMatch)) {
                // Annual-record views accept records explicitly assigned to the
                // selected school year, plus legacy records identified by their
                // performed date. This mirrors the previous browser-side filter.
                $periodStart = $yearMatch[1] . '-01-01 00:00:00';
                $periodEnd = ((int)$yearMatch[2] + 1) . '-01-01 00:00:00';
                $conditions[] = '(c.academic_year=? OR (c.date_time_performed>=? AND c.date_time_performed<?))';
                array_push($params, $annualYear, $periodStart, $periodEnd);
            }
            if (!empty($_GET['procedure'])) { $conditions[] = 'c.procedure_key=?'; $params[] = $_GET['procedure']; }
            if (($_GET['summary'] ?? '') === 'dashboard') {
                $stmt = $pdo->prepare("SELECT c.id,c.student_id,c.procedure_key,c.procedure_name,c.case_no,c.patient_name,c.complete_diagnosis,c.date_time_performed,c.facility_name,c.record_status,c.checked_by,c.checked_at,c.created_at,c.updated_at FROM case_records c WHERE " . implode(' AND ', $conditions) . ' ORDER BY c.created_at ASC, c.id ASC');
                $stmt->execute($params);
                respond(['ok' => true, 'cases' => $stmt->fetchAll()]);
            }
            if (($_GET['summary'] ?? '') === 'directory') {
                // Directory and annual-list screens only need ownership, status,
                // year, and timestamps for their counts. Do not load patient or
                // supervisor fields until the instructor opens a student's record.
                $stmt = $pdo->prepare("SELECT c.student_id,c.academic_year,c.record_status,c.instructor_uid,c.created_at,c.updated_at FROM case_records c WHERE " . implode(' AND ', $conditions) . ' ORDER BY c.created_at ASC, c.id ASC');
                $stmt->execute($params);
                respond(['ok' => true, 'cases' => $stmt->fetchAll()]);
            }
            if ($annualYear !== '') {
                // The annual student-detail table uses fields stored on the
                // record itself, so skip the per-row assignment lookup.
                $stmt = $pdo->prepare('SELECT c.* FROM case_records c WHERE ' . implode(' AND ', $conditions) . ' ORDER BY c.created_at ASC, c.id ASC');
                $stmt->execute($params);
                respond(['ok' => true, 'cases' => $stmt->fetchAll()]);
            }
            $stmt = $pdo->prepare("SELECT c.*,
                COALESCE(NULLIF(TRIM(i.display_name), ''), NULLIF(TRIM(i.username), ''), c.instructor_name) AS current_instructor_name,
                (SELECT y.label
                 FROM student_block_assignments a
                 JOIN student_blocks b ON b.id=a.block_id AND b.archived_at IS NULL
                 JOIN school_years y ON y.id=b.school_year_id AND y.archived_at IS NULL
                 WHERE a.student_id=c.student_id AND a.archived_at IS NULL
                 ORDER BY (y.label=c.academic_year) DESC,(y.status='active') DESC,y.start_year DESC
                 LIMIT 1) AS assigned_school_year
                FROM case_records c
                LEFT JOIN instructor_accounts i ON i.account_uid=c.instructor_uid AND i.archived_at IS NULL
                WHERE " . implode(' AND ', $conditions) . ' ORDER BY c.created_at ASC, c.id ASC');
            $stmt->execute($params);
            $cases = $stmt->fetchAll();
            foreach ($cases as &$case) {
                if (array_key_exists('current_instructor_name', $case)) {
                    $case['instructor_name'] = $case['current_instructor_name'];
                    unset($case['current_instructor_name']);
                }
            }
            unset($case);
            respond(['ok' => true, 'cases' => $cases]);
        }
        if ($method === 'PATCH' && $id !== '' && $action === 'assign') {
            if (!in_array($user['role'], ['admin', 'student'], true)) respond(['ok' => false, 'message' => 'Only the student or an administrator can assign an instructor.'], 403);
            $identity = is_array($data['record_identity'] ?? null) ? $data['record_identity'] : [];
            [$where, $params] = caseMutationSelection($id, $identity, $user['role'] === 'student' ? $user['user_uid'] : null);
            $recordStmt = $pdo->prepare("SELECT * FROM case_records WHERE $where LIMIT 2");
            $recordStmt->execute($params);
            $matches = $recordStmt->fetchAll();
            if (count($matches) > 1) respond(['ok' => false, 'message' => 'Multiple records match this selection.'], 409);
            $record = $matches[0] ?? false;
            if (!$record) respond(['ok' => false, 'message' => 'Clinical record not found or already archived.'], 404);

            // A verified record keeps its instructor assignment. Students may
            // assign or change an instructor only while the record is still
            // awaiting review.
            $recordStatus = strtolower(trim((string)($record['record_status'] ?? $record['status'] ?? '')));
            $isVerified = $recordStatus === 'verified'
                || trim((string)($record['checked_by'] ?? '')) !== ''
                || trim((string)($record['checked_at'] ?? '')) !== '';
            if ($user['role'] === 'student' && $isVerified) {
                respond(['ok' => false, 'message' => 'A verified clinical record cannot change its assigned instructor.'], 409);
            }

            $instructorId = trim((string)($data['instructor_id'] ?? $data['instructorId'] ?? ''));
            $instructorName = null;
            if ($instructorId !== '') {
                $instructorStmt = $pdo->prepare("SELECT account_uid,display_name,username FROM instructor_accounts WHERE account_uid=? AND archived_at IS NULL AND status='active' LIMIT 1");
                $instructorStmt->execute([$instructorId]);
                $instructor = $instructorStmt->fetch();
                if (!$instructor) respond(['ok' => false, 'message' => 'Select an active instructor.'], 422);
                $instructorName = trim((string)($instructor['display_name'] ?: $instructor['username']));
            }
            $update = $pdo->prepare("UPDATE case_records SET instructor_uid=?,instructor_name=? WHERE $where LIMIT 1");
            $update->execute([$instructorId !== '' ? $instructorId : null, $instructorName, ...$params]);
            if (trim((string)($record['instructor_uid'] ?? '')) !== $instructorId) audit($pdo, $user, 'assign_instructor', 'case', (string)$record['id'], [
                'instructor_uid' => $instructorId !== '' ? $instructorId : null,
                'instructor_name' => $instructorName,
                'record_identity' => array_intersect_key($record, array_flip(['student_id', 'procedure_key', 'procedure_name', 'case_no', 'academic_year', 'created_at'])),
            ]);
            respond(['ok' => true, 'instructor_uid' => $instructorId, 'instructor_name' => $instructorName]);
        }
        if ($method === 'PATCH' && $id !== '' && $action === '') {
            $identity = is_array($data['record_identity'] ?? null) ? $data['record_identity'] : [];
            $editStep = 'record-lookup';
            [$editWhere, $recordParams] = caseMutationSelection($id, $identity, $user['role'] === 'student' ? $user['user_uid'] : null);
            $recordStmt = $pdo->prepare("SELECT * FROM case_records WHERE $editWhere LIMIT 2");
            $recordStmt->execute($recordParams);
            $matches = $recordStmt->fetchAll();
            if (count($matches) > 1) respond(['ok' => false, 'message' => 'Multiple records match this selection. No records were edited.'], 409);
            $record = $matches[0] ?? false;
            if (!$record) respond(['ok' => false, 'message' => 'Clinical record not found or access is denied.'], 404);
            ensureInstructorCaseAccess($user, $record);

            if ($user['role'] === 'student') {
                $editStep = 'permission-check';
                if (strtolower(trim((string)$record['record_status'])) === 'verified' || !empty($record['checked_by']) || !empty($record['checked_at'])) {
                    respond(['ok' => false, 'message' => 'Verified clinical records are locked and cannot be edited.'], 409);
                }
                if ($record['record_status'] !== 'needs_revision' && !clinicalRecordEditApproval($pdo, $record)) {
                    respond(['ok' => false, 'message' => 'Instructor correction approval is required before editing this record.'], 403);
                }
            }

            $editableFields = [
                'case_no', 'complete_diagnosis', 'date_time_performed', 'patient_name', 'patient_address',
                'facility_name', 'facility_address', 'facility_contact_number', 'supervisor_printed_name',
                'supervisor_contact_number', 'supervisor_position_designation', 'supervisor_license_no',
                'supervisor_license_expiry_date',
            ];
            if (array_key_exists('facility_contact_number', $data)) validateContactNumberInput($data['facility_contact_number'], 'Facility contact number');
            if (array_key_exists('supervisor_contact_number', $data)) validateContactNumberInput($data['supervisor_contact_number'], 'Supervisor contact number');
            $fields = [];
            $params = [];
            foreach ($editableFields as $field) {
                if (array_key_exists($field, $data)) {
                    $fields[] = "$field=?";
                    $params[] = in_array($field, ['date_time_performed', 'supervisor_license_expiry_date'], true)
                        && trim((string)($data[$field] ?? '')) === '' ? null : $data[$field];
                }
            }
            if (!$fields) respond(['ok' => false, 'message' => 'No clinical changes were supplied.'], 422);

            $nextCaseNo = trim((string)($data['case_no'] ?? $record['case_no']));
            $nextPatientName = trim((string)($data['patient_name'] ?? $record['patient_name']));
            if ($nextCaseNo === '' || $nextPatientName === '') respond(['ok' => false, 'message' => 'Case number and patient name are required.'], 422);
            $editStep = 'role-lookup';
            $roleContext = resolveCaseRoleContext($pdo, (string)$record['student_id'], (string)$record['academic_year'], $nextCaseNo, $nextPatientName, (string)$record['procedure_key']);
            $lockNames = $roleContext === null ? [] : caseRoleLockNames($roleContext);
            $roleConflict = null;
            $editStep = 'role-lock';
            if ($lockNames && !acquireCaseRoleLocks($pdo, $lockNames)) respond(['ok' => false, 'message' => 'The patient role is being updated. Please try again.'], 503);
            try {
                $editStep = 'record-lock';
                $pdo->beginTransaction();
                $selected = $pdo->prepare("SELECT * FROM case_records WHERE $editWhere LIMIT 2 FOR UPDATE");
                $selected->execute($recordParams);
                $lockedRecords = $selected->fetchAll();
                if (count($lockedRecords) !== 1) {
                    throw new RuntimeException('The selected record changed. Refresh before editing.');
                }
                if ($user['role'] === 'student' && (strtolower(trim((string)$lockedRecords[0]['record_status'])) === 'verified' || !empty($lockedRecords[0]['checked_by']) || !empty($lockedRecords[0]['checked_at']))) {
                    $pdo->rollBack();
                    respond(['ok' => false, 'message' => 'Verified clinical records are locked and cannot be edited.'], 409);
                }
                $editStep = 'permission-lock';
                $recordApproval = $user['role'] === 'student' ? clinicalRecordEditApproval($pdo, $lockedRecords[0], true) : null;
                if ($user['role'] === 'student' && $lockedRecords[0]['record_status'] !== 'needs_revision' && !$recordApproval) {
                    $pdo->rollBack();
                    throw new RuntimeException('The correction approval was already used or withdrawn.');
                }
                $editStep = 'role-check';
                if ($roleContext !== null) {
                    $roleConflict = findCaseRoleConflict(getActiveCaseRoleRecords($pdo, $roleContext), $roleContext['role'], (string)$record['student_id']);
                }
                if ($roleConflict === null) {
                    $fields[] = 'record_status=?';
                    $params[] = 'submitted';
                    $fields[] = 'teacher_remarks=?';
                    $params[] = null;
                    $fields[] = 'checked_by=NULL';
                    $fields[] = 'checked_at=NULL';
                    $editStep = 'record-update';
                    $update = $pdo->prepare('UPDATE case_records SET ' . implode(',', $fields) . " WHERE $editWhere LIMIT 1");
                    $update->execute(array_merge($params, $recordParams));
                    if ($user['role'] === 'student' && $recordApproval) {
                        $editStep = 'permission-consume';
                        consumeClinicalRecordEditApproval($pdo, $recordApproval);
                    }
                    $editStep = 'audit';
                    audit($pdo, $user, 'update', 'case', (string)$record['id'], ['fields' => array_values(array_intersect($editableFields, array_keys($data))), 'record_identity' => $identity]);
                }
                $editStep = 'commit';
                $pdo->commit();
            } finally {
                releaseCaseRoleLocks($pdo, $lockNames);
            }
            if ($roleConflict !== null) respond(caseRoleConflictPayload($roleContext), 409);
            respond(['ok' => true]);
        }
        if ($method === 'PATCH' && $id !== '' && $action === 'review') {
            $reviewStep = 'validation';
            if (!in_array($user['role'], ['admin', 'instructor'], true)) respond(['ok' => false, 'message' => 'Access denied.'], 403);
            $statusMap = ['Draft' => 'submitted', 'Submitted' => 'submitted', 'Under Review' => 'reviewed', 'Changes Requested' => 'needs_revision', 'Resubmitted' => 'submitted', 'Verified' => 'verified', 'Invalid' => 'invalid', 'Archived' => 'archived'];
            $requested = (string)($data['status'] ?? '');
            $status = $statusMap[$requested] ?? $requested;
            if (!in_array($status, ['submitted', 'reviewed', 'verified', 'needs_revision', 'invalid', 'archived'], true)) respond(['ok' => false, 'message' => 'Invalid record status.'], 422);
            if (in_array($status, ['needs_revision', 'invalid'], true) && trim((string)($data['remarks'] ?? '')) === '') {
                respond(['ok' => false, 'message' => 'Explain what needs to be corrected before requesting changes or marking a record invalid.'], 422);
            }
            $instructorId = $data['instructor_id'] ?? $data['instructorId'] ?? null;
            $instructorName = $data['instructor_name'] ?? $data['instructorName'] ?? null;
            $reviewIdentity = is_array($data['record_identity'] ?? null) ? $data['record_identity'] : [];
            if ($id === 'resolve') requireFields($reviewIdentity, ['student_id', 'procedure_key', 'case_no', 'patient_name']);
            $pdo->beginTransaction();
            {
                $reviewStep = 'lookup';
                [$reviewWhere, $reviewParams] = caseMutationSelection($id, $reviewIdentity);
                $recordStmt = $pdo->prepare("SELECT * FROM case_records WHERE $reviewWhere LIMIT 2 FOR UPDATE");
                $recordStmt->execute($reviewParams);
                $matches = $recordStmt->fetchAll();
                if (count($matches) > 1) {
                    $pdo->rollBack();
                    respond(['ok' => false, 'message' => 'More than one clinical record matches this selection. Open the specific record with its database ID before verifying.'], 409);
                }
                $reviewRecord = $matches[0] ?? false;
                if ($reviewRecord) $id = (string)$reviewRecord['id'];
            }
            if (!$reviewRecord) {
                $pdo->rollBack();
                respond(['ok' => false, 'message' => 'Clinical record not found or already archived.'], 404);
            }
            if ($user['role'] === 'instructor' && (string)($reviewRecord['instructor_uid'] ?? '') !== (string)$user['user_uid']) {
                $pdo->rollBack();
                respond(['ok' => false, 'message' => 'This clinical record is assigned to another instructor.'], 403);
            }
            $reviewRemarks = trim((string)($data['remarks'] ?? ''));
            if ($status === 'verified') {
                $missing = missingClinicalFields($reviewRecord);
                if ($missing) {
                    $pdo->rollBack();
                    respond(['ok' => false, 'message' => 'Complete these fields before verification: ' . implode(', ', $missing) . '.', 'missing_fields' => $missing], 422);
                }
                validateContactNumberInput($reviewRecord['facility_contact_number'], 'Facility contact number');
                validateContactNumberInput($reviewRecord['supervisor_contact_number'], 'Supervisor contact number');
            }
            // Decide verification in PHP rather than comparing untyped bound
            // strings inside SQL IF expressions on the hosting connection.
            $checkedAtSql = $status === 'verified' ? 'NOW()' : 'NULL';
            $checkedBy = $status === 'verified' ? $instructorName : null;
            $reviewStep = 'update';
            $stmt = $pdo->prepare("UPDATE case_records SET record_status=?,teacher_remarks=?,checked_by=?,checked_at=$checkedAtSql,instructor_uid=COALESCE(?,instructor_uid),instructor_name=COALESCE(?,instructor_name) WHERE $reviewWhere LIMIT 1");
            $stmt->execute(array_merge([$status, $data['remarks'] ?? null, $checkedBy, $instructorId, $instructorName], $reviewParams));
            if ($reviewRemarks !== '') {
                $reviewCommentScope = caseCommentScope($reviewRecord);
                $commentAuthor = trim((string)($instructorName ?? '')) ?: trim((string)($reviewRecord['instructor_name'] ?? '')) ?: 'Not assigned';
                $commentStmt = $pdo->prepare('INSERT INTO case_comments (case_id,author_uid,author_name,author_role,comment_text,record_scope) VALUES (?,?,?,?,?,?)');
                $commentStmt->execute([(string)$reviewRecord['id'], $user['user_uid'], $commentAuthor, $user['role'] === 'admin' ? 'admin' : 'instructor', $reviewRemarks, $reviewCommentScope]);
                pruneCaseFeedback($pdo, $reviewRecord, $user);
            }
            $reviewStep = 'audit';
            audit($pdo, $user, 'review', 'case', $id, ['status' => $requested, 'remarks' => $data['remarks'] ?? null, 'record_identity' => array_intersect_key($reviewRecord, array_flip(['student_id', 'procedure_key', 'procedure_name', 'case_no', 'academic_year', 'created_at']))]);
            $reviewStep = 'commit';
            $pdo->commit();
            respond(['ok' => true]);
        }
        if ($method === 'POST') {
            requireFields($data, ['student_id', 'procedure_key', 'case_no', 'patient_name']);
            $missing = missingClinicalFields($data);
            if ($missing) respond(['ok' => false, 'message' => 'Complete the following fields before adding the record: ' . implode(', ', $missing) . '.', 'missing_fields' => $missing], 422);
            if ($user['role'] === 'student' && $user['user_uid'] !== (string)$data['student_id']) respond(['ok' => false, 'message' => 'Access denied.'], 403);
            // Students may not add more records once the verified requirement is met.
            // Keep this server-side so the limit cannot be bypassed by calling the API directly.
            $procedureTargets = ['delivery-handled' => 20, 'delivery-assisted' => 10, 'internal-exam' => 20, 'suturing' => 5, 'iv-insertion' => 5];
            $procedureKey = trim((string)$data['procedure_key']);
            if ($user['role'] === 'student' && isset($procedureTargets[$procedureKey])) {
                $verifiedStmt = $pdo->prepare("SELECT COUNT(*) FROM case_records WHERE student_id=? AND procedure_key=? AND record_status='verified' AND archived_at IS NULL");
                $verifiedStmt->execute([(string)$data['student_id'], $procedureKey]);
                if ((int)$verifiedStmt->fetchColumn() >= $procedureTargets[$procedureKey]) {
                    respond(['ok' => false, 'message' => 'This procedure is locked because you reached the required number of verified cases.'], 409);
                }
            }
            validateContactNumberInput($data['facility_contact_number'] ?? null, 'Facility contact number');
            validateContactNumberInput($data['supervisor_contact_number'] ?? null, 'Supervisor contact number');
            $requestedAcademicYear = trim((string)($data['academic_year'] ?? ''));
            $yearStmt = $pdo->prepare("SELECT y.label
                FROM student_block_assignments a
                JOIN student_blocks b ON b.id=a.block_id AND b.archived_at IS NULL
                JOIN school_years y ON y.id=b.school_year_id AND y.archived_at IS NULL
                WHERE a.student_id=? AND a.archived_at IS NULL
                ORDER BY (y.label=?) DESC,(y.status='active') DESC,y.start_year DESC
                LIMIT 1");
            $yearStmt->execute([$data['student_id'], $requestedAcademicYear]);
            $assignedAcademicYear = trim((string)($yearStmt->fetchColumn() ?: ''));
            $academicYear = $assignedAcademicYear !== ''
                ? $assignedAcademicYear
                : ($requestedAcademicYear !== '' ? $requestedAcademicYear : null);
            $caseNo = trim((string)$data['case_no']);
            $patientName = trim((string)$data['patient_name']);
            $roleContext = resolveCaseRoleContext($pdo, (string)$data['student_id'], (string)($academicYear ?? ''), $caseNo, $patientName, (string)$data['procedure_key']);
            $lockNames = [];
            $roleConflict = null;
            $inserted = false;
            $caseId = '';
            $duplicateCase = false;
            if ($roleContext !== null) {
                $lockNames = caseRoleLockNames($roleContext);
            }
            // Also serialize submissions without a block assignment. Browser
            // click guards cannot protect retries or requests from another tab.
            $lockNames[] = 'midwife-submit-' . substr(hash('sha256', (string)$data['student_id']), 0, 40);
            sort($lockNames, SORT_STRING);
            if (!acquireCaseRoleLocks($pdo, $lockNames)) respond(['ok' => false, 'message' => 'The patient role is being updated. Please try again.'], 503);

            try {
                $existing = $pdo->prepare("SELECT id FROM case_records WHERE student_id=? AND procedure_key=? AND academic_year <=> ? AND LOWER(TRIM(case_no))=LOWER(TRIM(?)) AND LOWER(TRIM(patient_name))=LOWER(TRIM(?)) AND archived_at IS NULL LIMIT 1");
                $existing->execute([$data['student_id'], $data['procedure_key'], $academicYear, $caseNo, $patientName]);
                $duplicateCase = (bool)$existing->fetchColumn();
                if ($roleContext !== null) {
                    $roleConflict = findCaseRoleConflict(
                        getActiveCaseRoleRecords($pdo, $roleContext),
                        $roleContext['role'],
                        (string)$data['student_id'],
                    );
                }
                if ($roleConflict === null && !$duplicateCase) {
                    $stmt = $pdo->prepare('INSERT INTO case_records (student_id, student_name, instructor_uid, instructor_name, academic_year, procedure_key, procedure_name, case_no, complete_diagnosis, date_time_performed, patient_name, patient_address, facility_name, facility_address, facility_contact_number, supervisor_printed_name, supervisor_contact_number, supervisor_position_designation, supervisor_license_no, supervisor_license_expiry_date) SELECT s.student_id,s.student_name,?,?,?,p.procedure_key,p.procedure_name,?,?,?,?,?,?,?,?,?,?,?,?,? FROM students s JOIN procedures p ON p.procedure_key=? WHERE s.student_id=? AND s.archived_at IS NULL');
                    $stmt->execute([$data['instructor_uid'] ?? null,$data['instructor_name'] ?? null,$academicYear,$caseNo,$data['complete_diagnosis'] ?? null,$data['date_time_performed'] ?? null,$data['patient_name'] ?? null,$data['patient_address'] ?? null,$data['facility_name'] ?? null,$data['facility_address'] ?? null,$data['facility_contact_number'] ?? null,$data['supervisor_printed_name'] ?? null,$data['supervisor_contact_number'] ?? null,$data['supervisor_position_designation'] ?? null,$data['supervisor_license_no'] ?? null,$data['supervisor_license_expiry_date'] ?? null,$data['procedure_key'],$data['student_id']]);
                    $inserted = $stmt->rowCount() > 0;
                    $caseId = (string)$pdo->lastInsertId();
                }
            } finally {
                releaseCaseRoleLocks($pdo, $lockNames);
            }

            if ($roleConflict !== null) respond(caseRoleConflictPayload($roleContext), 409);
            if ($duplicateCase) respond(['ok' => false, 'code' => 'duplicate_submission', 'message' => 'This case is already recorded for this student, procedure, and academic year.'], 409);
            if ($inserted) audit($pdo, $user, 'create', 'case', $caseId, ['student_id' => $data['student_id'], 'procedure_key' => $data['procedure_key'], 'record_identity' => ['student_id' => $data['student_id'], 'procedure_key' => $data['procedure_key'], 'case_no' => $caseNo, 'academic_year' => $academicYear]]);
            respond(['ok' => $inserted, 'id' => $caseId], 201);
        }
        if ($method === 'PATCH' && $id !== '' && $action === 'comment') {
            if (!in_array($user['role'], ['admin', 'instructor'], true)) respond(['ok' => false, 'message' => 'Access denied.'], 403);
            $remarks = trim((string)($data['remarks'] ?? ''));
            if ($remarks === '') respond(['ok' => false, 'message' => 'A comment is required.'], 422);
            $identity = is_array($data['record_identity'] ?? null) ? $data['record_identity'] : [];
            if ($identity !== [] || $id === 'resolve') {
                if ($identity === []) respond(['ok' => false, 'message' => 'Record identity is required.'], 422);
                [$commentWhere, $commentParams] = caseMutationSelection($id, $identity);
                $caseStmt = $pdo->prepare("SELECT * FROM case_records WHERE $commentWhere LIMIT 2");
                $caseStmt->execute($commentParams);
                $matches = $caseStmt->fetchAll();
                if (count($matches) > 1) respond(['ok' => false, 'message' => 'Multiple records match this selection. No comment was saved.'], 409);
                $case = $matches[0] ?? false;
            } else {
                $commentWhere = 'id=? AND archived_at IS NULL';
                $commentParams = [$id];
                $caseStmt=$pdo->prepare("SELECT * FROM case_records WHERE $commentWhere LIMIT 2");
                $caseStmt->execute($commentParams);
                $matches = $caseStmt->fetchAll();
                if (count($matches) > 1) respond(['ok'=>false,'message'=>'Multiple records match this selection. No comment was saved.'],409);
                $case=$matches[0] ?? false;
            }
            if (!$case) respond(['ok'=>false,'message'=>'Case not found.'],404);
            ensureInstructorCaseAccess($user, $case);
            $id = (string)$case['id'];
            $authorName=trim((string)($data['checked_by'] ?? '')) ?: ($case['instructor_name'] ?: 'Not assigned');
            $pdo->beginTransaction();
            $stmt=$pdo->prepare('INSERT INTO case_comments (case_id,author_uid,author_name,author_role,comment_text,record_scope) VALUES (?,?,?,?,?,?)');
            $stmt->execute([$id,$user['user_uid'],$authorName,$user['role']==='admin'?'admin':'instructor',$remarks,caseCommentScope($case)]);
            $commentId=(string)$pdo->lastInsertId();
            pruneCaseFeedback($pdo, $case, $user);
            $pdo->prepare("UPDATE case_records SET teacher_remarks=? WHERE $commentWhere LIMIT 1")->execute(array_merge([$remarks], $commentParams));
            audit($pdo,$user,'comment','case',$id,['comment_id'=>$commentId,'remarks'=>$remarks,'record_identity'=>array_intersect_key($case, array_flip(['student_id','procedure_key','procedure_name','case_no','academic_year','created_at']))]);
            $pdo->commit();
            respond(['ok'=>true,'id'=>$commentId]);
        }
        if ($method === 'PATCH' && $id !== '' && $action === 'archive') {
            $identity = is_array($data['record_identity'] ?? null) ? $data['record_identity'] : [];
            [$where, $params] = caseMutationSelection($id, $identity, $user['role'] === 'student' ? $user['user_uid'] : null);
            $pdo->beginTransaction();
            $selected = $pdo->prepare("SELECT id,record_status,checked_by,checked_at FROM case_records WHERE $where LIMIT 2 FOR UPDATE");
            $selected->execute($params);
            $matches = $selected->fetchAll();
            if (count($matches) !== 1) {
                $pdo->rollBack();
                respond(['ok' => false, 'message' => count($matches) ? 'Multiple records share this identity. No records were archived.' : 'Active record not found.'], count($matches) ? 409 : 404);
            }
            if ($user['role'] === 'student' && (strtolower(trim((string)$matches[0]['record_status'])) === 'verified' || !empty($matches[0]['checked_by']) || !empty($matches[0]['checked_at']))) {
                $pdo->rollBack();
                respond(['ok' => false, 'message' => 'Verified clinical records are locked and cannot be archived.'], 409);
            }
            if ($user['role'] === 'instructor') {
                $access = $pdo->prepare('SELECT instructor_uid FROM case_records WHERE id=? LIMIT 1');
                $access->execute([(string)$matches[0]['id']]);
                $accessRecord = $access->fetch();
                if (!$accessRecord || (string)($accessRecord['instructor_uid'] ?? '') !== (string)$user['user_uid']) {
                    $pdo->rollBack();
                    respond(['ok' => false, 'message' => 'This clinical record is assigned to another instructor.'], 403);
                }
            }
            // Archiving changes visibility only; retain the original review state.
            $stmt = $pdo->prepare("UPDATE case_records SET archived_at=NOW() WHERE $where LIMIT 1");
            $stmt->execute($params);
            audit($pdo, $user, 'archive', 'case', (string)$matches[0]['id'], ['record_identity' => $identity]);
            $pdo->commit();
            respond(['ok' => $stmt->rowCount() === 1]);
        }
        if ($method === 'PATCH' && $id !== '' && $action === 'restore') {
            $identity = is_array($data['record_identity'] ?? null) ? $data['record_identity'] : [];
            [$where, $params] = caseMutationSelection($id, $identity, $user['role'] === 'student' ? $user['user_uid'] : null, true);
            $recordStmt = $pdo->prepare("SELECT * FROM case_records WHERE $where LIMIT 2");
            $recordStmt->execute($params);
            $matches = $recordStmt->fetchAll();
            if (count($matches) > 1) respond(['ok' => false, 'message' => 'Multiple archived records match these details. No records were restored.'], 409);
            $record = $matches[0] ?? false;
            if (!$record) respond(['ok' => false, 'message' => 'Archived case not found.'], 404);
            ensureInstructorCaseAccess($user, $record);

            $recordAcademicYear = trim((string)($record['academic_year'] ?? ''));
            $roleContext = $recordAcademicYear === ''
                ? null
                : resolveCaseRoleContext($pdo, (string)$record['student_id'], $recordAcademicYear, (string)$record['case_no'], (string)($record['patient_name'] ?? ''), (string)$record['procedure_key']);
            $lockNames = [];
            $roleConflict = null;
            $restored = false;
            if ($roleContext !== null) {
                $lockNames = caseRoleLockNames($roleContext);
                if (!acquireCaseRoleLocks($pdo, $lockNames)) respond(['ok' => false, 'message' => 'The patient role is being updated. Please try again.'], 503);
            }

            try {
                $pdo->beginTransaction();
                $selected = $pdo->prepare("SELECT * FROM case_records WHERE $where LIMIT 2 FOR UPDATE");
                $selected->execute($params);
                $matches = $selected->fetchAll();
                if (count($matches) !== 1) {
                    $pdo->rollBack();
                    throw new RuntimeException('The archived selection changed. Refresh before restoring.');
                }
                // Restoring reactivates this student's own archived case. A later
                // case entered by another student must not permanently block it.
                $roleConflict = null;
                if ($roleConflict === null) {
                    $restoreStatus = strtolower(trim((string)$matches[0]['record_status']));
                    if ($restoreStatus === '' || $restoreStatus === 'archived') {
                        $restoreStatus = !empty($matches[0]['checked_by']) || !empty($matches[0]['checked_at'])
                            ? 'verified'
                            : 'submitted';
                    }
                    $stmt = $pdo->prepare("UPDATE case_records SET archived_at=NULL, record_status=? WHERE $where LIMIT 1");
                    $stmt->execute(array_merge([$restoreStatus], $params));
                    $restored = $stmt->rowCount() === 1;
                }
                if ($restored) audit($pdo, $user, 'restore', 'case', (string)$record['id'], ['record_identity' => $identity]);
                $pdo->commit();
            } finally {
                releaseCaseRoleLocks($pdo, $lockNames);
            }

            if ($roleConflict !== null) respond(caseRoleConflictPayload($roleContext), 409);
            respond(['ok' => $restored]);
        }
        if ($method === 'PATCH' && $id !== '' && $action === 'delete') {
            $where = $user['role'] === 'student' ? ' AND student_id=?' : ($user['role'] === 'instructor' ? ' AND instructor_uid=?' : '');
            $params = [$id];
            if ($where) $params[] = $user['user_uid'];
            $stmt = $pdo->prepare('DELETE FROM case_records WHERE id=? AND archived_at IS NOT NULL' . $where);
            $stmt->execute($params);
            if ($stmt->rowCount() > 0) audit($pdo, $user, 'delete_permanently', 'case', $id);
            respond(['ok' => $stmt->rowCount() > 0]);
        }
        if ($method === 'DELETE' && $id !== '') {
            $where = $user['role'] === 'student' ? ' AND student_id=?' : ($user['role'] === 'instructor' ? ' AND instructor_uid=?' : ''); $params = [$id]; if ($where) $params[] = $user['user_uid'];
            $stmt = $pdo->prepare('DELETE FROM case_records WHERE id=? AND archived_at IS NOT NULL' . $where);
            $stmt->execute($params); audit($pdo, $user, 'delete_permanently', 'case', $id); respond(['ok' => $stmt->rowCount() > 0]);
        }
    }

    if ($resource === 'edit-requests') {
        $user = currentUser($pdo, ['admin', 'instructor', 'student']);
        if ($method === 'GET') {
            $archived = ($_GET['archived'] ?? '0') === '1';
            // The student's record controls need decisions even after notifications are dismissed.
            $includeDismissed = $user['role'] === 'student' && ($_GET['include_dismissed'] ?? '0') === '1';
            $where = $user['role'] === 'student'
                ? ' AND edit_requests.student_id=?' . ($includeDismissed ? '' : ' AND edit_requests.student_dismissed_at IS NULL')
                : ($archived
                    ? ' AND edit_requests.archived_at IS NOT NULL AND edit_requests.student_dismissed_at IS NULL'
                    : ' AND edit_requests.archived_at IS NULL AND edit_requests.reviewer_dismissed_at IS NULL AND edit_requests.student_dismissed_at IS NULL');
            $stmt = $pdo->prepare('SELECT edit_requests.*, students.student_name FROM edit_requests LEFT JOIN students ON students.student_id=edit_requests.student_id WHERE 1=1' . $where . ' ORDER BY edit_requests.requested_at DESC');
            $stmt->execute($user['role'] === 'student' ? [$user['user_uid']] : []);
            $requests = $stmt->fetchAll();
            if ($user['role'] === 'instructor') {
                $requests = array_values(array_filter($requests, static fn($request) => instructorOwnsEditRequest($pdo, $request, (string)$user['user_uid'])));
            }
            $legacyReviewer = $pdo->prepare('SELECT CASE
                    WHEN audit_trail.actor_role = \'instructor\' THEN COALESCE(instructor_accounts.display_name, instructor_accounts.username, audit_trail.actor_uid)
                    WHEN audit_trail.actor_role = \'admin\' THEN \'Administrator\'
                    ELSE audit_trail.actor_uid
                END
                FROM audit_trail
                LEFT JOIN instructor_accounts ON instructor_accounts.account_uid = audit_trail.actor_uid
                WHERE audit_trail.entity_type = \'edit_request\'
                  AND audit_trail.entity_uid = ?
                  AND audit_trail.action_name = ?
                ORDER BY ABS(TIMESTAMPDIFF(SECOND, audit_trail.created_at, ?)), audit_trail.id DESC
                LIMIT 1');
            foreach ($requests as &$request) {
                if ($user['role'] === 'admin') {
                    $identity = json_decode((string)($request['record_identity'] ?? ''), true);
                    if (is_array($identity) && $identity) {
                        [$selection, $selectionParams] = caseMutationSelection('resolve', $identity, (string)$request['student_id']);
                    } else {
                        $selection = "student_id=? AND REPLACE(LOWER(TRIM(procedure_key)), '-', ' ')=? AND archived_at IS NULL";
                        $selectionParams = [$request['student_id'], editPermissionProcedure((string)$request['procedure_key'])];
                    }
                    $assigned = $pdo->prepare("SELECT c.case_no, COALESCE(NULLIF(TRIM(i.display_name), ''), NULLIF(TRIM(i.username), ''), NULLIF(TRIM(c.instructor_name), ''), CASE WHEN NULLIF(TRIM(c.instructor_uid), '') IS NOT NULL THEN 'Instructor name unavailable' ELSE 'Not assigned' END) AS instructor_name FROM (SELECT * FROM case_records WHERE $selection) c LEFT JOIN instructor_accounts i ON i.account_uid=c.instructor_uid");
                    $assigned->execute($selectionParams);
                    $numbers = json_decode((string)$request['case_numbers'], true);
                    $names = [];
                    foreach ($assigned->fetchAll() as $case) {
                        if (is_array($identity) && $identity) {
                            $names[] = $case['instructor_name'];
                            continue;
                        }
                        foreach (is_array($numbers) ? $numbers : [] as $number) {
                            if (caseNumbersMatch((string)$number, (string)$case['case_no'])) {
                                $names[] = $case['instructor_name'];
                                break;
                            }
                        }
                    }
                    $request['assigned_instructor_name'] = $names ? implode(', ', array_unique($names)) : 'Case link unavailable';
                }
                if ($user['role'] === 'student') {
                    $assigned = $pdo->prepare("SELECT c.case_no, COALESCE(NULLIF(TRIM(i.display_name), ''), NULLIF(TRIM(i.username), ''), NULLIF(TRIM(c.instructor_name), ''), CASE WHEN NULLIF(TRIM(c.instructor_uid), '') IS NOT NULL THEN 'Instructor name unavailable' ELSE 'Not assigned' END) AS instructor_name FROM case_records c LEFT JOIN instructor_accounts i ON i.account_uid=c.instructor_uid WHERE c.student_id=? AND REPLACE(LOWER(TRIM(c.procedure_key)), '-', ' ')=? AND c.archived_at IS NULL");
                    $assigned->execute([$request['student_id'], editPermissionProcedure((string)$request['procedure_key'])]);
                    $numbers = json_decode((string)$request['case_numbers'], true);
                    $numbers = is_array($numbers) ? array_map('strval', $numbers) : [];
                    $names = [];
                    foreach ($assigned->fetchAll() as $case) {
                        foreach ($numbers as $requestedNumber) {
                            if (caseNumbersMatch((string)$requestedNumber, (string)$case['case_no'])) {
                                $names[] = $case['instructor_name'];
                                break;
                            }
                        }
                    }
                    $request['assigned_instructor_name'] = $names ? implode(', ', array_unique($names)) : 'Case link unavailable';
                }
                if (trim((string)($request['reviewer_name'] ?? '')) !== '') continue;
                $decisionAction = $request['status'] === 'approved' ? 'approve' : ($request['status'] === 'rejected' ? 'reject' : '');
                $decisionAt = $request['status'] === 'approved' ? ($request['approved_at'] ?? '') : ($request['rejected_at'] ?? '');
                if ($decisionAction === '' || $decisionAt === '') continue;
                $legacyReviewer->execute([(string)$request['id'], $decisionAction, $decisionAt]);
                $request['reviewer_name'] = $legacyReviewer->fetchColumn() ?: null;
            }
            unset($request);
            respond(['ok' => true, 'requests' => $requests]);
        }
        if ($method === 'POST' && $user['role'] === 'student') {
            requireFields($data, ['procedure_key', 'procedure_name']);
            $reason = is_string($data['request_reason'] ?? null) ? trim($data['request_reason']) : '';
            if ($reason === '' || mb_strlen($reason) > 2000) respond(['ok'=>false, 'message'=>'Please provide an edit request reason (up to 2000 characters).'], 422);
            if (!columnExists($pdo, 'edit_requests', 'request_reason')) respond(['ok'=>false, 'message'=>'Edit request reasons are not configured yet. Please contact the administrator.'], 503);
            $identity = is_array($data['record_identity'] ?? null) ? $data['record_identity'] : [];
            if (!$identity) respond(['ok' => false, 'message' => 'Refresh the page and select the record again. Record identity is required.'], 422);
            [$where, $params] = caseMutationSelection('resolve', $identity, (string)$user['user_uid']);
            $pdo->beginTransaction();
            $selected = $pdo->prepare("SELECT * FROM case_records WHERE $where LIMIT 2 FOR UPDATE");
            $selected->execute($params);
            $matches = $selected->fetchAll();
            if (count($matches) !== 1) {
                $pdo->rollBack();
                respond(['ok' => false, 'message' => 'The selected record changed or is ambiguous. Refresh and select it again.'], 409);
            }
            $record = $matches[0];
            if (strtolower(trim((string)$record['record_status'])) === 'verified' || !empty($record['checked_by']) || !empty($record['checked_at'])) {
                $pdo->rollBack();
                respond(['ok' => false, 'message' => 'Verified clinical records are locked and cannot request edits.'], 409);
            }
            $data['procedure_key'] = $record['procedure_key'];
            $data['procedure_name'] = $record['procedure_name'];
            $caseNumbers = [(string)$record['case_no']];
            $stmt = $pdo->prepare('INSERT INTO edit_requests (student_id, procedure_key, procedure_name, case_numbers, record_identity, request_reason) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute([$user['user_uid'],$data['procedure_key'],$data['procedure_name'],json_encode($caseNumbers),json_encode($identity),$reason]);
            $requestId = (string)$pdo->lastInsertId();
            $notice = $pdo->prepare('INSERT INTO notification_history (event_type,student_id,procedure_key,procedure_type,case_no,request_id,message) VALUES (?,?,?,?,?,?,?)');
            $notice->execute(['edit_request_submitted', $user['user_uid'], $data['procedure_key'], $data['procedure_name'], implode(', ', array_map('strval', $caseNumbers)), $requestId, 'A student submitted a clinical record edit request.']);
            $pdo->commit();
            respond(['ok'=>true,'id'=>$requestId],201);
        }
        $detailDecision = $method === 'PATCH' && $action === '' && in_array($id, ['approve', 'reject'], true);
        if ($method === 'PATCH' && (($id !== '' && in_array($action, ['approve','reject','archive','restore'], true)) || $detailDecision)) {
            if ($detailDecision) $action = $id;
            if ($action !== 'archive' && !in_array($user['role'], ['admin','instructor'], true)) respond(['ok'=>false,'message'=>'Access denied.'],403);
            $pdo->beginTransaction();
            $requestWhere = $detailDecision ? '1=1' : 'id=?';
            $requestParams = $detailDecision ? [] : [$id];
            if (in_array($action, ['approve', 'reject'], true)) $requestWhere .= ' AND archived_at IS NULL';
            $requestIdentity = is_array($data['request_identity'] ?? null) ? $data['request_identity'] : [];
            if ($detailDecision) {
                foreach (['student_id', 'procedure_key', 'case_numbers', 'requested_at'] as $field) {
                    if (!array_key_exists($field, $requestIdentity)) respond(['ok'=>false,'message'=>'Edit request details are incomplete.'],422);
                }
            }
            foreach (['student_id', 'procedure_key', 'case_numbers', 'requested_at'] as $field) {
                if (!array_key_exists($field, $requestIdentity)) continue;
                $requestWhere .= " AND `$field`=?";
                $requestParams[] = is_array($requestIdentity[$field]) ? json_encode($requestIdentity[$field]) : $requestIdentity[$field];
            }
            $lockedRequest = $pdo->prepare("SELECT * FROM edit_requests WHERE $requestWhere LIMIT 2 FOR UPDATE");
            $lockedRequest->execute($requestParams);
            $requestMatches = $lockedRequest->fetchAll();
            if (count($requestMatches) > 1) {
                $pdo->rollBack();
                respond(['ok'=>false,'message'=>'Multiple correction requests match this selection. No requests were changed.'],409);
            }
            $currentRequest = $requestMatches[0] ?? false;
            if (!$currentRequest || ($user['role'] === 'student' && $currentRequest['student_id'] !== $user['user_uid'])) {
                $pdo->rollBack();
                respond(['ok'=>false,'message'=>'Edit request not found.'],404);
            }
            $resolvedRequestId = (string)$currentRequest['id'];
            if ($user['role'] === 'instructor' && !instructorOwnsEditRequest($pdo, $currentRequest, (string)$user['user_uid'])) {
                $pdo->rollBack();
                respond(['ok'=>false,'message'=>'This edit request is not assigned to you.'],403);
            }
            $nextStatus = $action === 'approve' ? 'approved' : 'rejected';
            if (in_array($action, ['approve','reject'], true) && ($currentRequest['archived_at'] !== null || $currentRequest['status'] === $nextStatus)) {
                $pdo->commit();
                respond(['ok' => $currentRequest['archived_at'] === null]);
            }
            $reviewerName = null;
            if (in_array($action, ['approve', 'reject'], true)) {
                if ($user['role'] === 'admin') {
                    $reviewerName = 'Administrator';
                } else {
                    $reviewer = $pdo->prepare('SELECT COALESCE(NULLIF(TRIM(display_name), \'\'), NULLIF(TRIM(username), \'\'), account_uid) FROM instructor_accounts WHERE account_uid=? LIMIT 1');
                    $reviewer->execute([$user['user_uid']]);
                    $reviewerName = (string)($reviewer->fetchColumn() ?: $user['user_uid']);
                }
            }
            $sql = $action === 'approve'
                ? "UPDATE edit_requests SET status='approved', approved_at=NOW(), reviewer_name=? WHERE id=? AND archived_at IS NULL"
                : ($action === 'reject'
                    ? "UPDATE edit_requests SET status='rejected', rejection_remarks=?, rejected_at=NOW(), reviewer_name=? WHERE id=? AND archived_at IS NULL"
                    : ($action === 'restore'
                        ? 'UPDATE edit_requests SET archived_at=NULL WHERE id=? AND archived_at IS NOT NULL'
                        : ($user['role'] === 'student'
                            ? 'UPDATE edit_requests SET student_dismissed_at=NOW() WHERE id=? AND student_dismissed_at IS NULL'
                            : 'UPDATE edit_requests SET reviewer_dismissed_at=NOW() WHERE id=? AND reviewer_dismissed_at IS NULL')));
            $sql = str_replace('WHERE id=?', "WHERE $requestWhere", $sql) . ' LIMIT 1';
            $params = $action === 'approve'
                ? array_merge([$reviewerName], $requestParams)
                : ($action === 'reject'
                    ? array_merge([$data['remarks'] ?? '', $reviewerName], $requestParams)
                    : $requestParams);
            $stmt=$pdo->prepare($sql);$stmt->execute($params);
            if (in_array($action,['approve','reject'],true)) {
                $request=$currentRequest;
                if ($request) {
                    $approved=$action==='approve'?1:0;
                    setClinicalEditPermission($pdo, $request['student_id'], $request['procedure_key'], (bool)$approved);
                    $caseNumbers = json_decode((string)($request['case_numbers'] ?? ''), true);
                    $caseNumber = is_array($caseNumbers) ? implode(', ', array_filter(array_map('strval', $caseNumbers), static fn($value) => trim($value) !== '')) : '';
                    $notice=$pdo->prepare('INSERT INTO notification_history (event_type,student_id,procedure_key,procedure_type,case_no,request_id,message,remarks) VALUES (?,?,?,?,?,?,?,?)');
                    $notice->execute(['edit_request_'.$action,$request['student_id'],$request['procedure_key'],$request['procedure_name'],$caseNumber ?: null,$resolvedRequestId,'Your edit request was '.$action.'.',$data['remarks']??null]);
                }
            }
            $changed = $stmt->rowCount() > 0;
            if ($changed) audit($pdo,$user,$action,'edit_request',$resolvedRequestId);
            $pdo->commit();
            respond(['ok'=>$changed, 'message'=>$changed ? '' : 'The correction request was not changed. Refresh the list and try again.']);
        }
        if ($method === 'PATCH' && (($id !== '' && $action === 'delete') || ($id === 'delete' && $action === ''))) {
            if (!in_array($user['role'], ['admin', 'instructor'], true)) respond(['ok'=>false,'message'=>'Access denied.'],403);
            $deleteByDetails = $id === 'delete' && $action === '';
            if ($deleteByDetails) {
                $requestIdentity = is_array($data['request_identity'] ?? null) ? $data['request_identity'] : [];
                foreach (['student_id', 'procedure_key', 'case_numbers', 'requested_at'] as $field) {
                    if (!array_key_exists($field, $requestIdentity)) respond(['ok'=>false,'message'=>'Edit request details are incomplete.'],422);
                }
                $caseNumbers = is_array($requestIdentity['case_numbers']) ? json_encode($requestIdentity['case_numbers']) : (string)$requestIdentity['case_numbers'];
                $requestStmt = $pdo->prepare('SELECT * FROM edit_requests WHERE student_id=? AND procedure_key=? AND case_numbers=? AND requested_at=? LIMIT 2');
                $requestStmt->execute([(string)$requestIdentity['student_id'], (string)$requestIdentity['procedure_key'], $caseNumbers, (string)$requestIdentity['requested_at']]);
                $requestMatches = $requestStmt->fetchAll();
                if (count($requestMatches) > 1) respond(['ok'=>false,'message'=>'Multiple edit requests match these details. Refresh and try again.'],409);
                $request = $requestMatches[0] ?? false;
            } else {
                $requestStmt = $pdo->prepare('SELECT * FROM edit_requests WHERE id=?');
                $requestStmt->execute([$id]);
                $request = $requestStmt->fetch();
            }
            if (!$request) respond(['ok'=>false,'message'=>'Edit request not found.'],404);
            if ($user['role'] === 'instructor' && !instructorOwnsEditRequest($pdo, $request, (string)$user['user_uid'])) respond(['ok'=>false,'message'=>'This edit request is not assigned to you.'],403);
            if ($user['role'] === 'student' && $user['user_uid'] !== (string)$request['student_id']) respond(['ok'=>false,'message'=>'Access denied.'],403);
            if (!in_array(strtolower((string)$request['status']), ['approved', 'rejected'], true)) respond(['ok'=>false,'message'=>'Only approved or rejected edit requests can be deleted.'],409);
            $deleteId = (string)$request['id'];
            $pdo->beginTransaction();
            try {
                if ($deleteByDetails) {
                    $stmt = $pdo->prepare("UPDATE edit_requests SET reviewer_dismissed_at=NOW() WHERE student_id=? AND procedure_key=? AND case_numbers=? AND requested_at=? AND status IN ('approved','rejected') AND reviewer_dismissed_at IS NULL LIMIT 1");
                    $stmt->execute([(string)$requestIdentity['student_id'], (string)$requestIdentity['procedure_key'], $caseNumbers, (string)$requestIdentity['requested_at']]);
                } else {
                    $stmt = $pdo->prepare('UPDATE edit_requests SET reviewer_dismissed_at=NOW() WHERE id=? AND status IN (\'approved\',\'rejected\') AND reviewer_dismissed_at IS NULL LIMIT 1');
                    $stmt->execute([$deleteId]);
                }
                if ($stmt->rowCount() > 0) audit($pdo,$user,'dismiss','edit_request',$deleteId);
                $pdo->commit();
                respond(['ok'=>$stmt->rowCount()>0]);
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
        }
    }

    if ($resource === 'chat') {
        $user=currentUser($pdo,['admin','instructor','student']);
        $chatTarget = static function ($id, array $data, string $ownerWhere, array $ownerParams): array {
            $where = "id=? AND archived_at IS NULL AND $ownerWhere";
            $params = [$id, ...$ownerParams];
            $identity = is_array($data['message_identity'] ?? null) ? $data['message_identity'] : [];
            $required = ['student_id', 'sender_role', 'message', 'created_at'];
            if ($identity && !array_diff($required, array_keys($identity))) {
                foreach (['student_id', 'instructor_id', 'sender_role', 'sender_name', 'message', 'created_at'] as $field) {
                    if (!array_key_exists($field, $identity)) continue;
                    $value = (string)($identity[$field] ?? '');
                    if ($value === '' && $field === 'instructor_id') {
                        $where .= " AND ($field IS NULL OR $field='')";
                    } else {
                        $where .= " AND $field=?";
                        $params[] = $value;
                    }
                }
            }
            return [$where, $params];
        };
        if ($method === 'GET') {
            $conditions=['archived_at IS NULL'];$params=[];
            if ($user['role']==='student') {$conditions[]='student_id=?';$params[]=$user['user_uid'];}
            elseif (!empty($_GET['student_id'])) {$conditions[]='student_id=?';$params[]=$_GET['student_id'];}
            if (!empty($_GET['instructor_id'])) {$conditions[]='(instructor_id=? OR instructor_id IS NULL)';$params[]=$_GET['instructor_id'];}
            $stmt=$pdo->prepare('SELECT * FROM chat_messages WHERE '.implode(' AND ',$conditions).' ORDER BY created_at,id');$stmt->execute($params);
            respond(['ok'=>true,'messages'=>$stmt->fetchAll()]);
        }
        if ($method === 'POST') {
            requireFields($data,['student_id','message']);
            if ($user['role']==='student' && $user['user_uid']!==(string)$data['student_id']) respond(['ok'=>false,'message'=>'Access denied.'],403);
            $senderRole=$user['role']==='student'?'student':'instructor';
            $message = trim((string)$data['message']);
            rejectInappropriateMessage($message);
            $stmt=$pdo->prepare('INSERT INTO chat_messages (student_id,student_name,instructor_id,instructor_name,sender_role,sender_name,message,read_by_student,read_by_instructor) SELECT s.student_id,s.student_name,?,?,?,?,?,?,? FROM students s WHERE s.student_id=? AND s.archived_at IS NULL');
            $stmt->execute([$data['instructor_id']??null,$data['instructor_name']??null,$senderRole,$data['sender_name']??($senderRole==='student'?'Student':'Instructor'),$message,$senderRole==='instructor'?1:0,$senderRole==='student'?1:0,$data['student_id']]);
            respond(['ok'=>$stmt->rowCount()>0,'id'=>$pdo->lastInsertId()],201);
        }
        if ($method === 'PATCH' && $id !== '' && $action === 'edit') {
            requireFields($data, ['message']);
            $message = trim((string)$data['message']);
            if ($message === '') respond(['ok'=>false,'message'=>'A message is required.'],422);
            rejectInappropriateMessage($message);
            $ownerWhere = $user['role'] === 'student'
                ? "sender_role='student' AND student_id=?"
                : ($user['role'] === 'instructor' ? "sender_role='instructor' AND instructor_id=?" : '1=1');
            [$targetWhere, $targetParams] = $chatTarget($id, $data, $ownerWhere, $ownerWhere === '1=1' ? [] : [$user['user_uid']]);
            $matches = $pdo->prepare("SELECT id FROM chat_messages WHERE $targetWhere LIMIT 2");
            $matches->execute($targetParams);
            if (count($matches->fetchAll()) !== 1) respond(['ok'=>false,'message'=>'This message could not be uniquely identified. Refresh the conversation and try again.'],409);
            // The preceding lookup establishes one exact target. Avoid UPDATE ... LIMIT,
            // which is rejected by some shared-host database configurations.
            $stmt = $pdo->prepare("UPDATE chat_messages SET message=? WHERE $targetWhere");
            $stmt->execute([$message, ...$targetParams]);
            $updated = true;
            respond(['ok'=>$updated]);
        }
        if ($method === 'PATCH' && $id !== '' && $action === 'unsend') {
            $ownerWhere = $user['role'] === 'student'
                ? "sender_role='student' AND student_id=?"
                : ($user['role'] === 'instructor' ? "sender_role='instructor' AND instructor_id=?" : '1=1');
            [$targetWhere, $targetParams] = $chatTarget($id, $data, $ownerWhere, $ownerWhere === '1=1' ? [] : [$user['user_uid']]);
            $matches = $pdo->prepare("SELECT id FROM chat_messages WHERE $targetWhere LIMIT 2");
            $matches->execute($targetParams);
            if (count($matches->fetchAll()) !== 1) respond(['ok'=>false,'message'=>'This message could not be uniquely identified. Refresh the conversation and try again.'],409);
            $stmt = $pdo->prepare("UPDATE chat_messages SET message=? WHERE $targetWhere");
            $stmt->execute(['You unsent a message', ...$targetParams]);
            respond(['ok'=>$stmt->rowCount()>0]);
        }
        if ($method === 'PATCH' && $id !== '' && $action === 'delete') {
            $ownerWhere = $user['role'] === 'student'
                ? "sender_role='student' AND student_id=?"
                : ($user['role'] === 'instructor' ? "sender_role='instructor' AND instructor_id=?" : '1=1');
            [$targetWhere, $targetParams] = $chatTarget($id, $data, $ownerWhere, $ownerWhere === '1=1' ? [] : [$user['user_uid']]);
            $matches = $pdo->prepare("SELECT id FROM chat_messages WHERE $targetWhere LIMIT 2");
            $matches->execute($targetParams);
            if (count($matches->fetchAll()) !== 1) respond(['ok'=>false,'message'=>'This message could not be uniquely identified. Refresh the conversation and try again.'],409);
            $stmt = $pdo->prepare("UPDATE chat_messages SET archived_at=NOW() WHERE $targetWhere");
            $stmt->execute($targetParams);
            respond(['ok'=>$stmt->rowCount()>0]);
        }
    }

    if ($resource === 'notifications') {
        $user = currentUser($pdo, ['admin','instructor','student']);
        if ($method === 'GET') {
            $archived = ($_GET['archived'] ?? '0') === '1';
            $where = $user['role']==='student' ? ' AND (notification_history.student_id=? OR notification_history.student_id IS NULL)' : '';
            $stmt=$pdo->prepare('SELECT notification_history.*, edit_requests.case_numbers AS request_case_numbers FROM notification_history LEFT JOIN edit_requests ON edit_requests.id=notification_history.request_id WHERE '.($archived ? 'notification_history.archived_at IS NOT NULL' : 'notification_history.archived_at IS NULL').$where.' ORDER BY notification_history.created_at DESC');
            $stmt->execute($where?[$user['user_uid']]:[]);
            $notifications = $stmt->fetchAll();
            if ($user['role'] === 'instructor') {
                $notifications = array_values(array_filter($notifications, static function ($notice) use ($pdo, $user) {
                    if (strpos((string)$notice['event_type'], 'edit_request_') !== 0) return true;
                    $notice['case_numbers'] = $notice['request_case_numbers'] ?? '';
                    return instructorOwnsEditRequest($pdo, $notice, (string)$user['user_uid']);
                }));
            }
            respond(['ok'=>true,'notifications'=>$notifications]);
        }
        if ($method === 'POST') {
            requireFields($data,['event_type']);$stmt=$pdo->prepare('INSERT INTO notification_history (event_type,student_id,procedure_key,procedure_type,case_no,request_id,message,remarks,meta) VALUES (?,?,?,?,?,?,?,?,?)');$stmt->execute([$data['event_type'],$data['student_id']??null,$data['procedure_key']??null,$data['procedure_type']??null,$data['case_no']??null,$data['request_id']??null,$data['message']??null,$data['remarks']??null,json_encode($data['meta']??null)]);respond(['ok'=>true,'id'=>$pdo->lastInsertId()],201);
        }
        if ($method === 'PATCH' && $id !== '' && $action === 'comment') {
            if (!in_array($user['role'], ['admin', 'instructor'], true)) respond(['ok' => false, 'message' => 'Access denied.'], 403);
            $remarks = trim((string)($data['remarks'] ?? ''));
            if ($remarks === '') respond(['ok' => false, 'message' => 'A comment is required.'], 422);
            $stmt = $pdo->prepare('UPDATE case_records SET teacher_remarks=? WHERE id=? AND archived_at IS NULL');
            $stmt->execute([$remarks, $id]);
            audit($pdo, $user, 'comment', 'case', $id, ['remarks' => $remarks]);
            respond(['ok' => $stmt->rowCount() >= 0]);
        }
        if ($method === 'PATCH' && $id !== '' && in_array($action, ['archive', 'restore'], true)) {
            if ($user['role'] !== 'admin') respond(['ok' => false, 'message' => 'Access denied.'], 403);
            $stmt=$pdo->prepare('UPDATE notification_history SET archived_at='.($action === 'archive' ? 'NOW()' : 'NULL').' WHERE id=? AND archived_at IS '.($action === 'archive' ? 'NULL' : 'NOT NULL'));
            $stmt->execute([$id]);
            if ($stmt->rowCount() > 0) audit($pdo, $user, $action, 'notification', $id);
            respond(['ok'=>$stmt->rowCount()>0]);
        }
        if ($method === 'PATCH' && $id !== '' && $action === 'delete') {
            if ($user['role'] !== 'admin') respond(['ok' => false, 'message' => 'Access denied.'], 403);
            $stmt = $pdo->prepare('DELETE FROM notification_history WHERE id=? AND archived_at IS NOT NULL');
            $stmt->execute([$id]);
            if ($stmt->rowCount() > 0) audit($pdo, $user, 'delete_permanently', 'notification', $id);
            respond(['ok' => $stmt->rowCount() > 0]);
        }
        if ($method === 'DELETE' && $id !== '') {
            if ($user['role'] !== 'admin') respond(['ok' => false, 'message' => 'Access denied.'], 403);
            $stmt = $pdo->prepare('DELETE FROM notification_history WHERE id=? AND archived_at IS NOT NULL');
            $stmt->execute([$id]);
            if ($stmt->rowCount() > 0) audit($pdo, $user, 'delete', 'notification', $id);
            respond(['ok' => $stmt->rowCount() > 0]);
        }
    }

    if ($resource === 'audit') {
        $user = currentUser($pdo, ['admin', 'instructor', 'student']);
        if ($method === 'POST') {
            if ($user['role'] !== 'admin') respond(['ok' => false, 'message' => 'Access denied.'], 403);
            $actionName = trim((string)($data['action'] ?? $data['action_name'] ?? ''));
            $entityType = trim((string)($data['entity'] ?? $data['entity_type'] ?? 'system'));
            if ($actionName === '') respond(['ok' => false, 'message' => 'An activity action is required.'], 422);
            audit($pdo, $user, substr($actionName, 0, 80), substr($entityType, 0, 120), '', is_array($data['details'] ?? null) ? $data['details'] : []);
            respond(['ok' => true], 201);
        }
        $recordId = (string)($_GET['record_id'] ?? '');
        if ($user['role'] === 'student') {
            // EXISTS returns each audit event once, even for imported duplicate case IDs.
            $sql = 'SELECT a.* FROM audit_trail a WHERE a.entity_type = \'case\' AND EXISTS (SELECT 1 FROM case_records c WHERE a.entity_uid = CAST(c.id AS CHAR) AND c.student_id = ?)';
            $params = [$user['user_uid']];
            if ($recordId !== '') {
                $sql .= ' AND a.entity_uid = ?';
                $params[] = $recordId;
            }
            $sql .= ' ORDER BY a.created_at DESC, a.id DESC LIMIT 200';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
            $recordStmt = $pdo->prepare('SELECT id,student_id,procedure_key,procedure_name,case_no,academic_year,created_at FROM case_records WHERE student_id=?');
            $recordStmt->execute([$user['user_uid']]);
            $recordsById = [];
            foreach ($recordStmt->fetchAll() as $record) $recordsById[(string)$record['id']][] = $record;
            foreach ($rows as &$entry) {
                $details = json_decode((string)($entry['details'] ?? ''), true) ?: [];
                $identity = is_array($details['record_identity'] ?? null) ? $details['record_identity'] : [];
                // Older creation events kept these fields at the top level.
                $identity += array_intersect_key($details, array_flip(['student_id', 'procedure_key', 'procedure_name', 'case_no', 'academic_year']));
                $candidateRecords = $recordsById[(string)$entry['entity_uid']] ?? [];
                $matches = array_values(array_filter($candidateRecords, static function ($record) use ($identity) {
                    foreach (['student_id', 'procedure_key', 'case_no', 'academic_year', 'created_at'] as $field) {
                        if (array_key_exists($field, $identity) && (string)$identity[$field] !== (string)$record[$field]) return false;
                    }
                    return true;
                }));
                // Older audit rows may have a stale identity snapshot. When the
                // event ID resolves to one record for this student, that record
                // remains the safest source for its current case number.
                if (!$matches && count($candidateRecords) === 1) $matches = $candidateRecords;
                // Preserve known fields even when an imported ID matches multiple rows.
                // A recorded case number is a historical snapshot and survives later edits.
                $caseNumbers = array_values(array_unique(array_column($matches, 'case_no')));
                $procedureNames = array_values(array_unique(array_column($matches, 'procedure_name')));
                $entry['case_no'] = $identity['case_no'] ?? (count($caseNumbers) === 1 ? $caseNumbers[0] : null);
                $entry['procedure_name'] = $identity['procedure_name'] ?? (count($procedureNames) === 1 ? $procedureNames[0] : 'Clinical record');
                $entry['record_ambiguous'] = count($matches) !== 1;
            }
            unset($entry);
            $rows = array_values(array_filter($rows, static function ($entry) use ($user) {
                $details = json_decode((string)($entry['details'] ?? ''), true) ?: [];
                $owner = $details['record_identity']['student_id'] ?? $details['student_id'] ?? null;
                return $owner === null || (string)$owner === (string)$user['user_uid'];
            }));
        } elseif ($user['role'] === 'instructor') {
            if ($recordId !== '') {
                $caseAccess = $pdo->prepare('SELECT instructor_uid FROM case_records WHERE id=? LIMIT 1');
                $caseAccess->execute([$recordId]);
                $case = $caseAccess->fetch();
                ensureInstructorCaseAccess($user, (array)$case);
                $stmt = $pdo->prepare("SELECT * FROM audit_trail WHERE entity_type = 'case' AND entity_uid = ? ORDER BY created_at DESC");
                $stmt->execute([$recordId]);
                $rows = $stmt->fetchAll();
            } else {
                $stmt = $pdo->prepare("SELECT a.*, COALESCE(NULLIF(i.display_name, ''), NULLIF(s.student_name, ''), CASE WHEN a.actor_role = 'admin' THEN 'Administrator' ELSE NULL END) AS actor_name
                    FROM audit_trail a
                    LEFT JOIN case_records c ON a.entity_type = 'case' AND a.entity_uid = CAST(c.id AS CHAR)
                    LEFT JOIN instructor_accounts i ON a.actor_role = 'instructor' AND i.account_uid = a.actor_uid
                    LEFT JOIN students s ON a.actor_role = 'student' AND s.student_id = a.actor_uid
                    WHERE (a.entity_type = 'case' AND c.instructor_uid = ?) OR (a.actor_role = 'instructor' AND a.actor_uid = ?)
                    ORDER BY a.created_at DESC, a.id DESC LIMIT 500");
                $stmt->execute([$user['user_uid'], $user['user_uid']]);
                $rows = $stmt->fetchAll();
            }
        } elseif ($recordId !== '') {
            $stmt = $pdo->prepare("SELECT * FROM audit_trail WHERE entity_type = 'case' AND entity_uid = ? ORDER BY created_at DESC");
            $stmt->execute([$recordId]);
            $rows = $stmt->fetchAll();
        } else {
            $rows = $pdo->query("SELECT a.*, COALESCE(NULLIF(i.display_name, ''), NULLIF(s.student_name, ''), CASE WHEN a.actor_role = 'admin' THEN 'Administrator' ELSE NULL END) AS actor_name
                FROM audit_trail a
                LEFT JOIN instructor_accounts i ON a.actor_role = 'instructor' AND i.account_uid = a.actor_uid
                LEFT JOIN students s ON a.actor_role = 'student' AND s.student_id = a.actor_uid
                ORDER BY a.created_at DESC LIMIT 500")->fetchAll();
        }
        respond(['ok' => true, 'entries' => $rows]);
    }

    respond(['ok' => false, 'message' => 'Endpoint not found.'], 404);
} catch (PDOException $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Portal SQL error ['.$resource.']: '.$error->getMessage());
    if ($resource === 'cases' && $method === 'PATCH' && $action === '') {
        $reference = 'edit-' . ($editStep ?? 'start') . '-' . (int)($error->errorInfo[1] ?? 0);
        respond(['ok' => false, 'message' => 'The correction could not be saved. Reference: ' . $reference . '. Please share this reference for troubleshooting.'], 500);
    }
    if ($resource === 'cases' && $action === 'review') {
        // Share only a stage and numeric driver code, never raw SQL, database
        // names, credentials, or patient values from the exception message.
        $reference = 'review-' . ($reviewStep ?? 'start') . '-' . (int)($error->errorInfo[1] ?? 0);
        respond(['ok' => false, 'message' => 'Record verification could not be saved. Reference: ' . $reference . '. Please share this reference for troubleshooting.'], 500);
    }
    $duplicate = (int)($error->errorInfo[1] ?? 0) === 1062;
    respond(['ok' => false, 'message' => $duplicate ? 'That record already exists.' : 'Database operation failed.'], $duplicate ? 409 : 500);
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Portal server error ['.$resource.']: '.$error->getMessage());
    respond(['ok' => false, 'message' => 'Server operation failed.'], 500);
}
