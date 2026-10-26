<?php
/**
 * Miroir statique des manifestes .well-known (V0.2.17)
 *
 * Les manifestes (api-catalog, server-card, oauth-*, ai-catalog...) étaient
 * générés par PHP à chaque requête, avec le démarrage complet de WordPress.
 * Quand un scanner en demande une dizaine en parallèle, les processus PHP du
 * mutualisé saturent : 5 à 8 s par réponse, alors que isitagentready.com
 * abandonne à 5 s. Le score variait de 40 à 63 d'un scan à l'autre.
 *
 * Ici chaque manifeste est écrit en fichier physique dans /.well-known/,
 * servi directement par Apache (même principe que auth.md). Les routes PHP
 * existantes restent en secours si le dossier n'est pas accessible en écriture.
 *
 * Régénération : changement de version, réglages enregistrés, nom ou URL du
 * site modifiés, fichier manquant (contrôle en admin), tâche quotidienne.
 */
class Graphin_AR_Static_Mirror {

    const STATE_OPTION = 'graphin_ar_mirror_state';
    const CRON_HOOK    = 'graphin_ar_mirror_sync';
    const MARKER       = 'Graph\'in Agent-Ready';

    /** Types MIME forcés pour les fichiers sans extension. */
    private static $force_types = array(
        'api-catalog'                 => 'application/linkset+json; charset=utf-8',
        'openid-configuration'        => 'application/json; charset=utf-8',
        'oauth-protected-resource'    => 'application/json; charset=utf-8',
        'oauth-authorization-server'  => 'application/json; charset=utf-8',
        'agents.json'                 => 'application/json; charset=utf-8',
        'http-message-signatures-directory' => 'application/jwk-set+json; charset=utf-8',
    );

    public static function init() {
        add_action( 'init', array( __CLASS__, 'maybe_sync' ), 30 );
        add_action( 'admin_init', array( __CLASS__, 'maybe_sync_admin' ) );
        add_action( self::CRON_HOOK, array( __CLASS__, 'sync' ) );

        foreach ( array( 'graphin_ar_options', 'blogname', 'blogdescription', 'home', 'siteurl' ) as $option ) {
            add_action( 'update_option_' . $option, array( __CLASS__, 'sync' ) );
        }

        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
        }
    }

    /** Côté visiteur : un seul test de version, aucune écriture hors changement. */
    public static function maybe_sync() {
        $state = get_option( self::STATE_OPTION, array() );
        if ( empty( $state['version'] ) || GRAPHIN_AR_VERSION !== $state['version'] ) {
            self::sync();
        }
    }

    /** Côté admin : recrée aussi les fichiers supprimés à la main. */
    public static function maybe_sync_admin() {
        $state = get_option( self::STATE_OPTION, array() );
        foreach ( isset( $state['files'] ) ? $state['files'] : array() as $rel ) {
            if ( ! @file_exists( self::dir() . '/' . $rel ) ) {
                self::sync();
                return;
            }
        }
    }

    private static function dir() {
        return rtrim( ABSPATH, '/' ) . '/.well-known';
    }

    /**
     * Chemin relatif (dans .well-known) => array( type MIME, contenu ).
     * Seuls les modules actifs publient leurs manifestes.
     */
    private static function payloads() {
        $opts  = graphin_ar_get_options();
        $files = array();

        if ( ! empty( $opts['enable_wellknown'] ) ) {
            $files += Graphin_AR_Module_WellKnown::mirror_payloads();
        }
        $files += Graphin_AR_Module_Auth_Discovery::mirror_payloads();
        $files += Graphin_AR_Module_Agent_Discovery::mirror_payloads();

        return $files;
    }

    public static function sync() {
        static $running = false;
        if ( $running ) return false; // un update_option déclenché par sync()
        $running = true;

        try {
            $dir = self::dir();
            if ( ! @is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) ) return false;
            if ( ! @is_writable( $dir ) ) return false;

            $state   = get_option( self::STATE_OPTION, array() );
            $known   = isset( $state['files'] ) ? $state['files'] : array();
            $payload = self::payloads();
            $written = array();

            foreach ( $payload as $rel => $item ) {
                $path = $dir . '/' . $rel;
                // Ne jamais écraser le fichier d'un autre plugin ou d'un autre outil.
                if ( @file_exists( $path ) && ! in_array( $rel, $known, true ) ) continue;
                if ( self::write( $path, (string) $item[1] ) ) $written[] = $rel;
            }

            // Fichiers que l'on publiait avant et qui ne sont plus produits (module coupé).
            foreach ( array_diff( $known, array_keys( $payload ) ) as $old ) {
                @unlink( $dir . '/' . $old );
            }

            self::write_htaccess( $dir, $written );

            update_option( self::STATE_OPTION, array(
                'version' => GRAPHIN_AR_VERSION,
                'files'   => $written,
                'time'    => time(),
            ), true );
            return true;
        } finally {
            $running = false;
        }
    }

    /** Écriture atomique, sautée si le contenu est identique. */
    private static function write( $path, $content ) {
        $parent = dirname( $path );
        if ( ! @is_dir( $parent ) && ! @mkdir( $parent, 0755, true ) ) return false;
        if ( @file_exists( $path ) && @file_get_contents( $path ) === $content ) return true;

        $tmp = $path . '.tmp.' . uniqid();
        if ( false === @file_put_contents( $tmp, $content ) ) return false;
        if ( ! @rename( $tmp, $path ) ) {
            @unlink( $tmp );
            return false;
        }
        @chmod( $path, 0644 );
        return true;
    }

    /** En-têtes et types MIME des fichiers statiques (bloc balisé, réversible). */
    private static function write_htaccess( $dir, $written ) {
        if ( ! function_exists( 'insert_with_markers' ) ) {
            require_once ABSPATH . 'wp-admin/includes/misc.php';
        }

        $lines = array(
            '<IfModule mod_headers.c>',
            '  Header always set Access-Control-Allow-Origin "*"',
            '  Header always set Access-Control-Allow-Methods "GET, OPTIONS"',
            '  Header always set Cache-Control "public, max-age=3600"',
            '  Header always set X-Content-Type-Options "nosniff"',
            '</IfModule>',
        );
        foreach ( self::$force_types as $rel => $type ) {
            if ( ! in_array( $rel, $written, true ) ) continue;
            $lines[] = '<Files "' . basename( $rel ) . '">';
            $lines[] = '  ForceType "' . $type . '"';
            $lines[] = '</Files>';
        }

        insert_with_markers( $dir . '/.htaccess', self::MARKER, $lines );
    }

    /** Désactivation du plugin : retire les fichiers et le bloc .htaccess. */
    public static function remove() {
        $state = get_option( self::STATE_OPTION, array() );
        $dir   = self::dir();

        foreach ( isset( $state['files'] ) ? $state['files'] : array() as $rel ) {
            @unlink( $dir . '/' . $rel );
        }
        foreach ( array( 'mcp', 'agent-skills' ) as $sub ) {
            @rmdir( $dir . '/' . $sub );
        }
        if ( @file_exists( $dir . '/.htaccess' ) ) {
            if ( ! function_exists( 'insert_with_markers' ) ) {
                require_once ABSPATH . 'wp-admin/includes/misc.php';
            }
            insert_with_markers( $dir . '/.htaccess', self::MARKER, array() );
        }
        delete_option( self::STATE_OPTION );
        wp_clear_scheduled_hook( self::CRON_HOOK );
    }
}
