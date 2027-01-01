<?php

function password_reset_url(array $server, string $token): string {
    // APP_URL, quando definido, é a URL pública da aplicação (inclusive subdiretório).
    if (defined('APP_URL') && trim((string) APP_URL) !== '') {
        $baseUrl = rtrim((string) APP_URL, '/');
    } else {
        $https = !empty($server['HTTPS']) && strtolower((string) $server['HTTPS']) !== 'off';
        $https = $https || (string) ($server['SERVER_PORT'] ?? '') === '443';
        $scheme = $https ? 'https' : 'http';

        // SERVER_NAME vem da configuração do servidor e evita usar um Host arbitrário
        // enviado na requisição para criar links de redefinição de senha.
        $serverName = (string) ($server['SERVER_NAME'] ?? '');
        $requestHost = (string) ($server['HTTP_HOST'] ?? '');
        $host = $serverName !== '' ? $serverName : ($requestHost !== '' ? $requestHost : 'localhost');
        if ($serverName !== '' && preg_match('/\A' . preg_quote($serverName, '/') . ':[0-9]{1,5}\z/i', $requestHost)) {
            $host = $requestHost;
        }
        if (!preg_match('/\A(?:[a-z0-9.-]+|\[[a-f0-9:]+\])(?::[0-9]{1,5})?\z/i', $host)) {
            throw new RuntimeException('Host inválido para o link de recuperação.');
        }

        $scriptPath = str_replace('\\', '/', (string) ($server['SCRIPT_NAME'] ?? '/forgot-password.php'));
        $directory = dirname($scriptPath);
        $publicPath = $directory === '/' || $directory === '.' ? '' : '/' . trim($directory, '/');
        $baseUrl = $scheme . '://' . $host . $publicPath;
    }

    return $baseUrl . '/reset-password.php?token=' . rawurlencode($token);
}

function password_reset_local_debug_enabled(array $server): bool {
    $environment = defined('APP_ENV') ? (string) APP_ENV : '';
    $host = strtolower((string) ($server['SERVER_NAME'] ?? $server['HTTP_HOST'] ?? ''));
    $requestHost = strtolower((string) parse_url('http://' . (string) ($server['HTTP_HOST'] ?? $host), PHP_URL_HOST));
    $publicHost = defined('APP_URL') && trim((string) APP_URL) !== ''
        ? strtolower((string) parse_url((string) APP_URL, PHP_URL_HOST))
        : $host;
    return $environment === 'development'
        && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
        && in_array($requestHost, ['localhost', '127.0.0.1', '[::1]'], true)
        && in_array($publicHost, ['localhost', '127.0.0.1', '[::1]'], true);
}
