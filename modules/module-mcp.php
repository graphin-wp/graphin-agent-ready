<?php
/**
 * Module MCP / WebMCP — V1 : lecture + recherche structurée
 *
 * Implémentation HTTP/REST inspirée du Model Context Protocol d'Anthropic,
 * mais exposée en HTTP simple (pas de stdio/SSE) — donc directement consommable
 * par n'importe quel agent qui sait faire un GET ou POST.
 *
 * Endpoints :
 *   GET  /wp-json/graphin/v1/mcp/manifest
 *        → décrit les outils disponibles (équivalent du "list_tools" MCP)
 *
 *   POST /wp-json/graphin/v1/mcp/call
 *        body: { "tool": "search_posts", "params": { "query": "..." } }
 *        → exécute l'outil et renvoie le résultat
 *
 * Outils V1 :
 *   - search_posts(query, type?, limit?)        : recherche full-text
 *   - get_post(type, slug)                      : récupère une page complète
 *   - list_recent(type?, limit?)                : derniers contenus publiés
 *   - get_by_category(taxonomy, term, limit?)   : filtrage par taxonomie
 *   - list_taxonomies()                         : taxonomies & termes du site
 *   - site_info()                               : métadonnées globales
 */
class Graphin_AR_Module_MCP {

    public static function init() {
        add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
    }

    public static function register_routes() {
        register_rest_route( GRAPHIN_AR_REST_NS, '/mcp/manifest', array(
            'methods'  => 'GET',
            'callback' => array( __CLASS__, 'rest_manifest' ),
            'permission_callback' => array( 'Graphin_AR_Rest_Controller', 'rate_limit' ),
        ) );

        register_rest_route( GRAPHIN_AR_REST_NS, '/mcp/call', array(
            'methods'  => 'POST',
            'callback' => array( __CLASS__, 'rest_call' ),
            'permission_callback' => array( 'Graphin_AR_Rest_Controller', 'check_token' ),
        ) );
    }

    /**
     * Manifeste : décrit les outils disponibles.
     * V1.1 : on n'expose plus si un token est requis ou non
     *        (le 401 sur /call le révèle déjà, pas besoin d'amplifier)
     */
    public static function rest_manifest( $request ) {
        $manifest = array(
            'protocol' => 'graphin-mcp-v1',
            'site' => array(
                'name'  => get_bloginfo( 'name' ),
                'url'   => home_url( '/' ),
                'desc'  => get_bloginfo( 'description' ),
            ),
            'tools' => self::tools_descriptor(),
            'examples' => array(
                array(
                    'tool' => 'search_posts',
                    'params' => array( 'query' => 'tarif', 'limit' => 5 ),
                ),
                array(
                    'tool' => 'get_post',
                    'params' => array( 'type' => 'page', 'slug' => 'contact' ),
                ),
            ),
        );
        $response = rest_ensure_response( $manifest );
        $response->header( 'Cache-Control', 'public, max-age=600' );
        $response->header( 'X-Robots-Tag', 'noindex, nofollow' );
        return $response;
    }

    /**
     * Dispatcher : route vers le bon outil.
     */
    public static function rest_call( $request ) {
        $tool   = sanitize_key( $request->get_param( 'tool' ) );
        $params = (array) $request->get_param( 'params' );

        $methods = array(
            'search_posts'    => 'tool_search_posts',
            'get_post'        => 'tool_get_post',
            'list_recent'     => 'tool_list_recent',
            'get_by_category' => 'tool_get_by_category',
            'list_taxonomies' => 'tool_list_taxonomies',
            'site_info'       => 'tool_site_info',
        );

        if ( ! isset( $methods[ $tool ] ) ) {
            // V1.1 : un tool inconnu = potentielle tentative d'énumération / fuzzing
            Graphin_AR_Rest_Controller::log_event(
                $_SERVER['REMOTE_ADDR'] ?? 'unknown',
                'unknown_tool:' . substr( $tool, 0, 30 ),
                $request
            );
            return new WP_Error( 'unknown_tool', 'Unknown tool.', array( 'status' => 400 ) );
        }
        $callable = array( __CLASS__, $methods[ $tool ] );
        $result = call_user_func( $callable, $params );

        // V1.1 : log opt-in des appels MCP (si log activé dans admin)
        Graphin_AR_Rest_Controller::log_event(
            $_SERVER['REMOTE_ADDR'] ?? 'unknown',
            'mcp_call:' . $tool,
            $request
        );

        $response = rest_ensure_response( array(
            'tool'   => $tool,
            'result' => $result,
        ) );
        $response->header( 'X-Robots-Tag', 'noindex, nofollow' );
        return $response;
    }

    /* -------------------- Descripteurs des outils -------------------- */

    private static function tools_descriptor() {
        return array(
            array(
                'name' => 'search_posts',
                'description' => 'Full-text search across posts and pages.',
                'params' => array(
                    'query' => array( 'type' => 'string', 'required' => true ),
                    'type'  => array( 'type' => 'string', 'required' => false, 'default' => 'any' ),
                    'limit' => array( 'type' => 'integer', 'required' => false, 'default' => 10, 'max' => 50 ),
                ),
            ),
            array(
                'name' => 'get_post',
                'description' => 'Retrieve a single post (full semantic version).',
                'params' => array(
                    'type' => array( 'type' => 'string', 'required' => true ),
                    'slug' => array( 'type' => 'string', 'required' => true ),
                ),
            ),
            array(
                'name' => 'list_recent',
                'description' => 'Return most recently modified content.',
                'params' => array(
                    'type'  => array( 'type' => 'string', 'required' => false, 'default' => 'post' ),
                    'limit' => array( 'type' => 'integer', 'required' => false, 'default' => 10, 'max' => 50 ),
                ),
            ),
            array(
                'name' => 'get_by_category',
                'description' => 'Retrieve content under a specific taxonomy term.',
                'params' => array(
                    'taxonomy' => array( 'type' => 'string', 'required' => true ),
                    'term'     => array( 'type' => 'string', 'required' => true ),
                    'limit'    => array( 'type' => 'integer', 'required' => false, 'default' => 10, 'max' => 50 ),
                ),
            ),
            array(
                'name' => 'list_taxonomies',
                'description' => 'List public taxonomies and their top terms.',
                'params' => array(),
            ),
            array(
                'name' => 'site_info',
                'description' => 'Site metadata: name, description, languages, public post types.',
                'params' => array(),
            ),
        );
    }

    /* -------------------- Implémentation des outils -------------------- */

    private static function tool_search_posts( $params ) {
        $query = sanitize_text_field( $params['query'] ?? '' );
        if ( empty( $query ) ) return array();
        $type  = sanitize_key( $params['type'] ?? 'any' );
        $limit = min( 50, max( 1, (int) ( $params['limit'] ?? 10 ) ) );

        $args = array(
            's'              => $query,
            'posts_per_page' => $limit,
            'post_status'    => 'publish',
        );
        if ( $type !== 'any' ) {
            $args['post_type'] = $type;
        } else {
            $args['post_type'] = self::queryable_post_types();
        }
        return Graphin_AR_Semantic_Extractor::extract_list( $args );
    }

    private static function tool_get_post( $params ) {
        $type = sanitize_key( $params['type'] ?? '' );
        $slug = sanitize_title( $params['slug'] ?? '' );
        if ( ! $type || ! $slug ) return null;

        $found = get_posts( array(
            'name'           => $slug,
            'post_type'      => $type,
            'post_status'    => 'publish',
            'posts_per_page' => 1,
        ) );
        if ( empty( $found ) ) return null;
        return Graphin_AR_Semantic_Extractor::extract( $found[0] );
    }

    private static function tool_list_recent( $params ) {
        $type  = sanitize_key( $params['type'] ?? 'post' );
        $limit = min( 50, max( 1, (int) ( $params['limit'] ?? 10 ) ) );
        return Graphin_AR_Semantic_Extractor::extract_list( array(
            'post_type'      => $type === 'any' ? self::queryable_post_types() : $type,
            'posts_per_page' => $limit,
        ) );
    }

    private static function tool_get_by_category( $params ) {
        $tax   = sanitize_key( $params['taxonomy'] ?? '' );
        $term  = sanitize_title( $params['term'] ?? '' );
        $limit = min( 50, max( 1, (int) ( $params['limit'] ?? 10 ) ) );
        if ( ! $tax || ! $term ) return array();

        return Graphin_AR_Semantic_Extractor::extract_list( array(
            'post_type'      => self::queryable_post_types(),
            'posts_per_page' => $limit,
            'tax_query'      => array(
                array(
                    'taxonomy' => $tax,
                    'field'    => 'slug',
                    'terms'    => $term,
                ),
            ),
        ) );
    }

    private static function tool_list_taxonomies( $params ) {
        $taxes = get_taxonomies( array( 'public' => true ), 'objects' );
        $out = array();
        foreach ( $taxes as $slug => $tax ) {
            $terms = get_terms( array(
                'taxonomy' => $slug,
                'hide_empty' => true,
                'number' => 30,
            ) );
            if ( is_wp_error( $terms ) ) continue;
            $out[] = array(
                'slug'  => $slug,
                'label' => $tax->labels->name,
                'terms' => array_map( function( $t ) {
                    return array( 'name' => $t->name, 'slug' => $t->slug, 'count' => $t->count );
                }, $terms ),
            );
        }
        return $out;
    }

    private static function tool_site_info( $params ) {
        return array(
            'name'        => get_bloginfo( 'name' ),
            'description' => get_bloginfo( 'description' ),
            'url'         => home_url( '/' ),
            'lang'        => get_locale(),
            'post_types'  => self::queryable_post_types(),
            'feeds'       => array(
                'llms_txt'      => home_url( '/llms.txt' ),
                'llms_full_txt' => home_url( '/llms-full.txt' ),
                'mcp_manifest'  => rest_url( GRAPHIN_AR_REST_NS . '/mcp/manifest' ),
            ),
        );
    }

    /**
     * Liste des post_types publics interrogeables (exclut attachment, nav_menu_item, etc.)
     */
    private static function queryable_post_types() {
        $types = get_post_types( array(
            'public'              => true,
            'exclude_from_search' => false,
        ), 'names' );
        unset( $types['attachment'] );
        return array_values( $types );
    }
}
