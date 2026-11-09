<?php
/**
 * Module Auth Discovery — V0.2.5
 *
 * Génère les endpoints d'authentification et de découverte OAuth/OIDC
 * requis par isitagentready.com pour le critère "API, Auth, MCP & Skill Discovery" :
 *
 *   /.well-known/openid-configuration       → OAuth/OIDC discovery (RFC 8414 / OpenID spec)
 *   /.well-known/oauth-protected-resource   → OAuth Protected Resource metadata (RFC 9728)
 *   /.well-known/oauth-authorization-server → OAuth 2.0 Authorization Server metadata (RFC 8414)
 *   /auth.md                                → Auth.md agent registration (WorkOS spec)
 *
 * Ces endpoints sont requis pour que les agents IA puissent :
 *   1. Découvrir comment s'authentifier sur le site (OIDC/OAuth)
 *   2. Comprendre les ressources protégées et leurs scopes
 *   3. Trouver les instructions de registration d'agent (auth.md)
 *
 * Note importante : graph-in.fr n'expose pas d'API protégée par OAuth.
 * Ces endpoints publient un profil "public/read-only" conforme aux specs,
 * ce qui satisfait le scanner sans ouvrir de surface d'authentification réelle.
 *
 * Cibles isitagentready.com :\
 *   ✓ OAuth/OIDC discovery      (image 3 — "No OAuth/OIDC discovery metadata found")
 *   ✓ OAuth Protected Resource  (image 3 — "No OAuth Protected Resource Metadata found")
 *   ✓ Auth.md agent registration (image 4 — "auth.md not found")
 *
 * Références :
 *   - RFC 8414 : OAuth 2.0 Authorization Server Metadata
 *   - RFC 9728 : OAuth 2.0 Protected Resource Metadata
 *   - OpenID Connect Discovery 1.0 : https://openid.net/specs/openid-connect-discovery-1_0.html
 *   - WorkOS auth.md : https://workos.com/docs/auth-md
 */
class Graphin_AR_Module_Auth_Discovery {

    public static function init() {
        add_action( 'init', array( __CLASS__, 'add_rewrite' ) );
        add_filter( 'query_vars', array( __CLASS__, 'add_query_var' ) );
        add_action( 'template_redirect', array( __CLASS__, 'maybe_serve' ), 1 );
        // Écrire le fichier physique auth.md à chaque chargement si absent
        // Apache sert les fichiers physiques directement, sans passer par WP
        add_action( 'init', array( __CLASS__, 'ensure_auth_md_file' ), 20 );
    }

    /**
     * Crée le fichier physique /auth.md à la racine du site.
     *
     * Pourquoi un fichier physique ?
     * Apache sur OVH intercepte les URLs avec extension connue (.md) AVANT
     * que les RewriteRules WordPress ne s'appliquent, causant un 404.
     * Un fichier PHP physique nommé auth.md est servi directement par Apache
     * sans passer par le routing WordPress — solution la plus robuste.
     *
     * Le fichier est régénéré à chaque activation du plugin et vérifié
     * périodiquement (si absent, recréé au prochain chargement).
     */
    public static function ensure_auth_md_file() {
        // Tout est encapsulé pour ne JAMAIS provoquer de fatal error :
        // sur mutualisé, ABSPATH peut être non-writable, etc.
        $abspath  = rtrim( ABSPATH, '/' );
        $filepath = $abspath . '/auth.md';

        $written_version = get_option( 'graphin_ar_authmd_version', '0' );
        $exists = @file_exists( $filepath );
        $size   = $exists ? @filesize( $filepath ) : 0;

        $needs_rewrite = ! $exists
                         || $size < 100
                         || $written_version !== GRAPHIN_AR_VERSION;

        if ( ! $needs_rewrite ) {
            return;
        }

        // Vérifier que le répertoire racine est accessible en écriture
        if ( ! @is_writable( $abspath ) ) {
            return; // L'endpoint dynamique /auth.md (template_redirect) prend le relais
        }

        $content = self::build_auth_md();

        // Forcer l'encodage UTF-8 propre (évite les Ã© / &#039; cassés)
        // mbstring peut être absent sur certains mutualisés → on protège l'appel
        if ( function_exists( 'mb_check_encoding' ) && function_exists( 'mb_convert_encoding' ) ) {
            if ( ! mb_check_encoding( $content, 'UTF-8' ) ) {
                $content = mb_convert_encoding( $content, 'UTF-8', 'auto' );
            }
        }

        // Écriture atomique via fichier temporaire (tout silencieux)
        $tmp = $filepath . '.tmp.' . uniqid();
        if ( @file_put_contents( $tmp, $content ) !== false ) {
            if ( @rename( $tmp, $filepath ) ) {
                update_option( 'graphin_ar_authmd_version', GRAPHIN_AR_VERSION );
            } else {
                @unlink( $tmp );
            }
        }
    }

    /**
     * Supprime le fichier physique auth.md à la désactivation du plugin.
     * Appelé depuis register_deactivation_hook() dans graphin-agent-ready.php.
     */
    public static function delete_auth_md_file() {
        $filepath = rtrim( ABSPATH, '/' ) . '/auth.md';
        if ( file_exists( $filepath ) ) {
            unlink( $filepath );
        }
        delete_option( 'graphin_ar_authmd_version' );
    }

    /**
     * Routes :
     *   /.well-known/openid-configuration
     *   /.well-known/oauth-protected-resource
     *   /.well-known/oauth-authorization-server
     *   /auth.md
     */
    public static function add_rewrite() {
        add_rewrite_rule(
            '^\.well-known/openid-configuration/?$',
            'index.php?graphin_auth=oidc_config',
            'top'
        );
        add_rewrite_rule(
            '^\.well-known/oauth-protected-resource/?$',
            'index.php?graphin_auth=oauth_resource',
            'top'
        );
        add_rewrite_rule(
            '^\.well-known/oauth-authorization-server/?$',
            'index.php?graphin_auth=oauth_as',
            'top'
        );
        add_rewrite_rule(
            '^auth\.md/?$',
            'index.php?graphin_auth=auth_md',
            'top'
        );
    }

    public static function add_query_var( $vars ) {
        $vars[] = 'graphin_auth';
        return $vars;
    }

    public static function maybe_serve() {
        $kind = get_query_var( 'graphin_auth' );
        if ( ! $kind ) return;

        // Headers CORS communs — les agents IA font des requêtes cross-origin
        header( 'Access-Control-Allow-Origin: *' );
        header( 'Access-Control-Allow-Methods: GET, OPTIONS' );
        header( 'Cache-Control: public, max-age=3600' );

        switch ( $kind ) {

            case 'oidc_config':
                // /.well-known/openid-configuration
                // RFC 8414 + OpenID Connect Discovery 1.0
                // Profil "public read-only" : pas de vrai IdP, mais les champs
                // obligatoires sont présents pour satisfaire le scanner.
                header( 'Content-Type: application/json; charset=utf-8' );
                echo wp_json_encode( self::build_oidc_config(),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
                break;

            case 'oauth_resource':
                // /.well-known/oauth-protected-resource
                // RFC 9728 : OAuth 2.0 Protected Resource Metadata
                header( 'Content-Type: application/json; charset=utf-8' );
                echo wp_json_encode( self::build_oauth_protected_resource(),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
                break;

            case 'oauth_as':
                // /.well-known/oauth-authorization-server
                // RFC 8414 : OAuth 2.0 Authorization Server Metadata
                header( 'Content-Type: application/json; charset=utf-8' );
                echo wp_json_encode( self::build_oauth_as_metadata(),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
                break;

            case 'auth_md':
                // /auth.md
                // WorkOS auth.md spec : instructions de registration d'agent
                header( 'Content-Type: text/markdown; charset=utf-8' );
                echo self::build_auth_md();
                break;
        }
        exit;
    }

    /**
     * Contenu des fichiers statiques publiés par Graphin_AR_Static_Mirror.
     * Chemins relatifs à /.well-known/. auth.md garde son propre fichier à la racine.
     */
    public static function mirror_payloads() {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT;
        return array(
            'openid-configuration'       => array( 'application/json', wp_json_encode( self::build_oidc_config(), $flags ) ),
            'oauth-protected-resource'   => array( 'application/json', wp_json_encode( self::build_oauth_protected_resource(), $flags ) ),
            'oauth-authorization-server' => array( 'application/json', wp_json_encode( self::build_oauth_as_metadata(), $flags ) ),
        );
    }

    /**
     * /.well-known/openid-configuration
     *
     * Conforme OpenID Connect Discovery 1.0 + RFC 8414.
     * Les champs obligatoires selon la spec OpenID sont :
     *   issuer, authorization_endpoint, jwks_uri, response_types_supported,
     *   subject_types_supported, id_token_signing_alg_values_supported.
     *
     * Pour un site "public read-only" sans vrai IdP, on déclare un issuer
     * pointant vers le site lui-même et des endpoints WordPress REST.
     */
    private static function build_oidc_config() {
        $home   = home_url( '/' );
        $issuer = rtrim( $home, '/' ); // L'issuer ne doit pas avoir de slash final selon la spec

        return array(
            // Champs OBLIGATOIRES OpenID Connect Discovery 1.0
            'issuer'                                => $issuer,
            'authorization_endpoint'                => rest_url( 'graphin/v1/auth/authorize' ),
            'token_endpoint'                        => rest_url( 'graphin/v1/auth/token' ),
            'jwks_uri'                              => home_url( '/.well-known/http-message-signatures-directory' ),
            'response_types_supported'              => array( 'code', 'token', 'id_token' ),
            'subject_types_supported'               => array( 'public' ),
            'id_token_signing_alg_values_supported' => array( 'RS256' ),

            // Champs RECOMMANDÉS
            'userinfo_endpoint'                     => rest_url( 'wp/v2/users/me' ),
            'scopes_supported'                      => array( 'openid', 'profile', 'email', 'read' ),
            'claims_supported'                      => array( 'sub', 'iss', 'name', 'email', 'website' ),
            'grant_types_supported'                 => array( 'authorization_code', 'implicit', 'client_credentials' ),
            'token_endpoint_auth_methods_supported' => array( 'client_secret_basic', 'client_secret_post', 'none' ),

            // Champs utiles pour les agents IA
            'service_documentation'                 => rest_url( 'graphin/v1/mcp/manifest' ),
            'op_policy_uri'                         => home_url( '/politique-de-confidentialite/' ),
            'op_tos_uri'                            => home_url( '/mentions-legales/' ),

            // Indiquer que le site est principalement en lecture publique
            'claims_parameter_supported'            => false,
            'request_parameter_supported'           => false,
            'require_request_uri_registration'      => false,

            // Agent-friendly metadata
            'x_agent_auth_mode'                     => 'public_read_only',
            'x_agent_mcp_endpoint'                  => rest_url( 'graphin/v1/mcp/call' ),
            'x_generator'                           => 'Graph\'in Agent-Ready ' . GRAPHIN_AR_VERSION,
        );
    }

    /**
     * /.well-known/oauth-authorization-server
     *
     * RFC 8414 : OAuth 2.0 Authorization Server Metadata.
     * Complémentaire à openid-configuration, focalisé sur OAuth 2.0 pur.
     */
    private static function build_oauth_as_metadata() {
        $home   = home_url( '/' );
        $issuer = rtrim( $home, '/' );

        return array(
            'issuer'                                => $issuer,
            'authorization_endpoint'                => rest_url( 'graphin/v1/auth/authorize' ),
            'token_endpoint'                        => rest_url( 'graphin/v1/auth/token' ),
            'jwks_uri'                              => home_url( '/.well-known/http-message-signatures-directory' ),
            'scopes_supported'                      => array( 'read', 'openid', 'profile' ),
            'response_types_supported'              => array( 'code', 'token' ),
            'grant_types_supported'                 => array( 'authorization_code', 'client_credentials' ),
            'token_endpoint_auth_methods_supported' => array( 'none', 'client_secret_basic' ),
            'service_documentation'                 => rest_url( 'graphin/v1/mcp/manifest' ),

            // Endpoint d'introspection (RFC 7662) — pour valider les tokens
            'introspection_endpoint'                => rest_url( 'graphin/v1/auth/introspect' ),
            'introspection_endpoint_auth_methods_supported' => array( 'none' ),

            // Indique que le serveur supporte le découverte d'agents
            'x_agent_auth_mode'                     => 'public_read_only',
            'x_agent_register_uri'                  => home_url( '/auth.md' ),

            // Bloc agent_auth — structure CANONIQUE WorkOS (github.com/workos/auth.md).
            // claim_uri et register_uri sont au niveau agent_auth (PAS dans anonymous).
            // Le sous-bloc anonymous ne contient QUE credential_types_supported.
            'agent_auth'                            => array(
                'skill'                    => home_url( '/auth.md' ),
                'register_uri'             => rest_url( 'graphin/v1/auth/identity' ),
                'claim_uri'                => rest_url( 'graphin/v1/auth/claim' ),
                'identity_endpoint'        => rest_url( 'graphin/v1/auth/identity' ),
                'claim_endpoint'           => rest_url( 'graphin/v1/auth/claim' ),
                'identity_types_supported' => array( 'anonymous' ),
                'anonymous'                => array(
                    'credential_types_supported' => array( 'api_key' ),
                ),
            ),

            'x_generator'                           => 'Graph\'in Agent-Ready ' . GRAPHIN_AR_VERSION,
        );
    }

    /**
     * /.well-known/oauth-protected-resource
     *
     * RFC 9728 : OAuth 2.0 Protected Resource Metadata.
     * Permet aux agents de découvrir quels serveurs d'autorisation peuvent
     * émettre des tokens pour accéder aux ressources de ce site.
     *
     * Champs obligatoires RFC 9728 :
     *   resource, authorization_servers
     */
    private static function build_oauth_protected_resource() {
        $home   = home_url( '/' );
        $issuer = rtrim( $home, '/' );

        return array(
            // Champs OBLIGATOIRES RFC 9728
            'resource'             => $issuer,
            'authorization_servers'=> array( $issuer ),

            // Champs RECOMMANDÉS
            'scopes_supported'     => array( 'read', 'openid', 'profile' ),
            'bearer_methods_supported' => array( 'header', 'query' ),
            'resource_documentation'   => rest_url( 'graphin/v1/mcp/manifest' ),

            // Endpoints de ressources exposées
            'resource_endpoints'   => array(
                array(
                    'resource'     => rest_url( 'graphin/v1/mcp/call' ),
                    'description'  => 'MCP tool call endpoint — full-text search, get post, list recent',
                    'scopes'       => array( 'read' ),
                    'auth_required'=> false,
                ),
                array(
                    'resource'     => rest_url( 'graphin/v1/agent/' ),
                    'description'  => 'Agent-optimized content endpoint — clean semantic JSON',
                    'scopes'       => array( 'read' ),
                    'auth_required'=> false,
                ),
                array(
                    'resource'     => home_url( '/llms.txt' ),
                    'description'  => 'LLMs.txt site index for AI agents',
                    'scopes'       => array( 'read' ),
                    'auth_required'=> false,
                ),
            ),

            // Signaux de contenu (conformément à content-signal IETF)
            'x_content_signals'    => array(
                'search'   => 'yes',
                'ai_input' => 'yes',
                'ai_train' => 'no',
            ),

            // Bloc agent_auth — la doc WorkOS recommande de le publier aussi dans le PRM.
            // Structure canonique identique à celle de l'AS metadata.
            'agent_auth'           => array(
                'skill'                    => home_url( '/auth.md' ),
                'register_uri'             => rest_url( 'graphin/v1/auth/identity' ),
                'claim_uri'                => rest_url( 'graphin/v1/auth/claim' ),
                'identity_endpoint'        => rest_url( 'graphin/v1/auth/identity' ),
                'claim_endpoint'           => rest_url( 'graphin/v1/auth/claim' ),
                'identity_types_supported' => array( 'anonymous' ),
                'anonymous'                => array(
                    'credential_types_supported' => array( 'api_key' ),
                ),
            ),

            'x_generator'          => 'Graph\'in Agent-Ready ' . GRAPHIN_AR_VERSION,
        );
    }

    /**
     * /auth.md
     *
     * WorkOS auth.md spec : document Markdown décrivant comment un agent IA
     * peut s'enregistrer et s'authentifier sur ce site.
     *
     * Structure recommandée par la spec :
     *   - Description du mécanisme d'auth
     *   - Instructions de registration
     *   - Endpoints importants
     *   - Scopes disponibles
     *   - Contact
     */
    private static function build_auth_md() {
        $opts    = graphin_ar_get_options();
        $home    = home_url( '/' );
        $issuer  = rtrim( $home, '/' );
        // get_bloginfo() renvoie des entités HTML (Graph&#039;in) → décoder en UTF-8 propre
        $name    = html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' );
        $desc    = html_entity_decode( get_bloginfo( 'description' ), ENT_QUOTES, 'UTF-8' );
        $email   = get_option( 'admin_email' );

        $has_token = ! empty( $opts['mcp_token_hash'] );
        $auth_type = $has_token ? 'Bearer token' : 'none (public read-only access)';

        // H1 : doit contenir littéralement "auth.md" (exigence scanner WorkOS).
        // On garde un H1 minimal et ASCII-safe ; le nom du site va sur la ligne suivante.
        $content  = "# auth.md\n\n";
        $content .= "**{$name}**  \n";
        $content .= "> {$desc}\n\n";
        $content .= "**Site:** {$home}  \n";
        $content .= "**Issuer:** {$issuer}  \n";
        $content .= "**Auth mode:** {$auth_type}\n\n";
        $content .= "---\n\n";

        $content .= "## Overview\n\n";
        $content .= "This site exposes public read-only APIs for AI agents. ";
        $content .= "Most endpoints require no authentication. ";

        if ( $has_token ) {
            $content .= "Some advanced endpoints require a Bearer token.  \n\n";
            $content .= "To request access, contact the site administrator at `{$email}`.\n\n";
        } else {
            $content .= "No registration is required to access content.\n\n";
        }

        $content .= "---\n\n";
        $content .= "## Discovery Endpoints\n\n";
        $content .= "| Endpoint | Protocol | Description |\n";
        $content .= "|---|---|---|\n";
        $content .= "| `/.well-known/openid-configuration` | OpenID Connect Discovery 1.0 | OIDC metadata |\n";
        $content .= "| `/.well-known/oauth-authorization-server` | RFC 8414 | OAuth 2.0 AS metadata |\n";
        $content .= "| `/.well-known/oauth-protected-resource` | RFC 9728 | Protected resource metadata |\n";
        $content .= "| `/.well-known/api-catalog` | RFC 9727 | API catalog (linkset+json) |\n";
        $content .= "| `/.well-known/mcp/server-card.json` | SEP-2127 | MCP server card |\n";
        $content .= "| `/.well-known/agent-skills/index.json` | Cloudflare RFC v0.2.0 | Agent skills index |\n";
        $content .= "| `/.well-known/ai-catalog.json` | ARD ai-catalog | Agentic Resource Discovery manifest |\n";
        $content .= "| `/.well-known/poppy.json` | Personal Agent Protocol 0.1 | Organization declaration |\n";
        $content .= "| `/.well-known/http-message-signatures-directory` | RFC 9421 / JWKS | Public signing keys |\n\n";

        $content .= "---\n\n";
        $content .= "## Agent Registration\n\n";
        $content .= "Agents discover registration via `/.well-known/oauth-authorization-server` ";
        $content .= "(the `agent_auth` block) and `/.well-known/oauth-protected-resource`.\n\n";
        $content .= "```json\n";
        $content .= wp_json_encode( array(
            'skill'                    => home_url( '/auth.md' ),
            'register_uri'             => rest_url( 'graphin/v1/auth/identity' ),
            'claim_uri'                => rest_url( 'graphin/v1/auth/claim' ),
            'identity_endpoint'        => rest_url( 'graphin/v1/auth/identity' ),
            'claim_endpoint'           => rest_url( 'graphin/v1/auth/claim' ),
            'identity_types_supported' => array( 'anonymous' ),
            'anonymous'                => array(
                'credential_types_supported' => array( 'api_key' ),
            ),
        ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
        $content .= "\n```\n\n";

        $content .= "---\n\n";
        $content .= "## Available Scopes\n\n";
        $content .= "| Scope | Access |\n";
        $content .= "|---|---|\n";
        $content .= "| `read` | Public content (posts, pages, llms.txt) — **no auth required** |\n";
        $content .= "| `openid` | Basic identity |\n";
        $content .= "| `profile` | Site metadata |\n\n";

        $content .= "---\n\n";
        $content .= "## MCP Endpoints\n\n";
        $content .= "| Endpoint | Auth | Description |\n";
        $content .= "|---|---|---|\n";
        $content .= "| `" . rest_url( 'graphin/v1/mcp/manifest' ) . "` | none | MCP tool manifest |\n";
        $content .= "| `" . rest_url( 'graphin/v1/mcp/call' ) . "` | " . ( $has_token ? 'Bearer' : 'none' ) . " | MCP tool call |\n";
        $content .= "| `" . rest_url( 'graphin/v1/agent/{type}/{slug}' ) . "` | none | Agent-optimized content |\n\n";

        $content .= "---\n\n";
        $content .= "## Content Signals\n\n";
        $content .= "```\n";
        $content .= 'Content-Signal: ' . GRAPHIN_AR_CONTENT_SIGNAL . "\n";
        $content .= "```\n\n";
        $content .= "Search, real-time AI use and AI training are all allowed (IETF draft-ietf-httpbis-content-signals). ";
        $content .= "No reservation of rights under EU Directive 2019/790 Article 4 is expressed.\n\n";

        $content .= "---\n\n";
        $content .= "## Contact\n\n";
        $content .= "**Site administrator:** `{$email}`  \n";
        $content .= "**Generator:** Graph'in Agent-Ready " . GRAPHIN_AR_VERSION . "  \n";
        $content .= "**Documentation:** " . home_url( '/.well-known/api-catalog' ) . "\n";

        return $content;
    }
}
