<?php
/**
 * Users API — управление учётными записями (v7.91.0).
 *
 * GET  — список пользователей (admin only): id, username, role,
 *        must_change_pwd, last_login_at, created_at + текущий user_id
 *        и admin_count (для блокировки удаления последнего админа).
 * POST — action=create | rename | delete (admin only, CSRF).
 *
 * Вся логика валидации/хеширования/ограничений — в Auth::createUser /
 * Auth::renameUser / Auth::deleteUser; эндпоинт только диспетчеризует
 * и возвращает JSON.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

Auth::requireAdmin();
$db = Database::conn();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rows = $db->query(
        "SELECT `id`, `username`, `role`, `must_change_pwd`, `last_login_at`, `created_at`
         FROM `users` ORDER BY `id` ASC"
    )->fetchAll();
    $adminCount = (int)$db->query("SELECT COUNT(*) FROM `users` WHERE `role` = 'admin'")->fetchColumn();
    json_response([
        'success'     => true,
        'data'        => $rows,
        'me'          => Auth::userId(),
        'admin_count' => $adminCount,
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Csrf::verify()) json_error('CSRF-токен недействителен', 419);

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create') {
        $username   = (string)($_POST['username'] ?? '');
        $password   = (string)($_POST['password'] ?? '');
        $role       = (string)($_POST['role'] ?? 'user');
        $mustChange = !empty($_POST['must_change_pwd']);
        $res = Auth::createUser($username, $password, $role, $mustChange);
        if (!$res['ok']) json_error($res['error'] ?? 'Ошибка', 400);
        json_response(['success' => true, 'id' => $res['id'], 'username' => $res['username']]);
    }

    if ($action === 'rename') {
        $userId  = (int)($_POST['user_id'] ?? 0);
        $newName = (string)($_POST['new_username'] ?? '');
        $res = Auth::renameUser($userId, $newName);
        if (!$res['ok']) json_error($res['error'] ?? 'Ошибка', 400);
        json_response(['success' => true, 'username' => $res['username']]);
    }

    if ($action === 'edit') {
        // Редактирование имени и/или пароля из модального окна (admin.js userEdit).
        // new_username пусто → имя не меняем; new_password пусто → пароль не меняем.
        $userId      = (int)($_POST['user_id'] ?? 0);
        $newName     = trim((string)($_POST['new_username'] ?? ''));
        $newPwd      = (string)($_POST['new_password'] ?? '');
        $forceChange = !empty($_POST['force_change']);

        if ($userId <= 0) json_error('Не указан пользователь.', 400);
        if ($newName === '' && $newPwd === '') {
            json_error('Нечего сохранять — укажите новое имя или пароль.', 400);
        }

        $changedName = false;
        $changedPwd  = false;
        $finalName   = '';

        if ($newName !== '') {
            $r = Auth::renameUser($userId, $newName);
            if (!$r['ok']) json_error($r['error'] ?? 'Ошибка', 400);
            $changedName = true;
            $finalName = $r['username'] ?? $newName;
        }
        if ($newPwd !== '') {
            $r2 = Auth::setUserPassword($userId, $newPwd, $forceChange);
            if (!$r2['ok']) json_error($r2['error'] ?? 'Ошибка', 400);
            $changedPwd = true;
        }
        if (!$changedName) {
            $row = $db->prepare("SELECT `username` FROM `users` WHERE `id` = ? LIMIT 1");
            $row->execute([$userId]);
            $finalName = (string)($row->fetchColumn() ?: '');
        }

        json_response([
            'success'      => true,
            'username'     => $finalName,
            'renamed'      => $changedName,
            'password_set' => $changedPwd,
        ]);
    }

    if ($action === 'delete') {
        $userId = (int)($_POST['user_id'] ?? 0);
        $res = Auth::deleteUser($userId);
        if (!$res['ok']) json_error($res['error'] ?? 'Ошибка', 400);
        json_response(['success' => true]);
    }

    json_error('Неизвестное действие', 400);
}

json_error('Method not allowed', 405);
