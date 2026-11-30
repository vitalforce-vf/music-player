<?php

declare(strict_types=1);
/**
 * Миграция 008 — тема по умолчанию = orange (вместо 'dark' из baseline-сидера).
 *
 * История: в sql/schema.sql (baseline, миграция 001) settings.default_theme
 * сидировался как 'dark'. install.php сеит 'orange' только при установке, но
 * для уже установленных систем значение оставалось 'dark' — тема orange по
 * умолчанию не применялась, хотя пользователь явно просил об этом.
 *
 * Эта миграция принудительно ставит default_theme='orange' для существующих БД.
 * Идемпотентна: UPDATE с WHERE key='default_theme' выполняется каждый раз,
 * изменений не требует дедупа/DDL. Если администратор позже выберет другую тему
 * через форму настроек — миграция уже применена (schema_versions) и не повторится,
 * выбор администратора сохранится.
 *
 * Связанные изменения: sql/schema.sql (baseline-сидер) тоже исправлен на 'orange',
 * install.php сеит 'orange' безусловно.
 */
return [
    'description' => 'Тема по умолчанию = orange (вместо dark из baseline-сидера)',
    'up' => function (PDO $db): array {
        $log = [];

        // Принудительно ставим orange. INSERT ... ON DUPLICATE KEY UPDATE через setting_set.
        $cur = $db->query("SELECT `value` FROM `settings` WHERE `key` = 'default_theme' LIMIT 1")
                  ->fetchColumn();
        if ($cur === false) {
            $db->exec("INSERT INTO `settings` (`key`,`value`) VALUES ('default_theme', 'orange')");
            $log[] = "default_theme не было в БД — вставлено 'orange'";
        } elseif ($cur !== 'orange') {
            $db->exec("UPDATE `settings` SET `value` = 'orange' WHERE `key` = 'default_theme'");
            $log[] = "default_theme: '$cur' → 'orange'";
        } else {
            $log[] = "default_theme уже 'orange' — без изменений";
        }
        return $log;
    },
    'down' => function (PDO $db): array {
        // Откат не возвращает старое значение намеренно: 'dark' был ошибкой.
        // Просто ничего не делаем.
        return ['noop: откат темы по умолчанию не предусмотрен'];
    },
];
