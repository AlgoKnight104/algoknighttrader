<?php
declare(strict_types=1);

/**
 * Multipart image upload.
 * Fields:
 *   file      png/jpg/webp/gif, up to upload_max_bytes
 *   category  branding/cover | branding/profile | branding/logo | trade-stats | misc
 *   systemId  folder name, for example sys-1. Missing or invalid ids use "global".
 *
 * Files land in data/images/<systemId>/<category>/<16-hex>.<ext>
 * The JSON journal stores only the returned path.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/paths.php';

function respond(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    respond(405, ['ok' => false, 'error' => 'Method not allowed']);
}

$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > 0 && empty($_POST) && empty($_FILES)) {
    respond(413, ['ok' => false, 'error' => 'Uploaded file exceeds post_max_size in php.ini.']);
}

$category = resolve_image_category(isset($_POST['category']) ? (string) $_POST['category'] : null);
if ($category === null) {
    respond(400, ['ok' => false, 'error' => 'Missing or invalid category. Use branding/cover, branding/profile, branding/logo, trade-stats or misc.']);
}

if (!isset($_FILES['file']) || (int) ($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    respond(400, ['ok' => false, 'error' => 'No file uploaded. Expected multipart field "file".']);
}

$file = $_FILES['file'];
if ((int) $file['error'] !== UPLOAD_ERR_OK) {
    $code = (int) $file['error'];
    if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
        $msg = 'Uploaded file exceeds the server size limit (check upload_max_filesize / post_max_size in php.ini).';
    } elseif ($code === UPLOAD_ERR_PARTIAL) {
        $msg = 'The upload was interrupted. Please try again.';
    } else {
        $msg = 'Upload failed (code ' . $code . ').';
    }
    respond(400, ['ok' => false, 'error' => $msg]);
}

$maxBytes = (int) (app_config()['upload_max_bytes'] ?? (16 * 1024 * 1024));
if ((int) $file['size'] > $maxBytes) {
    respond(413, ['ok' => false, 'error' => 'Image is too large. Max ' . $maxBytes . ' bytes.']);
}

$tmpPath = (string) $file['tmp_name'];
if (!is_uploaded_file($tmpPath)) {
    respond(400, ['ok' => false, 'error' => 'Invalid upload.']);
}

$info = @getimagesize($tmpPath);
$allowed = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF];
if ($info === false || !in_array($info[2] ?? 0, $allowed, true)) {
    respond(415, ['ok' => false, 'error' => 'Unsupported image type. Allowed: PNG, JPG, WebP, GIF.']);
}

$binary = file_get_contents($tmpPath);
if ($binary === false) {
    respond(400, ['ok' => false, 'error' => 'Could not read the uploaded file.']);
}

$folder = normalize_system_folder($_POST['systemId'] ?? 'global');

try {
    $relPath = store_raster_image($binary, $folder, $category);
} catch (Throwable $err) {
    error_log('[KNIGHT_UPLOAD] ' . $err->getMessage());
    respond(500, ['ok' => false, 'error' => 'Could not save the uploaded image. Check that data/images is writable.']);
}

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$scriptDir = str_replace('\\', '/', rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/'));
$appBase = str_replace('\\', '/', rtrim(dirname($scriptDir), '/'));
$absUrl = $scheme . '://' . $host . $appBase . '/' . $relPath;

respond(200, [
    'ok' => true,
    'path' => $relPath,
    'url' => $absUrl,
    'category' => $category,
    'systemId' => $folder,
    'size' => strlen($binary),
]);
