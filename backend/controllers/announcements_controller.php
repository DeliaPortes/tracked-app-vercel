<?php
/**
 * GET    /api/announcements
 * POST   /api/announcements    { title, body, audience, priority }  (admin/teacher)
 * PUT    /api/announcements/{id}
 * DELETE /api/announcements/{id}
 */

function handle_announcements($method, $id) {
    $user = require_auth();
    $pdo = get_db();

    if ($method === 'GET' && !$id) {
        $stmt = $pdo->prepare("SELECT * FROM announcements WHERE audience IN ('all', ?) ORDER BY date DESC, id DESC");
        $stmt->execute([$user['role']]);
        json_response($stmt->fetchAll());
    }

    if ($method === 'POST') {
        if (!in_array($user['role'], ['admin', 'teacher'], true)) json_error('Only administrators and teachers can post announcements.', 403);
        $b = get_json_body();
        if (empty($b['title']) || empty($b['body'])) json_error('Title and message are required.');
        $stmt = $pdo->prepare('INSERT INTO announcements (title,body,date,audience,author,author_role,created_by_user_id,priority,category,pinned)
            VALUES (?,?,CURDATE(),?,?,?,?,?,?,?)');
        $stmt->execute([
            $b['title'], $b['body'], $b['audience'] ?? 'all', $user['name'],
            $user['role'], $user['account_id'], $b['priority'] ?? 'normal',
            $b['category'] ?? 'general', !empty($b['pinned']) ? 1 : 0,
        ]);

        $stmt = $pdo->prepare('SELECT * FROM announcements WHERE id = ?');
        $stmt->execute([$pdo->lastInsertId()]);
        json_response($stmt->fetch(), 201);
    }

    if ($method === 'PUT') {
        if (!in_array($user['role'], ['admin', 'teacher'], true)) json_error('Not allowed.', 403);
        if (!$id) json_error('Announcement id is required.');
        $owner = $pdo->prepare('SELECT created_by_user_id FROM announcements WHERE id = ?');
        $owner->execute([$id]);
        $createdBy = $owner->fetchColumn();
        if ($createdBy === false) json_error('Announcement not found.', 404);
        if ((int) $createdBy !== (int) $user['account_id']) json_error('Only the author can edit this announcement.', 403);
        $b = get_json_body();
        $fields = []; $params = [];
        foreach (['title','body','audience','priority','category'] as $col) {
            if (array_key_exists($col, $b)) { $fields[] = "$col = ?"; $params[] = $b[$col]; }
        }
        if (array_key_exists('pinned', $b)) { $fields[] = 'pinned = ?'; $params[] = !empty($b['pinned']) ? 1 : 0; }
        if (empty($fields)) json_error('Nothing to update.');
        $params[] = $id;
        $pdo->prepare('UPDATE announcements SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);

        $stmt = $pdo->prepare('SELECT * FROM announcements WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) json_error('Announcement not found.', 404);
        json_response($row);
    }

    if ($method === 'DELETE') {
        if (!in_array($user['role'], ['admin', 'teacher'], true)) json_error('Not allowed.', 403);
        if (!$id) json_error('Announcement id is required.');
        $stmt = $pdo->prepare('DELETE FROM announcements WHERE id = ? AND created_by_user_id = ?');
        $stmt->execute([$id, $user['account_id']]);
        if ($stmt->rowCount() !== 1) json_error('Announcement not found or you are not its author.', 404);
        json_response(['message' => 'Announcement deleted.']);
    }

    json_error('Method not allowed.', 405);
}
