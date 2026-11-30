<?php

declare(strict_types=1);
/**
 * Миграция 011 — таблица auth_remember_tokens для «Запомнить устройство» (v7.97.12).
 *
 * Persistent login (remember-me) по split-token-паттерну:
 *   - selector (12 случайных bytes → base64url, 16 символов) — хранится plaintext,
 *     по нему ищется строка в БД (UNIQUE);
 *   - validator (32 случайных bytes) — секрет; в БД хранится ТОЛЬКО sha256(validator)
 *     (64 hex). Cookie mp_remember = selector '.' base64url(validator), TTL 30 дней.
 *
 * При истечении сессии и наличии cookie — Auth::tryRememberLogin() находит строку по
 * selector, сверяет sha256(validator) с token_hash (hash_equals), проверяет expires_at
 * → восстанавливает сессию без повторного ввода пароля. При logout строка удаляется,
 * cookie стирается. На неверном/просроченном токене строка тоже удаляется (защита
 * от подбора/кражи). FK CASCADE → при удалении пользователя все его токены удаляются.
 *
 * Идемпотентна (CREATE TABLE IF NOT EXISTS).
 */
return [
    'description' => "auth_remember_tokens — persistent login (remember-me, v7.97.12)",
    'up' => function (PDO $db): array {
        $log = [];
        $db->exec(
            "CREATE TABLE IF NOT EXISTS `auth_remember_tokens` (
                `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id`       INT UNSIGNED NOT NULL,
                `selector`      CHAR(16)      NOT NULL,
                `token_hash`    CHAR(64)      NOT NULL,
                `expires_at`    DATETIME      NOT NULL,
                `created_at`    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `last_used_at`  DATETIME      NULL DEFAULT NULL,
                `user_agent`    VARCHAR(255)  NULL DEFAULT NULL,
                `ip`            VARCHAR(45)   NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_remember_selector` (`selector`),
                KEY `idx_remember_user` (`user_id`),
                KEY `idx_remember_expires` (`expires_at`),
                CONSTRAINT `fk_remember_user` FOREIGN KEY (`user_id`)
                    REFERENCES `users`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $log[] = 'auth_remember_tokens created (split-token remember-me)';
        return $log;
    },
];
