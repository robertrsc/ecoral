<?php
require_once __DIR__ . '/file_ownership.php';

function orphaned_shared_files(PDO $pdo, string $storageRoot, int $choirId): array {
    if ($choirId <= 0) return [];
    $directory = $storageRoot . '/' . $choirId;
    if (!is_dir($directory) || !is_readable($directory)) return [];

    $stmt = $pdo->prepare('SELECT filename FROM shared_files WHERE choir_id = ?');
    $stmt->execute([$choirId]);
    $registered = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    $files = [];
    foreach (new DirectoryIterator($directory) as $entry) {
        if ($entry->isDot() || !$entry->isFile() || $entry->isLink() || !$entry->isReadable()) continue;
        $filename = $entry->getFilename();
        if (!preg_match('/\Afile_[A-Za-z0-9._-]+\.(pdf|txt|jpe?g|png|bmp|mp4|webm|mp3|ogg|wav|m4a)\z/i', $filename)
            || isset($registered[$filename])) continue;
        $size = $entry->getSize();
        if ($size < 0 || $size > 2147483647) continue;
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $files[] = [
            'filename' => $filename,
            'file_type' => $extension,
            'file_size' => $size,
            'suggested_title' => 'Arquivo recuperado (' . strtoupper($extension) . ')'
        ];
    }
    usort($files, fn($a, $b) => strcmp($a['filename'], $b['filename']));
    return $files;
}

function recover_orphaned_shared_file(PDO $pdo, string $storageRoot, int $choirId, string $filename, string $title, string $targetType = 'admin_only'): int {
    $title = trim($title);
    if ($choirId <= 0 || $title === '' || mb_strlen($title) > 255 || !in_array($targetType, ['admin_only', 'all'], true)) {
        throw new InvalidArgumentException('Informe um coral, um título de até 255 caracteres e um público válidos.');
    }
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id FROM choirs WHERE id = ?');
        $stmt->execute([$choirId]);
        if (!$stmt->fetchColumn()) throw new RuntimeException('Coral não encontrado.');

        $orphan = null;
        foreach (orphaned_shared_files($pdo, $storageRoot, $choirId) as $candidate) {
            if ($candidate['filename'] === $filename) {
                $orphan = $candidate;
                break;
            }
        }
        if (!$orphan) throw new RuntimeException('Arquivo não encontrado ou já cadastrado.');

        [$ownerId, $inherited] = replacement_file_owner($pdo, $choirId);
        $stmt = $pdo->prepare("INSERT INTO shared_files
            (choir_id, title, filename, original_name, file_type, file_size,
             target_type, uploaded_by, owner_inherited)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $choirId, $title, $filename, $filename, $orphan['file_type'],
            $orphan['file_size'], $targetType, $ownerId, $inherited ? 1 : 0
        ]);
        $id = (int)$pdo->lastInsertId();
        if ($ownsTransaction) $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
