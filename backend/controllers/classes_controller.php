<?php
/**
 * GET    /api/classes
 * POST   /api/classes        { grade, section, teacherId?, year }  (admin only)
 * PATCH  /api/classes/school-year { year }  (assigned teacher only)
 * PUT    /api/classes/{id}
 * DELETE /api/classes/{id}   (admin only)
 */

function handle_classes($method, $id) {
    $user = require_auth();
    $pdo = get_db();

    if ($method === 'GET' && !$id) {
        json_response($pdo->query('SELECT * FROM classes ORDER BY grade, section')->fetchAll());
    }

    if ($method === 'PATCH' && $id === 'school-year') {
        if ($user['role'] !== 'teacher') json_error('Only teachers can update their assigned school year.', 403);

        $body = get_json_body();
        $year = trim((string) ($body['year'] ?? ''));
        if (!preg_match('/^\d{4}-\d{4}$/', $year)) {
            json_error('Enter the school year as YYYY-YYYY.');
        }

        $teacherId = (string) $user['linked_id'];
        $teacherStmt = $pdo->prepare('SELECT grade, section FROM teachers WHERE id = ?');
        $teacherStmt->execute([$teacherId]);
        $teacher = $teacherStmt->fetch();
        if (!$teacher || empty($teacher['grade']) || empty($teacher['section'])) {
            json_error('No assigned class was found for this teacher.', 403);
        }

        $classStmt = $pdo->prepare('SELECT * FROM classes
            WHERE grade = ? AND section = ? AND (teacher_id = ? OR teacher_id IS NULL)
            ORDER BY CASE WHEN teacher_id = ? THEN 0 ELSE 1 END
            LIMIT 1');
        $classStmt->execute([
            $teacher['grade'],
            $teacher['section'],
            $teacherId,
            $teacherId,
        ]);
        $class = $classStmt->fetch();

        if (!$class) {
            $conflictStmt = $pdo->prepare('SELECT id FROM classes
                WHERE grade = ? AND section = ? AND teacher_id IS NOT NULL AND teacher_id <> ?
                LIMIT 1');
            $conflictStmt->execute([$teacher['grade'], $teacher['section'], $teacherId]);
            if ($conflictStmt->fetch()) {
                json_error('This class is assigned to another teacher.', 403);
            }

            $last = $pdo->query('SELECT id FROM classes ORDER BY id DESC LIMIT 1')->fetch();
            $nextNum = $last ? ((int) substr($last['id'], 1)) + 1 : 1;
            $classId = 'C' . str_pad((string) $nextNum, 3, '0', STR_PAD_LEFT);
            $pdo->prepare('INSERT INTO classes (id,grade,section,teacher_id,year) VALUES (?,?,?,?,?)')
                ->execute([
                    $classId,
                    $teacher['grade'],
                    $teacher['section'],
                    $teacherId,
                    $year,
                ]);
        } else {
            $pdo->prepare('UPDATE classes SET year = ?, teacher_id = COALESCE(teacher_id, ?) WHERE id = ?')
                ->execute([$year, $teacherId, $class['id']]);
        }

        $savedStmt = $pdo->prepare('SELECT * FROM classes WHERE grade = ? AND section = ?
            AND (teacher_id = ? OR teacher_id IS NULL)
            ORDER BY CASE WHEN teacher_id = ? THEN 0 ELSE 1 END
            LIMIT 1');
        $savedStmt->execute([
            $teacher['grade'],
            $teacher['section'],
            $teacherId,
            $teacherId,
        ]);
        json_response($savedStmt->fetch());
    }

    if ($method === 'POST') {
        if ($user['role'] !== 'admin') json_error('Not allowed.', 403);
        $b = get_json_body();
        if (empty($b['grade']) || empty($b['section'])) json_error('Grade and section are required.');

        $last = $pdo->query('SELECT id FROM classes ORDER BY id DESC LIMIT 1')->fetch();
        $nextNum = $last ? ((int) substr($last['id'], 1)) + 1 : 1;
        $newId = 'C' . str_pad($nextNum, 3, '0', STR_PAD_LEFT);

        $pdo->prepare('INSERT INTO classes (id,grade,section,teacher_id,year) VALUES (?,?,?,?,?)')
            ->execute([$newId, $b['grade'], $b['section'], $b['teacherId'] ?? null, $b['year'] ?? '2024-2025']);

        $stmt = $pdo->prepare('SELECT * FROM classes WHERE id = ?');
        $stmt->execute([$newId]);
        json_response($stmt->fetch(), 201);
    }

    if ($method === 'PUT') {
        if ($user['role'] !== 'admin') json_error('Not allowed.', 403);
        if (!$id) json_error('Class id is required.');
        $b = get_json_body();
        $fields = []; $params = [];
        if (array_key_exists('teacherId', $b)) { $fields[] = 'teacher_id = ?'; $params[] = $b['teacherId']; }
        if (array_key_exists('year', $b))      { $fields[] = 'year = ?';       $params[] = $b['year']; }
        if (empty($fields)) json_error('Nothing to update.');
        $params[] = $id;
        $pdo->prepare('UPDATE classes SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);

        $stmt = $pdo->prepare('SELECT * FROM classes WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) json_error('Class not found.', 404);
        json_response($row);
    }

    if ($method === 'DELETE') {
        if ($user['role'] !== 'admin') json_error('Not allowed.', 403);
        if (!$id) json_error('Class id is required.');
        $pdo->prepare('DELETE FROM classes WHERE id = ?')->execute([$id]);
        json_response(['message' => 'Class deleted.']);
    }

    json_error('Method not allowed.', 405);
}
