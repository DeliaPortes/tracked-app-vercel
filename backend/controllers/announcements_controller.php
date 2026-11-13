<?php
/**
 * GET    /api/announcements
 * POST   /api/announcements    { title, body, audience, priority }  (admin only)
 * PUT    /api/announcements/{id}
 * DELETE /api/announcements/{id}
 */

function handle_announcements($method, $id) {
    $user = require_auth();
    $pdo = get_db();

    if ($method === 'GET' && !$id) {
        $stmt = $pdo->prepare("SELECT a.*, (a.created_by_user_id = ?) AS can_manage FROM announcements a
            WHERE a.audience IN ('all', ?) OR a.created_by_user_id = ?
            ORDER BY a.date DESC, a.id DESC");
        $stmt->execute([$user['account_id'], $user['role'], $user['account_id']]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) $row['can_manage'] = (bool)$row['can_manage'];
        unset($row);
        json_response($rows);
    }

    if ($method === 'POST') {
        if (!in_array($user['role'], ['admin', 'teacher'], true)) json_error('Only administrators and teachers can post announcements.', 403);
        $b = get_json_body();
        if (empty($b['title']) || !is_string($b['title']) || trim($b['title']) === ''
            || empty($b['body']) || !is_string($b['body']) || trim($b['body']) === '') {
            json_error('Title and message are required.');
        }
        if ((function_exists('mb_strlen') ? mb_strlen($b['title'], 'UTF-8') : strlen($b['title'])) > 255) {
            json_error('Announcement title is too long.');
        }
        $audience = $b['audience'] ?? 'all';
        $priority = $b['priority'] ?? 'normal';
        $category = $b['category'] ?? 'general';
        $pinned = announcement_pinned_value($b['pinned'] ?? false);
        if (!in_array($audience, ['all', 'teacher', 'parent'], true)) json_error('Invalid announcement audience.');
        if (!in_array($priority, ['normal', 'high'], true)) json_error('Invalid announcement priority.');
        if (!in_array($category, ['general', 'academic', 'event', 'holiday'], true)) json_error('Invalid announcement category.');
        $stmt = $pdo->prepare('INSERT INTO announcements (title,body,date,audience,author,author_role,priority,category,pinned,created_by_user_id)
            VALUES (?,?,CURDATE(),?,?,?,?,?,?,?)');
        $stmt->execute([
            trim((string)$b['title']), trim((string)$b['body']), $audience, $user['name'], $user['role'],
            $priority, $category, $pinned, $user['account_id'],
        ]);

        $stmt = $pdo->prepare('SELECT * FROM announcements WHERE id = ?');
        $stmt->execute([$pdo->lastInsertId()]);
        $announcement = $stmt->fetch();
        $announcement['can_manage'] = true;
        json_response($announcement, 201);
    }

    if ($method === 'PUT') {
        if (!in_array($user['role'], ['admin', 'teacher'], true)) json_error('Not allowed.', 403);
        if (!$id) json_error('Announcement id is required.');
        $owner = $pdo->prepare('SELECT created_by_user_id FROM announcements WHERE id = ?');
        $owner->execute([$id]);
        $record = $owner->fetch();
        if (!$record) json_error('Announcement not found.', 404);
        if ((int)$record['created_by_user_id'] !== (int)$user['account_id']) json_error('You can only manage announcements you posted.', 403);
        $b = get_json_body();
        $fields = []; $params = [];
        foreach (['title','body','audience','priority','category','pinned'] as $col) {
            if (!array_key_exists($col, $b)) continue;
            if ($col === 'pinned') {
                $fields[] = 'pinned = ?';
                $params[] = announcement_pinned_value($b[$col]);
                continue;
            }
            if (!is_string($b[$col]) || trim($b[$col]) === '') json_error("Invalid announcement $col.");
            if ($col === 'title' && (function_exists('mb_strlen') ? mb_strlen($b[$col], 'UTF-8') : strlen($b[$col])) > 255) {
                json_error('Announcement title is too long.');
            }
            if ($col === 'audience' && !in_array($b[$col], ['all', 'teacher', 'parent'], true)) json_error('Invalid announcement audience.');
            if ($col === 'priority' && !in_array($b[$col], ['normal', 'high'], true)) json_error('Invalid announcement priority.');
            if ($col === 'category' && !in_array($b[$col], ['general', 'academic', 'event', 'holiday'], true)) json_error('Invalid announcement category.');
            $fields[] = "$col = ?";
            $params[] = trim($b[$col]);
        }
        if (empty($fields)) json_error('Nothing to update.');
        $params[] = $id;
        $pdo->prepare('UPDATE announcements SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);

        $stmt = $pdo->prepare('SELECT * FROM announcements WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) json_error('Announcement not found.', 404);
        $row['can_manage'] = true;
        json_response($row);
    }

    if ($method === 'DELETE') {
        if (!in_array($user['role'], ['admin', 'teacher'], true)) json_error('Not allowed.', 403);
        if (!$id) json_error('Announcement id is required.');
        $stmt = $pdo->prepare('DELETE FROM announcements WHERE id = ? AND created_by_user_id = ?');
        $stmt->execute([$id, $user['account_id']]);
        if ($stmt->rowCount() === 0) {
            $exists = $pdo->prepare('SELECT id FROM announcements WHERE id = ?');
            $exists->execute([$id]);
            if (!$exists->fetch()) json_error('Announcement not found.', 404);
            json_error('You can only manage announcements you posted.', 403);
        }
        json_response(['message' => 'Announcement deleted.']);
    }

    json_error('Method not allowed.', 405);
}

function announcement_pinned_value($value) {
    if (is_bool($value)) return $value ? 1 : 0;
    if (in_array($value, [0, 1, '0', '1'], true)) return (int)$value;
    json_error('Pinned must be true or false.');
}
