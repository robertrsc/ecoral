<?php
// Faturas da plataforma, independentes das cobranças dos cantores.

function generate_plan_invoices(PDO $pdo, ?int $choirId = null): void {
    $sql = "SELECT c.id, c.billing_start_month, c.billing_exempt, p.name AS plan_name, p.monthly_price,
                   (SELECT MAX(i.reference_month) FROM plan_invoices i WHERE i.choir_id = c.id) AS last_invoice_month
            FROM choirs c JOIN plans p ON p.id = c.plan_id";
    $params = [];
    if ($choirId !== null) {
        $sql .= ' WHERE c.id = ?';
        $params[] = $choirId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $insert = $pdo->prepare("INSERT IGNORE INTO plan_invoices
        (choir_id, plan_name, reference_month, amount, due_date, status)
        VALUES (?, ?, ?, ?, ?, ?)");
    $currentMonth = (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))
        ->modify('first day of this month')->setTime(0, 0);
    foreach ($stmt->fetchAll() as $choir) {
        if (!$choir['billing_exempt'] && (float)$choir['monthly_price'] <= 0) continue;
        $start = $choir['billing_start_month']
            ? new DateTimeImmutable($choir['billing_start_month'])
            : $currentMonth;
        $start = $start->modify('first day of this month');
        if ($choir['last_invoice_month']) {
            $nextMonth = (new DateTimeImmutable($choir['last_invoice_month']))->modify('first day of next month');
            if ($nextMonth > $start) $start = $nextMonth;
        }
        for ($month = $start; $month <= $currentMonth; $month = $month->modify('+1 month')) {
            $dueDate = $month->modify('first day of next month')->modify('+9 days');
            $insert->execute([
                $choir['id'], $choir['plan_name'], $month->format('Y-m-d'),
                $choir['billing_exempt'] ? '0.00' : $choir['monthly_price'],
                $dueDate->format('Y-m-d'),
                $choir['billing_exempt'] ? 'waived' : 'open'
            ]);
        }
    }
}
