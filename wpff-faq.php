<?php
/**
 * Plugin Name: WP Fix Fast FAQ
 * Description: A simple but performance and SEO oriented FAQ plugin that easily integrates with WooCommerce products, Gutenberg blocks. Can be added via shortcode. Generates auto JSON-LD schema.
 * Version:     1.0.1
 * Author:      WP Fix Fast
 * Author URI:  https://wpfixfast.com/
 * Plugin URI:  https://wpfixfast.com/
 * Text Domain: wpff-faq
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

defined( 'ABSPATH' ) || exit;

// Constants
define( 'WPFF_FAQ_VERSION', '1.0.0' );
define( 'WPFF_FAQ_FILE', __FILE__ );
define( 'WPFF_FAQ_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPFF_FAQ_URL', plugin_dir_url( __FILE__ ) );

// Autoload class file
require_once WPFF_FAQ_DIR . 'includes/class-wpff-faq.php';

// Boot
add_action( 'plugins_loaded', array( 'WPFF_FAQ', 'get_instance' ) );
