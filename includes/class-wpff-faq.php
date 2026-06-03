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
		$clean     = array();

		foreach ( $raw_pairs as $pair ) {
			$question = isset( $pair['question'] ) ? sanitize_text_field( $pair['question'] ) : '';
			$answer   = isset( $pair['answer'] ) ? wp_kses_post( $pair['answer'] ) : '';

			// Skip entirely empty rows
			if ( '' === $question && '' === $answer ) {
				continue;
			}

			$clean[] = array(
				'question' => $question,
				'answer'   => $answer,
			);
		}

		update_post_meta( $post_id, '_wpff_qa_pairs', $clean );

		$display_title = isset( $_POST['wpff_display_title'] ) ? '1' : '0';
		update_post_meta( $post_id, '_wpff_display_title', $display_title );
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
		echo $this->render_faq_html( $pairs, $title ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	private function render_faq_html( array $pairs, string $title = '' ): string {
		$html = '<div class="wpff-faq">';

		if ( '' !== $title ) {
			$html .= '<h3 class="wpff-faq__title">' . esc_html( $title ) . '</h3>';
		}

		$html .= '<div class="wpff-faq__list">';

		foreach ( $pairs as $pair ) {
			$question = ! empty( $pair['question'] ) ? $pair['question'] : '';
			$answer   = ! empty( $pair['answer'] ) ? $pair['answer'] : '';

			if ( '' === $question ) {
				continue;
			}

			$html .= '<details class="wpff-faq__item">';
			$html .= '<summary class="wpff-faq__summary">';
			$html .= '<svg class="wpff-faq__icon" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>';
			$html .= esc_html( $question );
			$html .= '</summary>';
			$html .= '<div class="wpff-faq__body">' . wp_kses_post( wpautop( $answer ) ) . '</div>';
			$html .= '</details>';
		}

		$html .= '</div></div>';

		return $html;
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
		return $this->render_faq_html( $pairs, $title );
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
		return $this->render_faq_html( $pairs, $title );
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
}
