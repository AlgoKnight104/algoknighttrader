<?php
declare(strict_types=1);

/**
 * JSON store for THE KNIGHT TRADING JOURNAL.
 * Replaces the two MySQL document tables:
 *   journal_global  -> data/global.json
 *   journal_systems -> data/systems/<id>.json
 *
 * GET  -> { ok, empty, global, systems }
 * POST { action:"save", global:{...}, systems:{ id:{...} } }
 * POST { action:"delete", systemId, global:{...} }
 *
 * Raster data URLs are written under data/images/<systemId>/<category>/
 * and replaced with a short relative path. Existing flat paths stay valid.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/paths.php';

function respond(int $code, array $payload): void
{
    if (array_key_exists('systems', $payload) && is_array($payload['systems'])) {
        $payload['systems'] = (object) $payload['systems'];
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo $json === false ? '{"ok":false,"error":"encode failed"}' : $json;
    exit;
}

function ensure_store_dirs(): void
{
    ensure_dir(data_dir());
    ensure_dir(systems_dir());
    ensure_dir(images_dir());
}

function clip_text(string $value): string
{
    $isImage = preg_match('#^(data:image/|data/images/|https?://|blob:)#i', $value) === 1;
    $max = $isImage ? 2500000 : 12000;
    if (strlen($value) <= $max) {
        return $value;
    }
    if ($isImage) {
        throw new InvalidArgumentException('image value too large');
    }
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $max);
    }
    return substr($value, 0, $max);
}

function clean_node($value, int $depth = 0)
{
    if ($depth > 16) {
        throw new InvalidArgumentException('payload too deep');
    }
    if (is_string($value)) {
        return clip_text($value);
    }
    if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
        return $value;
    }
    if (!is_array($value)) {
        throw new InvalidArgumentException('unsupported value');
    }
    if (count($value) > 8000) {
        throw new InvalidArgumentException('too many items');
    }
    $out = [];
    foreach ($value as $key => $child) {
        if (!is_int($key) && !is_string($key)) {
            continue;
        }
        if (is_string($key) && strlen($key) > 80) {
            throw new InvalidArgumentException('key too long');
        }
        $out[$key] = clean_node($child, $depth + 1);
    }
    return $out;
}

function data_url_to_image_path(string $value, string $folder, string $category): ?string
{
    if (!preg_match('#^data:image/(jpeg|jpg|png|webp|gif);base64,#i', $value)) {
        return null;
    }
    $comma = strpos($value, ',');
    if ($comma === false) {
        return null;
    }
    $binary = base64_decode(substr($value, $comma + 1), true);
    if ($binary === false || $binary === '' || raster_extension($binary) === null) {
        return null;
    }
    return store_raster_image($binary, $folder, $category);
}

function extract_images(&$node, string $folder, string $key, int $depth = 0): void
{
    if ($depth > 16) {
        return;
    }
    if (is_string($node)) {
        $stored = data_url_to_image_path($node, $folder, category_for_field($key));
        if ($stored !== null) {
            $node = $stored;
        }
        return;
    }
    if (!is_array($node)) {
        return;
    }
    if ($key === 'systems' && array_is_list($node)) {
        foreach ($node as &$item) {
            $itemFolder = $folder;
            if (is_array($item) && is_safe_id($item['id'] ?? null)) {
                $itemFolder = normalize_system_folder((string) $item['id']);
            }
            extract_images($item, $itemFolder, 'system', $depth + 1);
        }
        unset($item);
        return;
    }
    foreach ($node as $childKey => &$child) {
        extract_images($child, $folder, (string) $childKey, $depth + 1);
    }
    unset($child);
}

function prepare_global(array $global): array
{
    if (isset($global['systems']) && !is_array($global['systems'])) {
        throw new InvalidArgumentException('systems must be a list');
    }
    extract_images($global, 'global', 'global', 0);
    $clean = clean_node($global);
    $clean['initialized'] = true;
    if (array_key_exists('themeMode', $clean)) {
        $clean['themeMode'] = ($clean['themeMode'] === 'day') ? 'day' : 'night';
    }
    if (isset($clean['systems']) && is_array($clean['systems'])) {
        if (count($clean['systems']) > 100) {
            throw new InvalidArgumentException('too many systems');
        }
        $systems = [];
        foreach ($clean['systems'] as $item) {
            if (!is_array($item) || !is_safe_id($item['id'] ?? null)) {
                continue;
            }
            if (is_reserved_image_folder((string) $item['id'])) {
                continue;
            }
            $systems[] = $item;
        }
        $clean['systems'] = array_values($systems);
        $ids = array_column($clean['systems'], 'id');
        $active = $clean['activeSystemId'] ?? '';
        if ($ids && (!is_string($active) || !in_array($active, $ids, true))) {
            $clean['activeSystemId'] = $ids[0];
        }
        if (!$ids) {
            $clean['activeSystemId'] = '';
        }
    }
    return $clean;
}

function prepare_system(array $record, string $id): array
{
    extract_images($record, $id, 'system', 0);
    $clean = clean_node($record);
    $clean['id'] = $id;
    if (isset($clean['trades']) && is_array($clean['trades']) && count($clean['trades']) > 5000) {
        throw new InvalidArgumentException('too many trades');
    }
    return $clean;
}

function read_all_systems(): array
{
    $systems = [];
    $matches = glob(systems_dir() . DIRECTORY_SEPARATOR . '*.json');
    if (!is_array($matches)) {
        return $systems;
    }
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
    return $systems;
}

function delete_system_files_not_in(array $keepIds): void
{
    $matches = glob(systems_dir() . DIRECTORY_SEPARATOR . '*.json');
    if (!is_array($matches)) {
        return;
    }
    foreach ($matches as $file) {
        $id = basename($file, '.json');
        if (!is_safe_id($id) || in_array($id, $keepIds, true)) {
            continue;
        }
        if (is_file($file) && !unlink($file)) {
            throw new RuntimeException('cannot delete system file');
        }
    }
}

function handle_get(): void
{
    ensure_store_dirs();
    $global = read_json_file(global_path());
    $usable = is_array($global) && (
        !empty($global['initialized'])
        || array_key_exists('systems', $global)
        || array_key_exists('updatedAt', $global)
    );
    if (!$usable) {
        respond(200, ['ok' => true, 'empty' => true, 'global' => null, 'systems' => []]);
    }
    respond(200, [
        'ok' => true,
        'empty' => false,
        'global' => $global,
        'systems' => read_all_systems(),
    ]);
}

function read_request_body(): array
{
    $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        if ($length > 0) {
            respond(413, ['ok' => false, 'error' => 'payload ใหญ่เกิน post_max_size ของ PHP']);
        }
        respond(400, ['ok' => false, 'error' => 'empty body']);
    }
    $max = (int) (app_config()['max_request_bytes'] ?? (64 * 1024 * 1024));
    if (strlen($raw) > $max) {
        respond(413, ['ok' => false, 'error' => 'payload too large']);
    }
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        respond(400, ['ok' => false, 'error' => 'invalid json']);
    }
    return $body;
}

function handle_save(array $body): void
{
    ensure_store_dirs();
    $savedGlobal = null;
    $savedSystems = [];
    if (array_key_exists('global', $body)) {
        if (!is_array($body['global'])) {
            respond(400, ['ok' => false, 'error' => 'global must be an object']);
        }
        $savedGlobal = prepare_global($body['global']);
    }
    if (array_key_exists('systems', $body)) {
        if (!is_array($body['systems'])) {
            respond(400, ['ok' => false, 'error' => 'systems must be an object']);
        }
        if (count($body['systems']) > 100) {
            respond(400, ['ok' => false, 'error' => 'too many systems']);
        }
        foreach ($body['systems'] as $id => $record) {
            if (!is_safe_id((string) $id) || is_reserved_image_folder((string) $id) || !is_array($record)) {
                respond(400, ['ok' => false, 'error' => 'invalid system payload']);
            }
            $clean = prepare_system($record, (string) $id);
            write_json_atomic(system_file_path((string) $id), $clean);
            $savedSystems[(string) $id] = $clean;
        }
    }
    if ($savedGlobal === null && count($savedSystems) === 0) {
        respond(400, ['ok' => false, 'error' => 'nothing to save']);
    }
    if ($savedGlobal !== null) {
        write_json_atomic(global_path(), $savedGlobal);
        if (isset($savedGlobal['systems']) && is_array($savedGlobal['systems'])) {
            $keep = array_column($savedGlobal['systems'], 'id');
            delete_system_files_not_in($keep);
        }
    }
    $response = ['ok' => true, 'saved_at' => gmdate(DATE_ATOM), 'systems' => $savedSystems];
    if ($savedGlobal !== null) {
        $response['global'] = $savedGlobal;
    }
    respond(200, $response);
}

function handle_delete(array $body): void
{
    ensure_store_dirs();
    $id = $body['systemId'] ?? '';
    if (!is_safe_id($id)) {
        respond(400, ['ok' => false, 'error' => 'invalid system id']);
    }
    if (!isset($body['global']) || !is_array($body['global'])) {
        respond(400, ['ok' => false, 'error' => 'global required']);
    }
    $global = prepare_global($body['global']);
    $ids = (isset($global['systems']) && is_array($global['systems'])) ? array_column($global['systems'], 'id') : [];
    if (in_array($id, $ids, true)) {
        respond(400, ['ok' => false, 'error' => 'global still contains the deleted system']);
    }
    $file = system_file_path($id);
    if (is_file($file) && !unlink($file)) {
        respond(500, ['ok' => false, 'error' => 'cannot delete system file']);
    }
    write_json_atomic(global_path(), $global);
    respond(200, ['ok' => true, 'global' => $global]);
}

function main(): void
{
    try {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method === 'GET') {
            handle_get();
        }
        if ($method === 'POST') {
            $body = read_request_body();
            $action = is_string($body['action'] ?? null) ? $body['action'] : 'save';
            if ($action === 'delete') {
                handle_delete($body);
            }
            if ($action === 'save') {
                handle_save($body);
            }
            respond(400, ['ok' => false, 'error' => 'unknown action']);
        }
        respond(405, ['ok' => false, 'error' => 'method not allowed']);
    } catch (Throwable $err) {
        respond(500, ['ok' => false, 'error' => $err->getMessage(), 'diagnose_url' => 'api/diagnose.php']);
    }
}

main();
