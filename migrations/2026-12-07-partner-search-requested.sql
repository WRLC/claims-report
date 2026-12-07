ALTER TABLE claims_cases
  MODIFY search_1_status ENUM('','not_found','complete','partner_requested') NOT NULL DEFAULT '',
  MODIFY search_2_status ENUM('','not_found','complete','partner_requested') NOT NULL DEFAULT '',
  MODIFY search_3_status ENUM('','not_found','complete','partner_requested') NOT NULL DEFAULT '',
  MODIFY search_4_status ENUM('','not_found','complete','partner_requested') NOT NULL DEFAULT '';
