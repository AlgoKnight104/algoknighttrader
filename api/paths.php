<?php
declare(strict_types=1);

/**
 * Shared file locations for the JSON journal.
 * journal_global  -> data/global.json
 * journal_systems -> data/systems/<systemId>.json
 * images          -> data/images/<systemId>/<category>/<16-hex>.<ext>
 */

function app_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $loaded = include __DIR__ . '/config.php';
        $cfg = is_array($loaded) ? $loaded : [];
    }
    return $cfg;
}

function data_dir(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'data';
}

function systems_dir(): string
{
    return data_dir() . DIRECTORY_SEPARATOR . 'systems';
}

function images_dir(): string
{
    return data_dir() . DIRECTORY_SEPARATOR . 'images';
}

function global_path(): string
{
    return data_dir() . DIRECTORY_SEPARATOR . 'global.json';
}

function is_safe_id($id): bool
{
    return is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1;
}

function is_reserved_image_folder(string $id): bool
{
    return in_array(strtolower($id), [
        'branding',
        'trade-stats',
        'misc',
        'cover',
        'profile',
        'logo',
        'images',
        'systems',
        'data',
    ], true);
}

function normalize_system_folder($systemId): string
{
    if (is_safe_id($systemId) && !is_reserved_image_folder($systemId)) {
        return $systemId;
    }
    return 'global';
}

function resolve_image_category(?string $raw): ?string
{
    if ($raw === null) {
        return null;
    }
    $map = [
        'branding/cover' => 'branding/cover',
        'branding/profile' => 'branding/profile',
        'branding/logo' => 'branding/logo',
        'trade-stats' => 'trade-stats',
        'misc' => 'misc',
        'cover' => 'branding/cover',
        'profile' => 'branding/profile',
        'logo' => 'branding/logo',
        'trade' => 'trade-stats',
    ];
    $clean = strtolower(trim($raw));
    return $map[$clean] ?? null;
}

function category_for_field(string $key): string
{
    $map = [
        'coverimage' => 'branding/cover',
        'profilecoverimage' => 'branding/profile',
        'systemcardimage' => 'branding/profile',
        'image' => 'branding/profile',
        'logourl' => 'branding/logo',
        'before' => 'trade-stats',
        'during' => 'trade-stats',
        'after' => 'trade-stats',
        'obs1' => 'trade-stats',
        'obs2' => 'trade-stats',
        'obs3' => 'trade-stats',
    ];
    return $map[strtolower($key)] ?? 'misc';
}

function ensure_dir(string $dir): void
{
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('cannot create directory');
    }
}

function path_inside(string $path, string $root): bool
{
    $path = str_replace('\\', '/', $path);
    $root = rtrim(str_replace('\\', '/', $root), '/');
    return $path === $root || str_starts_with($path, $root . '/');
}

function raster_extension(string $binary): ?string
{
    if (strncmp($binary, "\x89PNG\r\n\x1a\n", 8) === 0) {
        return 'png';
    }
    if (strncmp($binary, "\xFF\xD8\xFF", 3) === 0) {
        return 'jpg';
    }
    if (strncmp($binary, 'GIF87a', 6) === 0 || strncmp($binary, 'GIF89a', 6) === 0) {
        return 'gif';
    }
    if (strlen($binary) >= 12 && strncmp($binary, 'RIFF', 4) === 0 && substr($binary, 8, 4) === 'WEBP') {
        return 'webp';
    }
    return null;
}

function store_raster_image(string $binary, string $folder, string $category): string
{
    $category = resolve_image_category($category);
    if ($category === null) {
        throw new RuntimeException('invalid image category');
    }
    $max = (int) (app_config()['upload_max_bytes'] ?? (16 * 1024 * 1024));
    if ($binary === '' || strlen($binary) > $max) {
        throw new RuntimeException('image is empty or too large');
    }
    if (raster_extension($binary) === null) {
        throw new RuntimeException('unsupported image type');
    }
    $folder = normalize_system_folder($folder);
    $ext = raster_extension($binary);
    $relDir = 'data/images/' . $folder . '/' . $category;
    $absDir = images_dir()
        . DIRECTORY_SEPARATOR . $folder
        . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $category);
    ensure_dir(images_dir());
    ensure_dir($absDir);
    $imagesRoot = realpath(images_dir());
    $dirReal = realpath($absDir);
    if ($imagesRoot === false || $dirReal === false || !path_inside($dirReal, $imagesRoot)) {
        throw new RuntimeException('invalid image directory');
    }
    $name = bin2hex(random_bytes(8)) . '.' . $ext;
    $abs = $dirReal . DIRECTORY_SEPARATOR . $name;
    if (file_put_contents($abs, $binary, LOCK_EX) === false) {
        throw new RuntimeException('cannot write image');
    }
    @chmod($abs, 0664);
    return $relDir . '/' . $name;
}

function read_json_file(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    $raw = file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function write_json_atomic(string $path, $data): void
{
    $dir = dirname($path);
    ensure_dir($dir);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json === false) {
        throw new RuntimeException('json encode failed');
    }
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
        throw new RuntimeException('write failed');
    }
    if (is_file($path) && !unlink($path)) {
        @unlink($tmp);
        throw new RuntimeException('cannot replace existing file');
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException('rename failed');
    }
}

function system_file_path(string $id): string
{
    if (!is_safe_id($id)) {
        throw new InvalidArgumentException('invalid system id');
    }
    ensure_dir(systems_dir());
    $path = systems_dir() . DIRECTORY_SEPARATOR . $id . '.json';
    $root = realpath(systems_dir());
    $parent = realpath(dirname($path));
    if ($root === false || $parent === false || !path_inside($parent, $root)) {
        throw new InvalidArgumentException('invalid system path');
    }
    return $path;
}
