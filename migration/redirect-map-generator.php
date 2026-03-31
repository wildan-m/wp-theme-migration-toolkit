<?php
/**
 * WP-CLI Command: Generate Redirect Map
 *
 * Reads a CSV of old-URL -> new-URL mappings and outputs Apache
 * .htaccess redirect rules or an Nginx redirect map.  Used during a
 * site migration to ensure zero broken links from search engines,
 * bookmarks, and external backlinks.
 *
 * Usage:
 *   wp nd-redirects generate --map=/path/to/redirects.csv --output=.htaccess --type=apache
 *   wp nd-redirects generate --map=/path/to/redirects.csv --output=redirects.conf --type=nginx
 *   wp nd-redirects verify   --map=/path/to/redirects.csv --domain=https://example.org
 *
 * CSV columns:
 *   old_url, new_url, status_code (optional, default 301)
 *
 * @package NonprofitDirectory\Migration
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    return;
}

class ND_Redirects_Command {

    /**
     * Generate redirect rules from a CSV mapping file.
     *
     * ## OPTIONS
     *
     * --map=<file>
     * : Path to the CSV file with old_url, new_url, status_code columns.
     *
     * [--output=<file>]
     * : Path to write the generated rules. Default: stdout.
     *
     * [--type=<type>]
     * : Output format: apache or nginx. Default: apache
     *
     * [--include-comments]
     * : Add a comment header and per-rule comments with the original URLs.
     *
     * ## EXAMPLES
     *
     *   wp nd-redirects generate --map=redirects.csv --output=.htaccess
     *   wp nd-redirects generate --map=redirects.csv --type=nginx --output=redirects.conf
     *
     * @param array $args       Positional arguments.
     * @param array $assoc_args Named arguments.
     */
    public function generate( array $args, array $assoc_args ): void {
        $map_path         = $assoc_args['map'];
        $output_path      = $assoc_args['output']  ?? '';
        $type             = $assoc_args['type']     ?? 'apache';
        $include_comments = isset( $assoc_args['include-comments'] );

        // ----- Load redirects -------------------------------------------
        $redirects = $this->load_redirect_map( $map_path );

        if ( empty( $redirects ) ) {
            WP_CLI::error( 'No redirect mappings found in the CSV file.' );
        }

        WP_CLI::log( sprintf( 'Loaded %d redirect rule(s).', count( $redirects ) ) );

        // ----- Validate -------------------------------------------------
        $this->validate_redirects( $redirects );

        // ----- Generate rules -------------------------------------------
        $rules = match ( $type ) {
            'nginx'  => $this->generate_nginx( $redirects, $include_comments ),
            default  => $this->generate_apache( $redirects, $include_comments ),
        };

        // ----- Output ---------------------------------------------------
        if ( $output_path ) {
            $bytes = file_put_contents( $output_path, $rules );
            if ( $bytes === false ) {
                WP_CLI::error( "Could not write to {$output_path}" );
            }
            WP_CLI::success( sprintf( 'Wrote %d redirect rules to %s (%s bytes)', count( $redirects ), $output_path, number_format( $bytes ) ) );
        } else {
            // Print to stdout for piping.
            fwrite( STDOUT, $rules );
        }
    }

    /**
     * Verify redirect URLs resolve correctly against a live domain.
     *
     * Sends HEAD requests to each old URL and checks that the server
     * responds with the expected redirect status and Location header.
     *
     * ## OPTIONS
     *
     * --map=<file>
     * : Path to the CSV redirect map.
     *
     * --domain=<url>
     * : Base domain to test against (e.g., https://example.org).
     *
     * [--timeout=<seconds>]
     * : Request timeout. Default: 10
     *
     * [--format=<format>]
     * : Output format: table or csv. Default: table
     *
     * ## EXAMPLES
     *
     *   wp nd-redirects verify --map=redirects.csv --domain=https://staging.example.org
     *
     * @param array $args       Positional arguments.
     * @param array $assoc_args Named arguments.
     */
    public function verify( array $args, array $assoc_args ): void {
        $map_path = $assoc_args['map'];
        $domain   = rtrim( $assoc_args['domain'], '/' );
        $timeout  = (int) ( $assoc_args['timeout'] ?? 10 );
        $format   = $assoc_args['format'] ?? 'table';

        $redirects = $this->load_redirect_map( $map_path );

        if ( empty( $redirects ) ) {
            WP_CLI::error( 'No redirect mappings found.' );
        }

        WP_CLI::log( sprintf( 'Verifying %d redirect(s) against %s ...', count( $redirects ), $domain ) );

        $results  = [];
        $pass     = 0;
        $fail     = 0;
        $progress = WP_CLI\Utils\make_progress_bar( 'Verifying', count( $redirects ) );

        foreach ( $redirects as $r ) {
            $test_url = $domain . '/' . ltrim( $r['old_url'], '/' );
            $expected = $r['status_code'];

            $row = [
                'old_url'         => $r['old_url'],
                'new_url'         => $r['new_url'],
                'expected_status' => $expected,
                'actual_status'   => '---',
                'location'        => '---',
                'result'          => 'FAIL',
            ];

            // Send HEAD request, do not follow redirects.
            $response = wp_remote_head( $test_url, [
                'timeout'     => $timeout,
                'redirection' => 0,
            ] );

            if ( is_wp_error( $response ) ) {
                $row['actual_status'] = 'ERROR';
                $row['location']      = $response->get_error_message();
                $fail++;
            } else {
                $actual_status = wp_remote_retrieve_response_code( $response );
                $location      = wp_remote_retrieve_header( $response, 'location' );

                $row['actual_status'] = $actual_status;
                $row['location']      = $location ?: '(none)';

                // Check status matches and location contains the new URL.
                $status_ok   = ( (int) $actual_status === (int) $expected );
                $location_ok = $location && str_contains( $location, $r['new_url'] );

                if ( $status_ok && $location_ok ) {
                    $row['result'] = 'PASS';
                    $pass++;
                } else {
                    $row['result'] = 'FAIL';
                    $fail++;
                }
            }

            $results[] = $row;
            $progress->tick();
        }

        $progress->finish();

        // Output results.
        $headers = array_keys( $results[0] );
        WP_CLI\Utils\format_items( $format, $results, $headers );

        WP_CLI::log( '' );
        WP_CLI::log( '--- Summary ---' );
        WP_CLI::log( sprintf( 'Total:  %d', count( $redirects ) ) );
        WP_CLI::log( sprintf( 'Pass:   %d', $pass ) );
        WP_CLI::log( sprintf( 'Fail:   %d', $fail ) );

        if ( $fail > 0 ) {
            WP_CLI::warning( 'Some redirects did not pass verification.' );
        } else {
            WP_CLI::success( 'All redirects verified successfully.' );
        }
    }

    /* ================================================================== */
    /*  INTERNAL HELPERS                                                   */
    /* ================================================================== */

    /**
     * Load the redirect CSV map.
     *
     * @return array<int, array{old_url: string, new_url: string, status_code: int}>
     */
    private function load_redirect_map( string $path ): array {
        if ( ! file_exists( $path ) ) {
            WP_CLI::error( "Redirect map file not found: {$path}" );
        }

        $handle  = fopen( $path, 'r' );
        $headers = fgetcsv( $handle );

        if ( ! $headers ) {
            WP_CLI::error( 'Redirect map CSV is empty.' );
        }

        $headers   = array_map( fn( $h ) => strtolower( trim( $h ) ), $headers );
        $redirects = [];

        $line = 1;
        while ( ( $row = fgetcsv( $handle ) ) !== false ) {
            $line++;
            if ( count( $row ) < 2 ) {
                WP_CLI::warning( "Skipping malformed row at line {$line}." );
                continue;
            }

            $data = array_combine( $headers, array_pad( $row, count( $headers ), '' ) );

            $redirects[] = [
                'old_url'     => trim( $data['old_url'] ?? '' ),
                'new_url'     => trim( $data['new_url'] ?? '' ),
                'status_code' => (int) ( $data['status_code'] ?? 301 ),
            ];
        }

        fclose( $handle );

        // Filter out empty rows.
        return array_filter( $redirects, fn( $r ) => $r['old_url'] && $r['new_url'] );
    }

    /**
     * Validate redirect entries and warn about common issues.
     */
    private function validate_redirects( array $redirects ): void {
        $seen_old = [];

        foreach ( $redirects as $i => $r ) {
            $line = $i + 2; // Account for header row and zero index.

            // Duplicate source URL.
            if ( isset( $seen_old[ $r['old_url'] ] ) ) {
                WP_CLI::warning( sprintf(
                    'Duplicate old_url "%s" at line %d (first seen at line %d).',
                    $r['old_url'],
                    $line,
                    $seen_old[ $r['old_url'] ]
                ) );
            }
            $seen_old[ $r['old_url'] ] = $line;

            // Self-redirect.
            if ( $r['old_url'] === $r['new_url'] ) {
                WP_CLI::warning( sprintf(
                    'Self-redirect at line %d: "%s" -> "%s"',
                    $line,
                    $r['old_url'],
                    $r['new_url']
                ) );
            }

            // Invalid status code.
            if ( ! in_array( $r['status_code'], [ 301, 302, 307, 308 ], true ) ) {
                WP_CLI::warning( sprintf(
                    'Unusual status code %d at line %d for "%s".',
                    $r['status_code'],
                    $line,
                    $r['old_url']
                ) );
            }
        }
    }

    /**
     * Generate Apache .htaccess redirect rules.
     */
    private function generate_apache( array $redirects, bool $comments ): string {
        $lines = [];

        if ( $comments ) {
            $lines[] = '# ================================================================';
            $lines[] = '# Redirect rules generated by wp nd-redirects generate';
            $lines[] = '# Date: ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC';
            $lines[] = '# Total rules: ' . count( $redirects );
            $lines[] = '# ================================================================';
            $lines[] = '';
        }

        $lines[] = 'RewriteEngine On';
        $lines[] = '';

        foreach ( $redirects as $r ) {
            $old = ltrim( $r['old_url'], '/' );
            $new = $r['new_url'];
            $code = $r['status_code'];

            // Escape regex special characters in the old URL path.
            $pattern = preg_quote( $old, '/' );

            if ( $comments ) {
                $lines[] = "# {$r['old_url']} -> {$new}";
            }

            $flag = ( $code === 301 ) ? 'R=301,L' : "R={$code},L";
            $lines[] = "RewriteRule ^{$pattern}$ {$new} [{$flag}]";
        }

        $lines[] = '';
        return implode( "\n", $lines );
    }

    /**
     * Generate Nginx redirect map/rules.
     */
    private function generate_nginx( array $redirects, bool $comments ): string {
        $lines = [];

        if ( $comments ) {
            $lines[] = '# ================================================================';
            $lines[] = '# Nginx redirect map generated by wp nd-redirects generate';
            $lines[] = '# Date: ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC';
            $lines[] = '# Total rules: ' . count( $redirects );
            $lines[] = '#';
            $lines[] = '# Include this in your server block:';
            $lines[] = '#   include /etc/nginx/conf.d/redirects.conf;';
            $lines[] = '# ================================================================';
            $lines[] = '';
        }

        // Group by status code for cleaner output.
        $grouped = [];
        foreach ( $redirects as $r ) {
            $grouped[ $r['status_code'] ][] = $r;
        }

        foreach ( $grouped as $code => $rules ) {
            if ( $comments ) {
                $lines[] = "# --- {$code} redirects ---";
            }

            foreach ( $rules as $r ) {
                $old = '/' . ltrim( $r['old_url'], '/' );
                $new = $r['new_url'];

                // Use exact match for simple paths; regex for patterns with wildcards.
                $lines[] = "location = {$old} {";
                $lines[] = "    return {$code} {$new};";
                $lines[] = '}';

                if ( $comments ) {
                    $lines[] = '';
                }
            }
        }

        return implode( "\n", $lines );
    }
}

WP_CLI::add_command( 'nd-redirects', 'ND_Redirects_Command' );
