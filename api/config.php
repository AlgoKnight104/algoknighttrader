<?php
declare(strict_types=1);

/**
 * File-store limits. This app does not use MySQL.
 * Images are files under data/images/<systemId>/ and JSON keeps only the path.
 */
return [
    'max_request_bytes' => 64 * 1024 * 1024,
    'upload_max_bytes' => 16 * 1024 * 1024,
];
