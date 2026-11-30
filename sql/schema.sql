-- ============================================================
--  Music Player v4 — Database Schema
--  MariaDB 10.5+ / MySQL 8.0+
-- ============================================================

SET FOREIGN_KEY_CHECKS = 0;
SET NAMES utf8mb4;

-- ----------------------------------------------------------
--  users
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `username`        VARCHAR(64)  NOT NULL,
    `password_hash`   VARCHAR(255) NOT NULL,
    `role`            ENUM('admin','user','guest') NOT NULL DEFAULT 'user',
    `must_change_pwd` TINYINT(1)   NOT NULL DEFAULT 0,
    `created_at`      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_login_at`   TIMESTAMP    NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_users_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
--  login_attempts  — brute-force protection
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `login_attempts` (
    `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `username`   VARCHAR(64)  NOT NULL,
    `ip`         VARCHAR(64)  NOT NULL,
    `success`    TINYINT(1)   NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_la_user_ip` (`username`,`ip`),
    KEY `idx_la_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
--  sources  — music directories + MPD endpoints
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sources` (
    `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`          VARCHAR(128) NOT NULL,
    `type`          ENUM('local','remote') NOT NULL DEFAULT 'local',
    `path`          VARCHAR(512) NOT NULL,
    `mpd_host`      VARCHAR(128) NULL DEFAULT NULL,
    `mpd_port`      SMALLINT UNSIGNED NULL DEFAULT 6600,
    `mpd_password`  VARCHAR(255) NULL DEFAULT NULL,
    `is_active`     TINYINT(1)   NOT NULL DEFAULT 1,
    `created_at`    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_sources_active_type` (`is_active`,`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
--  tracks
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tracks` (
    `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `source_id`    INT UNSIGNED NOT NULL,
    `filepath`     VARCHAR(1024) NOT NULL,
    `filename`     VARCHAR(512)  NOT NULL,
    `title`        VARCHAR(512)  NULL DEFAULT NULL,
    `artist`       VARCHAR(512)  NULL DEFAULT NULL,
    `album`        VARCHAR(512)  NULL DEFAULT NULL,
    `genre`        VARCHAR(255)  NULL DEFAULT NULL,
    `year`         SMALLINT UNSIGNED NULL DEFAULT NULL,
    `track_no`     SMALLINT UNSIGNED NULL DEFAULT NULL,
    `disc_no`      SMALLINT UNSIGNED NULL DEFAULT NULL,
    `duration`     DECIMAL(10,3) NULL DEFAULT NULL,
    `bitrate`      INT UNSIGNED  NULL DEFAULT NULL,
    `sample_rate`  INT UNSIGNED  NULL DEFAULT NULL,
    `channels`     TINYINT UNSIGNED NULL DEFAULT NULL,
    `codec`        VARCHAR(64)   NULL DEFAULT NULL,
    `file_size`    BIGINT UNSIGNED NULL DEFAULT NULL,
    `cover_hash`   VARCHAR(64)   NULL DEFAULT NULL,
    `play_count`   INT UNSIGNED  NOT NULL DEFAULT 0,
    `last_played`  TIMESTAMP     NULL DEFAULT NULL,
    `added_at`     TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_tracks_filepath` (`filepath`(500)),
    KEY `idx_tracks_title`        (`title`(255)),
    KEY `idx_tracks_artist`       (`artist`(255)),
    KEY `idx_tracks_album`        (`album`(255)),
    KEY `idx_tracks_source`       (`source_id`),
    KEY `idx_tracks_added_at`     (`added_at`),
    CONSTRAINT `fk_tracks_source` FOREIGN KEY (`source_id`)
        REFERENCES `sources`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
--  playlists
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `playlists` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`      INT UNSIGNED NOT NULL,
    `name`         VARCHAR(255) NOT NULL,
    `is_system`    TINYINT(1)   NOT NULL DEFAULT 0,
    `system_type`  ENUM('favorites','recent','frequent') NULL DEFAULT NULL,
    `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_playlists_user` (`user_id`),
    CONSTRAINT `fk_playlists_user` FOREIGN KEY (`user_id`)
        REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
--  playlist_tracks
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `playlist_tracks` (
    `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `playlist_id`  INT UNSIGNED NOT NULL,
    `track_id`     BIGINT UNSIGNED NOT NULL,
    `position`     INT UNSIGNED NOT NULL DEFAULT 0,
    `added_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pt_playlist_track` (`playlist_id`,`track_id`),
    KEY `idx_pt_track` (`track_id`),
    CONSTRAINT `fk_pt_playlist` FOREIGN KEY (`playlist_id`)
        REFERENCES `playlists`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_pt_track` FOREIGN KEY (`track_id`)
        REFERENCES `tracks`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
--  favorites  — explicit per-user favorite marks
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `favorites` (
    `user_id`      INT UNSIGNED NOT NULL,
    `track_id`     BIGINT UNSIGNED NOT NULL,
    `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`,`track_id`),
    KEY `idx_fav_track` (`track_id`),
    CONSTRAINT `fk_fav_user` FOREIGN KEY (`user_id`)
        REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_fav_track` FOREIGN KEY (`track_id`)
        REFERENCES `tracks`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
--  play_history
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `play_history` (
    `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`      INT UNSIGNED NOT NULL,
    `track_id`     BIGINT UNSIGNED NOT NULL,
    `completed`    TINYINT(1)   NOT NULL DEFAULT 0,
    `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_play_history_user_created` (`user_id`,`created_at`),
    KEY `idx_play_history_track`        (`track_id`),
    CONSTRAINT `fk_ph_user` FOREIGN KEY (`user_id`)
        REFERENCES `users`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_ph_track` FOREIGN KEY (`track_id`)
        REFERENCES `tracks`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
--  settings  (global key/value)
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `settings` (
    `key`          VARCHAR(128) NOT NULL,
    `value`        TEXT         NULL,
    `updated_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
--  scan_status  — single-row progress table
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `scan_status` (
    `id`             TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `state`           ENUM('idle','running','stopping','finished','error') NOT NULL DEFAULT 'idle',
    `scan_type`       ENUM('quick','full','covers','lyrics','delete_source') NULL DEFAULT NULL,
    `processed`       INT UNSIGNED NOT NULL DEFAULT 0,
    `total`           INT UNSIGNED NOT NULL DEFAULT 0,
    `current_file`    VARCHAR(1024) NULL DEFAULT NULL,
    `started_at`      TIMESTAMP    NULL DEFAULT NULL,
    `finished_at`     TIMESTAMP    NULL DEFAULT NULL,
    `message`         VARCHAR(512) NULL DEFAULT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `scan_status` (`id`,`state`) VALUES (1,'idle')
    ON DUPLICATE KEY UPDATE `state` = `state`;

-- ----------------------------------------------------------
--  lyrics — cached lyrics + translations
-- ----------------------------------------------------------
CREATE TABLE IF NOT EXISTS `lyrics` (
    `track_id`      BIGINT UNSIGNED NOT NULL,
    `lyrics_text`   TEXT            NULL DEFAULT NULL,
    `translation_ru` TEXT           NULL DEFAULT NULL,
    `source`        VARCHAR(64)     NULL DEFAULT NULL,
    `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`track_id`),
    CONSTRAINT `fk_lyrics_track` FOREIGN KEY (`track_id`)
        REFERENCES `tracks`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------
--  Default settings
-- ----------------------------------------------------------
INSERT INTO `settings` (`key`,`value`) VALUES
    ('page_size',           '50'),
    ('default_view',        'list'),
    ('default_theme',       'orange'),
    ('default_visualizer',  'bars'),
    ('crossfade',           '0'),
    ('crossfade_duration',  '3'),
    ('shuffle_mode',        'random'),
    ('repeat_mode',         'none'),
    ('volume',              '80'),
    ('library_path',        '/var/lib/music')
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);

SET FOREIGN_KEY_CHECKS = 1;
