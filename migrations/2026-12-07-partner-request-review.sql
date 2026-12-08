ALTER TABLE claims_cases
  MODIFY partner_status ENUM('not_required','pending','requested','under_review','in_progress','complete','not_found') NOT NULL DEFAULT 'not_required';
