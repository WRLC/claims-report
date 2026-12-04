<?php
require __DIR__.'/../src/bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

$pdo=db();
$pdo->exec('CREATE TABLE IF NOT EXISTS account_verification_tokens (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 token_hash CHAR(64) NOT NULL UNIQUE,
 expires_at DATETIME NOT NULL,
 used_at DATETIME NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX ix_account_verification_user_expiry (user_id, expires_at),
 CONSTRAINT fk_account_verification_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$updated=$pdo->exec('UPDATE users SET active=1');
echo 'Account verification is ready. Activated '.$updated.' existing accounts. New accounts will require email verification.'.PHP_EOL;
