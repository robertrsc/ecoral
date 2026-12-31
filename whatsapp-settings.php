<?php
require_once __DIR__ . '/config.php';
require_role('administrador');
require_once __DIR__ . '/whatsapp_notifications.php';

$user = get_logged_user();
$choirId = (int)$user['choir_id'];
if ($choirId <= 0) {
    set_flash_message('error', 'Seu usuário não está vinculado a um coral.');
    header('Location: dashboard.php');
    exit;
}
if (empty($_SESSION['whatsapp_settings_csrf'])) {
    $_SESSION['whatsapp_settings_csrf'] = bin2hex(random_bytes(16));
}

$error = null;
$success = null;
$settings = null;
try {
    $stmt = $pdo->prepare('SELECT endpoint_url, api_key, approval_message FROM choir_whatsapp_settings WHERE choir_id = ?');
    $stmt->execute([$choirId]);
    $settings = $stmt->fetch() ?: null;
} catch (PDOException $e) {
    $error = 'A configuração do WhatsApp ainda não está disponível. Execute a sincronização do banco de dados.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$error) {
    if (!hash_equals($_SESSION['whatsapp_settings_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'Sessão expirada. Atualize a página e tente novamente.';
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'save') {
            $endpoint = trim($_POST['endpoint_url'] ?? '');
            $newKey = trim($_POST['api_key'] ?? '');
            $apiKey = $newKey !== '' ? $newKey : ($settings['api_key'] ?? '');
            $message = trim($_POST['approval_message'] ?? '');
            if ($validationError = whatsapp_endpoint_validation_error($endpoint)) {
                $error = $validationError;
            } elseif ($apiKey === '' || strlen($apiKey) > 1000 || preg_match('/[\x00-\x1f\x7f]/', $apiKey)) {
                $error = 'Informe uma chave da API válida, sem quebras de linha.';
            } elseif ($message === '' || mb_strlen($message) > 2000) {
                $error = 'Informe uma mensagem de até 2.000 caracteres.';
            } else {
                try {
                    $stmt = $pdo->prepare('INSERT INTO choir_whatsapp_settings (choir_id, endpoint_url, api_key, approval_message) VALUES (?, ?, ?, ?)
                                           ON DUPLICATE KEY UPDATE endpoint_url = VALUES(endpoint_url), api_key = VALUES(api_key), approval_message = VALUES(approval_message)');
                    $stmt->execute([$choirId, $endpoint, $apiKey, $message]);
                    set_flash_message('success', 'Configuração do WhatsApp salva para este coral.');
                    header('Location: whatsapp-settings.php');
                    exit;
                } catch (PDOException $e) {
                    $error = 'Não foi possível salvar a configuração. Verifique se o banco foi sincronizado.';
                }
            }
        } elseif ($action === 'disable') {
            try {
                $stmt = $pdo->prepare('DELETE FROM choir_whatsapp_settings WHERE choir_id = ?');
                $stmt->execute([$choirId]);
                set_flash_message('success', 'Envio por WhatsApp desativado para este coral.');
                header('Location: whatsapp-settings.php');
                exit;
            } catch (PDOException $e) {
                $error = 'Não foi possível desativar o envio por WhatsApp.';
            }
        } elseif ($action === 'test') {
            if (!$settings) {
                $error = 'Salve a configuração antes de enviar um teste.';
            } else {
                $testPhone = trim($_POST['test_phone'] ?? '');
                $diagnostic = null;
                $sent = whatsapp_send_message($settings['endpoint_url'], $settings['api_key'], $testPhone,
                    'Teste de integração do WhatsApp com o eCoral.', $diagnostic);
                if ($sent) {
                    $success = 'A API aceitou a mensagem de teste. Confira o WhatsApp de destino.';
                } else {
                    $error = 'Falha no teste: ' . ($diagnostic ?: 'consulte o log do servidor.');
                }
            }
        } else {
            $error = 'Ação inválida.';
        }
    }
}

$endpointValue = ($_POST['action'] ?? '') === 'save' ? trim($_POST['endpoint_url'] ?? '') : ($settings['endpoint_url'] ?? '');
$messageValue = ($_POST['action'] ?? '') === 'save' ? trim($_POST['approval_message'] ?? '') : ($settings['approval_message'] ?? whatsapp_default_approval_message());
require_once __DIR__ . '/layout_header.php';
?>
<div class="mx-auto max-w-3xl">
    <div class="mb-6">
        <h1 class="text-2xl font-bold font-outfit text-slate-900 dark:text-white">WhatsApp do coral</h1>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Envie uma mensagem ao membro quando o cadastro for aprovado.</p>
    </div>

    <?php if ($error): ?>
        <div class="mb-5 rounded-lg bg-red-50 p-4 text-sm text-red-700 dark:bg-red-900/20 dark:text-red-300"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="mb-5 rounded-lg bg-green-50 p-4 text-sm text-green-700 dark:bg-green-900/20 dark:text-green-300"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>
    <form method="post" class="space-y-5 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-700 dark:bg-slate-800">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['whatsapp_settings_csrf']) ?>">
        <input type="hidden" name="action" value="save">
        <div>
            <label for="endpoint_url" class="mb-1 block text-sm font-semibold">URL do endpoint</label>
            <input id="endpoint_url" name="endpoint_url" type="url" required maxlength="500" value="<?= htmlspecialchars($endpointValue, ENT_QUOTES) ?>"
                   placeholder="https://api-srv00.zappon.com.br/api/messages/send"
                   class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-900">
            <p class="mt-1 text-xs text-slate-500">Use a URL HTTPS completa da API que recebe o POST.</p>
        </div>
        <div>
            <label for="api_key" class="mb-1 block text-sm font-semibold">Chave da API</label>
            <input id="api_key" name="api_key" type="password" autocomplete="new-password" maxlength="1000" placeholder="<?= $settings ? 'Chave configurada — deixe vazio para manter' : 'Cole sua chave da API' ?>"
                   class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-900">
            <p class="mt-1 text-xs text-slate-500">A chave não é exibida após salvar. Deixe em branco para mantê-la.</p>
        </div>
        <div>
            <label for="approval_message" class="mb-1 block text-sm font-semibold">Mensagem de aprovação</label>
            <textarea id="approval_message" name="approval_message" rows="5" required maxlength="2000"
                      class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-900"><?= htmlspecialchars($messageValue) ?></textarea>
            <p class="mt-1 text-xs text-slate-500">Campos disponíveis: <code>{nome}</code>, <code>{coral}</code>, <code>{usuario}</code> e <code>{link}</code>. O número do membro deve ter DDD; o sistema acrescenta 55 quando necessário.</p>
        </div>
        <button type="submit" class="rounded-lg bg-coral-500 px-5 py-2.5 text-sm font-semibold text-white hover:bg-coral-600">Salvar configuração</button>
    </form>

    <?php if ($settings): ?>
        <form method="post" class="mt-5 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-700 dark:bg-slate-800">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['whatsapp_settings_csrf']) ?>">
            <input type="hidden" name="action" value="test">
            <label for="test_phone" class="mb-1 block text-sm font-semibold">Enviar mensagem de teste</label>
            <div class="flex flex-col gap-3 sm:flex-row">
                <input id="test_phone" name="test_phone" type="tel" required placeholder="(48) 99661-0102"
                       class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm dark:border-slate-600 dark:bg-slate-900">
                <button type="submit" class="shrink-0 rounded-lg bg-slate-800 px-5 py-2 text-sm font-semibold text-white hover:bg-slate-700 dark:bg-slate-600">Enviar teste</button>
            </div>
            <p class="mt-2 text-xs text-slate-500">O teste usa a chave e o endpoint salvos acima.</p>
        </form>
        <form method="post" class="mt-4 text-right" onsubmit="return confirm('Desativar as mensagens de aprovação por WhatsApp deste coral?')">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['whatsapp_settings_csrf']) ?>">
            <input type="hidden" name="action" value="disable">
            <button type="submit" class="text-sm font-semibold text-red-600 hover:underline dark:text-red-400">Desativar WhatsApp</button>
        </form>
    <?php endif; ?>
</div>
<?php require_once __DIR__ . '/layout_footer.php'; ?>
