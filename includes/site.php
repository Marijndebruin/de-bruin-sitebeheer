<?php
/**
 * My MCP Abilities: site extension (v1.6.0).
 *
 *  - my-site/manage-page      list / get / update (slug, parent, order, template, featured image, excerpt)
 *                             / duplicate (always as draft) / trash (drafts only)
 *  - my-site/page-revisions   list / get (outline + what changed) / restore
 *  - my-site/search-media     find images in the media library, with path, size, alt and where they are used
 *  - my-site/manage-menus     list / get / add_item / update_item / remove_item, with a menu backup before every change
 *  - my-site/seo-overview     per page: H1, words, internal links in/out, images without alt, Yoast title/description,
 *                             focus keyword checks and a list of issues
 *
 * Safety rules (same as the other files):
 *  - Nothing here publishes. Duplicates are always drafts; publishing stays an explicit step (update-post-content).
 *  - Page edits go through wp_update_post, so WordPress keeps a revision.
 *  - A slug or parent change on a published page adds a 301 redirect from the old URL.
 *  - Every menu change first stores the whole menu as a backup (type "menu"), restorable with my-site/restore-backup.
 *  - Trash only for drafts; nothing is deleted permanently except a single menu item (which is in the menu backup).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// =============================================================================
// Pages
// =============================================================================

/** A revision (or autosave) post, or null. */
function mma_get_revision( $id ) {
    $rev = get_post( (int) $id );
    return ( $rev && 'revision' === $rev->post_type && $rev->post_parent ) ? $rev : null;
}

function mma_page_path( $post ) {
    if ( 'page' === $post->post_type && (int) $post->ID === (int) get_option( 'page_on_front' ) && 'page' === get_option( 'show_on_front' ) ) {
        return '/';
    }
    if ( '' === $post->post_name ) {
        return '';
    }
    return '/' . ( is_post_type_hierarchical( $post->post_type ) ? get_page_uri( $post ) : $post->post_name ) . '/';
}

function mma_page_info( $post, $full = true ) {
    $info = [
        'id'        => (int) $post->ID,
        'title'     => $post->post_title,
        'type'      => $post->post_type,
        'status'    => $post->post_status,
        'slug'      => $post->post_name,
        'path'      => mma_page_path( $post ),
        'parent_id' => (int) $post->post_parent,
    ];
    if ( ! $full ) {
        $info['menu_order'] = (int) $post->menu_order;
        $info['modified']   = $post->post_modified;
        return $info;
    }
    $thumb = (int) get_post_thumbnail_id( $post );
    return array_merge( $info, [
        'parent_title'   => $post->post_parent ? get_the_title( $post->post_parent ) : '',
        'menu_order'     => (int) $post->menu_order,
        'template'       => get_page_template_slug( $post ) ?: 'default',
        'permalink'      => get_permalink( $post ),
        'excerpt'        => $post->post_excerpt,
        'featured_image' => $thumb ? [ 'id' => $thumb, 'file' => mma_media_relative( $thumb ) ] : null,
        'has_builder'    => false !== strpos( $post->post_content, '<!--more-->' ) && false !== strpos( $post->post_content, '"type":"layout"' ),
        'date'           => $post->post_date,
        'modified'       => $post->post_modified,
        'seo'            => [
            'title'         => (string) get_post_meta( $post->ID, '_yoast_wpseo_title', true ),
            'description'   => (string) get_post_meta( $post->ID, '_yoast_wpseo_metadesc', true ),
            'focus_keyword' => (string) get_post_meta( $post->ID, '_yoast_wpseo_focuskw', true ),
            'noindex'       => '1' === get_post_meta( $post->ID, '_yoast_wpseo_meta-robots-noindex', true ),
        ],
    ] );
}

/** Add/refresh a 301 from $old_path to $new_path in the plugin's own redirects (no chains, no loops). */
function mma_add_page_redirect( $old_path, $new_path ) {
    $settings  = mma_settings();
    $redirects = $settings['redirects'];
    $old       = mma_normalize_path( $old_path );
    $new       = mma_normalize_path( $new_path );
    $notes     = [];
    // A redirect away from the new URL would hide the page.
    if ( isset( $redirects[ $new ] ) ) {
        unset( $redirects[ $new ] );
        $notes[] = 'Bestaande redirect vanaf ' . $new . ' verwijderd (die zou de pagina verbergen).';
    }
    // Existing redirects that pointed to the old URL now point to the new one.
    foreach ( $redirects as $from => $r ) {
        if ( mma_normalize_path( (string) wp_parse_url( $r['to'], PHP_URL_PATH ) ) === $old ) {
            $redirects[ $from ]['to'] = $new;
            $notes[]                  = 'Redirect ' . $from . ' wijst nu naar ' . $new . '.';
        }
    }
    $redirects[ $old ]     = [ 'from' => $old, 'to' => $new, 'code' => 301 ];
    $settings['redirects'] = $redirects;
    mma_save_settings( $settings );
    $notes[] = '301-redirect ' . $old . ' → ' . $new . ' toegevoegd.';
    return $notes;
}

/** Readable label of a builder section: its name, else the first text found inside. */
function mma_section_label( $node ) {
    if ( ! empty( $node['name'] ) ) {
        return (string) $node['name'];
    }
    $stack = [ $node ];
    while ( $stack ) {
        $n       = array_shift( $stack );
        $preview = function_exists( 'mma_yt_preview' ) ? mma_yt_preview( $n ) : '';
        if ( '' !== $preview ) {
            return $preview;
        }
        foreach ( (array) ( $n['children'] ?? [] ) as $c ) {
            $stack[] = $c;
        }
    }
    return '';
}

// =============================================================================
// Media
// =============================================================================

function mma_media_relative( $id ) {
    $file = (string) get_post_meta( $id, '_wp_attached_file', true );
    return '' === $file ? '' : 'wp-content/uploads/' . $file;
}

function mma_media_info( $id, $full = false ) {
    $meta = wp_get_attachment_metadata( $id );
    $path = get_attached_file( $id );
    $info = [
        'id'     => (int) $id,
        'title'  => get_the_title( $id ),
        'file'   => mma_media_relative( $id ),
        'mime'   => get_post_mime_type( $id ),
        'width'  => $meta['width'] ?? null,
        'height' => $meta['height'] ?? null,
        'kb'     => ( $path && file_exists( $path ) ) ? (int) round( filesize( $path ) / 1024 ) : null,
        'alt'    => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
        'date'   => get_post_field( 'post_date', $id ),
    ];
    if ( $full ) {
        $info['url']     = wp_get_attachment_url( $id );
        $info['caption'] = wp_get_attachment_caption( $id );
        $info['sizes']   = [];
        foreach ( (array) ( $meta['sizes'] ?? [] ) as $name => $s ) {
            $info['sizes'][ $name ] = $s['width'] . 'x' . $s['height'];
        }
    }
    return $info;
}

/** Where is an attachment used: page content (incl. YOOtheme JSON), featured images, theme config. */
function mma_media_usage( $id, $limit = 15 ) {
    global $wpdb;
    $file = (string) get_post_meta( $id, '_wp_attached_file', true );
    if ( '' === $file ) {
        return [];
    }
    $stem  = preg_replace( '~-scaled$~', '', pathinfo( $file, PATHINFO_FILENAME ) );
    $used  = [];
    $rows  = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore
        "SELECT ID, post_title, post_type, post_status FROM {$wpdb->posts}
         WHERE post_content LIKE %s AND post_type NOT IN ('revision','attachment','nav_menu_item','customize_changeset','oembed_cache')
         AND post_status IN ('publish','draft','pending','private','future') LIMIT %d",
        '%' . $wpdb->esc_like( $stem ) . '%',
        $limit
    ) );
    foreach ( $rows as $r ) {
        $used[] = [ 'id' => (int) $r->ID, 'title' => $r->post_title, 'type' => $r->post_type, 'status' => $r->post_status, 'how' => 'inhoud' ];
    }
    $thumbs = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s LIMIT %d", (string) $id, $limit ) ); // phpcs:ignore
    foreach ( $thumbs as $pid ) {
        $used[] = [ 'id' => (int) $pid, 'title' => get_the_title( $pid ), 'type' => get_post_type( $pid ), 'status' => get_post_status( $pid ), 'how' => 'uitgelichte afbeelding' ];
    }
    $mods = get_option( mma_theme_mods_option() );
    if ( is_array( $mods ) && ! empty( $mods['config'] ) && false !== strpos( is_string( $mods['config'] ) ? $mods['config'] : wp_json_encode( $mods['config'] ), $stem ) ) {
        $used[] = [ 'id' => 0, 'title' => 'YOOtheme thema-instellingen (header, footer, templates of modules)', 'how' => 'theme config' ];
    }
    return $used;
}

// =============================================================================
// Menus
// =============================================================================

function mma_menu_resolve( $menu ) {
    $obj = wp_get_nav_menu_object( is_numeric( $menu ) ? (int) $menu : (string) $menu );
    return $obj ?: null;
}

/** All menu items of a menu, ordered, including items whose target is gone (flagged). */
function mma_menu_items( $menu_id ) {
    $posts = get_posts( [
        'post_type'        => 'nav_menu_item',
        'post_status'      => 'publish',
        'numberposts'      => -1,
        'orderby'          => 'menu_order',
        'order'            => 'ASC',
        'suppress_filters' => true,
        'tax_query'        => [ [ 'taxonomy' => 'nav_menu', 'field' => 'term_id', 'terms' => (int) $menu_id ] ], // phpcs:ignore
    ] );
    $items = array_map( 'wp_setup_nav_menu_item', $posts );
    usort( $items, function ( $a, $b ) {
        return [ (int) $a->menu_order, (int) $a->ID ] <=> [ (int) $b->menu_order, (int) $b->ID ];
    } );
    return $items;
}

function mma_menu_item_out( $item, $depth ) {
    $out = [
        'item_id'   => (int) $item->ID,
        'title'     => $item->title,
        'depth'     => $depth,
        'parent_id' => (int) $item->menu_item_parent,
        'type'      => $item->type,
        'object'    => $item->object,
        'object_id' => (int) $item->object_id,
        'url'       => $item->url,
    ];
    if ( 'post_type' === $item->type ) {
        $status = get_post_status( (int) $item->object_id );
        if ( 'publish' !== $status ) {
            $out['warning'] = 'Doel is ' . ( $status ?: 'verwijderd' ) . '.';
        }
    }
    if ( ! empty( $item->_invalid ) ) {
        $out['warning'] = 'Ongeldig item (doel bestaat niet meer).';
    }
    if ( $item->target ) {
        $out['target'] = $item->target;
    }
    $classes = array_filter( (array) $item->classes );
    if ( $classes ) {
        $out['classes'] = implode( ' ', $classes );
    }
    return $out;
}

/** Items in display order with depth. */
function mma_menu_tree( $items ) {
    $ids      = array_map( function ( $i ) { return (int) $i->ID; }, $items );
    $children = [];
    foreach ( $items as $i ) {
        $p = (int) $i->menu_item_parent;
        $children[ in_array( $p, $ids, true ) ? $p : 0 ][] = $i;
    }
    $out  = [];
    $walk = function ( $parent, $depth ) use ( &$walk, &$out, $children ) {
        foreach ( $children[ $parent ] ?? [] as $i ) {
            $out[] = [ $i, $depth ];
            $walk( (int) $i->ID, $depth + 1 );
        }
    };
    $walk( 0, 0 );
    return $out;
}

function mma_menu_snapshot( $menu_id ) {
    $snap = [];
    foreach ( mma_menu_items( $menu_id ) as $i ) {
        $snap[] = [
            'id'          => (int) $i->ID,
            'title'       => $i->post_title,
            'type'        => $i->type,
            'object'      => $i->object,
            'object_id'   => (int) $i->object_id,
            'url'         => $i->url,
            'parent'      => (int) $i->menu_item_parent,
            'order'       => (int) $i->menu_order,
            'target'      => $i->target,
            'attr_title'  => $i->attr_title,
            'description' => $i->post_content,
            'classes'     => implode( ' ', array_filter( (array) $i->classes ) ),
            'xfn'         => $i->xfn,
        ];
    }
    return [ 'menu_id' => (int) $menu_id, 'items' => $snap ];
}

function mma_menu_args_from_snapshot( $s, $parent ) {
    return [
        'menu-item-object-id'   => $s['object_id'],
        'menu-item-object'      => $s['object'],
        'menu-item-parent-id'   => $parent,
        'menu-item-position'    => $s['order'],
        'menu-item-type'        => $s['type'],
        'menu-item-title'       => $s['title'],
        'menu-item-url'         => $s['url'],
        'menu-item-description' => $s['description'],
        'menu-item-attr-title'  => $s['attr_title'],
        'menu-item-target'      => $s['target'],
        'menu-item-classes'     => $s['classes'],
        'menu-item-xfn'         => $s['xfn'],
        'menu-item-status'      => 'publish',
    ];
}

/** Restore a menu snapshot in place: existing item IDs are kept (YOOtheme stores item settings by ID). */
function mma_menu_restore( $snapshot ) {
    $menu_id = (int) $snapshot['menu_id'];
    if ( ! mma_menu_resolve( $menu_id ) ) {
        return new WP_Error( 'no_menu', 'Menu bestaat niet meer.' );
    }
    $current = [];
    foreach ( mma_menu_items( $menu_id ) as $i ) {
        $current[ (int) $i->ID ] = $i;
    }
    $snap_ids = array_map( function ( $s ) { return (int) $s['id']; }, $snapshot['items'] );
    foreach ( array_keys( $current ) as $id ) {
        if ( ! in_array( $id, $snap_ids, true ) ) {
            wp_delete_post( $id, true );
        }
    }
    $map   = [];
    $items = $snapshot['items'];
    usort( $items, function ( $a, $b ) { return $a['order'] <=> $b['order']; } );
    foreach ( $items as $s ) {
        $parent = $s['parent'] ? ( $map[ $s['parent'] ] ?? 0 ) : 0;
        $new_id = wp_update_nav_menu_item( $menu_id, isset( $current[ $s['id'] ] ) ? $s['id'] : 0, wp_slash( mma_menu_args_from_snapshot( $s, $parent ) ) );
        if ( ! is_wp_error( $new_id ) ) {
            $map[ $s['id'] ] = (int) $new_id;
        }
    }
    foreach ( $items as $s ) {
        if ( isset( $map[ $s['id'] ] ) ) {
            update_post_meta( $map[ $s['id'] ], '_menu_item_menu_item_parent', (string) ( $s['parent'] ? ( $map[ $s['parent'] ] ?? 0 ) : 0 ) );
        }
    }
    mma_menu_renumber( array_values( $map ) );
    return count( $map );
}

function mma_menu_renumber( $ordered_ids ) {
    global $wpdb;
    foreach ( array_values( $ordered_ids ) as $n => $id ) {
        if ( (int) get_post_field( 'menu_order', $id ) !== $n + 1 ) {
            $wpdb->update( $wpdb->posts, [ 'menu_order' => $n + 1 ], [ 'ID' => (int) $id ] ); // phpcs:ignore
            clean_post_cache( (int) $id );
        }
    }
}

/** IDs of $id and all its descendants, in display order. */
function mma_menu_subtree( $tree, $id ) {
    $out   = [];
    $depth = null;
    foreach ( $tree as [ $item, $d ] ) {
        if ( null === $depth ) {
            if ( (int) $item->ID === (int) $id ) {
                $depth = $d;
                $out[] = (int) $item->ID;
            }
            continue;
        }
        if ( $d <= $depth ) {
            break;
        }
        $out[] = (int) $item->ID;
    }
    return $out;
}

/**
 * Place an item (with its subtree) under $parent, before/after a sibling or at the end.
 * Returns WP_Error or true.
 */
function mma_menu_place( $menu_id, $item_id, $parent, $after = 0, $before = 0 ) {
    $tree  = mma_menu_tree( mma_menu_items( $menu_id ) );
    $flat  = array_map( function ( $row ) { return (int) $row[0]->ID; }, $tree );
    $block = mma_menu_subtree( $tree, $item_id );
    if ( ! $block ) {
        return new WP_Error( 'not_in_menu', 'Item ' . $item_id . ' zit niet in dit menu.' );
    }
    if ( $parent && ( ! in_array( $parent, $flat, true ) || in_array( $parent, $block, true ) ) ) {
        return new WP_Error( 'bad_parent', 'parent_item_id moet een ander item in hetzelfde menu zijn (niet het item zelf of een subitem ervan).' );
    }
    $rest = array_values( array_diff( $flat, $block ) );
    $tree_rest = array_values( array_filter( $tree, function ( $row ) use ( $block ) { return ! in_array( (int) $row[0]->ID, $block, true ); } ) );
    if ( $before ) {
        $pos = array_search( (int) $before, $rest, true );
    } elseif ( $after ) {
        $sub = mma_menu_subtree( $tree_rest, $after );
        $pos = $sub ? array_search( end( $sub ), $rest, true ) + 1 : false;
    } elseif ( $parent ) {
        $sub = mma_menu_subtree( $tree_rest, $parent );
        $pos = array_search( end( $sub ), $rest, true ) + 1;
    } else {
        $pos = count( $rest );
    }
    if ( false === $pos ) {
        return new WP_Error( 'bad_anchor', 'after_item_id/before_item_id niet gevonden in dit menu.' );
    }
    update_post_meta( $item_id, '_menu_item_menu_item_parent', (string) (int) $parent );
    array_splice( $rest, $pos, 0, $block );
    mma_menu_renumber( $rest );
    return true;
}

// =============================================================================
// SEO analysis
// =============================================================================

function mma_seo_words( $text ) {
    return preg_split( '~\s+~u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
}

function mma_seo_plain( $html ) {
    $text = wp_strip_all_tags( (string) $html );
    $text = preg_replace( '~\[/?[a-z0-9_\-]+[^\]]*\]~i', ' ', $text ); // shortcodes
    return trim( preg_replace( '~\s+~u', ' ', html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) ) );
}

/** Collect headings, text, links and images from HTML into $doc. */
function mma_seo_scan_html( $html, &$doc ) {
    if ( preg_match_all( '~<h([1-6])[^>]*>(.*?)</h\1>~is', $html, $m, PREG_SET_ORDER ) ) {
        foreach ( $m as $h ) {
            $doc['headings'][] = [ 'h' . $h[1], mma_seo_plain( $h[2] ) ];
        }
    }
    if ( preg_match_all( '~<a\s[^>]*href=["\']([^"\']+)["\']~i', $html, $m ) ) {
        foreach ( $m[1] as $href ) {
            $doc['links'][] = html_entity_decode( $href );
        }
    }
    if ( preg_match_all( '~<img\s[^>]*>~i', $html, $m ) ) {
        foreach ( $m[0] as $img ) {
            $src = preg_match( '~src=["\']([^"\']+)~i', $img, $s ) ? $s[1] : '';
            $alt = preg_match( '~alt=["\']([^"\']*)~i', $img, $a ) ? trim( $a[1] ) : '';
            $doc['images'][] = [ basename( $src ), $alt ];
        }
    }
}

/** Walk a YOOtheme node tree (document order), skipping disabled nodes. */
function mma_seo_walk( $node, $parent_props, &$doc ) {
    $props = (array) ( $node['props'] ?? [] );
    if ( 'disabled' === ( $props['status'] ?? '' ) ) {
        return;
    }
    $type = $node['type'] ?? '';
    if ( 'headline' === $type && ! empty( $props['content'] ) ) {
        $level = (string) ( $props['title_element'] ?? 'h1' );
        if ( preg_match( '~^h[1-6]$~', $level ) ) {
            $doc['headings'][] = [ $level, mma_seo_plain( $props['content'] ) ];
        }
    } elseif ( ! empty( $props['title'] ) && is_string( $props['title'] ) ) {
        $level = (string) ( $props['title_element'] ?? $parent_props['title_element'] ?? '' );
        if ( preg_match( '~^h[1-6]$~', $level ) ) {
            $doc['headings'][] = [ $level, mma_seo_plain( $props['title'] ) ];
        }
    }
    foreach ( [ 'meta', 'title', 'content', 'subtitle' ] as $k ) {
        if ( ! empty( $props[ $k ] ) && is_string( $props[ $k ] ) ) {
            if ( 'content' === $k && 'headline' !== $type ) {
                mma_seo_scan_html( $props[ $k ], $doc );
            }
            $doc['text'][] = mma_seo_plain( $props[ $k ] );
        }
    }
    if ( ! empty( $props['link'] ) && is_string( $props['link'] ) ) {
        $doc['links'][] = $props['link'];
    }
    if ( ! empty( $props['image'] ) && is_string( $props['image'] ) && ! in_array( $type, [ 'section', 'row', 'column', 'layout' ], true ) ) {
        $doc['images'][] = [ basename( $props['image'] ), trim( (string) ( $props['image_alt'] ?? '' ) ) ];
    }
    foreach ( (array) ( $node['children'] ?? [] ) as $child ) {
        mma_seo_walk( $child, $props, $doc );
    }
}

/** Extract an SEO "document" from a post: headings, text, links, images. */
function mma_seo_document( $post ) {
    $doc  = [ 'headings' => [], 'text' => [], 'links' => [], 'images' => [], 'builder' => false ];
    $tree = function_exists( 'ng_extract_builder_json' ) ? ng_extract_builder_json( $post ) : null;
    if ( is_array( $tree ) ) {
        $doc['builder'] = true;
        mma_seo_walk( $tree, [], $doc );
    } else {
        // Classic/Gutenberg content: the theme prints the post title as H1.
        $doc['headings'][] = [ 'h1', $post->post_title ];
        $html = preg_replace( '~<!--.*?-->~s', '', $post->post_content );
        mma_seo_scan_html( $html, $doc );
        $doc['text'][] = mma_seo_plain( $html );
    }
    $doc['plain'] = trim( implode( ' ', array_filter( $doc['text'] ) ) );
    return $doc;
}

/** Resolve a link to a post ID on this site (0 = not a post, null = external/ignored). */
function mma_seo_resolve_link( $href ) {
    static $cache = [];
    $href = trim( (string) $href );
    if ( '' === $href || '#' === $href[0] || preg_match( '~^(mailto|tel|javascript):~i', $href ) ) {
        return null;
    }
    $home = wp_parse_url( home_url(), PHP_URL_HOST );
    if ( preg_match( '~^(https?:)?//~i', $href ) ) {
        if ( wp_parse_url( $href, PHP_URL_HOST ) !== $home ) {
            return null;
        }
        $url = $href;
    } else {
        $url = home_url( '/' . ltrim( $href, '/' ) );
    }
    $url  = preg_replace( '~#.*$~', '', $url );
    $path = (string) wp_parse_url( $url, PHP_URL_PATH );
    if ( preg_match( '~^/(wp-content|wp-admin|wp-json|wp-includes)/~', $path ) ) {
        return null;
    }
    if ( ! isset( $cache[ $url ] ) ) {
        $cache[ $url ] = (int) url_to_postid( $url );
    }
    return $cache[ $url ];
}

function mma_seo_norm( $s ) {
    return mb_strtolower( remove_accents( wp_strip_all_tags( (string) $s ) ) );
}

function mma_seo_rendered_title( $post ) {
    $tpl = (string) get_post_meta( $post->ID, '_yoast_wpseo_title', true );
    if ( '' === $tpl && class_exists( 'WPSEO_Options' ) ) {
        $tpl = (string) WPSEO_Options::get( 'title-' . $post->post_type, '' );
    }
    if ( '' !== $tpl && function_exists( 'wpseo_replace_vars' ) ) {
        try {
            return trim( wp_strip_all_tags( wpseo_replace_vars( $tpl, $post ) ) );
        } catch ( Throwable $e ) {
            return $tpl;
        }
    }
    return '' !== $tpl ? $tpl : $post->post_title;
}

// =============================================================================
// Abilities
// =============================================================================

add_action( 'wp_abilities_api_init', function () {

    $out    = [ 'type' => 'object' ];
    $ro     = [ 'mcp' => [ 'public' => true ], 'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ] ];
    $rw     = [ 'mcp' => [ 'public' => true ], 'annotations' => [ 'readonly' => false, 'destructive' => true, 'idempotent' => false ] ];
    $editor = function () { return current_user_can( 'edit_pages' ); };

    // -------------------------------------------------------------------------
    // 38. Page actions
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/manage-page', [
        'label'       => 'Manage Page',
        'description' => 'Pagina-/berichtacties zonder de inhoud aan te raken. action=list {post_type? (page), status? (any), parent_id?, search?, limit? (100)} | get {post_id} | update {post_id, slug?, parent_id? (0 = hoofdniveau), menu_order?, title?, excerpt?, template? ("default" of een paginatemplate), featured_image_id? (0 = weg), dry_run?} | duplicate {post_id, title?, slug?, parent_id?}: kopie (inhoud, YOOtheme-layout, template, uitgelichte afbeelding, Yoast-velden, categorieën) altijd als CONCEPT | trash {post_id}: alleen concepten, naar de prullenbak. Publiceren gaat hier nooit; dat blijft my-site/update-post-content. Bij een gepubliceerde pagina waarvan de URL verandert komt er automatisch een 301-redirect (zet redirect=false om dat over te slaan). Bij een concept wordt gecontroleerd of de slug bij publiceren vrij is.',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'action' ],
            'properties' => [
                'action'            => [ 'type' => 'string', 'enum' => [ 'list', 'get', 'update', 'duplicate', 'trash' ] ],
                'post_id'           => [ 'type' => 'integer' ],
                'post_type'         => [ 'type' => 'string' ],
                'status'            => [ 'type' => 'string' ],
                'search'            => [ 'type' => 'string' ],
                'limit'             => [ 'type' => 'integer' ],
                'title'             => [ 'type' => 'string' ],
                'slug'              => [ 'type' => 'string' ],
                'parent_id'         => [ 'type' => 'integer' ],
                'menu_order'        => [ 'type' => 'integer' ],
                'excerpt'           => [ 'type' => 'string' ],
                'template'          => [ 'type' => 'string' ],
                'featured_image_id' => [ 'type' => 'integer' ],
                'redirect'          => [ 'type' => 'boolean' ],
                'dry_run'           => [ 'type' => 'boolean' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => function ( $input ) {
            $post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
            if ( $post_id ) {
                return current_user_can( 'edit_post', $post_id );
            }
            return current_user_can( 'edit_pages' ) || current_user_can( 'edit_posts' );
        },
        'execute_callback'    => function ( $input ) {
            $action = (string) $input['action'];

            if ( 'list' === $action ) {
                $type = sanitize_key( $input['post_type'] ?? 'page' );
                if ( ! post_type_exists( $type ) ) {
                    return mma_result( false, 'Onbekend post type.' );
                }
                if ( ! current_user_can( get_post_type_object( $type )->cap->edit_posts ) ) {
                    return mma_result( false, 'Geen rechten voor dit post type.' );
                }
                $status = (string) ( $input['status'] ?? 'any' );
                $args   = [
                    'post_type'      => $type,
                    'post_status'    => 'any' === $status ? [ 'publish', 'draft', 'pending', 'private', 'future' ] : sanitize_key( $status ),
                    'posts_per_page' => max( 1, min( 300, (int) ( $input['limit'] ?? 100 ) ) ),
                    'orderby'        => [ 'menu_order' => 'ASC', 'title' => 'ASC' ],
                    'no_found_rows'  => false,
                    'perm'           => 'readable',
                ];
                if ( isset( $input['parent_id'] ) ) {
                    $args['post_parent'] = (int) $input['parent_id'];
                }
                if ( ! empty( $input['search'] ) ) {
                    $args['s'] = (string) $input['search'];
                }
                $q    = new WP_Query( $args );
                $readable = array_filter( $q->posts, function ( $p ) { return current_user_can( 'read_post', $p->ID ); } );
                $list     = array_values( array_map( function ( $p ) { return mma_page_info( $p, false ); }, $readable ) );
                return mma_result( true, count( $list ) . ' van ' . $q->found_posts . '.', [ 'items' => $list ] );
            }

            $post = get_post( (int) ( $input['post_id'] ?? 0 ) );
            if ( ! $post || in_array( $post->post_type, [ 'revision', 'attachment', 'nav_menu_item' ], true ) ) {
                return mma_result( false, 'Pagina/bericht niet gevonden.' );
            }

            if ( 'get' === $action ) {
                return mma_result( true, 'Gevonden.', [ 'page' => mma_page_info( $post ) ] );
            }

            $hier = is_post_type_hierarchical( $post->post_type );
            $check_parent = function ( $parent_id ) use ( $post, $hier ) {
                if ( 0 === $parent_id ) {
                    return true;
                }
                $parent = get_post( $parent_id );
                if ( ! $hier || ! $parent || $parent->post_type !== $post->post_type || $parent_id === (int) $post->ID || in_array( (int) $post->ID, array_map( 'intval', get_post_ancestors( $parent ) ), true ) ) {
                    return new WP_Error( 'bad_parent', 'parent_id moet een andere ' . $post->post_type . ' zijn (niet de pagina zelf of een subpagina ervan).' );
                }
                return true;
            };

            if ( 'update' === $action ) {
                $args     = [ 'ID' => (int) $post->ID ];
                $changes  = [];
                $warnings = [];
                if ( isset( $input['title'] ) && '' !== trim( (string) $input['title'] ) ) {
                    $args['post_title'] = sanitize_text_field( $input['title'] );
                    $changes[]          = 'titel';
                }
                if ( isset( $input['excerpt'] ) ) {
                    $args['post_excerpt'] = sanitize_textarea_field( $input['excerpt'] );
                    $changes[]            = 'samenvatting';
                }
                if ( isset( $input['menu_order'] ) ) {
                    $args['menu_order'] = (int) $input['menu_order'];
                    $changes[]          = 'volgorde';
                }
                $parent = isset( $input['parent_id'] ) ? (int) $input['parent_id'] : (int) $post->post_parent;
                if ( isset( $input['parent_id'] ) ) {
                    $ok = $check_parent( $parent );
                    if ( is_wp_error( $ok ) ) {
                        return mma_result( false, $ok->get_error_message() );
                    }
                    $args['post_parent'] = $parent;
                    $changes[]           = 'bovenliggende pagina';
                }
                $slug = $post->post_name;
                if ( isset( $input['slug'] ) ) {
                    $slug = sanitize_title( (string) $input['slug'] );
                    if ( '' === $slug ) {
                        return mma_result( false, 'Ongeldige slug.' );
                    }
                    $args['post_name'] = $slug;
                    $changes[]         = 'slug';
                }
                if ( isset( $input['slug'] ) || isset( $input['parent_id'] ) ) {
                    $final = wp_unique_post_slug( $slug, $post->ID, 'publish', $post->post_type, $parent );
                    if ( $final !== $slug ) {
                        $warnings[] = 'Slug "' . $slug . '" is al in gebruik' . ( 'publish' === $post->post_status ? '; het wordt "' . $final . '".' : '; bij publiceren wordt het "' . $final . '". Kies een andere of hernoem de andere pagina eerst.' );
                    }
                }
                if ( isset( $input['template'] ) ) {
                    $tpl       = (string) $input['template'];
                    $templates = wp_get_theme()->get_page_templates( $post, $post->post_type );
                    if ( 'default' !== $tpl && ! isset( $templates[ $tpl ] ) ) {
                        return mma_result( false, 'Onbekend template. Beschikbaar: ' . implode( ', ', array_merge( [ 'default' ], array_keys( $templates ) ) ) . '.' );
                    }
                    $changes[] = 'template';
                }
                if ( isset( $input['featured_image_id'] ) ) {
                    $img = (int) $input['featured_image_id'];
                    if ( $img && ! wp_attachment_is_image( $img ) ) {
                        return mma_result( false, 'featured_image_id is geen afbeelding uit de mediabibliotheek.' );
                    }
                    $changes[] = 'uitgelichte afbeelding';
                }
                if ( ! $changes ) {
                    return mma_result( false, 'Niets te wijzigen.' );
                }
                $old_path = mma_page_path( $post );
                if ( ! empty( $input['dry_run'] ) ) {
                    return mma_result( true, 'Dry run: zou wijzigen: ' . implode( ', ', $changes ) . '.', [ 'warnings' => $warnings, 'current' => mma_page_info( $post ) ] );
                }
                if ( count( $args ) > 1 ) {
                    $res = wp_update_post( wp_slash( $args ), true );
                    if ( is_wp_error( $res ) ) {
                        return mma_result( false, $res->get_error_message() );
                    }
                }
                if ( isset( $input['template'] ) ) {
                    update_post_meta( $post->ID, '_wp_page_template', (string) $input['template'] );
                }
                if ( isset( $input['featured_image_id'] ) ) {
                    (int) $input['featured_image_id'] ? set_post_thumbnail( $post->ID, (int) $input['featured_image_id'] ) : delete_post_thumbnail( $post->ID );
                }
                clean_post_cache( $post->ID );
                $new   = get_post( $post->ID );
                $notes = [];
                if ( 'publish' === $new->post_status && $old_path && mma_page_path( $new ) !== $old_path ) {
                    if ( false === ( $input['redirect'] ?? true ) ) {
                        $warnings[] = 'URL veranderd van ' . $old_path . ' naar ' . mma_page_path( $new ) . ' zonder redirect.';
                    } else {
                        $notes = mma_add_page_redirect( $old_path, mma_page_path( $new ) );
                        // Subpages move along: redirect their old URLs too.
                        if ( $hier ) {
                            foreach ( get_pages( [ 'child_of' => $new->ID, 'post_type' => $new->post_type ] ) as $child ) {
                                $child_new = mma_page_path( $child );
                                $child_old = $old_path . substr( $child_new, strlen( mma_page_path( $new ) ) );
                                if ( $child_old !== $child_new ) {
                                    $notes = array_merge( $notes, mma_add_page_redirect( $child_old, $child_new ) );
                                }
                            }
                        }
                    }
                }
                return mma_result( true, 'Bijgewerkt: ' . implode( ', ', $changes ) . '.' . ( $notes ? ' Leeg de cache.' : '' ), [ 'warnings' => $warnings, 'redirects' => $notes, 'page' => mma_page_info( $new ) ] );
            }

            if ( 'duplicate' === $action ) {
                $pto = get_post_type_object( $post->post_type );
                if ( ! $pto || ! current_user_can( $pto->cap->edit_posts ) ) {
                    return mma_result( false, 'Geen rechten om dit type aan te maken.' );
                }
                $parent = isset( $input['parent_id'] ) ? (int) $input['parent_id'] : (int) $post->post_parent;
                $ok     = $check_parent( $parent );
                if ( is_wp_error( $ok ) ) {
                    return mma_result( false, $ok->get_error_message() );
                }
                $new_id = wp_insert_post( wp_slash( [
                    'post_type'      => $post->post_type,
                    'post_status'    => 'draft',
                    'post_title'     => sanitize_text_field( $input['title'] ?? ( $post->post_title . ' (kopie)' ) ),
                    'post_name'      => isset( $input['slug'] ) ? sanitize_title( (string) $input['slug'] ) : '',
                    'post_content'   => $post->post_content,
                    'post_excerpt'   => $post->post_excerpt,
                    'post_parent'    => $parent,
                    'menu_order'     => (int) $post->menu_order,
                    'comment_status' => $post->comment_status,
                    'ping_status'    => $post->ping_status,
                    'post_author'    => get_current_user_id(),
                ] ), true );
                if ( is_wp_error( $new_id ) ) {
                    return mma_result( false, $new_id->get_error_message() );
                }
                $skip = [ '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug', '_encloseme', '_pingme', '_yoast_wpseo_canonical', '_yoast_wpseo_focuskw', '_yoast_wpseo_linkdex', '_yoast_wpseo_content_score', '_yoast_wpseo_estimated-reading-time-minutes', '_yoast_wpseo_wordproof_timestamp' ];
                foreach ( get_post_meta( $post->ID ) as $key => $values ) {
                    if ( in_array( $key, $skip, true ) ) {
                        continue;
                    }
                    foreach ( $values as $v ) {
                        add_post_meta( $new_id, $key, wp_slash( maybe_unserialize( $v ) ) );
                    }
                }
                foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
                    $terms = wp_get_object_terms( $post->ID, $tax, [ 'fields' => 'ids' ] );
                    if ( ! is_wp_error( $terms ) && $terms ) {
                        wp_set_object_terms( $new_id, $terms, $tax );
                    }
                }
                $warnings = [ 'Pas titel, slug, SEO-titel en meta description aan (die zijn meegekopieerd); het focuszoekwoord is leeg gelaten.' ];
                if ( isset( $input['slug'] ) ) {
                    $final = wp_unique_post_slug( sanitize_title( (string) $input['slug'] ), $new_id, 'publish', $post->post_type, $parent );
                    if ( $final !== sanitize_title( (string) $input['slug'] ) ) {
                        $warnings[] = 'Slug is al in gebruik; bij publiceren wordt het "' . $final . '".';
                    }
                }
                return mma_result( true, 'Kopie gemaakt als concept (ID ' . $new_id . '). Bekijk hem met my-site/preview-link.', [ 'post_id' => (int) $new_id, 'warnings' => $warnings, 'page' => mma_page_info( get_post( $new_id ) ) ] );
            }

            if ( 'trash' === $action ) {
                if ( ! in_array( $post->post_status, [ 'draft', 'pending', 'auto-draft' ], true ) ) {
                    return mma_result( false, 'Alleen concepten kunnen hier naar de prullenbak. Deze pagina is ' . $post->post_status . '; doe dat zelf in wp-admin als het echt moet.' );
                }
                if ( ! current_user_can( 'delete_post', $post->ID ) ) {
                    return mma_result( false, 'Geen rechten.' );
                }
                wp_trash_post( $post->ID );
                return mma_result( true, '"' . $post->post_title . '" staat in de prullenbak (terug te zetten via wp-admin → Pagina\'s → Prullenbak).' );
            }

            return mma_result( false, 'Onbekende action.' );
        },
    ] );

    // -------------------------------------------------------------------------
    // 39. Revisions
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/page-revisions', [
        'label'       => 'Page Revisions',
        'description' => 'WordPress-revisies van een pagina (titel, inhoud en dus ook de YOOtheme-layout). action=list {post_id, limit? (20)}: nieuwste eerst, met datum, auteur, grootte en aantal secties | get {revision_id, depth? (2)}: outline van die revisie en per sectie wat er t.o.v. nu anders is | restore {revision_id, dry_run?}: zet die revisie terug; de huidige versie blijft als revisie bewaard, dus ook terugzetten is terug te draaien. Status, slug, SEO-velden en template worden niet door revisies bewaard.',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'action' ],
            'properties' => [
                'action'      => [ 'type' => 'string', 'enum' => [ 'list', 'get', 'restore' ] ],
                'post_id'     => [ 'type' => 'integer' ],
                'revision_id' => [ 'type' => 'integer' ],
                'limit'       => [ 'type' => 'integer' ],
                'depth'       => [ 'type' => 'integer' ],
                'dry_run'     => [ 'type' => 'boolean' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => function ( $input ) {
            $id = (int) ( $input['post_id'] ?? 0 );
            if ( ! empty( $input['revision_id'] ) ) {
                $rev = mma_get_revision( $input['revision_id'] );
                if ( ! $rev || ( $id && (int) $rev->post_parent !== $id ) ) {
                    return false;
                }
                $id = (int) $rev->post_parent;
            }
            return $id ? current_user_can( 'edit_post', $id ) : false;
        },
        'execute_callback'    => function ( $input ) {
            $action   = (string) $input['action'];
            $sections = function ( $content ) {
                $tree = function_exists( 'ng_extract_builder_json' ) ? ng_extract_builder_json( (object) [ 'post_content' => $content ] ) : null;
                return is_array( $tree ) ? $tree : null;
            };

            if ( 'list' === $action ) {
                $post = get_post( (int) ( $input['post_id'] ?? 0 ) );
                if ( ! $post ) {
                    return mma_result( false, 'Post niet gevonden.' );
                }
                if ( ! wp_revisions_enabled( $post ) ) {
                    return mma_result( false, 'Revisies staan uit voor dit type (WP_POST_REVISIONS).' );
                }
                $limit = max( 1, min( 100, (int) ( $input['limit'] ?? 20 ) ) );
                $revs  = wp_get_post_revisions( $post->ID, [ 'posts_per_page' => $limit ] );
                $list  = [];
                foreach ( $revs as $r ) {
                    $tree   = $sections( $r->post_content );
                    $list[] = [
                        'revision_id' => (int) $r->ID,
                        'date'        => $r->post_modified,
                        'author'      => get_the_author_meta( 'display_name', $r->post_author ),
                        'autosave'    => (bool) wp_is_post_autosave( $r ),
                        'title'       => $r->post_title,
                        'bytes'       => strlen( $r->post_content ),
                        'sections'    => $tree ? count( (array) ( $tree['children'] ?? [] ) ) : null,
                        'is_current'  => $r->post_content === $post->post_content && $r->post_title === $post->post_title,
                    ];
                }
                return mma_result( true, count( $list ) . ' revisie(s), nieuwste eerst.', [ 'revisions' => $list, 'current_bytes' => strlen( $post->post_content ) ] );
            }

            $rev = mma_get_revision( $input['revision_id'] ?? 0 );
            if ( ! $rev ) {
                return mma_result( false, 'Revisie niet gevonden.' );
            }
            $post = get_post( $rev->post_parent );

            // Per top-level section of the revision: the same as now (maybe moved), changed, or gone; plus new sections.
            $rev_tree = $sections( $rev->post_content );
            $cur_tree = $sections( $post->post_content );
            $diff     = [];
            if ( $rev_tree && $cur_tree ) {
                $a     = array_values( (array) ( $rev_tree['children'] ?? [] ) );
                $b     = array_values( (array) ( $cur_tree['children'] ?? [] ) );
                $hash  = function ( $n ) { return md5( wp_json_encode( $n ) ); };
                $hb    = array_map( $hash, $b );
                $lb    = array_map( 'mma_section_label', $b );
                $used  = [];
                foreach ( $a as $i => $sec ) {
                    $label = mma_section_label( $sec );
                    $j     = array_search( $hash( $sec ), $hb, true );
                    if ( false !== $j && ! isset( $used[ $j ] ) ) {
                        $state = $j === $i ? 'gelijk' : 'gelijk, nu sectie ' . $j;
                    } elseif ( '' !== $label && false !== ( $j = array_search( $label, $lb, true ) ) && ! isset( $used[ $j ] ) ) {
                        $state = 'gewijzigd' . ( $j === $i ? '' : ', nu sectie ' . $j );
                    } else {
                        $j     = null;
                        $state = 'staat er nu niet meer';
                    }
                    if ( null !== $j ) {
                        $used[ $j ] = true;
                    }
                    $diff[] = [ 'section' => $i, 'label' => $label, 'state' => $state ];
                }
                foreach ( $b as $j => $sec ) {
                    if ( ! isset( $used[ $j ] ) ) {
                        $diff[] = [ 'section' => 'nu ' . $j, 'label' => $lb[ $j ], 'state' => 'nieuw sinds deze revisie' ];
                    }
                }
            }
            $summary = [
                'revision_id' => (int) $rev->ID,
                'date'        => $rev->post_modified,
                'title'       => $rev->post_title . ( $rev->post_title !== $post->post_title ? ' (nu: ' . $post->post_title . ')' : '' ),
                'bytes'       => strlen( $rev->post_content ) . ' (nu ' . strlen( $post->post_content ) . ')',
                'sections'    => $diff,
            ];

            if ( 'get' === $action ) {
                $lines = [];
                if ( $rev_tree ) {
                    mma_yt_outline( $rev_tree, '', 0, max( 1, min( 6, (int) ( $input['depth'] ?? 2 ) ) ), $lines );
                }
                return mma_result( true, 'Revisie van ' . $rev->post_modified . '.', $summary + [ 'outline' => $lines ] );
            }

            if ( 'restore' === $action ) {
                if ( ! empty( $input['dry_run'] ) ) {
                    return mma_result( true, 'Dry run: dit zou worden teruggezet.', $summary );
                }
                wp_save_post_revision( $post->ID ); // make sure the current state is kept
                $res = wp_restore_post_revision( $rev->ID );
                if ( ! $res || is_wp_error( $res ) ) {
                    return mma_result( false, 'Terugzetten mislukt.' );
                }
                return mma_result( true, 'Revisie van ' . $rev->post_modified . ' teruggezet. Leeg de cache als de pagina gepubliceerd is.', $summary );
            }
            return mma_result( false, 'Onbekende action.' );
        },
    ] );

    // -------------------------------------------------------------------------
    // 40. Search media library
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/search-media', [
        'label'       => 'Search Media',
        'description' => 'Zoek in de mediabibliotheek op titel, bestandsnaam, alt-tekst of bijschrift. {search?, type? (image | pdf | video | any; standaard image), missing_alt? (alleen afbeeldingen zonder alt), limit? (20, max 50), offset?, include_usage? (waar het bestand gebruikt wordt)} of {attachment_id} voor alle details incl. formaten en gebruik. "file" is het pad zoals YOOtheme het gebruikt (wp-content/uploads/...).',
        'category'    => 'content-management',
        'meta'        => $ro,
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'search'        => [ 'type' => 'string' ],
                'attachment_id' => [ 'type' => 'integer' ],
                'type'          => [ 'type' => 'string', 'enum' => [ 'image', 'pdf', 'video', 'any' ] ],
                'missing_alt'   => [ 'type' => 'boolean' ],
                'include_usage' => [ 'type' => 'boolean' ],
                'limit'         => [ 'type' => 'integer' ],
                'offset'        => [ 'type' => 'integer' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => function () { return current_user_can( 'upload_files' ); },
        'execute_callback'    => function ( $input ) {
            global $wpdb;
            if ( ! empty( $input['attachment_id'] ) ) {
                $id = (int) $input['attachment_id'];
                if ( 'attachment' !== get_post_type( $id ) ) {
                    return mma_result( false, 'Geen media-item.' );
                }
                return mma_result( true, 'Gevonden.', [ 'item' => mma_media_info( $id, true ) + [ 'used_on' => mma_media_usage( $id ) ] ] );
            }
            $type  = (string) ( $input['type'] ?? 'image' );
            $mimes = [ 'image' => 'image/%', 'pdf' => 'application/pdf', 'video' => 'video/%' ];
            $where = [ "p.post_type = 'attachment'" ];
            $vals  = [];
            if ( isset( $mimes[ $type ] ) ) {
                $where[] = 'p.post_mime_type LIKE %s';
                $vals[]  = $mimes[ $type ];
            }
            if ( ! empty( $input['search'] ) ) {
                $like    = '%' . $wpdb->esc_like( (string) $input['search'] ) . '%';
                $where[] = '(p.post_title LIKE %s OR f.meta_value LIKE %s OR a.meta_value LIKE %s OR p.post_excerpt LIKE %s)';
                array_push( $vals, $like, $like, $like, $like );
            }
            if ( ! empty( $input['missing_alt'] ) ) {
                $where[] = "(a.meta_value IS NULL OR a.meta_value = '') AND p.post_mime_type LIKE 'image/%%' AND p.post_mime_type <> 'image/svg+xml'";
            }
            $from   = "{$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file' LEFT JOIN {$wpdb->postmeta} a ON a.post_id = p.ID AND a.meta_key = '_wp_attachment_image_alt'";
            $sql_w  = implode( ' AND ', $where );
            $limit  = max( 1, min( 50, (int) ( $input['limit'] ?? 20 ) ) );
            $offset = max( 0, (int) ( $input['offset'] ?? 0 ) );
            $count_sql = "SELECT COUNT(DISTINCT p.ID) FROM $from WHERE $sql_w";
            $ids_sql   = "SELECT DISTINCT p.ID, p.post_date FROM $from WHERE $sql_w ORDER BY p.post_date DESC LIMIT %d OFFSET %d";
            $total = (int) $wpdb->get_var( $vals ? $wpdb->prepare( $count_sql, $vals ) : $count_sql ); // phpcs:ignore
            $ids   = $wpdb->get_col( $wpdb->prepare( $ids_sql, array_merge( $vals, [ $limit, $offset ] ) ) ); // phpcs:ignore
            $usage = ! empty( $input['include_usage'] );
            $items = array_map( function ( $id ) use ( $usage ) {
                $info = mma_media_info( (int) $id );
                if ( $usage ) {
                    $info['used_on'] = mma_media_usage( (int) $id, 8 );
                }
                return $info;
            }, $ids );
            return mma_result( true, count( $items ) . ' van ' . $total . ( $total > $offset + count( $items ) ? ' (gebruik offset voor meer)' : '' ) . '.', [ 'total' => $total, 'items' => $items ] );
        },
    ] );

    // -------------------------------------------------------------------------
    // 41. Menus
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/manage-menus', [
        'label'       => 'Manage Menus',
        'description' => 'WordPress-menu\'s (die YOOtheme toont in header, mobiel menu en footer). action=list: menu\'s met hun locaties | get {menu}: alle items als boom (item_id, titel, diepte, parent, doel) | add_item {menu, post_id OF url + title, title?, parent_item_id?, after_item_id? / before_item_id?} (zonder positie: achteraan, of als laatste subitem van parent_item_id) | update_item {menu, item_id, title?, url? (alleen eigen links), parent_item_id?, after_item_id? / before_item_id?, new_tab?} | remove_item {menu, item_id} (subitems schuiven een niveau op). "menu" = ID, slug of naam. Alleen gepubliceerde pagina\'s kunnen erin. Vóór elke wijziging wordt het hele menu als backup bewaard (type menu); terugzetten met my-site/restore-backup. Ondersteunt dry_run. Leeg daarna de cache.',
        'category'    => 'content-management',
        'meta'        => $rw,
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'action' ],
            'properties' => [
                'action'         => [ 'type' => 'string', 'enum' => [ 'list', 'get', 'add_item', 'update_item', 'remove_item' ] ],
                'menu'           => [ 'type' => [ 'string', 'integer' ] ],
                'item_id'        => [ 'type' => 'integer' ],
                'post_id'        => [ 'type' => 'integer' ],
                'url'            => [ 'type' => 'string' ],
                'title'          => [ 'type' => 'string' ],
                'parent_item_id' => [ 'type' => 'integer' ],
                'after_item_id'  => [ 'type' => 'integer' ],
                'before_item_id' => [ 'type' => 'integer' ],
                'new_tab'        => [ 'type' => 'boolean' ],
                'dry_run'        => [ 'type' => 'boolean' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => function () { return current_user_can( 'edit_theme_options' ); },
        'execute_callback'    => function ( $input ) {
            $action = (string) $input['action'];

            if ( 'list' === $action ) {
                $registered = get_registered_nav_menus();
                $locations  = get_nav_menu_locations();
                $menus      = [];
                foreach ( wp_get_nav_menus() as $m ) {
                    $locs = [];
                    foreach ( $locations as $loc => $mid ) {
                        if ( (int) $mid === (int) $m->term_id ) {
                            $locs[] = $loc . ( isset( $registered[ $loc ] ) ? ' (' . $registered[ $loc ] . ')' : '' );
                        }
                    }
                    $menus[] = [ 'id' => (int) $m->term_id, 'name' => $m->name, 'slug' => $m->slug, 'items' => (int) $m->count, 'locations' => $locs ];
                }
                $note = 'YOOtheme kan menu\'s ook via eigen menu-modules tonen (Customizer → Header/Footer/Mobiel); die staan niet als locatie hierboven.';
                return mma_result( true, count( $menus ) . ' menu(\'s). ' . $note, [ 'menus' => $menus, 'registered_locations' => $registered ] );
            }

            $menu = mma_menu_resolve( $input['menu'] ?? '' );
            if ( ! $menu ) {
                return mma_result( false, 'Menu niet gevonden. Gebruik action=list.' );
            }
            $menu_id = (int) $menu->term_id;
            $items   = mma_menu_items( $menu_id );
            $by_id   = [];
            foreach ( $items as $i ) {
                $by_id[ (int) $i->ID ] = $i;
            }
            $tree_out = function () use ( $menu_id ) {
                return array_map( function ( $row ) { return mma_menu_item_out( $row[0], $row[1] ); }, mma_menu_tree( mma_menu_items( $menu_id ) ) );
            };

            if ( 'get' === $action ) {
                return mma_result( true, $menu->name . ': ' . count( $items ) . ' item(s).', [ 'menu' => [ 'id' => $menu_id, 'name' => $menu->name ], 'items' => $tree_out() ] );
            }

            $dry    = ! empty( $input['dry_run'] );
            $parent = isset( $input['parent_item_id'] ) ? (int) $input['parent_item_id'] : null;
            $after  = (int) ( $input['after_item_id'] ?? 0 );
            $before = (int) ( $input['before_item_id'] ?? 0 );
            foreach ( [ $parent, $after, $before ] as $ref ) {
                if ( $ref && ! isset( $by_id[ $ref ] ) ) {
                    return mma_result( false, 'Item ' . $ref . ' zit niet in menu "' . $menu->name . '".' );
                }
            }
            // A sibling anchor decides the parent unless one is given.
            if ( null === $parent && ( $after || $before ) ) {
                $parent = (int) $by_id[ $after ?: $before ]->menu_item_parent;
            }
            if ( null !== $parent && ( $after || $before ) && (int) $by_id[ $after ?: $before ]->menu_item_parent !== $parent ) {
                return mma_result( false, 'after_item_id/before_item_id moet onder dezelfde parent_item_id hangen.' );
            }

            if ( 'add_item' === $action ) {
                if ( ! empty( $input['post_id'] ) ) {
                    $target = get_post( (int) $input['post_id'] );
                    if ( ! $target || in_array( $target->post_type, [ 'revision', 'attachment', 'nav_menu_item' ], true ) ) {
                        return mma_result( false, 'post_id niet gevonden.' );
                    }
                    if ( 'publish' !== $target->post_status ) {
                        return mma_result( false, '"' . $target->post_title . '" is nog niet gepubliceerd (' . $target->post_status . '). Bezoekers zouden een 404 krijgen; publiceer eerst.' );
                    }
                    $args = [ 'menu-item-object-id' => $target->ID, 'menu-item-object' => $target->post_type, 'menu-item-type' => 'post_type', 'menu-item-title' => (string) ( $input['title'] ?? '' ) ];
                    $desc = $target->post_title;
                } elseif ( ! empty( $input['url'] ) && ! empty( $input['title'] ) ) {
                    $url = esc_url_raw( (string) $input['url'] );
                    if ( '' === $url ) {
                        return mma_result( false, 'Ongeldige url.' );
                    }
                    $args = [ 'menu-item-type' => 'custom', 'menu-item-url' => $url, 'menu-item-title' => (string) $input['title'] ];
                    $desc = $input['title'] . ' (' . $url . ')';
                } else {
                    return mma_result( false, 'Geef post_id, of url + title.' );
                }
                if ( ! empty( $input['new_tab'] ) ) {
                    $args['menu-item-target'] = '_blank';
                }
                if ( $dry ) {
                    return mma_result( true, 'Dry run: zou "' . $desc . '" toevoegen aan ' . $menu->name . ( $parent ? ' onder "' . $by_id[ $parent ]->title . '"' : '' ) . '.' );
                }
                $backup = mma_backup( 'menu', $menu_id, mma_menu_snapshot( $menu_id ) );
                $args  += [ 'menu-item-status' => 'publish', 'menu-item-parent-id' => (int) $parent, 'menu-item-position' => count( $items ) + 1 ];
                $new_id = wp_update_nav_menu_item( $menu_id, 0, wp_slash( $args ) );
                if ( is_wp_error( $new_id ) ) {
                    return mma_result( false, $new_id->get_error_message() );
                }
                $placed = mma_menu_place( $menu_id, (int) $new_id, (int) $parent, $after, $before );
                if ( is_wp_error( $placed ) ) {
                    return mma_result( false, 'Toegevoegd, maar niet op de gevraagde plek: ' . $placed->get_error_message(), [ 'item_id' => (int) $new_id, 'backup_id' => $backup ] );
                }
                return mma_result( true, 'Toegevoegd aan ' . $menu->name . '. Leeg de cache.', [ 'item_id' => (int) $new_id, 'backup_id' => $backup, 'items' => $tree_out() ] );
            }

            $item_id = (int) ( $input['item_id'] ?? 0 );
            if ( ! isset( $by_id[ $item_id ] ) ) {
                return mma_result( false, 'item_id zit niet in menu "' . $menu->name . '".' );
            }
            $item = $by_id[ $item_id ];

            if ( 'update_item' === $action ) {
                $snap_item = null;
                foreach ( mma_menu_snapshot( $menu_id )['items'] as $s ) {
                    if ( $s['id'] === $item_id ) {
                        $snap_item = $s;
                    }
                }
                $changes = [];
                if ( isset( $input['title'] ) ) {
                    $snap_item['title'] = (string) $input['title'];
                    $changes[]          = 'titel';
                }
                if ( isset( $input['url'] ) ) {
                    if ( 'custom' !== $item->type ) {
                        return mma_result( false, 'url kan alleen bij eigen links; dit item verwijst naar een ' . $item->object . '.' );
                    }
                    $snap_item['url'] = esc_url_raw( (string) $input['url'] );
                    $changes[]        = 'url';
                }
                if ( isset( $input['new_tab'] ) ) {
                    $snap_item['target'] = $input['new_tab'] ? '_blank' : '';
                    $changes[]           = 'nieuw tabblad';
                }
                $move = null !== $parent || $after || $before;
                if ( $move ) {
                    $changes[] = 'positie';
                }
                if ( ! $changes ) {
                    return mma_result( false, 'Niets te wijzigen.' );
                }
                if ( $dry ) {
                    return mma_result( true, 'Dry run: zou wijzigen: ' . implode( ', ', $changes ) . '.' );
                }
                $backup = mma_backup( 'menu', $menu_id, mma_menu_snapshot( $menu_id ) );
                if ( array_diff( $changes, [ 'positie' ] ) ) {
                    $res = wp_update_nav_menu_item( $menu_id, $item_id, wp_slash( mma_menu_args_from_snapshot( $snap_item, (int) $item->menu_item_parent ) ) );
                    if ( is_wp_error( $res ) ) {
                        return mma_result( false, $res->get_error_message(), [ 'backup_id' => $backup ] );
                    }
                }
                if ( $move ) {
                    $placed = mma_menu_place( $menu_id, $item_id, null === $parent ? (int) $item->menu_item_parent : $parent, $after, $before );
                    if ( is_wp_error( $placed ) ) {
                        return mma_result( false, $placed->get_error_message(), [ 'backup_id' => $backup ] );
                    }
                }
                return mma_result( true, 'Bijgewerkt: ' . implode( ', ', $changes ) . '. Leeg de cache.', [ 'backup_id' => $backup, 'items' => $tree_out() ] );
            }

            if ( 'remove_item' === $action ) {
                $kids = array_filter( $items, function ( $i ) use ( $item_id ) { return (int) $i->menu_item_parent === $item_id; } );
                if ( $dry ) {
                    return mma_result( true, 'Dry run: zou "' . $item->title . '" verwijderen' . ( $kids ? '; ' . count( $kids ) . ' subitem(s) schuiven een niveau op' : '' ) . '.' );
                }
                $backup = mma_backup( 'menu', $menu_id, mma_menu_snapshot( $menu_id ) );
                foreach ( $kids as $k ) {
                    update_post_meta( $k->ID, '_menu_item_menu_item_parent', (string) (int) $item->menu_item_parent );
                }
                wp_delete_post( $item_id, true );
                return mma_result( true, '"' . $item->title . '" verwijderd. Ongedaan maken: my-site/restore-backup ' . $backup . '. Leeg de cache.', [ 'backup_id' => $backup, 'items' => $tree_out() ] );
            }

            return mma_result( false, 'Onbekende action.' );
        },
    ] );

    // -------------------------------------------------------------------------
    // 42. SEO overview
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/seo-overview', [
        'label'       => 'SEO Overview',
        'description' => 'SEO-check per pagina, gelezen uit de YOOtheme-layout (of de gewone inhoud): H1 en koppen, aantal woorden, interne links naar en vanaf de pagina (over de hele site geteld, plus of hij in een menu staat), afbeeldingen zonder alt, Yoast-titel (zoals Google hem ziet) en meta description met lengte, noindex, en of het focuszoekwoord in titel, H1, slug, description en intro staat. Geeft per pagina een lijst "issues". {post_type? (page | post | any; standaard any), status? (publish | any), post_ids?, only_issues? (alleen pagina\'s met issues), limit? (100)}. Met één post_id krijg je ook alle koppen, links en afbeeldingen.',
        'category'    => 'content-management',
        'meta'        => $ro,
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'post_type'   => [ 'type' => 'string', 'enum' => [ 'page', 'post', 'any' ] ],
                'status'      => [ 'type' => 'string', 'enum' => [ 'publish', 'any' ] ],
                'post_ids'    => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ],
                'only_issues' => [ 'type' => 'boolean' ],
                'limit'       => [ 'type' => 'integer' ],
            ],
        ],
        'output_schema'       => $out,
        'permission_callback' => $editor,
        'execute_callback'    => function ( $input ) {
            $types    = 'any' === ( $input['post_type'] ?? 'any' ) ? [ 'page', 'post' ] : [ (string) $input['post_type'] ];
            $statuses = 'any' === ( $input['status'] ?? 'publish' ) ? [ 'publish', 'draft', 'pending', 'private', 'future' ] : [ 'publish' ];

            // Link graph over all published pages/posts (inbound links count site-wide).
            $all = get_posts( [ 'post_type' => [ 'page', 'post' ], 'post_status' => 'publish', 'numberposts' => 400, 'orderby' => 'ID', 'order' => 'ASC', 'suppress_filters' => true ] );
            if ( ! empty( $input['post_ids'] ) ) {
                $targets = array_values( array_filter( array_map( 'get_post', array_map( 'intval', (array) $input['post_ids'] ) ) ) );
            } else {
                $targets = get_posts( [ 'post_type' => $types, 'post_status' => $statuses, 'numberposts' => max( 1, min( 200, (int) ( $input['limit'] ?? 100 ) ) ), 'orderby' => 'menu_order title', 'order' => 'ASC', 'suppress_filters' => true ] );
            }
            $docs    = [];
            $inbound = [];
            foreach ( array_merge( $all, $targets ) as $p ) {
                if ( isset( $docs[ $p->ID ] ) ) {
                    continue;
                }
                $doc = mma_seo_document( $p );
                $doc['internal'] = [];
                $doc['unresolved'] = [];
                foreach ( array_unique( $doc['links'] ) as $href ) {
                    $to = mma_seo_resolve_link( $href );
                    if ( null === $to ) {
                        continue;
                    }
                    if ( $to > 0 ) {
                        $doc['internal'][ $to ] = $href;
                        if ( 'publish' === $p->post_status && $to !== (int) $p->ID ) {
                            $inbound[ $to ][ $p->ID ] = true;
                        }
                    } else {
                        $doc['unresolved'][] = $href;
                    }
                }
                $docs[ $p->ID ] = $doc;
            }
            $in_menu = [];
            foreach ( wp_get_nav_menus() as $m ) {
                foreach ( mma_menu_items( (int) $m->term_id ) as $i ) {
                    if ( 'post_type' === $i->type ) {
                        $in_menu[ (int) $i->object_id ][] = $m->name;
                    }
                }
            }
            $front = (int) get_option( 'page_on_front' );

            $rows   = [];
            $counts = [];
            $detail = 1 === count( $targets );
            foreach ( $targets as $p ) {
                $doc   = $docs[ $p->ID ];
                $words = mma_seo_words( $doc['plain'] );
                $h1    = array_values( array_filter( $doc['headings'], function ( $h ) { return 'h1' === $h[0]; } ) );
                $title = mma_seo_rendered_title( $p );
                $desc  = trim( (string) get_post_meta( $p->ID, '_yoast_wpseo_metadesc', true ) );
                $kw    = trim( (string) get_post_meta( $p->ID, '_yoast_wpseo_focuskw', true ) );
                $noidx = '1' === get_post_meta( $p->ID, '_yoast_wpseo_meta-robots-noindex', true );
                $no_alt = array_values( array_filter( $doc['images'], function ( $img ) { return '' === $img[1] && ! preg_match( '~\.svg$~i', $img[0] ); } ) );
                $links_in = count( $inbound[ $p->ID ] ?? [] );
                $issues   = [];
                $add      = function ( $key, $text ) use ( &$issues, &$counts ) {
                    $issues[]       = $text;
                    $counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
                };
                $kw_check = null;

                if ( $noidx ) {
                    $add( 'Noindex', 'Staat op noindex (verder niet gecontroleerd)' );
                } else {
                if ( ! $h1 ) {
                    $add( 'Geen H1', 'Geen H1' );
                } elseif ( count( $h1 ) > 1 ) {
                    $add( 'Meerdere H1\'s', count( $h1 ) . ' H1\'s (één is beter)' );
                }
                if ( count( $words ) < 300 ) {
                    $add( 'Weinig tekst (<300 woorden)', 'Weinig tekst (' . count( $words ) . ' woorden)' );
                }
                if ( '' === $desc ) {
                    $add( 'Geen meta description', 'Geen meta description' );
                } elseif ( mb_strlen( $desc ) < 70 ) {
                    $add( 'Meta description kort', 'Meta description kort (' . mb_strlen( $desc ) . ' tekens)' );
                } elseif ( mb_strlen( $desc ) > 160 ) {
                    $add( 'Meta description lang', 'Meta description lang (' . mb_strlen( $desc ) . ' tekens, Google kapt af rond 155)' );
                }
                if ( mb_strlen( $title ) > 60 ) {
                    $add( 'SEO-titel lang', 'SEO-titel lang (' . mb_strlen( $title ) . ' tekens)' );
                }
                if ( 0 === $links_in && empty( $in_menu[ $p->ID ] ) && (int) $p->ID !== $front ) {
                    $add( 'Wees (geen links naar, niet in menu)', 'Geen interne links naar deze pagina en niet in een menu' );
                }
                if ( ! $doc['internal'] ) {
                    $add( 'Geen interne links vanaf de pagina', 'Geen interne links vanaf deze pagina' );
                }
                if ( $no_alt ) {
                    $add( 'Afbeeldingen zonder alt', count( $no_alt ) . ' afbeelding(en) zonder alt' );
                }
                if ( '' === $kw ) {
                    $add( 'Geen focuszoekwoord', 'Geen focuszoekwoord' );
                } else {
                    $nkw      = mma_seo_norm( $kw );
                    $slug_ok  = true;
                    foreach ( (int) $p->ID === $front ? [] : explode( '-', sanitize_title( $kw ) ) as $part ) {
                        if ( strlen( $part ) > 2 && false === strpos( $p->post_name, $part ) ) {
                            $slug_ok = false;
                        }
                    }
                    $kw_check = [
                        'seo_titel'   => false !== strpos( mma_seo_norm( $title ), $nkw ),
                        'h1'          => (bool) array_filter( $h1, function ( $h ) use ( $nkw ) { return false !== strpos( mma_seo_norm( $h[1] ), $nkw ); } ),
                        'slug'        => $slug_ok,
                        'description' => false !== strpos( mma_seo_norm( $desc ), $nkw ),
                        'intro'       => false !== strpos( mma_seo_norm( implode( ' ', array_slice( $words, 0, 150 ) ) ), $nkw ),
                        'aantal'      => substr_count( mma_seo_norm( $doc['plain'] ), $nkw ),
                    ];
                    $missing = array_keys( array_filter( $kw_check, function ( $v, $k ) { return 'aantal' !== $k && ! $v; }, ARRAY_FILTER_USE_BOTH ) );
                    if ( $missing ) {
                        $add( 'Focuszoekwoord ontbreekt op plekken', 'Focuszoekwoord "' . $kw . '" ontbreekt in: ' . implode( ', ', $missing ) );
                    }
                }
                } // end: not noindex
                if ( ! empty( $input['only_issues'] ) && ! $issues ) {
                    continue;
                }
                $row = [
                    'id'          => (int) $p->ID,
                    'title'       => $p->post_title,
                    'path'        => mma_page_path( $p ),
                    'status'      => $p->post_status,
                    'words'       => count( $words ),
                    'h1'          => array_map( function ( $h ) { return mb_substr( $h[1], 0, 80 ); }, $h1 ),
                    'links_in'    => $links_in,
                    'links_out'   => count( $doc['internal'] ),
                    'in_menu'     => $in_menu[ $p->ID ] ?? [],
                    'seo_title'   => $title . ' (' . mb_strlen( $title ) . ')',
                    'description' => mb_strlen( $desc ),
                    'focus'       => $kw,
                    'issues'      => $issues,
                ];
                if ( $kw_check ) {
                    $row['focus_check'] = $kw_check;
                }
                if ( $detail ) {
                    $row['headings']       = array_map( function ( $h ) { return $h[0] . ': ' . mb_substr( $h[1], 0, 90 ); }, $doc['headings'] );
                    $row['internal_links'] = array_map( function ( $id, $href ) { return [ 'to' => (int) $id, 'title' => get_the_title( $id ), 'href' => $href ]; }, array_keys( $doc['internal'] ), $doc['internal'] );
                    $row['linked_from']    = array_map( function ( $id ) { return [ 'id' => (int) $id, 'title' => get_the_title( $id ) ]; }, array_keys( $inbound[ $p->ID ] ?? [] ) );
                    $row['unresolved_links'] = array_values( array_unique( $doc['unresolved'] ) );
                    $row['images_no_alt']  = array_map( function ( $img ) { return $img[0]; }, $no_alt );
                    $row['meta_description'] = $desc;
                }
                $rows[] = $row;
            }
            arsort( $counts );
            return mma_result( true, count( $targets ) . ' pagina(\'s) bekeken, ' . count( array_filter( $rows, function ( $r ) { return $r['issues']; } ) ) . ' met issues. Interne links geteld over ' . count( $all ) . ' gepubliceerde pagina\'s/berichten.', [ 'summary' => $counts, 'pages' => $rows ] );
        },
    ] );
} );
