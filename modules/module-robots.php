<?php
/**
 * Module robots
 *
 * - Robots virtuel (filtre robots_txt, quand il n'y a pas de fichier physique) :
 *   Content-Signal et Allow explicites pour les bots IA de graphin_ar_ai_bots().
 * - Balise meta robots (filtre wp_robots, V0.2.22) : max-snippet:-1 et
 *   max-video-preview:-1 (max-image-preview:large vient de WordPress). Le but est d'être cité en entier.
 * - Sitemap WordPress aligné sur robots.txt (V0.2.24) : les URL interdites à
 *   Googlebot sortent du sitemap natif. robots.txt reste maître.
 */
class Graphin_AR_Module_Robots {

    /** Au-delà, pas de contrôle URL par URL (coût d'un sitemap trop lourd). */
    const SITEMAP_MAX_CHECK = 5000;

    public static function init() {
        add_filter( 'robots_txt', array( __CLASS__, 'extend' ), 10, 2 );
        // Priorité haute : passe après WordPress et les plugins SEO, sans rien écraser.
        add_filter( 'wp_robots', array( __CLASS__, 'max_previews' ), 999 );
        // Sitemap natif : ces filtres ne tournent que pendant la génération d'un sitemap.
        add_filter( 'wp_sitemaps_posts_query_args', array( __CLASS__, 'sitemap_posts' ), 10, 2 );
        add_filter( 'wp_sitemaps_taxonomies_query_args', array( __CLASS__, 'sitemap_terms' ), 10, 2 );
        add_filter( 'wp_sitemaps_users_query_args', array( __CLASS__, 'sitemap_users' ), 10, 1 );
    }

    public static function extend( $output, $public ) {
        if ( ! $public ) return $output;

        return $output . "\n# Graph'in Agent-Ready\n" . implode( "\n", graphin_ar_robots_block_lines() ) . "\n";
    }

    /**
     * Ajoute les directives d'aperçu maximal sans toucher à un réglage existant.
     *
     * Rien n'est ajouté sur une page en noindex ou none (page de connexion,
     * site masqué aux moteurs, page exclue par un plugin SEO). Une valeur déjà
     * posée (par exemple max-snippet:50 d'un plugin SEO) est gardée telle quelle,
     * et max-snippet n'est pas ajouté si nosnippet est présent.
     */
    public static function max_previews( $robots ) {
        if ( ! is_array( $robots ) || ! empty( $robots['noindex'] ) || ! empty( $robots['none'] ) ) {
            return $robots;
        }

        // max-image-preview:large est déjà posé par WordPress (5.7+).
        $wanted = array( 'max-snippet' => '-1', 'max-video-preview' => '-1' );
        if ( ! empty( $robots['nosnippet'] ) ) unset( $wanted['max-snippet'] );

        return $robots + $wanted; // + garde les valeurs déjà posées
    }

    // ---------- Sitemap aligné sur robots.txt (V0.2.24) ----------
    //
    // Cas de départ : graph-in.fr, Disallow: /category/ dans le groupe * alors que
    // wp-sitemap.xml listait les catégories. Les URL interdites à Googlebot sont
    // retirées du sitemap (post__not_in, exclude). Une liste vidée disparaît
    // aussi de l'index, car WordPress compte les pages avec les mêmes arguments.

    public static function sitemap_posts( $args, $post_type ) {
        $ids = get_posts( array(
            'post_type'              => $post_type,
            'post_status'            => 'publish',
            'fields'                 => 'ids',
            'posts_per_page'         => self::SITEMAP_MAX_CHECK + 1,
            'no_found_rows'          => true,
            'update_post_term_cache' => false,
            'update_post_meta_cache' => false,
            'suppress_filters'       => false,
        ) );
        $blocked = self::blocked( $ids, 'get_permalink' );
        if ( $blocked ) {
            $args['post__not_in'] = array_merge( isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array(), $blocked );
        }
        return $args;
    }

    public static function sitemap_terms( $args, $taxonomy ) {
        $ids = get_terms( array(
            'taxonomy'   => $taxonomy,
            'fields'     => 'ids',
            'hide_empty' => true,
            'number'     => self::SITEMAP_MAX_CHECK + 1,
        ) );
        if ( is_wp_error( $ids ) ) return $args;
        $blocked = self::blocked( $ids, function( $id ) use ( $taxonomy ) {
            return get_term_link( (int) $id, $taxonomy );
        } );
        if ( $blocked ) {
            $args['exclude'] = array_merge( isset( $args['exclude'] ) ? wp_parse_id_list( $args['exclude'] ) : array(), $blocked );
        }
        return $args;
    }

    public static function sitemap_users( $args ) {
        $query = $args;
        $query['fields'] = 'ID';
        $query['number'] = self::SITEMAP_MAX_CHECK + 1;
        unset( $query['paged'], $query['offset'] );
        $blocked = self::blocked( get_users( $query ), 'get_author_posts_url' );
        if ( $blocked ) {
            $args['exclude'] = array_merge( isset( $args['exclude'] ) ? wp_parse_id_list( $args['exclude'] ) : array(), $blocked );
        }
        return $args;
    }

    /**
     * Identifiants dont l'URL est interdite à Googlebot. Rien n'est retiré si
     * robots.txt n'a aucun Disallow pour lui, ou si la liste dépasse la limite.
     */
    private static function blocked( $ids, $url_of ) {
        $rules = self::googlebot_rules();
        if ( ! $rules || ! $ids || count( $ids ) > self::SITEMAP_MAX_CHECK ) return array();

        $out = array();
        foreach ( $ids as $id ) {
            $url = call_user_func( $url_of, $id );
            if ( ! is_string( $url ) || '' === $url ) continue;
            if ( ! graphin_ar_robots_allows( $rules, graphin_ar_url_path( $url ) ) ) $out[] = (int) $id;
        }
        return $out;
    }

    /**
     * Règles Disallow et Allow lues par Googlebot dans le robots.txt servi : le
     * fichier physique s'il existe (Apache le sert sans passer par WordPress),
     * sinon le robots virtuel avec ses filtres. Tableau vide si aucun Disallow.
     */
    private static function googlebot_rules() {
        static $rules = null;
        if ( null !== $rules ) return $rules;

        graphin_ar_load_file_api();
        $file = get_home_path() . 'robots.txt';
        if ( file_exists( $file ) ) {
            $content = (string) @file_get_contents( $file );
        } else {
            $public  = (string) get_option( 'blog_public' );
            $content = "User-agent: *\n" . ( '0' === $public ? "Disallow: /\n" : "Disallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n" );
            $content = (string) apply_filters( 'robots_txt', $content, $public );
        }

        $rules = graphin_ar_robots_rules( $content, 'googlebot' );
        $any   = false;
        foreach ( $rules as $r ) {
            if ( ! $r['allow'] ) $any = true;
        }
        if ( ! $any ) $rules = array();
        return $rules;
    }
}

/**
 * Règles d'un robot selon la RFC 9309 (V0.2.24). Les lignes User-agent qui se
 * suivent forment un groupe. Un robot qui a son propre groupe ignore le groupe *.
 * Plusieurs groupes pour le même robot sont fusionnés. Fonction pure, testable
 * sans WordPress.
 *
 * @return array liste de [ 'allow' => bool, 'path' => string ]
 */
function graphin_ar_robots_rules( $content, $token ) {
    $token  = strtolower( $token );
    $groups = array(); // [ agents[], rules[] ]
    $cur    = null;
    $in_ua  = false;

    foreach ( preg_split( '/\r\n|\n|\r/', $content ) as $line ) {
        $line = trim( preg_replace( '/#.*/', '', $line ) );
        if ( ! preg_match( '/^([A-Za-z-]+)\s*:\s*(.*)$/', $line, $m ) ) continue;
        $key = strtolower( $m[1] );
        $val = trim( $m[2] );

        if ( 'user-agent' === $key ) {
            if ( ! $in_ua ) {
                $groups[] = array( array(), array() );
                $cur      = count( $groups ) - 1;
                $in_ua    = true;
            }
            $groups[ $cur ][0][] = strtolower( $val );
            continue;
        }
        if ( 'allow' !== $key && 'disallow' !== $key ) continue; // Sitemap, Content-Signal…
        $in_ua = false;
        if ( null === $cur || '' === $val ) continue; // Disallow vide : tout permis
        $groups[ $cur ][1][] = array( 'allow' => 'allow' === $key, 'path' => $val );
    }

    $own = null; // null : pas de groupe propre, le robot suit *
    $all = array();
    foreach ( $groups as $g ) {
        if ( in_array( $token, $g[0], true ) ) $own = array_merge( (array) $own, $g[1] );
        if ( in_array( '*', $g[0], true ) )    $all = array_merge( $all, $g[1] );
    }
    return null !== $own ? $own : $all;
}

/**
 * true si le chemin est permis. La règle la plus longue gagne, Allow gagne
 * l'égalité. Motifs : * pour n'importe quelle suite, $ pour la fin d'URL.
 */
function graphin_ar_robots_allows( $rules, $path ) {
    $best = -1;
    $ok   = true;
    foreach ( $rules as $r ) {
        $pattern = $r['path'];
        $end     = '$' === substr( $pattern, -1 );
        if ( $end ) $pattern = substr( $pattern, 0, -1 );
        $regex = '#^' . implode( '.*', array_map( function( $s ) { return preg_quote( $s, '#' ); }, explode( '*', $pattern ) ) ) . ( $end ? '$' : '' ) . '#';
        if ( ! preg_match( $regex, $path ) ) continue;

        $len = strlen( $r['path'] );
        if ( $len > $best || ( $len === $best && $r['allow'] ) ) {
            $best = $len;
            $ok   = $r['allow'];
        }
    }
    return $ok;
}

/** Chemin et requête d'une URL, tels que robots.txt les compare. */
function graphin_ar_url_path( $url ) {
    $p     = wp_parse_url( $url );
    $path  = isset( $p['path'] ) && '' !== $p['path'] ? $p['path'] : '/';
    $query = isset( $p['query'] ) ? '?' . $p['query'] : '';
    return $path . $query;
}
