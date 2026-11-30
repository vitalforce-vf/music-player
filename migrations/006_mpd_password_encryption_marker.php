<?php

declare(strict_types=1);
/**
 * Миграция 006 — Marker: шифрование паролей MPD (P0-3).
 *
 * Без изменения схемы: sources.mpd_password — VARCHAR(255), что уже
 * вмещает gcm1:-envelope. Эта миграция существует только чтобы зафиксировать,
 * что cutover шифрования произошёл — админы могут аудировать, когда он применён.
 *
 * Существующие plaintext-пароли (если есть) НЕ перешифруются массово —
 * mpd_decrypt() прозрачно откатывается к трактовке non-gcm1 значений как
 * plaintext, поэтому они продолжают работать до следующего сохранения через
 * админку, при котором mpd_encrypt() их обернёт.
 */
return [
    'description' => "Marker cutover'а шифрования паролей MPD (без изменения схемы)",
    'up' => function (PDO $db): array {
        // Считаем, сколько источников ещё имеют plaintext MPD-пароли.
        $n = 0;
        try {
            $n = (int)$db->query(
                "SELECT COUNT(*) FROM `sources`
                  WHERE `mpd_password` IS NOT NULL
                    AND `mpd_password` <> ''
                    AND `mpd_password` NOT LIKE 'gcm1:%'"
            )->fetchColumn();
        } catch (Throwable $e) {}
        return ["cutover recorded; $n sources still have plaintext passwords (will be re-encrypted on next admin save)"];
    },
];
