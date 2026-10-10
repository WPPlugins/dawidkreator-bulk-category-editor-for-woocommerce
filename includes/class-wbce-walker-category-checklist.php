<?php
/**
 * Category checklist walker with a custom input name (avoids tax_input[product_cat]).
 *
 * @package WooCommerce_Bulk_Category_Editor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Walker that outputs checkboxes named wbce_cat_ids[].
 */
class WBCE_Walker_Category_Checklist extends Walker_Category_Checklist {

	/**
	 * Start the element output.
	 *
	 * @param string  $output            Used to append additional content (passed by reference).
	 * @param WP_Term $data_object       The current term object.
	 * @param int     $depth             Depth of the term in reference to parents.
	 * @param array   $args              An array of arguments.
	 * @param int     $current_object_id Optional. ID of the current term.
	 * @return void
	 */
	public function start_el( &$output, $data_object, $depth = 0, $args = array(), $current_object_id = 0 ) {
		$category = $data_object;
		$name     = 'wbce_cat_ids';

		$args['popular_cats'] = ! empty( $args['popular_cats'] ) ? array_map( 'intval', $args['popular_cats'] ) : array();

		$class = in_array( $category->term_id, $args['popular_cats'], true ) ? ' class="popular-category"' : '';

		$args['selected_cats'] = ! empty( $args['selected_cats'] ) ? array_map( 'intval', $args['selected_cats'] ) : array();

		if ( ! empty( $args['list_only'] ) ) {
			parent::start_el( $output, $data_object, $depth, $args, $current_object_id );
			return;
		}

		$is_selected = in_array( $category->term_id, $args['selected_cats'], true );
		$is_disabled = ! empty( $args['disabled'] );

		$output .= "\n<li" . $class . '>' .
			'<label class="selectit">' .
			'<input value="' . (int) $category->term_id . '" type="checkbox" name="' . esc_attr( $name ) . '[]"' .
			( $is_selected ? ' checked="checked"' : '' ) .
			disabled( $is_disabled, true, false ) . ' /> ' .
			esc_html( apply_filters( 'the_category', $category->name, '', '' ) ) . // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Same filter as Walker_Category_Checklist.
			'</label>';
	}
}
