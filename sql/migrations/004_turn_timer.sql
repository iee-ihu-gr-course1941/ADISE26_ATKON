ALTER TABLE `games`
  ADD COLUMN `turn_started_at` timestamp NULL DEFAULT NULL AFTER `current_turn_pawn`;

ALTER TABLE `game_players`
  ADD COLUMN `missed_turns` tinyint(1) NOT NULL DEFAULT 0 AFTER `status`;
