<?php
/**
 * My MCP Abilities: site-maintenance extension (v1.4.0).
 *
 * Adds abilities for bulk link/text fixes in YOOtheme pages and theme config,
 * redirects, head snippets (JSON-LD / preload), security headers, asset rules,
 * Contact Form 7 forms, llms.txt, a small allowlist of options, media uploads,
 * cache purging and a backup/restore log.
 *
 * Safety rules:
 *  - Every write ability that changes more than one thing supports dry_run.
 *  - Search/replace abilities default to dry_run = true.
 *  - Options, theme config, CF7 forms and llms.txt are backed up before a write
 *    (option mma_backups, last 20 entries) and can be restored with my-site/restore-backup.
 *  - Page edits go through wp_update_post, so WordPress keeps a revision.
 *  - No ability writes .htaccess, wp-config.php or PHP files.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// =============================================================================
// Settings + backups
// =============================================================================

function mma_settings() {
    $defaults = [
        'redirects'     => [],
        'head_snippets' => [],
        'security'      => [
            'security_headers' => false,
            'hsts'             => false,
            'hide_php_version' => false,
            'disable_xmlrpc'   => false,
        ],
        'asset_rules'   => [],
    ];
    $saved = get_option( 'mma_settings', [] );
    if ( ! is_array( $saved ) ) {
        $saved = [];
    }
    $settings             = array_merge( $defaults, $saved );
    $settings['security'] = array_merge( $defaults['security'], is_array( $settings['security'] ) ? $settings['security'] : [] );
    return $settings;
}

function mma_save_settings( $settings ) {
    if ( false === get_option( 'mma_settings', false ) ) {
        add_option( 'mma_settings', $settings, '', false );
    } else {
        update_option( 'mma_settings', $settings, false );
    }
}

/** Store a backup entry, returns its id. Keeps the last 20. */
function mma_backup( $type, $target, $value ) {
    $backups = get_option( 'mma_backups', [] );
    if ( ! is_array( $backups ) ) {
        $backups = [];
    }
    $id        = gmdate( 'Ymd-His' ) . '-' . substr( md5( uniqid( '', true ) ), 0, 6 );
    $backups[] = [
        'id'     => $id,
        'time'   => current_time( 'mysql' ),
        'user'   => get_current_user_id(),
        'type'   => $type,
        'target' => $target,
        'value'  => $value,
    ];
    $backups = array_slice( $backups, -20 );
    if ( false === get_option( 'mma_backups', false ) ) {
        add_option( 'mma_backups', $backups, '', false );
    } else {
        update_option( 'mma_backups', $backups, false );
    }
    return $id;
}

function mma_result( $success, $message, $extra = [] ) {
    return array_merge( [ 'success' => (bool) $success, 'message' => $message ], $extra );
}

// =============================================================================
// Search/replace helpers
// =============================================================================

/** Validate search args; returns WP_Error or normalized args. */
function mma_search_args( $input ) {
    $search = isset( $input['search'] ) ? (string) $input['search'] : '';
    if ( '' === $search ) {
        return new WP_Error( 'missing_search', '"search" mag niet leeg zijn.' );
    }
    $args = [
        'search'  => $search,
        'replace' => isset( $input['replace'] ) ? (string) $input['replace'] : '',
        'regex'   => ! empty( $input['regex'] ),
        'ci'      => ! empty( $input['case_insensitive'] ),
    ];
    if ( $args['regex'] ) {
        $args['pattern'] = '~' . str_replace( '~', '\~', $search ) . '~u' . ( $args['ci'] ? 'i' : '' );
        if ( false === @preg_match( $args['pattern'], '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
            return new WP_Error( 'bad_regex', 'Ongeldige reguliere expressie.' );
        }
    }
    return $args;
}

function mma_replace_in_string( $subject, $args, &$count ) {
    $c = 0;
    if ( $args['regex'] ) {
        $new = preg_replace( $args['pattern'], $args['replace'], $subject, -1, $c );
        if ( null === $new ) {
            $new = $subject;
            $c   = 0;
        }
    } elseif ( $args['ci'] ) {
        $new = str_ireplace( $args['search'], $args['replace'], $subject, $c );
    } else {
        $new = str_replace( $args['search'], $args['replace'], $subject, $c );
    }
    $count += $c;
    return $new;
}

/** Short excerpt (UTF-8 safe) around the first match. */
function mma_excerpt( $subject, $args ) {
    $offset = false;
    $len    = strlen( $args['search'] );
    if ( $args['regex'] ) {
        if ( preg_match( $args['pattern'], $subject, $m, PREG_OFFSET_CAPTURE ) ) {
            $offset = $m[0][1];
            $len    = strlen( $m[0][0] );
        }
    } else {
        $offset = $args['ci'] ? stripos( $subject, $args['search'] ) : strpos( $subject, $args['search'] );
    }
    if ( false === $offset ) {
        return '';
    }
    $start = max( 0, $offset - 70 );
    if ( function_exists( 'mb_strcut' ) ) {
        return mb_strcut( $subject, $start, $len + 140, 'UTF-8' );
    }
    return wp_check_invalid_utf8( substr( $subject, $start, $len + 140 ), true );
}

/** Recursively replace in all string values of an array tree. */
function mma_walk_replace( &$node, $args, &$count, &$samples, $path = '' ) {
    if ( is_array( $node ) ) {
        foreach ( $node as $key => &$value ) {
            mma_walk_replace( $value, $args, $count, $samples, '' === $path ? (string) $key : $path . '.' . $key );
        }
        unset( $value );
        return;
    }
    if ( ! is_string( $node ) || '' === $node ) {
        return;
    }
    $c   = 0;
    $new = mma_replace_in_string( $node, $args, $c );
    if ( $c > 0 ) {
        if ( count( $samples ) < 10 ) {
            $before    = mma_excerpt( $node, $args );
            $dummy     = 0;
            $samples[] = [
                'path'    => $path,
                'matches' => $c,
                'before'  => $before,
                'after'   => mma_replace_in_string( $before, $args, $dummy ),
            ];
        }
        $count += $c;
        $node   = $new;
    }
}

/** Get/set a value in a nested array by dot path ("footer.content.0.props"). */
function mma_path_get( $data, $path ) {
    if ( '' === $path ) {
        return [ true, $data ];
    }
    foreach ( explode( '.', $path ) as $seg ) {
        if ( is_array( $data ) && array_key_exists( $seg, $data ) ) {
            $data = $data[ $seg ];
        } else {
            return [ false, null ];
        }
    }
    return [ true, $data ];
}

function mma_path_set( &$data, $path, $value, $unset = false ) {
    $segs = explode( '.', $path );
    $last = array_pop( $segs );
    $ref  = &$data;
    foreach ( $segs as $seg ) {
        if ( ! isset( $ref[ $seg ] ) || ! is_array( $ref[ $seg ] ) ) {
            if ( $unset ) {
                return;
            }
            $ref[ $seg ] = [];
        }
        $ref = &$ref[ $seg ];
    }
    if ( $unset ) {
        if ( is_array( $ref ) && array_key_exists( $last, $ref ) ) {
            $is_list = array_is_list( $ref );
            unset( $ref[ $last ] );
            if ( $is_list ) {
                $ref = array_values( $ref );
            }
        }
    } else {
        $ref[ $last ] = $value;
    }
}

/** Load decoded YOOtheme config: [ option_name, theme_mods, config ] or WP_Error. */
function mma_load_theme_config() {
    $name = mma_theme_mods_option();
    $mods = get_option( $name );
    if ( ! is_array( $mods ) || empty( $mods['config'] ) ) {
        return new WP_Error( 'no_config', 'Geen YOOtheme config gevonden in ' . $name . '.' );
    }
    $config = json_decode( $mods['config'], true );
    if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $config ) ) {
        return new WP_Error( 'bad_config', 'Kon YOOtheme config niet parsen: ' . json_last_error_msg() );
    }
    return [ $name, $mods, $config ];
}

function mma_save_theme_config( $name, $mods, $config ) {
    $encoded = wp_json_encode( $config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    if ( false === $encoded || ! is_array( json_decode( $encoded, true ) ) ) {
        return new WP_Error( 'encode_failed', 'JSON-encoding van de config mislukt, niets opgeslagen.' );
    }
    $mods['config'] = $encoded;
    update_option( $name, $mods );
    return true;
}

// =============================================================================
// Option allowlist
// =============================================================================

function mma_option_allowed( $option ) {
    $exact = [ 'blogname', 'blogdescription', 'wpseo', 'wpseo_titles', 'wpseo_social' ];
    if ( in_array( $option, $exact, true ) ) {
        return true;
    }
    return 0 === strpos( $option, 'litespeed.conf.' );
}

// =============================================================================
// Runtime: redirects
// =============================================================================

function mma_normalize_path( $path ) {
    $path = strtolower( rawurldecode( (string) $path ) );
    $path = '/' . ltrim( $path, '/' );
    return trailingslashit( $path );
}

add_action( 'template_redirect', function () {
    if ( is_admin() || wp_doing_ajax() ) {
        return;
    }
    $redirects = mma_settings()['redirects'];
    if ( empty( $redirects ) ) {
        return;
    }
    $request = mma_normalize_path( wp_parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH ) ); // phpcs:ignore
    foreach ( $redirects as $r ) {
        if ( mma_normalize_path( $r['from'] ) === $request ) {
            $to = ( 0 === strpos( $r['to'], '/' ) ) ? home_url( $r['to'] ) : $r['to'];
            wp_safe_redirect( $to, (int) $r['code'], 'my-mcp-abilities' );
            exit;
        }
    }
}, 1 );

// =============================================================================
// Runtime: head snippets
// =============================================================================

function mma_validate_head_html( $html ) {
    $rest = $html;
    // JSON-LD blocks: body must be valid JSON.
    if ( preg_match_all( '~<script\s+type=["\']application/ld\+json["\']\s*>(.*?)</script>~is', $html, $m ) ) {
        foreach ( $m[1] as $json ) {
            json_decode( trim( $json ) );
            if ( JSON_ERROR_NONE !== json_last_error() ) {
                return new WP_Error( 'bad_jsonld', 'JSON-LD is geen geldige JSON: ' . json_last_error_msg() );
            }
        }
        $rest = preg_replace( '~<script\s+type=["\']application/ld\+json["\']\s*>.*?</script>~is', '', $rest );
    }
    $rest = preg_replace( '~<(link|meta)\b[^>]*>~i', '', $rest );
    $rest = preg_replace( '~<!--.*?-->~s', '', $rest );
    if ( '' !== trim( $rest ) ) {
        return new WP_Error( 'not_allowed', 'Alleen <script type="application/ld+json">, <link> en <meta> zijn toegestaan in head-snippets.' );
    }
    if ( preg_match( '~\son\w+\s*=~i', preg_replace( '~<script\s+type=["\']application/ld\+json["\']\s*>.*?</script>~is', '', $html ) ) ) {
        return new WP_Error( 'not_allowed', 'Event-handlers (onload= enz.) zijn niet toegestaan.' );
    }
    return true;
}

function mma_snippet_applies( $snippet ) {
    $pages = $snippet['pages'] ?? [];
    if ( empty( $pages ) ) {
        return true;
    }
    $id = 0;
    if ( is_front_page() && 'page' === get_option( 'show_on_front' ) ) {
        $id = (int) get_option( 'page_on_front' );
    } elseif ( is_singular() ) {
        $id = (int) get_queried_object_id();
    }
    return $id && in_array( $id, array_map( 'intval', $pages ), true );
}

foreach ( [ 1, 5, 20 ] as $mma_prio ) {
    add_action( 'wp_head', function () use ( $mma_prio ) {
        foreach ( mma_settings()['head_snippets'] as $s ) {
            if ( (int) ( $s['priority'] ?? 5 ) === $mma_prio && mma_snippet_applies( $s ) ) {
                echo "\n<!-- mma:" . esc_attr( $s['id'] ) . " -->\n" . $s['html'] . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- validated on save, admin-only input.
            }
        }
    }, $mma_prio );
}
unset( $mma_prio );

// =============================================================================
// Runtime: security
// =============================================================================

add_action( 'send_headers', function () {
    $sec = mma_settings()['security'];
    if ( ! empty( $sec['security_headers'] ) ) {
        header( 'X-Frame-Options: SAMEORIGIN' );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'Referrer-Policy: strict-origin-when-cross-origin' );
        header( 'Permissions-Policy: camera=(), microphone=(), payment=()' );
    }
    if ( ! empty( $sec['hsts'] ) && is_ssl() ) {
        header( 'Strict-Transport-Security: max-age=31536000' );
    }
    if ( ! empty( $sec['hide_php_version'] ) && function_exists( 'header_remove' ) ) {
        header_remove( 'X-Powered-By' );
    }
} );

add_action( 'init', function () {
    $sec = mma_settings()['security'];
    if ( ! empty( $sec['hide_php_version'] ) && function_exists( 'header_remove' ) ) {
        header_remove( 'X-Powered-By' );
    }
    if ( ! empty( $sec['disable_xmlrpc'] ) ) {
        if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
            status_header( 403 );
            header( 'Content-Type: text/plain; charset=utf-8' );
            echo 'XML-RPC is disabled on this site.';
            exit;
        }
        add_filter( 'xmlrpc_enabled', '__return_false' );
        add_filter( 'xmlrpc_methods', '__return_empty_array' );
        add_filter( 'wp_headers', function ( $headers ) {
            unset( $headers['X-Pingback'] );
            return $headers;
        } );
        remove_action( 'wp_head', 'rsd_link' );
        add_filter( 'pings_open', '__return_false' );
    }
} );

// =============================================================================
// Runtime: asset rules (load a style/script only where it is needed)
// =============================================================================

function mma_rule_keeps_asset( $rule ) {
    $id = 0;
    if ( is_front_page() && 'page' === get_option( 'show_on_front' ) ) {
        $id = (int) get_option( 'page_on_front' );
    } elseif ( is_singular() ) {
        $id = (int) get_queried_object_id();
    }
    if ( $id && in_array( $id, array_map( 'intval', $rule['only_on'] ?? [] ), true ) ) {
        return true;
    }
    if ( $id && ! empty( $rule['content_contains'] ) ) {
        $content = (string) get_post_field( 'post_content', $id );
        foreach ( (array) $rule['content_contains'] as $needle ) {
            if ( '' !== $needle && false !== stripos( $content, $needle ) ) {
                return true;
            }
        }
    }
    return false;
}

add_action( 'wp_enqueue_scripts', function () {
    foreach ( mma_settings()['asset_rules'] as $rule ) {
        if ( mma_rule_keeps_asset( $rule ) ) {
            continue;
        }
        if ( 'script' === $rule['type'] ) {
            wp_dequeue_script( $rule['handle'] );
        } else {
            wp_dequeue_style( $rule['handle'] );
        }
    }
}, 9999 );

// =============================================================================
// Abilities
// =============================================================================

add_action( 'wp_abilities_api_init', function () {

    $admin   = function () { return current_user_can( 'manage_options' ); };
    $editor  = function () { return current_user_can( 'edit_pages' ); };
    $out     = [ 'type' => 'object' ];
    $any     = [ 'type' => [ 'string', 'number', 'integer', 'boolean', 'object', 'array', 'null' ] ];
    $ro      = [ 'mcp' => [ 'public' => true ], 'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ] ];
    $rw      = [ 'mcp' => [ 'public' => true ], 'annotations' => [ 'readonly' => false, 'destructive' => true, 'idempotent' => true ] ];
    $search_props = [
        'search'           => [ 'type' => 'string', 'description' => 'Te zoeken tekst (of regex als regex=true, zonder delimiters).' ],
        'replace'          => [ 'type' => 'string', 'description' => 'Vervangende tekst. Bij regex mag $1 enz.' ],
        'regex'            => [ 'type' => 'boolean', 'description' => 'search is een reguliere expressie. Standaard false.' ],
        'case_insensitive' => [ 'type' => 'boolean', 'description' => 'Hoofdletterongevoelig zoeken. Standaard false.' ],
        'dry_run'          => [ 'type' => 'boolean', 'description' => 'Standaard TRUE: alleen tonen wat er zou veranderen. Zet expliciet op false om op te slaan.' ],
    ];

    // -------------------------------------------------------------------------
    // 15. Search/replace in page content (YOOtheme builder JSON + fallback HTML)
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/builder-search-replace', [
        'label'       => 'Search/Replace in Pages',
        'description' => 'Zoek en vervang tekst in alle pagina\'s/berichten: in de YOOtheme Builder-JSON (alle teksten, links, afbeeldingspaden, alt-teksten) én in de fallback-HTML of gewone post_content. Standaard dry_run=true: toont per pagina aantallen en voor/na-fragmenten. Met dry_run=false wordt opgeslagen via wp_update_post (WordPress maakt een revisie). Header/footer/menu staan NIET in pagina\'s: gebruik daarvoor my-site/theme-config-search-replace.',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'search' ],
            'properties' => $search_props + [
                'post_ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ], 'description' => 'Beperk tot deze IDs. Weglaten = alle pagina\'s en berichten (alle statussen behalve prullenbak).' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $editor,
        'execute_callback'    => function ( $input ) {
            $args = mma_search_args( $input );
            if ( is_wp_error( $args ) ) {
                return mma_result( false, $args->get_error_message() );
            }
            $dry_run = ! isset( $input['dry_run'] ) || (bool) $input['dry_run'];
            // Replacements can assemble markup from harmless pieces (or regex backreferences),
            // so filtering the replacement text is not enough: saving needs unfiltered_html.
            if ( ! $dry_run && ! current_user_can( 'unfiltered_html' ) ) {
                return mma_result( false, 'Opslaan via zoek-en-vervang kan alleen met het recht unfiltered_html (beheerder). Een dry run kan wel.' );
            }

            $ids = ! empty( $input['post_ids'] ) ? array_map( 'intval', $input['post_ids'] ) : get_posts( [
                'post_type'   => [ 'page', 'post' ],
                'post_status' => [ 'publish', 'draft', 'private', 'pending', 'future' ],
                'numberposts' => -1,
                'fields'      => 'ids',
            ] );

            $results = [];
            $errors  = [];
            $total   = 0;
            foreach ( $ids as $id ) {
                $post = get_post( $id );
                if ( ! $post || ! current_user_can( 'edit_post', $id ) ) {
                    $errors[] = [ 'post_id' => $id, 'error' => 'Niet gevonden of geen rechten.' ];
                    continue;
                }
                $samples = [];
                $n_main  = 0;
                $n_fb    = 0;
                $parts   = explode( '<!--more-->', $post->post_content, 2 );

                if ( 2 === count( $parts ) ) {
                    $json = ng_extract_builder_json( $post );
                    if ( is_wp_error( $json ) ) {
                        $errors[] = [ 'post_id' => $id, 'error' => $json->get_error_message() ];
                        continue;
                    }
                    mma_walk_replace( $json, $args, $n_main, $samples );
                    $fallback = mma_replace_in_string( $parts[0], $args, $n_fb );
                    if ( 0 === $n_main + $n_fb ) {
                        continue;
                    }
                    $encoded = wp_json_encode( $json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
                    if ( false === $encoded ) {
                        $errors[] = [ 'post_id' => $id, 'error' => 'JSON-encoding mislukt, overgeslagen.' ];
                        continue;
                    }
                    $new_content = $fallback . '<!--more-->' . "\n" . '<!-- ' . $encoded . ' -->';
                } else {
                    $content = $post->post_content;
                    mma_walk_replace( $content, $args, $n_main, $samples );
                    if ( 0 === $n_main ) {
                        continue;
                    }
                    $new_content = $content;
                }

                $total += $n_main;
                $row    = [
                    'post_id'          => $id,
                    'title'            => $post->post_title,
                    'url'              => get_permalink( $id ),
                    'matches'          => $n_main,
                    'matches_fallback' => $n_fb,
                    'samples'          => $samples,
                ];
                if ( ! $dry_run ) {
                    $res = wp_update_post( wp_slash( [ 'ID' => $id, 'post_content' => $new_content ] ), true );
                    $row['saved'] = ! is_wp_error( $res );
                    if ( is_wp_error( $res ) ) {
                        $row['error'] = $res->get_error_message();
                    }
                }
                $results[] = $row;
            }

            return mma_result( true, $dry_run ? 'Dry run: niets opgeslagen.' : 'Opgeslagen. Leeg daarna de cache (my-site/purge-caches).', [
                'dry_run'       => $dry_run,
                'total_matches' => $total,
                'posts_matched' => count( $results ),
                'results'       => $results,
                'errors'        => $errors,
            ] );
        },
    ] );

    // -------------------------------------------------------------------------
    // 16. Search/replace in YOOtheme theme config (header, toolbar, footer, mobile, socials)
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/theme-config-search-replace', [
        'label'       => 'Search/Replace in Theme Config',
        'description' => 'Zoek en vervang in alle teksten van de YOOtheme Customizer-config: toolbar, header, footer-builder, mobiel menu, social links. Standaard dry_run=true; de voorbeelden tonen het JSON-pad. Bij opslaan wordt eerst een backup gemaakt (terug te zetten met my-site/restore-backup).',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'search' ],
            'properties' => $search_props,
        ],
        'output_schema'       => $out,
        'permission_callback' => $admin,
        'execute_callback'    => function ( $input ) {
            $args = mma_search_args( $input );
            if ( is_wp_error( $args ) ) {
                return mma_result( false, $args->get_error_message() );
            }
            $dry_run = ! isset( $input['dry_run'] ) || (bool) $input['dry_run'];
            $loaded  = mma_load_theme_config();
            if ( is_wp_error( $loaded ) ) {
                return mma_result( false, $loaded->get_error_message() );
            }
            [ $name, $mods, $config ] = $loaded;
            $original = $mods['config'];
            $count    = 0;
            $samples  = [];
            mma_walk_replace( $config, $args, $count, $samples );

            $extra = [ 'dry_run' => $dry_run, 'option' => $name, 'matches' => $count, 'samples' => $samples ];
            if ( $dry_run || 0 === $count ) {
                return mma_result( true, $dry_run ? 'Dry run: niets opgeslagen.' : 'Geen treffers.', $extra );
            }
            $extra['backup_id'] = mma_backup( 'theme_config', $name, $original );
            $saved              = mma_save_theme_config( $name, $mods, $config );
            if ( is_wp_error( $saved ) ) {
                return mma_result( false, $saved->get_error_message(), $extra );
            }
            return mma_result( true, 'Theme config opgeslagen. Leeg de cache (my-site/purge-caches).', $extra );
        },
    ] );

    // -------------------------------------------------------------------------
    // 17. Read one value of the theme config by path
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/get-theme-config-value', [
        'label'       => 'Get Theme Config Value',
        'description' => 'Lees één deel van de YOOtheme-config via een punt-pad (bv. "footer", "header.social", "mobile"). Leeg pad = lijst van top-level keys. Handig om de footer-builder of social links te bekijken zonder de hele config op te halen.',
        'category'    => 'content-management',
        'meta'        => $ro,
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'path' => [ 'type' => 'string', 'description' => 'Punt-pad, bv. "footer.content". Leeg = top-level keys.' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $admin,
        'execute_callback'    => function ( $input ) {
            $loaded = mma_load_theme_config();
            if ( is_wp_error( $loaded ) ) {
                return mma_result( false, $loaded->get_error_message() );
            }
            $config = $loaded[2];
            $path   = trim( (string) ( $input['path'] ?? '' ) );
            if ( '' === $path ) {
                return mma_result( true, 'Top-level keys.', [ 'option' => $loaded[0], 'keys' => array_keys( $config ) ] );
            }
            [ $found, $value ] = mma_path_get( $config, $path );
            return mma_result( $found, $found ? 'Gevonden.' : 'Pad niet gevonden.', [ 'path' => $path, 'value' => $value ] );
        },
    ] );

    // -------------------------------------------------------------------------
    // 18. Set or remove one value of the theme config by path
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/set-theme-config-value', [
        'label'       => 'Set Theme Config Value',
        'description' => 'Zet of verwijder één waarde in de YOOtheme-config via een punt-pad (bv. een social-link-lijst leegmaken of een footer-element aanpassen). Geeft de vorige waarde terug en maakt een backup. Gebruik dry_run om eerst te zien wat er staat.',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'path' ],
            'properties' => [
                'path'    => [ 'type' => 'string', 'description' => 'Punt-pad, bv. "mobile.social".' ],
                'value'   => $any + [ 'description' => 'Nieuwe waarde (elk JSON-type).' ],
                'unset'   => [ 'type' => 'boolean', 'description' => 'true = sleutel/item verwijderen in plaats van zetten.' ],
                'dry_run' => [ 'type' => 'boolean', 'description' => 'true = alleen tonen. Standaard false.' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $admin,
        'execute_callback'    => function ( $input ) {
            $path = trim( (string) $input['path'] );
            if ( '' === $path ) {
                return mma_result( false, 'Pad mag niet leeg zijn.' );
            }
            $loaded = mma_load_theme_config();
            if ( is_wp_error( $loaded ) ) {
                return mma_result( false, $loaded->get_error_message() );
            }
            [ $name, $mods, $config ] = $loaded;
            [ $found, $previous ]     = mma_path_get( $config, $path );
            $unset                    = ! empty( $input['unset'] );
            if ( ! $unset && ! array_key_exists( 'value', $input ) ) {
                return mma_result( false, 'Geef "value" op, of unset=true.' );
            }
            $extra = [ 'path' => $path, 'existed' => $found, 'previous_value' => $previous ];
            if ( ! empty( $input['dry_run'] ) ) {
                return mma_result( true, 'Dry run: niets opgeslagen.', $extra + [ 'new_value' => $unset ? '(verwijderd)' : $input['value'] ] );
            }
            $extra['backup_id'] = mma_backup( 'theme_config', $name, $mods['config'] );
            mma_path_set( $config, $path, $input['value'] ?? null, $unset );
            $saved = mma_save_theme_config( $name, $mods, $config );
            if ( is_wp_error( $saved ) ) {
                return mma_result( false, $saved->get_error_message(), $extra );
            }
            return mma_result( true, 'Opgeslagen. Leeg de cache (my-site/purge-caches).', $extra );
        },
    ] );

    // -------------------------------------------------------------------------
    // 19. Redirects
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/manage-redirects', [
        'label'       => 'Manage Redirects',
        'description' => 'Beheer eenvoudige redirects (zonder extra plugin). action=list | add | remove. add: items=[{from:"/oude-url/", to:"/nieuwe-url/", code:301}]. "from" is een pad op deze site; "to" een pad of URL op dezelfde site. Een bestaande "from" wordt overschreven. remove: from=["/oude-url/"].',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'action' ],
            'properties' => [
                'action' => [ 'type' => 'string', 'enum' => [ 'list', 'add', 'remove' ] ],
                'items'  => [ 'type' => 'array', 'items' => [ 'type' => 'object' ], 'description' => 'Voor add: [{from, to, code?}].' ],
                'from'   => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Voor remove: lijst met from-paden.' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $admin,
        'execute_callback'    => function ( $input ) {
            $settings  = mma_settings();
            $redirects = $settings['redirects'];
            $action    = $input['action'];

            if ( 'list' === $action ) {
                return mma_result( true, count( $redirects ) . ' redirect(s).', [ 'redirects' => array_values( $redirects ) ] );
            }

            if ( 'add' === $action ) {
                $added   = [];
                $invalid = [];
                $home    = wp_parse_url( home_url(), PHP_URL_HOST );
                foreach ( (array) ( $input['items'] ?? [] ) as $item ) {
                    $from = isset( $item['from'] ) ? (string) $item['from'] : '';
                    $to   = isset( $item['to'] ) ? trim( (string) $item['to'] ) : '';
                    $code = isset( $item['code'] ) ? (int) $item['code'] : 301;
                    if ( 0 === strpos( $from, 'http' ) ) {
                        $from = (string) wp_parse_url( $from, PHP_URL_PATH );
                    }
                    $norm = mma_normalize_path( $from );
                    $ok_from = '' !== $from && '/' !== $norm && 0 !== strpos( $norm, '/wp-' );
                    $ok_to   = ( 0 === strpos( $to, '/' ) && 0 !== strpos( $to, '//' ) ) || wp_parse_url( $to, PHP_URL_HOST ) === $home;
                    $ok_code = in_array( $code, [ 301, 302, 307, 308 ], true );
                    if ( ! $ok_from || ! $ok_to || ! $ok_code || mma_normalize_path( (string) wp_parse_url( $to, PHP_URL_PATH ) ) === $norm ) {
                        $invalid[] = [ 'item' => $item, 'reason' => 'from moet een pad zijn (niet / of /wp-…), to een pad/URL op deze site, code 301/302/307/308, en to ≠ from.' ];
                        continue;
                    }
                    $redirects[ $norm ] = [ 'from' => $norm, 'to' => $to, 'code' => $code ];
                    $added[]            = $redirects[ $norm ];
                }
                $settings['redirects'] = $redirects;
                mma_save_settings( $settings );
                return mma_result( empty( $invalid ), count( $added ) . ' toegevoegd/bijgewerkt. Leeg de cache (gecachte 404\'s).', [ 'added' => $added, 'invalid' => $invalid ] );
            }

            if ( 'remove' === $action ) {
                $removed = [];
                foreach ( (array) ( $input['from'] ?? [] ) as $from ) {
                    $norm = mma_normalize_path( $from );
                    if ( isset( $redirects[ $norm ] ) ) {
                        unset( $redirects[ $norm ] );
                        $removed[] = $norm;
                    }
                }
                $settings['redirects'] = $redirects;
                mma_save_settings( $settings );
                return mma_result( true, count( $removed ) . ' verwijderd.', [ 'removed' => $removed ] );
            }

            return mma_result( false, 'Onbekende action.' );
        },
    ] );

    // -------------------------------------------------------------------------
    // 20. Head snippets (JSON-LD schema, preload links, meta tags)
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/manage-head-snippets', [
        'label'       => 'Manage Head Snippets',
        'description' => 'Beheer stukjes code in de <head>: alleen <script type="application/ld+json"> (schema, JSON wordt gevalideerd), <link> (bv. preload van de hero) en <meta>. action=list | set | remove. set: {id, label, html, pages?:[post IDs] (leeg = hele site), priority?: 1|5|20 (1 = zo vroeg mogelijk, voor preload)}. Een bestaand id wordt overschreven.',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'action' ],
            'properties' => [
                'action'   => [ 'type' => 'string', 'enum' => [ 'list', 'set', 'remove' ] ],
                'id'       => [ 'type' => 'string', 'description' => 'Korte sleutel, bv. "schema-campground".' ],
                'label'    => [ 'type' => 'string' ],
                'html'     => [ 'type' => 'string' ],
                'pages'    => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ],
                'priority' => [ 'type' => 'integer', 'enum' => [ 1, 5, 20 ] ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $admin,
        'execute_callback'    => function ( $input ) {
            $settings = mma_settings();
            $snippets = $settings['head_snippets'];
            $action   = $input['action'];

            if ( 'list' === $action ) {
                return mma_result( true, count( $snippets ) . ' snippet(s).', [ 'snippets' => array_values( $snippets ) ] );
            }
            $id = sanitize_key( $input['id'] ?? '' );
            if ( '' === $id ) {
                return mma_result( false, '"id" is verplicht.' );
            }
            if ( 'remove' === $action ) {
                $existed = isset( $snippets[ $id ] );
                unset( $snippets[ $id ] );
                $settings['head_snippets'] = $snippets;
                mma_save_settings( $settings );
                return mma_result( $existed, $existed ? 'Verwijderd.' : 'Bestond niet.' );
            }
            if ( 'set' === $action ) {
                $html  = trim( (string) ( $input['html'] ?? '' ) );
                $valid = mma_validate_head_html( $html );
                if ( '' === $html || is_wp_error( $valid ) ) {
                    return mma_result( false, '' === $html ? '"html" is leeg.' : $valid->get_error_message() );
                }
                $previous        = $snippets[ $id ] ?? null;
                $snippets[ $id ] = [
                    'id'       => $id,
                    'label'    => sanitize_text_field( $input['label'] ?? $id ),
                    'html'     => $html,
                    'pages'    => array_map( 'intval', (array) ( $input['pages'] ?? [] ) ),
                    'priority' => in_array( (int) ( $input['priority'] ?? 5 ), [ 1, 5, 20 ], true ) ? (int) ( $input['priority'] ?? 5 ) : 5,
                ];
                $settings['head_snippets'] = $snippets;
                mma_save_settings( $settings );
                return mma_result( true, 'Opgeslagen. Leeg de cache (my-site/purge-caches).', [ 'previous' => $previous ] );
            }
            return mma_result( false, 'Onbekende action.' );
        },
    ] );

    // -------------------------------------------------------------------------
    // 21. Security options
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/set-security-options', [
        'label'       => 'Set Security Options',
        'description' => 'Zet beveiligingsinstellingen aan/uit (via PHP, niet via .htaccess): security_headers (X-Frame-Options SAMEORIGIN, nosniff, Referrer-Policy, Permissions-Policy), hsts (Strict-Transport-Security 1 jaar, alleen op https), hide_php_version (X-Powered-By weg), disable_xmlrpc (XML-RPC, pingback-header en RSD-link uit). Alleen opgegeven velden veranderen. Zonder velden: toont de huidige stand. Let op: pagina\'s uit de LiteSpeed-cache krijgen de nieuwe headers pas na purge.',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'security_headers' => [ 'type' => 'boolean' ],
                'hsts'             => [ 'type' => 'boolean' ],
                'hide_php_version' => [ 'type' => 'boolean' ],
                'disable_xmlrpc'   => [ 'type' => 'boolean' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $admin,
        'execute_callback'    => function ( $input ) {
            $settings = mma_settings();
            $previous = $settings['security'];
            foreach ( array_keys( $previous ) as $key ) {
                if ( isset( $input[ $key ] ) ) {
                    $settings['security'][ $key ] = (bool) $input[ $key ];
                }
            }
            if ( $settings['security'] !== $previous ) {
                mma_save_settings( $settings );
            }
            return mma_result( true, 'Huidige stand.', [ 'previous' => $previous, 'current' => $settings['security'] ] );
        },
    ] );

    // -------------------------------------------------------------------------
    // 22. Asset rules
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/manage-asset-rules', [
        'label'       => 'Manage Asset Rules',
        'description' => 'Laad een CSS/JS-bestand alleen op pagina\'s waar het nodig is (bv. litepicker en Contact Form 7 alleen op formulierpagina\'s). De handle is de id van de tag zonder "-css"/"-js" (<link id="litepicker-style-css"> → handle "litepicker-style", type style). action=list | set | remove. set: {handle, type: style|script, only_on?: [post IDs], content_contains?: ["[contact-form-7"]}. Het bestand blijft geladen op pagina\'s in only_on of waarvan de inhoud een van de content_contains-teksten bevat; overal elders wordt het niet geladen.',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'action' ],
            'properties' => [
                'action'           => [ 'type' => 'string', 'enum' => [ 'list', 'set', 'remove' ] ],
                'handle'           => [ 'type' => 'string' ],
                'type'             => [ 'type' => 'string', 'enum' => [ 'style', 'script' ] ],
                'only_on'          => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ],
                'content_contains' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $admin,
        'execute_callback'    => function ( $input ) {
            $settings = mma_settings();
            $rules    = $settings['asset_rules'];
            if ( 'list' === $input['action'] ) {
                return mma_result( true, count( $rules ) . ' regel(s).', [ 'rules' => array_values( $rules ) ] );
            }
            $handle = sanitize_key( $input['handle'] ?? '' );
            $type   = ( $input['type'] ?? 'style' ) === 'script' ? 'script' : 'style';
            if ( '' === $handle ) {
                return mma_result( false, '"handle" is verplicht.' );
            }
            $key = $type . ':' . $handle;
            if ( 'remove' === $input['action'] ) {
                unset( $rules[ $key ] );
            } else {
                $only_on  = array_map( 'intval', (array) ( $input['only_on'] ?? [] ) );
                $contains = array_values( array_filter( array_map( 'strval', (array) ( $input['content_contains'] ?? [] ) ) ) );
                if ( empty( $only_on ) && empty( $contains ) ) {
                    return mma_result( false, 'Geef only_on en/of content_contains op; anders wordt het bestand nergens meer geladen.' );
                }
                $rules[ $key ] = [ 'handle' => $handle, 'type' => $type, 'only_on' => $only_on, 'content_contains' => $contains ];
            }
            $settings['asset_rules'] = $rules;
            mma_save_settings( $settings );
            return mma_result( true, 'Opgeslagen. Leeg de cache en test een formulierpagina.', [ 'rules' => array_values( $rules ) ] );
        },
    ] );

    // -------------------------------------------------------------------------
    // 23. Contact Form 7: read
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/get-cf7-form', [
        'label'       => 'Get Contact Form 7 Form',
        'description' => 'Zonder form_id: lijst van alle Contact Form 7-formulieren. Met form_id: de formulier-markup, mailinstellingen (afzender, ontvanger, onderwerp), mail 2 en extra instellingen.',
        'category'    => 'content-management',
        'meta'        => $ro,
        'input_schema' => [
            'type'       => 'object',
            'properties' => [ 'form_id' => [ 'type' => 'integer' ] ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $admin,
        'execute_callback'    => function ( $input ) {
            if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
                return mma_result( false, 'Contact Form 7 is niet actief.' );
            }
            if ( empty( $input['form_id'] ) ) {
                $forms = array_map( function ( $f ) {
                    return [ 'id' => $f->id(), 'title' => $f->title(), 'shortcode' => $f->shortcode() ];
                }, WPCF7_ContactForm::find() );
                return mma_result( true, count( $forms ) . ' formulier(en).', [ 'forms' => $forms ] );
            }
            $form = WPCF7_ContactForm::get_instance( (int) $input['form_id'] );
            if ( ! $form ) {
                return mma_result( false, 'Formulier niet gevonden.' );
            }
            $mail  = (array) $form->prop( 'mail' );
            $mail2 = (array) $form->prop( 'mail_2' );
            $pick  = function ( $m ) {
                return [
                    'active'    => $m['active'] ?? null,
                    'sender'    => $m['sender'] ?? '',
                    'recipient' => $m['recipient'] ?? '',
                    'subject'   => $m['subject'] ?? '',
                ];
            };
            return mma_result( true, 'Gevonden.', [
                'id'                  => $form->id(),
                'title'               => $form->title(),
                'form'                => $form->prop( 'form' ),
                'mail'                => $pick( $mail ),
                'mail_2'              => $pick( $mail2 ),
                'additional_settings' => $form->prop( 'additional_settings' ),
            ] );
        },
    ] );

    // -------------------------------------------------------------------------
    // 24. Contact Form 7: update markup
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/update-cf7-form', [
        'label'       => 'Update Contact Form 7 Form',
        'description' => 'Vervang de formulier-markup van een Contact Form 7-formulier (bv. nette labels, id\'s voor label-koppeling). Maakt eerst een backup. Mailinstellingen blijven ongewijzigd.',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'form_id', 'form_markup' ],
            'properties' => [
                'form_id'     => [ 'type' => 'integer' ],
                'form_markup' => [ 'type' => 'string' ],
                'dry_run'     => [ 'type' => 'boolean', 'description' => 'true = alleen tonen. Standaard false.' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $admin,
        'execute_callback'    => function ( $input ) {
            if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
                return mma_result( false, 'Contact Form 7 is niet actief.' );
            }
            $form = WPCF7_ContactForm::get_instance( (int) $input['form_id'] );
            if ( ! $form ) {
                return mma_result( false, 'Formulier niet gevonden.' );
            }
            $markup = (string) $input['form_markup'];
            if ( '' === trim( $markup ) || false === strpos( $markup, '[submit' ) ) {
                return mma_result( false, 'Markup is leeg of bevat geen [submit]-knop; niet opgeslagen.' );
            }
            $previous = $form->prop( 'form' );
            if ( ! empty( $input['dry_run'] ) ) {
                return mma_result( true, 'Dry run: niets opgeslagen.', [ 'previous' => $previous, 'new' => $markup ] );
            }
            $backup = mma_backup( 'cf7', (int) $input['form_id'], $previous );
            $form->set_properties( [ 'form' => $markup ] );
            $form->save();
            return mma_result( true, 'Formulier opgeslagen. Test het formulier op de site.', [ 'backup_id' => $backup ] );
        },
    ] );

    // -------------------------------------------------------------------------
    // 25. llms.txt
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/manage-llms-txt', [
        'label'       => 'Manage llms.txt',
        'description' => 'Lees, schrijf of verwijder het bestand llms.txt in de webroot. Dit is het enige bestand dat deze plugin schrijft. Oude inhoud gaat eerst naar een backup. Let op: als een SEO-plugin (Yoast/AIOSEO) llms.txt zelf genereert, zet die functie dan uit, anders overschrijft hij dit bestand.',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'action' ],
            'properties' => [
                'action'  => [ 'type' => 'string', 'enum' => [ 'get', 'set', 'delete' ] ],
                'content' => [ 'type' => 'string', 'description' => 'Voor set: de nieuwe inhoud (Markdown).' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $admin,
        'execute_callback'    => function ( $input ) {
            $file   = ABSPATH . 'llms.txt';
            $exists = file_exists( $file );
            $old    = $exists ? (string) file_get_contents( $file ) : null; // phpcs:ignore
            if ( 'get' === $input['action'] ) {
                return mma_result( true, $exists ? 'Bestand bestaat.' : 'Bestand bestaat niet (kan wel dynamisch door een plugin geleverd worden).', [ 'exists' => $exists, 'content' => $old ] );
            }
            $backup = $exists ? mma_backup( 'llms', 'llms.txt', $old ) : null;
            if ( 'delete' === $input['action'] ) {
                $ok = $exists ? @unlink( $file ) : true; // phpcs:ignore
                return mma_result( $ok, $ok ? 'Verwijderd.' : 'Kon het bestand niet verwijderen.', [ 'backup_id' => $backup ] );
            }
            $content = (string) ( $input['content'] ?? '' );
            if ( '' === trim( $content ) ) {
                return mma_result( false, '"content" is leeg.' );
            }
            if ( strlen( $content ) > 100000 ) {
                return mma_result( false, 'Te groot (max 100 KB).' );
            }
            $ok = false !== @file_put_contents( $file, $content ); // phpcs:ignore
            return mma_result( $ok, $ok ? 'llms.txt geschreven.' : 'Kon llms.txt niet schrijven (rechten?).', [ 'backup_id' => $backup, 'bytes' => strlen( $content ) ] );
        },
    ] );

    // -------------------------------------------------------------------------
    // 26. Read an allowlisted option
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/get-option', [
        'label'       => 'Get Option (allowlist)',
        'description' => 'Lees een optie uit een vaste lijst: blogname, blogdescription, wpseo, wpseo_titles, wpseo_social of een LiteSpeed-instelling (litespeed.conf.*). Tip: my-site/inspect-theme-options met search "litespeed.conf" toont alle LiteSpeed-namen. Optioneel key voor één sleutel uit een array-optie.',
        'category'    => 'content-management',
        'meta'        => $ro,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'option' ],
            'properties' => [
                'option' => [ 'type' => 'string' ],
                'key'    => [ 'type' => 'string' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $admin,
        'execute_callback'    => function ( $input ) {
            $option = (string) $input['option'];
            if ( ! mma_option_allowed( $option ) ) {
                return mma_result( false, 'Optie staat niet op de toegestane lijst.' );
            }
            $value = get_option( $option, null );
            if ( ! empty( $input['key'] ) ) {
                $value = is_array( $value ) && array_key_exists( $input['key'], $value ) ? $value[ $input['key'] ] : null;
            }
            return mma_result( true, 'OK', [ 'option' => $option, 'key' => $input['key'] ?? null, 'value' => $value ] );
        },
    ] );

    // -------------------------------------------------------------------------
    // 27. Update an allowlisted option
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/update-option', [
        'label'       => 'Update Option (allowlist)',
        'description' => 'Wijzig een optie uit een vaste lijst: blogname (sitenaam, komt terug in alle titels via Yoast), blogdescription, wpseo, wpseo_titles, wpseo_social (bv. og_default_image) of litespeed.conf.* (bv. litespeed.conf.cache-browser_ttl). Met key wordt alleen die sleutel in een array-optie gezet. Geeft de vorige waarde terug en maakt een backup.',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'option', 'value' ],
            'properties' => [
                'option'  => [ 'type' => 'string' ],
                'key'     => [ 'type' => 'string', 'description' => 'Sleutel binnen een array-optie (bv. "og_default_image" in wpseo_social).' ],
                'value'   => $any,
                'dry_run' => [ 'type' => 'boolean' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $admin,
        'execute_callback'    => function ( $input ) {
            $option = (string) $input['option'];
            if ( ! mma_option_allowed( $option ) ) {
                return mma_result( false, 'Optie staat niet op de toegestane lijst.' );
            }
            $current = get_option( $option, null );
            $key     = $input['key'] ?? '';
            if ( '' !== $key ) {
                if ( null !== $current && ! is_array( $current ) ) {
                    return mma_result( false, 'Optie is geen array; laat key weg.' );
                }
                $previous     = is_array( $current ) && array_key_exists( $key, $current ) ? $current[ $key ] : null;
                $new          = is_array( $current ) ? $current : [];
                $new[ $key ]  = $input['value'];
            } else {
                $previous = $current;
                $new      = $input['value'];
            }
            if ( in_array( $option, [ 'blogname', 'blogdescription' ], true ) ) {
                if ( ! is_string( $new ) ) {
                    return mma_result( false, 'Waarde moet tekst zijn.' );
                }
                $new = sanitize_text_field( $new );
            }
            $extra = [ 'option' => $option, 'key' => $key ?: null, 'previous_value' => $previous ];
            if ( ! empty( $input['dry_run'] ) ) {
                return mma_result( true, 'Dry run: niets opgeslagen.', $extra + [ 'new_value' => '' !== $key ? $new[ $key ] : $new ] );
            }
            $extra['backup_id'] = mma_backup( 'option', $option, $current );
            update_option( $option, $new );
            return mma_result( true, 'Opgeslagen. Leeg de cache (my-site/purge-caches).', $extra );
        },
    ] );

    // -------------------------------------------------------------------------
    // 28. Upload media (base64 or https URL)
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/upload-media', [
        'label'       => 'Upload Media',
        'description' => 'Upload een afbeelding naar de mediabibliotheek, als base64 (data_base64) of vanaf een https-URL (source_url). Geeft attachment-id en URL terug. Gebruik daarna my-site/builder-search-replace om een oud afbeeldingspad in pagina\'s te vervangen door het nieuwe.',
        'category'    => 'content-management',
        'meta'        => [ 'mcp' => [ 'public' => true ], 'annotations' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ] ],
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'filename' ],
            'properties' => [
                'filename'    => [ 'type' => 'string', 'description' => 'Bestandsnaam incl. extensie, bv. "hero-safaritent.jpg".' ],
                'data_base64' => [ 'type' => 'string' ],
                'source_url'  => [ 'type' => 'string' ],
                'alt'         => [ 'type' => 'string' ],
                'title'       => [ 'type' => 'string' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => function () { return current_user_can( 'upload_files' ); },
        'execute_callback'    => function ( $input ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';

            $name = sanitize_file_name( (string) $input['filename'] );
            $type = wp_check_filetype( $name );
            if ( empty( $type['type'] ) || 0 !== strpos( $type['type'], 'image/' ) ) {
                return mma_result( false, 'Alleen afbeeldingen (jpg, png, webp, gif…).' );
            }
            if ( ! empty( $input['data_base64'] ) ) {
                $data = base64_decode( preg_replace( '~^data:[^,]+,~', '', (string) $input['data_base64'] ), true );
                if ( false === $data || '' === $data ) {
                    return mma_result( false, 'Ongeldige base64.' );
                }
                if ( strlen( $data ) > 15 * MB_IN_BYTES ) {
                    return mma_result( false, 'Te groot (max 15 MB).' );
                }
                $tmp = wp_tempnam( $name );
                file_put_contents( $tmp, $data ); // phpcs:ignore
            } elseif ( ! empty( $input['source_url'] ) && 0 === strpos( (string) $input['source_url'], 'https://' ) ) {
                $tmp = download_url( esc_url_raw( $input['source_url'] ), 60 );
                if ( is_wp_error( $tmp ) ) {
                    return mma_result( false, 'Download mislukt: ' . $tmp->get_error_message() );
                }
            } else {
                return mma_result( false, 'Geef data_base64 of een https source_url op.' );
            }
            $id = media_handle_sideload( [ 'name' => $name, 'tmp_name' => $tmp ], 0, $input['title'] ?? null );
            if ( is_wp_error( $id ) ) {
                @unlink( $tmp ); // phpcs:ignore
                return mma_result( false, $id->get_error_message() );
            }
            if ( ! empty( $input['alt'] ) ) {
                update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $input['alt'] ) );
            }
            $meta = wp_get_attachment_metadata( $id );
            return mma_result( true, 'Geüpload.', [
                'attachment_id' => $id,
                'url'           => wp_get_attachment_url( $id ),
                'relative_path' => 'wp-content/uploads/' . ( $meta['file'] ?? '' ),
                'width'         => $meta['width'] ?? null,
                'height'        => $meta['height'] ?? null,
                'bytes'         => filesize( get_attached_file( $id ) ),
            ] );
        },
    ] );

    // -------------------------------------------------------------------------
    // 29. Update alt text of a media item
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/update-media-alt', [
        'label'       => 'Update Media Alt Text',
        'description' => 'Zet de alt-tekst van een item in de mediabibliotheek. (Alt-teksten die in YOOtheme-elementen zelf staan, wijzig je met my-site/builder-search-replace.)',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'attachment_id', 'alt' ],
            'properties' => [
                'attachment_id' => [ 'type' => 'integer' ],
                'alt'           => [ 'type' => 'string' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => function () { return current_user_can( 'upload_files' ); },
        'execute_callback'    => function ( $input ) {
            $id = (int) $input['attachment_id'];
            if ( 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
                return mma_result( false, 'Geen bewerkbaar media-item.' );
            }
            $previous = get_post_meta( $id, '_wp_attachment_image_alt', true );
            update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $input['alt'] ) );
            return mma_result( true, 'Alt-tekst opgeslagen.', [ 'previous' => $previous ] );
        },
    ] );

    // -------------------------------------------------------------------------
    // 30. Purge caches
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/purge-caches', [
        'label'       => 'Purge Caches',
        'description' => 'Leeg de LiteSpeed-paginacache (als actief) en de WordPress object cache. Doe dit na elke wijziging, anders zien bezoekers nog de oude versie.',
        'category'    => 'content-management',
        'meta'        => [ 'mcp' => [ 'public' => true ], 'annotations' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => true ] ],
        'input_schema' => [
            'type'       => 'object',
            'properties' => [ 'note' => [ 'type' => 'string', 'description' => 'Optioneel, wordt niet gebruikt.' ] ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $editor,
        'execute_callback'    => function ( $input ) {
            $done = [];
            if ( has_action( 'litespeed_purge_all' ) || defined( 'LSCWP_V' ) ) {
                do_action( 'litespeed_purge_all' );
                $done[] = 'litespeed';
            }
            wp_cache_flush();
            $done[] = 'object-cache';
            return mma_result( true, 'Caches geleegd: ' . implode( ', ', $done ) . '.', [ 'purged' => $done ] );
        },
    ] );

    // -------------------------------------------------------------------------
    // 31. Backups: list + restore
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/list-backups', [
        'label'       => 'List Backups',
        'description' => 'Toon de laatste 20 backups die deze plugin maakte (theme config, opties, CF7, llms.txt), zonder de inhoud. Pagina-wijzigingen staan niet hier maar in de WordPress-revisies.',
        'category'    => 'content-management',
        'meta'        => $ro,
        'input_schema' => [
            'type'       => 'object',
            'properties' => [ 'note' => [ 'type' => 'string', 'description' => 'Optioneel, wordt niet gebruikt.' ] ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $admin,
        'execute_callback'    => function ( $input ) {
            $backups = get_option( 'mma_backups', [] );
            $list    = array_map( function ( $b ) {
                return [
                    'id'     => $b['id'],
                    'time'   => $b['time'],
                    'type'   => $b['type'],
                    'target' => $b['target'],
                    'bytes'  => strlen( maybe_serialize( $b['value'] ) ),
                ];
            }, is_array( $backups ) ? array_reverse( $backups ) : [] );
            return mma_result( true, count( $list ) . ' backup(s), nieuwste eerst.', [ 'backups' => $list ] );
        },
    ] );

    wp_register_ability( 'my-site/restore-backup', [
        'label'       => 'Restore Backup',
        'description' => 'Zet een backup terug (theme config, optie, CF7-formulier, llms.txt of eigen CSS). De huidige stand wordt eerst zelf als backup bewaard, dus terugzetten is ook weer terug te draaien.',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'backup_id' ],
            'properties' => [ 'backup_id' => [ 'type' => 'string' ] ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $admin,
        'execute_callback'    => function ( $input ) {
            $backups = get_option( 'mma_backups', [] );
            $entry   = null;
            foreach ( (array) $backups as $b ) {
                if ( $b['id'] === $input['backup_id'] ) {
                    $entry = $b;
                }
            }
            if ( ! $entry ) {
                return mma_result( false, 'Backup niet gevonden.' );
            }
            switch ( $entry['type'] ) {
                case 'theme_config':
                    $mods = get_option( $entry['target'] );
                    if ( ! is_array( $mods ) ) {
                        return mma_result( false, 'Theme mods niet gevonden.' );
                    }
                    $safety         = mma_backup( 'theme_config', $entry['target'], $mods['config'] ?? '' );
                    $mods['config'] = $entry['value'];
                    update_option( $entry['target'], $mods );
                    break;
                case 'option':
                    if ( ! mma_option_allowed( $entry['target'] ) ) {
                        return mma_result( false, 'Optie niet toegestaan.' );
                    }
                    $safety = mma_backup( 'option', $entry['target'], get_option( $entry['target'], null ) );
                    update_option( $entry['target'], $entry['value'] );
                    break;
                case 'cf7':
                    if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
                        return mma_result( false, 'Contact Form 7 is niet actief.' );
                    }
                    $form = WPCF7_ContactForm::get_instance( (int) $entry['target'] );
                    if ( ! $form ) {
                        return mma_result( false, 'Formulier niet gevonden.' );
                    }
                    $safety = mma_backup( 'cf7', (int) $entry['target'], $form->prop( 'form' ) );
                    $form->set_properties( [ 'form' => $entry['value'] ] );
                    $form->save();
                    break;
                case 'llms':
                    $file   = ABSPATH . 'llms.txt';
                    $safety = file_exists( $file ) ? mma_backup( 'llms', 'llms.txt', (string) file_get_contents( $file ) ) : null; // phpcs:ignore
                    file_put_contents( $file, $entry['value'] ); // phpcs:ignore
                    break;
                case 'css':
                    if ( ! function_exists( 'mma_custom_css' ) || ! is_array( $entry['value'] ) ) {
                        return mma_result( false, 'CSS-backup kan niet worden teruggezet.' );
                    }
                    $all    = mma_custom_css();
                    $safety = isset( $all[ $entry['target'] ] ) ? mma_backup( 'css', $entry['target'], $all[ $entry['target'] ] ) : null;
                    $all[ $entry['target'] ] = $entry['value'];
                    mma_save_custom_css( $all );
                    break;
                case 'menu':
                    if ( ! function_exists( 'mma_menu_restore' ) || ! is_array( $entry['value'] ) ) {
                        return mma_result( false, 'Menu-backup kan niet worden teruggezet.' );
                    }
                    $safety = mma_backup( 'menu', $entry['target'], mma_menu_snapshot( (int) $entry['target'] ) );
                    $done   = mma_menu_restore( $entry['value'] );
                    if ( is_wp_error( $done ) ) {
                        return mma_result( false, $done->get_error_message() );
                    }
                    break;
                default:
                    return mma_result( false, 'Onbekend backup-type.' );
            }
            return mma_result( true, 'Teruggezet. Leeg de cache (my-site/purge-caches).', [ 'restored' => $entry['id'], 'safety_backup_id' => $safety ] );
        },
    ] );
} );
