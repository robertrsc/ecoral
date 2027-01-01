<?php
require_once __DIR__ . '/config.php';
require_login();

$receiptId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
if (!$receiptId || $receiptId < 1) {
    http_response_code(404);
    exit('Comprovante não encontrado.');
}

$viewer = get_logged_user();
$stmt = $pdo->prepare('SELECT r.member_id, r.filename, payer.choir_id AS payer_choir_id
                       FROM receipts r JOIN users payer ON payer.id = r.member_id
                       WHERE r.id = ?');
$stmt->execute([$receiptId]);
$receipt = $stmt->fetch();

if (!$receipt) {
    http_response_code(404);
    exit('Comprovante não encontrado.');
}

$canView = is_superadmin() || (int) $receipt['member_id'] === (int) $viewer['id'];
if (!$canView && is_admin_user() && (int) $receipt['payer_choir_id'] === (int) $viewer['choir_id']) {
    $canView = true;
}
if (!$canView) {
    // O titular da cobrança e a administração do coral também podem consultar
    // o comprovante que originou sua baixa, mesmo se outro membro o enviou.
    $stmtLinked = $pdo->prepare('SELECT 1 FROM receipt_billing_items rbi
                                 JOIN member_billing mb ON mb.id = rbi.member_billing_id
                                 JOIN users beneficiary ON beneficiary.id = mb.member_id
                                 WHERE rbi.receipt_id = ?
                                   AND (beneficiary.id = ? OR (? = 1 AND beneficiary.choir_id = ?))
                                 LIMIT 1');
    $stmtLinked->execute([$receiptId, $viewer['id'], is_admin_user() ? 1 : 0, $viewer['choir_id']]);
    $canView = (bool) $stmtLinked->fetchColumn();
}

if (!$canView) {
    http_response_code(403);
    exit('Acesso negado.');
}

$filename = (string) $receipt['filename'];
if (!preg_match('/\A[a-zA-Z0-9_.-]+\.(?:pdf|png|jpe?g)\z/i', $filename)) {
    http_response_code(404);
    exit('Arquivo do comprovante não encontrado.');
}
$path = __DIR__ . '/uploads/' . $filename;
if (!is_file($path) || !is_readable($path)) {
    http_response_code(404);
    exit('Arquivo do comprovante não encontrado.');
}

$extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
$contentTypes = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg'];
header('Content-Type: ' . $contentTypes[$extension]);
header('Content-Disposition: inline; filename="comprovante-' . sprintf('%06d', $receiptId) . '.' . $extension . '"');
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
session_write_close();
readfile($path);
