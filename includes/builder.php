<?php
/**
 * My MCP Abilities: builder extension (v1.5.0).
 *
 * Makes it possible to build with existing YOOtheme elements without guessing:
 *  - my-site/yootheme-element-schema   real field names, types and allowed values, read from the
 *                                      element.json files of YOOtheme (and plugins that add elements)
 *  - my-site/validate-yootheme-json    check a layout/node against that schema (unknown props, bad values)
 *  - my-site/yootheme-node             outline / get / replace / set_props / insert / remove / move / copy
 *                                      one node (section, row, column or element) by path, so a small change
 *                                      does not need the whole page JSON
 *  - my-site/find-yootheme-examples    how an element type is used on this site (real props, most used values)
 *  - my-site/preview-link              time-limited link that shows a draft without logging in
 *  - my-site/manage-custom-css         site-wide or per-page CSS (own classes), output in <head>
 *
 * Safety rules (same as maintenance.php):
 *  - Page edits go through wp_update_post, so WordPress keeps a revision.
 *  - CSS changes are backed up (type "css") and can be restored with my-site/restore-backup.
 *  - Preview links are stored hashed, expire (max 14 days), are never cached and send noindex.
 *  - No ability writes files.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// =============================================================================
// YOOtheme schema: find and read element.json files
// =============================================================================

/** Directories to scan for element.json files: [ root, label ]. */
function mma_yt_scan_roots() {
    $roots    = [];
    $template = get_template_directory();
    if ( is_dir( $template . '/packages' ) ) {
        $roots[] = [ $template . '/packages', 'theme' ];
    }
    $stylesheet = get_stylesheet_directory();
    if ( $stylesheet !== $template && is_dir( $stylesheet ) ) {
        $roots[] = [ $stylesheet, 'child-theme' ];
    }
    foreach ( (array) get_option( 'active_plugins', [] ) as $plugin ) {
        $dir = WP_PLUGIN_DIR . '/' . dirname( $plugin );
        if ( '.' !== dirname( $plugin ) && is_dir( $dir ) ) {
            $roots[] = [ $dir, 'plugin:' . dirname( $plugin ) ];
        }
    }
    return $roots;
}

/** Recursively find element.json files under $root (skips asset folders, max depth 8, max 40k entries). */
function mma_yt_find_element_files( $root ) {
    $skip  = [ 'node_modules', '.git', 'languages', 'assets', 'images', 'img', 'fonts', 'css', 'js', 'less', 'scss', 'tests', 'cache', 'dist' ];
    $found = [];
    try {
        $dir    = new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS );
        $filter = new RecursiveCallbackFilterIterator( $dir, function ( $current ) use ( $skip ) {
            if ( $current->isDir() ) {
                return ! in_array( strtolower( $current->getFilename() ), $skip, true );
            }
            return in_array( $current->getFilename(), [ 'element.json', 'element.php' ], true );
        } );
        $it = new RecursiveIteratorIterator( $filter );
        $it->setMaxDepth( 8 );
        $n = 0;
        foreach ( $it as $file ) {
            if ( ++$n > 40000 ) {
                break;
            }
            $found[] = $file->getPathname();
        }
    } catch ( Exception $e ) {
        return $found;
    }
    // YOOtheme 4: element.json (plus sometimes an element.php with only transforms). YOOtheme 5: element.php only.
    return array_values( array_filter( $found, function ( $f ) {
        return 'element.php' !== basename( $f ) || ! file_exists( dirname( $f ) . '/element.json' );
    } ) );
}

/**
 * Read an element/config definition: element.json / builder.json (YOOtheme 4) or element.php /
 * builder.php (YOOtheme 5, a plain "return [ ... ];" file). Returns an array or null.
 */
function mma_yt_load_definition( $file ) {
    if ( ! is_readable( $file ) ) {
        return null;
    }
    if ( '.json' === substr( $file, -5 ) ) {
        $data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore
        return is_array( $data ) ? $data : null;
    }
    $data = null;
    ob_start();
    try {
        $data = ( static function ( $__file ) {
            return include $__file;
        } )( $file );
    } catch ( Throwable $e ) {
        $data = null;
    }
    ob_end_clean();
    return is_array( $data ) ? $data : null;
}

/** The shared YOOtheme field definitions (${builder.xxx}). */
function mma_yt_shared_fields() {
    static $shared = null;
    if ( null !== $shared ) {
        return $shared;
    }
    $shared = [];
    foreach ( [ 'builder.json', 'builder.php' ] as $name ) {
        $decoded = mma_yt_load_definition( get_template_directory() . '/packages/builder/config/' . $name );
        if ( is_array( $decoded ) ) {
            $shared = $decoded;
            break;
        }
    }
    return $shared;
}

/** Resolve "${builder.xxx}" to its definition, or null. */
function mma_yt_resolve_ref( $value ) {
    if ( is_string( $value ) && preg_match( '~^\$\{builder\.([\w-]+)\}$~', $value, $m ) ) {
        $shared = mma_yt_shared_fields();
        return isset( $shared[ $m[1] ] ) ? $shared[ $m[1] ] : null;
    }
    return null;
}

/**
 * Flatten select options to a list of [ value, label ]. Returns null when the options are dynamic
 * (evaluated at runtime), so values cannot be validated.
 */
function mma_yt_option_pairs( $opts ) {
    if ( is_string( $opts ) ) {
        $ref = mma_yt_resolve_ref( $opts );
        return is_array( $ref ) ? mma_yt_option_pairs( $ref ) : null;
    }
    if ( ! is_array( $opts ) || isset( $opts['evaluate'] ) ) {
        return null;
    }
    $pairs = [];
    foreach ( $opts as $label => $val ) {
        if ( is_array( $val ) ) {
            if ( array_key_exists( 'value', $val ) ) {
                $pairs[] = [ 'value' => is_bool( $val['value'] ) ? ( $val['value'] ? '1' : '' ) : (string) $val['value'], 'label' => (string) ( $val['text'] ?? $val['label'] ?? '' ) ];
            } elseif ( isset( $val['options'] ) ) {
                $sub = mma_yt_option_pairs( $val['options'] );
                if ( null === $sub ) {
                    return null;
                }
                $pairs = array_merge( $pairs, $sub );
            } elseif ( isset( $val['label'] ) && is_string( $label ) ) {
                $pairs[] = [ 'value' => $label, 'label' => (string) $val['label'] ]; // select-img: value is the key
            } else {
                $sub = mma_yt_option_pairs( $val ); // option group: { "Group": { "Label": "value" } }
                if ( null === $sub ) {
                    return null;
                }
                $pairs = array_merge( $pairs, $sub );
            }
        } elseif ( is_scalar( $val ) ) {
            if ( is_string( $val ) && 0 === strpos( $val, '${' ) ) {
                return null;
            }
            $pairs[] = [ 'value' => is_bool( $val ) ? ( $val ? '1' : '' ) : (string) $val, 'label' => is_string( $label ) ? $label : '' ];
        }
    }
    return $pairs;
}

/** Normalise one field definition. $full adds label/description/conditions for display. */
function mma_yt_field_info( $def, $full = false, $shared_name = '' ) {
    $ref = mma_yt_resolve_ref( $def );
    if ( is_string( $def ) ) {
        if ( ! is_array( $ref ) ) {
            return [ 'type' => 'shared', 'ref' => $def ];
        }
        $shared_name = $def;
        $def         = $ref;
    }
    if ( ! is_array( $def ) ) {
        return [ 'type' => 'unknown' ];
    }
    $type = isset( $def['type'] ) ? (string) $def['type'] : 'text';
    $info = [ 'type' => $type ];
    if ( isset( $def['options'] ) && in_array( $type, [ 'select', 'select-img', 'radio' ], true ) ) {
        $pairs = mma_yt_option_pairs( $def['options'] );
        if ( null !== $pairs ) {
            $info['options'] = $pairs;
        } else {
            $info['options_dynamic'] = true;
        }
    }
    if ( $full ) {
        foreach ( [ 'label', 'text' ] as $k ) {
            if ( ! empty( $def[ $k ] ) && is_string( $def[ $k ] ) ) {
                $info[ $k ] = $def[ $k ];
            }
        }
        if ( ! empty( $def['description'] ) && is_string( $def['description'] ) ) {
            $info['description'] = mb_substr( wp_strip_all_tags( $def['description'] ), 0, 220 );
        }
        foreach ( [ 'enable', 'show' ] as $k ) {
            if ( ! empty( $def[ $k ] ) && is_string( $def[ $k ] ) ) {
                $info[ $k ] = $def[ $k ];
            }
        }
        if ( isset( $def['attrs']['true-value'] ) ) {
            $info['true_value'] = $def['attrs']['true-value'];
        }
        if ( $shared_name ) {
            $info['shared'] = $shared_name;
        }
    }
    return $info;
}

/**
 * Collect every field definition inside an element.json (fields, nested group fields, panels and
 * fieldset references). Result: name => info.
 */
function mma_yt_collect_fields( $node, &$out, $full = false, $depth = 0 ) {
    if ( ! is_array( $node ) || $depth > 12 ) {
        return;
    }
    foreach ( $node as $key => $value ) {
        if ( 'fields' === $key && is_array( $value ) ) {
            if ( array_is_list( $value ) ) {
                foreach ( $value as $item ) {
                    if ( is_string( $item ) ) {
                        if ( ! isset( $out[ $item ] ) ) {
                            $out[ $item ] = [ 'type' => 'ref' ];
                        }
                    } elseif ( is_array( $item ) ) {
                        if ( ! empty( $item['name'] ) && is_string( $item['name'] ) && ! isset( $out[ $item['name'] ] ) ) {
                            $out[ $item['name'] ] = mma_yt_field_info( $item, $full );
                        }
                        mma_yt_collect_fields( $item, $out, $full, $depth + 1 );
                    }
                }
            } else {
                foreach ( $value as $name => $def ) {
                    $out[ $name ] = mma_yt_field_info( $def, $full );
                    $resolved     = is_string( $def ) ? mma_yt_resolve_ref( $def ) : $def;
                    if ( is_array( $resolved ) && isset( $resolved['fields'] ) ) {
                        mma_yt_collect_fields( $resolved, $out, $full, $depth + 1 );
                    }
                }
            }
        } elseif ( is_array( $value ) && ! in_array( $key, [ 'defaults', 'placeholder', 'options', 'templates', 'attrs' ], true ) ) {
            mma_yt_collect_fields( $value, $out, $full, $depth + 1 );
        } elseif ( is_string( $value ) && 'fields' !== $key && ! in_array( $key, [ 'defaults', 'placeholder', 'options', 'templates', 'attrs' ], true ) ) {
            // e.g. "advanced": "${builder.advanced}" inside a fieldset: follow it for its field list.
            $ref = mma_yt_resolve_ref( $value );
            if ( is_array( $ref ) && isset( $ref['fields'] ) ) {
                mma_yt_collect_fields( $ref, $out, $full, $depth + 1 );
            }
        }
    }
}

/** Prop names read by an element's PHP templates ($props['x'], {@x}, {@!x}, {x}). */
function mma_yt_template_props( $dir ) {
    $files = array_merge( (array) glob( $dir . '/templates/*.php' ), (array) glob( $dir . '/*.php' ) );
    $names = [];
    foreach ( $files as $f ) {
        $src = (string) file_get_contents( $f ); // phpcs:ignore
        if ( preg_match_all( '~\$props\[\s*[\'"]([a-z][a-z0-9_]*)[\'"]\s*\]~', $src, $m ) ) {
            $names = array_merge( $names, $m[1] );
        }
        if ( preg_match_all( '~\{@?!?([a-z][a-z0-9_]*)\}~', $src, $m ) ) {
            $names = array_merge( $names, $m[1] );
        }
        if ( preg_match_all( '~\{@!?([a-z][a-z0-9_]*)[\s:}]~', $src, $m ) ) {
            $names = array_merge( $names, $m[1] );
        }
    }
    return array_unique( $names );
}

/** Version string used in cache keys and for layout version stamps. */
function mma_yt_theme_version() {
    $theme = wp_get_theme( get_template() );
    return $theme->exists() ? (string) $theme->get( 'Version' ) : '';
}

/**
 * Index of all elements: name => [ file, source, title, group, container, defaults(keys), fields(name => [type, options values]) ].
 * Cached for a day per theme version + active plugins.
 */
function mma_yt_schema_index( $refresh = false ) {
    $key = 'mma_yt_schema_' . md5( get_template() . '|' . mma_yt_theme_version() . '|' . get_stylesheet() . '|' . implode( ',', (array) get_option( 'active_plugins', [] ) ) . '|5' );
    if ( ! $refresh ) {
        $cached = get_transient( $key );
        if ( is_array( $cached ) ) {
            return $cached;
        }
    }
    $index = [];
    foreach ( mma_yt_scan_roots() as [ $root, $label ] ) {
        foreach ( mma_yt_find_element_files( $root ) as $file ) {
            $json = mma_yt_load_definition( $file );
            if ( ! is_array( $json ) || empty( $json['name'] ) || ! is_string( $json['name'] ) ) {
                continue;
            }
            $name = $json['name'];
            if ( isset( $index[ $name ] ) && 'theme' === $index[ $name ]['source'] && 'theme' !== $label ) {
                continue; // theme definition wins over a plugin copy with the same name
            }
            $fields = [];
            mma_yt_collect_fields( $json, $fields, false );
            $compact = [];
            foreach ( $fields as $fname => $info ) {
                // select-img (e.g. row layout) also accepts custom values, so only validate plain selects.
                $validate          = isset( $info['options'] ) && 'select-img' !== $info['type'];
                $compact[ $fname ] = [
                    't' => $info['type'],
                    'o' => $validate ? array_values( array_unique( array_column( $info['options'], 'value' ) ) ) : null,
                ];
            }
            // Props that the templates read but the editor sets elsewhere (e.g. column width_medium).
            foreach ( mma_yt_template_props( dirname( $file ) ) as $tprop ) {
                if ( ! isset( $compact[ $tprop ] ) ) {
                    $compact[ $tprop ] = [ 't' => 'template', 'o' => null ];
                }
            }
            $index[ $name ] = [
                'file'      => str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( $file ) ),
                'source'    => $label,
                'title'     => (string) ( $json['title'] ?? $name ),
                'group'     => (string) ( $json['group'] ?? '' ),
                'container' => ! empty( $json['container'] ),
                'element'   => ! empty( $json['element'] ),
                'item'      => isset( $json['fields']['content']['item'] ) && is_string( $json['fields']['content']['item'] ) ? $json['fields']['content']['item'] : '',
                'defaults'  => isset( $json['defaults'] ) && is_array( $json['defaults'] ) ? $json['defaults'] : [],
                'fields'    => $compact,
            ];
        }
    }
    ksort( $index );
    set_transient( $key, $index, DAY_IN_SECONDS );
    return $index;
}

/** Full, readable schema of one element (re-reads its element.json). */
function mma_yt_element_schema( $name ) {
    $index = mma_yt_schema_index();
    if ( ! isset( $index[ $name ] ) ) {
        return new WP_Error( 'unknown_element', 'Onbekend element "' . $name . '". Roep de ability zonder "element" aan voor de lijst.' );
    }
    $entry = $index[ $name ];
    $json  = mma_yt_load_definition( ABSPATH . $entry['file'] );
    $fields = [];
    mma_yt_collect_fields( $json, $fields, true );
    foreach ( $fields as $fname => &$info ) {
        if ( array_key_exists( $fname, $entry['defaults'] ) ) {
            $info['default'] = $entry['defaults'][ $fname ];
        }
    }
    unset( $info );
    // Order like the editor: fieldset order first, the rest after.
    return [
        'element'   => $name,
        'title'     => $entry['title'],
        'group'     => $entry['group'],
        'source'    => $entry['source'],
        'file'      => $entry['file'],
        'container' => $entry['container'],
        'item'      => $entry['item'],
        'defaults'  => $entry['defaults'],
        'fields'    => $fields,
    ];
}

// =============================================================================
// Validation
// =============================================================================

/** Props that every node may carry (advanced tab, dynamic content). */
function mma_yt_common_props() {
    return [ 'name', 'status', 'source', 'id', 'class', 'attributes', 'css', 'transform' ];
}

/**
 * Run YOOtheme's own load transforms (including its version migrations) over a copy
 * of $node, so a layout saved by an older YOOtheme is checked the way the current one
 * reads it (e.g. YOOtheme 5 turns "margin" into "margin_top"/"margin_bottom").
 * Outside the render context these transforms do not add or remove children, so
 * node paths stay the same. Returns the migrated node, or null when not needed or
 * not possible.
 */
function mma_yt_migrate_node( $node, $layout_version ) {
    $theme_version = mma_yt_theme_version();
    if ( ! $theme_version || ! $layout_version || version_compare( (string) $layout_version, $theme_version, '>=' ) ) {
        return null;
    }
    if ( ! function_exists( 'YOOtheme\\app' ) || ! class_exists( 'YOOtheme\\Builder' ) ) {
        return null;
    }
    try {
        $builder = \YOOtheme\app( \YOOtheme\Builder::class );
        $loaded  = $builder->load( wp_json_encode( $node ), [ 'version' => (string) $layout_version ] );
    } catch ( Throwable $e ) {
        return null;
    }
    if ( ! is_object( $loaded ) ) {
        return null;
    }
    $out = json_decode( (string) wp_json_encode( $loaded ), true );
    return is_array( $out ) ? $out : null;
}

/**
 * Validate a node tree against the schema. Returns a list of warnings (max $limit).
 * $base_path is the path of $node inside the page ("" for a whole layout).
 * $layout_version is the version of the layout $node belongs to; a whole layout
 * carries its own. When it is older than the theme, the tree is first migrated by
 * YOOtheme itself, so old-style props it converts are not reported as unknown.
 */
function mma_yt_validate_tree( $node, $base_path = '', $limit = 60, $layout_version = null ) {
    $index    = mma_yt_schema_index();
    $warnings = [];
    $seen     = [];
    if ( empty( $index ) ) {
        return [ [ 'path' => '', 'issue' => 'no_schema', 'message' => 'Geen YOOtheme element.json-bestanden gevonden; niets gecontroleerd.' ] ];
    }
    $theme_version = mma_yt_theme_version();
    if ( isset( $node['type'] ) && 'layout' === $node['type'] ) {
        $layout_version = $node['version'] ?? '';
        if ( empty( $node['version'] ) ) {
            $warnings[] = [ 'path' => '', 'issue' => 'no_version', 'message' => 'Layout heeft geen "version". Zet "version": "' . $theme_version . '" zodat YOOtheme geen oude migraties op nieuwe props loslaat.' ];
        }
    }
    if ( $layout_version && $theme_version && version_compare( (string) $layout_version, $theme_version, '<' ) ) {
        $migrated = mma_yt_migrate_node( $node, $layout_version );
        if ( null !== $migrated ) {
            // Props that the current YOOtheme knows, but that its migration changes or drops:
            // a value written in the new format on an old layout would be lost.
            $diff = function ( $a, $b, $path ) use ( &$diff, &$warnings, $index ) {
                $type = (string) ( $a['type'] ?? '' );
                if ( isset( $index[ $type ] ) ) {
                    foreach ( (array) ( $a['props'] ?? [] ) as $prop => $value ) {
                        if ( ! isset( $index[ $type ]['fields'][ $prop ] ) ) {
                            continue;
                        }
                        $new = $b['props'][ $prop ] ?? null;
                        if ( wp_json_encode( $new ) !== wp_json_encode( $value ) ) {
                            $warnings[] = [ 'path' => $path, 'type' => $type, 'prop' => $prop, 'issue' => 'changed_by_migration', 'message' => 'YOOtheme zet ' . $type . '.' . $prop . ' bij het laden om van ' . wp_json_encode( $value ) . ' naar ' . wp_json_encode( $new ) . '.' ];
                        }
                    }
                }
                foreach ( (array) ( $a['children'] ?? [] ) as $i => $child ) {
                    if ( isset( $b['children'][ $i ] ) ) {
                        $diff( $child, $b['children'][ $i ], '' === $path ? (string) $i : $path . '.' . $i );
                    }
                }
            };
            $diff( $node, $migrated, $base_path );
            $node       = $migrated;
            $warnings[] = [ 'path' => $base_path, 'issue' => 'old_version', 'message' => 'Layout-versie ' . $layout_version . ' is ouder dan YOOtheme ' . $theme_version . '. Gecontroleerd zoals YOOtheme de pagina na omzetting leest; oude props die YOOtheme zelf omzet zijn geen fout. Opslaan in de YOOtheme-builder zet de pagina definitief om.' ];
        } else {
            $warnings[] = [ 'path' => $base_path, 'issue' => 'old_version', 'message' => 'Layout-versie ' . $layout_version . ' is ouder dan YOOtheme ' . $theme_version . ' en kon niet worden omgezet; "unknown_prop" kan hier ook een oude prop zijn die YOOtheme bij het laden omzet.' ];
        }
    }
    $common = mma_yt_common_props();

    $walk = function ( $n, $path ) use ( &$walk, &$warnings, &$seen, $index, $common, $limit ) {
        if ( count( $warnings ) >= $limit || ! is_array( $n ) ) {
            return;
        }
        $type = isset( $n['type'] ) ? (string) $n['type'] : '';
        if ( '' === $type ) {
            $warnings[] = [ 'path' => $path, 'issue' => 'no_type', 'message' => 'Node zonder "type".' ];
        } elseif ( 'layout' !== $type && ! isset( $index[ $type ] ) ) {
            if ( empty( $seen[ 'type:' . $type ] ) ) {
                $seen[ 'type:' . $type ] = true;
                $warnings[] = [ 'path' => $path, 'issue' => 'unknown_element', 'message' => 'Onbekend elementtype "' . $type . '".' ];
            }
        } elseif ( 'layout' !== $type ) {
            $schema = $index[ $type ];
            foreach ( (array) ( $n['props'] ?? [] ) as $prop => $value ) {
                if ( count( $warnings ) >= $limit ) {
                    return;
                }
                $field = $schema['fields'][ $prop ] ?? null;
                if ( null === $field ) {
                    if ( ! in_array( $prop, $common, true ) && ! array_key_exists( $prop, $schema['defaults'] ) ) {
                        $warnings[] = [ 'path' => $path, 'type' => $type, 'prop' => $prop, 'issue' => 'unknown_prop', 'message' => 'YOOtheme kent "' . $prop . '" niet voor ' . $type . '; wordt genegeerd.' ];
                    }
                    continue;
                }
                if ( is_array( $field['o'] ) && is_scalar( $value ) && '' !== (string) $value ) {
                    $v = is_bool( $value ) ? ( $value ? '1' : '' ) : (string) $value;
                    if ( ! in_array( $v, $field['o'], true ) ) {
                        $warnings[] = [
                            'path'    => $path,
                            'type'    => $type,
                            'prop'    => $prop,
                            'issue'   => 'bad_value',
                            'message' => 'Waarde "' . $v . '" bestaat niet voor ' . $type . '.' . $prop . '.',
                            'allowed' => array_slice( $field['o'], 0, 30 ),
                        ];
                    }
                }
            }
        }
        foreach ( (array) ( $n['children'] ?? [] ) as $i => $child ) {
            $walk( $child, '' === $path ? (string) $i : $path . '.' . $i );
        }
    };
    $walk( $node, $base_path );
    return $warnings;
}

// =============================================================================
// Node paths ("3.0.1" = section 3 > row 0 > column 1)
// =============================================================================

function mma_yt_parse_path( $path ) {
    $path = trim( (string) $path, " .\t" );
    if ( '' === $path ) {
        return [];
    }
    if ( ! preg_match( '~^\d+(\.\d+)*$~', $path ) ) {
        return new WP_Error( 'bad_path', 'Pad moet cijfers met punten zijn, bv. "3" of "3.0.1".' );
    }
    return array_map( 'intval', explode( '.', $path ) );
}

/** Reference to the node at $segs inside $tree (root = layout). Returns null if missing. */
function &mma_yt_node_ref( &$tree, $segs ) {
    $null = null;
    $ref  = &$tree;
    foreach ( $segs as $i ) {
        if ( ! isset( $ref['children'][ $i ] ) || ! is_array( $ref['children'][ $i ] ) ) {
            return $null;
        }
        $ref = &$ref['children'][ $i ];
    }
    return $ref;
}

/** Short text preview of a node (first content/title found). */
function mma_yt_preview( $node ) {
    foreach ( [ 'content', 'title' ] as $k ) {
        if ( ! empty( $node['props'][ $k ] ) && is_string( $node['props'][ $k ] ) ) {
            $text = trim( preg_replace( '~\s+~', ' ', wp_strip_all_tags( $node['props'][ $k ] ) ) );
            if ( '' !== $text ) {
                return mb_substr( $text, 0, 70 );
            }
        }
    }
    if ( ! empty( $node['props']['image'] ) && is_string( $node['props']['image'] ) ) {
        return '[img] ' . basename( $node['props']['image'] );
    }
    return '';
}

function mma_yt_outline( $node, $path, $depth, $max_depth, &$lines ) {
    foreach ( (array) ( $node['children'] ?? [] ) as $i => $child ) {
        $p    = '' === $path ? (string) $i : $path . '.' . $i;
        $line = [ 'path' => $p, 'type' => $child['type'] ?? '' ];
        if ( ! empty( $child['name'] ) ) {
            $line['name'] = $child['name'];
        }
        if ( ! empty( $child['props']['status'] ) ) {
            $line['status'] = $child['props']['status'];
        }
        $preview = mma_yt_preview( $child );
        if ( '' !== $preview ) {
            $line['preview'] = $preview;
        }
        if ( ! empty( $child['children'] ) ) {
            $line['children'] = count( $child['children'] );
        }
        $lines[] = $line;
        if ( $depth + 1 < $max_depth ) {
            mma_yt_outline( $child, $p, $depth + 1, $max_depth, $lines );
        }
    }
}

/** Load a builder page: [ post, tree ] or WP_Error. */
function mma_yt_load_page( $post_id ) {
    $post = get_post( (int) $post_id );
    if ( ! $post ) {
        return new WP_Error( 'not_found', 'Post ' . (int) $post_id . ' niet gevonden.' );
    }
    $tree = ng_extract_builder_json( $post );
    if ( is_wp_error( $tree ) ) {
        return $tree;
    }
    return [ $post, $tree ];
}

/** Truncate long strings in a props array (for compact output). */
function mma_yt_trim_props( $props, $max = 220 ) {
    $out = [];
    foreach ( (array) $props as $k => $v ) {
        if ( is_string( $v ) && mb_strlen( $v ) > $max ) {
            $v = mb_substr( $v, 0, $max ) . '… (' . mb_strlen( $v ) . ' tekens)';
        }
        $out[ $k ] = $v;
    }
    return $out;
}

// =============================================================================
// Runtime: preview links for drafts
// =============================================================================

function mma_preview_tokens() {
    $tokens = get_option( 'mma_preview_tokens', [] );
    return is_array( $tokens ) ? $tokens : [];
}

function mma_save_preview_tokens( $tokens ) {
    $now    = time();
    $tokens = array_filter( $tokens, function ( $t ) use ( $now ) {
        return (int) $t['expires'] > $now;
    } );
    if ( false === get_option( 'mma_preview_tokens', false ) ) {
        add_option( 'mma_preview_tokens', $tokens, '', false );
    } else {
        update_option( 'mma_preview_tokens', $tokens, false );
    }
}

/** Post ID for a valid, unexpired token, else 0. */
function mma_preview_token_post( $token ) {
    $token = (string) $token;
    if ( ! preg_match( '~^[a-f0-9]{32}$~', $token ) ) {
        return 0;
    }
    $tokens = mma_preview_tokens();
    $hash   = hash( 'sha256', $token );
    if ( empty( $tokens[ $hash ] ) || (int) $tokens[ $hash ]['expires'] < time() ) {
        return 0;
    }
    return (int) $tokens[ $hash ]['post_id'];
}

function mma_preview_base_url( $post ) {
    if ( 'page' === $post->post_type ) {
        return add_query_arg( 'page_id', $post->ID, home_url( '/' ) );
    }
    if ( 'post' === $post->post_type ) {
        return add_query_arg( 'p', $post->ID, home_url( '/' ) );
    }
    return add_query_arg( [ 'p' => $post->ID, 'post_type' => $post->post_type ], home_url( '/' ) );
}

$GLOBALS['mma_preview_post_id'] = 0;

add_filter( 'query_vars', function ( $vars ) {
    $vars[] = 'mma_preview';
    return $vars;
} );

add_action( 'pre_get_posts', function ( $query ) {
    if ( is_admin() || ! $query->is_main_query() ) {
        return;
    }
    $token = $query->get( 'mma_preview' );
    if ( ! $token ) {
        return;
    }
    $post_id = mma_preview_token_post( $token );
    if ( ! $post_id ) {
        return;
    }
    $GLOBALS['mma_preview_post_id'] = $post_id;

    // Never cache, never index.
    if ( ! defined( 'DONOTCACHEPAGE' ) ) {
        define( 'DONOTCACHEPAGE', true );
    }
    do_action( 'litespeed_control_set_nocache', 'my-mcp-abilities preview link' );
    if ( ! headers_sent() ) {
        nocache_headers();
        header( 'X-Robots-Tag: noindex, nofollow' );
    }
    add_filter( 'wp_robots', 'wp_robots_no_robots' );
    remove_action( 'template_redirect', 'redirect_canonical' );

    add_filter( 'posts_results', 'mma_preview_posts_results', 10, 2 );
} );

/** Show the draft: mark it as published for this one request only (nothing is saved). */
function mma_preview_posts_results( $posts, $query ) {
    if ( ! $query->is_main_query() ) {
        return $posts;
    }
    remove_filter( 'posts_results', 'mma_preview_posts_results', 10 );
    if ( 1 === count( $posts ) && (int) $posts[0]->ID === (int) $GLOBALS['mma_preview_post_id']
        && in_array( $posts[0]->post_status, [ 'draft', 'pending', 'future', 'private' ], true ) ) {
        $posts[0]->post_status = 'publish';
    }
    return $posts;
}

// =============================================================================
// Runtime: custom CSS
// =============================================================================

function mma_custom_css() {
    $css = get_option( 'mma_custom_css', [] );
    return is_array( $css ) ? $css : [];
}

function mma_save_custom_css( $all ) {
    if ( false === get_option( 'mma_custom_css', false ) ) {
        add_option( 'mma_custom_css', $all, '', false );
    } else {
        update_option( 'mma_custom_css', $all, false );
    }
}

function mma_validate_css( $css ) {
    if ( strlen( $css ) > 200000 ) {
        return new WP_Error( 'too_long', 'CSS is groter dan 200 kB.' );
    }
    foreach ( [ '~</\s*style~i' => '</style', '~<\s*script~i' => '<script', '~@import~i' => '@import', '~expression\s*\(~i' => 'expression(', '~javascript\s*:~i' => 'javascript:', '~behavior\s*:~i' => 'behavior:' ] as $re => $label ) {
        if ( preg_match( $re, $css ) ) {
            return new WP_Error( 'not_allowed', '"' . $label . '" is niet toegestaan in CSS.' );
        }
    }
    $stripped = preg_replace( [ '~/\*.*?\*/~s', '~"(?:[^"\\\\]|\\\\.)*"~s', "~'(?:[^'\\\\]|\\\\.)*'~s" ], '', $css );
    if ( substr_count( $stripped, '{' ) !== substr_count( $stripped, '}' ) ) {
        return new WP_Error( 'unbalanced', 'Aantal { en } klopt niet; controleer de CSS.' );
    }
    return true;
}

add_action( 'wp_head', function () {
    foreach ( mma_custom_css() as $item ) {
        if ( empty( $item['css'] ) || ! mma_snippet_applies( $item ) ) {
            continue;
        }
        echo "\n<style id=\"mma-css-" . esc_attr( $item['id'] ) . "\">\n" . $item['css'] . "\n</style>\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- validated on save, admin-only input.
    }
}, 99 );

// =============================================================================
// Abilities
// =============================================================================

add_action( 'wp_abilities_api_init', function () {

    $out    = [ 'type' => 'object' ];
    $ro     = [ 'mcp' => [ 'public' => true ], 'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ] ];
    $rw     = [ 'mcp' => [ 'public' => true ], 'annotations' => [ 'readonly' => false, 'destructive' => true, 'idempotent' => false ] ];
    $editor = function () { return current_user_can( 'edit_pages' ); };
    $admin  = function () { return current_user_can( 'manage_options' ); };

    // -------------------------------------------------------------------------
    // 32. Element schema
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/yootheme-element-schema', [
        'label'       => 'YOOtheme Element Schema',
        'description' => 'Echte veldnamen, types, standaardwaarden en toegestane waarden van YOOtheme-elementen, gelezen uit de element.json-bestanden van het thema (en plugins die elementen toevoegen, zoals fs_grid). Zonder "element": lijst van alle elementen. Met "element" (bv. "grid", "section", "panel"): alle velden met label, type, opties (value + label), default en voorwaarden (enable/show). Gebruik dit vóór je builder-JSON schrijft, in plaats van props te raden.',
        'category'    => 'content-management',
        'meta'        => $ro,
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'element' => [ 'type' => 'string', 'description' => 'Elementtype, bv. "grid". Weglaten = lijst.' ],
                'fields'  => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Optioneel: alleen deze velden teruggeven.' ],
                'search'  => [ 'type' => 'string', 'description' => 'Optioneel: alleen velden waarvan naam, label of beschrijving dit bevat (bv. "gap", "animation").' ],
                'refresh' => [ 'type' => 'boolean', 'description' => 'Cache opnieuw opbouwen (na een thema- of plugin-update).' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $editor,
        'execute_callback'    => function ( $input ) {
            $index = mma_yt_schema_index( ! empty( $input['refresh'] ) );
            if ( empty( $input['element'] ) ) {
                $list = [];
                foreach ( $index as $name => $e ) {
                    $list[] = [
                        'element'   => $name,
                        'title'     => $e['title'],
                        'group'     => $e['group'],
                        'source'    => $e['source'],
                        'item'      => $e['item'],
                        'container' => $e['container'],
                        'fields'    => count( $e['fields'] ),
                    ];
                }
                return mma_result( true, count( $list ) . ' elementen (YOOtheme ' . mma_yt_theme_version() . ').', [ 'yootheme_version' => mma_yt_theme_version(), 'elements' => $list ] );
            }
            $schema = mma_yt_element_schema( (string) $input['element'] );
            if ( is_wp_error( $schema ) ) {
                return mma_result( false, $schema->get_error_message() );
            }
            if ( ! empty( $input['fields'] ) && is_array( $input['fields'] ) ) {
                $schema['fields'] = array_intersect_key( $schema['fields'], array_flip( $input['fields'] ) );
            }
            if ( ! empty( $input['search'] ) ) {
                $needle           = strtolower( (string) $input['search'] );
                $schema['fields'] = array_filter( $schema['fields'], function ( $info, $name ) use ( $needle ) {
                    $hay = strtolower( $name . ' ' . ( $info['label'] ?? '' ) . ' ' . ( $info['text'] ?? '' ) . ' ' . ( $info['description'] ?? '' ) );
                    return false !== strpos( $hay, $needle );
                }, ARRAY_FILTER_USE_BOTH );
            }
            return mma_result( true, count( $schema['fields'] ) . ' velden voor ' . $schema['element'] . '.', $schema );
        },
    ] );

    // -------------------------------------------------------------------------
    // 33. Validate builder JSON
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/validate-yootheme-json', [
        'label'       => 'Validate YOOtheme JSON',
        'description' => 'Controleer builder-JSON tegen het echte YOOtheme-schema: onbekende elementtypes, props die YOOtheme niet kent (die worden stil genegeerd) en select-waarden die niet bestaan (met de toegestane waarden). Geef "post_id" (controleert de opgeslagen pagina, optioneel alleen "path") of "json" (een layout, sectie of element). Slaat niets op.',
        'category'    => 'content-management',
        'meta'        => $ro,
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'post_id' => [ 'type' => 'integer' ],
                'path'    => [ 'type' => 'string', 'description' => 'Optioneel: alleen deze node, bv. "3" of "3.0.1".' ],
                'json'    => [ 'type' => 'object', 'description' => 'Te controleren node (layout, section of element).' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $editor,
        'execute_callback'    => function ( $input ) {
            if ( ! empty( $input['json'] ) && is_array( $input['json'] ) ) {
                $warnings = mma_yt_validate_tree( $input['json'] );
            } elseif ( ! empty( $input['post_id'] ) ) {
                $loaded = mma_yt_load_page( $input['post_id'] );
                if ( is_wp_error( $loaded ) ) {
                    return mma_result( false, $loaded->get_error_message() );
                }
                $tree = $loaded[1];
                $segs = mma_yt_parse_path( $input['path'] ?? '' );
                if ( is_wp_error( $segs ) ) {
                    return mma_result( false, $segs->get_error_message() );
                }
                $node = &mma_yt_node_ref( $tree, $segs );
                if ( null === $node ) {
                    return mma_result( false, 'Geen node op pad "' . ( $input['path'] ?? '' ) . '".' );
                }
                $warnings = mma_yt_validate_tree( $node, implode( '.', $segs ), 60, $tree['version'] ?? '' );
            } else {
                return mma_result( false, 'Geef "post_id" of "json".' );
            }
            return mma_result( true, empty( $warnings ) ? 'Geen problemen gevonden.' : count( $warnings ) . ' waarschuwing(en).', [ 'warnings' => $warnings ] );
        },
    ] );

    // -------------------------------------------------------------------------
    // 34. Work on one node by path
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/yootheme-node', [
        'label'       => 'YOOtheme Node',
        'description' => 'Werk met één onderdeel van een builder-pagina via een pad ("3" = sectie 3, "3.0.1" = sectie 3 > rij 0 > kolom 1, enz.), zodat een kleine wijziging niet de hele pagina-JSON nodig heeft. action: outline {post_id, path?, depth?} = boomoverzicht met paden; get {post_id, path} = de JSON van die node; set_props {post_id, path, props} = props samenvoegen (null verwijdert een prop); replace {post_id, path, node}; insert {post_id, path (ouder, "" = pagina), position?, node}; remove {post_id, path}; move {post_id, path, position} (binnen dezelfde ouder); copy {source_post_id, source_path, post_id, path (ouder), position?} = node van een andere pagina kopiëren (bv. een sectie van de homepage). Schrijfacties slaan op via wp_update_post (revisie) en geven schema-waarschuwingen terug. dry_run=true toont alleen de waarschuwingen.',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'action', 'post_id' ],
            'properties' => [
                'action'         => [ 'type' => 'string', 'enum' => [ 'outline', 'get', 'set_props', 'replace', 'insert', 'remove', 'move', 'copy' ] ],
                'post_id'        => [ 'type' => 'integer' ],
                'path'           => [ 'type' => 'string' ],
                'depth'          => [ 'type' => 'integer', 'description' => 'outline: hoe diep (standaard 4 = sectie > rij > kolom > element).' ],
                'props'          => [ 'type' => 'object' ],
                'node'           => [ 'type' => 'object' ],
                'position'       => [ 'type' => 'integer' ],
                'source_post_id' => [ 'type' => 'integer' ],
                'source_path'    => [ 'type' => 'string' ],
                'dry_run'        => [ 'type' => 'boolean' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => function ( $input ) {
            $post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
            $ok      = $post_id ? current_user_can( 'edit_post', $post_id ) : current_user_can( 'edit_pages' );
            if ( $ok && 'copy' === ( $input['action'] ?? '' ) ) {
                $source = (int) ( $input['source_post_id'] ?? 0 );
                $ok     = $source && current_user_can( 'edit_post', $source );
            }
            return $ok;
        },
        'execute_callback'    => function ( $input ) {
            foreach ( [ 'props', 'node' ] as $key ) {
                if ( isset( $input[ $key ] ) ) {
                    $input[ $key ] = mma_sanitize_builder_value( $input[ $key ] );
                }
            }
            $action = (string) $input['action'];
            $loaded = mma_yt_load_page( $input['post_id'] );
            if ( is_wp_error( $loaded ) ) {
                return mma_result( false, $loaded->get_error_message() );
            }
            [ $post, $tree ] = $loaded;
            $segs = mma_yt_parse_path( $input['path'] ?? '' );
            if ( is_wp_error( $segs ) ) {
                return mma_result( false, $segs->get_error_message() );
            }

            if ( 'outline' === $action ) {
                $node = &mma_yt_node_ref( $tree, $segs );
                if ( null === $node ) {
                    return mma_result( false, 'Geen node op dit pad.' );
                }
                $lines = [];
                mma_yt_outline( $node, implode( '.', $segs ), 0, max( 1, min( 8, (int) ( $input['depth'] ?? 4 ) ) ), $lines );
                return mma_result( true, count( $lines ) . ' nodes.', [ 'post_title' => $post->post_title, 'status' => $post->post_status, 'version' => $tree['version'] ?? '', 'outline' => $lines ] );
            }

            if ( 'get' === $action ) {
                if ( empty( $segs ) ) {
                    return mma_result( false, 'Geef een pad; gebruik outline voor het overzicht.' );
                }
                $node = &mma_yt_node_ref( $tree, $segs );
                if ( null === $node ) {
                    return mma_result( false, 'Geen node op dit pad.' );
                }
                return mma_result( true, 'Node ' . implode( '.', $segs ) . ' (' . ( $node['type'] ?? '?' ) . ').', [ 'node' => $node ] );
            }

            $changed_path = implode( '.', $segs );
            $changed_node = null;

            switch ( $action ) {
                case 'set_props':
                case 'replace':
                case 'remove':
                case 'move':
                    if ( empty( $segs ) ) {
                        return mma_result( false, 'Deze actie heeft een pad naar een node nodig.' );
                    }
                    $parent_segs = array_slice( $segs, 0, -1 );
                    $idx         = end( $segs );
                    $parent      = &mma_yt_node_ref( $tree, $parent_segs );
                    if ( null === $parent || ! isset( $parent['children'][ $idx ] ) ) {
                        return mma_result( false, 'Geen node op dit pad.' );
                    }
                    if ( 'set_props' === $action ) {
                        if ( empty( $input['props'] ) || ! is_array( $input['props'] ) ) {
                            return mma_result( false, '"props" ontbreekt.' );
                        }
                        $props = isset( $parent['children'][ $idx ]['props'] ) && is_array( $parent['children'][ $idx ]['props'] ) ? $parent['children'][ $idx ]['props'] : [];
                        foreach ( $input['props'] as $k => $v ) {
                            if ( null === $v ) {
                                unset( $props[ $k ] );
                            } else {
                                $props[ $k ] = $v;
                            }
                        }
                        $parent['children'][ $idx ]['props'] = $props;
                        $changed_node = $parent['children'][ $idx ];
                    } elseif ( 'replace' === $action ) {
                        if ( empty( $input['node']['type'] ) ) {
                            return mma_result( false, '"node" met een "type" ontbreekt.' );
                        }
                        $parent['children'][ $idx ] = $input['node'];
                        $changed_node = $input['node'];
                    } elseif ( 'remove' === $action ) {
                        array_splice( $parent['children'], $idx, 1 );
                    } else {
                        if ( ! isset( $input['position'] ) ) {
                            return mma_result( false, '"position" ontbreekt.' );
                        }
                        $item = array_splice( $parent['children'], $idx, 1 );
                        $to   = max( 0, min( count( $parent['children'] ), (int) $input['position'] ) );
                        array_splice( $parent['children'], $to, 0, $item );
                        $changed_path = implode( '.', array_merge( $parent_segs, [ $to ] ) );
                    }
                    unset( $parent );
                    break;

                case 'insert':
                case 'copy':
                    if ( 'copy' === $action ) {
                        $src = mma_yt_load_page( $input['source_post_id'] ?? 0 );
                        if ( is_wp_error( $src ) ) {
                            return mma_result( false, 'Bron: ' . $src->get_error_message() );
                        }
                        $src_tree = $src[1];
                        $src_segs = mma_yt_parse_path( $input['source_path'] ?? '' );
                        if ( is_wp_error( $src_segs ) || empty( $src_segs ) ) {
                            return mma_result( false, 'Geef een geldig "source_path".' );
                        }
                        $src_node = &mma_yt_node_ref( $src_tree, $src_segs );
                        if ( null === $src_node ) {
                            return mma_result( false, 'Geen node op source_path.' );
                        }
                        $new = $src_node;
                        unset( $src_node );
                    } else {
                        $new = $input['node'] ?? null;
                        if ( empty( $new['type'] ) ) {
                            return mma_result( false, '"node" met een "type" ontbreekt.' );
                        }
                    }
                    $parent = &mma_yt_node_ref( $tree, $segs );
                    if ( null === $parent ) {
                        return mma_result( false, 'Ouder-pad bestaat niet.' );
                    }
                    if ( ! isset( $parent['children'] ) || ! is_array( $parent['children'] ) ) {
                        $parent['children'] = [];
                    }
                    $pos = isset( $input['position'] ) ? max( 0, min( count( $parent['children'] ), (int) $input['position'] ) ) : count( $parent['children'] );
                    array_splice( $parent['children'], $pos, 0, [ $new ] );
                    unset( $parent );
                    $changed_path = implode( '.', array_merge( $segs, [ $pos ] ) );
                    $changed_node = $new;
                    break;

                default:
                    return mma_result( false, 'Onbekende action.' );
            }

            $warnings = $changed_node ? mma_yt_validate_tree( $changed_node, $changed_path, 60, $tree['version'] ?? '' ) : [];
            if ( ! empty( $input['dry_run'] ) ) {
                return mma_result( true, 'Dry run: niets opgeslagen.', [ 'path' => $changed_path, 'warnings' => $warnings ] );
            }
            $saved = ng_save_builder_json( $post, $tree );
            if ( is_wp_error( $saved ) ) {
                return mma_result( false, $saved->get_error_message() );
            }
            return mma_result( true, 'Opgeslagen (' . $action . ' op ' . $changed_path . '). Vorige versie staat als revisie.', [ 'path' => $changed_path, 'warnings' => $warnings ] );
        },
    ] );

    // -------------------------------------------------------------------------
    // 35. Find examples of an element on this site
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/find-yootheme-examples', [
        'label'       => 'Find YOOtheme Examples',
        'description' => 'Laat zien hoe een elementtype (bv. "panel", "grid", "section") al op deze site gebruikt wordt: per voorbeeld pagina, pad en props, plus per prop de meest gebruikte waarden. Handig om de bestaande stijl na te volgen. Zoekt in alle pagina\'s en berichten (alle statussen behalve prullenbak) en in de YOOtheme-templates.',
        'category'    => 'content-management',
        'meta'        => $ro,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'element' ],
            'properties' => [
                'element' => [ 'type' => 'string' ],
                'prop'    => [ 'type' => 'string', 'description' => 'Optioneel: alleen voorbeelden waarin deze prop gezet is.' ],
                'limit'   => [ 'type' => 'integer', 'description' => 'Aantal voorbeelden (standaard 5, max 20).' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $editor,
        'execute_callback'    => function ( $input ) {
            $type   = (string) $input['element'];
            $prop   = isset( $input['prop'] ) ? (string) $input['prop'] : '';
            $limit  = max( 1, min( 20, (int) ( $input['limit'] ?? 5 ) ) );
            $needle = '"type":"' . $type . '"';
            $sources = [];

            $ids = get_posts( [ 'post_type' => [ 'page', 'post' ], 'post_status' => [ 'publish', 'draft', 'pending', 'private', 'future' ], 'numberposts' => -1, 'fields' => 'ids' ] );
            foreach ( $ids as $id ) {
                $post = get_post( $id );
                if ( false === strpos( $post->post_content, '<!--more-->' ) || false === strpos( $post->post_content, $needle ) ) {
                    continue;
                }
                $tree = ng_extract_builder_json( $post );
                if ( ! is_wp_error( $tree ) ) {
                    $sources[] = [ 'label' => $post->post_title . ' (#' . $id . ', ' . $post->post_status . ')', 'post_id' => $id, 'tree' => $tree ];
                }
            }
            $cfg = mma_load_theme_config();
            if ( ! is_wp_error( $cfg ) && ! empty( $cfg[2]['templates'] ) && is_array( $cfg[2]['templates'] ) ) {
                foreach ( $cfg[2]['templates'] as $tid => $tpl ) {
                    if ( ! empty( $tpl['layout'] ) && is_array( $tpl['layout'] ) ) {
                        $sources[] = [ 'label' => 'Template: ' . ( $tpl['name'] ?? $tid ), 'post_id' => 0, 'tree' => $tpl['layout'] ];
                    }
                }
            }

            $examples = [];
            $usage    = [];
            $total    = 0;
            foreach ( $sources as $src ) {
                $walk = function ( $n, $path ) use ( &$walk, &$examples, &$usage, &$total, $type, $prop, $limit, $src ) {
                    if ( ( $n['type'] ?? '' ) === $type && ( '' === $prop || isset( $n['props'][ $prop ] ) ) ) {
                        $total++;
                        foreach ( (array) ( $n['props'] ?? [] ) as $k => $v ) {
                            if ( in_array( $k, [ 'content', 'css', 'title', 'image', 'image_alt', 'link', 'meta' ], true ) || ! is_scalar( $v ) ) {
                                continue;
                            }
                            $v = is_bool( $v ) ? ( $v ? 'true' : 'false' ) : (string) $v;
                            if ( mb_strlen( $v ) <= 40 ) {
                                $usage[ $k ][ $v ] = ( $usage[ $k ][ $v ] ?? 0 ) + 1;
                            }
                        }
                        if ( count( $examples ) < $limit ) {
                            $child_types = array_count_values( array_map( function ( $c ) { return $c['type'] ?? '?'; }, (array) ( $n['children'] ?? [] ) ) );
                            $examples[]  = [
                                'source'      => $src['label'],
                                'post_id'     => $src['post_id'],
                                'path'        => $path,
                                'props'       => mma_yt_trim_props( $n['props'] ?? [] ),
                                'child_types' => $child_types,
                                'has_source'  => ! empty( $n['source'] ),
                            ];
                        }
                    }
                    foreach ( (array) ( $n['children'] ?? [] ) as $i => $c ) {
                        $walk( $c, '' === $path ? (string) $i : $path . '.' . $i );
                    }
                };
                $walk( $src['tree'], '' );
            }
            foreach ( $usage as $k => $vals ) {
                arsort( $vals );
                $usage[ $k ] = array_slice( $vals, 0, 8, true );
            }
            ksort( $usage );
            return mma_result( true, $total . ' keer gevonden, ' . count( $examples ) . ' voorbeeld(en) getoond.', [ 'total' => $total, 'examples' => $examples, 'prop_usage' => $usage ] );
        },
    ] );

    // -------------------------------------------------------------------------
    // 36. Preview links for drafts
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/preview-link', [
        'label'       => 'Preview Link',
        'description' => 'Maak een tijdelijke link waarmee een concept (draft/pending/gepland/privé) zonder inloggen te bekijken is, bv. om de opmaak te controleren. action=create {post_id, hours? (standaard 72, max 336)} geeft de URL; list toont actieve links (zonder token); revoke {post_id} trekt alle links voor die post in. De pagina wordt nooit gecachet en krijgt noindex. Er wordt niets gepubliceerd.',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'action' ],
            'properties' => [
                'action'  => [ 'type' => 'string', 'enum' => [ 'create', 'list', 'revoke' ] ],
                'post_id' => [ 'type' => 'integer' ],
                'hours'   => [ 'type' => 'integer' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => function ( $input ) {
            $post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
            return $post_id ? current_user_can( 'edit_post', $post_id ) : current_user_can( 'edit_pages' );
        },
        'execute_callback'    => function ( $input ) {
            $tokens = mma_preview_tokens();
            $action = (string) $input['action'];

            if ( 'list' === $action ) {
                $list = [];
                foreach ( $tokens as $hash => $t ) {
                    if ( (int) $t['expires'] > time() ) {
                        $list[] = [ 'post_id' => (int) $t['post_id'], 'title' => get_the_title( (int) $t['post_id'] ), 'expires' => wp_date( 'Y-m-d H:i', (int) $t['expires'] ), 'id' => substr( $hash, 0, 8 ) ];
                    }
                }
                return mma_result( true, count( $list ) . ' actieve link(s).', [ 'links' => $list ] );
            }

            $post = get_post( (int) ( $input['post_id'] ?? 0 ) );
            if ( ! $post ) {
                return mma_result( false, 'Post niet gevonden.' );
            }

            if ( 'revoke' === $action ) {
                $before = count( $tokens );
                $tokens = array_filter( $tokens, function ( $t ) use ( $post ) {
                    return (int) $t['post_id'] !== (int) $post->ID;
                } );
                mma_save_preview_tokens( $tokens );
                return mma_result( true, ( $before - count( $tokens ) ) . ' link(s) ingetrokken.' );
            }

            if ( 'create' === $action ) {
                if ( 'trash' === $post->post_status ) {
                    return mma_result( false, 'Post staat in de prullenbak.' );
                }
                $hours            = max( 1, min( 336, (int) ( $input['hours'] ?? 72 ) ) );
                $token            = bin2hex( random_bytes( 16 ) );
                $expires          = time() + $hours * HOUR_IN_SECONDS;
                $tokens[ hash( 'sha256', $token ) ] = [ 'post_id' => (int) $post->ID, 'expires' => $expires, 'created' => time(), 'user' => get_current_user_id() ];
                mma_save_preview_tokens( $tokens );
                $url = add_query_arg( 'mma_preview', $token, mma_preview_base_url( $post ) );
                return mma_result( true, 'Link geldig tot ' . wp_date( 'Y-m-d H:i', $expires ) . '.', [ 'url' => $url, 'expires' => wp_date( 'Y-m-d H:i', $expires ), 'status' => $post->post_status ] );
            }
            return mma_result( false, 'Onbekende action.' );
        },
    ] );

    // -------------------------------------------------------------------------
    // 37. Custom CSS (own classes, per page or site-wide)
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/manage-custom-css', [
        'label'       => 'Manage Custom CSS',
        'description' => 'Eigen CSS in de <head> (na de thema-CSS), voor herbruikbare klassen die je via het veld "class" op YOOtheme-elementen zet (bv. .lig-card, .lig-eyebrow). action=list | get {id} | set {id, label, css, pages?: [post IDs] (leeg = hele site)} | remove {id}. Test nieuwe CSS eerst met pages=[concept-ID] en zet daarna pages leeg. Geen <style>-tags meegeven. @import, expression() en javascript: zijn niet toegestaan. Bij overschrijven/verwijderen wordt een backup gemaakt (type css). Leeg daarna de cache.',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'action' ],
            'properties' => [
                'action' => [ 'type' => 'string', 'enum' => [ 'list', 'get', 'set', 'remove' ] ],
                'id'     => [ 'type' => 'string' ],
                'label'  => [ 'type' => 'string' ],
                'css'    => [ 'type' => 'string' ],
                'pages'  => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $admin,
        'execute_callback'    => function ( $input ) {
            $all    = mma_custom_css();
            $action = (string) $input['action'];
            if ( 'list' === $action ) {
                $list = array_map( function ( $c ) {
                    return [ 'id' => $c['id'], 'label' => $c['label'], 'pages' => $c['pages'], 'bytes' => strlen( $c['css'] ) ];
                }, array_values( $all ) );
                return mma_result( true, count( $list ) . ' CSS-blok(ken).', [ 'items' => $list ] );
            }
            $id = sanitize_key( $input['id'] ?? '' );
            if ( '' === $id ) {
                return mma_result( false, '"id" is verplicht.' );
            }
            if ( 'get' === $action ) {
                return isset( $all[ $id ] ) ? mma_result( true, 'Gevonden.', [ 'item' => $all[ $id ] ] ) : mma_result( false, 'Bestaat niet.' );
            }
            if ( 'remove' === $action ) {
                if ( ! isset( $all[ $id ] ) ) {
                    return mma_result( false, 'Bestaat niet.' );
                }
                $backup = mma_backup( 'css', $id, $all[ $id ] );
                unset( $all[ $id ] );
                mma_save_custom_css( $all );
                return mma_result( true, 'Verwijderd. Leeg de cache.', [ 'backup_id' => $backup ] );
            }
            if ( 'set' === $action ) {
                $css   = trim( (string) ( $input['css'] ?? '' ) );
                $css   = preg_replace( '~^<style[^>]*>|</style>$~i', '', $css );
                $valid = mma_validate_css( $css );
                if ( '' === $css || is_wp_error( $valid ) ) {
                    return mma_result( false, '' === $css ? '"css" is leeg.' : $valid->get_error_message() );
                }
                $backup     = isset( $all[ $id ] ) ? mma_backup( 'css', $id, $all[ $id ] ) : null;
                $all[ $id ] = [
                    'id'    => $id,
                    'label' => sanitize_text_field( $input['label'] ?? $id ),
                    'css'   => $css,
                    'pages' => array_map( 'intval', (array) ( $input['pages'] ?? [] ) ),
                ];
                mma_save_custom_css( $all );
                return mma_result( true, 'Opgeslagen. Leeg de cache (my-site/purge-caches).', [ 'backup_id' => $backup ] );
            }
            return mma_result( false, 'Onbekende action.' );
        },
    ] );
} );
