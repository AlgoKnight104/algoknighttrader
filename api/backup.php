<?php
declare(strict_types=1);

/**
 * Download data/global.json plus every data/systems/*.json.
 * Image files stay in data/images and are not embedded in this download.
 */

require_once __DIR__ . '/paths.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

try {
    $global = read_json_file(global_path());
    $systems = [];
    $matches = glob(systems_dir() . DIRECTORY_SEPARATOR . '*.json');
    if (is_array($matches)) {
        foreach ($matches as $file) {
            $id = basename($file, '.json');
            if (!is_safe_id($id)) {
                continue;
            }
            $record = read_json_file($file);
            if (is_array($record)) {
                $systems[$id] = $record;
            }
        }
    }
    $payload = [
        'ok' => true,
        'storage' => 'json-files',
        'exported_at' => gmdate(DATE_ATOM),
        'global' => $global,
        'systems' => (object) $systems,
        'images_note' => 'Picture files are stored under data/images/<systemId>/ and are not included in this JSON file.',
    ];
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) {
        throw new RuntimeException('encode failed');
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="the-knight-journal-backup-' . gmdate('Ymd-His') . '.json"');
    echo $json;
} catch (Throwable $err) {
    error_log('[KNIGHT_BACKUP] ' . $err->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Backup failed. Check that data/global.json and data/systems are readable.';
}
