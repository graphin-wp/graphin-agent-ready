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
    // La requête de contrôle reprend les arguments du sitemap, sans pagination.

    public static function sitemap_posts( $args, $post_type ) {
        if ( ! self::googlebot_rules() ) return $args;
        return self::exclude( $args, 'post__not_in', 'post:' . $post_type, function() use ( $args ) {
            $q = array_merge( $args, array( 'fields' => 'ids', 'posts_per_page' => self::SITEMAP_MAX_CHECK + 1, 'no_found_rows' => true ) );
            unset( $q['paged'], $q['offset'], $q['post__not_in'] );
            $ids = get_posts( $q );
            _prime_post_caches( $ids, false, false );
            return $ids;
        }, 'get_permalink' );
    }

    public static function sitemap_terms( $args, $taxonomy ) {
        if ( ! self::googlebot_rules() ) return $args;
        return self::exclude( $args, 'exclude', 'term:' . $taxonomy, function() use ( $args ) {
            $q = array_merge( $args, array( 'fields' => 'ids', 'number' => self::SITEMAP_MAX_CHECK + 1 ) );
            unset( $q['offset'], $q['exclude'] );
            $ids = get_terms( $q );
            if ( is_wp_error( $ids ) ) return array();
            _prime_term_caches( $ids, false );
            return $ids;
        }, function( $id ) use ( $taxonomy ) {
            return get_term_link( (int) $id, $taxonomy );
        } );
    }

    public static function sitemap_users( $args ) {
        if ( ! self::googlebot_rules() ) return $args;
        return self::exclude( $args, 'exclude', 'user', function() use ( $args ) {
            $q = array_merge( $args, array( 'fields' => 'ID', 'number' => self::SITEMAP_MAX_CHECK + 1 ) );
            unset( $q['paged'], $q['offset'], $q['exclude'] );
            $ids = get_users( $q );
            cache_users( $ids );
            return $ids;
        }, 'get_author_posts_url' );
    }

    /**
     * Ajoute à $args[ $key ] les identifiants dont l'URL est interdite à
     * Googlebot. Liste calculée une fois par requête (l'index et chaque page de
     * sitemap rappellent le filtre). Au-delà de la limite, rien n'est retiré.
     */
    private static function exclude( $args, $key, $cache_key, $list_ids, $url_of ) {
        static $memo = array();
        if ( ! isset( $memo[ $cache_key ] ) ) {
            $ids   = $list_ids();
            $rules = self::googlebot_rules();
            $memo[ $cache_key ] = array();
            if ( count( $ids ) <= self::SITEMAP_MAX_CHECK ) {
                foreach ( $ids as $id ) {
                    $url = $url_of( $id );
                    if ( is_string( $url ) && '' !== $url && ! graphin_ar_robots_allows( $rules, graphin_ar_url_path( $url ) ) ) {
                        $memo[ $cache_key ][] = (int) $id;
                    }
                }
            }
        }
        if ( $memo[ $cache_key ] ) {
            $args[ $key ] = array_merge( isset( $args[ $key ] ) ? wp_parse_id_list( $args[ $key ] ) : array(), $memo[ $cache_key ] );
        }
        return $args;
    }

    /**
     * Règles lues par Googlebot dans le robots.txt servi : le fichier physique
     * s'il existe (Apache le sert sans passer par WordPress), sinon le robots
     * virtuel avec ses filtres. Tableau vide si aucun Disallow : rien à retirer.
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
            $content = (string) apply_filters( 'robots_txt', graphin_ar_default_robots( $public ), $public );
        }

        $rules = graphin_ar_robots_rules( $content, 'googlebot' );
        if ( ! in_array( false, array_column( $rules, 'allow' ), true ) ) $rules = array();
        return $rules;
    }
}

/** robots.txt par défaut de WordPress (do_robots), base du fichier physique et du virtuel. */
function graphin_ar_default_robots( $public = '1' ) {
    return '0' === (string) $public
        ? "User-agent: *\nDisallow: /\n"
        : "User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n";
}

/**
 * Règles d'un robot selon la RFC 9309 (V0.2.24). Les lignes User-agent qui se
 * suivent forment un groupe. Un robot qui a son propre groupe ignore le groupe *.
 * Plusieurs groupes pour le même robot sont fusionnés. Chaque règle porte son
 * expression régulière, compilée une fois. Fonction pure, testable sans WordPress.
 *
 * @return array liste de [ 'allow' => bool, 'len' => int, 're' => string ]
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
        $groups[ $cur ][1][] = array( 'allow' => 'allow' === $key, 'len' => strlen( $val ), 're' => graphin_ar_robots_regex( $val ) );
    }

    $own     = array();
    $all     = array();
    $has_own = false;
    foreach ( $groups as $g ) {
        if ( in_array( $token, $g[0], true ) ) {
            $own     = array_merge( $own, $g[1] );
            $has_own = true;
        }
        if ( in_array( '*', $g[0], true ) ) $all = array_merge( $all, $g[1] );
    }
    return $has_own ? $own : $all;
}

/** Motif robots.txt en expression régulière : * pour n'importe quelle suite, $ final pour la fin d'URL. */
function graphin_ar_robots_regex( $pattern ) {
    $end = '$' === substr( $pattern, -1 );
    if ( $end ) $pattern = substr( $pattern, 0, -1 );
    $parts = array_map( function( $s ) { return preg_quote( $s, '#' ); }, explode( '*', $pattern ) );
    return '#^' . implode( '.*', $parts ) . ( $end ? '$' : '' ) . '#';
}

/** true si le chemin est permis. La règle la plus longue gagne, Allow gagne l'égalité. */
function graphin_ar_robots_allows( $rules, $path ) {
    $best = -1;
    $ok   = true;
    foreach ( $rules as $r ) {
        if ( ! preg_match( $r['re'], $path ) ) continue;
        if ( $r['len'] > $best || ( $r['len'] === $best && $r['allow'] ) ) {
            $best = $r['len'];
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
