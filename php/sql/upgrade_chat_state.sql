-- Apply before deploying Live.php. 0 current, 1 deleted, 2 reset.
ALTER TABLE lp_ai_chat_message ADD COLUMN chat_state TINYINT UNSIGNED NOT NULL DEFAULT 0;
