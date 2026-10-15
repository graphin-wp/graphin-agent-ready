<?php
/**
 * Module Markdown
 *
 * Deux mécanismes :
 *   1. URL suffixée : /mon-article.md  → renvoie le Markdown en text/markdown
 *   2. Négociation : Accept: text/markdown sur n'importe quelle URL → idem
 *
 * + balises <link rel="alternate" type="text/markdown"> dans le head
 * + header HTTP Link sur les réponses HTML
 *
 * X-Markdown-Tokens : compteur estimé de tokens (utile aux agents qui jugent
 * si le doc rentre dans leur contexte).
 */
class Graphin_AR_Module_Markdown {

    public static function init() {
        add_action( 'init', array( __CLASS__, 'add_rewrite' ) );
        add_filter( 'query_vars', array( __CLASS__, 'add_query_var' ) );
        add_action( 'template_redirect', array( __CLASS__, 'maybe_serve' ), 2 );
        add_action( 'wp_head', array( __CLASS__, 'inject_alternate_link' ), 5 );
        add_action( 'send_headers', array( __CLASS__, 'send_link_header' ) );
    }

    public static function add_rewrite() {
        // URL en .md : on capte tout slug qui finit par .md
        add_rewrite_rule( '^(.+)\.md/?$', 'index.php?graphin_md_path=$matches[1]', 'top' );
    }

    public static function add_query_var( $vars ) {
        $vars[] = 'graphin_md_path';
        return $vars;
    }

    public static function maybe_serve() {
        $path = get_query_var( 'graphin_md_path' );
        $accept_md = ! empty( $_SERVER['HTTP_ACCEPT'] )
                     && strpos( strtolower( $_SERVER['HTTP_ACCEPT'] ), 'text/markdown' ) !== false;

        // Cas 1 : URL .md
        if ( ! empty( $path ) ) {
            $post = self::resolve_post_from_path( $path );
            if ( $post ) {
                self::output( $post );
            } else {
                status_header( 404 );
                exit;
            }
        }

        // Cas 2 : header Accept: text/markdown
        if ( $accept_md && is_singular() ) {
            $post = get_queried_object();
            if ( $post instanceof WP_Post ) {
                self::output( $post );
            }
        }
    }

    /**
     * Résout un chemin "/blog/mon-article" en WP_Post.
     */
    private static function resolve_post_from_path( $path ) {
        $path = trim( $path, '/' );
        $url  = home_url( '/' . $path . '/' );
        $post_id = url_to_postid( $url );
        if ( ! $post_id ) {
            // Fallback : recherche par slug exact
            $slug = basename( $path );
            $found = get_posts( array(
                'name'           => $slug,
                'post_type'      => array( 'post', 'page' ),
                'post_status'    => 'publish',
                'posts_per_page' => 1,
            ) );
            if ( $found ) return $found[0];
            return null;
        }
        return get_post( $post_id );
    }

    private static function output( $post ) {
        $data = Graphin_AR_Semantic_Extractor::extract( $post );
        if ( ! $data ) {
            status_header( 404 );
            exit;
        }

        $md = self::build_markdown_doc( $data );

        Graphin_AR_Rest_Controller::set_agent_headers( get_permalink( $post ) );
        header( 'Content-Type: text/markdown; charset=utf-8' );
        header( 'X-Markdown-Tokens: ' . (int) $data['token_estimate'] );
        echo $md;
        exit;
    }

    /**
     * Génère un document Markdown complet avec front-matter YAML utile à l'agent.
     */
    private static function build_markdown_doc( $data ) {
        $front = array(
            'title'     => $data['title'],
            'url'       => $data['url'],
            'lang'      => $data['lang'],
            'type'      => $data['type'],
            'modified'  => $data['modified'],
        );

        $yaml = "---\n";
        foreach ( $front as $k => $v ) {
            $yaml .= sprintf( "%s: %s\n", $k, str_replace( "\n", ' ', $v ) );
        }
        $yaml .= "---\n\n";

        $body = '# ' . $data['title'] . "\n\n";
        if ( ! empty( $data['excerpt'] ) ) {
            $body .= '> ' . $data['excerpt'] . "\n\n";
        }
        $body .= $data['content_md'] . "\n";

        if ( ! empty( $data['faq'] ) ) {
            $body .= "\n\n## FAQ\n\n";
            foreach ( $data['faq'] as $q ) {
                $body .= '**' . $q['question'] . "**\n\n";
                $body .= $q['answer'] . "\n\n";
            }
        }

        return $yaml . $body;
    }

    /**
     * <link rel="alternate" type="text/markdown" href=".md"> dans le <head>.
     */
    public static function inject_alternate_link() {
        if ( ! is_singular() ) return;
        $url = trailingslashit( get_permalink() );
        $md  = preg_replace( '#/$#', '.md', $url );
        printf(
            '<link rel="alternate" type="text/markdown" href="%s" />' . "\n",
            esc_url( $md )
        );
    }

    /**
     * Sur la réponse HTML : header Link vers la variante Markdown (pages singulières).
     * Les headers Link RFC 8288 agent-ready sont gérés par le .htaccess (insert_with_markers).
     */
    public static function send_link_header() {
        if ( is_admin() ) return;

        // Header Link vers variante Markdown (pages singulières uniquement)
        if ( ! is_singular() ) return;
        $url = trailingslashit( get_permalink() );
        if ( ! $url ) return;
        $md  = preg_replace( '#/$#', '.md', $url );
        header( 'Link: <' . esc_url_raw( $md ) . '>; rel=alternate; type="text/markdown"', false );
    }
}
