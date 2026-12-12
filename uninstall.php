<?php
namespace Uketori\Connector;

defined( 'ABSPATH' ) && defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-dispatcher.php';
require_once __DIR__ . '/includes/class-sync-manager.php';
require_once __DIR__ . '/includes/class-admin-page.php';
require_once __DIR__ . '/includes/class-plugin.php';

Plugin::uninstall();
