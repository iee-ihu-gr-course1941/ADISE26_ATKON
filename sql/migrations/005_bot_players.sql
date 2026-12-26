ALTER TABLE `game_players`
  MODIFY COLUMN `user_id` int(11) DEFAULT NULL,
  ADD COLUMN `player_type` enum('human','bot') NOT NULL DEFAULT 'human' AFTER `user_id`,
  ADD COLUMN `bot_name` varchar(50) DEFAULT NULL AFTER `player_type`,
  ADD COLUMN `bot_difficulty` enum('easy','normal','hard') DEFAULT NULL AFTER `bot_name`,
  ADD KEY `idx_game_players_type` (`game_id`,`player_type`);
