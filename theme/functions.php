<?php
/**
 * Nonprofit Directory — Hello Elementor Child Theme functions.
 *
 * Registers global styles, a "Resources" Custom Post Type, performance
 * tweaks, and Yoast-compatible SEO helpers.  Everything is intentionally
 * lean — Elementor handles layout, we handle data and speed.
 *
 * @package NonprofitDirectory
 */

defined( 'ABSPATH' ) || exit;

/* ================================================================== */
/*  1. ENQUEUE STYLES                                                  */
/* ================================================================== */

/**
 * Enqueue parent + child stylesheets.
 *
 * We load the parent with its own handle so WordPress can resolve
 * dependency order correctly, then load the child sheet after it.
 */
function nd_enqueue_styles(): void {
    $parent_handle = 'hello-elementor';
    $child_handle  = 'nonprofit-directory';

    // Parent theme stylesheet.
    wp_enqueue_style(
        $parent_handle,
        get_template_directory_uri() . '/style.css',
        [],
        wp_get_theme( 'hello-elementor' )->get( 'Version' )
    );

    // Child theme stylesheet — depends on parent.
    wp_enqueue_style(
        $child_handle,
        get_stylesheet_uri(),
        [ $parent_handle ],
        wp_get_theme()->get( 'Version' )
    );

    // Google Fonts — single request, display=swap for performance.
    wp_enqueue_style(
        'nd-google-fonts',
        'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Merriweather:wght@400;700&display=swap',
        [],
        null
    );
}
add_action( 'wp_enqueue_scripts', 'nd_enqueue_styles' );

/* ================================================================== */
/*  2. CUSTOM POST TYPE — RESOURCES                                    */
/* ================================================================== */

/**
 * Register the "Resource" CPT.
 *
 * Designed to hold articles, guides, reports, and toolkits that a
 * nonprofit directory publishes — analogous to a Knowledge Center.
 *
 * Slug: /resources/  (matches typical legacy URL patterns).
 */
function nd_register_resource_cpt(): void {
    $labels = [
        'name'                  => 'Resources',
        'singular_name'         => 'Resource',
        'add_new'               => 'Add New Resource',
        'add_new_item'          => 'Add New Resource',
        'edit_item'             => 'Edit Resource',
        'new_item'              => 'New Resource',
        'view_item'             => 'View Resource',
        'search_items'          => 'Search Resources',
        'not_found'             => 'No resources found.',
        'not_found_in_trash'    => 'No resources found in Trash.',
        'all_items'             => 'All Resources',
        'archives'              => 'Resource Archives',
        'menu_name'             => 'Resources',
    ];

    $args = [
        'labels'              => $labels,
        'public'              => true,
        'publicly_queryable'  => true,
        'show_ui'             => true,
        'show_in_menu'        => true,
        'show_in_rest'        => true,   // Gutenberg + REST API support.
        'menu_icon'           => 'dashicons-book-alt',
        'menu_position'       => 20,
        'has_archive'         => true,
        'rewrite'             => [ 'slug' => 'resources', 'with_front' => false ],
        'supports'            => [
            'title',
            'editor',
            'excerpt',
            'thumbnail',
            'custom-fields',
            'revisions',
        ],
        'taxonomies'          => [ 'resource_category', 'post_tag' ],
        'capability_type'     => 'post',
        'map_meta_cap'        => true,
    ];

    register_post_type( 'nd_resource', $args );
}
add_action( 'init', 'nd_register_resource_cpt' );

/**
 * Register a custom taxonomy for Resource categories.
 */
function nd_register_resource_taxonomy(): void {
    $labels = [
        'name'              => 'Resource Categories',
        'singular_name'     => 'Resource Category',
        'search_items'      => 'Search Categories',
        'all_items'         => 'All Categories',
        'parent_item'       => 'Parent Category',
        'parent_item_colon' => 'Parent Category:',
        'edit_item'         => 'Edit Category',
        'update_item'       => 'Update Category',
        'add_new_item'      => 'Add New Category',
        'new_item_name'     => 'New Category Name',
        'menu_name'         => 'Categories',
    ];

    register_taxonomy( 'resource_category', 'nd_resource', [
        'labels'            => $labels,
        'hierarchical'      => true,
        'public'            => true,
        'show_in_rest'      => true,
        'show_admin_column' => true,
        'rewrite'           => [ 'slug' => 'resources/category', 'with_front' => false ],
    ] );
}
add_action( 'init', 'nd_register_resource_taxonomy' );

/* ================================================================== */
/*  3. PERFORMANCE OPTIMIZATIONS                                       */
/* ================================================================== */

/**
 * Remove WordPress emoji scripts (saves ~10 KB on every page load).
 */
function nd_disable_emojis(): void {
    remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
    remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
    remove_action( 'wp_print_styles', 'print_emoji_styles' );
    remove_action( 'admin_print_styles', 'print_emoji_styles' );
    remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
    remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
    remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
}
add_action( 'init', 'nd_disable_emojis' );

/**
 * Remove unnecessary head clutter.
 */
function nd_clean_wp_head(): void {
    remove_action( 'wp_head', 'rsd_link' );
    remove_action( 'wp_head', 'wlwmanifest_link' );
    remove_action( 'wp_head', 'wp_generator' );
    remove_action( 'wp_head', 'wp_shortlink_wp_head' );
    remove_action( 'wp_head', 'rest_output_link_wp_head' );
    remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
    remove_action( 'wp_head', 'feed_links_extra', 3 );
}
add_action( 'after_setup_theme', 'nd_clean_wp_head' );

/**
 * Add resource hints for Google Fonts (preconnect).
 *
 * @param array  $urls          Existing resource hints.
 * @param string $relation_type Relation type being filtered.
 * @return array
 */
function nd_resource_hints( array $urls, string $relation_type ): array {
    if ( 'preconnect' === $relation_type ) {
        $urls[] = [
            'href'        => 'https://fonts.googleapis.com',
            'crossorigin' => 'anonymous',
        ];
        $urls[] = [
            'href'        => 'https://fonts.gstatic.com',
            'crossorigin' => 'anonymous',
        ];
    }
    return $urls;
}
add_filter( 'wp_resource_hints', 'nd_resource_hints', 10, 2 );

/**
 * Limit post revisions to keep the database lean.
 */
if ( ! defined( 'WP_POST_REVISIONS' ) ) {
    define( 'WP_POST_REVISIONS', 5 );
}

/* ================================================================== */
/*  4. SEO HELPERS (YOAST-COMPATIBLE)                                  */
/* ================================================================== */

/**
 * Ensure Yoast SEO recognizes the Resources CPT.
 *
 * When Yoast is active it automatically picks up public CPTs, but we
 * explicitly set defaults for the sitemap and breadcrumbs here.
 *
 * @param array $post_types Post types included in the Yoast sitemap.
 * @return array
 */
function nd_yoast_sitemap_post_types( array $post_types ): array {
    $post_types['nd_resource'] = 'nd_resource';
    return $post_types;
}
add_filter( 'wpseo_sitemap_post_type_archive_link', '__return_true' );
add_filter( 'wpseo_sitemaps_supported_post_types', 'nd_yoast_sitemap_post_types' );

/**
 * Set a sensible Yoast breadcrumb label for the Resources archive.
 *
 * @param array $crumbs Breadcrumb pieces.
 * @return array
 */
function nd_yoast_breadcrumb_resource_archive( array $crumbs ): array {
    foreach ( $crumbs as &$crumb ) {
        if ( isset( $crumb['ptarchive'] ) && 'nd_resource' === $crumb['ptarchive'] ) {
            $crumb['text'] = 'Resources';
        }
    }
    return $crumbs;
}
add_filter( 'wpseo_breadcrumb_links', 'nd_yoast_breadcrumb_resource_archive' );

/* ================================================================== */
/*  5. THEME SUPPORT                                                   */
/* ================================================================== */

function nd_theme_support(): void {
    // Wide alignment for Gutenberg blocks.
    add_theme_support( 'align-wide' );

    // Responsive embeds.
    add_theme_support( 'responsive-embeds' );

    // Featured images on Resources.
    add_theme_support( 'post-thumbnails' );

    // Custom image sizes for resource cards.
    add_image_size( 'nd-card-thumb', 400, 250, true );
    add_image_size( 'nd-hero', 1200, 500, true );
}
add_action( 'after_setup_theme', 'nd_theme_support' );

/**
 * Flush rewrite rules once after theme activation so the /resources/
 * slug works immediately.
 */
function nd_flush_rewrites(): void {
    nd_register_resource_cpt();
    nd_register_resource_taxonomy();
    flush_rewrite_rules();
}
register_activation_hook( __FILE__, 'nd_flush_rewrites' );
add_action( 'after_switch_theme', 'nd_flush_rewrites' );
