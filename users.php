<?php
// users.php
require_once __DIR__ . '/config.php';

// Apenas quem possui permissão de gerenciar usuários pode acessar
require_login();
$loggedUser = get_logged_user();
if (!is_superadmin() && !has_permission('manage_users')) {
    set_flash_message('error', 'Você não tem permissão para acessar esta página.');
    header("Location: dashboard.php");
    exit;
}

$error = null;
$success = null;
$action = $_GET['action'] ?? 'list';
$edit_id = intval($_GET['id'] ?? 0);

// Carregar corais para dropdown (apenas superadmin pode selecionar)
$choirs = [];
if (is_superadmin()) {
    $choirs = $pdo->query("SELECT id, name FROM choirs ORDER BY name ASC")->fetchAll();
}

// Carregar cantores do coral para opção de promoção direta na equipe administrativa
$promotable_members = [];
if ($action === 'new') {
    try {
        if (is_superadmin()) {
            $stmtM = $pdo->query("SELECT u.id, u.name, u.email, u.username, u.choir_id, u.cpf, u.rg, u.address, u.address_number, u.address_neighborhood, u.address_zip_code, u.address_city, u.address_state, c.name as choir_name 
                                  FROM users u 
                                  LEFT JOIN choirs c ON u.choir_id = c.id 
                                  WHERE u.role = 'membro' AND u.status = 'active' 
                                  ORDER BY u.name ASC");
            $promotable_members = $stmtM->fetchAll();
        } else {
            $stmtM = $pdo->prepare("SELECT u.id, u.name, u.email, u.username, u.choir_id, u.cpf, u.rg, u.address, u.address_number, u.address_neighborhood, u.address_zip_code, u.address_city, u.address_state, c.name as choir_name 
                                    FROM users u 
                                    LEFT JOIN choirs c ON u.choir_id = c.id 
                                    WHERE u.choir_id = ? AND u.role = 'membro' AND u.status = 'active' 
                                    ORDER BY u.name ASC");
            $stmtM->execute([$loggedUser['choir_id']]);
            $promotable_members = $stmtM->fetchAll();
        }
    } catch (PDOException $e) {
        // Silêncio caso tabela não esteja acessível
    }
}

// Inserir / Editar
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $role = trim($_POST['role'] ?? '');
    
    // Tratamento de permissões granulares customizadas
    $posted_permissions = $_POST['permissions'] ?? [];
    if (!is_array($posted_permissions)) {
        $posted_permissions = [];
    }
    // Sanitizar lista de permissões válidas
    $allowed_perm_keys = ['manage_schedule', 'manage_files', 'manage_users'];
    // Permissão financeira só pode ser delegada por superadmin ou administrador legítimo
    if (is_superadmin() || $loggedUser['role'] === 'administrador') {
        $allowed_perm_keys[] = 'manage_financial';
    }
    $sanitized_permissions = array_values(array_intersect($posted_permissions, $allowed_perm_keys));
    $permissions_json = !empty($sanitized_permissions) ? json_encode($sanitized_permissions) : null;
    
    $cpf = trim($_POST['cpf'] ?? '');
    $rg = trim($_POST['rg'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $address_number = trim($_POST['address_number'] ?? '');
    $address_neighborhood = trim($_POST['address_neighborhood'] ?? '');
    $address_zip_code = trim($_POST['address_zip_code'] ?? '');
    $address_city = trim($_POST['address_city'] ?? '');
    $address_state = trim($_POST['address_state'] ?? '');
    
    // Identificar coral_id
    if (is_superadmin()) {
        $choir_id = intval($_POST['choir_id'] ?? 0);
        if ($choir_id === 0) $choir_id = null; // caso superadmin queira criar outro superadmin
    } else {
        $choir_id = $loggedUser['choir_id'];
    }
    
    $promote_member_id = intval($_POST['promote_member_id'] ?? 0);
    
    // Suporte para promover membro existente
    if ($action === 'new' && $promote_member_id > 0) {
        $edit_id = $promote_member_id;
    }

    if ($edit_id > 0) {
        $stmtExisting = $pdo->prepare('SELECT choir_id, username FROM users WHERE id = ?');
        $stmtExisting->execute([$edit_id]);
        $existingUser = $stmtExisting->fetch();
        if (!$existingUser) {
            $error = 'Usuário não encontrado.';
        } elseif ($username !== $existingUser['username'] && !can_change_username($loggedUser, $existingUser['choir_id'])) {
            $error = 'Apenas o administrador do coral pode alterar o nome de usuário.';
        }
    }
    
    // Validações
    if ($error) {
        // A alteração não autorizada impede o salvamento dos demais campos.
    } elseif (empty($name) || empty($email) || empty($username) || empty($role)) {
        $error = 'Por favor, preencha todos os campos obrigatórios (*).';
    } elseif (!in_array($role, ['administrador', 'financeiro', 'colaborador', 'superadmin'])) {
        $error = 'Nível de permissão inválido.';
    } elseif ($role === 'superadmin' && !is_superadmin()) {
        $error = 'Apenas superadmins podem criar outros superadmins.';
    } else {
        // Verificar duplicados
        $stmt = $pdo->prepare("SELECT id FROM users WHERE (email = ? OR username = ?) AND id != ? LIMIT 1");
        $stmt->execute([$email, $username, $edit_id]);
        if ($stmt->fetch()) {
            $error = 'E-mail ou Nome de Usuário já está em uso.';
        } else {
            try {
                if ($action === 'new') {
                    if ($promote_member_id > 0) {
                        // Promovendo um membro cantor existente
                        if (!is_superadmin()) {
                            $stmtCheck = $pdo->prepare("SELECT choir_id FROM users WHERE id = ?");
                            $stmtCheck->execute([$promote_member_id]);
                            if ($stmtCheck->fetchColumn() != $loggedUser['choir_id']) {
                                set_flash_message('error', 'Acesso negado.');
                                header("Location: users.php");
                                exit;
                            }
                        }
                        if (!empty($password)) {
                            $hashedPassword = password_hash($password, PASSWORD_BCRYPT);
                            $stmt = $pdo->prepare("UPDATE users SET choir_id = ?, name = ?, email = ?, username = ?, password = ?, role = ?, permissions = ?, cpf = ?, rg = ?, address = ?, address_number = ?, address_neighborhood = ?, address_zip_code = ?, address_city = ?, address_state = ? WHERE id = ?");
                            $stmt->execute([$choir_id, $name, $email, $username, $hashedPassword, $role, $permissions_json, $cpf, $rg, $address, $address_number, $address_neighborhood, $address_zip_code, $address_city, $address_state, $promote_member_id]);
                        } else {
                            $stmt = $pdo->prepare("UPDATE users SET choir_id = ?, name = ?, email = ?, username = ?, role = ?, permissions = ?, cpf = ?, rg = ?, address = ?, address_number = ?, address_neighborhood = ?, address_zip_code = ?, address_city = ?, address_state = ? WHERE id = ?");
                            $stmt->execute([$choir_id, $name, $email, $username, $role, $permissions_json, $cpf, $rg, $address, $address_number, $address_neighborhood, $address_zip_code, $address_city, $address_state, $promote_member_id]);
                        }
                        set_flash_message('success', "Membro '$name' promovido para {$role} com sucesso!");
                        header("Location: users.php");
                        exit;
                    } elseif (empty($password)) {
                        $error = 'A senha é obrigatória para novos usuários.';
                    } else {
                        $hashedPassword = password_hash($password, PASSWORD_BCRYPT);
                        $stmt = $pdo->prepare("INSERT INTO users (choir_id, name, email, username, password, role, permissions, status, cpf, rg, address, address_number, address_neighborhood, address_zip_code, address_city, address_state) VALUES (?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?, ?, ?, ?, ?, ?)");
                        $stmt->execute([$choir_id, $name, $email, $username, $hashedPassword, $role, $permissions_json, $cpf, $rg, $address, $address_number, $address_neighborhood, $address_zip_code, $address_city, $address_state]);
                        set_flash_message('success', "Usuário '$name' criado com sucesso.");
                        header("Location: users.php");
                        exit;
                    }
                } elseif ($action === 'edit' && $edit_id > 0) {
                    // Verificar se o usuário editado pertence ao coral do administrador (se não for superadmin)
                    if (!is_superadmin()) {
                        $stmtCheck = $pdo->prepare("SELECT choir_id FROM users WHERE id = ?");
                        $stmtCheck->execute([$edit_id]);
                        $usrChoir = $stmtCheck->fetchColumn();
                        if ($usrChoir != $loggedUser['choir_id']) {
                            set_flash_message('error', 'Acesso negado.');
                            header("Location: users.php");
                            exit;
                        }
                    }
                    
                    if (!empty($password)) {
                        $hashedPassword = password_hash($password, PASSWORD_BCRYPT);
                        $stmt = $pdo->prepare("UPDATE users SET choir_id = ?, name = ?, email = ?, username = ?, password = ?, role = ?, permissions = ?, cpf = ?, rg = ?, address = ?, address_number = ?, address_neighborhood = ?, address_zip_code = ?, address_city = ?, address_state = ? WHERE id = ?");
                        $stmt->execute([$choir_id, $name, $email, $username, $hashedPassword, $role, $permissions_json, $cpf, $rg, $address, $address_number, $address_neighborhood, $address_zip_code, $address_city, $address_state, $edit_id]);
                    } else {
                        $stmt = $pdo->prepare("UPDATE users SET choir_id = ?, name = ?, email = ?, username = ?, role = ?, permissions = ?, cpf = ?, rg = ?, address = ?, address_number = ?, address_neighborhood = ?, address_zip_code = ?, address_city = ?, address_state = ? WHERE id = ?");
                        $stmt->execute([$choir_id, $name, $email, $username, $role, $permissions_json, $cpf, $rg, $address, $address_number, $address_neighborhood, $address_zip_code, $address_city, $address_state, $edit_id]);
                    }
                    set_flash_message('success', "Usuário '$name' atualizado com sucesso.");
                    header("Location: users.php");
                    exit;
                }
            } catch (PDOException $e) {
                $error = 'Erro ao salvar usuário: ' . $e->getMessage();
            }
        }
    }
}

// Reiniciar Cadastro do Coral (Zona de Perigo)
if ($action === 'reset_choir') {
    $choir_to_reset = $loggedUser['choir_id'];
    if ($choir_to_reset > 0) {
        try {
            reset_choir_registry($pdo, $choir_to_reset, $loggedUser['id']);
            set_flash_message('success', "Cadastro do coral reiniciado com sucesso! Todos os outros usuários, membros cantores e registros financeiros foram apagados.");
        } catch (Exception $e) {
            set_flash_message('error', "Erro ao reiniciar cadastro do coral: " . $e->getMessage());
        }
    } else {
        set_flash_message('error', "Esta operação só pode ser realizada para usuários vinculados a um coral.");
    }
    header("Location: users.php");
    exit;
}

// Excluir
if ($action === 'delete' && $edit_id > 0) {
    if ($edit_id == $loggedUser['id']) {
        set_flash_message('error', 'Você não pode excluir sua própria conta.');
    } else {
        try {
            // Se for admin, verificar se o usuário é do mesmo coral
            if (!is_superadmin()) {
                $stmtCheck = $pdo->prepare("SELECT choir_id FROM users WHERE id = ?");
                $stmtCheck->execute([$edit_id]);
                $usrChoir = $stmtCheck->fetchColumn();
                if ($usrChoir != $loggedUser['choir_id']) {
                    set_flash_message('error', 'Acesso negado.');
                    header("Location: users.php");
                    exit;
                }
            }
            
            $pdo->beginTransaction();
            $stmtUser = $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
            $stmtUser->execute([$edit_id]);
            if (!$stmtUser->fetchColumn()) {
                throw new RuntimeException('Usuário não encontrado.');
            }
            transfer_shared_files_before_user_delete($pdo, [$edit_id]);
            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $stmt->execute([$edit_id]);
            $pdo->commit();
            set_flash_message('success', 'Usuário removido com sucesso.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            set_flash_message('error', 'Erro ao excluir usuário: ' . $e->getMessage());
        }
    }
    header("Location: users.php");
    exit;
}

// Buscar dados se for edição
$user_data = null;
if ($action === 'edit' && $edit_id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$edit_id]);
    $user_data = $stmt->fetch();
    if (!$user_data || $user_data['role'] === 'membro') {
        set_flash_message('error', 'Usuário administrativo não encontrado.');
        header("Location: users.php");
        exit;
    }
    // Administrador do coral não pode editar usuários de outros corais
    if (!is_superadmin() && $user_data['choir_id'] != $loggedUser['choir_id']) {
        set_flash_message('error', 'Acesso negado.');
        header("Location: users.php");
        exit;
    }
}

// Listar usuários administrativos
$users = [];
if ($action === 'list') {
    try {
        if (is_superadmin()) {
            $stmt = $pdo->query("SELECT u.*, c.name as choir_name FROM users u 
                                 LEFT JOIN choirs c ON u.choir_id = c.id 
                                 WHERE u.role != 'membro' 
                                 ORDER BY u.id DESC");
        } else {
            $stmt = $pdo->prepare("SELECT u.*, c.name as choir_name FROM users u 
                                   LEFT JOIN choirs c ON u.choir_id = c.id 
                                   WHERE u.choir_id = ? AND u.role != 'membro' 
                                   ORDER BY u.id DESC");
            $stmt->execute([$loggedUser['choir_id']]);
        }
        $users = $stmt->fetchAll();
    } catch (PDOException $e) {
        $error = 'Erro ao listar usuários: ' . $e->getMessage();
    }
}

require_once __DIR__ . '/layout_header.php';
?>

<div class="flex justify-between items-center mb-6">
    <div>
        <h1 class="text-2xl font-bold font-outfit text-slate-900 dark:text-white flex items-center gap-2">
            <span>👥</span> Equipe Administrativa
        </h1>
        <p class="text-xs text-slate-500 dark:text-slate-400">
            Gerenciamento de Administradores, Financeiros e Colaboradores do coral.
        </p>
    </div>
    
    <?php if ($action === 'list'): ?>
        <a href="users.php?action=new" 
           class="px-3.5 py-2 bg-coral-500 hover:bg-coral-600 text-white font-semibold rounded-lg text-xs shadow-md transition-all">
            + Novo Usuário
        </a>
    <?php else: ?>
        <a href="users.php" 
           class="px-3.5 py-2 bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-white font-semibold rounded-lg text-xs transition-all">
            Voltar para a Lista
        </a>
    <?php endif; ?>
</div>

<?php if ($error): ?>
    <div class="mb-4 p-3 rounded-lg text-sm bg-red-100 text-red-800 dark:bg-red-900/30 dark:text-red-300">
        <?= htmlspecialchars($error) ?>
    </div>
<?php endif; ?>

<!-- ==============================================
     FORMULÁRIO: CADASTRAR / EDITAR
     ============================================== -->
<?php if ($action === 'new' || $action === 'edit'): ?>
    <div class="max-w-xl mx-auto bg-white dark:bg-slate-800 rounded-2xl shadow-sm border border-slate-100 dark:border-slate-700/50 p-6 md:p-8">
        <h2 class="text-lg font-bold font-outfit text-slate-800 dark:text-white mb-4">
            <?= $action === 'edit' ? 'Editar Usuário' : 'Criar Novo Usuário' ?>
        </h2>
        
        <form action="users.php?action=<?= $action ?><?= $action === 'edit' ? '&id=' . $edit_id : '' ?>" method="POST" class="space-y-4">
            
            <?php if ($action === 'new' && !empty($promotable_members)): ?>
                <!-- Seleção para Promover Membro Cantor Existente -->
                <div class="p-3.5 bg-indigo-50/50 dark:bg-indigo-950/20 border border-indigo-200/80 dark:border-indigo-800/40 rounded-xl mb-4">
                    <label for="promote_member_id" class="block text-xs font-bold text-indigo-900 dark:text-indigo-300 mb-1 flex items-center gap-1.5">
                        <span>⭐</span> Promover Cantor Existente do Coral (Opcional)
                    </label>
                    <p class="text-[11px] text-indigo-700 dark:text-indigo-400 mb-2">
                        Selecione um cantor ativo para conceder privilégios de Administrador ou Financeiro mantendo todo o seu histórico no coral.
                    </p>
                    <select name="promote_member_id" id="promote_member_id" onchange="fillMemberData(this)"
                            class="w-full px-3 py-2 text-xs bg-white dark:bg-slate-900 border border-indigo-300 dark:border-indigo-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:text-white transition-all">
                        <option value="0">-- Criar um novo usuário do zero --</option>
                        <?php foreach ($promotable_members as $pm): ?>
                            <option value="<?= $pm['id'] ?>"
                                    data-name="<?= htmlspecialchars($pm['name']) ?>"
                                    data-email="<?= htmlspecialchars($pm['email']) ?>"
                                    data-username="<?= htmlspecialchars($pm['username']) ?>"
                                    data-choir="<?= $pm['choir_id'] ?>"
                                    data-cpf="<?= htmlspecialchars($pm['cpf'] ?? '') ?>"
                                    data-rg="<?= htmlspecialchars($pm['rg'] ?? '') ?>"
                                    data-address="<?= htmlspecialchars($pm['address'] ?? '') ?>"
                                    data-number="<?= htmlspecialchars($pm['address_number'] ?? '') ?>"
                                    data-neighborhood="<?= htmlspecialchars($pm['address_neighborhood'] ?? '') ?>"
                                    data-zip="<?= htmlspecialchars($pm['address_zip_code'] ?? '') ?>"
                                    data-city="<?= htmlspecialchars($pm['address_city'] ?? '') ?>"
                                    data-state="<?= htmlspecialchars($pm['address_state'] ?? '') ?>">
                                <?= htmlspecialchars($pm['name']) ?> (@<?= htmlspecialchars($pm['username']) ?>) - <?= htmlspecialchars($pm['choir_name'] ?? 'Coral') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            
            <?php if (is_superadmin()): ?>
                <div>
                    <label for="choir_id" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Vincular ao Coral</label>
                    <select name="choir_id" id="choir_id"
                            class="w-full px-3 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                        <option value="0">Nenhum (Apenas para Super Admin global)</option>
                        <?php foreach ($choirs as $c): ?>
                            <option value="<?= $c['id'] ?>" <?= isset($user_data['choir_id']) && $user_data['choir_id'] == $c['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($c['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <div>
                <label for="name" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Nome Completo *</label>
                <input type="text" name="name" id="name" required value="<?= htmlspecialchars($user_data['name'] ?? '') ?>"
                       class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all"
                       placeholder="Ex: Alberto Torres">
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label for="email" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">E-mail *</label>
                    <input type="email" name="email" id="email" required value="<?= htmlspecialchars($user_data['email'] ?? '') ?>"
                           class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all"
                           placeholder="alberto@email.com">
                </div>
                <div>
                    <label for="role" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Perfil Principal *</label>
                    <select name="role" id="role" required onchange="applyDefaultRolePermissions(this.value)"
                            class="w-full px-3 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                        <option value="">Selecione...</option>
                        <option value="administrador" <?= isset($user_data['role']) && $user_data['role'] === 'administrador' ? 'selected' : '' ?>>Administrador</option>
                        <option value="financeiro" <?= isset($user_data['role']) && $user_data['role'] === 'financeiro' ? 'selected' : '' ?>>Financeiro</option>
                        <option value="colaborador" <?= isset($user_data['role']) && $user_data['role'] === 'colaborador' ? 'selected' : '' ?>>Colaborador</option>
                        <?php if (is_superadmin()): ?>
                            <option value="superadmin" <?= isset($user_data['role']) && $user_data['role'] === 'superadmin' ? 'selected' : '' ?>>Super Admin Global</option>
                        <?php endif; ?>
                    </select>
                </div>
            </div>

            <!-- Seção de Permissões Granulares Customizadas -->
            <?php 
                $active_user_perms = isset($user_data) ? user_permissions($user_data) : ['manage_schedule', 'manage_files', 'manage_users'];
            ?>
            <div class="pt-4 border-t border-slate-100 dark:border-slate-700/50">
                <div class="flex items-center justify-between mb-2">
                    <div>
                        <h3 class="text-xs font-bold text-slate-700 dark:text-slate-200 uppercase tracking-wider">Permissões de Acesso (Caso a Caso)</h3>
                        <p class="text-[11px] text-slate-400">Personalize com precisão quais módulos este usuário pode gerenciar.</p>
                    </div>
                    <span class="text-[10px] px-2 py-0.5 rounded-full bg-slate-100 dark:bg-slate-800 text-slate-500 dark:text-slate-400 font-medium">Controle Granular</span>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mt-3">
                    <!-- Agendamentos -->
                    <label class="flex items-start p-3 rounded-xl border border-slate-200 dark:border-slate-700/60 hover:border-coral-400 dark:hover:border-coral-500 bg-slate-50/50 dark:bg-slate-900/40 cursor-pointer transition-colors">
                        <input type="checkbox" name="permissions[]" value="manage_schedule" id="perm_manage_schedule"
                               <?= in_array('manage_schedule', $active_user_perms) ? 'checked' : '' ?>
                               class="w-4 h-4 mt-0.5 rounded text-coral-500 border-slate-300 focus:ring-coral-500 dark:bg-slate-900 dark:border-slate-700">
                        <div class="ml-3 text-xs">
                            <span class="font-bold text-slate-800 dark:text-white flex items-center gap-1.5">
                                <span>📅</span> Administrar Agendamentos
                            </span>
                            <span class="block text-[11px] text-slate-400 mt-0.5">Criar/editar compromissos e consultar listas de presença.</span>
                        </div>
                    </label>

                    <!-- Arquivos -->
                    <label class="flex items-start p-3 rounded-xl border border-slate-200 dark:border-slate-700/60 hover:border-coral-400 dark:hover:border-coral-500 bg-slate-50/50 dark:bg-slate-900/40 cursor-pointer transition-colors">
                        <input type="checkbox" name="permissions[]" value="manage_files" id="perm_manage_files"
                               <?= in_array('manage_files', $active_user_perms) ? 'checked' : '' ?>
                               class="w-4 h-4 mt-0.5 rounded text-coral-500 border-slate-300 focus:ring-coral-500 dark:bg-slate-900 dark:border-slate-700">
                        <div class="ml-3 text-xs">
                            <span class="font-bold text-slate-800 dark:text-white flex items-center gap-1.5">
                                <span>📂</span> Administrar Arquivos
                            </span>
                            <span class="block text-[11px] text-slate-400 mt-0.5">Upload, exclusão e compartilhamento de partituras e guias.</span>
                        </div>
                    </label>

                    <!-- Usuários e Cantores -->
                    <label class="flex items-start p-3 rounded-xl border border-slate-200 dark:border-slate-700/60 hover:border-coral-400 dark:hover:border-coral-500 bg-slate-50/50 dark:bg-slate-900/40 cursor-pointer transition-colors">
                        <input type="checkbox" name="permissions[]" value="manage_users" id="perm_manage_users"
                               <?= in_array('manage_users', $active_user_perms) ? 'checked' : '' ?>
                               class="w-4 h-4 mt-0.5 rounded text-coral-500 border-slate-300 focus:ring-coral-500 dark:bg-slate-900 dark:border-slate-700">
                        <div class="ml-3 text-xs">
                            <span class="font-bold text-slate-800 dark:text-white flex items-center gap-1.5">
                                <span>👥</span> Administrar Usuários & Membros
                            </span>
                            <span class="block text-[11px] text-slate-400 mt-0.5">Cadastrar, editar e gerenciar cantores do coral.</span>
                        </div>
                    </label>

                    <!-- Finanças (Restrito) -->
                    <label class="flex items-start p-3 rounded-xl border <?= (is_superadmin() || $loggedUser['role'] === 'administrador') ? 'border-amber-200 dark:border-amber-800/40 bg-amber-50/30 dark:bg-amber-950/10' : 'border-slate-200 dark:border-slate-800 opacity-60 bg-slate-100 dark:bg-slate-900/60' ?> cursor-pointer transition-colors">
                        <input type="checkbox" name="permissions[]" value="manage_financial" id="perm_manage_financial"
                               <?= in_array('manage_financial', $active_user_perms) ? 'checked' : '' ?>
                               <?= (!is_superadmin() && $loggedUser['role'] !== 'administrador') ? 'disabled' : '' ?>
                               class="w-4 h-4 mt-0.5 rounded text-amber-600 border-slate-300 focus:ring-amber-500 dark:bg-slate-900 dark:border-slate-700">
                        <div class="ml-3 text-xs">
                            <span class="font-bold text-slate-800 dark:text-white flex items-center gap-1.5">
                                <span>💰</span> Gestão Financeira
                                <span class="text-[9px] px-1.5 py-0.2 rounded bg-amber-100 dark:bg-amber-900/40 text-amber-800 dark:text-amber-300 font-bold uppercase">Restrito</span>
                            </span>
                            <span class="block text-[11px] text-slate-400 mt-0.5">Criar cobranças, validar comprovantes e estornos.</span>
                        </div>
                    </label>
                </div>
            </div>

            <!-- Seção de Documentação -->
            <div class="pt-4 border-t border-slate-100 dark:border-slate-700/50">
                <h3 class="text-xs font-bold text-slate-400 uppercase tracking-wider mb-3">Documentação</h3>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label for="cpf" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">CPF</label>
                        <input type="text" name="cpf" id="cpf" value="<?= htmlspecialchars($user_data['cpf'] ?? '') ?>" placeholder="000.000.000-00"
                               class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                    </div>
                    <div>
                        <label for="rg" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Identidade (RG)</label>
                        <input type="text" name="rg" id="rg" value="<?= htmlspecialchars($user_data['rg'] ?? '') ?>" placeholder="Número da identidade"
                               class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                    </div>
                </div>
            </div>

            <!-- Seção de Endereço -->
            <div class="pt-4 border-t border-slate-100 dark:border-slate-700/50">
                <h3 class="text-xs font-bold text-slate-400 uppercase tracking-wider mb-3">Endereço Residencial</h3>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">
                    <div>
                        <label for="address_zip_code" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">CEP</label>
                        <input type="text" name="address_zip_code" id="address_zip_code" value="<?= htmlspecialchars($user_data['address_zip_code'] ?? '') ?>" placeholder="00000-000"
                               class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                    </div>
                    <div class="md:col-span-2">
                        <label for="address" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Endereço Completo (Rua/Avenida)</label>
                        <input type="text" name="address" id="address" value="<?= htmlspecialchars($user_data['address'] ?? '') ?>" placeholder="Rua, Avenida, etc."
                               class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                    </div>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="address_number" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Número</label>
                        <input type="text" name="address_number" id="address_number" value="<?= htmlspecialchars($user_data['address_number'] ?? '') ?>" placeholder="Ex: 123, Apto 4"
                               class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                    </div>
                    <div>
                        <label for="address_neighborhood" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Bairro</label>
                        <input type="text" name="address_neighborhood" id="address_neighborhood" value="<?= htmlspecialchars($user_data['address_neighborhood'] ?? '') ?>" placeholder="Ex: Centro"
                               class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                    </div>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div class="md:col-span-2">
                        <label for="address_city" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Cidade</label>
                        <input type="text" name="address_city" id="address_city" value="<?= htmlspecialchars($user_data['address_city'] ?? '') ?>" placeholder="Ex: São Paulo"
                               class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                    </div>
                    <div>
                        <label for="address_state" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Estado (UF)</label>
                        <select name="address_state" id="address_state"
                                class="w-full px-3 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                            <option value="">Selecione...</option>
                            <?php
                            $ufs = [
                                'AC' => 'Acre', 'AL' => 'Alagoas', 'AP' => 'Amapá', 'AM' => 'Amazonas', 'BA' => 'Bahia',
                                'CE' => 'Ceará', 'DF' => 'Distrito Federal', 'ES' => 'Espírito Santo', 'GO' => 'Goiás',
                                'MA' => 'Maranhão', 'MT' => 'Mato Grosso', 'MS' => 'Mato Grosso do Sul', 'MG' => 'Minas Gerais',
                                'PA' => 'Pará', 'PB' => 'Paraíba', 'PR' => 'Paraná', 'PE' => 'Pernambuco', 'PI' => 'Piauí',
                                'RJ' => 'Rio de Janeiro', 'RN' => 'Rio Grande do Norte', 'RS' => 'Rio Grande do Sul',
                                'RO' => 'Rondônia', 'RR' => 'Roraima', 'SC' => 'Santa Catarina', 'SP' => 'São Paulo',
                                'SE' => 'Sergipe', 'TO' => 'Tocantins'
                            ];
                            foreach ($ufs as $uf => $ufName) {
                                $selected = (isset($user_data['address_state']) && $user_data['address_state'] === $uf) ? 'selected' : '';
                                echo "<option value=\"$uf\" $selected>$uf - $ufName</option>";
                            }
                            ?>
                        </select>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 pt-4 border-t border-slate-100 dark:border-slate-700/50">
                <div>
                    <label for="username" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Nome de Usuário *</label>
                    <input type="text" name="username" id="username" required value="<?= htmlspecialchars($user_data['username'] ?? '') ?>" <?= $action === 'edit' && !can_change_username($loggedUser, $user_data['choir_id'] ?? null) ? 'readonly' : '' ?>
                           class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all"
                           placeholder="albertotorres">
                    <?php if ($action === 'edit' && !can_change_username($loggedUser, $user_data['choir_id'] ?? null)): ?><span class="mt-1 block text-[10px] text-slate-500">Só o administrador deste coral pode alterar o nome de usuário.</span><?php endif; ?>
                </div>
                <div>
                    <label for="password" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">
                        Senha <?= $action === 'edit' ? '(Em branco para manter)' : '*' ?>
                    </label>
                    <input type="password" name="password" id="password" <?= $action === 'new' ? 'required' : '' ?>
                           class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all"
                           placeholder="Senha de acesso">
                </div>
            </div>
            
            <div class="flex justify-end gap-2 pt-4">
                <a href="users.php"
                   class="px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300 font-semibold text-xs hover:bg-slate-50 dark:hover:bg-slate-900/50 transition-colors">
                    Cancelar
                </a>
                <button type="submit"
                        class="px-4 py-2.5 rounded-lg bg-coral-500 hover:bg-coral-600 text-white font-semibold text-xs shadow-md transition-colors">
                    <?= $action === 'edit' ? 'Salvar Alterações' : 'Criar Usuário' ?>
                </button>
            </div>
        </form>
    </div>

<!-- ==============================================
     LISTA DE USUÁRIOS
     ============================================== -->
<?php else: ?>
    <div class="bg-white dark:bg-slate-800 rounded-2xl shadow-sm border border-slate-100 dark:border-slate-700/50 overflow-hidden">
        <?php if (empty($users)): ?>
            <div class="text-center py-12 text-slate-400">
                Nenhum usuário cadastrado. Clique em "+ Novo Usuário" para começar.
            </div>
        <?php else: ?>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-100 dark:divide-slate-700/50">
                    <thead class="bg-slate-50 dark:bg-slate-900/60">
                        <tr>
                            <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Nome</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Username / E-mail</th>
                            <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Coral</th>
                            <th class="px-6 py-3 text-center text-xs font-semibold text-slate-500 uppercase tracking-wider">Permissão</th>
                            <th class="px-6 py-3 text-right text-xs font-semibold text-slate-500 uppercase tracking-wider">Ações</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-700/30">
                        <?php foreach ($users as $u): ?>
                            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50">
                                <td class="px-6 py-4 whitespace-nowrap text-sm font-semibold text-slate-800 dark:text-white"><?= htmlspecialchars($u['name']) ?></td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-500">
                                    <div>@<?= htmlspecialchars($u['username']) ?></div>
                                    <div class="text-xs text-slate-400"><?= htmlspecialchars($u['email']) ?></div>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-500">
                                    <?= htmlspecialchars($u['choir_name'] ?? 'Global (Sadmin)') ?>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-center text-xs">
                                    <span class="px-2.5 py-0.5 rounded-full font-semibold capitalize
                                        <?= $u['role'] === 'superadmin' ? 'bg-red-100 text-red-800 dark:bg-red-950/20 dark:text-red-300' : ($u['role'] === 'administrador' ? 'bg-indigo-100 text-indigo-800 dark:bg-indigo-950/20 dark:text-indigo-300' : 'bg-slate-100 text-slate-800 dark:bg-slate-700/50 dark:text-slate-300') ?>">
                                        <?= $u['role'] ?>
                                    </span>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-right text-xs font-medium space-x-2">
                                    <?php if ((is_superadmin() || (is_impersonating() && is_superadmin(get_original_user()))) && $u['id'] != $loggedUser['id']): ?>
                                        <a href="impersonate.php?action=start&id=<?= $u['id'] ?>" class="text-indigo-500 hover:text-indigo-600 font-bold">Usar como</a>
                                    <?php endif; ?>
                                    <a href="users.php?action=edit&id=<?= $u['id'] ?>" class="text-coral-500 hover:text-coral-600 font-bold">Editar</a>
                                    
                                    <?php if ($u['id'] != $loggedUser['id']): ?>
                                        <a href="users.php?action=delete&id=<?= $u['id'] ?>" onclick="return confirm('Deseja realmente excluir este usuário?')" class="text-red-500 hover:text-red-600 font-bold">Excluir</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($action === 'list' && !is_superadmin() && $loggedUser['role'] === 'administrador'): ?>
    <!-- Bloco de Perigo / Reset do Coral -->
    <div class="mt-8 bg-red-50 dark:bg-red-950/20 border border-red-100 dark:border-red-900/30 rounded-2xl p-6">
        <h3 class="text-red-800 dark:text-red-300 font-bold font-outfit text-base mb-2">⚠️ Zona de Perigo: Reiniciar Coral</h3>
        <p class="text-xs text-slate-500 dark:text-slate-400 mb-4">
            Esta ação irá apagar permanentemente todos os outros usuários, membros cantores, cobranças, comprovantes de pagamento e arquivos hospedados deste coral. <strong>Apenas sua conta de administrador será preservada.</strong> Isso é útil para começar a administração do zero.
        </p>
        <a href="users.php?action=reset_choir" 
           onclick="return confirm('ATENÇÃO: Esta ação é irreversível! Todos os dados e arquivos do coral serão excluídos permanentemente, exceto o seu usuário administrador. Tem certeza absoluta que deseja continuar?')"
           class="inline-block px-4 py-2 bg-red-600 hover:bg-red-700 text-white font-bold rounded-lg text-xs transition-colors shadow">
            Reiniciar Cadastro do Coral
        </a>
    </div>
<?php endif; ?>

<script>
function fillMemberData(select) {
    const selectedOption = select.options[select.selectedIndex];
    if (!selectedOption || select.value === '0') {
        const usernameInput = document.getElementById('username');
        if (usernameInput) usernameInput.readOnly = false;
        return;
    }
    
    const name = selectedOption.getAttribute('data-name') || '';
    const email = selectedOption.getAttribute('data-email') || '';
    const username = selectedOption.getAttribute('data-username') || '';
    const choirId = selectedOption.getAttribute('data-choir') || '';
    const cpf = selectedOption.getAttribute('data-cpf') || '';
    const rg = selectedOption.getAttribute('data-rg') || '';
    const address = selectedOption.getAttribute('data-address') || '';
    const number = selectedOption.getAttribute('data-number') || '';
    const neighborhood = selectedOption.getAttribute('data-neighborhood') || '';
    const zip = selectedOption.getAttribute('data-zip') || '';
    const city = selectedOption.getAttribute('data-city') || '';
    const state = selectedOption.getAttribute('data-state') || '';

    if (document.getElementById('name')) document.getElementById('name').value = name;
    if (document.getElementById('email')) document.getElementById('email').value = email;
    if (document.getElementById('username')) {
        document.getElementById('username').value = username;
        document.getElementById('username').readOnly = <?= $loggedUser['role'] === 'administrador' ? 'false' : 'true' ?>;
    }
    if (document.getElementById('choir_id') && choirId) document.getElementById('choir_id').value = choirId;
    if (document.getElementById('cpf')) document.getElementById('cpf').value = cpf;
    if (document.getElementById('rg')) document.getElementById('rg').value = rg;
    if (document.getElementById('address')) document.getElementById('address').value = address;
    if (document.getElementById('address_number')) document.getElementById('address_number').value = number;
    if (document.getElementById('address_neighborhood')) document.getElementById('address_neighborhood').value = neighborhood;
    if (document.getElementById('address_zip_code')) document.getElementById('address_zip_code').value = zip;
    if (document.getElementById('address_city')) document.getElementById('address_city').value = city;
    if (document.getElementById('address_state')) document.getElementById('address_state').value = state;

    // Se a senha for opcional na promoção, remover o atributo required
    const passInput = document.getElementById('password');
    if (passInput) {
        passInput.removeAttribute('required');
        passInput.placeholder = "Deixe em branco para manter a senha atual do membro";
    }
}

function applyDefaultRolePermissions(role) {
    const permSchedule = document.getElementById('perm_manage_schedule');
    const permFiles = document.getElementById('perm_manage_files');
    const permUsers = document.getElementById('perm_manage_users');
    const permFinancial = document.getElementById('perm_manage_financial');

    if (!permSchedule || !permFiles || !permUsers) return;

    if (role === 'administrador' || role === 'superadmin') {
        permSchedule.checked = true;
        permFiles.checked = true;
        permUsers.checked = true;
        if (permFinancial && !permFinancial.disabled) permFinancial.checked = true;
    } else if (role === 'financeiro') {
        permSchedule.checked = false;
        permFiles.checked = false;
        permUsers.checked = false;
        if (permFinancial && !permFinancial.disabled) permFinancial.checked = true;
    } else if (role === 'colaborador') {
        // Colaborador tem agendamentos, arquivos e usuários por padrão
        permSchedule.checked = true;
        permFiles.checked = true;
        permUsers.checked = true;
        if (permFinancial) permFinancial.checked = false;
    }
}

document.addEventListener('DOMContentLoaded', function() {
    // Máscara CPF: 000.000.000-00
    const cpfInput = document.getElementById('cpf');
    if (cpfInput) {
        cpfInput.addEventListener('input', function(e) {
            let value = e.target.value.replace(/\D/g, '');
            if (value.length > 11) value = value.slice(0, 11);
            if (value.length > 9) {
                value = value.replace(/^(\d{3})(\d{3})(\d{3})(\d{1,2})$/, '$1.$2.$3-$4');
            } else if (value.length > 6) {
                value = value.replace(/^(\d{3})(\d{3})(\d{1,3})$/, '$1.$2.$3');
            } else if (value.length > 3) {
                value = value.replace(/^(\d{3})(\d{1,3})$/, '$1.$2');
            }
            e.target.value = value;
        });
    }

    // Máscara CEP: 00000-000
    const cepInput = document.getElementById('address_zip_code');
    if (cepInput) {
        cepInput.addEventListener('input', function(e) {
            let value = e.target.value.replace(/\D/g, '');
            if (value.length > 8) value = value.slice(0, 8);
            if (value.length > 5) {
                value = value.replace(/^(\d{5})(\d{1,3})$/, '$1-$2');
            }
            e.target.value = value;
        });
    }
});
</script>

<?php
require_once __DIR__ . '/layout_footer.php';
?>
