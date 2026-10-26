<?php
/**
 * Module .well-known — V0.1.4
 *
 * Génère dynamiquement les fichiers du dossier /.well-known/ selon la spec
 * IETF (RFC 8615) pour la découverte d'agents IA :
 *
 *   /.well-known/api-catalog                    → liste des API publiques (RFC 9727)
 *   /.well-known/mcp/server-card.json           → carte serveur MCP (SEP-2127) — V0.1.4
 *   /.well-known/agent-skills/index.json        → index compétences (RFC v0.2.0) — V0.1.4
 *
 * Aliases rétrocompatibilité (V0.1.3) :
 *
 *   /.well-known/mcp.json                       → alias vers server-card.json
 *   /.well-known/agents.json                    → alias vers agent-skills/index.json
 *
 * Ajoute aussi les en-têtes HTTP Link sur la home et les pages publiques :
 *
 *   Link: </.well-known/api-catalog>; rel="api-catalog"
 *   Link: </.well-known/mcp/server-card.json>; rel="mcp_server"
 *   Link: </.well-known/agent-skills/index.json>; rel="agents"
 *   Link: </llms.txt>; rel="llms"
 *
 * Cible : critères Cloudflare isitagentready.com
 *   - "En-têtes de liens" (Découvrabilité) ✓ V0.1.3
 *   - "Catalogue d'API" (API/MCP) ✓ V0.1.3
 *   - "Carte serveur MCP" (API/MCP) ✓ V0.1.4 (format SEP-2127 conforme)
 *   - "Index des compétences agents" (API/MCP) ✓ V0.1.4 (format RFC v0.2.0 + SHA-256)
 */
class Graphin_AR_Module_WellKnown {

    public static function init() {
        add_action( 'init', array( __CLASS__, 'add_rewrite' ) );
        add_filter( 'query_vars', array( __CLASS__, 'add_query_var' ) );
        add_action( 'template_redirect', array( __CLASS__, 'maybe_serve' ), 1 );
        add_action( 'send_headers', array( __CLASS__, 'send_link_headers' ) );
        // Fallback HTML <link> dans le <head> — nécessaire quand Cloudflare/CDN
        // filtre les headers HTTP PHP (comportement documenté de Cloudflare Enterprise)
        add_action( 'wp_head', array( __CLASS__, 'inject_link_tags' ), 2 );
    }

    /**
     * Routes :
     *   /.well-known/api-catalog                                   (RFC 9727)
     *   /.well-known/mcp/server-card.json                          (SEP-2127, V0.1.4)
     *   /.well-known/agent-skills/index.json                       (RFC v0.2.0, V0.1.4)
     *   /.well-known/mcp.json                                      (alias rétrocompat V0.1.3)
     *   /.well-known/agents.json                                   (alias rétrocompat V0.1.3)
     */
    public static function add_rewrite() {
        // V0.1.3 (conservés pour rétrocompat)
        add_rewrite_rule( '^\.well-known/api-catalog/?$',  'index.php?graphin_wk=api_catalog', 'top' );
        add_rewrite_rule( '^\.well-known/mcp\.json/?$',    'index.php?graphin_wk=mcp_json',    'top' );
        add_rewrite_rule( '^\.well-known/agents\.json/?$', 'index.php?graphin_wk=agents_json', 'top' );

        // V0.1.4 (nouveaux chemins conformes Cloudflare)
        add_rewrite_rule( '^\.well-known/mcp/server-card\.json/?$',
                          'index.php?graphin_wk=mcp_server_card', 'top' );
        add_rewrite_rule( '^\.well-known/agent-skills/index\.json/?$',
                          'index.php?graphin_wk=agent_skills_index', 'top' );

        // V0.2 : RFC 9421 — Web Bot Auth (JWKS annuaire de signatures)
        add_rewrite_rule( '^\.well-known/http-message-signatures-directory/?$',
                          'index.php?graphin_wk=jwks', 'top' );
    }

    public static function add_query_var( $vars ) {
        $vars[] = 'graphin_wk';
        return $vars;
    }

    /**
     * Sert le bon fichier selon la query var.
     */
    public static function maybe_serve() {
        $kind = get_query_var( 'graphin_wk' );
        if ( ! $kind ) return;

        Graphin_AR_Rest_Controller::set_agent_headers( home_url( '/' ) );

        switch ( $kind ) {
            case 'api_catalog':
                header( 'Content-Type: application/linkset+json; charset=utf-8' );
                echo wp_json_encode( self::build_api_catalog(),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
                break;

            // V0.1.4 — format conforme SEP-2127
            case 'mcp_server_card':
                header( 'Content-Type: application/json; charset=utf-8' );
                echo wp_json_encode( self::build_mcp_server_card(),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
                break;

            // V0.1.4 — format conforme RFC v0.2.0 agent-skills
            case 'agent_skills_index':
                header( 'Content-Type: application/json; charset=utf-8' );
                echo wp_json_encode( self::build_agent_skills_index(),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
                break;

            // V0.1.3 — alias rétrocompat (servent maintenant le format SEP-2127 / RFC v0.2.0)
            case 'mcp_json':
                header( 'Content-Type: application/json; charset=utf-8' );
                header( 'Link: <' . esc_url_raw( home_url( '/.well-known/mcp/server-card.json' ) ) . '>; rel="canonical"' );
                echo wp_json_encode( self::build_mcp_server_card(),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
                break;

            case 'agents_json':
                header( 'Content-Type: application/json; charset=utf-8' );
                header( 'Link: <' . esc_url_raw( home_url( '/.well-known/agent-skills/index.json' ) ) . '>; rel="canonical"' );
                echo wp_json_encode( self::build_agent_skills_index(),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
                break;

            // V0.2 — RFC 9421 : Web Bot Auth — annuaire JWKS des clés de signature
            case 'jwks':
                $jwks = get_option( 'graphin_ar_jwks_public' );
                if ( ! $jwks ) {
                    // Clés pas encore générées → les générer maintenant
                    graphin_ar_generate_signing_keys();
                    $jwks = get_option( 'graphin_ar_jwks_public' );
                }
                header( 'Content-Type: application/jwk-set+json; charset=utf-8' );
                header( 'Cache-Control: public, max-age=86400' ); // 24h — les clés changent rarement
                echo $jwks ?: wp_json_encode( array( 'keys' => array() ) );
                break;
        }
        exit;
    }

    /**
     * Contenu des fichiers statiques publiés par Graphin_AR_Static_Mirror.
     * Chemins relatifs à /.well-known/.
     */
    public static function mirror_payloads() {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT;
        $card  = wp_json_encode( self::build_mcp_server_card(), $flags );
        $index = wp_json_encode( self::build_agent_skills_index(), $flags );
        $files = array(
            'api-catalog'            => array( 'application/linkset+json', wp_json_encode( self::build_api_catalog(), $flags ) ),
            'mcp/server-card.json'   => array( 'application/json', $card ),
            'mcp.json'               => array( 'application/json', $card ),
            'agent-skills/index.json' => array( 'application/json', $index ),
            'agents.json'            => array( 'application/json', $index ),
        );

        $jwks = get_option( 'graphin_ar_jwks_public' );
        if ( $jwks ) {
            $files['http-message-signatures-directory'] = array( 'application/jwk-set+json', $jwks );
        }
        return $files;
    }

    /**
     * /.well-known/api-catalog (RFC 9727)
     *
     * Format Linkset JSON : un tableau de "linkset" décrivant les API publiques
     * accessibles sur le site, avec leur type de service et leur documentation.
     */
    private static function build_api_catalog() {
        $home = home_url( '/' );

        $linkset = array(
            'linkset' => array(
                array(
                    'anchor'      => $home,
                    'service-doc' => array(
                        array(
                            'href' => rest_url( GRAPHIN_AR_REST_NS . '/mcp/manifest' ),
                            'type' => 'application/json',
                            'title' => 'Graph\'in MCP manifest (search, get_post, list_recent…)',
                        ),
                    ),
                    'service-desc' => array(
                        array(
                            'href' => home_url( '/.well-known/mcp/server-card.json' ),
                            'type' => 'application/json',
                            'title' => 'MCP server card (SEP-2127)',
                        ),
                    ),
                    'related' => array(
                        array(
                            'href'  => home_url( '/llms.txt' ),
                            'title' => 'LLMs.txt index for AI agents',
                        ),
                        array(
                            'href'  => home_url( '/llms-full.txt' ),
                            'title' => 'LLMs-full.txt complete corpus',
                        ),
                        array(
                            'href'  => home_url( '/.well-known/agent-skills/index.json' ),
                            'title' => 'Agent skills index (RFC v0.2.0)',
                        ),
                    ),
                ),
                array(
                    'anchor'      => rest_url(),
                    'service-doc' => array(
                        array(
                            'href'  => rest_url(),
                            'type'  => 'application/json',
                            'title' => 'WordPress REST API root',
                        ),
                    ),
                ),
            ),
        );

        return apply_filters( 'graphin_ar_api_catalog', $linkset );
    }

    /**
     * /.well-known/mcp/server-card.json — V0.1.4 — Format SEP-2127.
     *
     * Conforme à la Service Endpoint Proposal 2127 du Model Context Protocol
     * (https://github.com/modelcontextprotocol/modelcontextprotocol/pull/2127).
     *
     * Champs OBLIGATOIRES selon la spec Cloudflare isitagentready.com :
     *   - serverInfo.name (ou "name" au top-level) — identifiant du serveur
     *   - serverInfo.version — version du serveur
     *
     * Cible : critère "Carte serveur MCP" du test Cloudflare.
     */
    private static function build_mcp_server_card() {
        $opts = graphin_ar_get_options();

        $card = array(
            // Champ "name" top-level pour conformité spec Cloudflare
            'name'           => get_bloginfo( 'name' ),
            'description'    => get_bloginfo( 'description' ),

            // serverInfo : structure conforme MCP officiel
            'serverInfo'     => array(
                'name'    => get_bloginfo( 'name' ),
                'version' => GRAPHIN_AR_VERSION,
            ),

            // Métadonnées serveur étendues (optionnelles mais utiles)
            'mcpVersion'     => '1.0',
            'protocolVersion'=> '2024-11-05',
            'url'            => home_url( '/' ),

            // Endpoint de transport (champ obligatoire SEP-2127)
            'endpoint'       => rest_url( GRAPHIN_AR_REST_NS . '/mcp/call' ),

            'transport'      => array(
                'type'      => 'http',
                'protocols' => array( 'http' ),
            ),

            // Authentification
            'authentication' => array(
                'type'    => empty( $opts['mcp_token_hash'] ) ? 'none' : 'bearer',
                'scheme'  => empty( $opts['mcp_token_hash'] ) ? null : 'Bearer',
            ),

            // Capabilities standard MCP
            'capabilities'   => array(
                'tools'     => array( 'listChanged' => false ),
                'resources' => false,
                'prompts'   => false,
                'sampling'  => false,
            ),

            // Liste détaillée des outils exposés (au format MCP officiel)
            'tools'          => self::mcp_tools_list(),

            // Vendor info
            'vendor'         => array(
                'name'    => 'Graph\'in',
                'url'     => 'https://graph-in.fr/',
                'product' => 'Graph\'in Agent-Ready',
                'version' => GRAPHIN_AR_VERSION,
            ),

            // Découverte croisée
            'related'        => array(
                'manifest'         => rest_url( GRAPHIN_AR_REST_NS . '/mcp/manifest' ),
                'agentSkillsIndex' => home_url( '/.well-known/agent-skills/index.json' ),
                'apiCatalog'       => home_url( '/.well-known/api-catalog' ),
            ),
        );

        return apply_filters( 'graphin_ar_mcp_server_card', $card );
    }

    /**
     * /.well-known/agent-skills/index.json — V0.1.4 — Format RFC v0.2.0.
     *
     * Conforme à la spec Cloudflare agent-skills-discovery-rfc :
     * https://github.com/cloudflare/agent-skills-discovery-rfc
     *
     * Champs OBLIGATOIRES :
     *   - $schema (URI vers le schéma JSON)
     *   - skills (tableau)
     *   - chaque skill doit avoir : name, type, description, url, hash (SHA-256)
     *
     * Cible : critère "Index des compétences agents" du test Cloudflare.
     */
    private static function build_agent_skills_index() {
        $home = home_url( '/' );

        // Liste des compétences exposées par le site, avec calcul de hash SHA-256
        // sur le contenu pointé (ou sur l'URL si le contenu n'est pas connu à l'avance).
        $skills = array();

        // Skill 1 : Read Markdown content via negotiation HTTP
        $skills[] = self::build_skill(
            'read_markdown_content',
            'tool',
            'Retrieve any page or article in clean Markdown format via HTTP content negotiation (Accept: text/markdown).',
            $home,
            'Use HTTP header "Accept: text/markdown" on any URL of the site to receive a Markdown version optimized for AI agents.'
        );

        // Skill 2 : Read agent-optimized content (DOM nettoyé)
        $skills[] = self::build_skill(
            'read_agent_dom',
            'tool',
            'Retrieve a single post or page as a clean semantic JSON document with title, content (Markdown), facts, entities, and metadata.',
            rest_url( GRAPHIN_AR_REST_NS . '/agent/post/{slug}' ),
            'GET request to /wp-json/graphin/v1/agent/{type}/{slug} with type in {post, page, product}.'
        );

        // Skill 3 : Search content
        $skills[] = self::build_skill(
            'search_content',
            'tool',
            'Full-text search across all published content of the site.',
            rest_url( GRAPHIN_AR_REST_NS . '/mcp/call' ),
            'POST {tool: "search_posts", args: {query: "..."}} to the MCP call endpoint.'
        );

        // Skill 4 : Browse by taxonomy
        $skills[] = self::build_skill(
            'browse_taxonomy',
            'tool',
            'List public taxonomies (categories, tags) and retrieve content under a specific taxonomy term.',
            rest_url( GRAPHIN_AR_REST_NS . '/mcp/call' ),
            'POST {tool: "list_taxonomies"} or {tool: "get_by_category", args: {term_id: 123}}.'
        );

        // Skill 5 : List recent content
        $skills[] = self::build_skill(
            'list_recent_content',
            'tool',
            'Retrieve the most recently modified or published content of the site.',
            rest_url( GRAPHIN_AR_REST_NS . '/mcp/call' ),
            'POST {tool: "list_recent", args: {limit: 20, type: "post"}}.'
        );

        // Skill 6 : Site index (llms.txt)
        $skills[] = self::build_skill(
            'site_index',
            'document',
            'Curated text-based index of the most relevant pages of the site, in llms.txt format.',
            home_url( '/llms.txt' ),
            'GET request, returns plain text in llms.txt standard format.'
        );

        // Skill 7 : Site corpus complet (llms-full.txt)
        $skills[] = self::build_skill(
            'site_corpus',
            'document',
            'Complete text corpus of all public content of the site, optimized for AI consumption.',
            home_url( '/llms-full.txt' ),
            'GET request, returns plain text Markdown corpus.'
        );

        // Skill 8 : Site metadata
        $skills[] = self::build_skill(
            'site_info',
            'tool',
            'Retrieve site metadata including name, description, language, content types, and discovery feeds.',
            rest_url( GRAPHIN_AR_REST_NS . '/mcp/call' ),
            'POST {tool: "site_info"}.'
        );

        // Skill produit si WooCommerce actif
        if ( class_exists( 'WooCommerce' ) ) {
            $skills[] = self::build_skill(
                'browse_products',
                'tool',
                'Retrieve product information including SKU, price, availability, and short description.',
                rest_url( GRAPHIN_AR_REST_NS . '/mcp/call' ),
                'POST {tool: "list_recent", args: {type: "product"}}.'
            );
        }

        $index = array(
            // Champ obligatoire selon spec Cloudflare
            '$schema'     => 'https://raw.githubusercontent.com/cloudflare/agent-skills-discovery-rfc/main/schema/v0.2.0.json',

            'version'     => '0.2.0',

            // Tableau de compétences (champ obligatoire)
            'skills'      => $skills,

            // Métadonnées site
            'site' => array(
                'name'        => get_bloginfo( 'name' ),
                'description' => get_bloginfo( 'description' ),
                'url'         => $home,
                'language'    => get_locale(),
            ),

            // Content signals (référence canonique vers robots.txt)
            'contentSignals' => array(
                'search'    => 'yes',
                'aiInput'   => 'yes',
                'aiTrain'   => 'no',
                'reference' => home_url( '/robots.txt' ),
            ),

            // Découverte croisée
            'related' => array(
                'mcpServerCard' => home_url( '/.well-known/mcp/server-card.json' ),
                'apiCatalog'    => home_url( '/.well-known/api-catalog' ),
                'llmsTxt'       => home_url( '/llms.txt' ),
                'robots'        => home_url( '/robots.txt' ),
            ),

            'contact' => array(
                'admin' => get_option( 'admin_email' ),
                'site'  => $home,
            ),

            'generator' => array(
                'name'    => 'Graph\'in Agent-Ready',
                'version' => GRAPHIN_AR_VERSION,
                'url'     => 'https://graph-in.fr/',
            ),
        );

        return apply_filters( 'graphin_ar_agent_skills_index', $index );
    }

    /**
     * Construit une entrée "skill" conforme RFC v0.2.0 avec hash SHA-256.
     *
     * Le hash sert à détecter les changements de la compétence (versioning
     * implicite). Pour des endpoints dynamiques, on hash la combinaison
     * (name + type + description + url) qui est stable.
     *
     * @param string $name        Identifiant court (snake_case).
     * @param string $type        "tool", "document", "service", "resource".
     * @param string $description Description en langage naturel.
     * @param string $url         URL pointant vers la compétence.
     * @param string $usage       Instructions d'usage pour l'agent.
     * @return array
     */
    private static function build_skill( $name, $type, $description, $url, $usage = '' ) {
        // Hash stable basé sur les champs descriptifs (pas sur le contenu réel)
        $stable_signature = $name . '|' . $type . '|' . $description . '|' . $url;
        $hash = hash( 'sha256', $stable_signature );

        $skill = array(
            'name'        => $name,
            'type'        => $type,
            'description' => $description,
            'url'         => $url,
            'hash'        => $hash,
        );

        if ( $usage ) {
            $skill['usage'] = $usage;
        }

        return $skill;
    }

    /**
     * Liste des outils MCP au format officiel MCP (avec inputSchema JSON Schema).
     */
    private static function mcp_tools_list() {
        return array(
            array(
                'name'        => 'search_posts',
                'description' => 'Full-text search across posts and pages.',
                'inputSchema' => array(
                    'type'       => 'object',
                    'properties' => array(
                        'query' => array( 'type' => 'string', 'description' => 'Search query' ),
                        'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10 ),
                    ),
                    'required' => array( 'query' ),
                ),
            ),
            array(
                'name'        => 'get_post',
                'description' => 'Retrieve a single post or page by slug or ID with full semantic content.',
                'inputSchema' => array(
                    'type'       => 'object',
                    'properties' => array(
                        'slug' => array( 'type' => 'string' ),
                        'id'   => array( 'type' => 'integer' ),
                    ),
                ),
            ),
            array(
                'name'        => 'list_recent',
                'description' => 'Return most recently modified content.',
                'inputSchema' => array(
                    'type'       => 'object',
                    'properties' => array(
                        'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20 ),
                        'type'  => array( 'type' => 'string', 'description' => 'Post type (post, page, product…)' ),
                    ),
                ),
            ),
            array(
                'name'        => 'get_by_category',
                'description' => 'Retrieve content under a specific taxonomy term.',
                'inputSchema' => array(
                    'type'       => 'object',
                    'properties' => array(
                        'taxonomy' => array( 'type' => 'string', 'default' => 'category' ),
                        'term_id'  => array( 'type' => 'integer' ),
                        'term_slug'=> array( 'type' => 'string' ),
                    ),
                ),
            ),
            array(
                'name'        => 'list_taxonomies',
                'description' => 'List public taxonomies and their top terms.',
                'inputSchema' => array(
                    'type'       => 'object',
                    'properties' => new stdClass(),
                ),
            ),
            array(
                'name'        => 'site_info',
                'description' => 'Site metadata.',
                'inputSchema' => array(
                    'type'       => 'object',
                    'properties' => new stdClass(),
                ),
            ),
        );
    }

    /**
     * Injecte les relations Link sous forme de balises <link> dans le <head> HTML.
     *
     * RFC 8288 section 4 : les relations Link peuvent être exprimées soit via
     * des headers HTTP, soit via des éléments <link> HTML. Les deux sont équivalents
     * pour les agents IA et les scanners (dont Cloudflare isitagentready).
     *
     * Ce fallback est nécessaire quand Cloudflare Enterprise ou tout CDN intermédiaire
     * supprime les headers HTTP personnalisés avant qu'ils atteignent le client.
     */
    public static function inject_link_tags() {
        if ( is_admin() || is_feed() || is_robots() ) return;

        $mcp_manifest = rest_url( GRAPHIN_AR_REST_NS . '/mcp/manifest' );

        echo "\n<!-- Graph'in Agent-Ready : Link relations (RFC 8288) -->\n";
        echo '<link rel="api-catalog" type="application/linkset+json" href="' . esc_url( home_url( '/.well-known/api-catalog' ) ) . '">' . "\n";
        echo '<link rel="mcp-server" type="application/json" href="' . esc_url( home_url( '/.well-known/mcp/server-card.json' ) ) . '">' . "\n";
        echo '<link rel="agent-skills" type="application/json" href="' . esc_url( home_url( '/.well-known/agent-skills/index.json' ) ) . '">' . "\n";
        echo '<link rel="service-doc" type="application/json" href="' . esc_url( $mcp_manifest ) . '">' . "\n";
        echo '<link rel="llms" type="text/plain" href="' . esc_url( home_url( '/llms.txt' ) ) . '">' . "\n";
        // V0.2.5 — OAuth/OIDC discovery links (RFC 8414 / RFC 9728)
        echo '<link rel="openid-configuration" type="application/json" href="' . esc_url( home_url( '/.well-known/openid-configuration' ) ) . '">' . "\n";
        echo '<link rel="oauth-protected-resource" type="application/json" href="' . esc_url( home_url( '/.well-known/oauth-protected-resource' ) ) . '">' . "\n";
        echo '<link rel="authorization-server" type="application/json" href="' . esc_url( home_url( '/.well-known/oauth-authorization-server' ) ) . '">' . "\n";
        echo "<!-- / Graph'in Agent-Ready -->\n\n";
    }

    /**
     * En-têtes HTTP Link sur la home et les pages publiques.
     *
     * Note : ces headers peuvent être filtrés par Cloudflare Enterprise / 10Web Pro.
     * La méthode inject_link_tags() fournit un fallback HTML équivalent.
     */
    public static function send_link_headers() {
        if ( is_admin() || is_feed() || is_robots() ) return;
        if ( headers_sent() ) return;

        /**
         * RFC 8288 : on envoie des chemins absolus (commençant par /) et non
         * des URLs complètes. Cloudflare isitagentready parse les chemins relatifs
         * comme indiqué dans leur documentation :
         *   Link: </.well-known/api-catalog>; rel="api-catalog"
         *
         * La convention IANA utilise des tirets (-) et non des underscores (_)
         * dans les noms de relations. On corrige mcp_server → mcp-server.
         */

        // RFC 9727 : catalogue d'API (chemin absolu, relation IANA enregistrée)
        header( 'Link: </.well-known/api-catalog>; rel="api-catalog"; type="application/linkset+json"', false );

        // SEP-2127 : carte serveur MCP
        header( 'Link: </.well-known/mcp/server-card.json>; rel="mcp-server"; type="application/json"', false );

        // RFC agent-skills v0.2.0 : index des compétences agents
        header( 'Link: </.well-known/agent-skills/index.json>; rel="agent-skills"; type="application/json"', false );

        // RFC 8288 : documentation du service MCP REST
        $mcp_manifest_path = '/' . ltrim( str_replace( home_url(), '', rest_url( GRAPHIN_AR_REST_NS . '/mcp/manifest' ) ), '/' );
        header( 'Link: <' . $mcp_manifest_path . '>; rel="service-doc"; type="application/json"', false );

        // llms.txt : index pour agents IA (standard llms.txt)
        header( 'Link: </llms.txt>; rel="llms"; type="text/plain"', false );

        // V0.2.5 — OAuth/OIDC discovery headers (RFC 8414 / RFC 9728)
        header( 'Link: </.well-known/openid-configuration>; rel="openid-configuration"; type="application/json"', false );
        header( 'Link: </.well-known/oauth-protected-resource>; rel="oauth-protected-resource"; type="application/json"', false );
        header( 'Link: </.well-known/oauth-authorization-server>; rel="authorization-server"; type="application/json"', false );

        // Markdown alternatif de la page courante (RFC 8288 rel=alternate)
        // Note : le module markdown émet aussi son propre Link sur la page,
        // on n'émet ici que le chemin racine pour la découverte globale.
        header( 'Link: </.md>; rel="alternate"; type="text/markdown"', false );
    }
}
