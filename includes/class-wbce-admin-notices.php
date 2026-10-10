<?php
/**
 * Admin notice helpers (WP 6.0+ compatible).
 *
 * @package WooCommerce_Bulk_Category_Editor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Display an admin notice with wp_admin_notice() or legacy markup.
 *
 * @param string $message Notice message.
 * @param string $type    Notice type.
 * @return void
 */
function wbce_render_admin_notice( $message, $type = 'success' ) {
	if ( ! in_array( $type, array( 'success', 'warning', 'error', 'info' ), true ) ) {
		$type = 'info';
	}

	if ( function_exists( 'wp_admin_notice' ) ) {
		wp_admin_notice(
			$message,
			array(
				'type'        => $type,
				'dismissible' => true,
			)
		);
		return;
	}

	printf(
		'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
		esc_attr( $type ),
		esc_html( $message )
	);
}
