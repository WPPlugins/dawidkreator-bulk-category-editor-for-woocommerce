<?php
/**
 * Bulk edit UI and save handlers.
 *
 * @package Bulk_Category_Editor_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Integrates with native WooCommerce product bulk edit.
 */
class WBCE_Bulk_Edit {

	const AJAX_NONCE            = 'wbce_bulk_categories';
	const META_SKIP_ADD_CONFIRM = 'wbce_skip_add_confirm';
	const DEFAULT_BATCH_SIZE    = 20;
	const MAX_BATCH_SIZE        = 50;
	const NOTICE_TTL            = 600;

	/**
	 * Instance.
	 *
	 * @var WBCE_Bulk_Edit|null
	 */
	private static $instance = null;

	/**
	 * Parsed native bulk edit request (once per HTTP request).
	 *
	 * @var array|null|false False = not parsed; null = no operation.
	 */
	private static $request_context = false;

	/**
	 * Whether a category action was requested but failed validation.
	 *
	 * @var bool
	 */
	private static $validation_failed = false;

	/**
	 * Per-request result counters for the native save path.
	 *
	 * @var int[]
	 */
	private static $totals = array(
		'updated'   => 0,
		'unchanged' => 0,
		'skipped'   => 0,
	);

	/**
	 * Whether term counting is deferred for this request.
	 *
	 * @var bool
	 */
	private static $term_counting_deferred = false;

	/**
	 * Get instance.
	 *
	 * @return WBCE_Bulk_Edit
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'load-edit.php', array( $this, 'prevent_core_product_cat_merge' ) );
		add_action( 'woocommerce_product_bulk_edit_end', array( $this, 'render_fields' ) );
		add_action( 'woocommerce_product_bulk_edit_save', array( $this, 'save_product_categories' ), 10, 1 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
		add_action( 'wp_ajax_wbce_load_category_fields', array( $this, 'ajax_load_category_fields' ) );
		add_action( 'wp_ajax_wbce_bulk_categories_batch', array( $this, 'ajax_bulk_categories_batch' ) );
		add_action( 'wp_ajax_wbce_finish_categories', array( $this, 'ajax_finish_categories' ) );
		add_action( 'wp_ajax_wbce_set_add_confirm', array( $this, 'ajax_set_add_confirm' ) );
	}

	/**
	 * Stop WordPress core from merging tax_input[product_cat] when this plugin handles categories.
	 *
	 * @return void
	 */
	public function prevent_core_product_cat_merge() {
		global $typenow;

		if ( empty( $typenow ) || 'product' !== $typenow ) {
			return;
		}

		if ( ! $this->user_can_assign_product_categories() ) {
			return;
		}

		$nonce = $this->request_scalar( 'woocommerce_quick_edit_nonce' );
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'woocommerce_quick_edit_nonce' ) ) {
			return;
		}

		if ( '' === $this->request_scalar( 'bulk_edit' ) || '' === $this->request_scalar( 'woocommerce_bulk_edit' ) ) {
			return;
		}

		$raw_action = sanitize_key( $this->request_scalar( 'wbce_cat_action' ) );
		if ( ! $this->is_valid_action( $raw_action ) ) {
			return;
		}

		if ( isset( $_REQUEST['tax_input'] ) && is_array( $_REQUEST['tax_input'] ) ) {
			unset( $_REQUEST['tax_input']['product_cat'] );
		}
		if ( isset( $_POST['tax_input'] ) && is_array( $_POST['tax_input'] ) ) {
			unset( $_POST['tax_input']['product_cat'] );
		}
	}

	/**
	 * Enqueue scripts on product list only.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return void
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		if ( 'edit.php' !== $hook_suffix ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-product' !== $screen->id ) {
			return;
		}

		if ( ! $this->user_can_assign_product_categories() ) {
			return;
		}

		wp_enqueue_style(
			'wbce-admin-bulk-edit',
			plugins_url( 'assets/css/admin-bulk-edit.css', WBCE_PLUGIN_FILE ),
			array(),
			WBCE_VERSION
		);

		wp_enqueue_script(
			'wbce-admin-bulk-edit',
			plugins_url( 'assets/js/admin-bulk-edit.js', WBCE_PLUGIN_FILE ),
			array( 'jquery' ),
			WBCE_VERSION,
			true
		);

		/**
		 * Filters how many products are processed per category AJAX request.
		 *
		 * @param int $batch_size Products per request (1–50).
		 */
		$batch_size = (int) apply_filters( 'wbce_batch_size', self::DEFAULT_BATCH_SIZE );
		$batch_size = max( 1, min( self::MAX_BATCH_SIZE, $batch_size ) );

		wp_localize_script(
			'wbce-admin-bulk-edit',
			'wbceBulkEditL10n',
			array(
				'ajaxUrl'              => admin_url( 'admin-ajax.php' ),
				'nonce'                => wp_create_nonce( self::AJAX_NONCE ),
				'batchSize'            => $batch_size,
				'skipAddConfirm'       => $this->user_skips_add_confirm(),
				'loading'              => __( 'Loading categories…', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				'loadError'            => __( 'Could not load categories. Please refresh the page and try again.', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				/* translators: 1: comma-separated category names, 2: number of products */
				'confirmAdd'           => __( 'This operation will add the selected categories (%1$s) to %2$d selected products. Continue?', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				/* translators: 1: comma-separated category names, 2: number of products */
				'confirmAddSingle'     => __( 'This operation will add the selected categories (%1$s) to %2$d selected product. Continue?', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				/* translators: 1: comma-separated category names, 2: number of products */
				'confirmRemove'        => __( 'This operation will remove the selected categories (%1$s) from %2$d selected products. Continue?', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				/* translators: 1: comma-separated category names, 2: number of products */
				'confirmRemoveSingle'  => __( 'This operation will remove the selected categories (%1$s) from %2$d selected product. Continue?', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				/* translators: 1: source category name, 2: destination category name, 3: number of products */
				'confirmReplace'       => __( 'This operation will replace category "%1$s" with "%2$s" on %3$d selected products. Continue?', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				/* translators: 1: source category name, 2: destination category name, 3: number of products */
				'confirmReplaceSingle' => __( 'This operation will replace category "%1$s" with "%2$s" on %3$d selected product. Continue?', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				'missingCategories'    => __( 'Please select at least one category.', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				'missingReplace'       => __( 'Please select both categories for replace.', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				'modalTitle'           => __( 'Update product categories', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				'save'                 => __( 'Save', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				'cancel'               => __( 'Cancel', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				'close'                => __( 'Close', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				'dontShowAgain'        => __( 'Do not show this again for Add', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				/* translators: 1: processed products, 2: total products */
				'progress'             => __( 'Processed %1$d of %2$d products…', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				'savingNative'         => __( 'Categories done. Saving the other bulk edit fields…', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				'done'                 => __( 'Done. Reloading the product list…', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				/* translators: 1: products updated before the error, 2: total products */
				'batchError'           => __( 'Processing stopped. %1$d of %2$d products were already updated. The other bulk edit fields were not saved.', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				/* translators: 1: products updated before cancel, 2: total products */
				'cancelled'            => __( 'Cancelled. %1$d of %2$d products were already updated. The other bulk edit fields were not saved.', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
			)
		);
	}

	/**
	 * Render bulk edit category fields inside WooCommerce bulk editor.
	 *
	 * @return void
	 */
	public function render_fields() {
		if ( ! $this->user_can_assign_product_categories() ) {
			return;
		}

		?>
		<div id="wbce-bulk-categories-panel" class="wbce-bulk-categories-panel">
		<div class="inline-edit-group wbce-inline-edit-categories">
			<span class="title"><?php esc_html_e( 'Categories', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></span>
			<div class="input-text-wrap wbce-action-radios">
				<fieldset>
					<legend class="screen-reader-text"><?php esc_html_e( 'Category action', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></legend>
					<label><input type="radio" name="wbce_cat_action" value="" checked="checked" /> <?php esc_html_e( '— No change —', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></label>
					<label><input type="radio" name="wbce_cat_action" value="add" /> <?php esc_html_e( 'Add', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></label>
					<label><input type="radio" name="wbce_cat_action" value="remove" /> <?php esc_html_e( 'Remove', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></label>
					<label><input type="radio" name="wbce_cat_action" value="replace" /> <?php esc_html_e( 'Replace', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></label>
				</fieldset>
				<p class="wbce-hint wbce-hint-add description" hidden><?php esc_html_e( 'Adds the selected categories to the products. Categories they already have stay in place.', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></p>
				<p class="wbce-hint wbce-hint-remove description" hidden><?php esc_html_e( 'Removes only the categories you select. Other categories on those products stay.', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></p>
				<p class="wbce-hint wbce-hint-replace description" hidden><?php esc_html_e( 'Replaces one category with another. Other categories assigned to the products are not changed.', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></p>
				<p class="wbce-add-confirm-off description"<?php echo $this->user_skips_add_confirm() ? '' : ' hidden'; ?>>
					<?php esc_html_e( 'Confirmation for Add is turned off.', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?>
					<button type="button" class="button-link wbce-add-confirm-on"><?php esc_html_e( 'Turn it back on', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></button>
				</p>
			</div>
		</div>

		<div class="inline-edit-group wbce-fields wbce-fields-add-remove" hidden>
			<span class="title"><?php esc_html_e( 'Category', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></span>
			<p class="wbce-remove-hint description" hidden><?php esc_html_e( 'WooCommerce always keeps one category. If you remove the last one, the store default category comes back. To take products out of the default category, create your own (for example New or Unassigned) under Products → Categories, then use Replace.', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></p>
			<div class="input-text-wrap wbce-category-checklist" data-wbce-loaded="0">
				<p class="wbce-loading-text"><?php esc_html_e( 'Select an action to load categories.', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></p>
			</div>
		</div>

		<div class="inline-edit-group wbce-fields wbce-fields-replace" hidden>
			<div class="wbce-replace-fields" data-wbce-loaded="0">
				<p class="wbce-loading-text"><?php esc_html_e( 'Select replace to load categories.', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></p>
			</div>
		</div>
		</div>
		<?php
	}

	/**
	 * AJAX: return category checklist and replace dropdowns.
	 *
	 * @return void
	 */
	public function ajax_load_category_fields() {
		check_ajax_referer( self::AJAX_NONCE, 'nonce' );

		if ( ! $this->user_can_assign_product_categories() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dawidkreator-bulk-category-editor-for-woocommerce' ) ), 403 );
		}

		wp_send_json_success(
			array(
				'checklist' => $this->get_category_checklist_html(),
				'replace'   => $this->get_replace_fields_html(),
			)
		);
	}

	/**
	 * AJAX: apply the category operation to one batch of products.
	 *
	 * @return void
	 */
	public function ajax_bulk_categories_batch() {
		check_ajax_referer( self::AJAX_NONCE, 'nonce' );

		if ( ! $this->user_can_assign_product_categories() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dawidkreator-bulk-category-editor-for-woocommerce' ) ), 403 );
		}

		$run_id = $this->sanitize_run_id( $this->request_scalar( 'run_id', true ) );
		if ( '' === $run_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid product selection.', 'dawidkreator-bulk-category-editor-for-woocommerce' ) ), 400 );
		}

		$context = $this->parse_operation( $this->sanitized_operation_input( true ) );

		if ( ! is_array( $context ) ) {
			wp_send_json_error( array( 'message' => __( 'Category bulk edit was not applied. Please select valid categories and try again.', 'dawidkreator-bulk-category-editor-for-woocommerce' ) ), 400 );
		}

		$product_ids = $this->parse_id_list( $this->request_id_list( 'product_ids', true ) );
		if ( empty( $product_ids ) || count( $product_ids ) > self::MAX_BATCH_SIZE ) {
			wp_send_json_error( array( 'message' => __( 'Invalid product selection.', 'dawidkreator-bulk-category-editor-for-woocommerce' ) ), 400 );
		}

		$batch = array(
			'updated'   => 0,
			'unchanged' => 0,
			'skipped'   => 0,
		);

		wp_defer_term_counting( true );

		foreach ( $product_ids as $product_id ) {
			if ( 'product' !== get_post_type( $product_id ) || ! current_user_can( 'edit_post', $product_id ) ) {
				++$batch['skipped'];
				continue;
			}

			$result = $this->apply_operation( $product_id, $context, true );

			if ( is_array( $result ) ) {
				++$batch['updated'];
			} elseif ( false === $result ) {
				++$batch['unchanged'];
			} else {
				++$batch['skipped'];
			}
		}

		wp_defer_term_counting( false );

		$is_first = '1' === $this->request_scalar( 'is_first', true );
		$is_last  = '1' === $this->request_scalar( 'is_last', true );
		$this->record_batch_totals( $batch, $is_first, $run_id, $is_last );

		wp_send_json_success( $batch );
	}

	/**
	 * AJAX: publish or discard the notice for one batch run.
	 *
	 * @return void
	 */
	public function ajax_finish_categories() {
		check_ajax_referer( self::AJAX_NONCE, 'nonce' );

		if ( ! $this->user_can_assign_product_categories() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dawidkreator-bulk-category-editor-for-woocommerce' ) ), 403 );
		}

		$run_id = $this->sanitize_run_id( $this->request_scalar( 'run_id', true ) );
		if ( '' === $run_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid product selection.', 'dawidkreator-bulk-category-editor-for-woocommerce' ) ), 400 );
		}

		$publish = '1' === $this->request_scalar( 'publish', true );
		$this->finish_run( $run_id, $publish );

		wp_send_json_success();
	}

	/**
	 * AJAX: store whether the Add confirmation is skipped for the current user.
	 *
	 * @return void
	 */
	public function ajax_set_add_confirm() {
		check_ajax_referer( self::AJAX_NONCE, 'nonce' );

		if ( ! $this->user_can_assign_product_categories() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dawidkreator-bulk-category-editor-for-woocommerce' ) ), 403 );
		}

		$skip = '1' === $this->request_scalar( 'skip', true );

		if ( $skip ) {
			update_user_meta( get_current_user_id(), self::META_SKIP_ADD_CONFIRM, '1' );
		} else {
			delete_user_meta( get_current_user_id(), self::META_SKIP_ADD_CONFIRM );
		}

		wp_send_json_success( array( 'skip' => $skip ) );
	}

	/**
	 * HTML for add/remove checklist.
	 *
	 * @return string
	 */
	private function get_category_checklist_html() {
		if ( ! class_exists( 'Walker_Category_Checklist' ) ) {
			require_once ABSPATH . 'wp-admin/includes/template.php';
		}

		require_once WBCE_PLUGIN_DIR . 'includes/class-wbce-walker-category-checklist.php';

		ob_start();
		echo '<ul class="wbce-cat-checklist categorychecklist form-no-clear">';
		wp_terms_checklist(
			0,
			array(
				'taxonomy'      => 'product_cat',
				'selected_cats' => array(),
				'checked_ontop' => false,
				'walker'        => new WBCE_Walker_Category_Checklist(),
				'echo'          => true,
			)
		);
		echo '</ul>';
		return (string) ob_get_clean();
	}

	/**
	 * HTML for replace dropdowns.
	 *
	 * @return string
	 */
	private function get_replace_fields_html() {
		$dropdown_args = array(
			'taxonomy'          => 'product_cat',
			'hide_empty'        => 0,
			'hierarchical'      => 1,
			'show_option_none'  => __( '— Select —', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
			'option_none_value' => '0',
			'orderby'           => 'name',
			'class'             => 'wbce-replace-select',
		);

		ob_start();
		?>
		<label class="alignleft">
			<span class="title"><?php esc_html_e( 'Replace', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></span>
			<span class="input-text-wrap">
				<?php
				wp_dropdown_categories(
					array_merge(
						$dropdown_args,
						array(
							'name'     => 'wbce_replace_from',
							'id'       => 'wbce_replace_from',
							'selected' => 0,
						)
					)
				);
				?>
			</span>
		</label>
		<label class="alignleft">
			<span class="title"><?php esc_html_e( 'With', 'dawidkreator-bulk-category-editor-for-woocommerce' ); ?></span>
			<span class="input-text-wrap">
				<?php
				wp_dropdown_categories(
					array_merge(
						$dropdown_args,
						array(
							'name'     => 'wbce_replace_to',
							'id'       => 'wbce_replace_to',
							'selected' => 0,
						)
					)
				);
				?>
			</span>
		</label>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Save category changes for one product during native bulk edit (no-JS fallback).
	 *
	 * @param WC_Product $product Product being saved.
	 * @return void
	 */
	public function save_product_categories( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$context = $this->get_request_context();
		if ( null === $context ) {
			return;
		}

		$post_id = $product->get_id();
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			++self::$totals['skipped'];
			return;
		}

		$result = $this->apply_operation( $post_id, $context );

		if ( is_array( $result ) ) {
			++self::$totals['updated'];
			$this->sync_product_category_ids( $product, $result );
		} elseif ( false === $result ) {
			++self::$totals['unchanged'];
		} else {
			++self::$totals['skipped'];
		}
	}

	/**
	 * Show notice after bulk category operations.
	 *
	 * @return void
	 */
	public function admin_notices() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-product' !== $screen->id ) {
			return;
		}

		$user_id = get_current_user_id();
		$notice  = get_transient( 'wbce_bulk_edit_notice_' . $user_id );

		if ( is_array( $notice ) && ! empty( $notice['message'] ) ) {
			delete_transient( 'wbce_bulk_edit_notice_' . $user_id );
			wbce_render_admin_notice( $notice['message'], ! empty( $notice['type'] ) ? $notice['type'] : 'success' );
		}
	}

	/**
	 * Apply the parsed operation to one product.
	 *
	 * @param int   $post_id          Product ID.
	 * @param array $context          Parsed operation.
	 * @param bool  $through_product  True on the AJAX path so WooCommerce save hooks run.
	 * @return int[]|false|null New term IDs when changed, false when unchanged, null on error.
	 */
	private function apply_operation( $post_id, $context, $through_product = false ) {
		$current = wp_get_object_terms(
			$post_id,
			'product_cat',
			array(
				'fields' => 'ids',
			)
		);

		if ( is_wp_error( $current ) ) {
			return null;
		}

		$new_ids = WBCE_Category_Operations::compute(
			$current,
			$context['action'],
			$context['selected_ids'],
			$context['replace_from'],
			$context['replace_to']
		);

		if ( null === $new_ids ) {
			return false;
		}

		if ( $through_product ) {
			return $this->persist_through_product( $post_id, $new_ids ) ? $new_ids : null;
		}

		$result = wp_set_object_terms( $post_id, $new_ids, 'product_cat', false );

		if ( is_wp_error( $result ) ) {
			return null;
		}

		clean_object_term_cache( $post_id, 'product_cat' );

		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $post_id );
		}

		return $new_ids;
	}

	/**
	 * Persist category IDs through the product object so save hooks see the change.
	 *
	 * An empty list is written with wp_set_object_terms() directly. WooCommerce
	 * would otherwise assign the default category when saving an empty set.
	 *
	 * @param int   $post_id Product ID.
	 * @param int[] $new_ids Category term IDs.
	 * @return bool
	 */
	private function persist_through_product( $post_id, $new_ids ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		$product = wc_get_product( $post_id );
		if ( ! $product instanceof WC_Product || ! method_exists( $product, 'set_category_ids' ) ) {
			return false;
		}

		$new_ids = array_map( 'absint', $new_ids );

		if ( empty( $new_ids ) ) {
			$result = wp_set_object_terms( $post_id, array(), 'product_cat', false );
			if ( is_wp_error( $result ) ) {
				return false;
			}

			if ( method_exists( $product, 'apply_changes' ) ) {
				$product->set_category_ids( array() );
				$product->apply_changes();
			}

			clean_object_term_cache( $post_id, 'product_cat' );
			if ( function_exists( 'wc_delete_product_transients' ) ) {
				wc_delete_product_transients( $post_id );
			}

			wp_update_post(
				array(
					'ID' => $post_id,
				)
			);
			do_action( 'woocommerce_update_product', $post_id, $product ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.

			return true;
		}

		$product->set_category_ids( $new_ids );

		try {
			$product->save();
		} catch ( Exception $exception ) {
			unset( $exception );
			return false;
		}

		clean_object_term_cache( $post_id, 'product_cat' );
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $post_id );
		}

		return true;
	}

	/**
	 * Keep the in-memory product aligned with the terms just written.
	 *
	 * Skipped when other props are still pending, because apply_changes() would
	 * mark them as saved without writing them.
	 *
	 * @param WC_Product $product Product being bulk-edited.
	 * @param int[]      $new_ids Category term IDs.
	 * @return void
	 */
	private function sync_product_category_ids( $product, $new_ids ) {
		if ( ! method_exists( $product, 'apply_changes' ) || ! method_exists( $product, 'get_changes' ) ) {
			return;
		}

		if ( array() !== $product->get_changes() ) {
			return;
		}

		$product->set_category_ids( array_map( 'absint', $new_ids ) );
		$product->apply_changes();
	}

	/**
	 * Parse and validate the native bulk edit request (cached per request).
	 *
	 * @return array|null
	 */
	private function get_request_context() {
		if ( false !== self::$request_context ) {
			return self::$request_context;
		}

		self::$request_context = null;

		if ( ! $this->user_can_assign_product_categories() ) {
			return self::$request_context;
		}

		$nonce = $this->request_scalar( 'woocommerce_quick_edit_nonce' );
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'woocommerce_quick_edit_nonce' ) ) {
			return self::$request_context;
		}

		if ( '' === $this->request_scalar( 'woocommerce_bulk_edit' ) ) {
			return self::$request_context;
		}

		$context = $this->parse_operation( $this->sanitized_operation_input( false ) );

		if ( null === $context ) {
			return self::$request_context;
		}

		if ( false === $context ) {
			self::$validation_failed = true;
			$this->schedule_shutdown_notices();
			return self::$request_context;
		}

		self::$request_context = $context;

		$this->maybe_defer_term_counting();
		$this->schedule_shutdown_notices();

		return self::$request_context;
	}

	/**
	 * Scalar request field, unslashed and sanitized.
	 *
	 * @param string $key       Input key.
	 * @param bool   $from_post True to read $_POST, otherwise $_REQUEST.
	 * @return string
	 */
	private function request_scalar( $key, $from_post = false ) {
		$source = $from_post ? $_POST : $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Caller verifies nonce first.

		if ( ! isset( $source[ $key ] ) || is_array( $source[ $key ] ) || is_object( $source[ $key ] ) ) {
			return '';
		}

		return sanitize_text_field( wp_unslash( $source[ $key ] ) );
	}

	/**
	 * List of IDs from a request array field.
	 *
	 * @param string $key       Input key.
	 * @param bool   $from_post True to read $_POST, otherwise $_REQUEST.
	 * @return array
	 */
	private function request_id_list( $key, $from_post = false ) {
		$source = $from_post ? $_POST : $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Caller verifies nonce first.

		if ( ! isset( $source[ $key ] ) || ! is_array( $source[ $key ] ) ) {
			return array();
		}

		return map_deep( wp_unslash( $source[ $key ] ), 'sanitize_text_field' );
	}

	/**
	 * Sanitized category-operation fields.
	 *
	 * @param bool $from_post True to read $_POST, otherwise $_REQUEST.
	 * @return array
	 */
	private function sanitized_operation_input( $from_post ) {
		return array(
			'wbce_cat_action'   => sanitize_key( $this->request_scalar( 'wbce_cat_action', $from_post ) ),
			'wbce_replace_from' => $this->request_scalar( 'wbce_replace_from', $from_post ),
			'wbce_replace_to'   => $this->request_scalar( 'wbce_replace_to', $from_post ),
			'wbce_cat_ids'      => $this->request_id_list( 'wbce_cat_ids', $from_post ),
		);
	}

	/**
	 * Parse the category operation from request fields.
	 *
	 * @param array $request Unslashed request data.
	 * @return array|false|null Context array, false when the selection is invalid, null when no action.
	 */
	private function parse_operation( $request ) {
		$action = $this->sanitize_action( isset( $request['wbce_cat_action'] ) ? $request['wbce_cat_action'] : '' );

		if ( ! $this->is_valid_action( $action ) ) {
			return null;
		}

		if ( WBCE_Category_Operations::ACTION_REPLACE === $action ) {
			$from = $this->validate_term_ids( array( isset( $request['wbce_replace_from'] ) ? $this->absint_scalar( $request['wbce_replace_from'] ) : 0 ) );
			$to   = $this->validate_term_ids( array( isset( $request['wbce_replace_to'] ) ? $this->absint_scalar( $request['wbce_replace_to'] ) : 0 ) );

			if ( 1 !== count( $from ) || 1 !== count( $to ) ) {
				return false;
			}

			return array(
				'action'       => $action,
				'selected_ids' => array(),
				'replace_from' => $from[0],
				'replace_to'   => $to[0],
			);
		}

		$selected = $this->validate_term_ids(
			$this->parse_id_list( isset( $request['wbce_cat_ids'] ) ? $request['wbce_cat_ids'] : array() )
		);

		if ( empty( $selected ) ) {
			return false;
		}

		return array(
			'action'       => $action,
			'selected_ids' => $selected,
			'replace_from' => 0,
			'replace_to'   => 0,
		);
	}

	/**
	 * Sanitize the action field.
	 *
	 * @param mixed $raw Raw value.
	 * @return string
	 */
	private function sanitize_action( $raw ) {
		return is_string( $raw ) ? sanitize_key( $raw ) : '';
	}

	/**
	 * Whether the action is one this plugin handles.
	 *
	 * @param string $action Sanitized action.
	 * @return bool
	 */
	private function is_valid_action( $action ) {
		return in_array(
			$action,
			array( WBCE_Category_Operations::ACTION_ADD, WBCE_Category_Operations::ACTION_REMOVE, WBCE_Category_Operations::ACTION_REPLACE ),
			true
		);
	}

	/**
	 * Accumulate AJAX batch results and refresh the pending notice.
	 *
	 * @param int[]  $batch   Batch counters.
	 * @param bool   $reset   Whether this is the first batch of a run.
	 * @param string $run_id  Client run identifier.
	 * @param bool   $is_last Whether this is the final batch.
	 * @return void
	 */
	private function record_batch_totals( $batch, $reset, $run_id, $is_last ) {
		$user_id = get_current_user_id();
		$key     = $this->run_totals_key( $user_id, $run_id );
		$totals  = $reset ? array() : get_transient( $key );

		if ( ! is_array( $totals ) ) {
			$totals = array();
		}

		foreach ( array( 'updated', 'unchanged', 'skipped' ) as $field ) {
			$totals[ $field ] = ( isset( $totals[ $field ] ) ? (int) $totals[ $field ] : 0 ) + (int) $batch[ $field ];
		}

		set_transient( $key, $totals, self::NOTICE_TTL );

		if ( $is_last ) {
			$this->publish_run_notice( $user_id, $run_id, $totals );
		}
	}

	/**
	 * Copy a finished run into the admin notice, or drop it.
	 *
	 * @param string $run_id  Client run identifier.
	 * @param bool   $publish Whether to show the notice on the next product list load.
	 * @return void
	 */
	private function finish_run( $run_id, $publish ) {
		$user_id = get_current_user_id();
		$key     = $this->run_totals_key( $user_id, $run_id );
		$totals  = get_transient( $key );

		if ( $publish && is_array( $totals ) ) {
			$this->publish_run_notice( $user_id, $run_id, $totals );
			return;
		}

		delete_transient( $key );
	}

	/**
	 * Store the notice for one run and drop the working totals.
	 *
	 * @param int    $user_id User ID.
	 * @param string $run_id  Client run identifier.
	 * @param int[]  $totals  Counters.
	 * @return void
	 */
	private function publish_run_notice( $user_id, $run_id, $totals ) {
		set_transient( 'wbce_bulk_edit_notice_' . $user_id, $this->build_totals_notice( $totals ), self::NOTICE_TTL );
		delete_transient( $this->run_totals_key( $user_id, $run_id ) );
	}

	/**
	 * Transient key for one user's batch run.
	 *
	 * @param int    $user_id User ID.
	 * @param string $run_id  Client run identifier.
	 * @return string
	 */
	private function run_totals_key( $user_id, $run_id ) {
		return 'wbce_run_' . absint( $user_id ) . '_' . $run_id;
	}

	/**
	 * Sanitize a batch run identifier from the browser.
	 *
	 * @param mixed $raw Raw request value.
	 * @return string
	 */
	private function sanitize_run_id( $raw ) {
		if ( ! is_string( $raw ) ) {
			return '';
		}

		$run_id = sanitize_key( $raw );
		if ( ! preg_match( '/^[a-z0-9]{8,32}$/', $run_id ) ) {
			return '';
		}

		return $run_id;
	}

	/**
	 * Build notice data from result counters.
	 *
	 * @param int[] $totals Counters.
	 * @return array
	 */
	private function build_totals_notice( $totals ) {
		$parts = array();

		if ( $totals['updated'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of products */
				_n( 'Categories updated on %d product.', 'Categories updated on %d products.', $totals['updated'], 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				$totals['updated']
			);
		}

		if ( $totals['unchanged'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of products */
				_n( '%d product already matched and was not changed.', '%d products already matched and were not changed.', $totals['unchanged'], 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				$totals['unchanged']
			);
		}

		if ( $totals['skipped'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: number of products */
				_n( '%d product was skipped (not found or no permission).', '%d products were skipped (not found or no permission).', $totals['skipped'], 'dawidkreator-bulk-category-editor-for-woocommerce' ),
				$totals['skipped']
			);
		}

		if ( empty( $parts ) ) {
			$parts[] = __( 'No products were changed.', 'dawidkreator-bulk-category-editor-for-woocommerce' );
		}

		return array(
			'message' => implode( ' ', $parts ),
			'type'    => $totals['updated'] > 0 ? 'success' : 'info',
		);
	}

	/**
	 * Defer expensive term recounting during native bulk category updates.
	 *
	 * @return void
	 */
	private function maybe_defer_term_counting() {
		if ( self::$term_counting_deferred ) {
			return;
		}

		self::$term_counting_deferred = true;
		wp_defer_term_counting( true );

		add_action(
			'shutdown',
			static function () {
				wp_defer_term_counting( false );
			},
			999
		);
	}

	/**
	 * Schedule admin notices after native bulk processing.
	 *
	 * @return void
	 */
	private function schedule_shutdown_notices() {
		static $scheduled = false;
		if ( $scheduled ) {
			return;
		}
		$scheduled = true;

		add_action(
			'shutdown',
			function () {
				$user_id = get_current_user_id();
				if ( ! $user_id ) {
					return;
				}

				if ( self::$validation_failed ) {
					$notice = array(
						'message' => __( 'Category bulk edit was not applied. Please select valid categories and try again.', 'dawidkreator-bulk-category-editor-for-woocommerce' ),
						'type'    => 'warning',
					);
				} else {
					$notice = $this->build_totals_notice( self::$totals );
				}

				set_transient( 'wbce_bulk_edit_notice_' . $user_id, $notice, self::NOTICE_TTL );
			},
			5
		);
	}

	/**
	 * Whether the current user turned off the Add confirmation.
	 *
	 * @return bool
	 */
	private function user_skips_add_confirm() {
		return '1' === get_user_meta( get_current_user_id(), self::META_SKIP_ADD_CONFIRM, true );
	}

	/**
	 * absint() for a single request field. Arrays and objects are rejected.
	 *
	 * @param mixed $value Raw request value.
	 * @return int
	 */
	private function absint_scalar( $value ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			return 0;
		}

		return absint( $value );
	}

	/**
	 * Parse a flat list of positive IDs from request (rejects nested arrays).
	 *
	 * @param mixed $raw Raw request value.
	 * @return int[]
	 */
	private function parse_id_list( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$ids = array();
		foreach ( $raw as $value ) {
			$id = $this->absint_scalar( $value );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Keep only valid product_cat term IDs.
	 *
	 * @param int[] $term_ids Term IDs.
	 * @return int[]
	 */
	private function validate_term_ids( $term_ids ) {
		$valid = array();

		foreach ( (array) $term_ids as $term_id ) {
			$term_id = $this->absint_scalar( $term_id );
			if ( $term_id <= 0 ) {
				continue;
			}

			$term = get_term( $term_id, 'product_cat' );
			if ( ! $term || is_wp_error( $term ) ) {
				continue;
			}

			$valid[] = $term_id;
		}

		return array_values( array_unique( $valid ) );
	}

	/**
	 * Whether current user may assign product categories.
	 *
	 * @return bool
	 */
	private function user_can_assign_product_categories() {
		$taxonomy = get_taxonomy( 'product_cat' );
		if ( ! $taxonomy || empty( $taxonomy->cap->assign_terms ) ) {
			return false;
		}

		return current_user_can( $taxonomy->cap->assign_terms );
	}
}
