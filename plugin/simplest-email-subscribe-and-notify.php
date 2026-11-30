<?php
/**
 * Plugin Name:       Simplest Email Subscribe and Notify
 * Description:       A minimal email subscribe form that notifies subscribers when you publish a post.
 * Version:           0.10.0
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       simplest-email-subscribe-and-notify
 *
 * @package simplest-email-subscribe-and-notify
 *
 * Licensed under the MIT License. See LICENSE for details.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SESAN_VERSION', '0.10.0' );
define( 'SESAN_FILE', __FILE__ );
define( 'SESAN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SESAN_URL', plugin_dir_url( __FILE__ ) );

require_once SESAN_DIR . 'includes/class-sesan-settings.php';
require_once SESAN_DIR . 'includes/class-sesan-install.php';
require_once SESAN_DIR . 'includes/class-sesan-subscribers.php';
require_once SESAN_DIR . 'includes/class-sesan-links.php';
require_once SESAN_DIR . 'includes/class-sesan-guard.php';
require_once SESAN_DIR . 'includes/class-sesan-mailer.php';
require_once SESAN_DIR . 'includes/class-sesan-signup.php';
require_once SESAN_DIR . 'includes/class-sesan-pages.php';
require_once SESAN_DIR . 'includes/class-sesan-queue.php';
require_once SESAN_DIR . 'includes/class-sesan-trigger.php';
require_once SESAN_DIR . 'includes/class-sesan-admin-settings.php';
require_once SESAN_DIR . 'includes/class-sesan-csv.php';
require_once SESAN_DIR . 'includes/class-sesan-admin-subscribers.php';
require_once SESAN_DIR . 'includes/class-sesan-privacy.php';
require_once SESAN_DIR . 'includes/class-sesan-alerts.php';
require_once SESAN_DIR . 'includes/class-sesan-plugin.php';

register_activation_hook( SESAN_FILE, array( 'Sesan_Install', 'activate' ) );
register_deactivation_hook( SESAN_FILE, array( 'Sesan_Install', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Sesan_Plugin', 'boot' ) );
