CREATE TABLE IF NOT EXISTS case_action_receipts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  case_id BIGINT UNSIGNED NOT NULL,
  kind ENUM('alma','patron','partner','assignee') NOT NULL,
  template_key VARCHAR(80) NOT NULL,
  recipient VARCHAR(254) NULL,
  context_hash CHAR(64) NOT NULL,
  payload JSON NULL,
  status ENUM('processing','succeeded','failed','skipped','unknown') NOT NULL,
  attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX ix_case_receipts (case_id,id),
  CONSTRAINT fk_case_action_receipts_case FOREIGN KEY (case_id) REFERENCES claims_cases(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
