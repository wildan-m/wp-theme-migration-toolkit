<?php
/**
 * WP-CLI Command: Migrate HTML Files to WordPress Posts
 *
 * Reads a directory of static HTML files and imports each one as a
 * WordPress post (or custom post type), preserving:
 *   - URL slug (derived from filename or overridden via manifest)
 *   - Meta title  (from <title> or <meta name="title">)
 *   - Meta description (from <meta name="description">)
 *   - Post body  (extracted from a configurable CSS selector)
 *
 * Yoast SEO meta fields are populated automatically when the plugin
 * is active.
 *
 * Usage:
 *   wp nd-migrate import --source=/path/to/html --post-type=nd_resource
 *   wp nd-migrate import --source=/path/to/html --manifest=/path/to/manifest.csv --dry-run
 *
 * Manifest CSV columns (optional):
 *   filename, slug, category, author_email
 *
 * @package NonprofitDirectory\Migration
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    return;
}

class ND_Migrate_HTML_Command {

    /**
     * CSS selector used to extract the main content from each HTML file.
     * Adjust to match the source site's markup.
     */
    private const CONTENT_SELECTORS = [
        'article',
        'main',
        '.content',
        '#content',
        '.entry-content',
        'body',
    ];

    /**
     * Import HTML files as WordPress posts.
     *
     * ## OPTIONS
     *
     * --source=<dir>
     * : Path to the directory containing HTML files.
     *
     * [--post-type=<type>]
     * : Post type to create. Default: nd_resource
     *
     * [--post-status=<status>]
     * : Status for imported posts. Default: draft
     *
     * [--manifest=<file>]
     * : Optional CSV mapping filenames to slugs, categories, and authors.
     *
     * [--content-selector=<selector>]
     * : CSS selector for the main content area. Overrides default list.
     *
     * [--default-author=<id>]
     * : WordPress user ID to assign as author. Default: 1
     *
     * [--dry-run]
     * : Preview what would be imported without writing to the database.
     *
     * ## EXAMPLES
     *
     *   wp nd-migrate import --source=./html-export --post-type=nd_resource
     *   wp nd-migrate import --source=./html-export --manifest=./map.csv --dry-run
     *
     * @param array $args       Positional arguments (unused).
     * @param array $assoc_args Named arguments.
     */
    public function import( array $args, array $assoc_args ): void {
        $source_dir       = rtrim( $assoc_args['source'], '/' );
        $post_type        = $assoc_args['post-type']        ?? 'nd_resource';
        $post_status      = $assoc_args['post-status']      ?? 'draft';
        $manifest_path    = $assoc_args['manifest']         ?? '';
        $content_selector = $assoc_args['content-selector'] ?? '';
        $default_author   = (int) ( $assoc_args['default-author'] ?? 1 );
        $dry_run          = isset( $assoc_args['dry-run'] );

        // ----- Validate source directory --------------------------------
        if ( ! is_dir( $source_dir ) ) {
            WP_CLI::error( "Source directory does not exist: {$source_dir}" );
        }

        $html_files = glob( $source_dir . '/*.{html,htm}', GLOB_BRACE );
        if ( empty( $html_files ) ) {
            WP_CLI::error( "No .html or .htm files found in {$source_dir}" );
        }

        WP_CLI::log( sprintf( 'Found %d HTML file(s) in %s', count( $html_files ), $source_dir ) );

        // ----- Load optional manifest -----------------------------------
        $manifest = [];
        if ( $manifest_path ) {
            $manifest = $this->load_manifest( $manifest_path );
            WP_CLI::log( sprintf( 'Loaded manifest with %d entries.', count( $manifest ) ) );
        }

        if ( $dry_run ) {
            WP_CLI::warning( 'Dry-run mode — no posts will be created.' );
        }

        // ----- Process each file ----------------------------------------
        $imported = 0;
        $skipped  = 0;
        $errors   = 0;

        $progress = WP_CLI\Utils\make_progress_bar( 'Importing', count( $html_files ) );

        foreach ( $html_files as $file_path ) {
            $filename = basename( $file_path );
            $result   = $this->process_file(
                $file_path,
                $manifest[ $filename ] ?? [],
                $post_type,
                $post_status,
                $default_author,
                $content_selector,
                $dry_run
            );

            if ( $result === true ) {
                $imported++;
            } elseif ( $result === null ) {
                $skipped++;
            } else {
                $errors++;
            }

            $progress->tick();
        }

        $progress->finish();

        WP_CLI::success( sprintf(
            'Done. Imported: %d | Skipped (duplicates): %d | Errors: %d',
            $imported,
            $skipped,
            $errors
        ) );
    }

    /* ================================================================== */
    /*  INTERNAL HELPERS                                                   */
    /* ================================================================== */

    /**
     * Process a single HTML file.
     *
     * @return bool|null  true = imported, null = skipped, false = error.
     */
    private function process_file(
        string $file_path,
        array  $manifest_row,
        string $post_type,
        string $post_status,
        int    $default_author,
        string $content_selector,
        bool   $dry_run
    ) {
        $filename = basename( $file_path );
        $html     = file_get_contents( $file_path );

        if ( $html === false ) {
            WP_CLI::warning( "Could not read file: {$filename}" );
            return false;
        }

        // Parse the HTML with DOMDocument.
        $dom = new DOMDocument();
        libxml_use_internal_errors( true );
        $dom->loadHTML( mb_convert_encoding( $html, 'HTML-ENTITIES', 'UTF-8' ), LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
        libxml_clear_errors();

        // -- Extract metadata -------------------------------------------
        $meta_title       = $this->extract_meta_title( $dom );
        $meta_description = $this->extract_meta_description( $dom );
        $slug             = $manifest_row['slug'] ?? $this->filename_to_slug( $filename );
        $category         = $manifest_row['category'] ?? '';
        $author_email     = $manifest_row['author_email'] ?? '';

        // -- Resolve author ---------------------------------------------
        $author_id = $default_author;
        if ( $author_email ) {
            $user = get_user_by( 'email', $author_email );
            if ( $user ) {
                $author_id = $user->ID;
            }
        }

        // -- Extract body content ---------------------------------------
        $body_html = $this->extract_body_content( $dom, $content_selector );

        if ( empty( trim( strip_tags( $body_html ) ) ) ) {
            WP_CLI::warning( "No extractable content in {$filename} — skipping." );
            return false;
        }

        // -- Check for existing post with same slug ---------------------
        $existing = get_page_by_path( $slug, OBJECT, $post_type );
        if ( $existing ) {
            WP_CLI::log( "  [skip] Slug '{$slug}' already exists (ID {$existing->ID})." );
            return null;
        }

        // -- Dry-run output ---------------------------------------------
        if ( $dry_run ) {
            WP_CLI::log( sprintf(
                "  [dry-run] Would import: slug=%s | title=%s | desc=%s chars | body=%s chars",
                $slug,
                mb_substr( $meta_title, 0, 50 ),
                mb_strlen( $meta_description ),
                mb_strlen( $body_html )
            ) );
            return true;
        }

        // -- Insert post ------------------------------------------------
        $post_data = [
            'post_title'   => $meta_title ?: $this->slug_to_title( $slug ),
            'post_name'    => $slug,
            'post_content' => $body_html,
            'post_excerpt' => mb_substr( $meta_description, 0, 300 ),
            'post_status'  => $post_status,
            'post_type'    => $post_type,
            'post_author'  => $author_id,
        ];

        $post_id = wp_insert_post( $post_data, true );

        if ( is_wp_error( $post_id ) ) {
            WP_CLI::warning( "Failed to insert '{$slug}': " . $post_id->get_error_message() );
            return false;
        }

        // -- Yoast SEO meta ---------------------------------------------
        if ( $meta_title ) {
            update_post_meta( $post_id, '_yoast_wpseo_title', $meta_title );
        }
        if ( $meta_description ) {
            update_post_meta( $post_id, '_yoast_wpseo_metadesc', $meta_description );
        }

        // -- Assign category taxonomy -----------------------------------
        if ( $category && taxonomy_exists( 'resource_category' ) ) {
            wp_set_object_terms( $post_id, $category, 'resource_category' );
        }

        // -- Store source filename as meta for traceability --------------
        update_post_meta( $post_id, '_nd_source_file', $filename );

        WP_CLI::log( "  [ok] Imported '{$slug}' as {$post_type} #{$post_id}" );
        return true;
    }

    /**
     * Extract <title> text from a DOMDocument.
     */
    private function extract_meta_title( DOMDocument $dom ): string {
        // Try <title> tag first.
        $titles = $dom->getElementsByTagName( 'title' );
        if ( $titles->length > 0 ) {
            return trim( $titles->item( 0 )->textContent );
        }

        // Fall back to <meta name="title">.
        return $this->get_meta_content( $dom, 'title' );
    }

    /**
     * Extract <meta name="description"> content.
     */
    private function extract_meta_description( DOMDocument $dom ): string {
        return $this->get_meta_content( $dom, 'description' );
    }

    /**
     * Get the content attribute of a <meta name="$name"> tag.
     */
    private function get_meta_content( DOMDocument $dom, string $name ): string {
        $xpath = new DOMXPath( $dom );
        $nodes = $xpath->query( "//meta[@name='{$name}']" );

        if ( $nodes && $nodes->length > 0 ) {
            $content = $nodes->item( 0 )->getAttribute( 'content' );
            return trim( $content );
        }
        return '';
    }

    /**
     * Extract the main body content using a CSS selector list.
     *
     * Tries each selector in order and returns the inner HTML of the
     * first match.  Falls back to the full <body> content.
     */
    private function extract_body_content( DOMDocument $dom, string $override_selector ): string {
        $selectors = $override_selector
            ? [ $override_selector ]
            : self::CONTENT_SELECTORS;

        $xpath = new DOMXPath( $dom );

        foreach ( $selectors as $selector ) {
            $xp    = $this->css_selector_to_xpath( $selector );
            $nodes = $xpath->query( $xp );

            if ( $nodes && $nodes->length > 0 ) {
                return $this->inner_html( $nodes->item( 0 ) );
            }
        }

        return '';
    }

    /**
     * Convert a simple CSS selector to an XPath expression.
     *
     * Handles: tag, .class, #id — sufficient for content extraction.
     */
    private function css_selector_to_xpath( string $selector ): string {
        $selector = trim( $selector );

        if ( str_starts_with( $selector, '#' ) ) {
            $id = substr( $selector, 1 );
            return "//*[@id='{$id}']";
        }
        if ( str_starts_with( $selector, '.' ) ) {
            $class = substr( $selector, 1 );
            return "//*[contains(concat(' ',normalize-space(@class),' '),' {$class} ')]";
        }

        // Tag name.
        return "//{$selector}";
    }

    /**
     * Get the inner HTML of a DOMNode.
     */
    private function inner_html( DOMNode $node ): string {
        $inner = '';
        foreach ( $node->childNodes as $child ) {
            $inner .= $node->ownerDocument->saveHTML( $child );
        }
        return trim( $inner );
    }

    /**
     * Convert a filename like "grant-writing-basics.html" to a slug.
     */
    private function filename_to_slug( string $filename ): string {
        $slug = pathinfo( $filename, PATHINFO_FILENAME );
        $slug = sanitize_title( $slug );
        return $slug;
    }

    /**
     * Convert a slug like "grant-writing-basics" to a readable title.
     */
    private function slug_to_title( string $slug ): string {
        return ucwords( str_replace( [ '-', '_' ], ' ', $slug ) );
    }

    /**
     * Load a CSV manifest into an associative array keyed by filename.
     *
     * Expected columns: filename, slug, category, author_email
     *
     * @return array<string, array{slug: string, category: string, author_email: string}>
     */
    private function load_manifest( string $path ): array {
        if ( ! file_exists( $path ) ) {
            WP_CLI::error( "Manifest file not found: {$path}" );
        }

        $manifest = [];
        $handle   = fopen( $path, 'r' );
        $headers  = fgetcsv( $handle );

        if ( ! $headers ) {
            WP_CLI::error( 'Manifest CSV is empty or unreadable.' );
        }

        // Normalize headers to lowercase, trimmed.
        $headers = array_map( fn( $h ) => strtolower( trim( $h ) ), $headers );

        while ( ( $row = fgetcsv( $handle ) ) !== false ) {
            $data = array_combine( $headers, $row );
            $key  = $data['filename'] ?? '';
            if ( $key ) {
                $manifest[ $key ] = $data;
            }
        }

        fclose( $handle );
        return $manifest;
    }
}

WP_CLI::add_command( 'nd-migrate', 'ND_Migrate_HTML_Command' );
