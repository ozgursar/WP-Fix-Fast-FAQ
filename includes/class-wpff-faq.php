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
        add_action( 'add_meta_boxes',        array( $this, 'add_qa_meta_box' ) );
        add_action( 'save_post_wpff_faq',    array( $this, 'save_qa_meta' ), 10, 2 );

        // Admin columns for FAQ CPT
        add_filter( 'manage_wpff_faq_posts_columns',       array( $this, 'faq_admin_columns' ) );
        add_action( 'manage_wpff_faq_posts_custom_column', array( $this, 'faq_admin_column_content' ), 10, 2 );

        // WooCommerce: product field
        add_action( 'woocommerce_product_options_general_product_data', array( $this, 'add_product_faq_field' ) );
        add_action( 'woocommerce_process_product_meta',                 array( $this, 'save_product_faq_field' ) );

        // WooCommerce: product tab
        add_filter( 'woocommerce_product_tabs', array( $this, 'register_faq_tab' ) );

        // Schema
        add_action( 'wp_head', array( $this, 'output_faq_schema' ) );

        // wp_kses: allow <details> / <summary>
        add_filter( 'wp_kses_allowed_html', array( $this, 'allow_details_tags' ), 10, 2 );

        // Assets
        add_action( 'wp_enqueue_scripts',    array( $this, 'enqueue_frontend_assets' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );

        // Ajax: render a new Q&A row with a real wp_editor() instance
        add_action( 'wp_ajax_wpff_faq_new_row', array( $this, 'ajax_new_row' ) );
    }

    // -------------------------------------------------------------------------
    // CPT registration
    // -------------------------------------------------------------------------

    public function register_cpt(): void {
        register_post_type( 'wpff_faq', array(
            'labels' => array(
                'name'               => __( 'FAQs',            'wpff-faq' ),
                'singular_name'      => __( 'FAQ',             'wpff-faq' ),
                'add_new'            => __( 'Add New FAQ',     'wpff-faq' ),
                'add_new_item'       => __( 'Add New FAQ',     'wpff-faq' ),
                'edit_item'          => __( 'Edit FAQ',        'wpff-faq' ),
                'new_item'           => __( 'New FAQ',         'wpff-faq' ),
                'view_item'          => __( 'View FAQ',        'wpff-faq' ),
                'search_items'       => __( 'Search FAQs',     'wpff-faq' ),
                'not_found'          => __( 'No FAQs found',   'wpff-faq' ),
                'not_found_in_trash' => __( 'No FAQs in trash','wpff-faq' ),
                'menu_name'          => __( 'FAQs',            'wpff-faq' ),
            ),
            'public'              => false,   // no frontend URL
            'publicly_queryable'  => false,
            'show_ui'             => true,    // show in admin
            'show_in_menu'        => true,
            'show_in_nav_menus'   => false,
            'show_in_rest'        => false,
            'supports'            => array( 'title' ),
            'has_archive'         => false,
            'rewrite'             => false,
            'query_var'           => false,
            'menu_icon'           => 'dashicons-editor-help',
        ) );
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
            $pairs[] = array( 'question' => '', 'answer' => '' );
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
        $q = isset( $pair['question'] ) ? $pair['question'] : '';
        $a = isset( $pair['answer'] )   ? $pair['answer']   : '';
        $field_id = 'wpff_qa_answer_' . $index;
        ?>
        <div class="wpff-qa-row" data-index="<?php echo esc_attr( $index ); ?>">
            <div class="wpff-qa-row-header">
                <strong><?php esc_html_e( 'Q:', 'wpff-faq' ); ?></strong>
                <button type="button" class="wpff-remove-row button-link button-link-delete">
                    <?php esc_html_e( 'Remove', 'wpff-faq' ); ?>
                </button>
            </div>

            <input
                type="text"
                name="wpff_qa[<?php echo esc_attr( $index ); ?>][question]"
                value="<?php echo esc_attr( $q ); ?>"
                placeholder="<?php esc_attr_e( 'Enter question…', 'wpff-faq' ); ?>"
                class="widefat wpff-question-input"
            />

            <p><strong><?php esc_html_e( 'A:', 'wpff-faq' ); ?></strong></p>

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
            $answer   = isset( $pair['answer'] )   ? wp_kses_post( $pair['answer'] )           : '';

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
            }
        }
        return $new;
    }

    public function faq_admin_column_content( string $column, int $post_id ): void {
        if ( 'question_count' === $column ) {
            $pairs = get_post_meta( $post_id, '_wpff_qa_pairs', true );
            echo is_array( $pairs ) ? count( $pairs ) : 0;
        }
    }

    // -------------------------------------------------------------------------
    // WooCommerce: product FAQ selector
    // -------------------------------------------------------------------------

    public function add_product_faq_field(): void {
        global $post;

        $faq_posts = get_posts( array(
            'post_type'      => 'wpff_faq',
            'posts_per_page' => -1,
            'post_status'    => 'publish',
            'orderby'        => 'title',
            'order'          => 'ASC',
        ) );

        $options = array( '' => __( '— Select FAQ —', 'wpff-faq' ) );
        foreach ( $faq_posts as $faq ) {
            $count             = get_post_meta( $faq->ID, '_wpff_qa_pairs', true );
            $count             = is_array( $count ) ? count( $count ) : 0;
            $options[ $faq->ID ] = esc_html( $faq->post_title ) . ' (' . $count . ' Q)';
        }

        echo '<div class="options_group">';
        woocommerce_wp_select( array(
            'id'          => '_wpff_faq_id',
            'label'       => __( 'FAQ', 'wpff-faq' ),
            'options'     => $options,
            'desc_tip'    => true,
            'description' => __( 'Select a FAQ set to display in the FAQ tab on this product page.', 'wpff-faq' ),
        ) );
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

        echo '<div class="wpff-faq-tab">';
        echo '<div class="wpff-toggle-list">';

        foreach ( $pairs as $pair ) {
            $question = ! empty( $pair['question'] ) ? $pair['question'] : '';
            $answer   = ! empty( $pair['answer'] )   ? $pair['answer']   : '';

            if ( '' === $question ) {
                continue;
            }
            ?>
            <details class="wpff-item">
                <summary>
                    <span class="wpff-toggle-icon"></span>
                    <?php echo esc_html( $question ); ?>
                </summary>
                <div class="wpff-toggle-body-wrap">
                    <div class="wpff-toggle-body">
                        <?php echo wp_kses_post( $answer ); ?>
                    </div>
                </div>
            </details>
            <?php
        }

        echo '</div>';
        echo '</div>';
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

        $entities = array();
        foreach ( $pairs as $pair ) {
            $question = ! empty( $pair['question'] ) ? trim( $pair['question'] ) : '';
            $answer   = ! empty( $pair['answer'] )   ? trim( strip_tags( $pair['answer'] ) ) : '';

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
    // wp_kses: allow <details> / <summary>
    // -------------------------------------------------------------------------

    public function allow_details_tags( array $tags, $context ): array {
        $tags['details'] = array( 'class' => true, 'style' => true, 'open' => true );
        $tags['summary'] = array( 'class' => true, 'style' => true );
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
        $this->render_qa_row( $index, array( 'question' => '', 'answer' => '' ) );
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

        wp_localize_script( 'wpff-faq-admin', 'wpffFaq', array(
            'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
            'nonce'         => wp_create_nonce( 'wpff_faq_new_row' ),
            'confirmRemove' => __( 'Remove this question?', 'wpff-faq' ),
        ) );
    }
}
