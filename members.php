<?php
// members.php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/whatsapp_notifications.php';

// Apenas superadmin ou quem possui permissão de gerenciar usuários/membros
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
if (empty($_SESSION['members_bulk_csrf'])) {
    $_SESSION['members_bulk_csrf'] = bin2hex(random_bytes(16));
}
if (empty($_SESSION['members_approval_csrf'])) {
    $_SESSION['members_approval_csrf'] = bin2hex(random_bytes(16));
}

function member_approval_channel_valid($channel) {
    return in_array($channel, ['email', 'whatsapp', 'both'], true);
}

function member_approval_whatsapp_available(PDO $pdo, $choirId, $phone) {
    if (!whatsapp_format_number($phone)) return false;
    $stmt = $pdo->prepare("SELECT 1 FROM choir_whatsapp_settings WHERE choir_id = ? AND endpoint_url <> '' AND api_key <> '' LIMIT 1");
    $stmt->execute([$choirId]);
    return (bool)$stmt->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'bulk_delete') {
    $rawIds = $_POST['member_ids'] ?? [];
    $choirId = is_superadmin() ? (int)($_POST['choir_id'] ?? 0) : (int)$loggedUser['choir_id'];
    $ids = [];
    if (is_array($rawIds)) {
        foreach ($rawIds as $rawId) {
            if (!is_scalar($rawId) || !ctype_digit((string)$rawId) || (int)$rawId <= 0) {
                $ids = [];
                break;
            }
            $ids[] = (int)$rawId;
        }
    }
    $ids = array_values(array_unique($ids));

    if (!hash_equals($_SESSION['members_bulk_csrf'], (string)($_POST['csrf'] ?? ''))) {
        set_flash_message('error', 'Sessão expirada. Atualize a página e tente novamente.');
    } elseif ($choirId <= 0 || !is_array($rawIds) || count($rawIds) > 1000 || count($ids) === 0 || count($ids) > 1000) {
        set_flash_message('error', 'Selecione um coral e entre 1 e 1.000 membros para excluir.');
    } elseif (in_array((int)$loggedUser['id'], $ids, true)) {
        set_flash_message('error', 'Você não pode excluir sua própria conta.');
    } else {
        try {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT id FROM users WHERE choir_id = ? AND role = 'membro' AND id IN ($placeholders) FOR UPDATE");
            $stmt->execute(array_merge([$choirId], $ids));
            $matched = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if (count($matched) !== count($ids)) {
                $pdo->rollBack();
                set_flash_message('error', 'A seleção contém membros de outro coral ou cadastros inexistentes. Nenhum membro foi excluído.');
            } else {
                transfer_shared_files_before_user_delete($pdo, $ids);
                $stmt = $pdo->prepare("DELETE FROM users WHERE choir_id = ? AND role = 'membro' AND id IN ($placeholders)");
                $stmt->execute(array_merge([$choirId], $ids));
                $deleted = $stmt->rowCount();
                $pdo->commit();
                set_flash_message('success', "$deleted membro(s) excluído(s) deste coral. As cobranças e o histórico vinculados também foram removidos.");
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Falha na exclusão em lote de membros: ' . $e->getMessage());
            set_flash_message('error', 'Não foi possível excluir os membros selecionados.');
        }
    }
    header('Location: members.php' . (is_superadmin() && $choirId > 0 ? '?choir_id=' . $choirId : ''));
    exit;
}

function notify_member_registration_approved(PDO $pdo, $memberId) {
    try {
        $stmt = $pdo->prepare("SELECT u.name, u.email, u.username, c.name AS choir_name, c.code AS choir_code
                               FROM users u JOIN choirs c ON c.id = u.choir_id
                               WHERE u.id = ? AND u.role = 'membro' AND u.status = 'active'");
        $stmt->execute([$memberId]);
        $member = $stmt->fetch();
    } catch (Throwable $e) {
        error_log('Falha ao consultar dados para notificar aprovação do membro ' . $memberId . ': ' . $e->getMessage());
        return false;
    }
    if (!$member || !filter_var($member['email'], FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $loginUrl = whatsapp_public_login_url($member['choir_code']);

    $name = htmlspecialchars($member['name'], ENT_QUOTES, 'UTF-8');
    $choirName = htmlspecialchars($member['choir_name'], ENT_QUOTES, 'UTF-8');
    $username = htmlspecialchars($member['username'], ENT_QUOTES, 'UTF-8');
    $safeLoginUrl = htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8');
    $subject = 'Cadastro aprovado - ' . $member['choir_name'];
    $body = "<div style='font-family:Arial,sans-serif;max-width:600px;margin:auto;color:#334155;line-height:1.6'>
        <h2 style='color:#e11d48'>Seu cadastro foi aprovado!</h2>
        <p>Olá, <strong>{$name}</strong>!</p>
        <p>Seu cadastro no coral <strong>{$choirName}</strong> foi aprovado. Você já pode acessar o eCoral com seu nome de usuário <strong>{$username}</strong> e a senha definida no cadastro.</p>
        <p><a href='{$safeLoginUrl}' style='display:inline-block;background:#e11d48;color:#fff;padding:10px 18px;border-radius:6px;text-decoration:none'>Acessar o eCoral</a></p>
        <p>Se precisar de ajuda, entre em contato com a administração do coral.</p>
    </div>";

    $diagnostic = null;
    try {
        $sent = send_email($member['email'], $member['name'], $subject, $body, $diagnostic, true);
        if (!$sent) error_log('Falha ao notificar aprovação do membro ' . $memberId . ': ' . $diagnostic);
        return $sent;
    } catch (Throwable $e) {
        error_log('Falha ao notificar aprovação do membro ' . $memberId . ': ' . $e->getMessage());
        return false;
    }
}

function send_member_approval_notifications(PDO $pdo, $memberId, $channel) {
    $sent = [];
    $failed = [];
    if ($channel === 'email' || $channel === 'both') {
        if (notify_member_registration_approved($pdo, $memberId)) $sent[] = 'e-mail';
        else $failed[] = 'e-mail';
    }
    if ($channel === 'whatsapp' || $channel === 'both') {
        if (notify_member_approval_whatsapp($pdo, $memberId) === true) $sent[] = 'WhatsApp';
        else $failed[] = 'WhatsApp';
    }

    $message = 'Membro aprovado.';
    if ($sent) $message .= ' Aviso enviado por ' . implode(' e ', $sent) . '.';
    if ($failed) $message .= ' Falha no envio por ' . implode(' e ', $failed) . '. Verifique o telefone, e-mail e as configurações de envio.';
    return ['type' => $failed ? 'warning' : 'success', 'message' => $message];
}

// Helper de normalização de cabeçalhos de planilha
if (!function_exists('ecoral_normalize_header')) {
    function ecoral_normalize_header($str) {
        $str = mb_strtolower(trim($str));
        $str = preg_replace('/[áàãâä]/u', 'a', $str);
        $str = preg_replace('/[éèêë]/u', 'e', $str);
        $str = preg_replace('/[íìîï]/u', 'i', $str);
        $str = preg_replace('/[óòõôö]/u', 'o', $str);
        $str = preg_replace('/[úùûü]/u', 'u', $str);
        $str = preg_replace('/[ç]/u', 'c', $str);
        return preg_replace('/[^a-z0-9]/', '', $str);
    }
}

// ----------------------------------------------------
// AÇÃO: EXPORTAR MEMBROS PARA CSV/EXCEL
// ----------------------------------------------------
if ($action === 'export') {
    try {
        $params = [];
        $where_clauses = ["u.role = 'membro'"];
        
        if (!is_superadmin()) {
            $where_clauses[] = "u.choir_id = :logged_choir_id";
            $params[':logged_choir_id'] = $loggedUser['choir_id'];
        } elseif (isset($_GET['choir_id']) && intval($_GET['choir_id']) > 0) {
            $where_clauses[] = "u.choir_id = :filter_choir_id";
            $params[':filter_choir_id'] = intval($_GET['choir_id']);
        }
        
        $where_sql = implode(' AND ', $where_clauses);
        
        $sql = "SELECT u.*, c.name as choir_name FROM users u 
                LEFT JOIN choirs c ON u.choir_id = c.id 
                WHERE $where_sql 
                ORDER BY u.choir_id ASC, u.name ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $membersToExport = $stmt->fetchAll();
        
        $filename = 'membros_coral_' . date('Y-m-d_H-i') . '.csv';
        
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');
        
        $output = fopen('php://output', 'w');
        fputs($output, "\xEF\xBB\xBF"); // UTF-8 BOM para Excel
        
        fputcsv($output, [
            'ID do Membro',
            'ID do Coral',
            'Nome do Coral',
            'Nome Completo',
            'E-mail',
            'Nome de Usuário',
            'Telefone',
            'Naipe',
            'Status',
            'Saldo',
            'CPF',
            'RG',
            'CEP',
            'Endereço',
            'Número',
            'Bairro',
            'Cidade',
            'UF'
        ], ';');
        
        foreach ($membersToExport as $m) {
            fputcsv($output, [
                $m['id'],
                $m['choir_id'],
                $m['choir_name'] ?? '',
                $m['name'],
                $m['email'],
                $m['username'],
                $m['phone'] ?? '',
                $m['voice_type'] ?? '',
                $m['status'] ?? 'active',
                number_format($m['balance'] ?? 0, 2, ',', ''),
                $m['cpf'] ?? '',
                $m['rg'] ?? '',
                $m['address_zip_code'] ?? '',
                $m['address'] ?? '',
                $m['address_number'] ?? '',
                $m['address_neighborhood'] ?? '',
                $m['address_city'] ?? '',
                $m['address_state'] ?? ''
            ], ';');
        }
        
        fclose($output);
        exit;
    } catch (PDOException $e) {
        set_flash_message('error', 'Erro ao exportar membros: ' . $e->getMessage());
        header("Location: members.php");
        exit;
    }
}

// ----------------------------------------------------
// AÇÃO: DOWNLOAD DE MODELO DE IMPORTAÇÃO
// ----------------------------------------------------
if ($action === 'download_template') {
    $filename = 'modelo_importacao_membros.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    
    $output = fopen('php://output', 'w');
    fputs($output, "\xEF\xBB\xBF");
    
    fputcsv($output, [
        'ID do Membro',
        'ID do Coral',
        'Nome Completo',
        'E-mail',
        'Nome de Usuário',
        'Senha',
        'Telefone',
        'Naipe',
        'Status',
        'Saldo',
        'CPF',
        'RG',
        'CEP',
        'Endereço',
        'Número',
        'Bairro',
        'Cidade',
        'UF'
    ], ';');
    
    $defaultChoirId = is_superadmin() ? 1 : $loggedUser['choir_id'];
    
    // Exemplo de atualização de membro existente (ID preenchido)
    fputcsv($output, [
        '10',
        $defaultChoirId,
        'Maria Silva',
        'maria@email.com',
        'mariasilva',
        '', // senha em branco mantém a atual
        '(11) 98888-7777',
        'Soprano',
        'active',
        '0,00',
        '123.456.789-00',
        '12.345.678-9',
        '01001-000',
        'Praça da Sé',
        '100',
        'Centro',
        'São Paulo',
        'SP'
    ], ';');
    
    // Exemplo de novo cadastro de membro (ID em branco)
    fputcsv($output, [
        '',
        $defaultChoirId,
        'João Santos',
        'joao@email.com',
        'joaosantos',
        'coral123',
        '(11) 97777-6666',
        'Tenor',
        'active',
        '0,00',
        '',
        '',
        '',
        '',
        '',
        '',
        '',
        ''
    ], ';');
    
    fclose($output);
    exit;
}

// ----------------------------------------------------
// AÇÃO: IMPORTAR MEMBROS EM LOTE (POST)
// ----------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'import') {
    $importChannel = (string)($_POST['notification_channel'] ?? '');
    if (!hash_equals($_SESSION['members_approval_csrf'], (string)($_POST['approval_csrf'] ?? '')) || !member_approval_channel_valid($importChannel)) {
        set_flash_message('error', 'Escolha como avisar os membros aprovados e tente importar novamente.');
        header('Location: members.php');
        exit;
    }
    if (!isset($_FILES['import_file']) || $_FILES['import_file']['error'] !== UPLOAD_ERR_OK) {
        set_flash_message('error', 'Por favor, selecione um arquivo válido para importação.');
        header("Location: members.php");
        exit;
    }

    $fileTmpPath = $_FILES['import_file']['tmp_name'];
    $fileName = $_FILES['import_file']['name'];
    $fileExt = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

    if (!in_array($fileExt, ['csv', 'txt', 'tsv'])) {
        set_flash_message('error', 'Formato de arquivo não suportado. Por favor, envie um arquivo .csv de planilha.');
        header("Location: members.php");
        exit;
    }

    $fileHandle = fopen($fileTmpPath, 'r');
    if (!$fileHandle) {
        set_flash_message('error', 'Erro ao ler o arquivo enviado.');
        header("Location: members.php");
        exit;
    }

    // Detectar BOM UTF-8 e remover se existir
    $bom = fread($fileHandle, 3);
    if ($bom !== "\xEF\xBB\xBF") {
        rewind($fileHandle);
    }

    // Auto-detectar delimitador (ponto e vírgula, vírgula ou tabulação)
    $firstLine = fgets($fileHandle);
    rewind($fileHandle);
    if ($bom === "\xEF\xBB\xBF") {
        fread($fileHandle, 3);
    }

    $semicolonCount = substr_count($firstLine, ';');
    $commaCount = substr_count($firstLine, ',');
    $tabCount = substr_count($firstLine, "\t");

    $delimiter = ';';
    if ($commaCount > $semicolonCount && $commaCount > $tabCount) {
        $delimiter = ',';
    } elseif ($tabCount > $semicolonCount && $tabCount > $commaCount) {
        $delimiter = "\t";
    }

    // Mapeamento dos nomes de coluna aceitos para as chaves internas
    $headerLookup = [
        'id' => 'id',
        'iddomembro' => 'id',
        'idmembro' => 'id',
        'memberid' => 'id',
        
        'choirid' => 'choir_id',
        'iddocoral' => 'choir_id',
        'idcoral' => 'choir_id',
        
        'name' => 'name',
        'nome' => 'name',
        'nomecompleto' => 'name',
        
        'email' => 'email',
        'mail' => 'email',
        
        'username' => 'username',
        'usuario' => 'username',
        'nomedeusuario' => 'username',
        
        'password' => 'password',
        'senha' => 'password',
        
        'phone' => 'phone',
        'telefone' => 'phone',
        'celular' => 'phone',
        
        'voicetype' => 'voice_type',
        'naipe' => 'voice_type',
        'tipodevoz' => 'voice_type',
        'voz' => 'voice_type',
        
        'status' => 'status',
        
        'balance' => 'balance',
        'saldo' => 'balance',
        
        'cpf' => 'cpf',
        'rg' => 'rg',
        
        'addresszipcode' => 'address_zip_code',
        'cep' => 'address_zip_code',
        
        'address' => 'address',
        'endereco' => 'address',
        'rua' => 'address',
        'logradouro' => 'address',
        
        'addressnumber' => 'address_number',
        'numero' => 'address_number',
        'num' => 'address_number',
        
        'addressneighborhood' => 'address_neighborhood',
        'bairro' => 'address_neighborhood',
        
        'addresscity' => 'address_city',
        'cidade' => 'address_city',
        
        'addressstate' => 'address_state',
        'uf' => 'address_state',
        'estado' => 'address_state',
    ];

    // Ler linha de cabeçalho
    $rawHeaders = fgetcsv($fileHandle, 0, $delimiter);
    if (!$rawHeaders) {
        fclose($fileHandle);
        set_flash_message('error', 'O arquivo enviado está vazio.');
        header("Location: members.php");
        exit;
    }

    $colMap = [];
    foreach ($rawHeaders as $idx => $hName) {
        $norm = ecoral_normalize_header($hName);
        if (isset($headerLookup[$norm])) {
            $colMap[$idx] = $headerLookup[$norm];
        }
    }

    if (empty($colMap) || (!in_array('name', $colMap) && !in_array('email', $colMap))) {
        fclose($fileHandle);
        set_flash_message('error', 'Cabeçalho do arquivo não reconhecido. Certifique-se de que há colunas como "Nome", "E-mail", "ID do Membro" e "ID do Coral".');
        header("Location: members.php");
        exit;
    }

    $created_count = 0;
    $updated_count = 0;
    $generatedCredentials = [];
    $errors = [];
    $rowNumber = 1;

    while (($row = fgetcsv($fileHandle, 0, $delimiter)) !== false) {
        $rowNumber++;
        
        $rowData = [];
        foreach ($row as $idx => $val) {
            if (isset($colMap[$idx])) {
                $rowData[$colMap[$idx]] = trim($val);
            }
        }

        if (empty(array_filter($row, function($v) { return trim($v) !== ''; }))) {
            continue;
        }

        $member_id = intval($rowData['id'] ?? 0);
        $choir_id = intval($rowData['choir_id'] ?? 0);

        if (!is_superadmin()) {
            $choir_id = intval($loggedUser['choir_id']);
        } else {
            if ($choir_id <= 0) {
                $choir_id = intval($_POST['default_choir_id'] ?? 0);
            }
            if ($choir_id <= 0) {
                $errors[] = "Linha $rowNumber: ID do Coral não foi informado.";
                continue;
            }
        }

        $name = trim($rowData['name'] ?? '');
        $email = trim($rowData['email'] ?? '');
        $username = trim($rowData['username'] ?? '');
        $phone = trim($rowData['phone'] ?? '');
        $voice_type = trim($rowData['voice_type'] ?? '');
        $status = strtolower(trim($rowData['status'] ?? 'active'));
        if (!in_array($status, ['active', 'pending'])) {
            $status = 'active';
        }

        if (!empty($voice_type)) {
            $vtNorm = strtolower($voice_type);
            if (strpos($vtNorm, 'soprano') !== false) $voice_type = 'Soprano';
            elseif (strpos($vtNorm, 'contralto') !== false) $voice_type = 'Contralto';
            elseif (strpos($vtNorm, 'tenor') !== false) $voice_type = 'Tenor';
            elseif (strpos($vtNorm, 'baixo') !== false || strpos($vtNorm, 'bass') !== false) $voice_type = 'Baixo';
        }

        $cpf = trim($rowData['cpf'] ?? '');
        $rg = trim($rowData['rg'] ?? '');
        $address = trim($rowData['address'] ?? '');
        $address_number = trim($rowData['address_number'] ?? '');
        $address_neighborhood = trim($rowData['address_neighborhood'] ?? '');
        $address_zip_code = trim($rowData['address_zip_code'] ?? '');
        $address_city = trim($rowData['address_city'] ?? '');
        $address_state = strtoupper(trim($rowData['address_state'] ?? ''));

        $raw_balance = $rowData['balance'] ?? '0';
        $raw_balance = str_replace('.', '', $raw_balance);
        $raw_balance = str_replace(',', '.', $raw_balance);
        $balance = floatval($raw_balance);

        $password = $rowData['password'] ?? '';

        // ----------------------------------------------------
        // CASO A: SOBRESCREVER / ATUALIZAR MEMBRO EXISTENTE (ID > 0)
        // ----------------------------------------------------
        if ($member_id > 0) {
            $stmtCheck = $pdo->prepare("SELECT * FROM users WHERE id = ? AND role = 'membro'");
            $stmtCheck->execute([$member_id]);
            $existing = $stmtCheck->fetch();

            if (!$existing) {
                $errors[] = "Linha $rowNumber: Membro com ID $member_id não foi encontrado no banco de dados.";
                continue;
            }

            if (!is_superadmin() && $existing['choir_id'] != $loggedUser['choir_id']) {
                $errors[] = "Linha $rowNumber: O membro com ID $member_id pertence a outro coral e não pode ser editado.";
                continue;
            }

            if (empty($name)) $name = $existing['name'];
            if (empty($email)) $email = $existing['email'];
            if (empty($username)) $username = $existing['username'];
            if ($username !== $existing['username'] && !can_change_username($loggedUser, $existing['choir_id'])) {
                $errors[] = "Linha $rowNumber: Apenas o administrador do coral pode alterar o nome de usuário.";
                continue;
            }

            $stmtDup = $pdo->prepare("SELECT id FROM users WHERE (email = ? OR username = ?) AND id != ? LIMIT 1");
            $stmtDup->execute([$email, $username, $member_id]);
            if ($stmtDup->fetch()) {
                $errors[] = "Linha $rowNumber: E-mail ($email) ou Usuário ($username) já está em uso por outro cadastro.";
                continue;
            }

            $member_code = $existing['member_code'];
            if (!$member_code || $existing['choir_id'] != $choir_id || $existing['voice_type'] != $voice_type) {
                $member_code = get_or_generate_member_code($pdo, $voice_type, $choir_id, $member_id);
            }

            try {
                if ((int)$existing['choir_id'] !== $choir_id) {
                    $pdo->beginTransaction();
                    assert_member_capacity($pdo, $choir_id);
                }
                if (!empty($password)) {
                    $hashedPassword = password_hash($password, PASSWORD_BCRYPT);
                    $stmtUpd = $pdo->prepare("UPDATE users SET choir_id = ?, name = ?, email = ?, phone = ?, voice_type = ?, member_code = ?, username = ?, password = ?, status = ?, balance = ?, cpf = ?, rg = ?, address = ?, address_number = ?, address_neighborhood = ?, address_zip_code = ?, address_city = ?, address_state = ? WHERE id = ?");
                    $stmtUpd->execute([$choir_id, $name, $email, $phone, $voice_type, $member_code, $username, $hashedPassword, $status, $balance, $cpf, $rg, $address, $address_number, $address_neighborhood, $address_zip_code, $address_city, $address_state, $member_id]);
                } else {
                    $stmtUpd = $pdo->prepare("UPDATE users SET choir_id = ?, name = ?, email = ?, phone = ?, voice_type = ?, member_code = ?, username = ?, status = ?, balance = ?, cpf = ?, rg = ?, address = ?, address_number = ?, address_neighborhood = ?, address_zip_code = ?, address_city = ?, address_state = ? WHERE id = ?");
                    $stmtUpd->execute([$choir_id, $name, $email, $phone, $voice_type, $member_code, $username, $status, $balance, $cpf, $rg, $address, $address_number, $address_neighborhood, $address_zip_code, $address_city, $address_state, $member_id]);
                }
                if ($pdo->inTransaction()) $pdo->commit();

                if ($status === 'active') {
                    sync_recurring_billings($pdo, $choir_id, $member_id);
                }

                if ($existing['status'] === 'pending' && $status === 'active') {
                    $notification = send_member_approval_notifications($pdo, $member_id, $importChannel);
                    if ($notification['type'] === 'warning') {
                        $errors[] = "Linha $rowNumber: " . $notification['message'];
                    }
                }

                $updated_count++;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errors[] = "Linha $rowNumber: Erro ao atualizar membro ID $member_id: " . $e->getMessage();
            }

        // ----------------------------------------------------
        // CASO B: CADASTRAR NOVO MEMBRO (ID em branco / 0)
        // ----------------------------------------------------
        } else {
            if (empty($name)) {
                $errors[] = "Linha $rowNumber: Nome é obrigatório para cadastrar um novo membro.";
                continue;
            }

            if (empty($email)) {
                $emailSlug = !empty($username) ? $username : strtolower(preg_replace('/[^a-z0-9]/i', '', $name));
                $email = $emailSlug . rand(100, 999) . '@ecoral.local';
            }

            if (empty($username)) {
                $usernameParts = explode('@', $email);
                $username = strtolower(preg_replace('/[^a-z0-9]/i', '', $usernameParts[0]));
                if (empty($username)) {
                    $username = 'membro' . rand(1000, 9999);
                }
            }

            $stmtCheckUser = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
            $stmtCheckUser->execute([$username]);
            if ($stmtCheckUser->fetchColumn() > 0) {
                $username = $username . rand(10, 99);
            }

            $stmtCheckEmail = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
            $stmtCheckEmail->execute([$email]);
            if ($stmtCheckEmail->fetchColumn() > 0) {
                $errors[] = "Linha $rowNumber: O e-mail '$email' já está cadastrado para outro membro.";
                continue;
            }

            // Gerar senha aleatória única se não fornecida no arquivo
            $generatedPassword = null;
            if (!empty($password)) {
                $passToHash = $password;
            } else {
                $randomChars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
                $passToHash = '';
                $maxIdx = strlen($randomChars) - 1;
                for ($i = 0; $i < 8; $i++) {
                    $passToHash .= $randomChars[random_int(0, $maxIdx)];
                }
                $generatedPassword = $passToHash;
            }

            $hashedPassword = password_hash($passToHash, PASSWORD_BCRYPT);
            $member_code = get_or_generate_member_code($pdo, $voice_type, $choir_id);

            try {
                $pdo->beginTransaction();
                assert_member_capacity($pdo, $choir_id);
                $stmtIns = $pdo->prepare("INSERT INTO users (choir_id, name, email, phone, voice_type, member_code, username, password, role, status, balance, cpf, rg, address, address_number, address_neighborhood, address_zip_code, address_city, address_state) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'membro', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmtIns->execute([$choir_id, $name, $email, $phone, $voice_type, $member_code, $username, $hashedPassword, $status, $balance, $cpf, $rg, $address, $address_number, $address_neighborhood, $address_zip_code, $address_city, $address_state]);
                $new_member_id = $pdo->lastInsertId();
                $pdo->commit();

                if ($status === 'active') {
                    sync_recurring_billings($pdo, $choir_id, $new_member_id);
                }

                if ($generatedPassword !== null) {
                    $generatedCredentials[] = ['name' => $name, 'username' => $username, 'password' => $generatedPassword];
                }
                $created_count++;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errors[] = "Linha $rowNumber: Erro ao cadastrar novo membro '$name': " . $e->getMessage();
            }
        }
    }

    fclose($fileHandle);

    $msg = "Importação em lote concluída com sucesso! <strong>$updated_count</strong> membro(s) atualizado(s) e <strong>$created_count</strong> novo(s) membro(s) cadastrado(s).";
    
    if (!empty($generatedCredentials)) {
        $msg .= "<br><br><strong>🔑 Senhas aleatórias geradas para novos membros:</strong><ul class='list-disc pl-5 text-xs mt-1 space-y-0.5 font-mono'>";
        foreach (array_slice($generatedCredentials, 0, 15) as $cred) {
            $msg .= "<li>" . htmlspecialchars($cred['name']) . " (Usuário: <strong>" . htmlspecialchars($cred['username']) . "</strong>) &rarr; Senha: <span class='bg-slate-100 dark:bg-slate-800 px-1.5 py-0.5 rounded text-coral-600 dark:text-coral-400 font-bold border border-slate-200 dark:border-slate-700'>" . htmlspecialchars($cred['password']) . "</span></li>";
        }
        if (count($generatedCredentials) > 15) {
            $msg .= "<li>... e mais " . (count($generatedCredentials) - 15) . " novo(s) membro(s).</li>";
        }
        $msg .= "</ul>";
    }

    if (!empty($errors)) {
        $msg .= "<br><br><strong>Alertas/Erros em algumas linhas:</strong><ul class='list-disc pl-5 text-xs mt-1 space-y-0.5'>";
        foreach (array_slice($errors, 0, 10) as $err) {
            $msg .= "<li>" . htmlspecialchars($err) . "</li>";
        }
        if (count($errors) > 10) {
            $msg .= "<li>... e mais " . (count($errors) - 10) . " erro(s).</li>";
        }
        $msg .= "</ul>";
        set_flash_message('warning', $msg);
    } else {
        set_flash_message('info', $msg);
    }

    header("Location: members.php");
    exit;
}

// Carregar corais para dropdown se for superadmin
$choirs = [];
if (is_superadmin()) {
    $choirs = $pdo->query("SELECT id, name FROM choirs ORDER BY name ASC")->fetchAll();
}

// Inserir / Editar
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['new', 'edit'], true)) {
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $voice_type = trim($_POST['voice_type'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $status = trim($_POST['status'] ?? 'active');
    
    $cpf = trim($_POST['cpf'] ?? '');
    $rg = trim($_POST['rg'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $address_number = trim($_POST['address_number'] ?? '');
    $address_neighborhood = trim($_POST['address_neighborhood'] ?? '');
    $address_zip_code = trim($_POST['address_zip_code'] ?? '');
    $address_city = trim($_POST['address_city'] ?? '');
    $address_state = trim($_POST['address_state'] ?? '');
    
    // Tratamento de permissões delegadas ao cantor
    $posted_permissions = $_POST['permissions'] ?? [];
    if (!is_array($posted_permissions)) {
        $posted_permissions = [];
    }
    // Permissões operacionais podem ser delegadas ao cantor
    $allowed_singer_perms = ['manage_schedule', 'manage_files'];
    if (is_superadmin() || $loggedUser['role'] === 'administrador') {
        $allowed_singer_perms[] = 'manage_users';
        $allowed_singer_perms[] = 'manage_financial'; // Permite conceder privilégio financeiro ao membro do coral
    }
    $sanitized_permissions = array_values(array_intersect($posted_permissions, $allowed_singer_perms));
    $permissions_json = !empty($sanitized_permissions) ? json_encode($sanitized_permissions) : null;
    
    // Suporta: hidden da máscara (1234.56), campo display (1.234,56) ou numérico puro
    $balance = parse_currency_input($_POST['balance'] ?? $_POST['balance_display'] ?? '0');
    
    if (is_superadmin()) {
        $choir_id = intval($_POST['choir_id'] ?? 0);
    } else {
        $choir_id = $loggedUser['choir_id'];
    }

    if ($action === 'edit' && $edit_id > 0) {
        $stmtExisting = $pdo->prepare("SELECT choir_id, username FROM users WHERE id = ? AND role = 'membro'");
        $stmtExisting->execute([$edit_id]);
        $existingMember = $stmtExisting->fetch();
        if (!$existingMember) {
            $error = 'Membro não encontrado.';
        } elseif ($username !== $existingMember['username'] && !can_change_username($loggedUser, $existingMember['choir_id'])) {
            $error = 'Apenas o administrador do coral pode alterar o nome de usuário.';
        }
    }
    
    if ($error) {
        // A alteração não autorizada impede o salvamento dos demais campos.
    } elseif (empty($name) || empty($email) || empty($username) || empty($choir_id)) {
        $error = 'Por favor, preencha todos os campos obrigatórios (*).';
    } else {
        // Verificar duplicados
        $stmt = $pdo->prepare("SELECT id FROM users WHERE (email = ? OR username = ?) AND id != ? LIMIT 1");
        $stmt->execute([$email, $username, $edit_id]);
        if ($stmt->fetch()) {
            $error = 'E-mail ou Nome de Usuário já está em uso.';
        } else {
            try {
                if ($action === 'new') {
                    if (empty($password)) {
                        $error = 'A senha é obrigatória para novos membros.';
                    } else {
                        $pdo->beginTransaction();
                        assert_member_capacity($pdo, $choir_id);
                        $member_code = get_or_generate_member_code($pdo, $voice_type, $choir_id);
                        $hashedPassword = password_hash($password, PASSWORD_BCRYPT);
                        $stmt = $pdo->prepare("INSERT INTO users (choir_id, name, email, phone, voice_type, member_code, username, password, role, permissions, status, balance, cpf, rg, address, address_number, address_neighborhood, address_zip_code, address_city, address_state) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'membro', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        $stmt->execute([$choir_id, $name, $email, $phone, $voice_type, $member_code, $username, $hashedPassword, $permissions_json, $status, $balance, $cpf, $rg, $address, $address_number, $address_neighborhood, $address_zip_code, $address_city, $address_state]);
                        $new_member_id = $pdo->lastInsertId();
                        $pdo->commit();
                        if ($status === 'active') {
                            sync_recurring_billings($pdo, $choir_id, $new_member_id);
                        }
                        set_flash_message('success', "Membro '$name' cadastrado com sucesso.");
                        header("Location: members.php");
                        exit;
                    }
                } elseif ($action === 'edit' && $edit_id > 0) {
                    // Verificar se pertence ao mesmo coral
                    if (!is_superadmin()) {
                        $stmtCheck = $pdo->prepare("SELECT choir_id FROM users WHERE id = ?");
                        $stmtCheck->execute([$edit_id]);
                        if ($stmtCheck->fetchColumn() != $loggedUser['choir_id']) {
                            set_flash_message('error', 'Acesso negado.');
                            header("Location: members.php");
                            exit;
                        }
                    }
                    
                    // Buscar dados antigos para ver se voice_type ou choir_id mudou, ou se não tem código
                    $stmtOld = $pdo->prepare("SELECT choir_id, voice_type, member_code, status FROM users WHERE id = ?");
                    $stmtOld->execute([$edit_id]);
                    $old_member = $stmtOld->fetch();
                    if (!$old_member) throw new Exception('Membro não encontrado.');
                    $approvalChannel = (string)($_POST['notification_channel'] ?? '');
                    if ($old_member['status'] === 'pending' && $status === 'active') {
                        if (!hash_equals($_SESSION['members_approval_csrf'], (string)($_POST['approval_csrf'] ?? '')) || !member_approval_channel_valid($approvalChannel)) {
                            throw new Exception('Confirme a aprovação e escolha como avisar o membro.');
                        }
                        if (($approvalChannel === 'whatsapp' || $approvalChannel === 'both') && !member_approval_whatsapp_available($pdo, $choir_id, $phone)) {
                            throw new Exception('WhatsApp indisponível: confira o telefone do membro e a configuração da API do coral.');
                        }
                    }
                    if ((int)$old_member['choir_id'] !== $choir_id) {
                        $pdo->beginTransaction();
                        assert_member_capacity($pdo, $choir_id);
                    }
                    
                    $member_code = $old_member['member_code'];
                    if (!$member_code || $old_member['choir_id'] != $choir_id || $old_member['voice_type'] != $voice_type) {
                        $member_code = get_or_generate_member_code($pdo, $voice_type, $choir_id, $edit_id);
                    }
                    
                    if (!empty($password)) {
                        $hashedPassword = password_hash($password, PASSWORD_BCRYPT);
                        $stmt = $pdo->prepare("UPDATE users SET choir_id = ?, name = ?, email = ?, phone = ?, voice_type = ?, member_code = ?, username = ?, password = ?, permissions = ?, status = ?, balance = ?, cpf = ?, rg = ?, address = ?, address_number = ?, address_neighborhood = ?, address_zip_code = ?, address_city = ?, address_state = ? WHERE id = ?");
                        $stmt->execute([$choir_id, $name, $email, $phone, $voice_type, $member_code, $username, $hashedPassword, $permissions_json, $status, $balance, $cpf, $rg, $address, $address_number, $address_neighborhood, $address_zip_code, $address_city, $address_state, $edit_id]);
                    } else {
                        $stmt = $pdo->prepare("UPDATE users SET choir_id = ?, name = ?, email = ?, phone = ?, voice_type = ?, member_code = ?, username = ?, permissions = ?, status = ?, balance = ?, cpf = ?, rg = ?, address = ?, address_number = ?, address_neighborhood = ?, address_zip_code = ?, address_city = ?, address_state = ? WHERE id = ?");
                        $stmt->execute([$choir_id, $name, $email, $phone, $voice_type, $member_code, $username, $permissions_json, $status, $balance, $cpf, $rg, $address, $address_number, $address_neighborhood, $address_zip_code, $address_city, $address_state, $edit_id]);
                    }
                    if ($pdo->inTransaction()) $pdo->commit();
                    if ($status === 'active') {
                        sync_recurring_billings($pdo, $choir_id, $edit_id);
                    }
                    if ($old_member['status'] === 'pending' && $status === 'active') {
                        $notification = send_member_approval_notifications($pdo, $edit_id, $approvalChannel);
                        set_flash_message($notification['type'], $notification['message']);
                    } else {
                        set_flash_message('success', "Membro '$name' atualizado com sucesso.");
                    }
                    header("Location: members.php");
                    exit;
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = $e instanceof PDOException ? 'Erro ao salvar membro: ' . $e->getMessage() : $e->getMessage();
            }
        }
    }
}

// Ações rápidas (Aprovar / Excluir)
if ($action === 'approve') {
    try {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('Confirme a aprovação pela lista de membros.');
        if (!hash_equals($_SESSION['members_approval_csrf'], (string)($_POST['approval_csrf'] ?? ''))) throw new Exception('Sessão expirada. Atualize a página e tente novamente.');
        $approvalChannel = (string)($_POST['notification_channel'] ?? '');
        if (!member_approval_channel_valid($approvalChannel)) throw new Exception('Selecione como deseja avisar o membro.');
        $approveId = filter_var($_POST['member_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$approveId) throw new Exception('Membro inválido.');
        $stmtMember = $pdo->prepare("SELECT choir_id, status, phone, email FROM users WHERE id = ? AND role = 'membro'");
        $stmtMember->execute([$approveId]);
        $member = $stmtMember->fetch();
        if (!$member) {
            set_flash_message('error', 'Membro não encontrado.');
        } elseif (!is_superadmin() && $member['choir_id'] != $loggedUser['choir_id']) {
            set_flash_message('error', 'Acesso negado.');
        } elseif ($member['status'] !== 'pending') {
            set_flash_message('info', 'Este membro já foi aprovado.');
        } else {
            if (($approvalChannel === 'whatsapp' || $approvalChannel === 'both') && !member_approval_whatsapp_available($pdo, $member['choir_id'], $member['phone'])) {
                throw new Exception('WhatsApp indisponível: confira o telefone do membro e a configuração da API do coral.');
            }
            $stmt = $pdo->prepare("UPDATE users SET status = 'active' WHERE id = ? AND role = 'membro' AND status = 'pending'");
            $stmt->execute([$approveId]);
            if ($stmt->rowCount() > 0) {
                sync_recurring_billings($pdo, $member['choir_id'], $approveId);
                $notification = send_member_approval_notifications($pdo, $approveId, $approvalChannel);
                set_flash_message($notification['type'], $notification['message']);
            } else {
                set_flash_message('info', 'Este membro já foi aprovado.');
            }
        }
    } catch (Throwable $e) {
        set_flash_message('error', $e instanceof PDOException ? 'Erro ao aprovar membro: ' . $e->getMessage() : $e->getMessage());
    }
    header("Location: members.php");
    exit;
}

if ($action === 'delete' && $edit_id > 0) {
    try {
        if (!is_superadmin()) {
            $stmtCheck = $pdo->prepare("SELECT choir_id FROM users WHERE id = ?");
            $stmtCheck->execute([$edit_id]);
            if ($stmtCheck->fetchColumn() != $loggedUser['choir_id']) {
                set_flash_message('error', 'Acesso negado.');
                header("Location: members.php");
                exit;
            }
        }
        
        $pdo->beginTransaction();
        $stmtMember = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'membro' FOR UPDATE");
        $stmtMember->execute([$edit_id]);
        if (!$stmtMember->fetchColumn()) {
            throw new RuntimeException('Membro não encontrado.');
        }
        transfer_shared_files_before_user_delete($pdo, [$edit_id]);
        $stmt = $pdo->prepare("DELETE FROM users WHERE id = ? AND role = 'membro'");
        $stmt->execute([$edit_id]);
        $pdo->commit();
        set_flash_message('success', 'Membro removido com sucesso.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        set_flash_message('error', 'Erro ao excluir membro: ' . $e->getMessage());
    }
    header("Location: members.php");
    exit;
}

// Buscar dados se for edição
$member_data = null;
if ($action === 'edit' && $edit_id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ? AND role = 'membro'");
    $stmt->execute([$edit_id]);
    $member_data = $stmt->fetch();
    if (!$member_data) {
        set_flash_message('error', 'Membro não encontrado.');
        header("Location: members.php");
        exit;
    }
    if (!is_superadmin() && $member_data['choir_id'] != $loggedUser['choir_id']) {
        set_flash_message('error', 'Acesso negado.');
        header("Location: members.php");
        exit;
    }
}

// Listar membros (cantores) com busca e paginação
$members = [];
$total_records = 0;
$limit_param = $_GET['limit'] ?? '15';
$show_all = ($limit_param === 'all' || $limit_param === '0' || $limit_param === '9999');

if ($show_all) {
    $limit = 999999;
    $page = 1;
    $offset = 0;
} else {
    $limit = max(1, intval($limit_param));
    $page = max(1, intval($_GET['page'] ?? 1));
    $offset = ($page - 1) * $limit;
}
$search = trim($_GET['search'] ?? '');
$filter_choir_id = is_superadmin() ? max(0, (int)($_GET['choir_id'] ?? 0)) : (int)$loggedUser['choir_id'];
$choir_query = is_superadmin() && $filter_choir_id > 0 ? '&choir_id=' . $filter_choir_id : '';

if ($action === 'list') {
    try {
        $params = [];
        $where_clauses = ["u.role = 'membro'"];
        
        if (!is_superadmin()) {
            $where_clauses[] = "u.choir_id = :logged_choir_id";
            $params[':logged_choir_id'] = $loggedUser['choir_id'];
        } elseif ($filter_choir_id > 0) {
            $where_clauses[] = "u.choir_id = :filter_choir_id";
            $params[':filter_choir_id'] = $filter_choir_id;
        }
        
        if (!empty($search)) {
            $where_clauses[] = "(u.name LIKE :search 
                                OR u.email LIKE :search 
                                OR u.voice_type LIKE :search 
                                OR u.member_code LIKE :search 
                                OR c.name LIKE :search)";
            $params[':search'] = '%' . $search . '%';
        }
        
        $where_sql = implode(' AND ', $where_clauses);
        
        // Obter contagem total
        $count_sql = "SELECT COUNT(*) FROM users u 
                      LEFT JOIN choirs c ON u.choir_id = c.id 
                      WHERE $where_sql";
        $stmtCount = $pdo->prepare($count_sql);
        $stmtCount->execute($params);
        $total_records = intval($stmtCount->fetchColumn());
        
        // Obter registros paginados
        $select_sql = "SELECT u.*, c.name as choir_name FROM users u 
                       LEFT JOIN choirs c ON u.choir_id = c.id 
                       WHERE $where_sql 
                       ORDER BY u.status DESC, u.id DESC 
                       LIMIT $limit OFFSET $offset";
        $stmtSelect = $pdo->prepare($select_sql);
        $stmtSelect->execute($params);
        $members = $stmtSelect->fetchAll();
    } catch (PDOException $e) {
        $error = 'Erro ao buscar membros: ' . $e->getMessage();
    }
}

$whatsappReadyChoirs = $pdo->query("SELECT choir_id FROM choir_whatsapp_settings WHERE endpoint_url <> '' AND api_key <> ''")->fetchAll(PDO::FETCH_COLUMN);

require_once __DIR__ . '/layout_header.php';
?>

<div class="flex justify-between items-center mb-6">
    <div>
        <h1 class="text-2xl font-bold font-outfit text-slate-900 dark:text-white flex items-center gap-2">
            <span>🎤</span> Cantores (Membros)
        </h1>
        <p class="text-xs text-slate-500 dark:text-slate-400">
            Administração dos cantores do coral, aprovação de auto-cadastros e gerenciamento de saldos.
        </p>
    </div>
    
    <?php if ($action === 'list'): ?>
        <!-- Ações no Desktop (telas médias e grandes) -->
        <div class="hidden md:flex items-center gap-2 flex-wrap justify-end">
            <?php if ($show_all): ?>
                <a href="members.php?limit=15<?= !empty($search) ? '&search=' . urlencode($search) : '' ?><?= $choir_query ?>"
                   class="px-3.5 py-2 bg-slate-100 hover:bg-slate-200 dark:bg-slate-700 dark:hover:bg-slate-600 text-slate-700 dark:text-white font-semibold rounded-lg text-xs transition-all flex items-center gap-1.5"
                   title="Voltar para exibição paginada (15 por página)">
                    <span>📄</span> <span>Paginar (15 p/ pág.)</span>
                </a>
            <?php else: ?>
                <a href="members.php?limit=all<?= !empty($search) ? '&search=' . urlencode($search) : '' ?><?= $choir_query ?>"
                   class="px-3.5 py-2 bg-indigo-600 hover:bg-indigo-700 text-white font-semibold rounded-lg text-xs shadow-sm transition-all flex items-center gap-1.5"
                   title="Exibir todos os cantores em uma única lista sem paginação (para embarque)">
                    <span>👁️</span> <span>Ver Todos (Sem Paginação)</span>
                </a>
            <?php endif; ?>
            <button type="button" onclick="submitBoardingForm()" 
                    class="px-3.5 py-2 bg-rose-600 hover:bg-rose-700 text-white font-semibold rounded-lg text-xs shadow-sm transition-all flex items-center gap-1.5"
                    title="Emitir Lista de Embarque em PDF dos cantores assinalados">
                <span>🚌</span> <span>Lista de Embarque (PDF)</span>
            </button>
            <a href="members.php?action=export<?= $choir_query ?>"
               class="px-3.5 py-2 bg-emerald-600 hover:bg-emerald-700 text-white font-semibold rounded-lg text-xs shadow-sm transition-all flex items-center gap-1.5"
               title="Exportar cantores atuais para planilha Excel/CSV">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                </svg>
                <span>Exportar Excel</span>
            </a>
            <button type="button" onclick="openImportModal()" 
                    class="px-3.5 py-2 bg-indigo-600 hover:bg-indigo-700 text-white font-semibold rounded-lg text-xs shadow-sm transition-all flex items-center gap-1.5"
                    title="Importar planilha de membros em lote">
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                </svg>
                <span>Importar em Lote</span>
            </button>
            <a href="members.php?action=new" 
               class="px-3.5 py-2 bg-coral-500 hover:bg-coral-600 text-white font-semibold rounded-lg text-xs shadow-md transition-all flex items-center gap-1.5">
                <span>+</span> Novo Cantor
            </a>
        </div>

        <!-- Ações no Mobile (Menu Dropdown compacto) -->
        <div class="flex md:hidden items-center gap-2">
            <!-- Botão principal de ação rápida -->
            <a href="members.php?action=new" 
               class="px-3 py-2 bg-coral-500 hover:bg-coral-600 text-white font-bold rounded-xl text-xs shadow-md transition-all flex items-center gap-1.5 whitespace-nowrap">
                <span>+</span> Cantor
            </a>

            <!-- Menu Dropdown para ações secundárias -->
            <div class="relative" id="mobile-actions-dropdown-container">
                <button type="button" 
                        onclick="toggleMobileActionsDropdown(event)" 
                        id="mobile-actions-btn"
                        class="px-3 py-2 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700/60 font-semibold rounded-xl text-xs shadow-sm transition-all flex items-center gap-1.5"
                        aria-expanded="false" 
                        aria-haspopup="true">
                    <span>⚡ Ações</span>
                    <svg class="w-4 h-4 transition-transform duration-200" id="mobile-actions-arrow" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                    </svg>
                </button>

                <div id="mobile-actions-menu" 
                     class="hidden absolute right-0 mt-2 w-64 bg-white dark:bg-slate-800 rounded-2xl shadow-xl border border-slate-100 dark:border-slate-700/60 py-2 z-50 divide-y divide-slate-100 dark:divide-slate-700/40">
                    <div class="px-3 py-2 text-[10px] font-bold uppercase tracking-wider text-slate-400">
                        Ferramentas & Exportação
                    </div>
                    
                    <div class="py-1">
                        <?php if ($show_all): ?>
                            <a href="members.php?limit=15<?= !empty($search) ? '&search=' . urlencode($search) : '' ?><?= $choir_query ?>"
                               class="flex items-center gap-2.5 px-3.5 py-2.5 text-xs text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700/50 transition-colors">
                                <span class="text-sm">📄</span>
                                <div>
                                    <span class="font-semibold block">Paginar Cantores</span>
                                    <span class="text-[10px] text-slate-400">Voltar a 15 por página</span>
                                </div>
                            </a>
                        <?php else: ?>
                            <a href="members.php?limit=all<?= !empty($search) ? '&search=' . urlencode($search) : '' ?><?= $choir_query ?>"
                               class="flex items-center gap-2.5 px-3.5 py-2.5 text-xs text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700/50 transition-colors">
                                <span class="text-sm">👁️</span>
                                <div>
                                    <span class="font-semibold block">Ver Todos sem Paginação</span>
                                    <span class="text-[10px] text-slate-400">Exibir lista completa</span>
                                </div>
                            </a>
                        <?php endif; ?>

                        <button type="button" 
                                onclick="submitBoardingForm(); closeMobileActionsDropdown();" 
                                class="w-full text-left flex items-center gap-2.5 px-3.5 py-2.5 text-xs text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/20 transition-colors">
                            <span class="text-sm">🚌</span>
                            <div>
                                <span class="font-semibold block">Lista de Embarque (PDF)</span>
                                <span class="text-[10px] text-slate-400">Exportar selecionados</span>
                            </div>
                        </button>
                    </div>

                    <div class="py-1">
                        <a href="members.php?action=export<?= $choir_query ?>"
                           class="flex items-center gap-2.5 px-3.5 py-2.5 text-xs text-emerald-600 dark:text-emerald-400 hover:bg-emerald-50 dark:hover:bg-emerald-950/20 transition-colors">
                            <span class="text-sm">📊</span>
                            <div>
                                <span class="font-semibold block">Exportar Planilha Excel</span>
                                <span class="text-[10px] text-slate-400">Download em .csv</span>
                            </div>
                        </a>

                        <button type="button" 
                                onclick="openImportModal(); closeMobileActionsDropdown();" 
                                class="w-full text-left flex items-center gap-2.5 px-3.5 py-2.5 text-xs text-indigo-600 dark:text-indigo-400 hover:bg-indigo-50 dark:hover:bg-indigo-950/20 transition-colors">
                            <span class="text-sm">📥</span>
                            <div>
                                <span class="font-semibold block">Importar em Lote</span>
                                <span class="text-[10px] text-slate-400">Enviar planilha de membros</span>
                            </div>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    <?php else: ?>
        <a href="members.php" 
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
            <?= $action === 'edit' ? 'Editar Cadastro de Cantor' : 'Cadastrar Novo Cantor' ?>
        </h2>
        
        <form id="member_form" action="members.php?action=<?= $action ?><?= $action === 'edit' ? '&id=' . $edit_id : '' ?>" method="POST" class="space-y-4" data-pending="<?= $action === 'edit' && ($member_data['status'] ?? '') === 'pending' ? '1' : '0' ?>">
            <input type="hidden" name="approval_csrf" value="<?= htmlspecialchars($_SESSION['members_approval_csrf']) ?>">
            <input type="hidden" name="notification_channel" id="member_notification_channel" value="">
            
            <?php if (is_superadmin()): ?>
                <div>
                    <label for="choir_id" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Vincular ao Coral *</label>
                    <select name="choir_id" id="choir_id" required
                            class="w-full px-3 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                        <option value="">Selecione...</option>
                        <?php foreach ($choirs as $c): ?>
                            <option value="<?= $c['id'] ?>" <?= isset($member_data['choir_id']) && $member_data['choir_id'] == $c['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($c['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label for="name" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Nome Completo *</label>
                    <input type="text" name="name" id="name" required value="<?= htmlspecialchars($member_data['name'] ?? '') ?>"
                           class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all"
                           placeholder="Ex: Roberto Silva">
                </div>
                <div>
                    <label for="voice_type" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Naipe / Tipo de Voz</label>
                    <select name="voice_type" id="voice_type"
                            class="w-full px-3 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                        <option value="">Não sei / Indefinido</option>
                        <option value="Soprano" <?= isset($member_data['voice_type']) && $member_data['voice_type'] === 'Soprano' ? 'selected' : '' ?>>Soprano</option>
                        <option value="Contralto" <?= isset($member_data['voice_type']) && $member_data['voice_type'] === 'Contralto' ? 'selected' : '' ?>>Contralto</option>
                        <option value="Tenor" <?= isset($member_data['voice_type']) && $member_data['voice_type'] === 'Tenor' ? 'selected' : '' ?>>Tenor</option>
                        <option value="Baixo" <?= isset($member_data['voice_type']) && $member_data['voice_type'] === 'Baixo' ? 'selected' : '' ?>>Baixo</option>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label for="email" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">E-mail *</label>
                    <input type="email" name="email" id="email" required value="<?= htmlspecialchars($member_data['email'] ?? '') ?>"
                           class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all"
                           placeholder="roberto@email.com">
                </div>
                <div>
                    <label for="phone" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Telefone</label>
                    <input type="text" name="phone" id="phone" value="<?= htmlspecialchars($member_data['phone'] ?? '') ?>"
                           class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all"
                           placeholder="(11) 99999-9999">
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 pt-4 border-t border-slate-100 dark:border-slate-700/50">
                <div>
                    <label for="status" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Status do Cadastro</label>
                    <select name="status" id="status" required
                            class="w-full px-3 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                        <option value="active" <?= isset($member_data['status']) && $member_data['status'] === 'active' ? 'selected' : '' ?>>Ativo (Liberado)</option>
                        <option value="pending" <?= isset($member_data['status']) && $member_data['status'] === 'pending' ? 'selected' : '' ?>>Pendente de Aprovação</option>
                    </select>
                </div>
                <div>
                    <label for="balance" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Saldo em Conta (R$)</label>
                    <input type="text" inputmode="numeric" name="balance" id="balance"
                           data-currency-mask data-allow-zero="true"
                           data-initial-value="<?= htmlspecialchars($member_data['balance'] ?? '0.00') ?>"
                           class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all"
                           placeholder="0,00">
                </div>
            </div>

            <!-- Seção de Documentação -->
            <div class="pt-4 border-t border-slate-100 dark:border-slate-700/50">
                <h3 class="text-xs font-bold text-slate-400 uppercase tracking-wider mb-3">Documentação</h3>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label for="cpf" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">CPF</label>
                        <input type="text" name="cpf" id="cpf" value="<?= htmlspecialchars($member_data['cpf'] ?? '') ?>" placeholder="000.000.000-00"
                               class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                    </div>
                    <div>
                        <label for="rg" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Identidade (RG)</label>
                        <input type="text" name="rg" id="rg" value="<?= htmlspecialchars($member_data['rg'] ?? '') ?>" placeholder="Número da identidade"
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
                        <input type="text" name="address_zip_code" id="address_zip_code" value="<?= htmlspecialchars($member_data['address_zip_code'] ?? '') ?>" placeholder="00000-000"
                               class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                    </div>
                    <div class="md:col-span-2">
                        <label for="address" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Endereço Completo (Rua/Avenida)</label>
                        <input type="text" name="address" id="address" value="<?= htmlspecialchars($member_data['address'] ?? '') ?>" placeholder="Rua, Avenida, etc."
                               class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                    </div>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label for="address_number" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Número</label>
                        <input type="text" name="address_number" id="address_number" value="<?= htmlspecialchars($member_data['address_number'] ?? '') ?>" placeholder="Ex: 123, Apto 4"
                               class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                    </div>
                    <div>
                        <label for="address_neighborhood" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Bairro</label>
                        <input type="text" name="address_neighborhood" id="address_neighborhood" value="<?= htmlspecialchars($member_data['address_neighborhood'] ?? '') ?>" placeholder="Ex: Centro"
                               class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                    </div>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div class="md:col-span-2">
                        <label for="address_city" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Cidade</label>
                        <input type="text" name="address_city" id="address_city" value="<?= htmlspecialchars($member_data['address_city'] ?? '') ?>" placeholder="Ex: São Paulo"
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
                                $selected = (isset($member_data['address_state']) && $member_data['address_state'] === $uf) ? 'selected' : '';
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
                    <input type="text" name="username" id="username" required value="<?= htmlspecialchars($member_data['username'] ?? '') ?>" <?= $action === 'edit' && !can_change_username($loggedUser, $member_data['choir_id'] ?? null) ? 'readonly' : '' ?>
                           class="w-full px-3.5 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all"
                           placeholder="robertosilva">
                    <?php if ($action === 'edit' && !can_change_username($loggedUser, $member_data['choir_id'] ?? null)): ?><span class="mt-1 block text-[10px] text-slate-500">Só o administrador deste coral pode alterar o nome de usuário.</span><?php endif; ?>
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

            <!-- Seção de Permissões Especiais Delegadas ao Cantor -->
            <?php 
                $active_singer_perms = isset($member_data) ? user_permissions($member_data) : [];
            ?>
            <div class="pt-4 border-t border-slate-100 dark:border-slate-700/50">
                <div class="flex items-center justify-between mb-2">
                    <div>
                        <h3 class="text-xs font-bold text-slate-700 dark:text-slate-200 uppercase tracking-wider">Permissões Especiais Delegadas ao Cantor</h3>
                        <p class="text-[11px] text-slate-400">Permita que este cantor ajude na administração de tarefas específicas do coral.</p>
                    </div>
                    <span class="text-[10px] px-2 py-0.5 rounded-full bg-indigo-50 dark:bg-indigo-950/40 text-indigo-600 dark:text-indigo-400 font-bold">Delegação</span>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mt-3">
                    <!-- Agendamentos -->
                    <label class="flex items-start p-3 rounded-xl border border-slate-200 dark:border-slate-700/60 hover:border-coral-400 dark:hover:border-coral-500 bg-slate-50/50 dark:bg-slate-900/40 cursor-pointer transition-colors">
                        <input type="checkbox" name="permissions[]" value="manage_schedule"
                               <?= in_array('manage_schedule', $active_singer_perms) ? 'checked' : '' ?>
                               class="w-4 h-4 mt-0.5 rounded text-coral-500 border-slate-300 focus:ring-coral-500 dark:bg-slate-900 dark:border-slate-700">
                        <div class="ml-3 text-xs">
                            <span class="font-bold text-slate-800 dark:text-white flex items-center gap-1.5">
                                <span>📅</span> Cuidar da Agenda de Ensaios/Eventos
                            </span>
                            <span class="block text-[11px] text-slate-400 mt-0.5">Criar novos agendamentos e acompanhar presenças do coral.</span>
                        </div>
                    </label>

                    <!-- Arquivos -->
                    <label class="flex items-start p-3 rounded-xl border border-slate-200 dark:border-slate-700/60 hover:border-coral-400 dark:hover:border-coral-500 bg-slate-50/50 dark:bg-slate-900/40 cursor-pointer transition-colors">
                        <input type="checkbox" name="permissions[]" value="manage_files"
                               <?= in_array('manage_files', $active_singer_perms) ? 'checked' : '' ?>
                               class="w-4 h-4 mt-0.5 rounded text-coral-500 border-slate-300 focus:ring-coral-500 dark:bg-slate-900 dark:border-slate-700">
                        <div class="ml-3 text-xs">
                            <span class="font-bold text-slate-800 dark:text-white flex items-center gap-1.5">
                                <span>📂</span> Envio & Gestão de Arquivos/Partituras
                            </span>
                            <span class="block text-[11px] text-slate-400 mt-0.5">Subir partituras, áudios e guias de naipes para o coral.</span>
                        </div>
                    </label>

                    <?php if (is_superadmin() || $loggedUser['role'] === 'administrador'): ?>
                    <!-- Usuários / Membros -->
                    <label class="flex items-start p-3 rounded-xl border border-slate-200 dark:border-slate-700/60 hover:border-coral-400 dark:hover:border-coral-500 bg-slate-50/50 dark:bg-slate-900/40 cursor-pointer transition-colors">
                        <input type="checkbox" name="permissions[]" value="manage_users"
                               <?= in_array('manage_users', $active_singer_perms) ? 'checked' : '' ?>
                               class="w-4 h-4 mt-0.5 rounded text-coral-500 border-slate-300 focus:ring-coral-500 dark:bg-slate-900 dark:border-slate-700">
                        <div class="ml-3 text-xs">
                            <span class="font-bold text-slate-800 dark:text-white flex items-center gap-1.5">
                                <span>👥</span> Gestão de Cantores & Usuários
                            </span>
                            <span class="block text-[11px] text-slate-400 mt-0.5">Aprovar e cadastrar novos cantores deste coral.</span>
                        </div>
                    </label>

                    <!-- Gestão Financeira -->
                    <label class="flex items-start p-3 rounded-xl border border-amber-200 dark:border-amber-800/40 bg-amber-50/30 dark:bg-amber-950/10 hover:border-amber-400 cursor-pointer transition-colors">
                        <input type="checkbox" name="permissions[]" value="manage_financial"
                               <?= in_array('manage_financial', $active_singer_perms) ? 'checked' : '' ?>
                               class="w-4 h-4 mt-0.5 rounded text-amber-600 border-slate-300 focus:ring-amber-500 dark:bg-slate-900 dark:border-slate-700">
                        <div class="ml-3 text-xs">
                            <span class="font-bold text-slate-800 dark:text-white flex items-center gap-1.5">
                                <span>💰</span> Privilégio Financeiro do Coral
                                <span class="text-[9px] px-1.5 py-0.2 rounded bg-amber-100 dark:bg-amber-900/40 text-amber-800 dark:text-amber-300 font-bold uppercase">Financeiro</span>
                            </span>
                            <span class="block text-[11px] text-slate-400 mt-0.5">Criar mensalidades, aprovar comprovantes e consultar caixa do coral.</span>
                        </div>
                    </label>
                    <?php endif; ?>
                </div>
            </div>
            
            <div class="flex justify-end gap-2 pt-4">
                <a href="members.php"
                   class="px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300 font-semibold text-xs hover:bg-slate-50 dark:hover:bg-slate-900/50 transition-colors">
                    Cancelar
                </a>
                <button type="submit"
                        class="px-4 py-2.5 rounded-lg bg-coral-500 hover:bg-coral-600 text-white font-semibold text-xs shadow-md transition-colors">
                    <?= $action === 'edit' ? 'Salvar Alterações' : 'Criar Cantor' ?>
                </button>
            </div>
        </form>
    </div>

<!-- ==============================================
     LISTA DE CANTORAS E CANTORES (MEMBROS)
     ============================================== -->
<?php else: ?>
    <!-- Painel de Filtros e Busca -->
    <div class="bg-white dark:bg-slate-800 rounded-2xl p-5 shadow-sm border border-slate-100 dark:border-slate-700/50 mb-6">
        <form action="members.php" method="GET" class="flex flex-col sm:flex-row gap-4 items-center justify-between">
            <div class="w-full sm:max-w-md relative">
                <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" 
                       placeholder="Pesquise por nome, email, naipe, id..." 
                       class="w-full pl-10 pr-4 py-2.5 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-coral-500 dark:text-white transition-all">
                <span class="absolute left-3.5 top-3.5 text-slate-400 dark:text-slate-500 text-sm">🔍</span>
            </div>
            <?php if (is_superadmin()): ?>
                <label class="w-full sm:w-auto text-xs font-semibold text-slate-600 dark:text-slate-300" for="filter_choir_id">
                    Coral
                    <select name="choir_id" id="filter_choir_id" onchange="this.form.submit()" class="mt-1 w-full min-w-[170px] rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-2 text-xs dark:border-slate-700 dark:bg-slate-900 dark:text-white">
                        <option value="">Todos os corais</option>
                        <?php foreach ($choirs as $c): ?>
                            <option value="<?= (int)$c['id'] ?>" <?= $filter_choir_id === (int)$c['id'] ? 'selected' : '' ?>><?= htmlspecialchars($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
            
            <div class="flex items-center gap-2 w-full sm:w-auto justify-end">
                <div class="flex items-center gap-1.5 text-xs text-slate-500 dark:text-slate-400">
                    <label for="limit_select" class="font-semibold whitespace-nowrap">Exibir:</label>
                    <select name="limit" id="limit_select" onchange="this.form.submit()" class="px-2.5 py-2 text-xs bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none dark:text-white cursor-pointer font-semibold">
                        <option value="15" <?= $limit_param == '15' ? 'selected' : '' ?>>15 por página</option>
                        <option value="50" <?= $limit_param == '50' ? 'selected' : '' ?>>50 por página</option>
                        <option value="100" <?= $limit_param == '100' ? 'selected' : '' ?>>100 por página</option>
                        <option value="all" <?= $show_all ? 'selected' : '' ?>>Todos (Sem Paginação)</option>
                    </select>
                </div>
                <?php if (!empty($search) || $show_all || (is_superadmin() && $filter_choir_id > 0)): ?>
                    <a href="members.php" 
                       class="px-4 py-2 bg-slate-100 hover:bg-slate-200 dark:bg-slate-700 dark:hover:bg-slate-600 text-slate-700 dark:text-white font-semibold text-xs rounded-lg transition-colors">
                        Limpar
                    </a>
                <?php endif; ?>
                <button type="submit" 
                        class="px-4 py-2 bg-coral-500 hover:bg-coral-600 text-white font-semibold text-xs rounded-lg transition-colors shadow-sm">
                    Buscar
                </button>
            </div>
        </form>
        <p class="mt-3 text-xs text-slate-500 dark:text-slate-400">Para selecionar membros de várias páginas, escolha “Todos (Sem Paginação)” e use a caixa no cabeçalho da tabela. A exclusão aceita até 1.000 membros por vez.</p>
    </div>

    <!-- Ações para os membros selecionados na tabela -->
    <div id="boarding_action_bar" class="hidden mb-4 p-3.5 rounded-xl bg-gradient-to-r from-rose-500 to-coral-600 text-white shadow-md flex flex-col sm:flex-row items-center justify-between gap-3 transition-all">
        <div class="flex items-center gap-2 text-xs md:text-sm font-bold">
            <span>Selecionados: <strong id="selected_count_badge" class="bg-white/20 px-2 py-0.5 rounded-md text-white">0</strong> cantor(es)</span>
        </div>
        <div class="flex flex-wrap items-center justify-center gap-2">
            <button type="button" onclick="deselectAllMembers()" class="px-3 py-1.5 bg-white/20 hover:bg-white/30 text-white font-bold rounded-lg text-xs transition-all">
                Desmarcar Todos
            </button>
            <button type="button" onclick="submitBoardingForm()" class="px-4 py-1.5 bg-white text-rose-600 hover:bg-rose-50 font-extrabold rounded-lg text-xs shadow transition-all flex items-center gap-1.5">
                📄 Emitir Lista de Embarque (PDF)
            </button>
            <button type="button" onclick="submitBulkDelete()" class="px-4 py-1.5 bg-red-900 hover:bg-red-950 text-white font-extrabold rounded-lg text-xs shadow transition-all">
                Excluir selecionados
            </button>
        </div>
    </div>

    <form id="boarding_form" action="boarding-pdf.php" method="POST" target="_blank">
        <div class="bg-white dark:bg-slate-800 rounded-2xl shadow-sm border border-slate-100 dark:border-slate-700/50 overflow-hidden">
            <?php if (empty($members)): ?>
                <div class="text-center py-12 text-slate-400">
                    Nenhum cantor cadastrado. Clique em "+ Novo Cantor" para começar ou divulgue o link "Cadastre-se" no login.
                </div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-100 dark:divide-slate-700/50">
                        <thead class="bg-slate-50 dark:bg-slate-900/60">
                            <tr>
                                <th class="px-4 py-3 text-center text-xs font-semibold text-slate-500 uppercase tracking-wider w-10">
                                    <input type="checkbox" id="select_all_members_cb" onchange="toggleSelectAllMembers(this)" class="w-4 h-4 rounded text-coral-500 border-slate-300 focus:ring-coral-500 dark:bg-slate-900 dark:border-slate-700 cursor-pointer" title="Assinalar / Desmarcar os membros desta página">
                                </th>
                                <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Cantor</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Contato / Naipe</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Coral</th>
                                <th class="px-6 py-3 text-center text-xs font-semibold text-slate-500 uppercase tracking-wider">Saldo</th>
                                <th class="px-6 py-3 text-center text-xs font-semibold text-slate-500 uppercase tracking-wider">Status</th>
                                <th class="px-6 py-3 text-right text-xs font-semibold text-slate-500 uppercase tracking-wider">Ações</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-700/30">
                            <?php foreach ($members as $m): ?>
                                <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50">
                                    <td class="px-4 py-4 whitespace-nowrap text-center">
                                        <input type="checkbox" name="member_ids[]" value="<?= $m['id'] ?>" data-choir-id="<?= (int)$m['choir_id'] ?>" onchange="updateBoardingBar()" class="member-select-cb w-4 h-4 rounded text-coral-500 border-slate-300 focus:ring-coral-500 dark:bg-slate-900 dark:border-slate-700 cursor-pointer">
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-semibold text-slate-800 dark:text-white">
                                        <div class="flex items-center gap-1.5 flex-wrap">
                                            <span><?= htmlspecialchars($m['name']) ?></span>
                                            <?php 
                                                $m_perms = user_permissions($m);
                                                if (in_array('manage_financial', $m_perms)): 
                                            ?>
                                                <span class="text-[9px] px-1.5 py-0.5 rounded font-bold bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300" title="Possui Privilégio Financeiro no Coral">
                                                    💰 Financeiro
                                                </span>
                                            <?php elseif (in_array('manage_users', $m_perms) || in_array('manage_schedule', $m_perms) || in_array('manage_files', $m_perms)): ?>
                                                <span class="text-[9px] px-1.5 py-0.5 rounded font-bold bg-indigo-100 text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-300" title="Possui Funções Administrativas Delegadas">
                                                    ⭐ Auxiliar
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="text-[10px] text-slate-400 font-mono mt-1 flex items-center gap-1 select-none">
                                            <span>Código:</span>
                                            <?php if (!empty($m['member_code'])): ?>
                                                <span class="inline-flex items-center gap-1 cursor-pointer bg-slate-50 hover:bg-slate-100 dark:bg-slate-900/60 dark:hover:bg-slate-900 text-[10px] text-slate-600 dark:text-slate-300 font-mono px-1.5 py-0.5 rounded border border-slate-200 dark:border-slate-700/50 transition-all active:scale-95" 
                                                      onclick="copyToClipboard('<?= htmlspecialchars($m['member_code']) ?>', this)"
                                                      title="Clique para copiar o código">
                                                    <span class="code-text"><?= htmlspecialchars($m['member_code']) ?></span>
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-2.5 w-2.5 text-slate-400 copy-icon" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" />
                                                    </svg>
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-2.5 w-2.5 text-emerald-500 check-icon hidden" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                                                    </svg>
                                                </span>
                                            <?php else: ?>
                                                <span class="text-slate-400 dark:text-slate-500">Não gerado</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-500">
                                        <div><?= htmlspecialchars($m['email']) ?></div>
                                        <div class="text-xs text-slate-400">
                                            <?= htmlspecialchars($m['phone'] ?? '-') ?> | 
                                            <span class="font-semibold text-coral-500"><?= htmlspecialchars($m['voice_type'] ?? 'Indefinido') ?></span>
                                        </div>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-500">
                                        <?= htmlspecialchars($m['choir_name'] ?? 'Sem Coral') ?>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-center text-sm font-bold text-emerald-500">
                                        <?= format_currency($m['balance']) ?>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-center text-xs">
                                        <span class="px-2.5 py-0.5 rounded-full font-semibold capitalize
                                            <?= $m['status'] === 'active' ? 'bg-green-100 text-green-800 dark:bg-green-950/20 dark:text-green-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-950/20 dark:text-amber-300 animate-pulse' ?>">
                                            <?= $m['status'] === 'active' ? 'Ativo' : 'Pendente' ?>
                                        </span>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-right text-xs font-medium space-x-2">
                                        <?php if ((is_superadmin() || (is_impersonating() && is_superadmin(get_original_user()))) && $m['id'] != $loggedUser['id']): ?>
                                            <a href="impersonate.php?action=start&id=<?= $m['id'] ?>" class="text-indigo-500 hover:text-indigo-600 font-bold">Usar como</a>
                                        <?php endif; ?>
                                        <?php if ($m['status'] === 'pending'): ?>
                                            <button type="button" onclick="openApprovalModal(this)" data-member-id="<?= (int)$m['id'] ?>" data-member-name="<?= htmlspecialchars($m['name'], ENT_QUOTES, 'UTF-8') ?>" data-member-email="<?= htmlspecialchars($m['email'], ENT_QUOTES, 'UTF-8') ?>" data-member-phone="<?= htmlspecialchars($m['phone'] ?? '', ENT_QUOTES, 'UTF-8') ?>" data-choir-id="<?= (int)$m['choir_id'] ?>" class="text-green-500 hover:text-green-600 font-bold">Aprovar</button>
                                        <?php endif; ?>
                                        <a href="members.php?action=edit&id=<?= $m['id'] ?>" class="text-coral-500 hover:text-coral-600 font-bold">Editar</a>
                                        <a href="members.php?action=delete&id=<?= $m['id'] ?>" onclick="return confirm('Deseja realmente excluir este cantor? Todas as suas cobranças e histórico serão apagados permanentemente.')" class="text-red-500 hover:text-red-600 font-bold">Excluir</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </form>
    <form id="bulk_delete_form" action="members.php?action=bulk_delete" method="POST" class="hidden">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['members_bulk_csrf']) ?>">
        <input type="hidden" name="choir_id" value="<?= $filter_choir_id ?>">
        <div id="bulk_delete_ids"></div>
    </form>
            
            <!-- Paginação -->
            <?php if ($show_all): ?>
                <div class="px-6 py-4 bg-slate-50 dark:bg-slate-900/60 border-t border-slate-100 dark:border-slate-700/40 flex flex-col sm:flex-row items-center justify-between gap-4 text-xs">
                    <div class="text-slate-500 dark:text-slate-400 text-center sm:text-left font-semibold">
                        Exibindo <span class="font-bold text-slate-700 dark:text-slate-300"><?= count($members) ?></span> cantores na mesma tela (sem paginação).
                    </div>
                    <div>
                        <a href="members.php?limit=15<?= !empty($search) ? '&search=' . urlencode($search) : '' ?><?= $choir_query ?>" class="text-coral-500 hover:text-coral-600 font-bold">
                            Reativar Paginação (15 por pág.)
                        </a>
                    </div>
                </div>
            <?php else:
                $total_pages = ceil($total_records / $limit);
                if ($total_pages > 1):
            ?>
                <div class="px-6 py-4 bg-slate-50 dark:bg-slate-900/60 border-t border-slate-100 dark:border-slate-700/40 flex flex-col sm:flex-row items-center justify-between gap-4 text-xs">
                    <div class="text-slate-500 dark:text-slate-400 text-center sm:text-left">
                        Mostrando <span class="font-bold text-slate-700 dark:text-slate-300"><?= min($total_records, $offset + 1) ?></span> a 
                        <span class="font-bold text-slate-700 dark:text-slate-300"><?= min($total_records, $offset + count($members)) ?></span> de 
                        <span class="font-bold text-slate-700 dark:text-slate-300"><?= $total_records ?></span> cantores
                    </div>
                    
                    <div class="flex items-center gap-1.5 flex-wrap justify-center">
                        <!-- Botão Anterior -->
                        <?php if ($page > 1): ?>
                            <a href="members.php?page=<?= $page - 1 ?><?= !empty($search) ? '&search=' . urlencode($search) : '' ?><?= $limit_param != '15' ? '&limit=' . urlencode($limit_param) : '' ?><?= $choir_query ?>"
                               class="px-3 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 font-bold transition-all text-slate-600 dark:text-slate-300">
                                Anterior
                            </a>
                        <?php else: ?>
                            <span class="px-3 py-1.5 rounded-lg border border-slate-100 dark:border-slate-800 text-slate-300 dark:text-slate-600 font-bold select-none cursor-not-allowed">
                                Anterior
                            </span>
                        <?php endif; ?>
                        
                        <!-- Páginas Numéricas -->
                        <?php
                        $range = 2;
                        for ($i = 1; $i <= $total_pages; $i++):
                            if ($i == 1 || $i == $total_pages || ($i >= $page - $range && $i <= $page + $range)):
                                if ($i == $page):
                        ?>
                                    <span class="px-3 py-1.5 rounded-lg bg-coral-500 text-white font-bold transition-all">
                                        <?= $i ?>
                                    </span>
                        <?php   else: ?>
                                    <a href="members.php?page=<?= $i ?><?= !empty($search) ? '&search=' . urlencode($search) : '' ?><?= $limit_param != '15' ? '&limit=' . urlencode($limit_param) : '' ?><?= $choir_query ?>"
                                       class="px-3 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-600 dark:text-slate-300 font-bold transition-all">
                                        <?= $i ?>
                                    </a>
                        <?php
                                endif;
                            elseif (($i == 2 && $page - $range > 2) || ($i == $total_pages - 1 && $page + $range < $total_pages - 1)):
                        ?>
                                <span class="px-2 text-slate-400 select-none">...</span>
                        <?php
                            endif;
                        endfor;
                        ?>
                        
                        <!-- Botão Próximo -->
                        <?php if ($page < $total_pages): ?>
                            <a href="members.php?page=<?= $page + 1 ?><?= !empty($search) ? '&search=' . urlencode($search) : '' ?><?= $limit_param != '15' ? '&limit=' . urlencode($limit_param) : '' ?><?= $choir_query ?>"
                               class="px-3 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 hover:bg-slate-100 dark:hover:bg-slate-800 font-bold transition-all text-slate-600 dark:text-slate-300">
                                Próxima
                            </a>
                        <?php else: ?>
                            <span class="px-3 py-1.5 rounded-lg border border-slate-100 dark:border-slate-800 text-slate-300 dark:text-slate-600 font-bold select-none cursor-not-allowed">
                                Próxima
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
            <?php endif; ?>
    </div>
<?php endif; ?>

<script>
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

function copyToClipboard(text, element) {
    if (!navigator.clipboard) {
        // Fallback para navegadores antigos
        var textArea = document.createElement("textarea");
        textArea.value = text;
        textArea.style.position = "fixed";  // evitar rolagem
        document.body.appendChild(textArea);
        textArea.focus();
        textArea.select();
        try {
            document.execCommand('copy');
            showCopiedState(element);
        } catch (err) {
            console.error('Erro ao copiar código: ', err);
        }
        document.body.removeChild(textArea);
        return;
    }
    
    navigator.clipboard.writeText(text).then(function() {
        showCopiedState(element);
    }, function(err) {
        console.error('Erro ao copiar código: ', err);
    });
}

function showCopiedState(element) {
    const copyIcon = element.querySelector('.copy-icon');
    const checkIcon = element.querySelector('.check-icon');
    const codeText = element.querySelector('.code-text');
    
    if (copyIcon && checkIcon && codeText) {
        const originalText = codeText.textContent;
        codeText.textContent = 'Copiado!';
        element.classList.add('bg-emerald-50', 'dark:bg-emerald-950/20', 'border-emerald-200', 'dark:border-emerald-900/30');
        element.classList.remove('bg-slate-50', 'hover:bg-slate-100', 'dark:bg-slate-900/60', 'dark:hover:bg-slate-900', 'border-slate-200', 'dark:border-slate-700/50');
        copyIcon.classList.add('hidden');
        checkIcon.classList.remove('hidden');
        
        setTimeout(function() {
            codeText.textContent = originalText;
            element.classList.remove('bg-emerald-50', 'dark:bg-emerald-950/20', 'border-emerald-200', 'dark:border-emerald-900/30');
            element.classList.add('bg-slate-50', 'hover:bg-slate-100', 'dark:bg-slate-900/60', 'dark:hover:bg-slate-900', 'border-slate-200', 'dark:border-slate-700/50');
            copyIcon.classList.remove('hidden');
            checkIcon.classList.add('hidden');
        }, 1500);
    }
}
</script>

<div id="approval-modal" class="fixed inset-0 z-[60] hidden overflow-y-auto" role="dialog" aria-modal="true" aria-labelledby="approval-modal-title">
    <div class="min-h-screen flex items-center justify-center p-4">
        <div class="fixed inset-0 bg-slate-900/75 backdrop-blur-sm" onclick="closeApprovalModal()"></div>
        <div class="relative w-full max-w-md rounded-2xl bg-white dark:bg-slate-800 shadow-2xl border border-slate-100 dark:border-slate-700 p-6">
            <h2 id="approval-modal-title" class="text-lg font-bold font-outfit text-slate-900 dark:text-white">Aprovar cadastro</h2>
            <p class="mt-2 text-sm text-slate-600 dark:text-slate-300">Ativar <strong id="approval-member-name"></strong> e avisar pelo canal escolhido:</p>
            <form id="approval_form" action="members.php?action=approve" method="POST" class="mt-5 space-y-3">
                <input type="hidden" name="approval_csrf" value="<?= htmlspecialchars($_SESSION['members_approval_csrf']) ?>">
                <input type="hidden" name="member_id" id="approval_member_id">
                <label class="flex items-center gap-3 rounded-xl border border-slate-200 dark:border-slate-700 p-3 cursor-pointer text-sm text-slate-700 dark:text-slate-200">
                    <input type="radio" name="notification_channel" value="email" checked class="text-coral-500">
                    E-mail <span id="approval-email" class="ml-auto text-xs text-slate-400 truncate max-w-[45%]"></span>
                </label>
                <label id="approval-whatsapp-option" class="flex items-center gap-3 rounded-xl border border-slate-200 dark:border-slate-700 p-3 cursor-pointer text-sm text-slate-700 dark:text-slate-200">
                    <input type="radio" name="notification_channel" value="whatsapp" class="text-coral-500">
                    WhatsApp <span id="approval-phone" class="ml-auto text-xs text-slate-400"></span>
                </label>
                <label id="approval-both-option" class="flex items-center gap-3 rounded-xl border border-slate-200 dark:border-slate-700 p-3 cursor-pointer text-sm text-slate-700 dark:text-slate-200">
                    <input type="radio" name="notification_channel" value="both" class="text-coral-500">
                    E-mail e WhatsApp
                </label>
                <p id="approval-whatsapp-help" class="hidden text-xs text-amber-700 dark:text-amber-300">Para usar WhatsApp, informe um telefone com DDD e configure a API no coral.</p>
                <div class="flex justify-end gap-2 pt-3">
                    <button type="button" onclick="closeApprovalModal()" class="px-4 py-2 rounded-lg border border-slate-200 dark:border-slate-700 text-sm text-slate-700 dark:text-slate-200">Cancelar</button>
                    <button type="submit" class="px-4 py-2 rounded-lg bg-green-600 hover:bg-green-700 text-white text-sm font-semibold">Aprovar e avisar</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ==============================================
     MODAL DE IMPORTAÇÃO EM LOTE VIA PLANILHA
     ============================================== -->
<div id="import-modal" class="fixed inset-0 z-50 hidden overflow-y-auto" aria-labelledby="modal-title" role="dialog" aria-modal="true">
    <div class="flex items-center justify-center min-h-screen px-4 pt-4 pb-20 text-center sm:block sm:p-0">
        <!-- Backdrop -->
        <div class="fixed inset-0 bg-slate-900/75 backdrop-blur-sm transition-opacity" onclick="closeImportModal()"></div>

        <!-- Conteúdo do Modal -->
        <span class="hidden sm:inline-block sm:align-middle sm:h-screen" aria-hidden="true">&#8203;</span>
        <div class="inline-block align-bottom bg-white dark:bg-slate-800 rounded-2xl text-left overflow-hidden shadow-2xl transform transition-all sm:my-8 sm:align-middle sm:max-w-lg sm:w-full border border-slate-100 dark:border-slate-700/50">
            
            <div class="bg-slate-50 dark:bg-slate-900/80 px-6 py-4 border-b border-slate-100 dark:border-slate-700/50 flex items-center justify-between">
                <h3 class="text-base font-bold font-outfit text-slate-800 dark:text-white flex items-center gap-2">
                    <span class="text-indigo-500">📤</span> Importação de Membros em Lote
                </h3>
                <button type="button" onclick="closeImportModal()" class="text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 transition-colors">
                    <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>

            <form action="members.php?action=import" method="POST" enctype="multipart/form-data" class="p-6 space-y-5">
                <input type="hidden" name="approval_csrf" value="<?= htmlspecialchars($_SESSION['members_approval_csrf']) ?>">
                
                <!-- Informações e Regras de Importação -->
                <div class="p-3.5 bg-indigo-50 dark:bg-indigo-950/30 border border-indigo-100 dark:border-indigo-900/50 rounded-xl text-xs text-indigo-900 dark:text-indigo-200 space-y-2">
                    <div class="font-bold flex items-center gap-1 text-indigo-700 dark:text-indigo-300">
                        <span>ℹ️</span> Regras de Processamento:
                    </div>
                    <ul class="list-disc pl-4 space-y-1 text-[11px] leading-relaxed">
                        <li><strong>Sobrescrever dados existentes:</strong> Se a coluna <code>ID do Membro</code> estiver preenchida no arquivo, os dados do membro cadastrado serão atualizados.</li>
                        <li><strong>Cadastrar novo membro:</strong> Se a coluna <code>ID do Membro</code> estiver em branco e a <code>ID do Coral</code> estiver preenchida, um novo membro será cadastrado.</li>
                        <li>Formatos aceitos: arquivos <code>.csv</code> exportados do Excel, Google Sheets ou gerados pelo eCoral.</li>
                    </ul>
                </div>

                <?php if (is_superadmin() && !empty($choirs)): ?>
                    <div>
                        <label for="default_choir_id" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">
                            Coral Padrão (para linhas sem ID de Coral)
                        </label>
                        <select name="default_choir_id" id="default_choir_id"
                                class="w-full px-3 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:text-white transition-all">
                            <option value="">Selecione...</option>
                            <?php foreach ($choirs as $c): ?>
                                <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>

                <div>
                    <label for="import_notification_channel" class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Avisar membros ativados pela importação</label>
                    <select name="notification_channel" id="import_notification_channel" required class="w-full px-3 py-2 text-sm bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg dark:text-white">
                        <option value="email">Por e-mail</option>
                        <option value="whatsapp">Por WhatsApp</option>
                        <option value="both">Por e-mail e WhatsApp</option>
                    </select>
                </div>

                <!-- Upload Dropzone -->
                <div>
                    <label class="block text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">
                        Selecione a Planilha (.csv) *
                    </label>
                    <div class="mt-1 flex justify-center px-6 pt-5 pb-6 border-2 border-slate-300 dark:border-slate-700 border-dashed rounded-xl hover:border-indigo-500 transition-colors bg-slate-50/50 dark:bg-slate-900/40 cursor-pointer"
                         onclick="document.getElementById('import_file').click()">
                        <div class="space-y-1 text-center">
                            <svg class="mx-auto h-10 w-10 text-slate-400" stroke="currentColor" fill="none" viewBox="0 0 48 48" aria-hidden="true">
                                <path d="M28 8H12a4 4 0 00-4 4v20a4 4 0 004 4h24a4 4 0 004-4V20L28 8z" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                <path d="M28 8v12h12" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                            <div class="flex text-xs text-slate-600 dark:text-slate-400 justify-center">
                                <span class="font-semibold text-indigo-600 dark:text-indigo-400 hover:underline">Clique para escolher</span>
                                <span class="pl-1">ou arraste o arquivo aqui</span>
                            </div>
                            <p class="text-[10px] text-slate-400" id="file-name-display">Arquivos .csv separados por ';' ou ','</p>
                        </div>
                    </div>
                    <input type="file" name="import_file" id="import_file" accept=".csv, .txt, .tsv" required class="hidden" onchange="updateFileNameDisplay(this)">
                </div>

                <!-- Botão para Baixar Modelo Limpo -->
                <div class="flex items-center justify-between text-xs pt-2 border-t border-slate-100 dark:border-slate-700/50">
                    <span class="text-slate-500 dark:text-slate-400">Precisa da estrutura correta?</span>
                    <a href="members.php?action=download_template" 
                       class="text-indigo-600 dark:text-indigo-400 font-semibold hover:underline flex items-center gap-1">
                        <span>📥</span> Baixar Planilha Modelo
                    </a>
                </div>

                <!-- Ações -->
                <div class="flex justify-end gap-2 pt-3">
                    <button type="button" onclick="closeImportModal()"
                            class="px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-300 font-semibold text-xs hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors">
                        Cancelar
                    </button>
                    <button type="submit" id="btn-submit-import"
                            class="px-4 py-2.5 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white font-semibold text-xs shadow-md transition-colors flex items-center gap-1.5">
                        <span>🚀</span> Processar Importação
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
const approvalReadyChoirs = new Set(<?= json_encode(array_map('intval', $whatsappReadyChoirs)) ?>);
let approvalEditForm = null;
let approvalReturnFocus = null;

function approvalPhoneValid(phone) {
    let digits = String(phone || '').replace(/\D/g, '');
    if (digits.length === 10 || digits.length === 11) digits = '55' + digits;
    return /^55\d{10,11}$/.test(digits);
}

function openApprovalModal(source, editForm = null) {
    const modal = document.getElementById('approval-modal');
    const form = document.getElementById('approval_form');
    if (!modal || !form) return;
    approvalEditForm = editForm;
    approvalReturnFocus = document.activeElement;
    const data = source.dataset;
    document.getElementById('approval_member_id').value = data.memberId || '';
    document.getElementById('approval-member-name').textContent = data.memberName || 'este membro';
    document.getElementById('approval-email').textContent = data.memberEmail || '';
    document.getElementById('approval-phone').textContent = data.memberPhone || '';
    const whatsappReady = approvalReadyChoirs.has(Number(data.choirId)) && approvalPhoneValid(data.memberPhone);
    for (const value of ['whatsapp', 'both']) {
        const radio = form.querySelector('input[value="' + value + '"]');
        radio.disabled = !whatsappReady;
        radio.closest('label').classList.toggle('opacity-50', !whatsappReady);
        radio.closest('label').classList.toggle('cursor-not-allowed', !whatsappReady);
    }
    form.querySelector('input[value="email"]').checked = true;
    document.getElementById('approval-whatsapp-help').classList.toggle('hidden', whatsappReady);
    modal.classList.remove('hidden');
    document.body.classList.add('overflow-hidden');
    form.querySelector('input[value="email"]').focus();
}

function closeApprovalModal() {
    document.getElementById('approval-modal').classList.add('hidden');
    document.body.classList.remove('overflow-hidden');
    approvalEditForm = null;
    if (approvalReturnFocus) approvalReturnFocus.focus();
}

document.getElementById('approval_form')?.addEventListener('submit', function(event) {
    if (!approvalEditForm) return;
    event.preventDefault();
    approvalEditForm.querySelector('#member_notification_channel').value = this.querySelector('input[name="notification_channel"]:checked').value;
    approvalEditForm.submit();
});

document.getElementById('member_form')?.addEventListener('submit', function(event) {
    if (this.dataset.pending !== '1' || this.querySelector('#status').value !== 'active') return;
    event.preventDefault();
    const choirSelect = this.querySelector('#choir_id');
    openApprovalModal({dataset: {
        memberId: <?= (int)$edit_id ?>,
        memberName: this.querySelector('#name').value,
        memberEmail: this.querySelector('#email').value,
        memberPhone: this.querySelector('#phone').value,
        choirId: choirSelect ? choirSelect.value : <?= (int)($member_data['choir_id'] ?? 0) ?>
    }}, this);
});

document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape' && !document.getElementById('approval-modal').classList.contains('hidden')) closeApprovalModal();
});

function openImportModal() {
    const modal = document.getElementById('import-modal');
    if (modal) modal.classList.remove('hidden');
}

function closeImportModal() {
    const modal = document.getElementById('import-modal');
    if (modal) modal.classList.add('hidden');
}

function updateFileNameDisplay(input) {
    const display = document.getElementById('file-name-display');
    if (input.files && input.files.length > 0) {
        display.textContent = '📄 ' + input.files[0].name + ' (' + (input.files[0].size / 1024).toFixed(1) + ' KB)';
        display.classList.add('text-indigo-600', 'dark:text-indigo-400', 'font-bold');
    } else {
        display.textContent = "Arquivos .csv separados por ';' ou ','";
        display.classList.remove('text-indigo-600', 'dark:text-indigo-400', 'font-bold');
    }
}

function toggleSelectAllMembers(master) {
    const cbs = document.querySelectorAll('.member-select-cb');
    cbs.forEach(cb => cb.checked = master.checked);
    updateBoardingBar();
}

function deselectAllMembers() {
    const master = document.getElementById('select_all_members_cb');
    if (master) master.checked = false;
    const cbs = document.querySelectorAll('.member-select-cb');
    cbs.forEach(cb => cb.checked = false);
    updateBoardingBar();
}

function updateBoardingBar() {
    const checked = document.querySelectorAll('.member-select-cb:checked');
    const all = document.querySelectorAll('.member-select-cb');
    const master = document.getElementById('select_all_members_cb');
    const bar = document.getElementById('boarding_action_bar');
    const badge = document.getElementById('selected_count_badge');
    const count = checked.length;
    if (master) {
        master.checked = all.length > 0 && count === all.length;
        master.indeterminate = count > 0 && count < all.length;
    }
    
    if (badge) badge.innerText = count;
    if (bar) {
        if (count > 0) {
            bar.classList.remove('hidden');
        } else {
            bar.classList.add('hidden');
        }
    }
}

function submitBulkDelete() {
    const checked = Array.from(document.querySelectorAll('.member-select-cb:checked'));
    if (checked.length === 0) {
        alert('Selecione pelo menos um membro para excluir.');
        return;
    }
    if (checked.length > 1000) {
        alert('Selecione no máximo 1.000 membros por exclusão.');
        return;
    }
    const form = document.getElementById('bulk_delete_form');
    const choirId = form.elements['choir_id'].value;
    if (!choirId || checked.some(cb => cb.dataset.choirId !== choirId)) {
        alert('Filtre a lista por um único coral antes de excluir os membros selecionados.');
        return;
    }
    if (!confirm(`Excluir permanentemente ${checked.length} membro(s) deste coral? As cobranças e o histórico vinculados também serão apagados.`)) return;

    const container = document.getElementById('bulk_delete_ids');
    container.replaceChildren();
    checked.forEach(cb => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'member_ids[]';
        input.value = cb.value;
        container.appendChild(input);
    });
    form.submit();
}

function submitBoardingForm() {
    const checked = document.querySelectorAll('.member-select-cb:checked');
    if (checked.length === 0) {
        alert('Por favor, assinale pelo menos um membro na lista abaixo para gerar a Lista de Embarque em PDF.');
        return;
    }
    const ids = Array.from(checked).map(cb => cb.value);
    const url = 'boarding-pdf.php?ids=' + ids.join(',');
    window.open(url, '_blank');
}

/* Mobile Actions Dropdown */
function toggleMobileActionsDropdown(e) {
    if (e) e.stopPropagation();
    const menu = document.getElementById('mobile-actions-menu');
    const btn = document.getElementById('mobile-actions-btn');
    const arrow = document.getElementById('mobile-actions-arrow');
    if (!menu) return;
    
    const isHidden = menu.classList.contains('hidden');
    if (isHidden) {
        menu.classList.remove('hidden');
        if (btn) btn.setAttribute('aria-expanded', 'true');
        if (arrow) arrow.classList.add('rotate-180');
    } else {
        menu.classList.add('hidden');
        if (btn) btn.setAttribute('aria-expanded', 'false');
        if (arrow) arrow.classList.remove('rotate-180');
    }
}

function closeMobileActionsDropdown() {
    const menu = document.getElementById('mobile-actions-menu');
    const btn = document.getElementById('mobile-actions-btn');
    const arrow = document.getElementById('mobile-actions-arrow');
    if (menu && !menu.classList.contains('hidden')) {
        menu.classList.add('hidden');
        if (btn) btn.setAttribute('aria-expanded', 'false');
        if (arrow) arrow.classList.remove('rotate-180');
    }
}

document.addEventListener('click', function(event) {
    const container = document.getElementById('mobile-actions-dropdown-container');
    if (container && !container.contains(event.target)) {
        closeMobileActionsDropdown();
    }
});
</script>

<?php
require_once __DIR__ . '/layout_footer.php';
?>
