ALTER TABLE assignments
  ADD COLUMN work_type VARCHAR(20) NOT NULL DEFAULT 'assignment' AFTER subject;

ALTER TABLE announcements
  ADD COLUMN category VARCHAR(20) NOT NULL DEFAULT 'general',
  ADD COLUMN pinned TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN created_by_user_id BIGINT UNSIGNED NULL;

UPDATE announcements a
JOIN users u ON u.role = a.author_role AND u.name = a.author
SET a.created_by_user_id = u.id
WHERE a.created_by_user_id IS NULL;

UPDATE announcements a
SET a.created_by_user_id = (
  SELECT MIN(u.id) FROM users u WHERE u.role = 'admin'
)
WHERE a.created_by_user_id IS NULL
  AND a.author_role = 'admin'
  AND (SELECT COUNT(*) FROM users u WHERE u.role = 'admin') = 1;
