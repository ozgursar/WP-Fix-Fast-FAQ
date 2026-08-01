<?php
/**
 * Main plugin class (singleton).
 *
 * @package WPFF_FAQ
 */

defined( 'ABSPATH' ) || exit;

class WPFF_FAQ {

	// -------------------------------------------------------------------------
	// Singleton
	// -------------------------------------------------------------------------

	/** @var WPFF_FAQ|null */
	private static $instance = null;

	/** @var array<int, array> Pairs collected by shortcodes during this request, keyed by FAQ post ID. */
	private array $shortcode_schema_pairs = array();

	/** @var int Incremented per rendered FAQ list, so each gets a unique <details name=""> exclusive-accordion group. */
	private int $render_instance = 0;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->register_hooks();
	}

	// -------------------------------------------------------------------------
	// Hook registration
	// -------------------------------------------------------------------------

	private function register_hooks(): void {

		// CPT
		add_action( 'init', array( $this, 'register_cpt' ) );

		// Meta box (Q&A repeater)
		add_action( 'add_meta_boxes', array( $this, 'add_qa_meta_box' ) );
		add_action( 'save_post_wpff_faq', array( $this, 'save_qa_meta' ), 10, 2 );

		// Admin columns for FAQ CPT
		add_filter( 'manage_wpff_faq_posts_columns', array( $this, 'faq_admin_columns' ) );
		add_action( 'manage_wpff_faq_posts_custom_column', array( $this, 'faq_admin_column_content' ), 10, 2 );

		// WooCommerce-dependent hooks — only register when WooCommerce is active
		if ( class_exists( 'WooCommerce' ) ) {
			add_action( 'woocommerce_product_options_general_product_data', array( $this, 'add_product_faq_field' ) );
			add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_faq_field' ) );
			add_filter( 'woocommerce_product_tabs', array( $this, 'register_faq_tab' ) );
			add_action( 'wp_head', array( $this, 'output_faq_schema' ) );
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );
		}

		// wp_kses: allow <details> / <summary class="wpff-faq__summary">
		add_filter( 'wp_kses_allowed_html', array( $this, 'allow_details_tags' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );

		// Ajax: render a new Q&A row with a real wp_editor() instance
		add_action( 'wp_ajax_wpff_faq_new_row', array( $this, 'ajax_new_row' ) );

		// Gutenberg block
		add_action( 'init', array( $this, 'register_block' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor_assets' ) );

		// Shortcode
		add_shortcode( 'wpff_faq', array( $this, 'render_shortcode' ) );
		add_action( 'wp_footer', array( $this, 'output_shortcode_faq_schema' ) );

		// Shortcode meta box
		add_action( 'add_meta_boxes', array( $this, 'add_shortcode_meta_box' ) );

		// Display Options meta box
		add_action( 'add_meta_boxes', array( $this, 'add_display_options_meta_box' ) );

		// CSV import
		add_action( 'admin_menu', array( $this, 'add_import_menu' ) );

		// Global display settings
		add_action( 'admin_menu', array( $this, 'add_settings_menu' ) );

		// "Settings" link on the Plugins list screen
		add_filter( 'plugin_action_links_' . plugin_basename( WPFF_FAQ_FILE ), array( $this, 'add_settings_action_link' ) );
	}

	// -------------------------------------------------------------------------
	// CPT registration
	// -------------------------------------------------------------------------

	public function register_cpt(): void {
		register_post_type(
			'wpff_faq',
			array(
				'labels'             => array(
					'name'               => __( 'FAQs', 'wpff-faq' ),
					'singular_name'      => __( 'FAQ', 'wpff-faq' ),
					'add_new'            => __( 'Add New FAQ', 'wpff-faq' ),
					'add_new_item'       => __( 'Add New FAQ', 'wpff-faq' ),
					'edit_item'          => __( 'Edit FAQ', 'wpff-faq' ),
					'new_item'           => __( 'New FAQ', 'wpff-faq' ),
					'view_item'          => __( 'View FAQ', 'wpff-faq' ),
					'search_items'       => __( 'Search FAQs', 'wpff-faq' ),
					'not_found'          => __( 'No FAQs found', 'wpff-faq' ),
					'not_found_in_trash' => __( 'No FAQs in trash', 'wpff-faq' ),
					'menu_name'          => __( 'FAQs', 'wpff-faq' ),
				),
				'public'             => false,   // no frontend URL
				'publicly_queryable' => false,
				'show_ui'            => true,    // show in admin
				'show_in_menu'       => true,
				'show_in_nav_menus'  => false,
				'show_in_rest'       => false,
				'supports'           => array( 'title' ),
				'has_archive'        => false,
				'rewrite'            => false,
				'query_var'          => false,
				'menu_icon'          => 'dashicons-editor-help',
			)
		);
	}

	// -------------------------------------------------------------------------
	// Q&A repeater meta box
	// -------------------------------------------------------------------------

	public function add_qa_meta_box(): void {
		add_meta_box(
			'wpff_faq_qa_pairs',
			__( 'Questions & Answers', 'wpff-faq' ),
			array( $this, 'render_qa_meta_box' ),
			'wpff_faq',
			'normal',
			'high'
		);
	}

	public function render_qa_meta_box( WP_Post $post ): void {
		wp_nonce_field( 'wpff_faq_save_qa', 'wpff_faq_nonce' );

		$pairs = get_post_meta( $post->ID, '_wpff_qa_pairs', true );
		if ( ! is_array( $pairs ) ) {
			$pairs = array();
		}

		// Ensure at least one empty row
		if ( empty( $pairs ) ) {
			$pairs[] = array(
				'question' => '',
				'answer'   => '',
			);
		}
		?>
		<div id="wpff-faq-repeater">
			<?php foreach ( $pairs as $index => $pair ) : ?>
				<?php $this->render_qa_row( $index, $pair ); ?>
			<?php endforeach; ?>
		</div>

		<button type="button" id="wpff-add-row" class="button button-secondary" style="margin-top:12px;">
			<?php esc_html_e( '+ Add Question', 'wpff-faq' ); ?>
		</button>

		<?php
	}

	private function render_qa_row( $index, array $pair ): void {
		$q        = isset( $pair['question'] ) ? $pair['question'] : '';
		$a        = isset( $pair['answer'] ) ? $pair['answer'] : '';
		$field_id = 'wpff_qa_answer_' . $index;
		?>
	<div class="wpff-qa-row" data-index="<?php echo esc_attr( $index ); ?>">
		<div class="wpff-qa-number"><?php echo esc_html( (int) $index + 1 ); ?></div>
		<div class="wpff-qa-fields">
			<div class="wpff-qa-row-header">
			<button type="button" class="wpff-remove-row button-link" aria-label="<?php esc_attr_e( 'Remove', 'wpff-faq' ); ?>">
				<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="m15 9-6 6"/><path d="m9 9 6 6"/></svg>
			</button>
			</div>
			<p class="wpff-qa-label"><?php esc_html_e( 'Question', 'wpff-faq' ); ?></p>
		<input
		type="text"
		name="wpff_qa[<?php echo esc_attr( $index ); ?>][question]"
		value="<?php echo esc_attr( $q ); ?>"
		placeholder="<?php esc_attr_e( 'Enter question…', 'wpff-faq' ); ?>"
		class="widefat wpff-question-input"
		/>
		<p class="wpff-qa-label answer"><?php esc_html_e( 'Answer', 'wpff-faq' ); ?></p>

			<?php
			wp_editor(
				$a,
				$field_id,
				array(
					'textarea_name' => "wpff_qa[{$index}][answer]",
					'textarea_rows' => 6,
					'media_buttons' => false,
					'teeny'         => false,
					'tinymce'       => array(
						'paste_remove_styles'           => true,
						'paste_remove_spans'            => true,
						'paste_strip_class_attributes'  => 'all',
						'paste_retain_style_properties' => '',
						'valid_elements'                => 'p,br,strong,b,em,i,ul,ol,li,a[href|target],blockquote',
						'plugins'                       => 'paste,lists,link,wordpress,wplink',
						'toolbar1'                      => 'bold,italic,bullist,numlist,link,unlink,removeformat',
						'toolbar2'                      => '',
					),
				)
			);
			?>
		</div>
	</div>
		<?php
	}

	public function save_qa_meta( int $post_id, WP_Post $post ): void {
		// Nonce check
		if ( ! isset( $_POST['wpff_faq_nonce'] ) ||
			! wp_verify_nonce( $_POST['wpff_faq_nonce'], 'wpff_faq_save_qa' ) ) {
			return;
		}

		// Capability check
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Autosave bail
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		$raw_pairs = isset( $_POST['wpff_qa'] ) ? $_POST['wpff_qa'] : array();
		$clean     = $this->sanitize_qa_pairs( $raw_pairs );

		update_post_meta( $post_id, '_wpff_qa_pairs', $clean );

		$display_title = isset( $_POST['wpff_display_title'] ) ? '1' : '0';
		update_post_meta( $post_id, '_wpff_display_title', $display_title );

		update_post_meta( $post_id, '_wpff_title_font_size', $this->sanitize_px_field( 'wpff_title_font_size', 8, 96 ) );
		update_post_meta( $post_id, '_wpff_description_font_size', $this->sanitize_px_field( 'wpff_description_font_size', 8, 96 ) );
		update_post_meta( $post_id, '_wpff_item_spacing', $this->sanitize_px_field( 'wpff_item_spacing', 0, 100 ) );
		update_post_meta( $post_id, '_wpff_title_padding_y', $this->sanitize_px_field( 'wpff_title_padding_y', 0, 100 ) );

		$view_mode = isset( $_POST['wpff_view_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['wpff_view_mode'] ) ) : '';
		if ( ! in_array( $view_mode, array( 'accordion', 'flat' ), true ) ) {
			$view_mode = '';
		}
		update_post_meta( $post_id, '_wpff_view_mode', $view_mode );

		update_post_meta( $post_id, '_wpff_title_bg_color', $this->sanitize_color_override_field( 'wpff_title_bg_color_override', 'wpff_title_bg_color' ) );
		update_post_meta( $post_id, '_wpff_title_font_color', $this->sanitize_inherit_color_field( 'wpff_title_font_color_inherit', 'wpff_title_font_color' ) );
		update_post_meta( $post_id, '_wpff_description_font_color', $this->sanitize_inherit_color_field( 'wpff_description_font_color_inherit', 'wpff_description_font_color' ) );
		update_post_meta( $post_id, '_wpff_active_border_color', $this->sanitize_color_override_field( 'wpff_active_border_color_override', 'wpff_active_border_color' ) );
		update_post_meta( $post_id, '_wpff_inactive_border_color', $this->sanitize_color_override_field( 'wpff_inactive_border_color_override', 'wpff_inactive_border_color' ) );
	}

	/**
	 * Reads a per-item numeric px field from $_POST, clamping to the given range.
	 * Returns '' (meaning "use global default") when the field was left blank.
	 */
	private function sanitize_px_field( string $field, int $min, int $max ): string {
		if ( ! isset( $_POST[ $field ] ) || '' === $_POST[ $field ] ) {
			return '';
		}

		$size = (int) $_POST[ $field ];
		return (string) max( $min, min( $max, $size ) );
	}

	/**
	 * Reads a per-item color override from $_POST. A checkbox distinguishes "inherit global"
	 * from an explicit override, since a native color input can't itself represent a blank value.
	 * Returns '' (inherit) when the checkbox is unticked or the submitted color is invalid.
	 */
	private function sanitize_color_override_field( string $checkbox_field, string $color_field ): string {
		if ( ! isset( $_POST[ $checkbox_field ] ) || ! isset( $_POST[ $color_field ] ) ) {
			return '';
		}

		$color = sanitize_hex_color( wp_unslash( $_POST[ $color_field ] ) );
		return null !== $color ? $color : '';
	}

	/**
	 * Reads a color field whose checkbox means "inherit" (the opposite sense of
	 * sanitize_color_override_field()). Returns '' (inherit) when the checkbox is
	 * ticked, missing, or the submitted color is invalid; otherwise the sanitized hex.
	 */
	private function sanitize_inherit_color_field( string $inherit_checkbox_field, string $color_field ): string {
		if ( isset( $_POST[ $inherit_checkbox_field ] ) || ! isset( $_POST[ $color_field ] ) ) {
			return '';
		}

		$color = sanitize_hex_color( wp_unslash( $_POST[ $color_field ] ) );
		return null !== $color ? $color : '';
	}

	/**
	 * Sanitize a raw array of question/answer pairs, dropping entirely empty rows.
	 * Shared by the meta box save handler and the CSV importer.
	 */
	private function sanitize_qa_pairs( array $raw_pairs ): array {
		$clean = array();

		foreach ( $raw_pairs as $pair ) {
			$question = isset( $pair['question'] ) ? sanitize_text_field( $pair['question'] ) : '';
			$answer   = isset( $pair['answer'] ) ? wp_kses_post( $pair['answer'] ) : '';

			if ( '' === $question && '' === $answer ) {
				continue;
			}

			$clean[] = array(
				'question' => $question,
				'answer'   => $answer,
			);
		}

		return $clean;
	}

	// -------------------------------------------------------------------------
	// Admin columns
	// -------------------------------------------------------------------------

	public function faq_admin_columns( array $columns ): array {
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'title' === $key ) {
				$new['question_count'] = __( 'Questions', 'wpff-faq' );
				$new['shortcode']      = __( 'Shortcode', 'wpff-faq' );
			}
		}
		return $new;
	}

	public function faq_admin_column_content( string $column, int $post_id ): void {
		if ( 'question_count' === $column ) {
			$pairs = get_post_meta( $post_id, '_wpff_qa_pairs', true );
			echo is_array( $pairs ) ? count( $pairs ) : 0;
		}

		if ( 'shortcode' === $column ) {
			echo '<code style="user-select:all">[wpff_faq id="' . esc_attr( $post_id ) . '"]</code>';
		}
	}

	// -------------------------------------------------------------------------
	// WooCommerce: product FAQ selector
	// -------------------------------------------------------------------------

	public function add_product_faq_field(): void {
		global $post;

		$faq_posts = get_posts(
			array(
				'post_type'      => 'wpff_faq',
				'posts_per_page' => -1,
				'post_status'    => 'publish',
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		$options = array( '' => __( '— Select FAQ —', 'wpff-faq' ) );
		foreach ( $faq_posts as $faq ) {
			$count               = get_post_meta( $faq->ID, '_wpff_qa_pairs', true );
			$count               = is_array( $count ) ? count( $count ) : 0;
			$options[ $faq->ID ] = esc_html( $faq->post_title ) . ' (' . $count . ' Q)';
		}

		echo '<div class="options_group">';
		woocommerce_wp_select(
			array(
				'id'          => '_wpff_faq_id',
				'label'       => __( 'FAQ', 'wpff-faq' ),
				'options'     => $options,
				'desc_tip'    => true,
				'description' => __( 'Select a FAQ set to display in the FAQ tab on this product page.', 'wpff-faq' ),
			)
		);
		echo '</div>';
	}

	public function save_product_faq_field( int $post_id ): void {
		$faq_id = isset( $_POST['_wpff_faq_id'] ) ? sanitize_text_field( $_POST['_wpff_faq_id'] ) : '';
		update_post_meta( $post_id, '_wpff_faq_id', $faq_id );
	}

	// -------------------------------------------------------------------------
	// WooCommerce: FAQ tab
	// -------------------------------------------------------------------------

	public function register_faq_tab( array $tabs ): array {
		global $product;

		if ( ! $product instanceof WC_Product ) {
			return $tabs;
		}

		$faq_id = get_post_meta( $product->get_id(), '_wpff_faq_id', true );
		if ( empty( $faq_id ) ) {
			return $tabs;
		}

		$pairs = get_post_meta( (int) $faq_id, '_wpff_qa_pairs', true );
		if ( empty( $pairs ) || ! is_array( $pairs ) ) {
			return $tabs;
		}

		$tabs['wpff_faq'] = array(
			'title'    => __( 'FAQ', 'wpff-faq' ),
			'priority' => 50,
			'callback' => array( $this, 'render_faq_tab' ),
		);

		return $tabs;
	}

	public function render_faq_tab(): void {
		global $product;

		$faq_id = get_post_meta( $product->get_id(), '_wpff_faq_id', true );
		$pairs  = get_post_meta( (int) $faq_id, '_wpff_qa_pairs', true );

		if ( empty( $pairs ) || ! is_array( $pairs ) ) {
			return;
		}

		$title = $this->get_faq_title( (int) $faq_id );
		echo $this->render_faq_html( $pairs, $title, (int) $faq_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	private function render_faq_html( array $pairs, string $title = '', int $faq_id = 0 ): string {
		$settings = $this->get_effective_display_settings( $faq_id );
		$is_flat  = 'flat' === $settings['view_mode'];

		$title_color = ( '' !== $settings['title_font_color'] ) ? $settings['title_font_color'] : 'inherit';
		$desc_color  = ( '' !== $settings['description_font_color'] ) ? $settings['description_font_color'] : 'inherit';

		$style = sprintf(
			'--wpff-faq-title-size:%dpx;--wpff-faq-desc-size:%dpx;--wpff-faq-title-bg:%s;--wpff-faq-title-color:%s;--wpff-faq-desc-color:%s;--wpff-faq-border-active:%s;--wpff-faq-border-inactive:%s;--wpff-faq-item-gap:%dpx;--wpff-faq-title-padding-y:%dpx;',
			$settings['title_font_size'],
			$settings['description_font_size'],
			$settings['title_bg_color'],
			$title_color,
			$desc_color,
			$settings['active_border_color'],
			$settings['inactive_border_color'],
			$settings['item_spacing'],
			$settings['title_padding_y']
		);

		$wrapper_class = 'wpff-faq' . ( $is_flat ? ' wpff-faq--flat' : '' );

		$html = '<div class="' . esc_attr( $wrapper_class ) . '" style="' . esc_attr( $style ) . '">';

		if ( '' !== $title ) {
			$html .= '<h3 class="wpff-faq__title">' . esc_html( $title ) . '</h3>';
		}

		$html .= '<div class="wpff-faq__list">';

		// A shared name="" groups <details> into a native, JS-free exclusive accordion
		// (opening one closes the others) in browsers that support it; unsupported
		// browsers just ignore it and every item toggles independently as before.
		$group_name = 'wpff-faq-group-' . ( ++$this->render_instance );
		$is_first   = true;

		foreach ( $pairs as $pair ) {
			$question = ! empty( $pair['question'] ) ? $pair['question'] : '';
			$answer   = ! empty( $pair['answer'] ) ? $pair['answer'] : '';

			if ( '' === $question ) {
				continue;
			}

			$body = '<div class="wpff-faq__body">' . wp_kses_post( wpautop( $answer ) ) . '</div>';

			if ( $is_flat ) {
				$html .= '<div class="wpff-faq__item wpff-faq__item--flat">';
				$html .= '<div class="wpff-faq__summary">' . esc_html( $question ) . '</div>';
				$html .= $body;
				$html .= '</div>';
			} else {
				$details_attrs  = ( $settings['first_open'] && $is_first ) ? ' open' : '';
				$details_attrs .= $settings['one_at_a_time'] ? ' name="' . esc_attr( $group_name ) . '"' : '';

				$html .= '<details class="wpff-faq__item"' . $details_attrs . '>';
				$html .= '<summary class="wpff-faq__summary">';
				$html .= '<svg class="wpff-faq__icon" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>';
				$html .= esc_html( $question );
				$html .= '</summary>';
				$html .= $body;
				$html .= '</details>';
			}

			$is_first = false;
		}

		$html .= '</div></div>';

		return $html;
	}

	/**
	 * Global display defaults (font sizes/colors, view mode, spacing, padding),
	 * merged over hardcoded fallbacks. Also the values a "Reset to Defaults" restores.
	 */
	private function get_global_display_settings(): array {
		$defaults = array(
			'title_font_size'        => 16,
			'description_font_size'  => 15,
			'view_mode'              => 'accordion',
			'title_bg_color'         => '#ffffff',
			'title_font_color'       => '', // '' = inherit the theme's text color.
			'description_font_color' => '', // '' = inherit the theme's text color.
			'active_border_color'    => '#1a1a1a',
			'inactive_border_color'  => '#d8d8d4',
			'first_open'             => false,
			'one_at_a_time'          => false,
			'item_spacing'           => 8,
			'title_padding_y'        => 16,
		);

		$saved = get_option( 'wpff_faq_settings', array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		return wp_parse_args( $saved, $defaults );
	}

	/**
	 * Global settings with any per-FAQ overrides applied.
	 */
	private function get_effective_display_settings( int $faq_id ): array {
		$settings = $this->get_global_display_settings();

		if ( $faq_id <= 0 ) {
			return $settings;
		}

		$title_size = get_post_meta( $faq_id, '_wpff_title_font_size', true );
		if ( '' !== $title_size ) {
			$settings['title_font_size'] = (int) $title_size;
		}

		$desc_size = get_post_meta( $faq_id, '_wpff_description_font_size', true );
		if ( '' !== $desc_size ) {
			$settings['description_font_size'] = (int) $desc_size;
		}

		$view_mode = get_post_meta( $faq_id, '_wpff_view_mode', true );
		if ( in_array( $view_mode, array( 'accordion', 'flat' ), true ) ) {
			$settings['view_mode'] = $view_mode;
		}

		$title_bg_color = get_post_meta( $faq_id, '_wpff_title_bg_color', true );
		if ( '' !== $title_bg_color ) {
			$settings['title_bg_color'] = $title_bg_color;
		}

		$title_font_color = get_post_meta( $faq_id, '_wpff_title_font_color', true );
		if ( '' !== $title_font_color ) {
			$settings['title_font_color'] = $title_font_color;
		}

		$desc_font_color = get_post_meta( $faq_id, '_wpff_description_font_color', true );
		if ( '' !== $desc_font_color ) {
			$settings['description_font_color'] = $desc_font_color;
		}

		$active_border_color = get_post_meta( $faq_id, '_wpff_active_border_color', true );
		if ( '' !== $active_border_color ) {
			$settings['active_border_color'] = $active_border_color;
		}

		$inactive_border_color = get_post_meta( $faq_id, '_wpff_inactive_border_color', true );
		if ( '' !== $inactive_border_color ) {
			$settings['inactive_border_color'] = $inactive_border_color;
		}

		$item_spacing = get_post_meta( $faq_id, '_wpff_item_spacing', true );
		if ( '' !== $item_spacing ) {
			$settings['item_spacing'] = (int) $item_spacing;
		}

		$title_padding_y = get_post_meta( $faq_id, '_wpff_title_padding_y', true );
		if ( '' !== $title_padding_y ) {
			$settings['title_padding_y'] = (int) $title_padding_y;
		}

		return $settings;
	}

	// -------------------------------------------------------------------------
	// Gutenberg block
	// -------------------------------------------------------------------------

	public function register_block(): void {
		register_block_type(
			'wpff-faq/faq',
			array(
				'render_callback' => array( $this, 'render_block' ),
				'attributes'      => array(
					'faqId' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);
	}

	public function enqueue_block_editor_assets(): void {
		$faq_posts = get_posts(
			array(
				'post_type'      => 'wpff_faq',
				'posts_per_page' => -1,
				'post_status'    => 'publish',
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		$options = array();
		foreach ( $faq_posts as $faq ) {
			$count     = get_post_meta( $faq->ID, '_wpff_qa_pairs', true );
			$count     = is_array( $count ) ? count( $count ) : 0;
			$options[] = array(
				'value' => $faq->ID,
				'label' => $faq->post_title . ' (' . $count . ' Q)',
			);
		}

		wp_enqueue_script(
			'wpff-faq-block-editor',
			WPFF_FAQ_URL . 'blocks/wpff-faq/editor.js',
			array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-i18n' ),
			WPFF_FAQ_VERSION,
			true
		);

		wp_localize_script(
			'wpff-faq-block-editor',
			'wpffFaqBlock',
			array( 'faqs' => $options )
		);
	}

	public function render_block( array $attributes ): string {
		$id = isset( $attributes['faqId'] ) ? absint( $attributes['faqId'] ) : 0;

		if ( ! $id ) {
			return '';
		}

		$pairs = get_post_meta( $id, '_wpff_qa_pairs', true );

		if ( empty( $pairs ) || ! is_array( $pairs ) ) {
			return '';
		}

		wp_enqueue_style(
			'wpff-faq',
			WPFF_FAQ_URL . 'assets/css/wpff-faq.css',
			array(),
			WPFF_FAQ_VERSION
		);

		if ( ! isset( $this->shortcode_schema_pairs[ $id ] ) ) {
			$this->shortcode_schema_pairs[ $id ] = $pairs;
		}

		$title = $this->get_faq_title( $id );
		return $this->render_faq_html( $pairs, $title, $id );
	}

	// -------------------------------------------------------------------------
	// Shortcode
	// -------------------------------------------------------------------------

	public function render_shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts, 'wpff_faq' );
		$id   = absint( $atts['id'] );

		if ( ! $id ) {
			return '';
		}

		$pairs = get_post_meta( $id, '_wpff_qa_pairs', true );

		if ( empty( $pairs ) || ! is_array( $pairs ) ) {
			return '';
		}

		wp_enqueue_style(
			'wpff-faq',
			WPFF_FAQ_URL . 'assets/css/wpff-faq.css',
			array(),
			WPFF_FAQ_VERSION
		);

		// Accumulate for merged schema output in wp_footer (keyed by ID deduplicates same shortcode used twice).
		if ( ! isset( $this->shortcode_schema_pairs[ $id ] ) ) {
			$this->shortcode_schema_pairs[ $id ] = $pairs;
		}

		$title = $this->get_faq_title( $id );
		return $this->render_faq_html( $pairs, $title, $id );
	}

	public function add_shortcode_meta_box(): void {
		add_meta_box(
			'wpff_faq_shortcode',
			__( 'Shortcode', 'wpff-faq' ),
			array( $this, 'render_shortcode_meta_box' ),
			'wpff_faq',
			'side',
			'default'
		);
	}

	public function render_shortcode_meta_box( WP_Post $post ): void {
		$shortcode = '[wpff_faq id="' . $post->ID . '"]';
		?>
		<p style="margin:0 0 8px;"><?php esc_html_e( 'Use this shortcode to embed the FAQ anywhere:', 'wpff-faq' ); ?></p>
		<input
			type="text"
			readonly
			value="<?php echo esc_attr( $shortcode ); ?>"
			id="wpff-shortcode-input"
			style="width:100%;font-family:monospace;"
		/>
		<button
			type="button"
			style="margin-top:8px;"
			class="button button-secondary"
			onclick="(function(btn){var inp=document.getElementById('wpff-shortcode-input');inp.select();inp.setSelectionRange(0,99999);navigator.clipboard&&navigator.clipboard.writeText(inp.value).then(function(){btn.textContent='<?php echo esc_js( __( 'Copied!', 'wpff-faq' ) ); ?>';setTimeout(function(){btn.textContent='<?php echo esc_js( __( 'Copy', 'wpff-faq' ) ); ?>';},2000)});})(this)"
		><?php esc_html_e( 'Copy', 'wpff-faq' ); ?></button>
		<?php
	}

	// -------------------------------------------------------------------------
	// Display Options meta box
	// -------------------------------------------------------------------------

	public function add_display_options_meta_box(): void {
		add_meta_box(
			'wpff_faq_display_options',
			__( 'Display Options', 'wpff-faq' ),
			array( $this, 'render_display_options_meta_box' ),
			'wpff_faq',
			'side',
			'low'
		);
	}

	public function render_display_options_meta_box( WP_Post $post ): void {
		$value   = get_post_meta( $post->ID, '_wpff_display_title', true );
		$checked = ( '' === $value ) || ( '1' === $value );

		$title_size            = get_post_meta( $post->ID, '_wpff_title_font_size', true );
		$desc_size             = get_post_meta( $post->ID, '_wpff_description_font_size', true );
		$view_mode             = get_post_meta( $post->ID, '_wpff_view_mode', true );
		$title_bg_color        = get_post_meta( $post->ID, '_wpff_title_bg_color', true );
		$title_font_color      = get_post_meta( $post->ID, '_wpff_title_font_color', true );
		$desc_font_color       = get_post_meta( $post->ID, '_wpff_description_font_color', true );
		$active_border_color   = get_post_meta( $post->ID, '_wpff_active_border_color', true );
		$inactive_border_color = get_post_meta( $post->ID, '_wpff_inactive_border_color', true );
		$item_spacing          = get_post_meta( $post->ID, '_wpff_item_spacing', true );
		$title_padding_y       = get_post_meta( $post->ID, '_wpff_title_padding_y', true );

		$global      = $this->get_global_display_settings();
		$global_view = ( 'flat' === $global['view_mode'] )
			? __( 'Flat', 'wpff-faq' )
			: __( 'Accordion', 'wpff-faq' );
		?>
		<label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
			<input
				type="checkbox"
				name="wpff_display_title"
				value="1"
				<?php checked( $checked ); ?>
			/>
			<?php esc_html_e( 'Display title', 'wpff-faq' ); ?>
		</label>

		<hr style="margin:14px 0;" />

		<p class="wpff-display-option-label"><?php esc_html_e( 'Question font size', 'wpff-faq' ); ?></p>
		<input
			type="number"
			min="8"
			max="96"
			name="wpff_title_font_size"
			value="<?php echo esc_attr( $title_size ); ?>"
			placeholder="<?php echo esc_attr( $global['title_font_size'] ); ?>"
			class="small-text"
		/> px

		<p class="wpff-display-option-label"><?php esc_html_e( 'Answer font size', 'wpff-faq' ); ?></p>
		<input
			type="number"
			min="8"
			max="96"
			name="wpff_description_font_size"
			value="<?php echo esc_attr( $desc_size ); ?>"
			placeholder="<?php echo esc_attr( $global['description_font_size'] ); ?>"
			class="small-text"
		/> px
		<p class="description" style="margin-top:4px;"><?php esc_html_e( 'Leave blank to use the global default.', 'wpff-faq' ); ?></p>

		<p class="wpff-display-option-label"><?php esc_html_e( 'View', 'wpff-faq' ); ?></p>
		<select name="wpff_view_mode" style="width:100%;">
			<option value="" <?php selected( '', $view_mode ); ?>>
				<?php
				/* translators: %s: global default view label (Accordion/Flat) */
				printf( esc_html__( 'Use global default (%s)', 'wpff-faq' ), esc_html( $global_view ) );
				?>
			</option>
			<option value="accordion" <?php selected( 'accordion', $view_mode ); ?>><?php esc_html_e( 'Accordion (click to expand)', 'wpff-faq' ); ?></option>
			<option value="flat" <?php selected( 'flat', $view_mode ); ?>><?php esc_html_e( 'Flat (always visible)', 'wpff-faq' ); ?></option>
		</select>

		<hr style="margin:14px 0;" />

		<label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
			<input
				type="checkbox"
				name="wpff_title_bg_color_override"
				value="1"
				<?php checked( '' !== $title_bg_color ); ?>
			/>
			<?php esc_html_e( 'Custom question background color', 'wpff-faq' ); ?>
		</label>
		<input
			type="color"
			name="wpff_title_bg_color"
			value="<?php echo esc_attr( '' !== $title_bg_color ? $title_bg_color : $global['title_bg_color'] ); ?>"
			style="margin-top:6px;"
		/>

		<p class="wpff-display-option-label" style="margin-top:12px;"><?php esc_html_e( 'Question font color', 'wpff-faq' ); ?></p>
		<label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
			<input
				type="checkbox"
				name="wpff_title_font_color_inherit"
				value="1"
				<?php checked( '' === $title_font_color ); ?>
				onchange="document.getElementById('wpff-meta-title-font-color').style.display = this.checked ? 'none' : 'block';"
			/>
			<?php esc_html_e( 'Inherit from global default', 'wpff-faq' ); ?>
		</label>
		<input
			type="color"
			id="wpff-meta-title-font-color"
			name="wpff_title_font_color"
			value="<?php echo esc_attr( '' !== $title_font_color ? $title_font_color : ( '' !== $global['title_font_color'] ? $global['title_font_color'] : '#1a1a1a' ) ); ?>"
			style="margin-top:6px;<?php echo ( '' === $title_font_color ) ? 'display:none;' : ''; ?>"
		/>

		<hr style="margin:14px 0;" />

		<p class="wpff-display-option-label"><?php esc_html_e( 'Answer font color', 'wpff-faq' ); ?></p>
		<label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
			<input
				type="checkbox"
				name="wpff_description_font_color_inherit"
				value="1"
				<?php checked( '' === $desc_font_color ); ?>
				onchange="document.getElementById('wpff-meta-desc-font-color').style.display = this.checked ? 'none' : 'block';"
			/>
			<?php esc_html_e( 'Inherit from global default', 'wpff-faq' ); ?>
		</label>
		<input
			type="color"
			id="wpff-meta-desc-font-color"
			name="wpff_description_font_color"
			value="<?php echo esc_attr( '' !== $desc_font_color ? $desc_font_color : ( '' !== $global['description_font_color'] ? $global['description_font_color'] : '#555555' ) ); ?>"
			style="margin-top:6px;<?php echo ( '' === $desc_font_color ) ? 'display:none;' : ''; ?>"
		/>

		<hr style="margin:14px 0;" />

		<label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
			<input
				type="checkbox"
				name="wpff_active_border_color_override"
				value="1"
				<?php checked( '' !== $active_border_color ); ?>
			/>
			<?php esc_html_e( 'Custom active item border color', 'wpff-faq' ); ?>
		</label>
		<input
			type="color"
			name="wpff_active_border_color"
			value="<?php echo esc_attr( '' !== $active_border_color ? $active_border_color : $global['active_border_color'] ); ?>"
			style="margin-top:6px;"
		/>

		<label style="display:flex;align-items:center;gap:6px;cursor:pointer;margin-top:12px;">
			<input
				type="checkbox"
				name="wpff_inactive_border_color_override"
				value="1"
				<?php checked( '' !== $inactive_border_color ); ?>
			/>
			<?php esc_html_e( 'Custom inactive item border color', 'wpff-faq' ); ?>
		</label>
		<input
			type="color"
			name="wpff_inactive_border_color"
			value="<?php echo esc_attr( '' !== $inactive_border_color ? $inactive_border_color : $global['inactive_border_color'] ); ?>"
			style="margin-top:6px;"
		/>

		<p class="wpff-display-option-label"><?php esc_html_e( 'Question vertical padding', 'wpff-faq' ); ?></p>
		<input
			type="number"
			min="0"
			max="100"
			name="wpff_title_padding_y"
			value="<?php echo esc_attr( $title_padding_y ); ?>"
			placeholder="<?php echo esc_attr( $global['title_padding_y'] ); ?>"
			class="small-text"
		/> px

		<p class="wpff-display-option-label"><?php esc_html_e( 'Space between questions', 'wpff-faq' ); ?></p>
		<input
			type="number"
			min="0"
			max="100"
			name="wpff_item_spacing"
			value="<?php echo esc_attr( $item_spacing ); ?>"
			placeholder="<?php echo esc_attr( $global['item_spacing'] ); ?>"
			class="small-text"
		/> px
		<p class="description" style="margin-top:4px;"><?php esc_html_e( 'Leave blank to use the global default.', 'wpff-faq' ); ?></p>
		<?php
	}

	private function get_faq_title( int $faq_id ): string {
		$value = get_post_meta( $faq_id, '_wpff_display_title', true );
		$show  = ( '' === $value ) || ( '1' === $value );

		if ( ! $show ) {
			return '';
		}

		$post = get_post( $faq_id );
		return ( $post instanceof WP_Post ) ? $post->post_title : '';
	}

	// -------------------------------------------------------------------------
	// FAQPage JSON-LD schema
	// -------------------------------------------------------------------------

	public function output_faq_schema(): void {
		if ( ! is_product() ) {
			return;
		}

		global $product;

		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$faq_id = get_post_meta( $product->get_id(), '_wpff_faq_id', true );
		if ( empty( $faq_id ) ) {
			return;
		}

		$pairs = get_post_meta( (int) $faq_id, '_wpff_qa_pairs', true );
		if ( empty( $pairs ) || ! is_array( $pairs ) ) {
			return;
		}

		$this->print_faq_schema_json( $pairs );
	}

	public function output_shortcode_faq_schema(): void {
		if ( empty( $this->shortcode_schema_pairs ) ) {
			return;
		}

		// Flatten all collected FAQ pairs from every shortcode on the page into one list.
		$all_pairs = array_merge( ...array_values( $this->shortcode_schema_pairs ) );

		$this->print_faq_schema_json( $all_pairs );
	}

	private function print_faq_schema_json( array $pairs ): void {
		$entities = array();
		foreach ( $pairs as $pair ) {
			$question = ! empty( $pair['question'] ) ? trim( $pair['question'] ) : '';
			$answer   = ! empty( $pair['answer'] ) ? trim( strip_tags( $pair['answer'] ) ) : '';

			if ( '' === $question || '' === $answer ) {
				continue;
			}

			$entities[] = array(
				'@type'          => 'Question',
				'name'           => $question,
				'acceptedAnswer' => array(
					'@type' => 'Answer',
					'text'  => $answer,
				),
			);
		}

		if ( empty( $entities ) ) {
			return;
		}

		$schema = array(
			'@context'   => 'https://schema.org',
			'@type'      => 'FAQPage',
			'mainEntity' => $entities,
		);

		echo '<script type="application/ld+json">'
			. wp_json_encode( $schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES )
			. '</script>' . PHP_EOL;
	}

	// -------------------------------------------------------------------------
	// wp_kses: allow <details> / <summary class="wpff-faq__summary">
	// -------------------------------------------------------------------------

	public function allow_details_tags( array $tags, $context ): array {
		$tags['details'] = array(
			'class' => true,
			'style' => true,
			'open'  => true,
		);
		$tags['summary'] = array(
			'class' => true,
			'style' => true,
		);
		return $tags;
	}

	// -------------------------------------------------------------------------
	// Ajax: render a fresh row with a real server-side wp_editor() instance
	// -------------------------------------------------------------------------

	public function ajax_new_row(): void {
		check_ajax_referer( 'wpff_faq_new_row', 'nonce' );

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( -1, 403 );
		}

		$index = isset( $_POST['index'] ) ? absint( $_POST['index'] ) : 0;

		ob_start();
		$this->render_qa_row(
			$index,
			array(
				'question' => '',
				'answer'   => '',
			)
		);
		$html = ob_get_clean();

		wp_send_json_success( array( 'html' => $html ) );
	}

	// -------------------------------------------------------------------------
	// Asset enqueueing
	// -------------------------------------------------------------------------

	public function enqueue_frontend_assets(): void {
		if ( ! is_product() ) {
			return;
		}

		global $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$faq_id = get_post_meta( $product->get_id(), '_wpff_faq_id', true );
		if ( empty( $faq_id ) ) {
			return;
		}

		wp_enqueue_style(
			'wpff-faq',
			WPFF_FAQ_URL . 'assets/css/wpff-faq.css',
			array(),
			WPFF_FAQ_VERSION
		);
	}

	public function enqueue_admin_assets( string $hook ): void {
		$screen = get_current_screen();
		if ( ! $screen || 'wpff_faq' !== $screen->post_type ) {
			return;
		}

		wp_enqueue_style(
			'wpff-faq-admin',
			WPFF_FAQ_URL . 'assets/css/wpff-faq-admin.css',
			array(),
			WPFF_FAQ_VERSION
		);

		wp_enqueue_script(
			'wpff-faq-admin',
			WPFF_FAQ_URL . 'assets/js/wpff-faq-admin.js',
			array(),
			WPFF_FAQ_VERSION,
			true
		);

		wp_localize_script(
			'wpff-faq-admin',
			'wpffFaq',
			array(
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'nonce'         => wp_create_nonce( 'wpff_faq_new_row' ),
				'confirmRemove' => __( 'Remove this question?', 'wpff-faq' ),
			)
		);
	}

	// -------------------------------------------------------------------------
	// CSV import
	// -------------------------------------------------------------------------

	public function add_import_menu(): void {
		$hook = add_submenu_page(
			'edit.php?post_type=wpff_faq',
			__( 'Import FAQs from CSV', 'wpff-faq' ),
			__( 'Import CSV', 'wpff-faq' ),
			'manage_options',
			'wpff-faq-import',
			array( $this, 'render_import_page' )
		);

		if ( $hook ) {
			add_action( "load-{$hook}", array( $this, 'handle_import_submission' ) );
		}
	}

	/**
	 * Handles the uploaded CSV on submit, then redirects back to the import page
	 * (Post/Redirect/Get) with the result stashed in a short-lived transient.
	 */
	public function handle_import_submission(): void {
		if ( ! isset( $_POST['wpff_faq_import_nonce'] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST['wpff_faq_import_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'wpff_faq_import' ) ) {
			wp_die( esc_html__( 'Security check failed. Please try again.', 'wpff-faq' ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'wpff-faq' ) );
		}

		if ( empty( $_FILES['wpff_faq_csv']['tmp_name'] ) || UPLOAD_ERR_OK !== $_FILES['wpff_faq_csv']['error'] ) {
			$this->redirect_with_import_notice( array( 'error' => __( 'Please choose a CSV file to upload.', 'wpff-faq' ) ) );
		}

		$tmp_name = $_FILES['wpff_faq_csv']['tmp_name'];
		$filename = sanitize_file_name( $_FILES['wpff_faq_csv']['name'] );
		$ext      = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );

		if ( 'csv' !== $ext || ! is_uploaded_file( $tmp_name ) ) {
			$this->redirect_with_import_notice( array( 'error' => __( 'Please upload a valid .csv file.', 'wpff-faq' ) ) );
		}

		$duplicate_mode = 'skip';
		if ( isset( $_POST['wpff_faq_duplicate_mode'] ) && 'update' === $_POST['wpff_faq_duplicate_mode'] ) {
			$duplicate_mode = 'update';
		}

		$result = $this->import_csv_file( $tmp_name, $duplicate_mode );
		$this->redirect_with_import_notice( $result );
	}

	private function redirect_with_import_notice( array $data ): void {
		set_transient( 'wpff_faq_import_notice_' . get_current_user_id(), $data, MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'edit.php?post_type=wpff_faq&page=wpff-faq-import' ) );
		exit;
	}

	/**
	 * Parses the uploaded CSV, groups rows by Title, and creates/updates FAQ posts.
	 * Rows sharing a Title become one FAQ's Q&A pairs. If a FAQ with a matching
	 * title already exists, the new pairs are merged into it instead of creating
	 * a duplicate post. $duplicate_mode controls what happens when an incoming
	 * question (matched case-insensitively) already exists for that title:
	 * 'skip' leaves the stored answer untouched, 'update' overwrites it.
	 */
	private function import_csv_file( string $path, string $duplicate_mode = 'skip' ): array {
		$handle = fopen( $path, 'r' );
		if ( false === $handle ) {
			return array( 'error' => __( 'Could not read the uploaded file.', 'wpff-faq' ) );
		}

		$header = fgetcsv( $handle );
		if ( false === $header ) {
			fclose( $handle );
			return array( 'error' => __( 'The CSV file appears to be empty.', 'wpff-faq' ) );
		}

		// Strip a UTF-8 BOM from the first header cell if present (either the raw BOM
		// bytes, or the "ï»¿" mojibake produced when a BOM'd file gets misread as Latin-1),
		// then normalize.
		$header[0] = str_replace( array( "\xEF\xBB\xBF", "\xC3\xAF\xC2\xBB\xC2\xBF" ), '', $header[0] );
		$header    = array_map(
			static function ( $cell ) {
				return strtolower( trim( $cell ) );
			},
			$header
		);

		$title_idx    = array_search( 'title', $header, true );
		$question_idx = array_search( 'question', $header, true );
		$answer_idx   = array_search( 'answer', $header, true );

		if ( false === $title_idx || false === $question_idx || false === $answer_idx ) {
			fclose( $handle );
			return array( 'error' => __( 'The CSV must have "Title", "Question" and "Answer" columns.', 'wpff-faq' ) );
		}

		$groups       = array();
		$skipped_rows = 0;

		while ( true ) {
			$row = fgetcsv( $handle );
			if ( false === $row ) {
				break;
			}

			$title    = isset( $row[ $title_idx ] ) ? trim( $row[ $title_idx ] ) : '';
			$question = isset( $row[ $question_idx ] ) ? trim( $row[ $question_idx ] ) : '';
			$answer   = isset( $row[ $answer_idx ] ) ? trim( $row[ $answer_idx ] ) : '';

			if ( '' === $title || ( '' === $question && '' === $answer ) ) {
				++$skipped_rows;
				continue;
			}

			$groups[ $title ][] = array(
				'question' => $question,
				'answer'   => $answer,
			);
		}

		fclose( $handle );

		if ( empty( $groups ) ) {
			return array( 'error' => __( 'No valid rows were found in the CSV.', 'wpff-faq' ) );
		}

		$created            = 0;
		$updated            = 0;
		$imported_rows      = 0;
		$duplicates_skipped = 0;
		$duplicates_updated = 0;

		foreach ( $groups as $title => $raw_pairs ) {
			$clean_pairs = $this->sanitize_qa_pairs( $raw_pairs );
			if ( empty( $clean_pairs ) ) {
				continue;
			}

			$existing       = $this->find_faq_by_title( $title );
			$existing_pairs = array();

			if ( $existing instanceof WP_Post ) {
				$existing_pairs = get_post_meta( $existing->ID, '_wpff_qa_pairs', true );
				if ( ! is_array( $existing_pairs ) ) {
					$existing_pairs = array();
				}
			}

			$merge               = $this->merge_qa_pairs( $existing_pairs, $clean_pairs, $duplicate_mode );
			$duplicates_skipped += $merge['duplicates_skipped'];
			$duplicates_updated += $merge['duplicates_updated'];
			$new_rows            = count( $merge['pairs'] ) - count( $existing_pairs );
			$imported_rows      += $new_rows;

			$changed = ( $new_rows > 0 ) || ( $merge['duplicates_updated'] > 0 );
			if ( ! $changed ) {
				continue;
			}

			if ( $existing instanceof WP_Post ) {
				update_post_meta( $existing->ID, '_wpff_qa_pairs', $merge['pairs'] );
				++$updated;
				continue;
			}

			$post_id = wp_insert_post(
				array(
					'post_type'   => 'wpff_faq',
					'post_title'  => $title,
					'post_status' => 'publish',
				),
				true
			);

			if ( is_wp_error( $post_id ) ) {
				continue;
			}

			update_post_meta( $post_id, '_wpff_qa_pairs', $merge['pairs'] );
			update_post_meta( $post_id, '_wpff_display_title', '1' );
			++$created;
		}

		return array(
			'created'            => $created,
			'updated'            => $updated,
			'imported_rows'      => $imported_rows,
			'skipped_rows'       => $skipped_rows,
			'duplicates_skipped' => $duplicates_skipped,
			'duplicates_updated' => $duplicates_updated,
		);
	}

	/**
	 * Merges incoming Q&A pairs into an existing set, using a case-insensitive,
	 * trimmed match on the question text to detect duplicates. In 'skip' mode a
	 * duplicate's stored answer is left untouched; in 'update' mode it's overwritten.
	 */
	private function merge_qa_pairs( array $existing_pairs, array $new_pairs, string $mode ): array {
		$merged             = $existing_pairs;
		$duplicates_skipped = 0;
		$duplicates_updated = 0;

		foreach ( $new_pairs as $new_pair ) {
			$match_index = null;

			foreach ( $merged as $index => $pair ) {
				if ( 0 === strcasecmp( trim( $pair['question'] ), trim( $new_pair['question'] ) ) ) {
					$match_index = $index;
					break;
				}
			}

			if ( null === $match_index ) {
				$merged[] = $new_pair;
				continue;
			}

			if ( 'update' === $mode ) {
				$merged[ $match_index ]['answer'] = $new_pair['answer'];
				++$duplicates_updated;
			} else {
				++$duplicates_skipped;
			}
		}

		return array(
			'pairs'              => $merged,
			'duplicates_skipped' => $duplicates_skipped,
			'duplicates_updated' => $duplicates_updated,
		);
	}

	private function find_faq_by_title( string $title ): ?WP_Post {
		$query = new WP_Query(
			array(
				'post_type'           => 'wpff_faq',
				'title'               => $title,
				'post_status'         => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page'      => 1,
				'no_found_rows'       => true,
				'ignore_sticky_posts' => true,
			)
		);

		return $query->have_posts() ? $query->posts[0] : null;
	}

	public function render_import_page(): void {
		$transient_key = 'wpff_faq_import_notice_' . get_current_user_id();
		$notice        = get_transient( $transient_key );
		if ( $notice ) {
			delete_transient( $transient_key );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Import FAQs from CSV', 'wpff-faq' ); ?></h1>

			<?php if ( $notice && ! empty( $notice['error'] ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $notice['error'] ); ?></p></div>
			<?php elseif ( $notice ) : ?>
				<div class="notice notice-success">
					<p>
						<?php
						printf(
							/* translators: 1: FAQs created, 2: FAQs updated, 3: new questions imported, 4: duplicate questions skipped, 5: duplicate answers updated, 6: rows skipped */
							esc_html__( '%1$d FAQ(s) created, %2$d FAQ(s) updated, %3$d new question(s) imported, %4$d duplicate question(s) skipped, %5$d duplicate answer(s) updated, %6$d row(s) skipped.', 'wpff-faq' ),
							(int) $notice['created'],
							(int) $notice['updated'],
							(int) $notice['imported_rows'],
							(int) $notice['duplicates_skipped'],
							(int) $notice['duplicates_updated'],
							(int) $notice['skipped_rows']
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<p>
				<?php esc_html_e( 'Upload a CSV file with "Title", "Question" and "Answer" columns. Rows sharing the same Title are grouped into a single FAQ. If a FAQ with a matching title already exists, the imported questions are merged into it.', 'wpff-faq' ); ?>
			</p>

			<form method="post" enctype="multipart/form-data">
				<?php wp_nonce_field( 'wpff_faq_import', 'wpff_faq_import_nonce' ); ?>
				<p>
					<input type="file" name="wpff_faq_csv" accept=".csv" required />
				</p>
				<p>
					<strong><?php esc_html_e( 'If a question already exists for a title:', 'wpff-faq' ); ?></strong><br />
					<label style="margin-right:16px;">
						<input type="radio" name="wpff_faq_duplicate_mode" value="skip" checked="checked" />
						<?php esc_html_e( 'Skip it (keep the existing answer)', 'wpff-faq' ); ?>
					</label>
					<label>
						<input type="radio" name="wpff_faq_duplicate_mode" value="update" />
						<?php esc_html_e( 'Update its answer', 'wpff-faq' ); ?>
					</label>
				</p>
				<?php submit_button( __( 'Upload & Import', 'wpff-faq' ) ); ?>
			</form>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Global display settings
	// -------------------------------------------------------------------------

	/**
	 * Adds a "Settings" link next to Deactivate on the Plugins list screen.
	 */
	public function add_settings_action_link( array $links ): array {
		$settings_link = '<a href="' . esc_url( admin_url( 'edit.php?post_type=wpff_faq&page=wpff-faq-settings' ) ) . '">' . esc_html__( 'Settings', 'wpff-faq' ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}

	public function add_settings_menu(): void {
		$hook = add_submenu_page(
			'edit.php?post_type=wpff_faq',
			__( 'FAQ Settings', 'wpff-faq' ),
			__( 'Settings', 'wpff-faq' ),
			'manage_options',
			'wpff-faq-settings',
			array( $this, 'render_settings_page' )
		);

		if ( $hook ) {
			add_action( "load-{$hook}", array( $this, 'handle_settings_submission' ) );
			add_action( "load-{$hook}", array( $this, 'handle_settings_reset' ) );
		}
	}

	public function handle_settings_submission(): void {
		if ( ! isset( $_POST['wpff_faq_settings_nonce'] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST['wpff_faq_settings_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'wpff_faq_settings' ) ) {
			wp_die( esc_html__( 'Security check failed. Please try again.', 'wpff-faq' ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'wpff-faq' ) );
		}

		$title_size = isset( $_POST['title_font_size'] ) ? (int) $_POST['title_font_size'] : 16;
		$desc_size  = isset( $_POST['description_font_size'] ) ? (int) $_POST['description_font_size'] : 15;
		$view_mode  = ( isset( $_POST['view_mode'] ) && 'flat' === $_POST['view_mode'] ) ? 'flat' : 'accordion';

		$title_bg_color = isset( $_POST['title_bg_color'] ) ? sanitize_hex_color( wp_unslash( $_POST['title_bg_color'] ) ) : null;
		if ( null === $title_bg_color ) {
			$title_bg_color = '#ffffff';
		}

		$title_font_color = $this->sanitize_inherit_color_field( 'title_font_color_inherit', 'title_font_color' );
		$desc_font_color  = $this->sanitize_inherit_color_field( 'description_font_color_inherit', 'description_font_color' );

		$active_border_color = isset( $_POST['active_border_color'] ) ? sanitize_hex_color( wp_unslash( $_POST['active_border_color'] ) ) : null;
		if ( null === $active_border_color ) {
			$active_border_color = '#1a1a1a';
		}

		$inactive_border_color = isset( $_POST['inactive_border_color'] ) ? sanitize_hex_color( wp_unslash( $_POST['inactive_border_color'] ) ) : null;
		if ( null === $inactive_border_color ) {
			$inactive_border_color = '#d8d8d4';
		}

		$item_spacing    = isset( $_POST['item_spacing'] ) ? (int) $_POST['item_spacing'] : 8;
		$title_padding_y = isset( $_POST['title_padding_y'] ) ? (int) $_POST['title_padding_y'] : 16;

		$first_open    = isset( $_POST['first_open'] );
		$one_at_a_time = isset( $_POST['one_at_a_time'] );

		$settings = array(
			'title_font_size'        => max( 8, min( 96, $title_size ) ),
			'description_font_size'  => max( 8, min( 96, $desc_size ) ),
			'view_mode'              => $view_mode,
			'title_bg_color'         => $title_bg_color,
			'title_font_color'       => $title_font_color,
			'description_font_color' => $desc_font_color,
			'active_border_color'    => $active_border_color,
			'inactive_border_color'  => $inactive_border_color,
			'first_open'             => $first_open,
			'one_at_a_time'          => $one_at_a_time,
			'item_spacing'           => max( 0, min( 100, $item_spacing ) ),
			'title_padding_y'        => max( 0, min( 100, $title_padding_y ) ),
		);

		update_option( 'wpff_faq_settings', $settings );

		set_transient( 'wpff_faq_settings_notice_' . get_current_user_id(), 'saved', MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'edit.php?post_type=wpff_faq&page=wpff-faq-settings' ) );
		exit;
	}

	/**
	 * Resets all global display settings back to the hardcoded defaults in
	 * get_global_display_settings() by simply deleting the saved option.
	 */
	public function handle_settings_reset(): void {
		if ( ! isset( $_POST['wpff_faq_settings_reset_nonce'] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST['wpff_faq_settings_reset_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'wpff_faq_settings_reset' ) ) {
			wp_die( esc_html__( 'Security check failed. Please try again.', 'wpff-faq' ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'wpff-faq' ) );
		}

		delete_option( 'wpff_faq_settings' );

		set_transient( 'wpff_faq_settings_notice_' . get_current_user_id(), 'reset', MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'edit.php?post_type=wpff_faq&page=wpff-faq-settings' ) );
		exit;
	}

	public function render_settings_page(): void {
		$transient_key = 'wpff_faq_settings_notice_' . get_current_user_id();
		$notice        = get_transient( $transient_key );
		if ( $notice ) {
			delete_transient( $transient_key );
		}

		$settings = $this->get_global_display_settings();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'FAQ Settings', 'wpff-faq' ); ?></h1>

			<?php if ( 'saved' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'wpff-faq' ); ?></p></div>
			<?php elseif ( 'reset' === $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings reset to defaults.', 'wpff-faq' ); ?></p></div>
			<?php endif; ?>

			<p>
				<?php esc_html_e( 'These are the default display settings used by every FAQ. Individual FAQs can override them from their own "Display Options" panel.', 'wpff-faq' ); ?>
			</p>

			<form method="post">
				<?php wp_nonce_field( 'wpff_faq_settings', 'wpff_faq_settings_nonce' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wpff-title-font-size"><?php esc_html_e( 'Question font size', 'wpff-faq' ); ?></label></th>
						<td>
							<input
								type="number"
								min="8"
								max="96"
								id="wpff-title-font-size"
								name="title_font_size"
								value="<?php echo esc_attr( $settings['title_font_size'] ); ?>"
								class="small-text"
							/> px
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpff-desc-font-size"><?php esc_html_e( 'Answer font size', 'wpff-faq' ); ?></label></th>
						<td>
							<input
								type="number"
								min="8"
								max="96"
								id="wpff-desc-font-size"
								name="description_font_size"
								value="<?php echo esc_attr( $settings['description_font_size'] ); ?>"
								class="small-text"
							/> px
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Default view', 'wpff-faq' ); ?></th>
						<td>
							<label style="display:block;">
								<input type="radio" name="view_mode" value="accordion" <?php checked( 'accordion', $settings['view_mode'] ); ?> />
								<?php esc_html_e( 'Accordion (click to expand)', 'wpff-faq' ); ?>
							</label>
							<label style="display:block;margin-top:4px;">
								<input type="radio" name="view_mode" value="flat" <?php checked( 'flat', $settings['view_mode'] ); ?> />
								<?php esc_html_e( 'Flat (answers always visible)', 'wpff-faq' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Accordion behavior', 'wpff-faq' ); ?></th>
						<td>
							<label style="display:block;">
								<input type="checkbox" name="first_open" value="1" <?php checked( $settings['first_open'] ); ?> />
								<?php esc_html_e( 'Open the first question by default', 'wpff-faq' ); ?>
							</label>
							<label style="display:block;margin-top:4px;">
								<input type="checkbox" name="one_at_a_time" value="1" <?php checked( $settings['one_at_a_time'] ); ?> />
								<?php esc_html_e( 'Only allow one open question at a time', 'wpff-faq' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Only applies in accordion view.', 'wpff-faq' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpff-title-bg-color"><?php esc_html_e( 'Question background color', 'wpff-faq' ); ?></label></th>
						<td>
							<input
								type="color"
								id="wpff-title-bg-color"
								name="title_bg_color"
								value="<?php echo esc_attr( $settings['title_bg_color'] ); ?>"
							/>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Question font color', 'wpff-faq' ); ?></th>
						<td>
							<label style="display:flex;align-items:center;gap:6px;">
								<input
									type="checkbox"
									name="title_font_color_inherit"
									value="1"
									<?php checked( '' === $settings['title_font_color'] ); ?>
									onchange="document.getElementById('wpff-title-font-color').style.display = this.checked ? 'none' : 'block';"
								/>
								<?php esc_html_e( 'Inherit from theme', 'wpff-faq' ); ?>
							</label>
							<input
								type="color"
								id="wpff-title-font-color"
								name="title_font_color"
								value="<?php echo esc_attr( '' !== $settings['title_font_color'] ? $settings['title_font_color'] : '#1a1a1a' ); ?>"
								style="margin-top:6px;<?php echo ( '' === $settings['title_font_color'] ) ? 'display:none;' : ''; ?>"
							/>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Answer font color', 'wpff-faq' ); ?></th>
						<td>
							<label style="display:flex;align-items:center;gap:6px;">
								<input
									type="checkbox"
									name="description_font_color_inherit"
									value="1"
									<?php checked( '' === $settings['description_font_color'] ); ?>
									onchange="document.getElementById('wpff-desc-font-color').style.display = this.checked ? 'none' : 'block';"
								/>
								<?php esc_html_e( 'Inherit from theme', 'wpff-faq' ); ?>
							</label>
							<input
								type="color"
								id="wpff-desc-font-color"
								name="description_font_color"
								value="<?php echo esc_attr( '' !== $settings['description_font_color'] ? $settings['description_font_color'] : '#555555' ); ?>"
								style="margin-top:6px;<?php echo ( '' === $settings['description_font_color'] ) ? 'display:none;' : ''; ?>"
							/>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpff-active-border-color"><?php esc_html_e( 'Active item border color', 'wpff-faq' ); ?></label></th>
						<td>
							<input
								type="color"
								id="wpff-active-border-color"
								name="active_border_color"
								value="<?php echo esc_attr( $settings['active_border_color'] ); ?>"
							/>
							<p class="description"><?php esc_html_e( 'Used for the currently open question in accordion view.', 'wpff-faq' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpff-inactive-border-color"><?php esc_html_e( 'Inactive item border color', 'wpff-faq' ); ?></label></th>
						<td>
							<input
								type="color"
								id="wpff-inactive-border-color"
								name="inactive_border_color"
								value="<?php echo esc_attr( $settings['inactive_border_color'] ); ?>"
							/>
							<p class="description"><?php esc_html_e( 'Used for closed questions, and for all questions in flat view.', 'wpff-faq' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpff-title-padding-y"><?php esc_html_e( 'Question vertical padding', 'wpff-faq' ); ?></label></th>
						<td>
							<input
								type="number"
								min="0"
								max="100"
								id="wpff-title-padding-y"
								name="title_padding_y"
								value="<?php echo esc_attr( $settings['title_padding_y'] ); ?>"
								class="small-text"
							/> px
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpff-item-spacing"><?php esc_html_e( 'Space between questions', 'wpff-faq' ); ?></label></th>
						<td>
							<input
								type="number"
								min="0"
								max="100"
								id="wpff-item-spacing"
								name="item_spacing"
								value="<?php echo esc_attr( $settings['item_spacing'] ); ?>"
								class="small-text"
							/> px
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Settings', 'wpff-faq' ) ); ?>
			</form>

			<hr style="margin:24px 0;" />

			<form method="post" onsubmit="return confirm('<?php echo esc_js( __( 'Reset all FAQ display settings to their defaults? This cannot be undone.', 'wpff-faq' ) ); ?>');">
				<?php wp_nonce_field( 'wpff_faq_settings_reset', 'wpff_faq_settings_reset_nonce' ); ?>
				<?php submit_button( __( 'Reset to Defaults', 'wpff-faq' ), 'delete', 'wpff_faq_reset_submit', false ); ?>
			</form>
		</div>
		<?php
	}
}
