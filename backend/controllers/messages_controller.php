<?php
/**
 * GET   /api/messages                 (all messages involving the current user)
 * POST  /api/messages                 { toRole, toId, subject, body, studentId?, thread? }
 * PATCH /api/messages/{id}/read
 * DELETE /api/messages?partnerRole=...&partnerId=... (delete one conversation)
 * POST  /api/messages/telegram-link
 * POST  /api/messages/telegram-webhook (Telegram only; secret-header protected)
 */

function telegram_api_call($method, $payload) {
    $config = require __DIR__ . '/../config/telegram.php';
    if (empty($config['bot_token'])) return null;

    $url = 'https://api.telegram.org/bot' . $config['bot_token'] . '/' . $method;
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 8,
        ]);
        $response = curl_exec($curl);
        curl_close($curl);
        return $response === false ? null : json_decode($response, true);
    }
    if (!ini_get('allow_url_fopen')) return null;

    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\n",
        'content' => $json,
        'timeout' => 8,
        'ignore_errors' => true,
    ]]);
    $response = @file_get_contents(
        $url,
        false,
        $context
    );
    return $response === false ? null : json_decode($response, true);
}

function handle_telegram_webhook() {
    $config = require __DIR__ . '/../config/telegram.php';
    $providedSecret = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '';
    if (empty($config['webhook_secret']) || !$providedSecret || !hash_equals($config['webhook_secret'], $providedSecret)) {
        json_error('Unauthorized webhook.', 403);
    }

    $update = json_decode(file_get_contents('php://input'), true) ?: [];
    $message = $update['message'] ?? [];
    $text = $message['text'] ?? '';
    $chat = $message['chat'] ?? [];
    $chatId = (string)($chat['id'] ?? '');
    if (($chat['type'] ?? '') !== 'private' || !preg_match('/^-?\d{1,64}$/', $chatId)) {
        json_response(['ok' => true]);
    }

    if (preg_match('/^\/start(?:@[A-Za-z0-9_]+)?\s+link_([a-f0-9]{48})$/', trim($text), $matches)) {
        $pdo = get_db();
        $stmt = $pdo->prepare('UPDATE users SET telegram_chat_id = ?, telegram_link_code_hash = NULL, telegram_link_expires_at = NULL
            WHERE telegram_link_code_hash = ? AND telegram_link_expires_at > NOW() AND role = "parent"');
        $stmt->execute([$chatId, hash('sha256', $matches[1])]);
        $reply = $stmt->rowCount() === 1
            ? 'Your TrackEd account is now connected. School messages can be delivered here.'
            : 'This TrackEd link is expired or already used. Request a new one in the app.';
        telegram_api_call('sendMessage', ['chat_id' => $chatId, 'text' => $reply]);
    }

    json_response(['ok' => true]);
}

function messages_user_can_contact($pdo, $user, $toRole, $toId) {
    if ($user['role'] === 'admin') return true;
    if ($toRole === 'admin') return true;

    if ($user['role'] === 'teacher' && $toRole === 'parent') {
        $stmt = $pdo->prepare('SELECT 1 FROM students WHERE teacher_id = ? AND parent_id = ? LIMIT 1');
        $stmt->execute([$user['linked_id'], $toId]);
        return (bool) $stmt->fetchColumn();
    }
    if ($user['role'] === 'parent' && $toRole === 'teacher') {
        $stmt = $pdo->prepare('SELECT 1 FROM students WHERE parent_id = ? AND teacher_id = ? LIMIT 1');
        $stmt->execute([$user['linked_id'], $toId]);
        return (bool) $stmt->fetchColumn();
    }
    return false;
}

function message_recipients($pdo, $user) {
    if ($user['role'] === 'admin') {
        $stmt = $pdo->prepare('SELECT role, linked_id AS id, name FROM users WHERE id <> ? ORDER BY name');
        $stmt->execute([$user['account_id']]);
        return $stmt->fetchAll();
    }

    if ($user['role'] === 'teacher') {
        $stmt = $pdo->prepare("SELECT role, linked_id AS id, name FROM users WHERE role = 'admin'
            UNION
            SELECT DISTINCT u.role, u.linked_id AS id, u.name
            FROM users u JOIN students s ON s.parent_id = u.linked_id
            WHERE u.role = 'parent' AND s.teacher_id = ?
            ORDER BY name");
        $stmt->execute([$user['linked_id']]);
        return $stmt->fetchAll();
    }

    $stmt = $pdo->prepare("SELECT role, linked_id AS id, name FROM users WHERE role = 'admin'
        UNION
        SELECT DISTINCT u.role, u.linked_id AS id, u.name
        FROM users u JOIN students s ON s.teacher_id = u.linked_id
        WHERE u.role = 'teacher' AND s.parent_id = ?
        ORDER BY name");
    $stmt->execute([$user['linked_id']]);
    return $stmt->fetchAll();
}

function handle_messages($method, $id, $sub) {
    if ($method === 'POST' && $id === 'telegram-webhook') handle_telegram_webhook();

    $user = require_auth();
    $pdo = get_db();

    if ($method === 'POST' && $id === 'telegram-link') {
        if ($user['role'] !== 'parent') json_error('Only parents can link Telegram delivery.', 403);
        $config = require __DIR__ . '/../config/telegram.php';
        if (empty($config['bot_token']) || empty($config['webhook_secret']) || !preg_match('/^[A-Za-z0-9_]{5,32}$/', $config['bot_username'])) {
            json_error('Telegram delivery is not configured on the server.', 503);
        }
        $account = $pdo->prepare('SELECT id, telegram_chat_id FROM users WHERE role = ? AND linked_id = ?');
        $account->execute([$user['role'], $user['linked_id']]);
        $row = $account->fetch();
        if (!$row) json_error('Parent account not found.', 404);
        if (!empty($row['telegram_chat_id'])) json_response(['linked' => true]);

        $code = bin2hex(random_bytes(24));
        $save = $pdo->prepare('UPDATE users SET telegram_link_code_hash = ?, telegram_link_expires_at = DATE_ADD(NOW(), INTERVAL 10 MINUTE) WHERE id = ?');
        $save->execute([hash('sha256', $code), $row['id']]);
        json_response([
            'linked' => false,
            'linkUrl' => 'https://t.me/' . rawurlencode($config['bot_username']) . '?start=link_' . $code,
            'expiresInMinutes' => 10,
        ]);
    }

    if ($method === 'GET' && $id === 'recipients') {
        json_response(message_recipients($pdo, $user));
    }

    if ($method === 'GET' && $id && $sub === 'attachment') {
        $stmt = $pdo->prepare('SELECT from_role,from_id,to_role,to_id,attachment_name,attachment_mime,attachment_data FROM messages WHERE id = ?');
        $stmt->execute([$id]);
        $message = $stmt->fetch();
        if (!$message) json_error('Message not found.', 404);
        $isSender = $message['from_role'] === $user['role'] && $message['from_id'] === $user['id'];
        $isRecipient = $message['to_role'] === $user['role'] && $message['to_id'] === $user['id'];
        if (!$isSender && !$isRecipient) json_error('Not allowed.', 403);
        if ($message['attachment_data'] === null) json_error('Message has no attachment.', 404);

        $filename = str_replace(["\r", "\n", '"'], '_', $message['attachment_name'] ?: 'attachment');
        $fallbackName = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);
        header('Content-Type: ' . $message['attachment_mime']);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header('Content-Disposition: ' . (strpos($message['attachment_mime'], 'image/') === 0 ? 'inline' : 'attachment')
            . '; filename="' . $fallbackName . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
        echo $message['attachment_data'];
        exit;
    }

    if ($method === 'GET' && !$id) {
        $stmt = $pdo->prepare('SELECT id,from_role,from_id,
                COALESCE((SELECT u.name FROM users u WHERE u.role = messages.from_role AND u.linked_id = messages.from_id ORDER BY u.id LIMIT 1), from_name) AS from_name,
                to_role,to_id,subject,body,date,time,is_read,student_id,thread_id,
                attachment_name,attachment_mime,(attachment_data IS NOT NULL) AS has_attachment
            FROM messages WHERE (to_id = ? AND to_role = ?) OR (from_id = ? AND from_role = ?) ORDER BY date DESC, time DESC');
        $stmt->execute([$user['id'], $user['role'], $user['id'], $user['role']]);
        json_response(array_map(function ($message) {
            $message['read'] = (bool) $message['is_read'];
            $message['has_attachment'] = (bool) $message['has_attachment'];
            unset($message['is_read']);
            return $message;
        }, $stmt->fetchAll()));
    }

    if ($method === 'POST' && !$id) {
        $isMultipart = strpos($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data') === 0;
        $b = $isMultipart ? $_POST : get_json_body();
        $attachment = null;
        $upload = $_FILES['attachment'] ?? null;
        if ($upload && $upload['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($upload['error'] === UPLOAD_ERR_INI_SIZE || $upload['error'] === UPLOAD_ERR_FORM_SIZE) {
                json_error('Attachments must be 4 MB or smaller.', 413);
            }
            if ($upload['error'] === UPLOAD_ERR_PARTIAL) json_error('The attachment upload was interrupted. Please try again.', 400);
            if ($upload['error'] !== UPLOAD_ERR_OK) json_error('The attachment could not be uploaded.', 400);
            if ($upload['size'] > 4 * 1024 * 1024) json_error('Attachments must be 4 MB or smaller.', 413);
            if (!is_uploaded_file($upload['tmp_name'])) json_error('Invalid attachment upload.', 400);

            $name = basename(str_replace('\\', '/', (string) $upload['name']));
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
            $allowedTypes = [
                'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'],
                'gif' => ['image/gif'], 'webp' => ['image/webp'], 'pdf' => ['application/pdf'],
                'doc' => ['application/msword', 'application/x-ole-storage'],
                'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/x-zip', 'application/x-zip-compressed'],
                'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage'],
                'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/x-zip', 'application/x-zip-compressed'],
                'ppt' => ['application/vnd.ms-powerpoint', 'application/x-ole-storage'],
                'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/x-zip', 'application/x-zip-compressed'],
                'txt' => ['text/plain'],
            ];
            if (!isset($allowedTypes[$extension]) || !in_array($mime, $allowedTypes[$extension], true)) {
                json_error('Supported attachments are images, PDF, Word, Excel, PowerPoint, or text files.', 415);
            }
            $data = file_get_contents($upload['tmp_name']);
            if ($data === false) json_error('The attachment could not be read.', 400);
            $name = substr(str_replace(["\r", "\n", '"'], '_', $name), 0, 255);
            $attachment = ['name' => $name, 'mime' => $mime, 'data' => $data];
        }

        foreach (['toRole', 'toId', 'subject'] as $required) {
            if (!isset($b[$required]) || !is_string($b[$required]) || trim($b[$required]) === '') {
                json_error("Field '$required' is required.");
            }
        }
        $body = $b['body'] ?? '';
        if (!is_string($body)) json_error('Message text must be plain text.');
        if (trim($body) === '' && !$attachment) json_error('A message or attachment is required.');
        if (!in_array($b['toRole'], ['teacher', 'parent', 'admin'], true)) json_error('Invalid recipient role.');

        $recipient = $pdo->prepare('SELECT id, telegram_chat_id FROM users WHERE role = ? AND linked_id = ?');
        $recipient->execute([$b['toRole'], $b['toId']]);
        $recipientRow = $recipient->fetch();
        if (!$recipientRow) json_error('Recipient is not a registered user.', 404);
        if (!messages_user_can_contact($pdo, $user, $b['toRole'], $b['toId'])) json_error('Not allowed to message this user.', 403);
        if (!empty($b['studentId']) && !can_access_student($user, $b['studentId'])) json_error('Not allowed.', 403);
        $sentAt = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
        $stmt = $pdo->prepare('INSERT INTO messages
            (from_role,from_id,from_name,to_role,to_id,subject,body,date,time,is_read,student_id,thread_id,attachment_name,attachment_mime,attachment_data)
            VALUES (?,?,?,?,?,?,?,?,?,0,?,?,?,?,?)');
        $stmt->execute([
            $user['role'], $user['id'], $user['name'],
            $b['toRole'], $b['toId'], trim($b['subject']), $body,
            $sentAt->format('Y-m-d'), $sentAt->format('h:i A'), $b['studentId'] ?? null,
            $b['thread'] ?? null, $attachment['name'] ?? null, $attachment['mime'] ?? null,
            $attachment['data'] ?? null,
        ]);

        $delivery = 'in_app';
        $config = require __DIR__ . '/../config/telegram.php';
        $telegramChatId = $recipientRow['telegram_chat_id'] ?? null;
        if ($b['toRole'] === 'parent' && $telegramChatId && !empty($config['bot_token'])) {
            $telegramResult = telegram_api_call('sendMessage', [
                'chat_id' => $telegramChatId,
                'text' => 'You have a new message in TrackEd. Sign in to read it.',
                'protect_content' => true,
                'link_preview_options' => ['is_disabled' => true],
            ]);
            $delivery = !empty($telegramResult['ok']) ? 'telegram_sent' : 'telegram_failed';
        } elseif ($b['toRole'] === 'parent' && !empty($config['bot_token'])) {
            $delivery = 'telegram_unlinked';
        }

        json_response(['id' => $pdo->lastInsertId(), 'message' => 'Message sent.', 'delivery' => $delivery], 201);
    }

    if ($method === 'PATCH' && $sub === 'read') {
        if (!$id) json_error('Message id is required.');
        $stmt = $pdo->prepare('UPDATE messages SET is_read = 1 WHERE id = ? AND ((to_id = ? AND to_role = ?) OR (from_id = ? AND from_role = ?))');
        $stmt->execute([$id, $user['id'], $user['role'], $user['id'], $user['role']]);
        json_response(['message' => 'Marked as read.']);
    }

    if ($method === 'PATCH' && $id && !$sub) {
        $b = get_json_body();
        if (!array_key_exists('body', $b) || !is_string($b['body'])) json_error('Message text is required.');
        $stmt = $pdo->prepare('SELECT attachment_data FROM messages WHERE id = ? AND from_id = ? AND from_role = ?');
        $stmt->execute([$id, $user['id'], $user['role']]);
        $message = $stmt->fetch();
        if (!$message) json_error('Message not found or you are not its sender.', 404);
        if (empty(trim($b['body'])) && $message['attachment_data'] === null) json_error('A message or attachment is required.');
        $pdo->prepare('UPDATE messages SET body = ? WHERE id = ? AND from_id = ? AND from_role = ?')
            ->execute([$b['body'], $id, $user['id'], $user['role']]);
        json_response(['message' => 'Message updated.']);
    }

    if ($method === 'DELETE' && !$id) {
        $partnerRole = $_GET['partnerRole'] ?? '';
        $partnerId = $_GET['partnerId'] ?? '';
        if (!is_string($partnerRole) || !in_array($partnerRole, ['teacher', 'parent', 'admin'], true) ||
            !is_string($partnerId) || trim($partnerId) === '') {
            json_error('A valid conversation partner is required.');
        }
        $stmt = $pdo->prepare('DELETE FROM messages WHERE
            (from_role = ? AND from_id = ? AND to_role = ? AND to_id = ?) OR
            (from_role = ? AND from_id = ? AND to_role = ? AND to_id = ?)');
        $stmt->execute([
            $user['role'], $user['id'], $partnerRole, $partnerId,
            $partnerRole, $partnerId, $user['role'], $user['id'],
        ]);
        json_response(['message' => 'Conversation deleted.', 'deleted' => $stmt->rowCount()]);
    }

    if ($method === 'DELETE' && $id && !$sub) {
        $stmt = $pdo->prepare('DELETE FROM messages WHERE id = ? AND from_id = ? AND from_role = ?');
        $stmt->execute([$id, $user['id'], $user['role']]);
        if ($stmt->rowCount() !== 1) json_error('Message not found or you are not its sender.', 404);
        json_response(['message' => 'Message deleted.']);
    }

    json_error('Method not allowed.', 405);
}
