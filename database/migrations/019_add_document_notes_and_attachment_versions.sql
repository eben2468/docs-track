-- Notes written on a document as it moves between departments. Permanent: never edited or deleted.
CREATE TABLE document_notes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  document_id INT UNSIGNED NOT NULL,
  department_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  body TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_document_notes_document FOREIGN KEY (document_id) REFERENCES documents(id),
  CONSTRAINT fk_document_notes_department FOREIGN KEY (department_id) REFERENCES departments(id),
  CONSTRAINT fk_document_notes_user FOREIGN KEY (user_id) REFERENCES users(id),
  INDEX idx_document_notes_document (document_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Re-uploaded (e.g. signed) copies: version_of is the ID of the first copy, NULL on the first
-- copy itself. The newest visible row of a group is the current version; older ones are kept.
ALTER TABLE attachments
  ADD COLUMN version_of INT UNSIGNED NULL AFTER document_id,
  ADD CONSTRAINT fk_attachments_version_of FOREIGN KEY (version_of) REFERENCES attachments(id);
