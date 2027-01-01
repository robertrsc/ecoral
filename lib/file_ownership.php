<?php

// Seleciona o primeiro gestor ativo do coral. O super admin é a alternativa final.
function replacement_file_owner(PDO $pdo, int $choirId, array $excludedIds = []): array {
    $excluded = array_fill_keys(array_map('intval', $excludedIds), true);
    if (function_exists('choir_has_plan_feature')) {
        $planAllowsFiles = choir_has_plan_feature($choirId, 'files');
    } else {
        $stmtPlan = $pdo->prepare('SELECT 1 FROM choirs c LEFT JOIN plans p ON p.id = c.plan_id
                                   WHERE c.id = ? AND (c.plan_id IS NULL OR p.has_files = 1)');
        $stmtPlan->execute([$choirId]);
        $planAllowsFiles = (bool)$stmtPlan->fetchColumn();
    }

    if ($planAllowsFiles) {
        $stmt = $pdo->prepare("SELECT id, choir_id, role, permissions FROM users
                               WHERE choir_id = ? AND status = 'active' AND role <> 'superadmin'
                               ORDER BY id ASC");
        $stmt->execute([$choirId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
            if (isset($excluded[(int)$candidate['id']])) continue;
            if (function_exists('has_permission')) {
                if (!has_permission('manage_files', $candidate)) continue;
            } else {
                $permissions = !empty($candidate['permissions'])
                    ? json_decode($candidate['permissions'], true)
                    : null;
                if (!is_array($permissions)) {
                    $permissions = in_array($candidate['role'], ['administrador', 'colaborador'], true)
                        ? ['manage_files'] : [];
                }
                if (!in_array('manage_files', $permissions, true)) continue;
            }
            return [(int)$candidate['id'], false];
        }
    }

    $stmt = $pdo->query("SELECT id FROM users WHERE role = 'superadmin' AND status = 'active' ORDER BY id ASC");
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if (!isset($excluded[(int)$id])) return [(int)$id, true];
    }
    throw new RuntimeException('Não há super admin ativo para assumir os arquivos deste coral.');
}

// Chamar dentro da mesma transação que exclui os usuários.
function transfer_shared_files_before_user_delete(PDO $pdo, array $userIds): int {
    if (!$pdo->inTransaction()) {
        throw new LogicException('A transferência de arquivos exige uma transação.');
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn($id) => $id > 0)));
    if (!$ids) return 0;

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT DISTINCT choir_id FROM shared_files WHERE uploaded_by IN ($placeholders)");
    $stmt->execute($ids);
    $choirIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $updated = 0;
    foreach ($choirIds as $choirId) {
        [$ownerId, $inherited] = replacement_file_owner($pdo, (int)$choirId, $ids);
        $params = array_merge([$ownerId, $inherited ? 1 : 0, (int)$choirId], $ids);
        $stmtUpdate = $pdo->prepare("UPDATE shared_files
                                     SET uploaded_by = ?, owner_inherited = ?
                                     WHERE choir_id = ? AND uploaded_by IN ($placeholders)");
        $stmtUpdate->execute($params);
        $updated += $stmtUpdate->rowCount();
    }
    return $updated;
}

// Recupera vínculos vazios deixados pela antiga regra ON DELETE SET NULL.
function assign_unowned_shared_files(PDO $pdo): int {
    $choirIds = $pdo->query('SELECT DISTINCT choir_id FROM shared_files WHERE uploaded_by IS NULL')
        ->fetchAll(PDO::FETCH_COLUMN);
    $updated = 0;
    foreach ($choirIds as $choirId) {
        [$ownerId, $inherited] = replacement_file_owner($pdo, (int)$choirId);
        $stmt = $pdo->prepare('UPDATE shared_files SET uploaded_by = ?, owner_inherited = ?
                               WHERE choir_id = ? AND uploaded_by IS NULL');
        $stmt->execute([$ownerId, $inherited ? 1 : 0, (int)$choirId]);
        $updated += $stmt->rowCount();
    }
    return $updated;
}
