<?php
require_once __DIR__ . '/config.php';
require_login();

$user = get_logged_user();
$isSuperadmin = is_superadmin($user);
if (!$isSuperadmin && $user['role'] !== 'administrador') {
    set_flash_message('error', 'Você não tem permissão para configurar o Webbot.');
    header('Location: dashboard.php');
    exit;
}
$choirId = $isSuperadmin ? (int)($_GET['choir_id'] ?? 0) : (int)$user['choir_id'];
if (!$isSuperadmin && $choirId <= 0) {
    set_flash_message('error', 'Seu usuário não está vinculado a um coral.');
    header('Location: dashboard.php');
    exit;
}

if ($isSuperadmin && $choirId <= 0) {
    $choirs = $pdo->query('SELECT id, name FROM choirs ORDER BY name')->fetchAll();
    require_once __DIR__ . '/layout_header.php';
    ?>
    <div class="mx-auto max-w-3xl">
        <h1 class="mb-2 text-2xl font-bold font-outfit text-slate-900 dark:text-white">Webbot de suporte</h1>
        <p class="mb-5 text-sm text-slate-500 dark:text-slate-400">Escolha o coral que receberá o Webbot.</p>
        <div class="space-y-2">
            <?php foreach ($choirs as $choirOption): ?>
                <a href="webbot-settings.php?choir_id=<?= (int)$choirOption['id'] ?>" class="block rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold text-slate-800 hover:border-coral-500 dark:border-slate-700 dark:bg-slate-800 dark:text-white"><?= htmlspecialchars($choirOption['name']) ?></a>
            <?php endforeach; ?>
            <?php if (!$choirs): ?><p class="text-sm text-slate-500">Nenhum coral cadastrado.</p><?php endif; ?>
        </div>
    </div>
    <?php
    require_once __DIR__ . '/layout_footer.php';
    exit;
}

$stmtChoir = $pdo->prepare('SELECT name FROM choirs WHERE id = ?');
$stmtChoir->execute([$choirId]);
$choirName = $stmtChoir->fetchColumn();
if ($choirName === false) {
    set_flash_message('error', 'Coral não encontrado.');
    header('Location: ' . ($isSuperadmin ? 'choirs.php' : 'dashboard.php'));
    exit;
}

if (empty($_SESSION['webbot_settings_csrf'])) {
    $_SESSION['webbot_settings_csrf'] = bin2hex(random_bytes(16));
}

$error = null;
$snippet = '';
$configured = false;
try {
    $stmt = $pdo->prepare('SELECT snippet FROM choir_webbot_settings WHERE choir_id = ?');
    $stmt->execute([$choirId]);
    $savedSnippet = $stmt->fetchColumn();
    if ($savedSnippet !== false) {
        $snippet = $savedSnippet;
        $configured = true;
    }
} catch (PDOException $e) {
    $error = 'A configuração do Webbot ainda não está disponível. Execute a sincronização do banco de dados.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $error === null) {
    $postedToken = $_POST['csrf'] ?? null;
    if (!is_string($postedToken) || !hash_equals($_SESSION['webbot_settings_csrf'], $postedToken)) {
        $error = 'Sessão expirada. Atualize a página e tente novamente.';
    } elseif (($_POST['action'] ?? '') === 'save') {
        $postedSnippet = $_POST['snippet'] ?? null;
        if (!is_string($postedSnippet)) {
            $error = 'Informe um snippet JavaScript válido.';
        } else {
            $snippet = trim($postedSnippet);
            if ($snippet === '' || strlen($snippet) > 20000 || !preg_match('/<script\b[^>]*>/i', $snippet) || !preg_match('/<\/script\s*>/i', $snippet)) {
                $error = 'Cole o snippet completo, com as tags <script> e </script>, de até 20.000 caracteres.';
            } else {
                try {
                    $stmt = $pdo->prepare('INSERT INTO choir_webbot_settings (choir_id, snippet) VALUES (?, ?)
                                           ON DUPLICATE KEY UPDATE snippet = VALUES(snippet)');
                    $stmt->execute([$choirId, $snippet]);
                    set_flash_message('success', 'Webbot configurado para este coral.');
                    header('Location: webbot-settings.php' . ($isSuperadmin ? '?choir_id=' . $choirId : ''));
                    exit;
                } catch (PDOException $e) {
                    $error = 'Não foi possível salvar o Webbot. Verifique se o banco foi sincronizado.';
                }
            }
        }
    } elseif (($_POST['action'] ?? '') === 'disable') {
        try {
            $stmt = $pdo->prepare('DELETE FROM choir_webbot_settings WHERE choir_id = ?');
            $stmt->execute([$choirId]);
            set_flash_message('success', 'Webbot removido deste coral.');
            header('Location: webbot-settings.php' . ($isSuperadmin ? '?choir_id=' . $choirId : ''));
            exit;
        } catch (PDOException $e) {
            $error = 'Não foi possível remover o Webbot.';
        }
    } else {
        $error = 'Ação inválida.';
    }
}

require_once __DIR__ . '/layout_header.php';
?>
<div class="mx-auto max-w-3xl">
    <div class="mb-6">
        <h1 class="text-2xl font-bold font-outfit text-slate-900 dark:text-white">Webbot de suporte</h1>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Configure o balão de suporte exibido nas páginas dos usuários do coral <strong><?= htmlspecialchars($choirName) ?></strong>.</p>
        <?php if ($isSuperadmin): ?><a href="choirs.php?action=edit&id=<?= $choirId ?>" class="mt-2 inline-block text-sm font-semibold text-coral-600 hover:underline">← Voltar ao cadastro do coral</a><?php endif; ?>
    </div>

    <?php if ($error): ?>
        <div class="mb-5 rounded-lg bg-red-50 p-4 text-sm text-red-700 dark:bg-red-900/20 dark:text-red-300"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="post" class="space-y-5 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-700 dark:bg-slate-800">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['webbot_settings_csrf'], ENT_QUOTES) ?>">
        <input type="hidden" name="action" value="save">
        <div>
            <label for="snippet" class="mb-1 block text-sm font-semibold">Snippet JavaScript do Webbot</label>
            <textarea id="snippet" name="snippet" rows="10" required maxlength="20000" spellcheck="false"
                      placeholder="&lt;script src=&quot;https://exemplo.com/webbot.js&quot; async&gt;&lt;/script&gt;"
                      class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 font-mono text-sm dark:border-slate-600 dark:bg-slate-900"><?= htmlspecialchars($snippet, ENT_QUOTES) ?></textarea>
            <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">Cole o código completo fornecido pelo seu Webbot, incluindo as tags &lt;script&gt;. Use apenas código de um provedor confiável: ele será executado no navegador de todos os usuários deste coral.</p>
        </div>
        <button type="submit" class="rounded-lg bg-coral-500 px-5 py-2.5 text-sm font-semibold text-white hover:bg-coral-600">Salvar Webbot</button>
    </form>

    <?php if ($configured): ?>
        <form method="post" class="mt-4 text-right" onsubmit="return confirm('Remover o Webbot das páginas deste coral?')">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['webbot_settings_csrf'], ENT_QUOTES) ?>">
            <input type="hidden" name="action" value="disable">
            <button type="submit" class="text-sm font-semibold text-red-600 hover:underline dark:text-red-400">Remover Webbot</button>
        </form>
    <?php endif; ?>
</div>
<?php require_once __DIR__ . '/layout_footer.php'; ?>
