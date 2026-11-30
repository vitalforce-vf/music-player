<?php

declare(strict_types=1);
/**
 * Миграция 010 — role ENUM += 'guest' + системная guest-учётная запись.
 *
 * v7.97.5: player доступен без пароля (guest-сессия через Auth::ensureGuestSession()).
 *
 * Два шага в одном callable (порядок важен):
 *   1) ALTER TABLE users MODIFY role ENUM('admin','user','guest') — без этого
 *      INSERT role='guest' упадёт с «Data truncated for column 'role'»
 *      (та же болезнь, что у scan_type в v7.97.3).
 *   2) INSERT системного гостя (role='guest', пароль — неизвестный bcrypt-хеш,
 *      войти через login.php нельзя). Идемпотентно.
 *
 * Гостю соответствует реальная строка users, чтобы FK user_id→users.id в
 * play_history / favorites / playlists не нарушались при записях гостя.
 * Админ не может удалить эту учётку (Auth::deleteUser запрещает role='guest');
 * админка защищена requireAdmin() (role='guest' !== 'admin' → 403).
 */
return [
    'description' => "users.role ENUM += 'guest' + системная guest-учётная запись (player без пароля)",
    'up' => function (PDO $db): array {
        $log = [];
        // 1) Расширить ENUM users.role значением 'guest'.
        $db->exec("ALTER TABLE `users` MODIFY `role` ENUM('admin','user','guest') NOT NULL DEFAULT 'user'");
        $log[] = "users.role ENUM += 'guest'";

        // 2) Системная guest-учётка (идемпотентно).
        $check = $db->prepare("SELECT 1 FROM `users` WHERE `role` = 'guest' LIMIT 1");
        $check->execute();
        if ($check->fetchColumn()) {
            $log[] = "guest user already exists (role='guest')";
            return $log;
        }
        $hash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        $db->prepare(
            "INSERT IGNORE INTO `users` (`username`,`password_hash`,`role`,`must_change_pwd`)
             VALUES (?, ?, 'guest', 0)"
        )->execute(['guest', $hash]);
        $id = (int)$db->lastInsertId();
        if ($id <= 0) {
            // INSERT IGNORE пропустил (username 'guest' занят) — берём существующего.
            $g = $db->prepare("SELECT `id` FROM `users` WHERE `role` = 'guest' ORDER BY `id` ASC LIMIT 1");
            $g->execute();
            $id = (int)$g->fetchColumn();
        }
        $log[] = "guest user ensured (id=$id, role='guest', unusable password)";
        return $log;
    },
];
