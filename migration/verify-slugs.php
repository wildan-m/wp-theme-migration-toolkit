<?php
/**
 * WP-CLI Command: Verify Post Slugs Against Expected List
 *
 * After a migration, run this command to confirm that every expected
 * URL slug exists in the database with the correct post type and
 * status.  Outputs a report of matches, mismatches, and missing slugs.
 *
 * Usage:
 *   wp nd-verify slugs --expected=/path/to/expected-slugs.txt --post-type=nd_resource
 *   wp nd-verify slugs --expected=/path/to/expected-slugs.csv --post-type=nd_resource --format=csv
 *
 * Expected file formats:
 *   .txt — one slug per line
 *   .csv — columns: slug, expected_title (optional)
 *
 * @package NonprofitDirectory\Migration
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    return;
}

class ND_Verify_Slugs_Command {

    /**
     * Verify that expected slugs exist in WordPress.
     *
     * ## OPTIONS
     *
     * --expected=<file>
     * : Path to a .txt or .csv file listing expected slugs.
     *
     * [--post-type=<type>]
     * : Post type to check against. Default: nd_resource
     *
     * [--post-status=<status>]
     * : Acceptable post status. Default: any (publish,draft,pending,private)
     *
     * [--check-yoast]
     * : Also verify that Yoast meta title and description are populated.
     *
     * [--format=<format>]
     * : Output format: table or csv. Default: table
     *
     * ## EXAMPLES
     *
     *   wp nd-verify slugs --expected=slugs.txt
     *   wp nd-verify slugs --expected=slugs.csv --check-yoast --format=csv
     *
     * @param array $args       Positional arguments.
     * @param array $assoc_args Named arguments.
     */
    public function slugs( array $args, array $assoc_args ): void {
        $expected_file = $assoc_args['expected'];
        $post_type     = $assoc_args['post-type']   ?? 'nd_resource';
        $post_status   = $assoc_args['post-status']  ?? 'any';
        $check_yoast   = isset( $assoc_args['check-yoast'] );
        $format        = $assoc_args['format']        ?? 'table';

        // ----- Load expected slugs -------------------------------------
        $expected_slugs = $this->load_expected_slugs( $expected_file );

        if ( empty( $expected_slugs ) ) {
            WP_CLI::error( 'No slugs found in the expected file.' );
        }

        WP_CLI::log( sprintf( 'Checking %d expected slug(s) against post type "%s"...', count( $expected_slugs ), $post_type ) );

        // ----- Build acceptable statuses --------------------------------
        $statuses = ( $post_status === 'any' )
            ? [ 'publish', 'draft', 'pending', 'private' ]
            : array_map( 'trim', explode( ',', $post_status ) );

        // ----- Check each slug ------------------------------------------
        $results  = [];
        $ok_count = 0;
        $missing  = 0;
        $issues   = 0;

        foreach ( $expected_slugs as $entry ) {
            $slug           = $entry['slug'];
            $expected_title = $entry['expected_title'] ?? '';

            $row = [
                'slug'       => $slug,
                'status'     => '---',
                'post_id'    => '---',
                'title'      => '---',
                'title_match'=> '---',
                'result'     => 'MISSING',
            ];

            if ( $check_yoast ) {
                $row['yoast_title'] = '---';
                $row['yoast_desc']  = '---';
            }

            // Query for the slug.
            $post = $this->find_post_by_slug( $slug, $post_type, $statuses );

            if ( ! $post ) {
                $missing++;
                $results[] = $row;
                continue;
            }

            $row['status']  = $post->post_status;
            $row['post_id'] = $post->ID;
            $row['title']   = mb_substr( $post->post_title, 0, 60 );
            $row['result']  = 'OK';

            // Title comparison (if expected title provided).
            if ( $expected_title ) {
                $titles_match      = ( mb_strtolower( $post->post_title ) === mb_strtolower( $expected_title ) );
                $row['title_match'] = $titles_match ? 'YES' : 'MISMATCH';
                if ( ! $titles_match ) {
                    $row['result'] = 'TITLE_MISMATCH';
                    $issues++;
                } else {
                    $ok_count++;
                }
            } else {
                $row['title_match'] = 'N/A';
                $ok_count++;
            }

            // Yoast meta check.
            if ( $check_yoast ) {
                $yoast_title = get_post_meta( $post->ID, '_yoast_wpseo_title', true );
                $yoast_desc  = get_post_meta( $post->ID, '_yoast_wpseo_metadesc', true );

                $row['yoast_title'] = $yoast_title ? 'SET' : 'EMPTY';
                $row['yoast_desc']  = $yoast_desc  ? 'SET' : 'EMPTY';

                if ( ! $yoast_title || ! $yoast_desc ) {
                    if ( $row['result'] === 'OK' ) {
                        $row['result'] = 'YOAST_INCOMPLETE';
                        $issues++;
                        $ok_count--; // Undo the OK increment.
                    }
                }
            }

            $results[] = $row;
        }

        // ----- Output results -------------------------------------------
        $headers = array_keys( $results[0] ?? [] );
        WP_CLI\Utils\format_items( $format, $results, $headers );

        // ----- Summary --------------------------------------------------
        WP_CLI::log( '' );
        WP_CLI::log( '--- Summary ---' );
        WP_CLI::log( sprintf( 'Total expected:  %d', count( $expected_slugs ) ) );
        WP_CLI::log( sprintf( 'Found & OK:      %d', $ok_count ) );
        WP_CLI::log( sprintf( 'Missing:         %d', $missing ) );
        WP_CLI::log( sprintf( 'Issues:          %d', $issues ) );

        if ( $missing > 0 || $issues > 0 ) {
            WP_CLI::warning( 'Some slugs are missing or have issues. Review the report above.' );
        } else {
            WP_CLI::success( 'All slugs verified successfully.' );
        }
    }

    /**
     * Find a post by its slug within the given post type and statuses.
     *
     * @return WP_Post|null
     */
    private function find_post_by_slug( string $slug, string $post_type, array $statuses ): ?\WP_Post {
        $query = new WP_Query( [
            'name'           => $slug,
            'post_type'      => $post_type,
            'post_status'    => $statuses,
            'posts_per_page' => 1,
            'no_found_rows'  => true,
        ] );

        return $query->have_posts() ? $query->posts[0] : null;
    }

    /**
     * Load expected slugs from a .txt or .csv file.
     *
     * @return array<int, array{slug: string, expected_title: string}>
     */
    private function load_expected_slugs( string $path ): array {
        if ( ! file_exists( $path ) ) {
            WP_CLI::error( "Expected slugs file not found: {$path}" );
        }

        $extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );

        if ( $extension === 'csv' ) {
            return $this->load_csv_slugs( $path );
        }

        // Default: plain text, one slug per line.
        return $this->load_txt_slugs( $path );
    }

    /**
     * Load slugs from a plain text file (one per line).
     */
    private function load_txt_slugs( string $path ): array {
        $lines = file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
        $slugs = [];

        foreach ( $lines as $line ) {
            $slug = trim( $line );
            if ( $slug && ! str_starts_with( $slug, '#' ) ) {
                $slugs[] = [ 'slug' => sanitize_title( $slug ), 'expected_title' => '' ];
            }
        }

        return $slugs;
    }

    /**
     * Load slugs from a CSV file.
     *
     * Expected columns: slug, expected_title (optional).
     */
    private function load_csv_slugs( string $path ): array {
        $handle  = fopen( $path, 'r' );
        $headers = fgetcsv( $handle );

        if ( ! $headers ) {
            WP_CLI::error( 'CSV file is empty.' );
        }

        $headers = array_map( fn( $h ) => strtolower( trim( $h ) ), $headers );
        $slugs   = [];

        while ( ( $row = fgetcsv( $handle ) ) !== false ) {
            $data   = array_combine( $headers, $row );
            $slug   = sanitize_title( $data['slug'] ?? '' );
            $title  = $data['expected_title'] ?? '';

            if ( $slug ) {
                $slugs[] = [ 'slug' => $slug, 'expected_title' => $title ];
            }
        }

        fclose( $handle );
        return $slugs;
    }
}

WP_CLI::add_command( 'nd-verify', 'ND_Verify_Slugs_Command' );
