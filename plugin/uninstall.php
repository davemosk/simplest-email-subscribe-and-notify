<?php
/**
 * Uninstall: remove all plugin data from every site.
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @package simplest-email-subscribe-and-notify
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-sesan-settings.php';
require_once __DIR__ . '/includes/class-sesan-install.php';

if ( is_multisite() ) {
	$sesan_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $sesan_site_ids as $sesan_site_id ) {
		switch_to_blog( (int) $sesan_site_id );
		Sesan_Install::uninstall_site();
		restore_current_blog();
	}
} else {
	Sesan_Install::uninstall_site();
}
