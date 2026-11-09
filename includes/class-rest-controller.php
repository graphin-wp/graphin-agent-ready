<?php
/**
 * Graphin_AR_Rest_Controller — V1.1 durcie
 *
 * Durcissements :
 *   - Token MCP comparé sur son SHA-256 (jamais en clair)
 *   - IP cliente : REMOTE_ADDR par défaut, X-Forwarded-For uniquement si trust_proxy actif
 *   - Quota journalier : 5000 requêtes/IP/24h en plus du rate-limit minute
 *   - Log opt-in des appels MCP (table custom, rotation auto à 10000 entrées)
 */
class Graphin_AR_Rest_Controller {

    /**
     * Permission : token requis si configuré.
     */
    public static function check_token( $request, $strict = false ) {
        $opts = graphin_ar_get_options();
        $token_hash = trim( $opts['mcp_token_hash'] ?? '' );

        if ( empty( $token_hash ) ) {
            if ( $strict ) {
                return new WP_Error(
                    'graphin_ar_unauthorized',
                    'No token configured on this site.',
                    array( 'status' => 401 )
                );
            }
            // Pas de token configuré → on tombe sur rate-limit + quota
            return self::rate_limit( $request );
        }

        $auth = $request->get_header( 'Authorization' );
        if ( $auth && preg_match( '/Bearer\s+(.+)/i', $auth, $m ) ) {
            $provided_hash = hash( 'sha256', trim( $m[1] ) );
            if ( hash_equals( $token_hash, $provided_hash ) ) {
                return self::rate_limit( $request );
            }
        }

        // Délai constant pour ne pas leaker via timing si le token existe
        usleep( random_int( 50000, 150000 ) );

        return new WP_Error(
            'graphin_ar_unauthorized',
            'Bearer token invalid or missing.',
            array( 'status' => 401 )
        );
    }

    /**
     * Permission stricte (V0.2.23, journal des robots) : token toujours exigé.
     * Sans token réglé sur le site, la route reste fermée (401).
     */
    public static function require_token( $request ) {
        return self::check_token( $request, true );
    }

    /**
     * Rate-limit minute + quota journalier.
     */
    public static function rate_limit( $request ) {
        $ip = self::client_ip();
        if ( ! $ip ) return true;

        // Limite minute : 60/min
        $minute_key = 'rl_min_' . md5( $ip );
        $count_min = (int) Graphin_AR_Cache_Manager::get( $minute_key );
        if ( $count_min >= 60 ) {
            self::log_event( $ip, 'rate_limit_minute', $request );
            return new WP_Error(
                'graphin_ar_rate_limited',
                'Too many requests this minute.',
                array( 'status' => 429 )
            );
        }
        Graphin_AR_Cache_Manager::set( $minute_key, $count_min + 1, MINUTE_IN_SECONDS );

        // Quota journalier : 5000/24h (anti-scraping massif)
        $opts = graphin_ar_get_options();
        $daily_quota = max( 100, (int) ( $opts['daily_quota'] ?? 5000 ) );
        $day_key = 'rl_day_' . md5( $ip );
        $count_day = (int) Graphin_AR_Cache_Manager::get( $day_key );
        if ( $count_day >= $daily_quota ) {
            self::log_event( $ip, 'quota_exceeded', $request );
            return new WP_Error(
                'graphin_ar_quota_exceeded',
                'Daily quota exceeded for this IP.',
                array( 'status' => 429 )
            );
        }
        Graphin_AR_Cache_Manager::set( $day_key, $count_day + 1, DAY_IN_SECONDS );

        return true;
    }

    /**
     * IP cliente fiable :
     *   - Par défaut : REMOTE_ADDR (non-spoofable côté client)
     *   - Si trust_proxy activé : prend la 1re IP de X-Forwarded-For
     *
     * Activer trust_proxy UNIQUEMENT si le site est derrière Cloudflare,
     * un load balancer connu, ou un reverse proxy de confiance.
     */
    public static function client_ip() {
        if ( self::trust_proxy() ) {
            // Cloudflare en priorité (header propriétaire, plus fiable que XFF)
            if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
                $ip = trim( $_SERVER['HTTP_CF_CONNECTING_IP'] );
                if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) return $ip;
            }
            if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
                $list = explode( ',', $_SERVER['HTTP_X_FORWARDED_FOR'] );
                $ip = trim( $list[0] );
                if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) return $ip;
            }
        }
        if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
            $ip = $_SERVER['REMOTE_ADDR'];
            return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : null;
        }
        return null;
    }

    private static function trust_proxy() {
        $opts = graphin_ar_get_options();
        return ! empty( $opts['trust_proxy'] );
    }

    /**
     * Un en-tête de proxy est présent mais trust_proxy est éteint : client_ip()
     * rend alors l'IP du proxy, pas celle du client (V0.2.23).
     */
    public static function ip_masked_by_proxy() {
        if ( self::trust_proxy() ) return false;
        return ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) || ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] );
    }

    /**
     * Headers à appliquer sur toute réponse "agent".
     */
    public static function set_agent_headers( $canonical_url = '' ) {
        if ( ! headers_sent() ) {
            header( 'X-Robots-Tag: noindex, nofollow' );
            header( 'Cache-Control: public, max-age=3600' );
            // Politique de sécurité minimaliste pour les sorties JSON/MD
            header( "Referrer-Policy: strict-origin-when-cross-origin" );
            header( "X-Content-Type-Options: nosniff" );
            if ( $canonical_url ) {
                header( 'Link: <' . esc_url_raw( $canonical_url ) . '>; rel="canonical"' );
            }
        }
    }

    /**
     * Log d'événement (opt-in via option enable_log).
     * Stocke dans la table custom graphin_ar_log.
     */
    public static function log_event( $ip, $event, $request = null ) {
        $opts = graphin_ar_get_options();
        if ( empty( $opts['enable_log'] ) ) return;

        global $wpdb;
        $table = $wpdb->prefix . 'graphin_ar_log';

        // Création paresseuse de la table à la 1re écriture
        if ( ! Graphin_AR_Cache_Manager::get( 'log_table_ready' ) ) {
            self::ensure_log_table();
            Graphin_AR_Cache_Manager::set( 'log_table_ready', 1, DAY_IN_SECONDS );
        }

        $route = $request ? $request->get_route() : '';
        $ua    = ! empty( $_SERVER['HTTP_USER_AGENT'] )
                 ? substr( $_SERVER['HTTP_USER_AGENT'], 0, 255 )
                 : '';

        // wpdb->insert sanitise les valeurs et utilise des prepared statements
        $wpdb->insert(
            $table,
            array(
                'ts'    => current_time( 'mysql', true ),
                'ip'    => substr( (string) $ip, 0, 45 ),
                'event' => substr( (string) $event, 0, 50 ),
                'route' => substr( (string) $route, 0, 255 ),
                'ua'    => $ua,
            ),
            array( '%s', '%s', '%s', '%s', '%s' )
        );

        // Rotation : si > 10000 entrées, on supprime les 5000 plus anciennes
        $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
        if ( $count > 10000 ) {
            $wpdb->query( "DELETE FROM {$table} ORDER BY id ASC LIMIT 5000" );
        }
    }

    /**
     * Crée la table de log si elle n'existe pas.
     */
    private static function ensure_log_table() {
        global $wpdb;
        $table = $wpdb->prefix . 'graphin_ar_log';
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            ts DATETIME NOT NULL,
            ip VARCHAR(45) NOT NULL DEFAULT '',
            event VARCHAR(50) NOT NULL DEFAULT '',
            route VARCHAR(255) NOT NULL DEFAULT '',
            ua VARCHAR(255) NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            KEY ts_idx (ts),
            KEY ip_idx (ip)
        ) {$charset_collate};";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sql );
    }
}
