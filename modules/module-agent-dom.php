<?php
/**
 * Module Agent DOM (équivalent libre de GibberDOM)
 *
 * Stratégie : "Les deux combinés" (cf. config Graph'in)
 *
 *   1. ENDPOINT DÉDIÉ
 *      GET /wp-json/graphin/v1/agent/{type}/{slug}
 *      → renvoie un JSON sémantique compact, prêt à consommer par un agent.
 *
 *   2. NÉGOCIATION HTTP
 *      Sur n'importe quelle URL publique, si le client envoie
 *      `Accept: application/agent+json` (ou `application/vnd.graphin.agent+json`),
 *      on intercepte la requête et on renvoie le JSON sémantique au lieu du HTML.
 *
 *  Format de sortie (volontairement public et documenté, pas de format propriétaire) :
 *  {
 *    "@context": "https://graph-in.fr/agent-schema/v1",
 *    "type": "...", "url": "...", "title": "...", "lang": "fr_FR",
 *    "lead": "...", "content": "...(markdown)...",
 *    "facts": { ... }, "entities": { ... }, "related": [...],
 *    "meta": { "tokens": 1234, "modified": "ISO" }
 *  }
 */
class Graphin_AR_Module_Agent_DOM {

    const AGENT_MIME = 'application/agent+json';
    const ALT_MIME   = 'application/vnd.graphin.agent+json';

    public static function init() {
        add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
        add_action( 'template_redirect', array( __CLASS__, 'maybe_serve_negotiated' ), 1 );
        add_action( 'wp_head', array( __CLASS__, 'inject_alternate_link' ), 5 );
    }

    /**
     * Routes REST.
     */
    public static function register_routes() {
        register_rest_route( GRAPHIN_AR_REST_NS, '/agent/(?P<type>[a-z0-9_-]+)/(?P<slug>[a-z0-9_-]+)', array(
            'methods'  => 'GET',
            'callback' => array( __CLASS__, 'rest_get_post' ),
            'permission_callback' => array( 'Graphin_AR_Rest_Controller', 'rate_limit' ),
            'args' => array(
                'type' => array( 'sanitize_callback' => 'sanitize_key' ),
                'slug' => array( 'sanitize_callback' => 'sanitize_title' ),
            ),
        ) );
    }

    /**
     * Callback REST : renvoie la version agent d'un post.
     */
    public static function rest_get_post( $request ) {
        $type = $request['type'];
        $slug = $request['slug'];

        $args = array(
            'name'        => $slug,
            'post_type'   => $type,
            'post_status' => 'publish',
            'posts_per_page' => 1,
        );
        $posts = get_posts( $args );
        if ( empty( $posts ) ) {
            return new WP_Error( 'not_found', 'No post matches the type/slug pair.', array( 'status' => 404 ) );
        }
        $data = self::format_for_agent( $posts[0] );
        $response = rest_ensure_response( $data );
        $response->header( 'X-Robots-Tag', 'noindex, nofollow' );
        $response->header( 'Cache-Control', 'public, max-age=3600' );
        $response->header( 'Link', '<' . esc_url_raw( get_permalink( $posts[0] ) ) . '>; rel="canonical"' );
        return $response;
    }

    /**
     * Negotiation HTTP : si l'agent demande un MIME spécifique, on shortcut.
     */
    public static function maybe_serve_negotiated() {
        if ( is_admin() || is_feed() || is_robots() ) return;
        if ( empty( $_SERVER['HTTP_ACCEPT'] ) ) return;

        $accept = strtolower( $_SERVER['HTTP_ACCEPT'] );
        $matches = strpos( $accept, self::AGENT_MIME ) !== false
                || strpos( $accept, self::ALT_MIME ) !== false;
        if ( ! $matches ) return;

        // Page singulière uniquement
        if ( ! is_singular() ) return;

        $post = get_queried_object();
        if ( ! $post instanceof WP_Post ) return;

        $data = self::format_for_agent( $post );
        Graphin_AR_Rest_Controller::set_agent_headers( get_permalink( $post ) );
        header( 'Content-Type: ' . self::AGENT_MIME . '; charset=utf-8' );
        echo wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        exit;
    }

    /**
     * Annonce dans le <head> qu'une variante agent existe.
     */
    public static function inject_alternate_link() {
        if ( ! is_singular() ) return;
        $post = get_queried_object();
        if ( ! $post instanceof WP_Post ) return;
        $url  = rest_url( GRAPHIN_AR_REST_NS . '/agent/' . $post->post_type . '/' . $post->post_name );
        printf(
            '<link rel="alternate" type="%s" href="%s" />' . "\n",
            esc_attr( self::AGENT_MIME ),
            esc_url( $url )
        );
    }

    /**
     * Mise en forme finale, à partir de l'extracteur sémantique.
     */
    private static function format_for_agent( $post ) {
        $raw = Graphin_AR_Semantic_Extractor::extract( $post );
        if ( ! $raw ) return null;

        // Présentation pour l'agent : on conserve l'essentiel, on aplatit ce qui est utile
        $out = array(
            '@context' => 'https://graph-in.fr/agent-schema/v1',
            'type'     => $raw['type'],
            'id'       => $raw['id'],
            'url'      => $raw['url'],
            'lang'     => $raw['lang'],
            'title'    => $raw['title'],
            'lead'     => $raw['excerpt'],
            'content'  => $raw['content_md'],
            'facts'    => array(
                'published'  => $raw['published'],
                'modified'   => $raw['modified'],
                'author'     => $raw['author']['name'] ?? null,
                'word_count' => $raw['word_count'],
            ),
            'entities' => array(
                'taxonomies' => $raw['taxonomies'],
            ),
            'meta'     => array(
                'tokens_estimate' => $raw['token_estimate'],
            ),
        );

        if ( ! empty( $raw['featured'] ) ) {
            $out['media'] = array(
                'featured' => array(
                    'url' => $raw['featured']['url'],
                    'alt' => $raw['featured']['alt'],
                ),
            );
        }

        if ( ! empty( $raw['faq'] ) ) {
            $out['faq'] = $raw['faq'];
        }

        if ( ! empty( $raw['product'] ) ) {
            $out['product'] = $raw['product'];
        }

        return $out;
    }
}
