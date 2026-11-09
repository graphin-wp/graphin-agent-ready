<?php
/**
 * Module llms.txt
 *
 * Sert /llms.txt et /llms-full.txt dynamiquement (pas de fichier physique).
 * Régénération automatique à chaque save_post (via Cache_Manager).
 *
 *   /llms.txt       : index Markdown des pages clés (titre + lien + résumé court)
 *   /llms-full.txt  : version étendue, contenu Markdown complet de toutes les pages publiées
 */
class Graphin_AR_Module_LLMS_Txt {

    public static function init() {
        add_action( 'init', array( __CLASS__, 'add_rewrite' ) );
        add_filter( 'query_vars', array( __CLASS__, 'add_query_var' ) );
        add_action( 'template_redirect', array( __CLASS__, 'maybe_serve' ), 1 );
    }

    public static function add_rewrite() {
        add_rewrite_rule( '^llms\.txt$',      'index.php?graphin_llms=index', 'top' );
        add_rewrite_rule( '^llms-full\.txt$', 'index.php?graphin_llms=full',  'top' );
    }

    public static function add_query_var( $vars ) {
        $vars[] = 'graphin_llms';
        return $vars;
    }

    public static function maybe_serve() {
        $kind = get_query_var( 'graphin_llms' );
        if ( ! $kind ) return;

        Graphin_AR_Rest_Controller::set_agent_headers( home_url( '/' ) );
        header( 'Content-Type: text/plain; charset=utf-8' );

        if ( $kind === 'index' ) {
            echo self::generate_index();
        } else {
            echo self::generate_full();
        }
        exit;
    }

    /**
     * /llms.txt : vue d'ensemble.
     */
    private static function generate_index() {
        $cached = Graphin_AR_Cache_Manager::get( 'llmstxt' );
        if ( $cached !== false ) return $cached;

        $opts = graphin_ar_get_options();
        $limit = max( 5, min( 200, (int) $opts['llms_max_items'] ) );

        $site_name = Graphin_AR_Semantic_Extractor::clean_text( get_bloginfo( 'name' ) );
        $tagline   = Graphin_AR_Semantic_Extractor::clean_text( get_bloginfo( 'description' ) );
        $home      = home_url( '/' );

        $out  = '# ' . $site_name . "\n\n";
        if ( $tagline ) {
            $out .= '> ' . $tagline . "\n\n";
        }
        $out .= '_Source : ' . $home . '_' . "\n\n";

        // Pages principales
        $pages = Graphin_AR_Semantic_Extractor::extract_list( array(
            'post_type'      => 'page',
            'posts_per_page' => 20,
            'orderby'        => 'menu_order title',
            'order'          => 'ASC',
        ) );
        if ( $pages ) {
            $out .= "## Pages clés\n\n";
            foreach ( $pages as $p ) {
                $out .= sprintf( "- [%s](%s)", $p['title'], $p['url'] );
                if ( ! empty( $p['excerpt'] ) ) {
                    $out .= ' : ' . wp_trim_words( $p['excerpt'], 25, '…' );
                }
                $out .= "\n";
            }
            $out .= "\n";
        }

        // Articles récents
        $posts = Graphin_AR_Semantic_Extractor::extract_list( array(
            'post_type'      => 'post',
            'posts_per_page' => $limit,
        ) );
        if ( $posts ) {
            $out .= "## Articles récents\n\n";
            foreach ( $posts as $p ) {
                $out .= sprintf( "- [%s](%s)", $p['title'], $p['url'] );
                if ( ! empty( $p['excerpt'] ) ) {
                    $out .= ' : ' . wp_trim_words( $p['excerpt'], 25, '…' );
                }
                $out .= "\n";
            }
            $out .= "\n";
        }

        // WooCommerce
        if ( class_exists( 'WooCommerce' ) ) {
            $products = Graphin_AR_Semantic_Extractor::extract_list( array(
                'post_type'      => 'product',
                'posts_per_page' => 30,
            ) );
            if ( $products ) {
                $out .= "## Produits\n\n";
                foreach ( $products as $p ) {
                    $out .= sprintf( "- [%s](%s)\n", $p['title'], $p['url'] );
                }
                $out .= "\n";
            }
        }

        // Optionnel
        $out .= "## Optional\n\n";
        $sitemap = function_exists( 'get_sitemap_url' ) ? get_sitemap_url( 'index' ) : false;
        $out .= '- [Plan du site](' . ( $sitemap ? $sitemap : home_url( '/sitemap.xml' ) ) . ")\n";
        $out .= '- [Variante agent (JSON)](' . rest_url( GRAPHIN_AR_REST_NS . '/agent/' ) . ")\n";

        Graphin_AR_Cache_Manager::set( 'llmstxt', $out, HOUR_IN_SECONDS );
        return $out;
    }

    /**
     * /llms-full.txt : version étendue, attention au volume.
     */
    private static function generate_full() {
        $cached = Graphin_AR_Cache_Manager::get( 'llmstxt_full' );
        if ( $cached !== false ) return $cached;

        $items = Graphin_AR_Semantic_Extractor::extract_list( array(
            'post_type'      => array( 'post', 'page' ),
            'posts_per_page' => 200,
        ) );

        $out  = '# ' . Graphin_AR_Semantic_Extractor::clean_text( get_bloginfo( 'name' ) ) . " — corpus complet\n\n";
        $out .= '_Généré le ' . date_i18n( 'c' ) . "_\n\n---\n\n";

        foreach ( $items as $item ) {
            $data = Graphin_AR_Semantic_Extractor::extract( $item['id'] );
            if ( ! $data ) continue;
            $out .= '## ' . $data['title'] . "\n\n";
            $out .= '_' . $data['url'] . "_\n\n";
            $out .= $data['content_md'] . "\n\n---\n\n";
        }

        Graphin_AR_Cache_Manager::set( 'llmstxt_full', $out, 6 * HOUR_IN_SECONDS );
        return $out;
    }
}
