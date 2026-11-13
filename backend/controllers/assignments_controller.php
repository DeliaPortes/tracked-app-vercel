<?php
/**
 * GET  /api/assignments
 * POST /api/assignments { title, subject, workType, description, assignmentDate, dueDate? } (teacher only)
 */

function handle_assignments($method, $id) {
    $user = require_auth();
    $pdo = get_db();

    if ($method === 'GET' && !$id) {
        if ($user['role'] === 'teacher') {
            $stmt = $pdo->prepare('SELECT a.*, u.name AS author FROM assignments a
                JOIN users u ON u.linked_id = a.teacher_id AND u.role = \'teacher\'
                WHERE a.teacher_id = ? ORDER BY a.assignment_date DESC, a.id DESC');
            $stmt->execute([$user['linked_id']]);
        } elseif ($user['role'] === 'parent') {
            $stmt = $pdo->prepare('SELECT DISTINCT a.*, t.name AS author FROM assignments a
                JOIN students s ON s.parent_id = ? AND s.grade = a.grade AND s.section = a.section
                JOIN teachers t ON t.id = a.teacher_id
                ORDER BY a.assignment_date DESC, a.id DESC');
            $stmt->execute([$user['linked_id']]);
        } else {
            json_error('Assignments are available to teachers and parents only.', 403);
        }
        json_response($stmt->fetchAll());
    }

    if ($method === 'POST' || $method === 'PUT') {
        if ($user['role'] !== 'teacher') json_error('Only teachers can post assignments.', 403);
        $body = get_json_body();
        $editing = $method === 'PUT';
        if ($editing) {
            if (!$id) json_error('Assignment id is required.');
            $existing = $pdo->prepare('SELECT teacher_id FROM assignments WHERE id = ?');
            $existing->execute([$id]);
            $owner = $existing->fetch();
            if (!$owner) json_error('Assignment not found.', 404);
            if ($owner['teacher_id'] !== $user['linked_id']) json_error('Not allowed.', 403);
        }
        foreach (['title', 'subject', 'description', 'assignmentDate'] as $field) {
            if (!isset($body[$field]) || trim((string) $body[$field]) === '') {
                json_error('Title, subject, instructions, and assignment date are required.');
            }
        }
        $workType = $body['workType'] ?? 'assignment';
        if (!in_array($workType, ['assignment', 'project'], true)) {
            json_error('Invalid assignment type.');
        }

        $assignmentDate = (string) $body['assignmentDate'];
        $dueDate = isset($body['dueDate']) && $body['dueDate'] !== '' ? (string) $body['dueDate'] : null;
        if (!valid_assignment_date($assignmentDate) || ($dueDate !== null && !valid_assignment_date($dueDate))) {
            json_error('Assignment and due dates must be valid dates.');
        }
        if ($dueDate !== null && $dueDate < $assignmentDate) {
            json_error('The due date cannot be before the assignment date.');
        }

        if ($editing) {
            $stmt = $pdo->prepare('UPDATE assignments SET title = ?, subject = ?, work_type = ?, description = ?, assignment_date = ?, due_date = ? WHERE id = ?');
            $stmt->execute([
                trim((string) $body['title']), trim((string) $body['subject']), $workType,
                trim((string) $body['description']), $assignmentDate, $dueDate, $id,
            ]);
        } else {
            $stmt = $pdo->prepare('SELECT grade, section FROM teachers WHERE id = ?');
            $stmt->execute([$user['linked_id']]);
            $teacher = $stmt->fetch();
            if (!$teacher || !$teacher['grade'] || !$teacher['section']) {
                json_error('Your account does not have a class assigned.', 403);
            }

            $stmt = $pdo->prepare('INSERT INTO assignments
                (teacher_id, grade, section, title, subject, work_type, description, assignment_date, due_date)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([
                $user['linked_id'], $teacher['grade'], $teacher['section'],
                trim((string) $body['title']), trim((string) $body['subject']), $workType,
                trim((string) $body['description']), $assignmentDate, $dueDate,
            ]);
            $id = $pdo->lastInsertId();
        }

        $stmt = $pdo->prepare('SELECT a.*, u.name AS author FROM assignments a
            JOIN users u ON u.linked_id = a.teacher_id AND u.role = \'teacher\'
            WHERE a.id = ?');
        $stmt->execute([$id]);
        json_response($stmt->fetch(), $editing ? 200 : 201);
    }

    if ($method === 'DELETE') {
        if ($user['role'] !== 'teacher') json_error('Only teachers can delete assignments.', 403);
        if (!$id) json_error('Assignment id is required.');
        $stmt = $pdo->prepare('DELETE FROM assignments WHERE id = ? AND teacher_id = ?');
        $stmt->execute([$id, $user['linked_id']]);
        if ($stmt->rowCount() === 0) {
            $exists = $pdo->prepare('SELECT id FROM assignments WHERE id = ?');
            $exists->execute([$id]);
            if (!$exists->fetch()) json_error('Assignment not found.', 404);
            json_error('Not allowed.', 403);
        }
        json_response(['message' => 'Assignment deleted.']);
    }

    json_error('Method not allowed.', 405);
}

function valid_assignment_date($date) {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts)) return false;
    return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
}