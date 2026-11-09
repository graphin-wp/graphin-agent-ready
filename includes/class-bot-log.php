<?php
/**
 * Graphin_AR_Bot_Log : journal des visites de robots IA et moteurs (V0.2.23).
 *
 * But : prouver que les vrais robots passent malgré le CDN et l'hébergeur.
 *
 * - Détection par User-Agent (une seule expression régulière par requête ;
 *   rien d'autre pour un visiteur humain).
 * - Vérification de l'IP contre les plages publiées par chaque opérateur.
 *   Les plages sont relues à la source par une tâche quotidienne et gardées
 *   en option : aucune requête réseau pendant une visite. Une relecture ratée
 *   garde la dernière copie valable.
 * - Statuts : verified (IP dans les plages), impostor (UA de robot, IP hors
 *   plages), unknown (pas de liste publiée, liste pas encore lue, ou IP
 *   masquée par un proxy non déclaré de confiance).
 * - Stockage agrégé par robot dans une seule option (autoload off) :
 *   compteurs par jour sur 30 jours, dernière visite, dernière visite
 *   vérifiée, 20 dernières URL. Écriture en fin de requête (shutdown) pour
 *   noter le code HTTP réellement servi.
 *
 * Limite : seules les requêtes qui atteignent PHP sont vues. Une page servie
 * par un cache ou un fichier statique (robots.txt, .well-known) ne l'est pas.
 */
class Graphin_AR_Bot_Log {

    const OPTION        = 'graphin_ar_bots_seen';
    const RANGES_OPTION = 'graphin_ar_bot_ranges';
    const CRON_HOOK     = 'graphin_ar_bot_ranges_refresh';
    const DAYS          = 30;
    const RECENT        = 20;

    /** Robot détecté pendant la requête courante : [ nom, clé de source ]. */
    private static $hit = null;

    /**
     * Sources officielles des plages d'IP, par clé (format JSON commun).
     */
    public static function sources() {
        $google = 'https://developers.google.com/static/search/apis/ipranges/';
        return array(
            'openai-search'   => 'https://openai.com/searchbot.json',
            'openai-user'     => 'https://openai.com/chatgpt-user.json',
            'openai-gptbot'   => 'https://openai.com/gptbot.json',
            'anthropic'       => 'https://claude.com/crawling/bots.json',
            'google'          => $google . 'googlebot.json',
            'bing'            => 'https://www.bing.com/toolbox/bingbot.json',
            'perplexity-bot'  => 'https://www.perplexity.com/perplexitybot.json',
            'perplexity-user' => 'https://www.perplexity.com/perplexity-user.json',
        );
    }

    /**
     * Robots suivis : ceux du registre qui envoient un User-Agent.
     * Nom => [ opérateur, clé de source ou null ].
     */
    public static function bots() {
        $out = array();
        foreach ( graphin_ar_bot_registry() as $name => $b ) {
            if ( $b[3] ) $out[ $name ] = array( $b[0], $b[1] );
        }
        return $out;
    }

    public static function init() {
        add_action( self::CRON_HOOK, array( __CLASS__, 'refresh_ranges' ) );
        add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );

        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'daily', self::CRON_HOOK );
        }

        if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) return;

        $ua   = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
        $bots = self::bots();
        $bot  = self::detect( $ua, array_keys( $bots ) );
        if ( null === $bot ) return; // visiteur humain : on s'arrête là

        self::$hit = array( $bot, $bots[ $bot ][1] );
        add_action( 'shutdown', array( __CLASS__, 'record_hit' ) );
    }

    /**
     * Nom du robot reconnu dans le User-Agent, ou null. Fonction pure.
     */
    public static function detect( $ua, $names ) {
        if ( '' === $ua ) return null;
        static $cache = array(); // motif et table de casse, construits une fois
        $id = implode( '|', $names );
        if ( ! isset( $cache[ $id ] ) ) {
            $quoted = array();
            foreach ( $names as $n ) $quoted[] = preg_quote( $n, '/' );
            $cache[ $id ] = array( '/' . implode( '|', $quoted ) . '/i', array_combine( array_map( 'strtolower', $names ), $names ) );
        }
        list( $pattern, $case ) = $cache[ $id ];
        return preg_match( $pattern, $ua, $m ) ? $case[ strtolower( $m[0] ) ] : null;
    }

    /**
     * IP dans un préfixe CIDR (IPv4 ou IPv6). Fonction pure.
     */
    public static function ip_in_cidr( $ip, $cidr ) {
        $addr = @inet_pton( $ip );
        return false !== $addr && self::packed_in_cidr( $addr, $cidr );
    }

    /** Même test, IP déjà convertie par inet_pton (une seule fois par visite). */
    private static function packed_in_cidr( $addr, $cidr ) {
        $parts = explode( '/', $cidr, 2 );
        $net   = @inet_pton( $parts[0] );
        if ( false === $net || strlen( $net ) !== strlen( $addr ) ) return false;

        $bits = isset( $parts[1] ) ? (int) $parts[1] : strlen( $net ) * 8;
        $full = intdiv( $bits, 8 );
        if ( substr( $net, 0, $full ) !== substr( $addr, 0, $full ) ) return false;

        $rest = $bits % 8;
        if ( ! $rest ) return true;
        $mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
        return ( ord( $net[ $full ] ) & $mask ) === ( ord( $addr[ $full ] ) & $mask );
    }

    /**
     * Statut d'une IP face à une liste de préfixes (null = liste absente).
     * Fonction pure.
     */
    public static function classify( $ip, $prefixes ) {
        if ( ! $ip || ! is_array( $prefixes ) || ! $prefixes ) return 'unknown';
        $addr = @inet_pton( $ip );
        if ( false !== $addr ) {
            foreach ( $prefixes as $cidr ) {
                if ( self::packed_in_cidr( $addr, $cidr ) ) return 'verified';
            }
        }
        return 'impostor';
    }

    /**
     * Préfixes d'un fichier JSON au format commun (Google, OpenAI, Anthropic,
     * Bing, Perplexity) : { "prefixes": [ { "ipv4Prefix": "..." } ] }.
     * Fonction pure. Retourne null si le contenu n'est pas exploitable.
     */
    public static function parse_ranges( $json ) {
        $data = json_decode( (string) $json, true );
        if ( empty( $data['prefixes'] ) || ! is_array( $data['prefixes'] ) ) return null;
        $out = array();
        foreach ( $data['prefixes'] as $p ) {
            foreach ( array( 'ipv4Prefix', 'ipv6Prefix' ) as $k ) {
                if ( ! empty( $p[ $k ] ) && preg_match( '#^[0-9a-f:.]+/\d{1,3}$#i', $p[ $k ] ) ) {
                    $out[] = $p[ $k ];
                }
            }
        }
        return $out ? $out : null;
    }

    /**
     * Ajoute une visite à l'agrégat. Fonction pure.
     *
     * @param array $agg agrégat complet (toutes les entrées robot)
     * @param int   $now horodatage Unix
     */
    public static function add_visit( $agg, $bot, $status, $url, $ip, $code, $now ) {
        $agg   = is_array( $agg ) ? $agg : array();
        $entry = isset( $agg[ $bot ] ) ? $agg[ $bot ] : array();
        $entry += array( 'days' => array(), 'last_seen' => 0, 'last_verified' => 0, 'recent' => array() );

        $day = gmdate( 'Y-m-d', $now );
        if ( ! isset( $entry['days'][ $day ] ) ) {
            $entry['days'][ $day ] = array( 'verified' => 0, 'impostor' => 0, 'unknown' => 0 );
        }
        $entry['days'][ $day ][ $status ]++;
        $entry['days'] = self::prune_days( $entry['days'], $now );

        $entry['last_seen'] = $now;
        if ( 'verified' === $status ) $entry['last_verified'] = $now;

        array_unshift( $entry['recent'], array(
            't'      => $now,
            'url'    => substr( (string) $url, 0, 255 ),
            'ip'     => substr( (string) $ip, 0, 45 ),
            'status' => $status,
            'code'   => (int) $code,
        ) );
        $entry['recent'] = array_slice( $entry['recent'], 0, self::RECENT );

        $agg[ $bot ] = $entry;
        return $agg;
    }

    /** Garde les jours des 30 derniers jours (jour courant compris). */
    public static function prune_days( $days, $now ) {
        $limit = gmdate( 'Y-m-d', $now - ( self::DAYS - 1 ) * DAY_IN_SECONDS );
        foreach ( array_keys( $days ) as $d ) {
            if ( $d < $limit ) unset( $days[ $d ] );
        }
        ksort( $days );
        return $days;
    }

    /** Totaux sur 30 jours d'une entrée robot. Fonction pure. */
    public static function totals( $entry, $now ) {
        $sum  = array( 'verified' => 0, 'impostor' => 0, 'unknown' => 0 );
        $days = isset( $entry['days'] ) ? self::prune_days( $entry['days'], $now ) : array();
        foreach ( $days as $counts ) {
            foreach ( $sum as $k => $v ) $sum[ $k ] += isset( $counts[ $k ] ) ? (int) $counts[ $k ] : 0;
        }
        return $sum;
    }

    /**
     * Fin de requête : vérifie l'IP (lecture d'option, pas de réseau) et écrit.
     */
    public static function record_hit() {
        if ( null === self::$hit ) return;
        list( $bot, $key ) = self::$hit;
        $ip = Graphin_AR_Rest_Controller::client_ip();

        // IP masquée par un proxy non déclaré : on ne peut rien conclure.
        $status = 'unknown';
        if ( $key && ! Graphin_AR_Rest_Controller::ip_masked_by_proxy() ) {
            $ranges = get_option( self::RANGES_OPTION, array() );
            $status = self::classify( $ip, isset( $ranges['lists'][ $key ] ) ? $ranges['lists'][ $key ] : null );
        }

        $url = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
        $agg = self::add_visit( get_option( self::OPTION, array() ), $bot, $status, $url, $ip, http_response_code(), time() );
        update_option( self::OPTION, $agg, false );
    }

    /**
     * Relit toutes les plages à la source (tâche quotidienne, bouton admin).
     * Une source en échec garde sa dernière copie valable.
     */
    public static function refresh_ranges() {
        $ranges = get_option( self::RANGES_OPTION, array() );
        $ranges += array( 'lists' => array(), 'fetched' => array(), 'errors' => array() );

        foreach ( self::sources() as $key => $url ) {
            $res  = wp_remote_get( $url, array( 'timeout' => 10, 'redirection' => 3 ) );
            $code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
            $list = 200 === $code ? self::parse_ranges( wp_remote_retrieve_body( $res ) ) : null;
            if ( null === $list ) {
                $ranges['errors'][ $key ] = is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . $code;
                continue;
            }
            $ranges['lists'][ $key ]   = $list;
            $ranges['fetched'][ $key ] = time();
            unset( $ranges['errors'][ $key ] );
        }

        update_option( self::RANGES_OPTION, $ranges, false );
        return $ranges;
    }

    /**
     * Vue lisible du journal, partagée par la page admin et l'endpoint REST.
     */
    public static function report() {
        $now    = time();
        $agg    = get_option( self::OPTION, array() );
        $ranges = get_option( self::RANGES_OPTION, array() );
        $out    = array();

        foreach ( self::bots() as $name => $meta ) {
            $entry = isset( $agg[ $name ] ) ? $agg[ $name ] : array();
            $out[] = array(
                'bot'           => $name,
                'operator'      => $meta[0],
                'ip_check'      => (bool) $meta[1],
                'last_seen'     => ! empty( $entry['last_seen'] ) ? gmdate( 'c', $entry['last_seen'] ) : null,
                'last_verified' => ! empty( $entry['last_verified'] ) ? gmdate( 'c', $entry['last_verified'] ) : null,
                'visits_30d'    => self::totals( $entry, $now ),
                'recent'        => array_map( function( $r ) {
                    $r['t'] = gmdate( 'c', $r['t'] );
                    return $r;
                }, isset( $entry['recent'] ) ? $entry['recent'] : array() ),
            );
        }

        $sources = array();
        foreach ( self::sources() as $key => $url ) {
            $sources[] = array(
                'key'      => $key,
                'url'      => $url,
                'prefixes' => isset( $ranges['lists'][ $key ] ) ? count( $ranges['lists'][ $key ] ) : 0,
                'fetched'  => ! empty( $ranges['fetched'][ $key ] ) ? gmdate( 'c', $ranges['fetched'][ $key ] ) : null,
                'error'    => isset( $ranges['errors'][ $key ] ) ? $ranges['errors'][ $key ] : null,
            );
        }

        $opts = graphin_ar_get_options();
        return array(
            'site'         => home_url( '/' ),
            'version'      => GRAPHIN_AR_VERSION,
            'generated_at' => gmdate( 'c', $now ),
            'window_days'  => self::DAYS,
            'trust_proxy'  => ! empty( $opts['trust_proxy'] ),
            'note'         => 'Seules les requêtes qui atteignent PHP sont vues (pas les pages en cache ni les fichiers statiques).',
            'bots'         => $out,
            'sources'      => $sources,
        );
    }

    /** Route REST en lecture pour la console : /wp-json/graphin/v1/bots-seen. */
    public static function register_routes() {
        register_rest_route( GRAPHIN_AR_REST_NS, '/bots-seen', array(
            'methods'             => 'GET',
            'callback'            => array( __CLASS__, 'rest_report' ),
            'permission_callback' => array( 'Graphin_AR_Rest_Controller', 'require_token' ),
        ) );
    }

    public static function rest_report() {
        return rest_ensure_response( self::report() );
    }

    /** Désactivation : on retire la tâche planifiée (les données restent). */
    public static function unschedule() {
        wp_clear_scheduled_hook( self::CRON_HOOK );
    }
}
