<?php
/**
 * Graphin_AR_Cache_Manager
 *
 * Cache léger basé sur les transients WordPress.
 * Toutes les données sémantiques sont mises en cache pour 12h, et invalidées
 * automatiquement à chaque save_post / deleted_post.
 */
class Graphin_AR_Cache_Manager {

    const TTL = 12 * HOUR_IN_SECONDS;
    const PREFIX = 'graphin_ar_';

    public static function get_post( $post_id ) {
        return get_transient( self::PREFIX . 'post_' . $post_id );
    }

    public static function set_post( $post_id, $data ) {
        set_transient( self::PREFIX . 'post_' . $post_id, $data, self::TTL );
    }

    public static function invalidate_post( $post_id ) {
        delete_transient( self::PREFIX . 'post_' . $post_id );
        // Invalidation croisée : les listes (llms.txt, search) doivent aussi être refaites
        delete_transient( self::PREFIX . 'list_recent' );
        delete_transient( self::PREFIX . 'llmstxt' );
    }

    public static function get( $key ) {
        return get_transient( self::PREFIX . $key );
    }

    public static function set( $key, $value, $ttl = null ) {
        set_transient( self::PREFIX . $key, $value, $ttl ?? self::TTL );
    }

    public static function delete( $key ) {
        delete_transient( self::PREFIX . $key );
    }
}
