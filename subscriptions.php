<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/plan_billing.php';
require_role(['superadmin', 'administrador', 'financeiro']);

$user = get_logged_user();
$superadmin = is_superadmin();
$error = null;
if (empty($_SESSION['subscriptions_csrf'])) {
    $_SESSION['subscriptions_csrf'] = bin2hex(random_bytes(16));
}

try {
    generate_plan_invoices($pdo, $superadmin ? null : (int)$user['choir_id']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$superadmin || !hash_equals($_SESSION['subscriptions_csrf'], (string)($_POST['csrf'] ?? ''))) {
            throw new DomainException('Ação não autorizada ou sessão expirada.');
        }
        $invoiceId = (int)($_POST['invoice_id'] ?? 0);
        if ($invoiceId < 1 || ($_POST['action'] ?? '') !== 'mark_paid') {
            throw new DomainException('Mensalidade inválida.');
        }
        $stmt = $pdo->prepare("UPDATE plan_invoices SET status = 'paid', paid_at = NOW() WHERE id = ? AND status = 'open'");
        $stmt->execute([$invoiceId]);
        if ($stmt->rowCount() !== 1) throw new DomainException('A mensalidade não está em aberto.');
        set_flash_message('success', 'Mensalidade marcada como paga.');
        header('Location: subscriptions.php');
        exit;
    }
    if ($superadmin) {
        $invoices = $pdo->query("SELECT i.*, c.name AS choir_name FROM plan_invoices i JOIN choirs c ON c.id = i.choir_id ORDER BY i.reference_month DESC, c.name LIMIT 300")->fetchAll();
    } else {
        $stmt = $pdo->prepare("SELECT i.*, c.name AS choir_name FROM plan_invoices i JOIN choirs c ON c.id = i.choir_id WHERE i.choir_id = ? ORDER BY i.reference_month DESC LIMIT 120");
        $stmt->execute([(int)$user['choir_id']]);
        $invoices = $stmt->fetchAll();
    }
} catch (DomainException $e) {
    $error = $e->getMessage();
    $invoices = [];
} catch (PDOException $e) {
    $error = 'Não foi possível carregar as mensalidades. Sincronize o banco de dados.';
    $invoices = [];
}

require_once __DIR__ . '/layout_header.php';
?>
<div class="max-w-6xl mx-auto space-y-5">
    <div>
        <h1 class="text-2xl font-bold font-outfit text-slate-900 dark:text-white">Mensalidades da plataforma</h1>
        <p class="text-sm text-slate-500 dark:text-slate-400">Uma mensalidade por coral e mês, com vencimento no dia 10 do mês seguinte. O valor é registrado conforme o plano na geração.</p>
    </div>
    <?php if ($error): ?><div class="rounded-lg bg-red-100 p-3 text-sm text-red-800"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <div class="overflow-x-auto rounded-2xl bg-white dark:bg-slate-800 shadow-sm">
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 dark:bg-slate-900 text-left text-xs uppercase text-slate-500"><tr>
                <?php if ($superadmin): ?><th class="p-4">Coral</th><?php endif; ?>
                <th class="p-4">Competência</th><th class="p-4">Plano</th><th class="p-4">Valor</th><th class="p-4">Vencimento</th><th class="p-4">Situação</th>
                <?php if ($superadmin): ?><th class="p-4">Ação</th><?php endif; ?>
            </tr></thead>
            <tbody class="divide-y dark:divide-slate-700">
            <?php foreach ($invoices as $invoice): ?>
                <tr>
                    <?php if ($superadmin): ?><td class="p-4"><?= htmlspecialchars($invoice['choir_name']) ?></td><?php endif; ?>
                    <td class="p-4"><?= htmlspecialchars(date('m/Y', strtotime($invoice['reference_month']))) ?></td>
                    <td class="p-4"><?= htmlspecialchars($invoice['plan_name']) ?></td>
                    <td class="p-4">R$ <?= number_format((float)$invoice['amount'], 2, ',', '.') ?></td>
                    <td class="p-4"><?= htmlspecialchars(format_date($invoice['due_date'])) ?></td>
                    <td class="p-4 font-semibold"><?= $invoice['status'] === 'paid' ? 'Paga' : ($invoice['status'] === 'waived' ? 'Gratuidade' : 'Em aberto') ?></td>
                    <?php if ($superadmin): ?><td class="p-4">
                        <?php if ($invoice['status'] === 'open'): ?>
                            <form method="POST" onsubmit="return confirm('Confirmar recebimento desta mensalidade?')">
                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['subscriptions_csrf']) ?>">
                                <input type="hidden" name="action" value="mark_paid">
                                <input type="hidden" name="invoice_id" value="<?= (int)$invoice['id'] ?>">
                                <button class="text-coral-600 font-semibold">Marcar como paga</button>
                            </form>
                        <?php endif; ?>
                    </td><?php endif; ?>
                </tr>
            <?php endforeach; ?>
            <?php if (!$invoices): ?><tr><td colspan="<?= $superadmin ? 7 : 5 ?>" class="p-6 text-center text-slate-500">Nenhuma mensalidade gerada. Verifique o plano e seu preço.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require_once __DIR__ . '/layout_footer.php'; ?>
