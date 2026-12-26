CREATE TABLE `game_wall_slots` (
  `game_id` int(11) NOT NULL,
  `x` tinyint(1) NOT NULL,
  `y` tinyint(1) NOT NULL,
  `orientation` enum('H','V') NOT NULL,
  `is_legal` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`game_id`,`x`,`y`,`orientation`),
  KEY `idx_game_wall_slots_legal` (`game_id`,`is_legal`),
  CONSTRAINT `game_wall_slots_ibfk_1` FOREIGN KEY (`game_id`) REFERENCES `games` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
