<?php
/**
 * Uninstall DawidKreator Bulk Category Editor for WooCommerce.
 *
 * @package DawidKreator_Bulk_Category_Editor_For_WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_metadata( 'user', 0, 'wbce_skip_add_confirm', '', true );
