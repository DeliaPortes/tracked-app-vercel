ALTER TABLE grades
  ADD COLUMN observation TEXT NULL;

ALTER TABLE messages
  ADD COLUMN attachment_name VARCHAR(255) NULL,
  ADD COLUMN attachment_mime VARCHAR(127) NULL,
  ADD COLUMN attachment_data MEDIUMBLOB NULL;

ALTER TABLE announcements
  ADD COLUMN created_by_user_id BIGINT UNSIGNED NULL,
  ADD COLUMN category VARCHAR(32) NOT NULL DEFAULT 'general',
  ADD COLUMN pinned TINYINT(1) NOT NULL DEFAULT 0,
  ADD INDEX idx_announcements_created_by (created_by_user_id);

UPDATE announcements a
JOIN users u ON u.role = a.author_role
  AND u.name = a.author
SET a.created_by_user_id = u.id
WHERE a.created_by_user_id IS NULL;

UPDATE announcements a
JOIN users u ON u.role = 'admin' AND u.linked_id = 'admin'
SET a.created_by_user_id = u.id
WHERE a.author_role = 'admin' AND a.created_by_user_id IS NULL;

UPDATE notifications
SET title = REPLACE(title, 'Q4 grade submission', 'Q3 grade submission')
WHERE title LIKE 'Q4 grade submission%';

UPDATE messages
SET from_id = 'T001'
WHERE from_role = 'teacher' AND from_id = 'teacher';

UPDATE messages
SET to_id = 'T001'
WHERE to_role = 'teacher' AND to_id = 'teacher';
