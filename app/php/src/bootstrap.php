<?php
declare(strict_types=1);

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}

if (!defined('YAMAILS_GITHUB_URL')) {
    define('YAMAILS_GITHUB_URL', 'https://github.com/etng/yamails');
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inbound.php';
require_once __DIR__ . '/mailboxes.php';
require_once __DIR__ . '/outbound.php';
require_once __DIR__ . '/dashboard/settings.php';
require_once __DIR__ . '/dashboard/common.php';
require_once __DIR__ . '/dashboard/inbounds.php';
require_once __DIR__ . '/dashboard/attachments.php';
require_once __DIR__ . '/dashboard/compose.php';
require_once __DIR__ . '/router.php';
