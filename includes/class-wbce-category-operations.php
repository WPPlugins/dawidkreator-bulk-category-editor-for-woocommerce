<?php
/**
 * Category bulk operation logic (term IDs only, no hierarchy side effects).
 *
 * @package WooCommerce_Bulk_Category_Editor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Applies add / remove / replace to a list of product category term IDs.
 */
class WBCE_Category_Operations {

	/**
	 * Valid actions.
	 */
	const ACTION_ADD     = 'add';
	const ACTION_REMOVE  = 'remove';
	const ACTION_REPLACE = 'replace';

	/**
	 * Compute new term IDs for a product.
	 *
	 * @param int[]  $current_ids   Current product_cat term IDs.
	 * @param string $action        add|remove|replace.
	 * @param int[]  $selected_ids  Term IDs for add/remove.
	 * @param int    $replace_from  Source term ID for replace.
	 * @param int    $replace_to    Destination term ID for replace.
	 * @return int[]|null New term IDs, or null if no change should be applied.
	 */
	public static function compute( $current_ids, $action, $selected_ids, $replace_from = 0, $replace_to = 0 ) {
		$current_ids = array_values( array_unique( array_map( 'absint', (array) $current_ids ) ) );

		switch ( $action ) {
			case self::ACTION_ADD:
				$to_add = array_values( array_unique( array_filter( array_map( 'absint', (array) $selected_ids ) ) ) );
				if ( empty( $to_add ) ) {
					return null;
				}
				$new = array_values( array_unique( array_merge( $current_ids, $to_add ) ) );
				return self::same_term_sets( $new, $current_ids ) ? null : $new;

			case self::ACTION_REMOVE:
				$to_remove = array_map( 'absint', (array) $selected_ids );
				$to_remove = array_filter( $to_remove );
				if ( empty( $to_remove ) ) {
					return null;
				}
				$new = array_values( array_diff( $current_ids, $to_remove ) );
				return self::same_term_sets( $new, $current_ids ) ? null : $new;

			case self::ACTION_REPLACE:
				$replace_from = absint( $replace_from );
				$replace_to   = absint( $replace_to );
				if ( $replace_from <= 0 || $replace_to <= 0 || $replace_from === $replace_to ) {
					return null;
				}
				if ( ! in_array( $replace_from, $current_ids, true ) ) {
					return null;
				}
				$new = array_values( array_diff( $current_ids, array( $replace_from ) ) );
				if ( ! in_array( $replace_to, $new, true ) ) {
					$new[] = $replace_to;
				}
				$new = array_values( array_unique( array_map( 'absint', $new ) ) );
				return self::same_term_sets( $new, $current_ids ) ? null : $new;

			default:
				return null;
		}
	}

	/**
	 * Compare two term ID lists (order-independent).
	 *
	 * @param int[] $a First list.
	 * @param int[] $b Second list.
	 * @return bool
	 */
	private static function same_term_sets( $a, $b ) {
		$a = array_values( array_unique( array_map( 'absint', (array) $a ) ) );
		$b = array_values( array_unique( array_map( 'absint', (array) $b ) ) );
		sort( $a );
		sort( $b );
		return $a === $b;
	}
}
