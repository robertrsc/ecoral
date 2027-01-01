<?php
// dashboard.php
require_once __DIR__ . '/config.php';
require_login();
$loggedUser = get_logged_user();
$isMemberDashboard = $loggedUser['role'] === 'membro';
$memberHasManagementAccess = $isMemberDashboard && (
    has_permission('manage_schedule') || has_permission('manage_files')
    || has_permission('manage_users') || has_permission('manage_financial')
);
$showMemberManagement = $memberHasManagementAccess && ($_GET['view'] ?? '') === 'admin';

// Endpoint AJAX: Carregar histórico de uma cobrança
if (isset($_GET['ajax_action']) && $_GET['ajax_action'] === 'get_billing_history') {
    header('Content-Type: application/json; charset=utf-8');
    $mb_id = intval($_GET['billing_id'] ?? 0);
    
    if (!$loggedUser || $mb_id <= 0) {
        echo json_encode(['success' => false, 'error' => 'Parâmetros inválidos ou não autenticado.']);
        exit;
    }
    
    try {
        // Obter detalhes da cobrança
        if (is_admin_user()) {
            if (is_superadmin()) {
                $stmtMB = $pdo->prepare("
                    SELECT mb.*, bi.title, bi.description as billing_desc, bi.amount as billing_amount, bi.type as billing_type, u.name as member_name, u.member_code as member_code
                    FROM member_billing mb
                    JOIN billing_items bi ON mb.billing_item_id = bi.id
                    JOIN users u ON mb.member_id = u.id
                    WHERE mb.id = ?
                ");
                $stmtMB->execute([$mb_id]);
            } else {
                $stmtMB = $pdo->prepare("
                    SELECT mb.*, bi.title, bi.description as billing_desc, bi.amount as billing_amount, bi.type as billing_type, u.name as member_name, u.member_code as member_code
                    FROM member_billing mb
                    JOIN billing_items bi ON mb.billing_item_id = bi.id
                    JOIN users u ON mb.member_id = u.id
                    WHERE mb.id = ? AND u.choir_id = ?
                ");
                $stmtMB->execute([$mb_id, $loggedUser['choir_id']]);
            }
        } else {
            $stmtMB = $pdo->prepare("
                SELECT mb.*, bi.title, bi.description as billing_desc, bi.amount as billing_amount, bi.type as billing_type, u.name as member_name, u.member_code as member_code
                FROM member_billing mb
                JOIN billing_items bi ON mb.billing_item_id = bi.id
                JOIN users u ON mb.member_id = u.id
                WHERE mb.id = ? AND mb.member_id = ?
            ");
            $stmtMB->execute([$mb_id, $loggedUser['id']]);
        }
        $billing = $stmtMB->fetch(PDO::FETCH_ASSOC);
        
        if (!$billing) {
            echo json_encode(['success' => false, 'error' => 'Cobrança não encontrada ou acesso negado.']);
            exit;
        }
        
        // Obter histórico de pagamentos/recibos vinculados
        $stmtHistory = $pdo->prepare("
            SELECT r.id, r.amount, r.filename, r.description, r.status, r.created_at, r.approved_at, u.name as depositor_name, u.member_code as depositor_code
            FROM receipt_billing_items rbi
            JOIN receipts r ON rbi.receipt_id = r.id
            JOIN users u ON r.member_id = u.id
            WHERE rbi.member_billing_id = ?
            ORDER BY r.created_at ASC
        ");
        $stmtHistory->execute([$mb_id]);
        $payments = $stmtHistory->fetchAll(PDO::FETCH_ASSOC);
        
        // Formatar valores e datas
        $billing['formatted_amount'] = format_currency($billing['billing_amount']);
        $billing['formatted_paid'] = format_currency($billing['paid_amount']);
        $billing['formatted_remaining'] = format_currency($billing['billing_amount'] - $billing['paid_amount']);
        $billing['formatted_due_date'] = format_date($billing['due_date']);
        $billing['formatted_created_at'] = format_date(date('Y-m-d', strtotime($billing['created_at'])));
        
        if ($billing['billing_type'] === 'recurring') {
            $billing['title'] = $billing['title'] . ' - ' . date('m/Y', strtotime($billing['due_date']));
        }
        
        $isAdmin = is_admin_user();
        foreach ($payments as &$p) {
            $p['formatted_amount'] = format_currency($p['amount']);
            $p['formatted_created_at'] = date('d/m/Y H:i', strtotime($p['created_at']));
            if (!empty($p['approved_at'])) {
                $p['formatted_approved_at'] = date('d/m/Y H:i', strtotime($p['approved_at']));
            }
            $p['has_receipt_file'] = (bool) preg_match('/\A[a-zA-Z0-9_.-]+\.(?:pdf|png|jpe?g)\z/i', (string) $p['filename'])
                && is_file(__DIR__ . '/uploads/' . $p['filename']);
            $p['can_revert'] = $isAdmin && in_array($p['filename'], ['balance_deduction', 'voucher_deduction', 'manual_record']);
        }
        unset($p);
        
        echo json_encode([
            'success' => true,
            'billing' => $billing,
            'history' => $payments
        ]);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

require_once __DIR__ . '/plan_billing.php';
try {
    generate_plan_invoices($pdo, is_superadmin() ? null : (int)$loggedUser['choir_id']);
} catch (PDOException $e) {
    // O painel continua acessível antes da sincronização da estrutura de assinaturas.
    error_log('Falha ao gerar mensalidades dos planos: ' . $e->getMessage());
}
require_once __DIR__ . '/layout_header.php';

$user = get_logged_user();
$choir_id = $user['choir_id'];

// Consultas específicas para cada perfil de Dashboard
if (is_superadmin()) {
    // Superadmin: contadores globais
    $totalChoirs = $pdo->query("SELECT COUNT(*) FROM choirs")->fetchColumn();
    $totalUsers = $pdo->query("SELECT COUNT(*) FROM users WHERE role != 'membro'")->fetchColumn();
    $totalMembers = $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'membro'")->fetchColumn();
    
    // Lista de últimos corais criados
    $latestChoirs = $pdo->query("SELECT * FROM choirs ORDER BY id DESC LIMIT 5")->fetchAll();
} else {
    // Usuários vinculados a um coral (administrador, financeiro, colaborador, membro)
    // Obter informações do coral
    $stmt = $pdo->prepare("SELECT * FROM choirs WHERE id = ?");
    $stmt->execute([$choir_id]);
    $choir = $stmt->fetch();
    
    if (!$choir) {
        die("Coral não encontrado.");
    }
    
    if (is_admin_user() && (!$isMemberDashboard || $showMemberManagement)) {
        // Administradores do coral (Administrador e Financeiro)
        // Contador de cantores do coral
        $stmtCantores = $pdo->prepare("SELECT COUNT(*) FROM users WHERE choir_id = ? AND role = 'membro'");
        $stmtCantores->execute([$choir_id]);
        $totalMembers = $stmtCantores->fetchColumn();
        
        // Cobranças em aberto (Valor total)
        $stmtCobrancas = $pdo->prepare("SELECT SUM(bi.amount - mb.paid_amount) FROM member_billing mb 
                                        JOIN users u ON mb.member_id = u.id 
                                        JOIN billing_items bi ON mb.billing_item_id = bi.id
                                        WHERE u.choir_id = ? AND mb.status = 'open'");
        $stmtCobrancas->execute([$choir_id]);
        $openBillings = $stmtCobrancas->fetchColumn() ?? 0.00;

        // Valores já pagos nas cobranças do coral, inclusive pagamentos parciais.
        $stmtRecebidas = $pdo->prepare("SELECT SUM(mb.paid_amount) FROM member_billing mb
                                        JOIN users u ON mb.member_id = u.id
                                        WHERE u.choir_id = ?");
        $stmtRecebidas->execute([$choir_id]);
        $receivedBillings = $stmtRecebidas->fetchColumn() ?? 0.00;
        
        // Comprovantes pendentes de validação
        $stmtComprovantes = $pdo->prepare("SELECT COUNT(*) FROM receipts r 
                                            JOIN users u ON r.member_id = u.id 
                                            WHERE u.choir_id = ? AND r.status = 'pending'");
        $stmtComprovantes->execute([$choir_id]);
        $pendingReceipts = $stmtComprovantes->fetchColumn();
        
        // Saldo total dos comprovantes aprovados do coral (Caixa do Coral)
        $stmtCaixa = $pdo->prepare("SELECT SUM(amount) FROM receipts r 
                                    JOIN users u ON r.member_id = u.id 
                                    WHERE u.choir_id = ? AND r.status = 'approved'");
        $stmtCaixa->execute([$choir_id]);
        $totalRevenue = $stmtCaixa->fetchColumn() ?? 0.00;
        
        // Valor total de cobranças vencidas (em atraso)
        $stmtVencidas = $pdo->prepare("SELECT SUM(bi.amount - mb.paid_amount) FROM member_billing mb 
                                       JOIN users u ON mb.member_id = u.id 
                                       JOIN billing_items bi ON mb.billing_item_id = bi.id 
                                       WHERE u.choir_id = ? AND mb.status = 'open' AND mb.due_date < CURRENT_DATE");
        $stmtVencidas->execute([$choir_id]);
        $totalOverdueAmount = $stmtVencidas->fetchColumn() ?? 0.00;
        
        // Últimos comprovantes recebidos
        $stmtLatestReceipts = $pdo->prepare("SELECT r.*, u.name as member_name FROM receipts r 
                                            JOIN users u ON r.member_id = u.id 
                                            WHERE u.choir_id = ? 
                                            ORDER BY r.id DESC LIMIT 5");
        $stmtLatestReceipts->execute([$choir_id]);
        $latestReceipts = $stmtLatestReceipts->fetchAll();
    } elseif ($user['role'] === 'colaborador') {
        // Colaborador do coral
        $stmtCantores = $pdo->prepare("SELECT COUNT(*) FROM users WHERE choir_id = ? AND role = 'membro'");
        $stmtCantores->execute([$choir_id]);
        $totalMembers = $stmtCantores->fetchColumn();
        
        $stmtLatestReceipts = $pdo->prepare("SELECT r.*, u.name as member_name FROM receipts r 
                                            JOIN users u ON r.member_id = u.id 
                                            WHERE u.choir_id = ? 
                                            ORDER BY r.id DESC LIMIT 5");
        $stmtLatestReceipts->execute([$choir_id]);
        $latestReceipts = $stmtLatestReceipts->fetchAll();
    } elseif (!$showMemberManagement) {
        // Membro cantor
        // Saldo disponível na conta do membro
        $memberBalance = $user['balance'];
        
        // Valor total das cobranças em aberto vencidas ou com vencimento para hoje
        $stmtOpenCobrancas = $pdo->prepare("SELECT SUM(bi.amount - mb.paid_amount) as total_open_amount 
                                             FROM member_billing mb 
                                             JOIN billing_items bi ON mb.billing_item_id = bi.id 
                                             WHERE mb.member_id = ? AND mb.status = 'open' AND mb.due_date <= CURRENT_DATE");
        $stmtOpenCobrancas->execute([$user['id']]);
        $billingStats = $stmtOpenCobrancas->fetch();
        $totalOpenAmount = $billingStats['total_open_amount'] ?? 0.00;
        
        // Últimos comprovantes dele
        $stmtMyReceipts = $pdo->prepare("SELECT * FROM receipts WHERE member_id = ? ORDER BY id DESC LIMIT 5");
        $stmtMyReceipts->execute([$user['id']]);
        $myReceipts = $stmtMyReceipts->fetchAll();
        
        // Cobranças em aberto para listagem direta e pagamento rápido
        $stmtMyBillings = $pdo->prepare("SELECT mb.*, bi.title, bi.amount as item_amount, bi.type as billing_type 
                                         FROM member_billing mb 
                                         JOIN billing_items bi ON mb.billing_item_id = bi.id 
                                         WHERE mb.member_id = ? AND mb.status = 'open' 
                                         ORDER BY mb.due_date ASC");
        $stmtMyBillings->execute([$user['id']]);
        $myOpenBillings = $stmtMyBillings->fetchAll();
        
        // Cobranças pagas para histórico
        $stmtMyPaid = $pdo->prepare("SELECT mb.*, bi.title, bi.amount as item_amount, bi.type as billing_type 
                                     FROM member_billing mb 
                                     JOIN billing_items bi ON mb.billing_item_id = bi.id 
                                     WHERE mb.member_id = ? AND mb.status = 'paid' 
                                     ORDER BY mb.paid_at DESC LIMIT 10");
        $stmtMyPaid->execute([$user['id']]);
        $myPaidBillings = $stmtMyPaid->fetchAll();
    }
}
?>

<!-- Saudação Principal -->
<?php if ($user['role'] !== 'membro'): ?>
<div class="mb-6">
    <h1 class="text-2xl md:text-3xl font-extrabold font-outfit text-slate-900 dark:text-white">
        Olá, <?= htmlspecialchars($user['name']) ?>!
    </h1>
    <p class="text-sm text-slate-500 dark:text-slate-400">
        <?php if (is_superadmin()): ?>
            Painel Geral do Administrador do Sistema.
        <?php else: ?>
            Coral: <strong class="text-coral-500 font-bold"><?= htmlspecialchars($choir['name']) ?></strong> (Perfil: <span class="capitalize"><?= $user['role'] ?></span>)
        <?php endif; ?>
    </p>
</div>
<?php endif; ?>

<!-- ==============================================
     1. DASHBOARD DO SUPERADMIN
     ============================================== -->
<?php if (is_superadmin()): ?>
    <!-- Cards de Estatísticas -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-6 mb-8">
        <!-- Card Corais -->
        <div class="bg-white dark:bg-slate-800 rounded-2xl p-5 shadow-sm border border-slate-100 dark:border-slate-700/50 flex items-center justify-between">
            <div>
                <p class="text-xs text-slate-400 font-semibold uppercase tracking-wider">Total de Corais</p>
                <h3 class="text-3xl font-bold font-outfit text-slate-800 dark:text-white mt-1"><?= $totalChoirs ?></h3>
            </div>
            <div class="p-3 bg-coral-500/10 text-coral-500 rounded-xl">
                <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"/></svg>
            </div>
        </div>
        
        <!-- Card Usuários Administrativos -->
        <div class="bg-white dark:bg-slate-800 rounded-2xl p-5 shadow-sm border border-slate-100 dark:border-slate-700/50 flex items-center justify-between">
            <div>
                <p class="text-xs text-slate-400 font-semibold uppercase tracking-wider">Equipe Admin (Corais)</p>
                <h3 class="text-3xl font-bold font-outfit text-slate-800 dark:text-white mt-1"><?= $totalUsers ?></h3>
            </div>
            <div class="p-3 bg-indigo-500/10 text-indigo-500 rounded-xl">
                <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
            </div>
        </div>

        <!-- Card Membros Cantores -->
        <div class="bg-white dark:bg-slate-800 rounded-2xl p-5 shadow-sm border border-slate-100 dark:border-slate-700/50 flex items-center justify-between">
            <div>
                <p class="text-xs text-slate-400 font-semibold uppercase tracking-wider">Cantores Registrados</p>
                <h3 class="text-3xl font-bold font-outfit text-slate-800 dark:text-white mt-1"><?= $totalMembers ?></h3>
            </div>
            <div class="p-3 bg-teal-500/10 text-teal-500 rounded-xl">
                <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
            </div>
        </div>
    </div>

    <!-- Seção de Ações e Listagens -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
        <!-- Atalhos Rápidos -->
        <div class="bg-white dark:bg-slate-800 rounded-2xl p-6 shadow-sm border border-slate-100 dark:border-slate-700/50 md:col-span-1">
            <h2 class="text-base font-bold font-outfit text-slate-800 dark:text-white mb-4">Gerenciamento do Sistema</h2>
            <div class="flex flex-col gap-2">
                <a href="choirs.php?action=new" class="flex items-center gap-3 p-3 rounded-xl bg-slate-50 hover:bg-coral-500 hover:text-white dark:bg-slate-900 dark:hover:bg-coral-600 transition-all font-medium text-sm">
                    <span class="p-1 bg-coral-500 text-white rounded-lg group-hover:bg-white text-xs">+</span>
                    Novo Coral
                </a>
                <a href="smtp-settings.php" class="flex items-center gap-3 p-3 rounded-xl bg-slate-50 hover:bg-indigo-500 hover:text-white dark:bg-slate-900 dark:hover:bg-indigo-600 transition-all font-medium text-sm">
                    <span>⚙️</span>
                    Configurações SMTP
                </a>
                <a href="webbot-settings.php" class="flex items-center gap-3 p-3 rounded-xl bg-slate-50 hover:bg-sky-600 hover:text-white dark:bg-slate-900 dark:hover:bg-sky-600 transition-all font-medium text-sm">
                    <span>🤖</span>
                    Webbot de Suporte por Coral
                </a>
                <a href="backups.php" class="flex items-center gap-3 p-3 rounded-xl bg-slate-50 hover:bg-teal-500 hover:text-white dark:bg-slate-900 dark:hover:bg-teal-600 transition-all font-medium text-sm">
                    <span>📦</span>
                    Gerar e Restaurar Backup
                </a>
                <a href="db-sync.php" class="flex items-center gap-3 p-3 rounded-xl bg-slate-50 hover:bg-purple-500 hover:text-white dark:bg-slate-900 dark:hover:bg-purple-600 transition-all font-medium text-sm">
                    <span>🔄</span>
                    Sincronizar Banco de Dados
                </a>
            </div>
        </div>
        
        <!-- Últimos Corais Cadastrados -->
        <div class="bg-white dark:bg-slate-800 rounded-2xl p-6 shadow-sm border border-slate-100 dark:border-slate-700/50 md:col-span-2">
            <div class="flex justify-between items-center mb-4">
                <h2 class="text-base font-bold font-outfit text-slate-800 dark:text-white">Últimos Corais Criados</h2>
                <a href="choirs.php" class="text-xs text-coral-500 font-semibold hover:underline">Ver Todos</a>
            </div>
            
            <?php if (empty($latestChoirs)): ?>
                <div class="text-center py-8 text-sm text-slate-400">Nenhum coral cadastrado ainda.</div>
            <?php else: ?>
                <div class="overflow-x-auto rounded-xl border border-slate-100 dark:border-slate-700/50">
                    <table class="min-w-full divide-y divide-slate-100 dark:divide-slate-700/50">
                        <thead class="bg-slate-50 dark:bg-slate-900/60">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase">ID</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase">Nome</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase">Cadastrado em</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-700/30">
                            <?php foreach ($latestChoirs as $lc): ?>
                                <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50">
                                    <td class="px-4 py-3 text-sm text-slate-500">#<?= $lc['id'] ?></td>
                                    <td class="px-4 py-3 text-sm font-semibold text-slate-800 dark:text-white"><?= htmlspecialchars($lc['name']) ?></td>
                                    <td class="px-4 py-3 text-sm text-slate-500"><?= format_date($lc['created_at']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

<!-- ==============================================
     2. DASHBOARD DO ADMINISTRADOR / FINANCEIRO / COLABORADOR
     ============================================== -->
<?php elseif ($showMemberManagement && !has_permission('manage_financial')): ?>
    <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold font-outfit text-slate-900 dark:text-white">Funções administrativas</h1>
            <p class="text-sm text-slate-500 dark:text-slate-400">Acesse as funções delegadas a você no coral <?= htmlspecialchars($choir['name']) ?>.</p>
        </div>
        <a href="dashboard.php" class="inline-flex items-center justify-center px-4 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 text-sm font-semibold text-slate-700 dark:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800">← Voltar ao painel de membro</a>
    </div>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        <?php if (has_permission('manage_schedule')): ?>
            <a href="schedule.php" class="block rounded-2xl bg-white dark:bg-slate-800 p-5 border border-slate-100 dark:border-slate-700 hover:border-sky-400 shadow-sm">
                <span class="text-2xl">📅</span><h2 class="mt-3 font-bold text-slate-900 dark:text-white">Administrar agenda</h2><p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Organizar eventos e ensaios.</p>
            </a>
        <?php endif; ?>
        <?php if (has_permission('manage_files')): ?>
            <a href="files.php" class="block rounded-2xl bg-white dark:bg-slate-800 p-5 border border-slate-100 dark:border-slate-700 hover:border-amber-400 shadow-sm">
                <span class="text-2xl">📂</span><h2 class="mt-3 font-bold text-slate-900 dark:text-white">Administrar arquivos</h2><p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Compartilhar materiais com o coral.</p>
            </a>
        <?php endif; ?>
        <?php if (has_permission('manage_users')): ?>
            <a href="members.php" class="block rounded-2xl bg-white dark:bg-slate-800 p-5 border border-slate-100 dark:border-slate-700 hover:border-indigo-400 shadow-sm">
                <span class="text-2xl">🎤</span><h2 class="mt-3 font-bold text-slate-900 dark:text-white">Gerenciar membros</h2><p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Cadastrar e aprovar cantores.</p>
            </a>
            <a href="users.php" class="block rounded-2xl bg-white dark:bg-slate-800 p-5 border border-slate-100 dark:border-slate-700 hover:border-indigo-400 shadow-sm">
                <span class="text-2xl">👥</span><h2 class="mt-3 font-bold text-slate-900 dark:text-white">Gerenciar equipe</h2><p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Administrar usuários do coral.</p>
            </a>
        <?php endif; ?>
        <?php if (has_permission('manage_financial')): ?>
            <a href="billing.php" class="block rounded-2xl bg-white dark:bg-slate-800 p-5 border border-slate-100 dark:border-slate-700 hover:border-emerald-400 shadow-sm">
                <span class="text-2xl">💰</span><h2 class="mt-3 font-bold text-slate-900 dark:text-white">Gerenciar cobranças</h2><p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Criar e acompanhar cobranças.</p>
            </a>
            <a href="payments.php?view=admin" class="block rounded-2xl bg-white dark:bg-slate-800 p-5 border border-slate-100 dark:border-slate-700 hover:border-emerald-400 shadow-sm">
                <span class="text-2xl">🧾</span><h2 class="mt-3 font-bold text-slate-900 dark:text-white">Gerenciar pagamentos</h2><p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Analisar comprovantes do coral.</p>
            </a>
            <a href="financial-reset.php" class="block rounded-2xl bg-white dark:bg-slate-800 p-5 border border-slate-100 dark:border-slate-700 hover:border-rose-400 shadow-sm">
                <span class="text-2xl">⚙️</span><h2 class="mt-3 font-bold text-slate-900 dark:text-white">Reset financeiro</h2><p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Acessar as opções de reinicialização financeira.</p>
            </a>
        <?php endif; ?>
    </div>

<?php elseif (($showMemberManagement && has_permission('manage_financial')) || (!$isMemberDashboard && (is_admin_user() || $user['role'] === 'colaborador'))): ?>
    <?php if ($isMemberDashboard): ?>
    <div class="mb-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold font-outfit text-slate-900 dark:text-white">Painel financeiro</h1>
            <p class="text-sm text-slate-500 dark:text-slate-400">Resumo financeiro do coral <?= htmlspecialchars($choir['name']) ?>.</p>
        </div>
        <a href="dashboard.php" class="inline-flex items-center justify-center px-4 py-2.5 rounded-xl border border-slate-200 dark:border-slate-700 text-sm font-semibold text-slate-700 dark:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800">← Voltar ao painel de membro</a>
    </div>
    <?php endif; ?>
    
    <!-- Cards de Estatísticas -->
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-4 mb-6">
        <!-- Cantores -->
        <div class="bg-white dark:bg-slate-800 rounded-2xl p-4 shadow-sm border border-slate-100 dark:border-slate-700/50">
            <p class="text-[10px] text-slate-400 font-semibold uppercase tracking-wider">Total de Cantores</p>
            <h3 class="text-2xl font-bold font-outfit text-slate-800 dark:text-white mt-1"><?= $totalMembers ?></h3>
        </div>
        
        <?php if (is_admin_user()): ?>
        <!-- Cobranças abertas -->
        <div class="bg-white dark:bg-slate-800 rounded-2xl p-4 shadow-sm border border-slate-100 dark:border-slate-700/50">
            <p class="text-[10px] text-slate-400 font-semibold uppercase tracking-wider">Cobranças em Aberto</p>
            <h3 class="text-2xl font-bold font-outfit text-slate-800 dark:text-white mt-1"><?= format_currency($openBillings) ?></h3>
        </div>

        <div class="bg-white dark:bg-slate-800 rounded-2xl p-4 shadow-sm border border-slate-100 dark:border-slate-700/50">
            <p class="text-[10px] text-slate-400 font-semibold uppercase tracking-wider">Recebido em Cobranças</p>
            <h3 class="text-2xl font-bold font-outfit text-emerald-500 mt-1"><?= format_currency($receivedBillings) ?></h3>
        </div>

        <!-- Comprovantes pendentes -->
        <a href="<?= $isMemberDashboard ? 'payments.php?view=admin' : 'payments.php' ?>" class="bg-white dark:bg-slate-800 rounded-2xl p-4 shadow-sm border border-slate-100 dark:border-slate-700/50 block hover:border-coral-500 transition-colors">
            <p class="text-[10px] text-slate-400 font-semibold uppercase tracking-wider flex items-center gap-1.5">
                Comprovantes Pendentes
                <?php if ($pendingReceipts > 0): ?>
                    <span class="w-2.5 h-2.5 bg-coral-500 rounded-full animate-ping"></span>
                <?php endif; ?>
            </p>
            <h3 class="text-2xl font-bold font-outfit text-slate-800 dark:text-white mt-1 flex items-center gap-2">
                <?= $pendingReceipts ?>
                <?php if ($pendingReceipts > 0): ?>
                    <span class="text-xs text-coral-500 font-normal">Aprovar</span>
                <?php endif; ?>
            </h3>
        </a>

        <!-- Caixa do Coral -->
        <div class="bg-white dark:bg-slate-800 rounded-2xl p-4 shadow-sm border border-slate-100 dark:border-slate-700/50">
            <p class="text-[10px] text-slate-400 font-semibold uppercase tracking-wider">Caixa Total (Aprovado)</p>
            <h3 class="text-2xl font-bold font-outfit text-emerald-500 mt-1"><?= format_currency($totalRevenue) ?></h3>
        </div>

        <!-- Cobranças Vencidas -->
        <a href="billing.php?tab=singers&view_type=all&status_filter=overdue"
           class="bg-white dark:bg-slate-800 rounded-2xl p-4 shadow-sm border border-slate-100 dark:border-slate-700/50 block hover:border-rose-500 transition-colors">
            <p class="text-[10px] text-slate-400 font-semibold uppercase tracking-wider">Total em Atraso (Vencido)</p>
            <h3 class="text-2xl font-bold font-outfit text-rose-500 mt-1"><?= format_currency($totalOverdueAmount) ?></h3>
        </a>
        <?php endif; ?>
    </div>

    <!-- Ações Rápidas de Admin -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
        <div class="bg-white dark:bg-slate-800 rounded-2xl p-6 shadow-sm border border-slate-100 dark:border-slate-700/50">
            <h2 class="text-base font-bold font-outfit text-slate-800 dark:text-white mb-4">Ações Rápidas</h2>
            <div class="flex flex-col gap-2">
                <?php if (has_permission('manage_users') || $user['role'] === 'administrador'): ?>
                    <a href="users.php" class="flex items-center gap-3 p-3 rounded-xl bg-slate-50 hover:bg-coral-500 hover:text-white dark:bg-slate-900 dark:hover:bg-coral-600 transition-all font-medium text-sm">
                        <span>👥</span> Gerenciar Equipe (Users)
                    </a>
                <?php endif; ?>
                
                <?php if (has_permission('manage_users')): ?>
                    <a href="members.php" class="flex items-center gap-3 p-3 rounded-xl bg-slate-50 hover:bg-indigo-500 hover:text-white dark:bg-slate-900 dark:hover:bg-indigo-600 transition-all font-medium text-sm">
                        <span>🎤</span> Gerenciar Cantores (Membros)
                    </a>
                <?php endif; ?>

                <?php if ($user['role'] === 'administrador'): ?>
                    <a href="whatsapp-settings.php" class="flex items-center gap-3 p-3 rounded-xl bg-slate-50 hover:bg-green-600 hover:text-white dark:bg-slate-900 dark:hover:bg-green-600 transition-all font-medium text-sm">
                        <span>💬</span> Configurar WhatsApp do Coral
                    </a>
                    <a href="webbot-settings.php" class="flex items-center gap-3 p-3 rounded-xl bg-slate-50 hover:bg-sky-600 hover:text-white dark:bg-slate-900 dark:hover:bg-sky-600 transition-all font-medium text-sm">
                        <span>🤖</span> Configurar Webbot de Suporte
                    </a>
                <?php endif; ?>

                <?php if (has_permission('manage_schedule')): ?>
                    <a href="schedule.php" class="flex items-center gap-3 p-3 rounded-xl bg-slate-50 hover:bg-sky-500 hover:text-white dark:bg-slate-900 dark:hover:bg-sky-600 transition-all font-medium text-sm">
                        <span>📅</span> Administrar Agenda / Eventos
                    </a>
                <?php endif; ?>

                <?php if (has_permission('manage_files')): ?>
                    <a href="files.php" class="flex items-center gap-3 p-3 rounded-xl bg-slate-50 hover:bg-amber-500 hover:text-white dark:bg-slate-900 dark:hover:bg-amber-600 transition-all font-medium text-sm">
                        <span>📁</span> Administrar Arquivos e Partituras
                    </a>
                <?php endif; ?>
                
                <?php if (has_permission('manage_financial')): ?>
                    <a href="billing.php" class="flex items-center gap-3 p-3 rounded-xl bg-slate-50 hover:bg-teal-500 hover:text-white dark:bg-slate-900 dark:hover:bg-teal-600 transition-all font-medium text-sm">
                        <span>💰</span> Criar Itens de Cobrança
                    </a>
                    <a href="<?= $isMemberDashboard ? 'payments.php?view=admin' : 'payments.php' ?>" class="flex items-center gap-3 p-3 rounded-xl bg-slate-50 hover:bg-purple-500 hover:text-white dark:bg-slate-900 dark:hover:bg-purple-600 transition-all font-medium text-sm">
                        <span>🧾</span> Comprovantes de Pagamento
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Últimos Comprovantes Enviados (Para Coral) -->
        <div class="bg-white dark:bg-slate-800 rounded-2xl p-6 shadow-sm border border-slate-100 dark:border-slate-700/50 md:col-span-2">
            <div class="flex justify-between items-center mb-4">
                <h2 class="text-base font-bold font-outfit text-slate-800 dark:text-white">Últimos Encomendados / Comprovantes</h2>
                <a href="<?= $isMemberDashboard ? 'payments.php?view=admin' : 'payments.php' ?>" class="text-xs text-coral-500 font-semibold hover:underline">Ver Todos</a>
            </div>
            
            <?php if (empty($latestReceipts)): ?>
                <div class="text-center py-8 text-sm text-slate-400">Nenhum comprovante enviado ainda para este coral.</div>
            <?php else: ?>
                <div class="overflow-x-auto rounded-xl border border-slate-100 dark:border-slate-700/50">
                    <table class="min-w-full divide-y divide-slate-100 dark:divide-slate-700/50">
                        <thead class="bg-slate-50 dark:bg-slate-900/60">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase">Membro</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase">Valor</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase">Data</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-700/30">
                            <?php foreach ($latestReceipts as $rec): ?>
                                <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50">
                                    <td class="px-4 py-3 text-sm font-semibold text-slate-800 dark:text-white"><?= htmlspecialchars($rec['member_name']) ?></td>
                                    <td class="px-4 py-3 text-sm font-bold text-slate-800 dark:text-white"><?= format_currency($rec['amount']) ?></td>
                                    <td class="px-4 py-3 text-sm text-slate-500"><?= format_date($rec['created_at']) ?></td>
                                    <td class="px-4 py-3 text-xs">
                                        <span class="px-2.5 py-0.5 rounded-full font-semibold <?= $rec['status'] === 'approved' ? 'bg-green-100 text-green-800 dark:bg-green-900/20 dark:text-green-300' : ($rec['status'] === 'rejected' ? 'bg-red-100 text-red-800 dark:bg-red-900/20 dark:text-red-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/20 dark:text-amber-300') ?>">
                                            <?= $rec['status'] === 'approved' ? 'Aprovado' : ($rec['status'] === 'rejected' ? 'Rejeitado' : 'Pendente') ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

<!-- ==============================================
     3. DASHBOARD DO CANTOR / MEMBRO
     ============================================== -->
<?php else: ?>
    <?php
        $firstName = explode(' ', trim($user['name']))[0];
        $openCount = count($myOpenBillings);
        $topOpenBillings = array_slice($myOpenBillings, 0, 3);
        $today = date('Y-m-d');
        $overdueCount = 0;
        foreach ($myOpenBillings as $b) {
            if ($b['status'] === 'open' && $b['due_date'] < $today) {
                $overdueCount++;
            }
        }
        $metroTiles = [
            ['href' => 'payments.php?tab=pagar',      'icon' => '💳', 'title' => 'Pagar',      'subtitle' => 'Pagar ou enviar comprovantes', 'bg' => 'from-coral-500 to-rose-600',     'id' => 'tile-pagar'],
            ['href' => 'payments.php?tab=financeiro', 'icon' => '📊', 'title' => 'Financeiro', 'subtitle' => 'Cobranças e comprovantes',     'bg' => 'from-emerald-500 to-teal-600',   'id' => 'tile-financeiro', 'badge' => $overdueCount],
            ['href' => 'schedule.php', 'icon' => '📅', 'title' => 'Agenda',     'subtitle' => 'Agenda de eventos',            'bg' => 'from-sky-500 to-blue-600',       'id' => 'tile-agenda'],
            ['href' => 'files.php',    'icon' => '📂', 'title' => 'Arquivos',   'subtitle' => 'Download de arquivos',         'bg' => 'from-amber-500 to-orange-600',   'id' => 'tile-arquivos'],
            ['href' => 'profile.php',  'icon' => '👤', 'title' => 'Perfil',     'subtitle' => 'Meus dados',                   'bg' => 'from-violet-500 to-purple-600',  'id' => 'tile-perfil'],
            ['href' => 'help.php',     'icon' => '❓', 'title' => 'Ajuda',      'subtitle' => 'Dúvidas frequentes',           'bg' => 'from-slate-600 to-slate-800',    'id' => 'tile-ajuda'],
        ];
        if ($memberHasManagementAccess) {
            $metroTiles[] = ['href' => 'dashboard.php?view=admin', 'icon' => '⚙️', 'title' => 'Administração', 'subtitle' => 'Suas funções administrativas', 'bg' => 'from-indigo-600 to-slate-800', 'id' => 'tile-administracao'];
        }
        $metroTiles = array_values(array_filter($metroTiles, function ($tile) use ($choir_id) {
            if ($tile['id'] === 'tile-agenda') return choir_has_plan_feature($choir_id, 'schedule');
            if ($tile['id'] === 'tile-arquivos') return choir_has_plan_feature($choir_id, 'files');
            return true;
        }));
    ?>

    <!-- Saudação compacta -->
    <div class="mb-4">
        <h1 class="text-xl md:text-2xl font-extrabold font-outfit text-slate-900 dark:text-white">Olá, <?= htmlspecialchars($firstName) ?>! 👋</h1>
        <p class="text-sm text-slate-500 dark:text-slate-400"><?= htmlspecialchars($choir['name']) ?></p>
    </div>

    <!-- Faixa discreta de total a pagar -->
    <?php if ($totalOpenAmount > 0): ?>
        <a href="payments.php?tab=financeiro" class="flex items-center justify-between gap-3 mb-5 px-4 py-3 rounded-xl bg-rose-50 dark:bg-rose-950/30 border border-rose-100 dark:border-rose-900/50 text-sm">
            <span class="text-rose-700 dark:text-rose-300">Você tem <strong><?= format_currency($totalOpenAmount) ?></strong> a pagar</span>
            <span class="font-semibold text-rose-600 dark:text-rose-400 whitespace-nowrap">Ver ›</span>
        </a>
    <?php else: ?>
        <div class="mb-5 px-4 py-3 rounded-xl bg-emerald-50 dark:bg-emerald-950/30 border border-emerald-100 dark:border-emerald-900/50 text-sm text-emerald-700 dark:text-emerald-300">
            ✅ Tudo em dia! Nenhum valor vencido.
        </div>
    <?php endif; ?>

    <!-- Botão Fino Pix Coral (ocupa as 2 colunas no mobile) -->
    <div class="mb-3">
        <button type="button" id="btn-copy-pix-coral" onclick="copyPixCoral('83853259000102')"
                class="w-full group px-4 py-2 rounded-xl border border-coral-200 dark:border-coral-800/60 bg-gradient-to-r from-coral-50/90 via-rose-50/70 to-coral-50/90 dark:from-coral-950/40 dark:via-rose-950/20 dark:to-coral-950/40 hover:from-coral-100 hover:to-rose-100 dark:hover:from-coral-900/40 dark:hover:to-rose-900/40 shadow-xs hover:shadow-sm transition-all flex flex-col items-center justify-center cursor-pointer select-none">
            <div class="flex items-center justify-center gap-2 text-slate-800 dark:text-slate-100 font-bold text-xs sm:text-sm">
                <span class="text-coral-500 font-extrabold text-sm sm:text-base">❖</span>
                <span id="pix-coral-text">Pix Coral: <strong class="font-mono tracking-wide text-coral-600 dark:text-coral-400">83853259000102</strong></span>
                <svg id="pix-copy-icon" class="w-3.5 h-3.5 text-slate-400 group-hover:text-coral-500 transition-colors" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/>
                </svg>
            </div>
            <span id="pix-coral-help" class="text-[10px] text-slate-400 dark:text-slate-400/80 group-hover:text-coral-600 dark:group-hover:text-coral-300 font-medium transition-colors">
                clique para copiar
            </span>
        </button>
    </div>

    <!-- Botões grandes estilo Metro -->
    <nav aria-label="Menu principal" class="grid grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4 mb-8">
        <?php foreach ($metroTiles as $t): ?>
            <a href="<?= $t['href'] ?>" id="<?= $t['id'] ?>"
               class="metro-tile relative flex flex-col justify-between min-h-[128px] p-4 rounded-2xl text-white bg-gradient-to-br <?= $t['bg'] ?> shadow-md focus:outline-none focus:ring-4 focus:ring-offset-2 focus:ring-slate-400">
                <span class="text-4xl leading-none" aria-hidden="true"><?= $t['icon'] ?></span>
                <span>
                    <span class="block text-lg font-extrabold font-outfit leading-tight"><?= $t['title'] ?></span>
                    <span class="block text-xs text-white/90 leading-snug mt-0.5"><?= $t['subtitle'] ?></span>
                </span>
                <?php if (!empty($t['badge'])): ?>
                    <span class="absolute top-3 right-3 min-w-[26px] h-[26px] px-2 rounded-full bg-white text-rose-600 text-sm font-bold flex items-center justify-center shadow" title="Pagamentos vencidos"><?= $t['badge'] ?></span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <!-- Próximas cobranças (máx. 3) -->
    <section class="bg-white dark:bg-slate-800 rounded-2xl p-4 sm:p-6 shadow-sm border border-slate-100 dark:border-slate-700/50 mb-6">
        <div class="flex items-center justify-between mb-3">
            <h2 class="text-base font-bold font-outfit text-slate-800 dark:text-white">Próximas cobranças</h2>
            <?php if ($memberBalance > 0 && !empty($myOpenBillings)): ?>
                <button onclick="document.getElementById('modal-pay-balance').classList.remove('hidden')"
                        class="px-3 py-2 rounded-lg bg-emerald-500 hover:bg-emerald-600 text-white text-xs font-semibold">
                    💰 Pagar com saldo
                </button>
            <?php endif; ?>
        </div>

        <?php if (empty($topOpenBillings)): ?>
            <p class="text-center py-6 text-sm text-slate-400">Parabéns! Nenhuma cobrança em aberto. 🎉</p>
        <?php else: ?>
            <ul class="space-y-2.5">
                <?php foreach ($topOpenBillings as $mb):
                    $display_title = $mb['title'];
                    if (($mb['billing_type'] ?? '') === 'recurring') {
                        $display_title .= ' - ' . date('m/Y', strtotime($mb['due_date']));
                    }
                    $isOverdue = strtotime($mb['due_date']) < strtotime(date('Y-m-d'));
                    $isPending = $mb['status'] === 'pending_approval';
                ?>
                    <li>
                        <button type="button" onclick="openHistoryModal(<?= $mb['id'] ?>)"
                                class="w-full text-left flex items-center justify-between gap-3 p-3.5 rounded-xl border border-slate-100 dark:border-slate-700/60 bg-slate-50/60 dark:bg-slate-900/30 hover:bg-slate-100 dark:hover:bg-slate-900/60 transition-colors">
                            <span class="min-w-0">
                                <span class="block font-semibold text-slate-800 dark:text-white text-[15px] truncate"><?= htmlspecialchars($display_title) ?></span>
                                <span class="block text-xs mt-0.5 <?= $isOverdue ? 'text-rose-600 dark:text-rose-400 font-semibold' : 'text-slate-500 dark:text-slate-400' ?>">
                                    <?= $isOverdue ? 'Venceu em ' : 'Vence em ' ?><?= format_date($mb['due_date']) ?>
                                    <?php if ($isPending): ?> · <span class="text-amber-600 dark:text-amber-400">Em análise</span><?php endif; ?>
                                </span>
                            </span>
                            <span class="text-base font-bold text-slate-900 dark:text-white whitespace-nowrap"><?= format_currency($mb['item_amount'] - $mb['paid_amount']) ?></span>
                        </button>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <a href="payments.php?tab=financeiro" id="link-ver-todas-cobrancas"
           class="mt-4 flex items-center justify-center gap-2 w-full min-h-[48px] rounded-xl border-2 border-coral-500 text-coral-600 dark:text-coral-400 font-semibold text-sm hover:bg-coral-50 dark:hover:bg-coral-950/30 transition-colors">
            Ver todas as cobranças<?= $openCount > 3 ? ' (' . $openCount . ')' : '' ?> ›
        </a>
    </section>

    <!-- Modal para Pagar usando Saldo -->
    <?php if ($memberBalance > 0 && !empty($myOpenBillings)): ?>
        <div id="modal-pay-balance" class="fixed inset-0 z-50 overflow-y-auto hidden">
            <div class="flex items-center justify-center min-h-screen px-4 pt-4 pb-20 text-center sm:block sm:p-0">
                <div class="fixed inset-0 transition-opacity bg-slate-900/80 backdrop-blur-sm" onclick="document.getElementById('modal-pay-balance').classList.add('hidden')"></div>
                <span class="hidden sm:inline-block sm:align-middle sm:h-screen">&#8203;</span>
                
                <div class="inline-block align-bottom bg-white dark:bg-slate-800 rounded-2xl text-left overflow-hidden shadow-xl transform transition-all sm:my-8 sm:align-middle sm:max-w-md sm:w-full border border-slate-100 dark:border-slate-700/50 p-6">
                    <h3 class="text-lg font-bold font-outfit text-slate-900 dark:text-white mb-2">Pagar com Saldo</h3>
                    <p class="text-xs text-slate-500 dark:text-slate-400 mb-4">
                        Seu saldo atual é de <strong class="text-emerald-500"><?= format_currency($memberBalance) ?></strong>. 
                        Escolha uma cobrança abaixo para efetuar o abatimento usando esse saldo.
                    </p>
                    
                    <form action="payments.php" method="POST" class="space-y-4">
                        <input type="hidden" name="action" value="pay_with_balance">
                        <div>
                            <label for="member_billing_id" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Selecione o Item de Cobrança</label>
                            <select name="member_billing_id" id="member_billing_id" required
                                    class="w-full px-3 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                                <option value="">Selecione...</option>
                                <?php foreach ($myOpenBillings as $mb): 
                                    if ($mb['status'] === 'open'): 
                                        $display_title = $mb['title'];
                                        if (($mb['billing_type'] ?? '') === 'recurring') {
                                            $display_title .= ' - ' . date('m/Y', strtotime($mb['due_date']));
                                        }
                                    ?>
                                        <option value="<?= $mb['id'] ?>">
                                            <?= htmlspecialchars($display_title) ?> (Resta: <?= format_currency($mb['item_amount'] - $mb['paid_amount']) ?>)
                                        </option>
                                    <?php endif; 
                                endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="flex justify-end gap-2 pt-4">
                            <button type="button" onclick="document.getElementById('modal-pay-balance').classList.add('hidden')"
                                    class="px-4 py-2 text-xs font-semibold rounded-lg bg-slate-100 hover:bg-slate-200 dark:bg-slate-700 dark:hover:bg-slate-600 text-slate-700 dark:text-white transition-colors">
                                Cancelar
                            </button>
                            <button type="submit"
                                    class="px-4 py-2 text-xs font-semibold rounded-lg bg-emerald-500 hover:bg-emerald-600 text-white transition-colors">
                                Confirmar Pagamento
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>

<?php endif; ?>

<!-- Modal de Histórico de Cobrança (Fancy Timeline Style) -->
<div id="modal-billing-history" class="fixed inset-0 z-50 overflow-y-auto hidden">
    <div class="flex items-center justify-center min-h-screen px-4 pt-4 pb-20 text-center sm:block sm:p-0">
        <!-- Backdrop Blur -->
        <div class="fixed inset-0 transition-opacity bg-slate-900/60 backdrop-blur-sm" onclick="closeHistoryModal()"></div>
        <span class="hidden sm:inline-block sm:align-middle sm:h-screen">&#8203;</span>
        
        <!-- Modal Card -->
        <div class="inline-block align-middle bg-white dark:bg-slate-800 rounded-2xl text-left overflow-hidden shadow-xl transform transition-all sm:my-8 sm:align-middle sm:max-w-lg sm:w-full border border-slate-100 dark:border-slate-700/50 p-6 md:p-8 relative">
            
            <!-- Botão Fechar -->
            <button onclick="closeHistoryModal()" class="absolute top-4 right-4 text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 focus:outline-none">
                <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
            
            <!-- Header do Modal -->
            <div class="mb-6">
                <div class="flex items-center justify-between gap-4">
                    <h3 class="text-lg font-bold font-outfit text-slate-900 dark:text-white" id="history-title">...</h3>
                    <span id="history-badge" class="px-2.5 py-0.5 rounded-full text-xs font-semibold">...</span>
                </div>
                <p class="text-xs text-slate-400 dark:text-slate-500 mt-1" id="history-description">...</p>
            </div>
            
            <!-- Tabela Resumo Financeiro da Cobrança -->
            <div class="bg-slate-50 dark:bg-slate-900/60 p-4 rounded-xl border border-slate-100 dark:border-slate-800 text-xs mb-6 grid grid-cols-3 gap-2 text-center">
                <div>
                    <span class="text-slate-400 block mb-0.5">Valor Original</span>
                    <span class="font-bold text-slate-800 dark:text-white text-sm" id="history-amount">R$ 0,00</span>
                </div>
                <div>
                    <span class="text-slate-400 block mb-0.5">Total Pago</span>
                    <span class="font-bold text-emerald-600 dark:text-emerald-400 text-sm" id="history-paid">R$ 0,00</span>
                </div>
                <div>
                    <span class="text-slate-400 block mb-0.5">Saldo Restante</span>
                    <span class="font-bold text-rose-500 dark:text-rose-400 text-sm" id="history-remaining">R$ 0,00</span>
                </div>
            </div>
            
            <!-- Timeline de Eventos -->
            <div class="space-y-4">
                <h4 class="text-xs font-bold text-slate-500 dark:text-slate-400 uppercase tracking-wider mb-3">Histórico e Linha do Tempo</h4>
                
                <div class="relative border-l border-slate-200 dark:border-slate-700 ml-3.5 space-y-6" id="history-timeline-container">
                    <!-- Gerado Dinamicamente -->
                </div>
            </div>
            
            <!-- Botão de Fechar -->
            <div class="flex justify-end pt-6 mt-4 border-t border-slate-100 dark:border-slate-700/50">
                <button type="button" onclick="closeHistoryModal()"
                        class="px-4 py-2 rounded-lg bg-slate-100 hover:bg-slate-200 dark:bg-slate-700 dark:hover:bg-slate-600 text-slate-700 dark:text-white font-semibold text-xs transition-colors">
                    Fechar
                </button>
            </div>
        </div>
    </div>
</div>

<script>
function openHistoryModal(billingId) {
    // Exibir loading ou limpar container
    const container = document.getElementById('history-timeline-container');
    container.innerHTML = `
        <div class="flex items-center justify-center py-4">
            <span class="text-xs text-slate-400">Carregando histórico...</span>
        </div>
    `;
    
    document.getElementById('modal-billing-history').classList.remove('hidden');
    
    // Fetch AJAX
    fetch('dashboard.php?ajax_action=get_billing_history&billing_id=' + billingId)
        .then(res => res.json())
        .then(data => {
            if (!data.success) {
                alert(data.error || 'Erro ao carregar histórico.');
                closeHistoryModal();
                return;
            }
            
            // Preencher detalhes
            document.getElementById('history-title').innerText = data.billing.title;
            document.getElementById('history-description').innerText = data.billing.billing_desc || 'Sem descrição adicional.';
            document.getElementById('history-amount').innerText = data.billing.formatted_amount;
            document.getElementById('history-paid').innerText = data.billing.formatted_paid;
            document.getElementById('history-remaining').innerText = data.billing.formatted_remaining;
            
            // Badge Status
            const badge = document.getElementById('history-badge');
            badge.className = "px-2.5 py-0.5 rounded-full text-xs font-semibold ";
            if (data.billing.status === 'paid') {
                badge.innerText = 'Pago';
                badge.classList.add('bg-green-100', 'text-green-800', 'dark:bg-green-900/20', 'dark:text-green-300');
            } else if (data.billing.status === 'pending_approval') {
                badge.innerText = 'Aguardando Aprovação';
                badge.classList.add('bg-amber-100', 'text-amber-800', 'dark:bg-amber-900/20', 'dark:text-amber-300');
            } else {
                badge.innerText = 'Em Aberto';
                badge.classList.add('bg-red-100', 'text-red-800', 'dark:bg-red-900/20', 'dark:text-red-300');
            }
            
            // Montar Timeline
            let timelineHtml = '';
            
            // Evento 1: Criação da cobrança
            timelineHtml += createTimelineItem(
                '🆕',
                'Cobrança Gerada',
                `A cobrança foi atribuída ao cantor em ${data.billing.formatted_created_at} com vencimento original definido para <strong>${data.billing.formatted_due_date}</strong>.`,
                data.billing.formatted_created_at
            );
            
            // Eventos de pagamento
            if (data.history && data.history.length > 0) {
                data.history.forEach(p => {
                    let icon = '💵';
                    let title = 'Envio de Comprovante';
                    let desc = '';
                    const receiptNumber = String(p.id).padStart(6, '0');
                    
                    if (p.filename === 'balance_deduction') {
                        icon = '🔄';
                        title = 'Baixa Manual com Saldo';
                        desc = `Abatimento de <strong>${p.formatted_amount}</strong> debitado do saldo da conta do cantor. Realizado por administrador/financeiro.`;
                    } else if (p.filename === 'manual_record') {
                        icon = '📝';
                        title = 'Registro / Baixa Manual';
                        const obsMatch = p.description ? p.description.match(/Observação: (.+)$/) : null;
                        const obsText = obsMatch ? ` Observação: <em>"${obsMatch[1]}"</em>` : '';
                        desc = `Baixa de <strong>${p.formatted_amount}</strong> registrada manualmente por administrador/financeiro (transporte de dados / sem exigência de saldo).${obsText}`;
                    } else if (p.filename === 'voucher_deduction') {
                        icon = '🎫';
                        title = 'Pagamento via Voucher / Cortesia';
                        const obsMatch = p.description ? p.description.match(/Observação: (.+)$/) : null;
                        const obsText = obsMatch ? ` Observação: <em>"${obsMatch[1]}"</em>` : '';
                        desc = `Abatimento de <strong>${p.formatted_amount}</strong> registrado como cortesia/voucher por administrador/financeiro.${obsText}`;
                    } else {
                        const depName = p.depositor_name ? (p.depositor_code ? `${p.depositor_name} (${p.depositor_code})` : p.depositor_name) : 'Cantor';
                        if (p.status === 'approved') {
                            icon = '✅';
                            title = 'Pagamento Confirmado';
                            desc = `Comprovante #${receiptNumber} enviado por <strong>${depName}</strong> no valor total de <strong>${p.formatted_amount}</strong> aprovado e homologado pelo administrador.`;
                            if (p.formatted_approved_at) {
                                desc += ` (Aprovado em ${p.formatted_approved_at})`;
                            }
                        } else if (p.status === 'rejected') {
                            icon = '❌';
                            title = 'Comprovante Rejeitado';
                            desc = `Comprovante #${receiptNumber} enviado por <strong>${depName}</strong> no valor total de <strong>${p.formatted_amount}</strong> rejeitado pelo administrador.`;
                            if (p.description) {
                                desc += ` Motivo: <em>"${p.description}"</em>`;
                            }
                        } else {
                            icon = '⏳';
                            title = 'Aguardando Validação';
                            desc = `Comprovante #${receiptNumber} enviado por <strong>${depName}</strong> no valor total de <strong>${p.formatted_amount}</strong> aguardando verificação do administrador.`;
                        }
                    }
                    
                    const receiptLinkHtml = p.has_receipt_file ? `
                        <a href="receipt-file.php?id=${encodeURIComponent(p.id)}" target="_blank" rel="noopener"
                           class="inline-flex mt-2 px-2.5 py-1 text-[11px] font-semibold text-coral-600 dark:text-coral-400 border border-coral-200 dark:border-coral-800 rounded-lg hover:bg-coral-50 dark:hover:bg-coral-950/30">
                            📄 Ver comprovante #${receiptNumber}
                        </a>
                    ` : '';
                    const actionHtml = receiptLinkHtml + (p.can_revert ? `
                        <div class="mt-2 text-right">
                            <form action="billing.php" method="POST" class="inline" onsubmit="return confirm('Deseja realmente desfazer esta baixa manual? O valor de ${p.formatted_amount} será estornado.');">
                                <input type="hidden" name="action" value="revert_manual_payment">
                                <input type="hidden" name="receipt_id" value="${p.id}">
                                <button type="submit" class="px-2.5 py-1 text-[11px] font-semibold text-rose-600 hover:text-rose-700 bg-rose-50 hover:bg-rose-100 dark:bg-rose-950/40 dark:hover:bg-rose-900/60 dark:text-rose-300 rounded-lg border border-rose-200 dark:border-rose-800 transition-colors inline-flex items-center gap-1">
                                    <span>↩️</span> Desfazer Baixa
                                </button>
                            </form>
                        </div>
                    ` : '');
                    
                    timelineHtml += createTimelineItem(icon, title, desc, p.formatted_created_at, actionHtml);
                });
            }
            
            // Evento Final: Quitação se estiver pago
            if (data.billing.status === 'paid') {
                const paidDate = data.billing.paid_at ? formatDateString(data.billing.paid_at) : '';
                timelineHtml += createTimelineItem(
                    '🎉',
                    'Cobrança Quitada',
                    `A cobrança foi totalmente baixada e regularizada.`,
                    paidDate
                );
            }
            
            container.innerHTML = timelineHtml;
        })
        .catch(err => {
            console.error(err);
            container.innerHTML = `
                <div class="flex flex-col items-center justify-center py-4 text-rose-500 font-semibold text-xs">
                    ⚠️ Erro ao carregar o histórico de cobrança.
                </div>
            `;
        });
}

function closeHistoryModal() {
    document.getElementById('modal-billing-history').classList.add('hidden');
}

function createTimelineItem(icon, title, desc, dateStr, actionHtml = '') {
    return `
        <div class="relative pl-7 pb-2">
            <!-- Ponto marcador -->
            <span class="absolute left-[-16px] top-0 bg-white dark:bg-slate-800 border-2 border-slate-200 dark:border-slate-700 w-8 h-8 rounded-full flex items-center justify-center text-sm shadow-sm">
                ${icon}
            </span>
            <!-- Conteúdo -->
            <div class="bg-slate-50 dark:bg-slate-900/40 p-3 rounded-xl border border-slate-100 dark:border-slate-800/80 text-xs">
                <div class="flex justify-between items-center mb-1">
                    <span class="font-bold text-slate-800 dark:text-white">${title}</span>
                    <span class="text-[10px] text-slate-400">${dateStr}</span>
                </div>
                <p class="text-slate-600 dark:text-slate-400 font-normal leading-relaxed">${desc}</p>
                ${actionHtml}
            </div>
        </div>
    `;
}

function formatDateString(dateStr) {
    if (!dateStr) return '';
    try {
        const parts = dateStr.split(' ');
        const dateParts = parts[0].split('-');
        const timeParts = parts[1] ? parts[1].split(':') : null;
        let formatted = `${dateParts[2]}/${dateParts[1]}/${dateParts[0]}`;
        if (timeParts) {
            formatted += ` ${timeParts[0]}:${timeParts[1]}`;
        }
        return formatted;
    } catch(e) {
        return dateStr;
    }
}

function copyPixCoral(pixKey) {
    if (!pixKey) pixKey = '83853259000102';
    const helpEl = document.getElementById('pix-coral-help');
    
    const setFeedback = (msg, success = true) => {
        if (!helpEl) return;
        helpEl.textContent = msg;
        if (success) {
            helpEl.classList.remove('text-slate-400');
            helpEl.classList.add('text-emerald-600', 'dark:text-emerald-400', 'font-bold');
        }
        setTimeout(() => {
            helpEl.textContent = 'clique para copiar';
            helpEl.classList.remove('text-emerald-600', 'dark:text-emerald-400', 'font-bold');
            helpEl.classList.add('text-slate-400');
        }, 2500);
    };

    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(pixKey).then(() => {
            setFeedback('✓ Chave copiada com sucesso!');
        }).catch(() => {
            fallbackCopy(pixKey);
        });
    } else {
        fallbackCopy(pixKey);
    }

    function fallbackCopy(text) {
        try {
            const tempInput = document.createElement('textarea');
            tempInput.value = text;
            tempInput.style.position = 'fixed';
            tempInput.style.opacity = '0';
            document.body.appendChild(tempInput);
            tempInput.focus();
            tempInput.select();
            const successful = document.execCommand('copy');
            document.body.removeChild(tempInput);
            if (successful) {
                setFeedback('✓ Chave copiada com sucesso!');
            } else {
                setFeedback('Selecione e copie manualmente: ' + text, false);
            }
        } catch (err) {
            prompt('Copie a chave Pix:', text);
        }
    }
}
</script>

<?php
require_once __DIR__ . '/layout_footer.php';
?>
