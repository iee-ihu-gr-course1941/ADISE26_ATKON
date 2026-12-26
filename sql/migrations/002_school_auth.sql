ALTER TABLE `users`
  ADD COLUMN `school_user_id` varchar(128) DEFAULT NULL AFTER `password_hash`,
  ADD UNIQUE KEY `school_user_id` (`school_user_id`);
