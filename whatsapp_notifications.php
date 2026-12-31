<?php

function whatsapp_default_approval_message() {
    return 'Olá, {nome}! Seu cadastro no coral {coral} foi aprovado. Acesse o eCoral com o usuário {usuario}: {link}';
}

function whatsapp_public_login_url($choirCode) {
    $publicPath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/www/ecoral/members.php')), '/');
    if ($publicPath === '.') $publicPath = '';
    $url = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
        . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $publicPath . '/login.php';
    return $choirCode ? $url . '?code=' . rawurlencode($choirCode) : $url;
}

function whatsapp_format_number($phone) {
    $digits = preg_replace('/\D+/', '', (string)$phone);
    if (strlen($digits) === 10 || strlen($digits) === 11) $digits = '55' . $digits;
    return preg_match('/^55\d{10,11}$/', $digits) ? $digits : null;
}

function whatsapp_endpoint_validation_error($url) {
    if (strlen($url) > 500 || preg_match('/[\x00-\x20\x7f]/', $url)) {
        return 'Informe uma URL HTTPS válida para o endpoint.';
    }
    $parts = parse_url($url);
    if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
        || (isset($parts['port']) && (int)$parts['port'] !== 443)) {
        return 'O endpoint deve ser uma URL HTTPS pública, sem usuário, senha ou fragmento.';
    }
    $host = strtolower($parts['host']);
    if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
        return 'O endpoint deve usar um domínio público.';
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
            ? null : 'O endpoint não pode apontar para uma rede privada.';
    }
    return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        ? null : 'Informe um domínio público válido para o endpoint.';
}

function whatsapp_send_message($endpoint, $apiKey, $phone, $message, &$diagnostic = null) {
    $diagnostic = null;
    if ($diagnostic = whatsapp_endpoint_validation_error($endpoint)) return false;
    $number = whatsapp_format_number($phone);
    if (!$number) {
        $diagnostic = 'O telefone do membro precisa conter DDD e número brasileiro válido.';
        return false;
    }
    if ($apiKey === '' || preg_match('/[\x00-\x1f\x7f]/', $apiKey)) {
        $diagnostic = 'Chave da API inválida.';
        return false;
    }
    if (!function_exists('curl_init')) {
        $diagnostic = 'A extensão cURL do PHP não está disponível.';
        return false;
    }

    $host = parse_url($endpoint, PHP_URL_HOST);
    $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : gethostbynamel($host);
    if (!$addresses) {
        $diagnostic = 'Não foi possível resolver o domínio do endpoint.';
        return false;
    }
    foreach ($addresses as $address) {
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            $diagnostic = 'O endpoint resolveu para uma rede privada ou reservada.';
            return false;
        }
    }

    $handle = curl_init($endpoint);
    $payload = json_encode(['number' => $number, 'body' => $message], JSON_UNESCAPED_UNICODE);
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $apiKey, 'Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_PROXY => '',
        CURLOPT_RESOLVE => [$host . ':443:' . $addresses[0]],
    ]);
    $response = curl_exec($handle);
    $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($handle);
    curl_close($handle);
    if ($response === false) {
        $diagnostic = 'Falha de conexão com a API: ' . substr($curlError, 0, 200);
        return false;
    }
    if ($status < 200 || $status >= 300) {
        $diagnostic = 'A API retornou HTTP ' . $status . '.';
        return false;
    }
    return true;
}

// Retorna null quando o coral ainda não configurou WhatsApp; false quando o envio falha.
function notify_member_approval_whatsapp(PDO $pdo, $memberId, &$diagnostic = null) {
    $diagnostic = null;
    try {
        $stmt = $pdo->prepare("SELECT u.name, u.username, u.phone, c.name AS choir_name, c.code AS choir_code,
                                      w.endpoint_url, w.api_key, w.approval_message
                               FROM users u JOIN choirs c ON c.id = u.choir_id
                               LEFT JOIN choir_whatsapp_settings w ON w.choir_id = c.id
                               WHERE u.id = ? AND u.role = 'membro' AND u.status = 'active'");
        $stmt->execute([$memberId]);
        $member = $stmt->fetch();
    } catch (Throwable $e) {
        $diagnostic = 'Não foi possível consultar a configuração do WhatsApp.';
        error_log('WhatsApp aprovação: ' . $e->getMessage());
        return false;
    }
    if (!$member) {
        $diagnostic = 'Membro aprovado não encontrado.';
        return false;
    }
    if (empty($member['endpoint_url']) || empty($member['api_key'])) return null;

    $body = strtr($member['approval_message'] ?: whatsapp_default_approval_message(), [
        '{nome}' => $member['name'],
        '{coral}' => $member['choir_name'],
        '{usuario}' => $member['username'],
        '{link}' => whatsapp_public_login_url($member['choir_code']),
    ]);
    $sent = whatsapp_send_message($member['endpoint_url'], $member['api_key'], $member['phone'], $body, $diagnostic);
    if (!$sent) error_log('WhatsApp aprovação do membro ' . $memberId . ': ' . $diagnostic);
    return $sent;
}
