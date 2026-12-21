<?php
/**
 * Plugin Name: De Bruin Sitebeheer
 * Plugin URI:  https://github.com/Marijndebruin/de-bruin-sitebeheer
 * Description: Laat Claude via de MCP Adapter aan de site werken: pagina's, SEO, YOOtheme, menu's, media, redirects, caches en backups.
 * Version:     1.7.0
 * Requires at least: 6.9
 * Requires PHP: 8.1
 * Tested up to: 7.2
 * Update URI:  https://github.com/Marijndebruin/de-bruin-sitebeheer
 * Author:      Marijn
 * License:     GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'DBS_PLUGIN_FILE', __FILE__ );

/**
 * Object-level check for abilities that take a post_id. An unknown ID falls back to
 * the generic capability, so the ability itself can answer "niet gevonden".
 */
if ( ! function_exists( 'mma_can_edit_input_post' ) ) {
    function mma_can_edit_input_post( $input, $key = 'post_id' ) {
        $id = (int) ( $input[ $key ] ?? 0 );
        if ( $id && get_post( $id ) ) {
            return current_user_can( 'edit_post', $id );
        }
        return current_user_can( 'edit_posts' );
    }
}

/** Publishing, private and scheduled posts need the post type's publish capability. */
if ( ! function_exists( 'mma_can_set_status' ) ) {
    function mma_can_set_status( $post_type, $status ) {
        if ( ! in_array( $status, [ 'publish', 'private', 'future' ], true ) ) {
            return true;
        }
        $pto = get_post_type_object( $post_type );
        return $pto && current_user_can( $pto->cap->publish_posts );
    }
}

/**
 * YOOtheme renders builder props without escaping, so for users without unfiltered_html
 * new input is run through kses and script URLs are removed. Only apply this to incoming
 * values, never to a whole stored tree: that would rewrite content the user did not touch.
 */
if ( ! function_exists( 'mma_sanitize_builder_value' ) ) {
    function mma_sanitize_builder_value( $value ) {
        if ( current_user_can( 'unfiltered_html' ) ) {
            return $value;
        }
        return mma_kses_deep( $value );
    }

    function mma_kses_deep( $value ) {
        if ( is_array( $value ) ) {
            foreach ( $value as $k => $v ) {
                $value[ $k ] = mma_kses_deep( $v );
            }
            return $value;
        }
        if ( ! is_string( $value ) ) {
            return $value;
        }
        // Plain text and URLs skip kses, which would turn & into &amp;.
        if ( false !== strpos( $value, '<' ) ) {
            $value = wp_kses_post( $value );
        }
        $compact = strtolower( preg_replace( '~[\x00-\x20]+~', '', html_entity_decode( $value, ENT_QUOTES | ENT_HTML5 ) ) );
        if ( preg_match( '~^(javascript|vbscript):|^data:text/html~', $compact ) ) {
            return '';
        }
        return $value;
    }
}

/**
 * Option name that holds the YOOtheme Customizer config.
 * YOOtheme stores it in the theme mods of the ACTIVE stylesheet, so with a
 * child theme (valleedelignac.com: yootheme-child) it is not theme_mods_yootheme.
 */
if ( ! function_exists( 'mma_theme_mods_option' ) ) {
    function mma_theme_mods_option() {
        $candidates = array_unique( [ 'theme_mods_' . get_option( 'stylesheet' ), 'theme_mods_' . get_option( 'template' ), 'theme_mods_yootheme' ] );
        foreach ( $candidates as $name ) {
            $mods = get_option( $name );
            if ( is_array( $mods ) && ! empty( $mods['config'] ) ) {
                return $name;
            }
        }
        return 'theme_mods_' . get_option( 'stylesheet' );
    }
}

if ( ! function_exists( 'ng_extract_builder_json' ) ) {
    function ng_extract_builder_json( $post ) {
        $parts = explode( '<!--more-->', $post->post_content, 2 );
        if ( count( $parts ) < 2 ) {
            return new WP_Error( 'no_builder', 'Geen bestaande <!--more--> builder-marker gevonden op deze pagina.' );
        }
        $raw = trim( $parts[1] );
        if ( 0 === strpos( $raw, '<!--' ) ) {
            $raw = substr( $raw, 4 );
        }
        if ( '-->' === substr( trim( $raw ), -3 ) ) {
            $raw = substr( trim( $raw ), 0, -3 );
        }
        $raw = trim( $raw );
        $decoded = json_decode( $raw, true );
        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
            return new WP_Error( 'invalid_json', 'Kon bestaande builder-JSON niet parsen: ' . json_last_error_msg() );
        }
        return $decoded;
    }
}

if ( ! function_exists( 'ng_save_builder_json' ) ) {
    function ng_save_builder_json( $post, $builder_json ) {
        if ( ! isset( $builder_json['type'] ) || 'layout' !== $builder_json['type'] ) {
            return new WP_Error( 'invalid_root', 'Root node moet "type":"layout" zijn.' );
        }
        if ( ! isset( $builder_json['children'] ) || ! is_array( $builder_json['children'] ) ) {
            return new WP_Error( 'invalid_root', 'Root node mist een geldige "children" array.' );
        }

        $encoded = wp_json_encode( $builder_json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        if ( false === $encoded ) {
            return new WP_Error( 'encode_failed', 'JSON-encoding is mislukt.' );
        }
        $roundtrip = json_decode( $encoded, true );
        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $roundtrip ) ) {
            return new WP_Error( 'roundtrip_failed', 'JSON round-trip validatie mislukt, niet opgeslagen.' );
        }

        $parts = explode( '<!--more-->', $post->post_content, 2 );
        if ( count( $parts ) < 2 ) {
            return new WP_Error( 'no_builder', 'Geen bestaande <!--more--> builder-marker gevonden op deze pagina.' );
        }

        $new_content = $parts[0] . '<!--more-->' . "\n" . '<!-- ' . $encoded . ' -->';

        $result = wp_update_post( wp_slash( [
            'ID'           => $post->ID,
            'post_content' => $new_content,
        ] ), true );

        if ( is_wp_error( $result ) ) {
            return $result;
        }
        return true;
    }
}

if ( ! function_exists( 'ng_build_yootheme_block' ) ) {
    function ng_build_yootheme_block( $block_type, $params ) {
        $params = is_array( $params ) ? $params : [];

        switch ( $block_type ) {

            case 'hero':
                if ( empty( $params['title'] ) ) {
                    return new WP_Error( 'missing_param', 'hero vereist "title".' );
                }
                $children = [
                    [ 'type' => 'headline', 'props' => [
                        'content'       => $params['title'],
                        'title_element' => 'h1',
                    ] ],
                ];
                if ( ! empty( $params['subtitle'] ) ) {
                    $children[] = [ 'type' => 'text', 'props' => [
                        'content'       => '<p>' . $params['subtitle'] . '</p>',
                        'margin'       => 'medium',
                    ] ];
                }
                if ( ! empty( $params['button_text'] ) && ! empty( $params['button_link'] ) ) {
                    $children[] = [ 'type' => 'button', 'props' => [
                        'grid_column_gap' => 'small',
                        'grid_row_gap'    => 'small',
                        'margin'         => 'medium',
                        'text_align'      => 'left',
                    ], 'children' => [
                        [ 'type' => 'button_item', 'props' => [
                            'button_style' => 'primary',
                            'content'      => $params['button_text'],
                            'link'         => $params['button_link'],
                        ] ],
                    ] ];
                }

                $section_props = [
                    'image_position'   => 'center-center',
                    'style'            => $params['style'] ?? 'default',
                    'title_breakpoint' => 'xl',
                    'title_position'   => 'top-left',
                    'title_rotation'   => 'left',
                    'vertical_align'   => 'middle',
                    'width'            => 'default',
                    'padding'          => 'large',
                ];
                if ( ! empty( $params['image'] ) ) {
                    $section_props['image']      = $params['image'];
                    $section_props['image_size'] = 'cover';
                }

                return [
                    'type'     => 'section',
                    'props'    => $section_props,
                    'children' => [
                        [ 'type' => 'row', 'children' => [
                            [ 'type' => 'column', 'props' => [
                                'image_position'             => 'center-center',
                                'position_sticky_breakpoint' => 'm',
                            ], 'children' => $children ],
                        ] ],
                    ],
                ];

            case 'text_image':
                if ( empty( $params['title'] ) || empty( $params['text'] ) || empty( $params['image'] ) ) {
                    return new WP_Error( 'missing_param', 'text_image vereist "title", "text" en "image".' );
                }
                $text_children = [
                    [ 'type' => 'headline', 'props' => [
                        'content'       => $params['title'],
                        'title_element' => 'h2',
                    ] ],
                    [ 'type' => 'text', 'props' => [
                        'content'       => '<p>' . $params['text'] . '</p>',
                        'margin'       => 'default',
                    ] ],
                ];
                if ( ! empty( $params['button_text'] ) && ! empty( $params['button_link'] ) ) {
                    $text_children[] = [ 'type' => 'button', 'props' => [
                        'grid_column_gap' => 'small',
                        'grid_row_gap'    => 'small',
                        'margin'         => 'medium',
                        'text_align'      => 'left',
                    ], 'children' => [
                        [ 'type' => 'button_item', 'props' => [
                            'button_style' => 'primary',
                            'content'      => $params['button_text'],
                            'link'         => $params['button_link'],
                        ] ],
                    ] ];
                }

                $image_column = [ 'type' => 'column', 'props' => [
                    'image_position'             => 'center-center',
                    'position_sticky_breakpoint' => 'm',
                    'width_medium'               => '1-2',
                ], 'children' => [
                    [ 'type' => 'image', 'props' => [
                        'image'           => $params['image'],
                        'image_svg_color' => 'emphasis',
                        'margin'         => 'default',
                    ] ],
                ] ];
                $text_column = [ 'type' => 'column', 'props' => [
                    'image_position'             => 'center-center',
                    'position_sticky_breakpoint' => 'm',
                    'vertical_align'             => 'middle',
                    'width_medium'               => '1-2',
                ], 'children' => $text_children ];

                $columns = ( 'right' === ( $params['image_side'] ?? 'left' ) )
                    ? [ $text_column, $image_column ]
                    : [ $image_column, $text_column ];

                return [
                    'type'     => 'section',
                    'props'    => [
                        'image_position'   => 'center-center',
                        'style'            => $params['style'] ?? 'default',
                        'title_breakpoint' => 'xl',
                        'title_position'   => 'top-left',
                        'title_rotation'   => 'left',
                        'vertical_align'   => 'middle',
                        'width'            => 'default',
                    ],
                    'children' => [
                        [ 'type' => 'row', 'props' => [ 'layout' => '1-2,1-2' ], 'children' => $columns ],
                    ],
                ];

            case 'features_grid':
                if ( empty( $params['items'] ) || ! is_array( $params['items'] ) ) {
                    return new WP_Error( 'missing_param', 'features_grid vereist "items" (array van {title, content, image?}).' );
                }
                $grid_items = [];
                foreach ( $params['items'] as $item ) {
                    if ( empty( $item['title'] ) ) {
                        continue;
                    }
                    $item_props = [
                        'title'   => $item['title'],
                        'content' => '<p>' . ( $item['content'] ?? '' ) . '</p>',
                    ];
                    if ( ! empty( $item['image'] ) ) {
                        $item_props['image'] = $item['image'];
                    }
                    $grid_items[] = [ 'type' => 'grid_item', 'props' => $item_props ];
                }
                if ( empty( $grid_items ) ) {
                    return new WP_Error( 'missing_param', 'features_grid heeft minstens 1 geldig item nodig (met "title").' );
                }

                $column_children = [];
                if ( ! empty( $params['title'] ) ) {
                    $column_children[] = [ 'type' => 'headline', 'props' => [
                        'content'       => $params['title'],
                        'text_align'    => 'center',
                        'title_element' => 'h2',
                    ] ];
                }
                if ( ! empty( $params['subtitle'] ) ) {
                    $column_children[] = [ 'type' => 'headline', 'props' => [
                        'content'       => $params['subtitle'],
                        'text_align'    => 'center',
                        'title_element' => 'h4',
                    ] ];
                }
                $column_children[] = [ 'type' => 'grid', 'props' => [
                    'content_column_breakpoint' => 'm',
                    'filter_align'              => 'left',
                    'filter_all'                => true,
                    'filter_grid_breakpoint'    => 'm',
                    'filter_grid_width'         => 'auto',
                    'filter_position'           => 'top',
                    'filter_style'              => 'tab',
                    'grid_default'              => '1',
                    'grid_medium'               => (string) min( 4, max( 1, count( $grid_items ) ) ),
                    'image_align'               => 'top',
                    'image_grid_breakpoint'     => 'm',
                    'image_grid_width'          => '1-2',
                    'image_svg_color'           => 'emphasis',
                    'item_animation'            => true,
                    'lightbox_bg_close'         => true,
                    'link_style'                => 'default',
                    'link_text'                 => 'Read more',
                    'margin'                   => 'default',
                    'meta_align'                => 'below-title',
                    'meta_element'              => 'div',
                    'meta_style'                => 'text-meta',
                    'show_content'              => true,
                    'show_hover_image'          => true,
                    'show_hover_video'          => true,
                    'show_image'                => true,
                    'show_link'                 => true,
                    'show_meta'                 => true,
                    'show_title'                => true,
                    'show_video'                => true,
                    'title_align'               => 'top',
                    'title_element'             => 'h3',
                    'title_grid_breakpoint'     => 'm',
                    'title_grid_width'          => '1-2',
                    'title_hover_style'         => 'reset',
                ], 'children' => $grid_items ];

                return [
                    'type'     => 'section',
                    'props'    => [
                        'image_position'   => 'center-center',
                        'style'            => $params['style'] ?? 'default',
                        'title_breakpoint' => 'xl',
                        'title_position'   => 'top-left',
                        'title_rotation'   => 'left',
                        'vertical_align'   => 'middle',
                        'width'            => 'default',
                    ],
                    'children' => [
                        [ 'type' => 'row', 'children' => [
                            [ 'type' => 'column', 'props' => [
                                'image_position'             => 'center-center',
                                'position_sticky_breakpoint' => 'm',
                            ], 'children' => $column_children ],
                        ] ],
                    ],
                ];

            case 'cta':
                if ( empty( $params['title'] ) ) {
                    return new WP_Error( 'missing_param', 'cta vereist "title".' );
                }
                $cta_children = [
                    [ 'type' => 'headline', 'props' => [
                        'content'       => $params['title'],
                        'text_align'    => 'center',
                        'title_element' => 'h2',
                    ] ],
                ];
                if ( ! empty( $params['text'] ) ) {
                    $cta_children[] = [ 'type' => 'text', 'props' => [
                        'content'       => '<p>' . $params['text'] . '</p>',
                        'text_align'    => 'center',
                        'margin'       => 'medium',
                    ] ];
                }
                if ( ! empty( $params['button_text'] ) && ! empty( $params['button_link'] ) ) {
                    $cta_children[] = [ 'type' => 'button', 'props' => [
                        'text_align' => 'center',
                        'margin'    => 'medium',
                    ], 'children' => [
                        [ 'type' => 'button_item', 'props' => [
                            'button_style' => 'primary',
                            'content'      => $params['button_text'],
                            'link'         => $params['button_link'],
                        ] ],
                    ] ];
                }

                $cta_section_props = [
                    'image_position'   => 'center-center',
                    'image_size'       => 'cover',
                    'style'            => $params['style'] ?? 'primary',
                    'padding'          => 'large',
                    'title_breakpoint' => 'xl',
                    'title_position'   => 'top-left',
                    'title_rotation'   => 'left',
                    'vertical_align'   => 'middle',
                    'width'            => 'default',
                ];
                if ( ! empty( $params['image'] ) ) {
                    $cta_section_props['image']        = $params['image'];
                    $cta_section_props['media_overlay'] = 'rgba(0,0,0,0.5)';
                }

                return [
                    'type'     => 'section',
                    'props'    => $cta_section_props,
                    'children' => [
                        [ 'type' => 'row', 'children' => [
                            [ 'type' => 'column', 'props' => [
                                'vertical_align'             => 'middle',
                                'image_position'             => 'center-center',
                                'position_sticky_breakpoint' => 'm',
                            ], 'children' => $cta_children ],
                        ] ],
                    ],
                ];

            default:
                return new WP_Error( 'unknown_block_type', 'Onbekend block_type: ' . $block_type . '. Geldige types: hero, text_image, features_grid, cta.' );
        }
    }
}

// 
// 
// 

add_action( 'wp_abilities_api_categories_init', function () {
    wp_register_ability_category( 'content-management', [
        'label'       => 'Content Management',
        'description' => 'Abilities for managing WordPress posts, pages, and SEO metadata.',
    ] );
} );

add_action( 'wp_abilities_api_init', function () {

    // -------------------------------------------------------------------------
    // 1. Update Yoast SEO meta (title + description) for a post
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/update-yoast-seo-meta', [
        'label'       => 'Update Yoast SEO Meta',
        'description' => 'Update the Yoast SEO title and/or meta description for a specific post or page.',
        'category'    => 'content-management',
        'meta' => [
            'mcp'         => [ 'public' => true ],
            'annotations' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => true ],
        ],
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'post_id' ],
            'properties' => [
                'post_id'          => [ 'type' => 'integer', 'description' => 'The ID of the post or page to update.' ],
                'seo_title'        => [ 'type' => 'string',  'description' => 'The new Yoast SEO title (leave empty to keep existing).' ],
                'meta_description' => [ 'type' => 'string',  'description' => 'The new Yoast meta description (leave empty to keep existing).' ],
                'focus_keyword'    => [ 'type' => 'string',  'description' => 'The focus keyphrase for Yoast SEO analysis.' ],
                'noindex'          => [ 'type' => 'boolean', 'description' => 'true = noindex this page; false = back to the default for its post type. Omit to leave unchanged.' ],
            ],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'success' => [ 'type' => 'boolean' ],
                'post_id' => [ 'type' => 'integer' ],
                'message' => [ 'type' => 'string' ],
            ],
        ],
        'permission_callback' => function ( $input ) { return mma_can_edit_input_post( $input ); },
        'execute_callback' => function ( $input ) {
            $post_id = intval( $input['post_id'] );
            if ( ! get_post( $post_id ) ) {
                return [ 'success' => false, 'post_id' => $post_id, 'message' => 'Post not found.' ];
            }
            if ( ! empty( $input['seo_title'] ) ) {
                update_post_meta( $post_id, '_yoast_wpseo_title', sanitize_text_field( $input['seo_title'] ) );
            }
            if ( ! empty( $input['meta_description'] ) ) {
                update_post_meta( $post_id, '_yoast_wpseo_metadesc', sanitize_textarea_field( $input['meta_description'] ) );
            }
            if ( ! empty( $input['focus_keyword'] ) ) {
                update_post_meta( $post_id, '_yoast_wpseo_focuskw', sanitize_text_field( $input['focus_keyword'] ) );
            }
            if ( isset( $input['noindex'] ) ) {
                if ( $input['noindex'] ) {
                    update_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', '1' );
                } else {
                    delete_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex' );
                }
            }
            return [ 'success' => true, 'post_id' => $post_id, 'message' => 'Yoast SEO meta updated successfully.' ];
        },
    ] );

    // -------------------------------------------------------------------------
    // 2. Update post content and/or title
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/update-post-content', [
        'label'       => 'Update Post Content',
        'description' => 'Update the title and/or content body of an existing post or page.',
        'category'    => 'content-management',
        'meta' => [
            'mcp'         => [ 'public' => true ],
            'annotations' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => true ],
        ],
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'post_id' ],
            'properties' => [
                'post_id'      => [ 'type' => 'integer', 'description' => 'The ID of the post or page to update.' ],
                'post_title'   => [ 'type' => 'string',  'description' => 'New title for the post (leave empty to keep existing).' ],
                'post_content' => [ 'type' => 'string',  'description' => 'New content body for the post (leave empty to keep existing).' ],
                'post_status'  => [ 'type' => 'string',  'description' => 'Post status: publish, draft, or private.', 'enum' => [ 'publish', 'draft', 'private' ] ],
            ],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'success' => [ 'type' => 'boolean' ],
                'post_id' => [ 'type' => 'integer' ],
                'message' => [ 'type' => 'string' ],
            ],
        ],
        'permission_callback' => function ( $input ) {
            if ( ! mma_can_edit_input_post( $input ) ) {
                return false;
            }
            $post = get_post( (int) ( $input['post_id'] ?? 0 ) );
            return ! $post || empty( $input['post_status'] ) || mma_can_set_status( $post->post_type, $input['post_status'] );
        },
        'execute_callback' => function ( $input ) {
            $post_id = intval( $input['post_id'] );
            if ( ! get_post( $post_id ) ) {
                return [ 'success' => false, 'post_id' => $post_id, 'message' => 'Post not found.' ];
            }
            $update_args = [ 'ID' => $post_id ];
            if ( ! empty( $input['post_title'] ) )   $update_args['post_title']   = sanitize_text_field( $input['post_title'] );
            if ( ! empty( $input['post_content'] ) )  $update_args['post_content']  = wp_kses_post( $input['post_content'] );
            if ( ! empty( $input['post_status'] ) )   $update_args['post_status']   = $input['post_status'];
            $result = wp_update_post( $update_args, true );
            if ( is_wp_error( $result ) ) {
                return [ 'success' => false, 'post_id' => $post_id, 'message' => $result->get_error_message() ];
            }
            return [ 'success' => true, 'post_id' => $post_id, 'message' => 'Post updated successfully.' ];
        },
    ] );

    // -------------------------------------------------------------------------
    // 3. Create a new post or page
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/create-post', [
        'label'       => 'Create Post or Page',
        'description' => 'Create a new WordPress post or page with optional SEO meta.',
        'category'    => 'content-management',
        'meta' => [
            'mcp'         => [ 'public' => true ],
            'annotations' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ],
        ],
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'post_title' ],
            'properties' => [
                'post_title'       => [ 'type' => 'string', 'description' => 'Title of the new post or page.' ],
                'post_content'     => [ 'type' => 'string', 'description' => 'Body content of the post.' ],
                'post_status'      => [ 'type' => 'string', 'description' => 'Status: publish, draft, or private. Defaults to draft.', 'enum' => [ 'publish', 'draft', 'private' ], 'default' => 'draft' ],
                'post_type'        => [ 'type' => 'string', 'description' => 'Post type: post or page. Defaults to post.', 'enum' => [ 'post', 'page' ], 'default' => 'post' ],
                'seo_title'        => [ 'type' => 'string', 'description' => 'Optional Yoast SEO title.' ],
                'meta_description' => [ 'type' => 'string', 'description' => 'Optional Yoast meta description.' ],
            ],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'success'  => [ 'type' => 'boolean' ],
                'post_id'  => [ 'type' => 'integer' ],
                'post_url' => [ 'type' => 'string' ],
                'message'  => [ 'type' => 'string' ],
            ],
        ],
        'permission_callback' => function ( $input ) {
            $pto = get_post_type_object( $input['post_type'] ?? 'post' );
            if ( ! $pto || ! current_user_can( $pto->cap->create_posts ) ) {
                return false;
            }
            return mma_can_set_status( $pto->name, $input['post_status'] ?? 'draft' );
        },
        'execute_callback' => function ( $input ) {
            $post_id = wp_insert_post( [
                'post_title'   => sanitize_text_field( $input['post_title'] ),
                'post_content' => wp_kses_post( $input['post_content'] ?? '' ),
                'post_status'  => $input['post_status'] ?? 'draft',
                'post_type'    => $input['post_type'] ?? 'post',
            ], true );
            if ( is_wp_error( $post_id ) ) {
                return [ 'success' => false, 'post_id' => 0, 'post_url' => '', 'message' => $post_id->get_error_message() ];
            }
            if ( ! empty( $input['seo_title'] ) ) {
                update_post_meta( $post_id, '_yoast_wpseo_title', sanitize_text_field( $input['seo_title'] ) );
            }
            if ( ! empty( $input['meta_description'] ) ) {
                update_post_meta( $post_id, '_yoast_wpseo_metadesc', sanitize_textarea_field( $input['meta_description'] ) );
            }
            return [ 'success' => true, 'post_id' => $post_id, 'post_url' => get_permalink( $post_id ), 'message' => 'Post created successfully.' ];
        },
    ] );

    // -------------------------------------------------------------------------
    // 4. List posts with their SEO meta
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/list-posts-with-seo', [
        'label'       => 'List Posts with SEO Meta',
        'description' => 'Retrieve a list of posts including their Yoast SEO title, meta description, and focus keyword.',
        'category'    => 'content-management',
        'meta' => [
            'mcp'         => [ 'public' => true ],
            'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
        ],
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'numberposts' => [ 'type' => 'integer', 'description' => 'Number of posts to retrieve. Defaults to 10.', 'default' => 10, 'minimum' => 1, 'maximum' => 50 ],
                'post_status' => [ 'type' => 'string',  'description' => 'Filter by post status. Defaults to publish.', 'enum' => [ 'publish', 'draft', 'private', 'any' ], 'default' => 'publish' ],
                'post_type'   => [ 'type' => 'string',  'description' => 'Post type to list. Defaults to post.', 'enum' => [ 'post', 'page' ], 'default' => 'post' ],
            ],
        ],
        'output_schema' => [
            'type'  => 'array',
            'items' => [
                'type'       => 'object',
                'properties' => [
                    'ID'               => [ 'type' => 'integer' ],
                    'post_title'       => [ 'type' => 'string' ],
                    'post_status'      => [ 'type' => 'string' ],
                    'post_url'         => [ 'type' => 'string' ],
                    'seo_title'        => [ 'type' => 'string' ],
                    'meta_description' => [ 'type' => 'string' ],
                    'focus_keyword'    => [ 'type' => 'string' ],
                ],
            ],
        ],
        'permission_callback' => function ( $input ) {
            $pto = get_post_type_object( $input['post_type'] ?? 'post' );
            return $pto && current_user_can( $pto->cap->edit_posts );
        },
        'execute_callback' => function ( $input ) {
            $posts = get_posts( [
                'numberposts' => $input['numberposts'] ?? 10,
                'post_status' => $input['post_status'] ?? 'publish',
                'post_type'   => $input['post_type'] ?? 'post',
                'perm'        => 'readable',
            ] );
            // perm=readable only covers private posts; drafts of others need this check.
            $posts = array_values( array_filter( $posts, function ( $p ) { return current_user_can( 'read_post', $p->ID ); } ) );
            return array_map( function ( $post ) {
                return [
                    'ID'               => $post->ID,
                    'post_title'       => $post->post_title,
                    'post_status'      => $post->post_status,
                    'post_url'         => get_permalink( $post->ID ),
                    'seo_title'        => get_post_meta( $post->ID, '_yoast_wpseo_title', true ) ?: '',
                    'meta_description' => get_post_meta( $post->ID, '_yoast_wpseo_metadesc', true ) ?: '',
                    'focus_keyword'    => get_post_meta( $post->ID, '_yoast_wpseo_focuskw', true ) ?: '',
                ];
            }, $posts );
        },
    ] );
    // 
    // 
    // 
    // 
    // 
    // -------------------------------------------------------------------------
    // 5. Inspect post meta (discover YOOtheme JSON meta key)
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/inspect-post-meta', [
        'label'       => 'Inspect Post Meta',
        'description' => 'Lijst alle postmeta keys van een post/pagina, met markering welke JSON bevatten (zoals de YOOtheme builder-data) — om de juiste meta key te vinden.',
        'category'    => 'content-management',
        'meta' => [
            'mcp'         => [ 'public' => true ],
            'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
        ],
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'post_id' ],
            'properties' => [
                'post_id' => [ 'type' => 'integer', 'description' => 'ID van de post of pagina om te inspecteren.' ],
            ],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'post_id'    => [ 'type' => 'integer' ],
                'post_title' => [ 'type' => 'string' ],
                'meta_keys'  => [ 'type' => 'object' ],
            ],
        ],
        'permission_callback' => function ( $input ) { return mma_can_edit_input_post( $input ); },
        'execute_callback' => function ( $input ) {
            $post_id = (int) $input['post_id'];
            $post    = get_post( $post_id );

            if ( ! $post ) {
                return new WP_Error( 'not_found', 'Post niet gevonden.' );
            }

            $all_meta = get_post_meta( $post_id );
            $summary  = [];

            foreach ( $all_meta as $key => $values ) {
                $value = $values[0] ?? '';
                $summary[ $key ] = [
                    'length'  => strlen( $value ),
                    'is_json' => ( json_decode( $value ) !== null && json_last_error() === JSON_ERROR_NONE ),
                    'preview' => substr( $value, 0, 120 ),
                ];
            }

            return [
                'post_id'    => $post_id,
                'post_title' => $post->post_title,
                'meta_keys'  => $summary,
            ];
        },
    ] );
    // -------------------------------------------------------------------------
    // 6. Get raw post_content, incl. extracted YOOtheme builder block (if any)
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/get-post-raw-content', [
        'label'       => 'Get Post Raw Content',
        'description' => 'Retrieve the raw post_content of a post/page, plus the parsed YOOtheme Builder block (if the page uses one) so its JSON structure can be inspected.',
        'category'    => 'content-management',
        'meta' => [
            'mcp'         => [ 'public' => true ],
            'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
        ],
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'post_id' ],
            'properties' => [
                'post_id' => [ 'type' => 'integer', 'description' => 'ID van de post of pagina.' ],
            ],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'post_id'            => [ 'type' => 'integer' ],
                'post_title'         => [ 'type' => 'string' ],
                'content_length'     => [ 'type' => 'integer' ],
                'has_yootheme_block' => [ 'type' => 'boolean' ],
                'raw_content'        => [ 'type' => 'string' ],
                'yootheme_blocks'    => [ 'type' => 'array' ],
            ],
        ],
        'permission_callback' => function ( $input ) { return mma_can_edit_input_post( $input ); },
        'execute_callback' => function ( $input ) {
            $post_id = (int) $input['post_id'];
            $post    = get_post( $post_id );

            if ( ! $post ) {
                return new WP_Error( 'not_found', 'Post niet gevonden.' );
            }

            $blocks = parse_blocks( $post->post_content );
            $yootheme_blocks = [];

            $walk = function ( $blocks ) use ( &$walk, &$yootheme_blocks ) {
                foreach ( $blocks as $block ) {
                    if ( ! empty( $block['blockName'] ) && false !== strpos( $block['blockName'], 'yootheme' ) ) {
                        $yootheme_blocks[] = $block['attrs'] ?? [];
                    }
                    if ( ! empty( $block['innerBlocks'] ) ) {
                        $walk( $block['innerBlocks'] );
                    }
                }
            };
            $walk( $blocks );

            return [
                'post_id'            => $post_id,
                'post_title'         => $post->post_title,
                'content_length'     => strlen( $post->post_content ),
                'has_yootheme_block' => ! empty( $yootheme_blocks ),
                'raw_content'        => $post->post_content,
                'yootheme_blocks'    => $yootheme_blocks,
            ];
        },
    ] );
    // -------------------------------------------------------------------------
    // 7. Get the parsed YOOtheme Builder JSON tree for a post/page
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/get-yootheme-builder-json', [
        'label'       => 'Get YOOtheme Builder JSON',
        'description' => 'Extracts and parses the YOOtheme Builder JSON tree (sections/rows/columns/elements) stored after the <!--more--> marker in post_content.',
        'category'    => 'content-management',
        'meta' => [
            'mcp'         => [ 'public' => true ],
            'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
        ],
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'post_id' ],
            'properties' => [
                'post_id' => [ 'type' => 'integer', 'description' => 'ID van de post of pagina.' ],
            ],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'post_id'       => [ 'type' => 'integer' ],
                'post_title'    => [ 'type' => 'string' ],
                'found'         => [ 'type' => 'boolean' ],
                'json_length'   => [ 'type' => 'integer' ],
                'builder_json'  => [ 'type' => 'object' ],
                'parse_error'   => [ 'type' => 'string' ],
            ],
        ],
        'permission_callback' => function ( $input ) { return mma_can_edit_input_post( $input ); },
        'execute_callback' => function ( $input ) {
            $post_id = (int) $input['post_id'];
            $post    = get_post( $post_id );

            if ( ! $post ) {
                return new WP_Error( 'not_found', 'Post niet gevonden.' );
            }

            $parts = explode( '<!--more-->', $post->post_content, 2 );

            if ( count( $parts ) < 2 ) {
                return [
                    'post_id'      => $post_id,
                    'post_title'   => $post->post_title,
                    'found'        => false,
                    'json_length'  => 0,
                    'builder_json' => null,
                    'parse_error'  => 'Geen <!--more--> marker gevonden in post_content.',
                ];
            }

            $raw = trim( $parts[1] );
            // Strip the HTML comment wrapper <!-- ... -->
            if ( 0 === strpos( $raw, '<!--' ) ) {
                $raw = substr( $raw, 4 );
            }
            if ( '-->' === substr( trim( $raw ), -3 ) ) {
                $raw = substr( trim( $raw ), 0, -3 );
            }
            $raw = trim( $raw );

            $decoded = json_decode( $raw, true );
            $error   = json_last_error() === JSON_ERROR_NONE ? '' : json_last_error_msg();

            return [
                'post_id'      => $post_id,
                'post_title'   => $post->post_title,
                'found'        => true,
                'json_length'  => strlen( $raw ),
                'builder_json' => $decoded,
                'parse_error'  => $error,
            ];
        },
    ] );

    // -------------------------------------------------------------------------
    // 8. Update (overwrite) the YOOtheme Builder JSON tree for a post/page
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/update-yootheme-builder-json', [
        'label'       => 'Update YOOtheme Builder JSON',
        'description' => 'Overwrite the YOOtheme Builder JSON tree stored after the <!--more--> marker in post_content. Validates structure before saving; the fallback HTML before <!--more--> is left untouched. WordPress automatically keeps a revision of the previous content.',
        'category'    => 'content-management',
        'meta' => [
            'mcp'         => [ 'public' => true ],
            'annotations' => [ 'readonly' => false, 'destructive' => true, 'idempotent' => true ],
        ],
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'post_id', 'builder_json' ],
            'properties' => [
                'post_id'      => [ 'type' => 'integer', 'description' => 'ID van de post of pagina.' ],
                'builder_json' => [ 'type' => 'object', 'description' => 'De volledige nieuwe builder-JSON boom, moet {"type":"layout","children":[...]} zijn.' ],
            ],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'success'  => [ 'type' => 'boolean' ],
                'post_id'  => [ 'type' => 'integer' ],
                'message'  => [ 'type' => 'string' ],
                'warnings' => [ 'type' => 'array' ],
            ],
        ],
        'permission_callback' => function ( $input ) {
            $post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
            return $post_id ? current_user_can( 'edit_post', $post_id ) : current_user_can( 'edit_posts' );
        },
        'execute_callback' => function ( $input ) {
            $post_id = (int) $input['post_id'];
            $post    = get_post( $post_id );

            if ( ! $post ) {
                return [ 'success' => false, 'post_id' => $post_id, 'message' => 'Post niet gevonden.' ];
            }

            $builder_json = mma_sanitize_builder_value( $input['builder_json'] );
            if ( is_array( $builder_json ) && empty( $builder_json['version'] ) && function_exists( 'mma_yt_theme_version' ) && mma_yt_theme_version() ) {
                $builder_json = [ 'type' => $builder_json['type'] ?? null, 'version' => mma_yt_theme_version() ] + $builder_json;
            }

            // -- Validate minimal required shape before touching anything --
            if ( ! is_array( $builder_json ) ) {
                return [ 'success' => false, 'post_id' => $post_id, 'message' => 'builder_json is geen object/array.' ];
            }
            if ( ! isset( $builder_json['type'] ) || 'layout' !== $builder_json['type'] ) {
                return [ 'success' => false, 'post_id' => $post_id, 'message' => 'Root node moet "type":"layout" zijn.' ];
            }
            if ( ! isset( $builder_json['children'] ) || ! is_array( $builder_json['children'] ) ) {
                return [ 'success' => false, 'post_id' => $post_id, 'message' => 'Root node mist een geldige "children" array.' ];
            }

            $encoded = wp_json_encode( $builder_json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
            if ( false === $encoded ) {
                return [ 'success' => false, 'post_id' => $post_id, 'message' => 'JSON-encoding van builder_json is mislukt.' ];
            }
            // -- Round-trip check: decode our own output back and compare structure sanity --
            $roundtrip = json_decode( $encoded, true );
            if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $roundtrip ) ) {
                return [ 'success' => false, 'post_id' => $post_id, 'message' => 'JSON round-trip validatie mislukt, wijziging niet opgeslagen.' ];
            }

            $parts = explode( '<!--more-->', $post->post_content, 2 );

            if ( count( $parts ) < 2 ) {
                return [ 'success' => false, 'post_id' => $post_id, 'message' => 'Geen bestaande <!--more--> builder-marker gevonden op deze pagina; deze ability update alleen bestaande builder-pagina\'s.' ];
            }

            $new_content = $parts[0] . '<!--more-->' . "\n" . '<!-- ' . $encoded . ' -->';

            $result = wp_update_post( wp_slash( [
                'ID'           => $post_id,
                'post_content' => $new_content,
            ] ), true );

            if ( is_wp_error( $result ) ) {
                return [ 'success' => false, 'post_id' => $post_id, 'message' => $result->get_error_message() ];
            }

            $warnings = function_exists( 'mma_yt_validate_tree' ) ? mma_yt_validate_tree( $builder_json ) : [];
            return [
                'success'  => true,
                'post_id'  => $post_id,
                'message'  => 'Builder-JSON succesvol bijgewerkt. Vorige versie staat als revisie.' . ( $warnings ? ' Let op: ' . count( $warnings ) . ' schema-waarschuwing(en), zie "warnings".' : '' ),
                'warnings' => $warnings,
            ];
        },
    ] );
    // -------------------------------------------------------------------------
    // 9. List top-level YOOtheme sections (index + preview) for a page
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/list-yootheme-sections', [
        'label'       => 'List YOOtheme Sections',
        'description' => 'List the top-level sections of a page\'s YOOtheme Builder layout, with index, type, name and a short text preview - use before add/remove to know positions.',
        'category'    => 'content-management',
        'meta' => [
            'mcp'         => [ 'public' => true ],
            'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
        ],
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'post_id' ],
            'properties' => [
                'post_id' => [ 'type' => 'integer', 'description' => 'ID van de post of pagina.' ],
            ],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'post_id'  => [ 'type' => 'integer' ],
                'sections' => [ 'type' => 'array' ],
            ],
        ],
        'permission_callback' => function ( $input ) { return mma_can_edit_input_post( $input ); },
        'execute_callback' => function ( $input ) {
            $post_id = (int) $input['post_id'];
            $post    = get_post( $post_id );
            if ( ! $post ) {
                return new WP_Error( 'not_found', 'Post niet gevonden.' );
            }

            $builder_json = ng_extract_builder_json( $post );
            if ( is_wp_error( $builder_json ) ) {
                return $builder_json;
            }

            $find_preview = function ( $node ) use ( &$find_preview ) {
                if ( ! empty( $node['props']['content'] ) && is_string( $node['props']['content'] ) ) {
                    return wp_strip_all_tags( $node['props']['content'] );
                }
                if ( ! empty( $node['props']['title'] ) && is_string( $node['props']['title'] ) ) {
                    return $node['props']['title'];
                }
                foreach ( $node['children'] ?? [] as $child ) {
                    $found = $find_preview( $child );
                    if ( $found ) {
                        return $found;
                    }
                }
                return '';
            };

            $sections = [];
            foreach ( $builder_json['children'] as $index => $section ) {
                $preview = $find_preview( $section );
                $sections[] = [
                    'index'   => $index,
                    'type'    => $section['type'] ?? '',
                    'name'    => $section['name'] ?? '',
                    'preview' => mb_substr( $preview, 0, 80 ),
                ];
            }

            return [ 'post_id' => $post_id, 'sections' => $sections ];
        },
    ] );

    // -------------------------------------------------------------------------
    // 10. Add a new YOOtheme section from a validated block template
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/add-yootheme-section', [
        'label'       => 'Add YOOtheme Section',
        'description' => 'Insert a new section into a page\'s YOOtheme Builder layout, built from a fixed set of validated templates (hero, text_image, features_grid, cta) instead of freeform JSON. Params per block_type: hero={title, subtitle?, image?, button_text?, button_link?, style?}; text_image={title, text, image, image_side?(left|right), button_text?, button_link?, style?}; features_grid={title?, items:[{title, content?, image?}], style?}; cta={title, text?, image?, button_text?, button_link?, style?}.',
        'category'    => 'content-management',
        'meta' => [
            'mcp'         => [ 'public' => true ],
            'annotations' => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ],
        ],
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'post_id', 'block_type', 'block_params' ],
            'properties' => [
                'post_id'      => [ 'type' => 'integer', 'description' => 'ID van de post of pagina.' ],
                'block_type'   => [ 'type' => 'string', 'enum' => [ 'hero', 'text_image', 'features_grid', 'cta' ], 'description' => 'Welk bouwsteen-type.' ],
                'block_params' => [ 'type' => 'object', 'description' => 'Parameters voor het gekozen block_type, zie ability-description.' ],
                'position'     => [ 'type' => 'integer', 'description' => 'Index om de sectie in te voegen (0 = bovenaan). Weglaten = onderaan toevoegen.' ],
            ],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'success'        => [ 'type' => 'boolean' ],
                'post_id'        => [ 'type' => 'integer' ],
                'inserted_index' => [ 'type' => 'integer' ],
                'message'        => [ 'type' => 'string' ],
            ],
        ],
        'permission_callback' => function ( $input ) {
            $post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
            return $post_id ? current_user_can( 'edit_post', $post_id ) : current_user_can( 'edit_posts' );
        },
        'execute_callback' => function ( $input ) {
            $post_id = (int) $input['post_id'];
            $post    = get_post( $post_id );
            if ( ! $post ) {
                return [ 'success' => false, 'post_id' => $post_id, 'inserted_index' => -1, 'message' => 'Post niet gevonden.' ];
            }

            $builder_json = ng_extract_builder_json( $post );
            if ( is_wp_error( $builder_json ) ) {
                return [ 'success' => false, 'post_id' => $post_id, 'inserted_index' => -1, 'message' => $builder_json->get_error_message() ];
            }

            $new_section = ng_build_yootheme_block( $input['block_type'], mma_sanitize_builder_value( $input['block_params'] ) );
            if ( is_wp_error( $new_section ) ) {
                return [ 'success' => false, 'post_id' => $post_id, 'inserted_index' => -1, 'message' => $new_section->get_error_message() ];
            }

            $children = $builder_json['children'];
            $position = isset( $input['position'] ) ? max( 0, min( count( $children ), (int) $input['position'] ) ) : count( $children );
            array_splice( $children, $position, 0, [ $new_section ] );
            $builder_json['children'] = $children;

            $saved = ng_save_builder_json( $post, $builder_json );
            if ( is_wp_error( $saved ) ) {
                return [ 'success' => false, 'post_id' => $post_id, 'inserted_index' => -1, 'message' => $saved->get_error_message() ];
            }

            return [ 'success' => true, 'post_id' => $post_id, 'inserted_index' => $position, 'message' => 'Sectie toegevoegd op index ' . $position . '. Vorige versie staat als revisie.' ];
        },
    ] );
    // -------------------------------------------------------------------------
    // 12. Discover theme/style-related options in wp_options (colors, fonts, etc.)
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/inspect-theme-options', [
        'label'       => 'Inspect Theme Options',
        'description' => 'Search the wp_options table for YOOtheme/theme-related config keys (colors, fonts, layout defaults), showing length + JSON preview, to discover the correct option name before reading/writing global style settings.',
        'category'    => 'content-management',
        'meta' => [
            'mcp'         => [ 'public' => true ],
            'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
        ],
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'search' => [ 'type' => 'string', 'description' => 'Zoekterm voor option_name, bv. "yootheme" of "theme_mod".', 'default' => 'yootheme' ],
            ],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'options' => [ 'type' => 'array' ],
            ],
        ],
        'permission_callback' => function () { return current_user_can( 'manage_options' ); },
        'execute_callback' => function ( $input ) {
            global $wpdb;
            $search = ! empty( $input['search'] ) ? $input['search'] : 'yootheme';
            $like   = '%' . $wpdb->esc_like( $search ) . '%';

            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
                $like
            ) );

            $results = [];
            foreach ( $rows as $row ) {
                $value = $row->option_value;
                $results[] = [
                    'option_name' => $row->option_name,
                    'length'      => strlen( $value ),
                    'is_json'     => ( json_decode( $value ) !== null && json_last_error() === JSON_ERROR_NONE ),
                    'preview'     => substr( $value, 0, 150 ),
                ];
            }

            return [ 'options' => $results ];
        },
    ] );
    // -------------------------------------------------------------------------
    // 13. Read the full YOOtheme customizer config (colors, fonts, layout defaults)
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/get-theme-config', [
        'label'       => 'Get Theme Config',
        'description' => 'Read the full YOOtheme Customizer config (the "config" sub-value of the active theme mods, also for a child theme), decoded from JSON - contains global colors, fonts, header/footer/mobile settings and layout defaults. Large; prefer my-site/get-theme-config-value or a dry-run of my-site/theme-config-search-replace to find something specific.',
        'category'    => 'content-management',
        'meta' => [
            'mcp'         => [ 'public' => true ],
            'annotations' => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
        ],
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'note' => [ 'type' => 'string', 'description' => 'Optioneel, wordt niet gebruikt.' ],
            ],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'found'       => [ 'type' => 'boolean' ],
                'config'      => [ 'type' => 'object' ],
                'parse_error' => [ 'type' => 'string' ],
            ],
        ],
        'permission_callback' => function ( $input ) { return current_user_can( 'manage_options' ); },
        'execute_callback' => function ( $input ) {
            $theme_mods = get_option( mma_theme_mods_option() );

            if ( ! is_array( $theme_mods ) || empty( $theme_mods['config'] ) ) {
                return [ 'found' => false, 'config' => null, 'parse_error' => 'Geen "config" sleutel gevonden in ' . mma_theme_mods_option() . '.' ];
            }

            $decoded = json_decode( $theme_mods['config'], true );
            $error   = json_last_error() === JSON_ERROR_NONE ? '' : json_last_error_msg();

            return [ 'found' => true, 'config' => $decoded, 'parse_error' => $error ];
        },
    ] );
    // -------------------------------------------------------------------------
    // 14. Update theme colors/fonts (LESS variables in theme_mods_yootheme.config.less)
    // -------------------------------------------------------------------------
    wp_register_ability( 'my-site/update-theme-less-vars', [
        'label'       => 'Update Theme Colors/Fonts (LESS vars)',
        'description' => 'Merge one or more LESS variables (colors, fonts, sizes - e.g. "@global-font-family", "@theme-toolbar-background") into the YOOtheme Customizer config. Only touches the given keys inside config.less; everything else (menu, header, footer builder content) is left untouched. Site-wide change - affects every page. Always returns previous_values so the change can be reverted exactly.',
        'category'    => 'content-management',
        'meta' => [
            'mcp'         => [ 'public' => true ],
            'annotations' => [ 'readonly' => false, 'destructive' => true, 'idempotent' => true ],
        ],
        'input_schema' => [
            'type'       => 'object',
            'required'   => [ 'vars' ],
            'properties' => [
                'vars' => [
                    'type'        => 'object',
                    'description' => 'Key-value map van LESS-variabelen om te updaten, bv. {"@global-font-family": "\'Poppins\'"}. Keys moeten beginnen met "@".',
                ],
            ],
        ],
        'output_schema' => [
            'type'       => 'object',
            'properties' => [
                'success'         => [ 'type' => 'boolean' ],
                'updated_keys'    => [ 'type' => 'array' ],
                'previous_values' => [ 'type' => 'object' ],
                'message'         => [ 'type' => 'string' ],
            ],
        ],
        'permission_callback' => function ( $input ) { return current_user_can( 'manage_options' ); },
        'execute_callback' => function ( $input ) {
            $vars = $input['vars'];

            if ( ! is_array( $vars ) || empty( $vars ) ) {
                return [ 'success' => false, 'updated_keys' => [], 'previous_values' => [], 'message' => 'Geen vars opgegeven.' ];
            }

            foreach ( array_keys( $vars ) as $key ) {
                if ( 0 !== strpos( $key, '@' ) ) {
                    return [ 'success' => false, 'updated_keys' => [], 'previous_values' => [], 'message' => "Ongeldige key '{$key}' - LESS-variabelen moeten met '@' beginnen." ];
                }
            }

            $mods_option = mma_theme_mods_option();
            $theme_mods  = get_option( $mods_option );
            if ( ! is_array( $theme_mods ) || empty( $theme_mods['config'] ) ) {
                return [ 'success' => false, 'updated_keys' => [], 'previous_values' => [], 'message' => 'Geen YOOtheme config gevonden in ' . $mods_option . '.' ];
            }

            $config = json_decode( $theme_mods['config'], true );
            if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $config ) ) {
                return [ 'success' => false, 'updated_keys' => [], 'previous_values' => [], 'message' => 'Kon bestaande config niet parsen: ' . json_last_error_msg() ];
            }

            if ( ! isset( $config['less'] ) || ! is_array( $config['less'] ) ) {
                $config['less'] = [];
            }

            $previous_values = [];
            foreach ( $vars as $key => $value ) {
                $previous_values[ $key ] = $config['less'][ $key ] ?? null;
                $config['less'][ $key ] = $value;
            }

            $encoded = wp_json_encode( $config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
            if ( false === $encoded ) {
                return [ 'success' => false, 'updated_keys' => [], 'previous_values' => [], 'message' => 'JSON-encoding mislukt.' ];
            }
            $roundtrip = json_decode( $encoded, true );
            if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $roundtrip ) ) {
                return [ 'success' => false, 'updated_keys' => [], 'previous_values' => [], 'message' => 'Round-trip validatie mislukt, niet opgeslagen.' ];
            }

            $theme_mods['config'] = $encoded;
            update_option( $mods_option, $theme_mods );

            return [
                'success'         => true,
                'updated_keys'    => array_keys( $vars ),
                'previous_values' => $previous_values,
                'message'         => 'LESS-variabelen bijgewerkt. Gebruik previous_values om exact terug te zetten indien nodig. Mogelijk moet de YOOtheme-cache geleegd worden voordat de wijziging zichtbaar is.',
            ];
        },
    ] );
	//
} );

// v1.4.0: site-maintenance abilities + runtime features (redirects, head snippets, security headers, asset rules).
require_once __DIR__ . '/includes/maintenance.php';

// v1.5.0: builder abilities (element schema, validation, node edits, examples, preview links, custom CSS).
require_once __DIR__ . '/includes/builder.php';

// v1.6.0: page actions, revisions, media search, menus, SEO overview.
require_once __DIR__ . '/includes/site.php';

// v1.7.0: update notices from the GitHub releases.
require_once __DIR__ . '/includes/updater.php';

