<?php
/**
 * Plugin Name: WP Fix Fast FAQ
 * Description: Adds a FAQ custom post type assignable to WooCommerce products, with a product tab and FAQPage JSON-LD schema.
 * Version:     1.0.0
 * Author:      WP Fix Fast
 * Text Domain: wpff-faq
 * Domain Path: /languages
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
