<?php
/**
 * Shows new versions from the GitHub releases under Dashboard > Updates and on the
 * plugins screen. Installing stays a manual click (or the site's own auto-update toggle).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

const DBS_REPO_URL   = 'https://github.com/Marijndebruin/de-bruin-sitebeheer';
const DBS_UPDATE_URL = DBS_REPO_URL . '/releases/latest/download/update.json';

function dbs_remote_info() {
    $cached = get_site_transient( 'dbs_update_info' );
    if ( false !== $cached ) {
        return $cached ?: null;
    }
    $info = null;
    $res  = wp_remote_get( DBS_UPDATE_URL, [ 'timeout' => 10 ] );
    if ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) {
        $data = json_decode( wp_remote_retrieve_body( $res ), true );
        // Only accept packages from our own release downloads.
        if ( is_array( $data ) && ! empty( $data['version'] ) && ! empty( $data['package'] )
            && 0 === strpos( $data['package'], DBS_REPO_URL . '/releases/download/' ) ) {
            $info = $data;
        }
    }
    set_site_transient( 'dbs_update_info', $info ?: '', $info ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
    return $info;
}

function dbs_update_item( $info, $current ) {
    $file = plugin_basename( DBS_PLUGIN_FILE );
    return (object) [
        'id'           => $file,
        'slug'         => dirname( $file ),
        'plugin'       => $file,
        'new_version'  => $info['version'] ?? $current,
        'url'          => DBS_REPO_URL,
        'package'      => $info['package'] ?? '',
        'requires'     => $info['requires'] ?? '',
        'requires_php' => $info['requires_php'] ?? '',
        'tested'       => $info['tested'] ?? '',
        'icons'        => [],
        'banners'      => [],
    ];
}

add_filter( 'pre_set_site_transient_update_plugins', function ( $transient ) {
    if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
        return $transient;
    }
    $file    = plugin_basename( DBS_PLUGIN_FILE );
    $current = $transient->checked[ $file ] ?? null;
    if ( ! $current ) {
        return $transient;
    }
    $info = dbs_remote_info();
    $item = dbs_update_item( $info, $current );
    if ( $info && version_compare( $info['version'], $current, '>' ) ) {
        $transient->response[ $file ] = $item;
        unset( $transient->no_update[ $file ] );
    } else {
        // Listing it under no_update makes the auto-update toggle available.
        $item->new_version = $current;
        $item->package     = '';
        $transient->no_update[ $file ] = $item;
        unset( $transient->response[ $file ] );
    }
    return $transient;
} );

add_filter( 'plugins_api', function ( $result, $action, $args ) {
    if ( 'plugin_information' !== $action || empty( $args->slug ) || dirname( plugin_basename( DBS_PLUGIN_FILE ) ) !== $args->slug ) {
        return $result;
    }
    $info = dbs_remote_info();
    if ( ! $info ) {
        return $result;
    }
    return (object) [
        'name'          => 'De Bruin Sitebeheer',
        'slug'          => $args->slug,
        'version'       => $info['version'],
        'author'        => 'Marijn de Bruin',
        'homepage'      => DBS_REPO_URL,
        'requires'      => $info['requires'] ?? '',
        'requires_php'  => $info['requires_php'] ?? '',
        'tested'        => $info['tested'] ?? '',
        'download_link' => $info['package'],
        'sections'      => [
            'changelog' => nl2br( esc_html( (string) ( $info['changelog'] ?? '' ) ) ),
        ],
    ];
}, 10, 3 );

// "Opnieuw controleren" under Dashboard > Updates also skips our cache.
add_action( 'load-update-core.php', function () {
    if ( ! empty( $_GET['force-check'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
        delete_site_transient( 'dbs_update_info' );
    }
} );

add_action( 'upgrader_process_complete', function () {
    delete_site_transient( 'dbs_update_info' );
} );
