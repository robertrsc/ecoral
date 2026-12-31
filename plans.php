<?php
require_once __DIR__ . '/config.php';
require_role('superadmin');
require_once __DIR__ . '/plan_billing.php';

if (empty($_SESSION['plans_csrf'])) {
    $_SESSION['plans_csrf'] = bin2hex(random_bytes(16));
}

$error = null;
$action = $_GET['action'] ?? 'list';
$editId = max(0, (int)($_GET['id'] ?? 0));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['plans_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'Sessão expirada. Atualize a página e tente novamente.';
    } elseif (($_POST['action'] ?? '') === 'delete') {
        $deleteId = (int)($_POST['id'] ?? 0);
        try {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM choirs WHERE plan_id = ?');
            $stmt->execute([$deleteId]);
            if ($stmt->fetchColumn() > 0) {
                $error = 'Este plano está vinculado a um coral. Altere o plano do coral antes de excluí-lo.';
            } else {
                $stmt = $pdo->prepare('DELETE FROM plans WHERE id = ?');
                $stmt->execute([$deleteId]);
                set_flash_message('success', 'Plano excluído.');
                header('Location: plans.php');
                exit;
            }
        } catch (PDOException $e) {
            $error = 'Não foi possível excluir o plano. Verifique a sincronização do banco.';
        }
    } elseif (($_POST['action'] ?? '') === 'save') {
        $name = trim($_POST['name'] ?? '');
        $maxMembers = filter_var($_POST['max_members'] ?? null, FILTER_VALIDATE_INT);
        $priceInput = trim((string)($_POST['monthly_price'] ?? ''));
        if (preg_match('/^\d{1,3}(?:\.\d{3})+,\d{2}$/', $priceInput)) {
            $priceInput = str_replace('.', '', $priceInput);
        }
        $priceInput = str_replace(',', '.', $priceInput);
        $monthlyPrice = preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $priceInput) ? (float)$priceInput : 0;
        $hasSchedule = isset($_POST['has_schedule']) ? 1 : 0;
        $hasFiles = isset($_POST['has_files']) ? 1 : 0;
        $id = max(0, (int)($_POST['id'] ?? 0));
        if ($name === '' || mb_strlen($name) > 100 || $maxMembers === false || $maxMembers === null || $maxMembers < 1 || $maxMembers > 2147483647 || $monthlyPrice < 0.01) {
            $error = 'Informe um nome de até 100 caracteres, limite de pelo menos 1 membro e mensalidade maior que zero.';
        } else {
            try {
                $pdo->beginTransaction();
                if ($id > 0) {
                    // Preserve o preço das mensalidades já devidas antes de alterar o plano.
                    generate_plan_invoices($pdo);
                    $stmt = $pdo->prepare("SELECT c.name, COUNT(u.id) AS member_count
                                           FROM choirs c LEFT JOIN users u ON u.choir_id = c.id AND u.role = 'membro'
                                           WHERE c.plan_id = ? GROUP BY c.id, c.name HAVING member_count > ? LIMIT 1");
                    $stmt->execute([$id, $maxMembers]);
                    $overLimit = $stmt->fetch();
                    if ($overLimit) {
                        throw new DomainException('O coral ' . $overLimit['name'] . ' já possui ' . (int)$overLimit['member_count'] . ' membros.');
                    }
                    $stmt = $pdo->prepare('UPDATE plans SET name = ?, max_members = ?, monthly_price = ?, has_schedule = ?, has_files = ? WHERE id = ?');
                    $stmt->execute([$name, $maxMembers, $monthlyPrice, $hasSchedule, $hasFiles, $id]);
                    if ($stmt->rowCount() === 0) {
                        $stmt = $pdo->prepare('SELECT id FROM plans WHERE id = ?');
                        $stmt->execute([$id]);
                        if (!$stmt->fetchColumn()) throw new DomainException('Plano não encontrado.');
                    }
                } else {
                    $stmt = $pdo->prepare('INSERT INTO plans (name, max_members, monthly_price, has_schedule, has_files) VALUES (?, ?, ?, ?, ?)');
                    $stmt->execute([$name, $maxMembers, $monthlyPrice, $hasSchedule, $hasFiles]);
                }
                generate_plan_invoices($pdo);
                $pdo->commit();
                set_flash_message('success', 'Plano salvo com sucesso.');
                header('Location: plans.php');
                exit;
            } catch (DomainException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = $e->getMessage();
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('Falha ao salvar plano: ' . $e->getMessage());
                $error = $e->getCode() === '23000'
                    ? 'Já existe um plano com este nome.'
                    : 'Não foi possível salvar o plano. Tente novamente ou verifique a sincronização do banco.';
            }
        }
    }
}

$editPlan = null;
$plans = [];
try {
    if ($action === 'edit' && $editId > 0) {
        $stmt = $pdo->prepare('SELECT * FROM plans WHERE id = ?');
        $stmt->execute([$editId]);
        $editPlan = $stmt->fetch();
        if (!$editPlan) $error = 'Plano não encontrado.';
    }
    $plans = $pdo->query("SELECT p.*, (SELECT COUNT(*) FROM choirs c WHERE c.plan_id = p.id) AS choir_count FROM plans p ORDER BY p.max_members, p.name")->fetchAll();
} catch (PDOException $e) {
    $error = 'Sincronize o banco de dados antes de gerenciar planos.';
}
$formPlan = $editPlan ?: [];
if ($error && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
    $formPlan = array_merge($formPlan, $_POST);
    $formPlan['has_schedule'] = isset($_POST['has_schedule']) ? 1 : 0;
    $formPlan['has_files'] = isset($_POST['has_files']) ? 1 : 0;
}
$formPrice = trim((string)($formPlan['monthly_price'] ?? ''));
if (preg_match('/^\d{1,3}(?:\.\d{3})+,\d{2}$/', $formPrice)) {
    $formPrice = str_replace('.', '', $formPrice);
}
$formPrice = str_replace(',', '.', $formPrice);
$formPriceValid = (bool)preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $formPrice);
$formPriceDisplay = $formPriceValid ? number_format((float)$formPrice, 2, ',', '.') : (string)($formPlan['monthly_price'] ?? '');

require_once __DIR__ . '/layout_header.php';
?>
<div class="max-w-5xl mx-auto space-y-6">
    <div class="flex items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold font-outfit text-slate-900 dark:text-white">Planos dos Corais</h1>
            <p class="text-sm text-slate-500 dark:text-slate-400">Defina a mensalidade, a capacidade e as funcionalidades de cada plano.</p>
        </div>
        <a href="choirs.php" class="text-sm font-semibold text-coral-600">Ver corais</a>
    </div>
    <?php if ($error): ?>
        <div class="rounded-lg bg-red-100 p-3 text-sm text-red-800"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <div class="grid gap-6 lg:grid-cols-3">
        <form action="plans.php<?= $editPlan ? '?action=edit&id=' . (int)$editPlan['id'] : '' ?>" method="POST" class="lg:col-span-1 space-y-4 rounded-2xl bg-white dark:bg-slate-800 p-6 shadow-sm">
            <h2 class="font-bold text-slate-900 dark:text-white"><?= $editPlan ? 'Editar plano' : 'Novo plano' ?></h2>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['plans_csrf']) ?>">
            <input type="hidden" name="id" value="<?= (int)($formPlan['id'] ?? 0) ?>">
            <label class="block text-sm">Nome
                <input required maxlength="100" name="name" value="<?= htmlspecialchars($formPlan['name'] ?? '') ?>" class="mt-1 w-full rounded-lg border p-2 dark:bg-slate-900 dark:border-slate-700">
            </label>
            <label class="block text-sm">Máximo de membros
                <input required type="number" min="1" name="max_members" value="<?= htmlspecialchars((string)($formPlan['max_members'] ?? '')) ?>" class="mt-1 w-full rounded-lg border p-2 dark:bg-slate-900 dark:border-slate-700">
            </label>
            <label class="block text-sm">Mensalidade (R$)
                <input required type="text" inputmode="decimal" name="monthly_price" data-currency-mask data-initial-value="<?= $formPriceValid ? htmlspecialchars($formPrice) : '' ?>" value="<?= htmlspecialchars($formPriceDisplay) ?>" class="mt-1 w-full rounded-lg border p-2 dark:bg-slate-900 dark:border-slate-700" placeholder="79,90">
            </label>
            <p class="text-xs text-slate-500">O limite inclui membros ativos e cadastros pendentes. Equipe administrativa não entra na contagem.</p>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="has_schedule" value="1" <?= !empty($formPlan['has_schedule']) ? 'checked' : '' ?>> Agenda</label>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="has_files" value="1" <?= !empty($formPlan['has_files']) ? 'checked' : '' ?>> Arquivos</label>
            <button class="w-full rounded-lg bg-coral-500 px-4 py-2 font-semibold text-white">Salvar plano</button>
            <?php if ($editPlan): ?><a class="block text-center text-sm text-slate-500" href="plans.php">Cancelar edição</a><?php endif; ?>
        </form>
        <div class="lg:col-span-2 overflow-x-auto rounded-2xl bg-white dark:bg-slate-800 shadow-sm">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50 dark:bg-slate-900 text-left text-xs uppercase text-slate-500"><tr><th class="p-4">Plano</th><th class="p-4">Mensalidade</th><th class="p-4">Membros</th><th class="p-4">Recursos</th><th class="p-4">Corais</th><th class="p-4">Ações</th></tr></thead>
                <tbody class="divide-y dark:divide-slate-700">
                <?php foreach ($plans as $plan): ?>
                    <tr>
                        <td class="p-4 font-semibold"><?= htmlspecialchars($plan['name']) ?></td>
                        <td class="p-4">R$ <?= number_format((float)$plan['monthly_price'], 2, ',', '.') ?></td>
                        <td class="p-4"><?= (int)$plan['max_members'] ?></td>
                        <td class="p-4"><?= $plan['has_schedule'] ? 'Agenda ' : '' ?><?= $plan['has_files'] ? 'Arquivos' : '' ?><?= !$plan['has_schedule'] && !$plan['has_files'] ? 'Básico' : '' ?></td>
                        <td class="p-4"><?= (int)$plan['choir_count'] ?></td>
                        <td class="p-4 whitespace-nowrap">
                            <a href="plans.php?action=edit&id=<?= (int)$plan['id'] ?>" class="text-coral-600 font-semibold">Editar</a>
                            <?php if (!(int)$plan['choir_count']): ?>
                                <form method="POST" action="plans.php" class="inline" onsubmit="return confirm('Excluir este plano?')">
                                    <input type="hidden" name="action" value="delete"><input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['plans_csrf']) ?>"><input type="hidden" name="id" value="<?= (int)$plan['id'] ?>">
                                    <button class="ml-2 text-red-600">Excluir</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$plans): ?><tr><td colspan="6" class="p-6 text-center text-slate-500">Nenhum plano cadastrado.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php require_once __DIR__ . '/layout_footer.php'; ?>
