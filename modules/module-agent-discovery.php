<?php
/**
 * Module Agent Discovery : V0.2.16
 *
 * Deux manifestes de découverte lus par isitagentready.com :
 *
 *   /.well-known/ai-catalog.json → ARD, Agentic Resource Discovery (ai-catalog)
 *   /.well-known/poppy.json      → Personal Agent Protocol (Poppy), déclaration "web" seule
 *
 * Comme les autres modules .well-known, les routes passent par rewrite_rules.
 * Sans elles, Enfold redirige les chemins inconnus vers sa page 404 (301).
 */
class Graphin_AR_Module_Agent_Discovery {

    public static function init() {
        add_action( 'init', array( __CLASS__, 'add_rewrite' ) );
        add_filter( 'query_vars', array( __CLASS__, 'add_query_var' ) );
        add_action( 'template_redirect', array( __CLASS__, 'maybe_serve' ), 1 );
    }

    public static function add_rewrite() {
        add_rewrite_rule( '^\.well-known/ai-catalog\.json/?$', 'index.php?graphin_disc=ai_catalog', 'top' );
        add_rewrite_rule( '^\.well-known/poppy\.json/?$',      'index.php?graphin_disc=poppy',      'top' );
    }

    public static function add_query_var( $vars ) {
        $vars[] = 'graphin_disc';
        return $vars;
    }

    public static function maybe_serve() {
        $kind = get_query_var( 'graphin_disc' );
        if ( ! $kind ) return;

        header( 'Access-Control-Allow-Origin: *' );
        header( 'Access-Control-Allow-Methods: GET, OPTIONS' );
        header( 'Cache-Control: public, max-age=3600' );
        header( 'Content-Type: application/json; charset=utf-8' );

        $data = ( 'poppy' === $kind ) ? self::build_poppy() : self::build_ai_catalog();
        echo wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
        exit;
    }

    /**
     * Domaine du site sans "www." (le domaine Poppy et le publisher ARD doivent
     * correspondre au nom d'hôte demandé, www ignoré).
     */
    private static function domain() {
        $host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
        return preg_replace( '/^www\./i', '', strtolower( (string) $host ) );
    }

    private static function site_name() {
        return html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' );
    }

    /**
     * Contenu des fichiers statiques publiés par Graphin_AR_Static_Mirror.
     * Chemins relatifs à /.well-known/.
     */
    public static function mirror_payloads() {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT;
        return array(
            'ai-catalog.json' => array( 'application/json', wp_json_encode( self::build_ai_catalog(), $flags ) ),
            'poppy.json'      => array( 'application/json', wp_json_encode( self::build_poppy(), $flags ) ),
        );
    }

    /**
     * /.well-known/poppy.json
     * Déclaration "site web seul" : pas d'agent ni d'API de session, donc pas de bloc auth.
     */
    private static function build_poppy() {
        return array(
            'protocol_version' => '0.1',
            'organization'     => array(
                'name'   => self::site_name(),
                'domain' => self::domain(),
            ),
            'web'              => new stdClass(),
        );
    }

    /**
     * /.well-known/ai-catalog.json
     * Une entrée par ressource déjà publiée par les autres modules.
     */
    private static function build_ai_catalog() {
        $domain = self::domain();
        $name   = self::site_name();
        $urn    = 'urn:air:' . $domain . ':';

        return array(
            'specVersion' => '1.0',
            'host'        => array(
                'displayName'      => $name,
                'identifier'       => $domain,
                'documentationUrl' => home_url( '/llms.txt' ),
            ),
            'entries'     => array(
                array(
                    'identifier'            => $urn . 'mcp:site',
                    'displayName'           => $name . ' - serveur MCP',
                    'type'                  => 'application/mcp-server-card+json',
                    'url'                   => home_url( '/.well-known/mcp/server-card.json' ),
                    'description'           => 'Recherche plein texte et lecture des contenus publics du site.',
                    'representativeQueries' => array(
                        'rechercher une page ou un article sur ce site',
                        'lister les derniers contenus publiés',
                        'lire le contenu complet d\'une page du site',
                    ),
                ),
                array(
                    'identifier'            => $urn . 'skills:index',
                    'displayName'           => $name . ' - compétences agents',
                    'type'                  => 'application/json',
                    'url'                   => home_url( '/.well-known/agent-skills/index.json' ),
                    'description'           => 'Index des compétences agents publiées par le site.',
                    'representativeQueries' => array(
                        'quelles compétences ce site propose-t-il aux agents',
                        'comment un agent peut-il utiliser ce site',
                    ),
                ),
                array(
                    'identifier'            => $urn . 'api:catalog',
                    'displayName'           => $name . ' - catalogue d\'API',
                    'type'                  => 'application/linkset+json',
                    'url'                   => home_url( '/.well-known/api-catalog' ),
                    'description'           => 'Catalogue des API publiques en lecture seule (RFC 9727).',
                    'representativeQueries' => array(
                        'quelles API publiques ce site expose-t-il',
                        'où trouver la documentation de l\'API de ce site',
                    ),
                ),
                array(
                    'identifier'            => $urn . 'docs:llms',
                    'displayName'           => $name . ' - index llms.txt',
                    'type'                  => 'text/plain',
                    'url'                   => home_url( '/llms.txt' ),
                    'description'           => 'Résumé du site et liens vers les pages principales, pensé pour les modèles de langage.',
                    'representativeQueries' => array(
                        'résumé de ce site pour un assistant IA',
                        'quelles sont les pages principales de ce site',
                    ),
                ),
            ),
        );
    }
}
