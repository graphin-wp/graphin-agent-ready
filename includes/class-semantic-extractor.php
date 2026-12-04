<?php
/**
 * Graphin_AR_Semantic_Extractor
 *
 * Le coeur du plugin. Prend un WP_Post (ou un ID) et renvoie une représentation
 * structurée et propre, prête à être formatée en JSON, Markdown, JSON-LD, etc.
 *
 * Toutes les sorties du plugin (DOM nettoyé, MCP, Schema, Markdown) consomment
 * cette structure unique. Ne jamais dupliquer cette logique ailleurs.
 */
class Graphin_AR_Semantic_Extractor {

    /**
     * Extrait la structure sémantique d'un post.
     *
     * @param int|WP_Post $post
     * @return array|null
     */
    public static function extract( $post ) {
        $post = get_post( $post );
        if ( ! $post || $post->post_status !== 'publish' ) {
            return null;
        }

        // V1.1 : exclure les posts protégés par mot de passe
        if ( ! empty( $post->post_password ) ) {
            return null;
        }

        // V1.1 : exclure les posts marqués noindex (Yoast/Rank Math/AIOSEO)
        if ( self::is_noindex( $post ) ) {
            return null;
        }

        // V1.1 : honorer le hook pour permettre l'exclusion personnalisée
        if ( apply_filters( 'graphin_ar_skip_post', false, $post ) ) {
            return null;
        }

        // Cache : on tente la lecture
        $cached = Graphin_AR_Cache_Manager::get_post( $post->ID );
        if ( $cached !== false ) {
            return $cached;
        }

        $data = array(
            'id'           => $post->ID,
            'type'         => $post->post_type,
            'slug'         => $post->post_name,
            'url'          => get_permalink( $post ),
            'title'        => self::clean_text( get_the_title( $post ) ),
            'excerpt'      => self::get_excerpt( $post ),
            'content_text' => Graphin_AR_Content_Cleaner::to_text( $post->post_content ),
            'content_md'   => Graphin_AR_Content_Cleaner::to_markdown(
                                  apply_filters( 'the_content', $post->post_content )
                              ),
            'lang'         => self::get_lang( $post ),
            'published'    => mysql2date( 'c', $post->post_date_gmt, false ),
            'modified'     => mysql2date( 'c', $post->post_modified_gmt, false ),
            'author'       => self::get_author( $post ),
            'taxonomies'   => self::get_taxonomies( $post ),
            'featured'     => self::get_featured_image( $post ),
            'word_count'   => str_word_count( wp_strip_all_tags( $post->post_content ) ),
            'token_estimate' => self::estimate_tokens( $post->post_content ),
        );

        // Spécifique WooCommerce
        if ( class_exists( 'WooCommerce' ) && $post->post_type === 'product' ) {
            $data['product'] = self::get_product_data( $post->ID );
        }

        // Détection FAQ (blocs Gutenberg type yoast/faq-block ou Q:/R: pattern)
        $data['faq'] = self::extract_faq( $post );

        // On laisse les devs étendre
        $data = apply_filters( 'graphin_ar_post_data', $data, $post );

        Graphin_AR_Cache_Manager::set_post( $post->ID, $data );

        return $data;
    }

    /**
     * Extrait une liste légère de posts (pour llms.txt, search, listings).
     *
     * @param array $args  Arguments WP_Query.
     * @return array       Tableau de structures réduites.
     */
    public static function extract_list( $args = array() ) {
        $defaults = array(
            'post_type'      => array( 'post', 'page' ),
            'post_status'    => 'publish',
            'posts_per_page' => 50,
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'no_found_rows'  => true,
            // V1.1 : exclure les posts protégés
            'has_password'   => false,
        );
        $args = wp_parse_args( $args, $defaults );
        $query = new WP_Query( $args );

        $items = array();
        foreach ( $query->posts as $p ) {
            // V1.1 : double sécurité, re-filtrer côté code
            if ( ! empty( $p->post_password ) ) continue;
            if ( self::is_noindex( $p ) ) continue;
            if ( apply_filters( 'graphin_ar_skip_post', false, $p ) ) continue;

            $items[] = array(
                'id'       => $p->ID,
                'type'     => $p->post_type,
                'slug'     => $p->post_name,
                'url'      => get_permalink( $p ),
                'title'    => self::clean_text( get_the_title( $p ) ),
                'excerpt'  => self::get_excerpt( $p ),
                'modified' => mysql2date( 'c', $p->post_modified_gmt, false ),
            );
        }
        return $items;
    }

    /* -------------------- Helpers privés -------------------- */

    /**
     * Résumé d'une page pour llms.txt (V0.2.21).
     * Ordre : description SEO saisie (SEO Bridge, Yoast, Rank Math, AIOSEO),
     * puis extrait WordPress, puis début du contenu nettoyé.
     */
    private static function get_excerpt( $post ) {
        $meta_keys = apply_filters( 'graphin_ar_description_meta_keys', array(
            '_graphin_meta_desc',
            '_yoast_wpseo_metadesc',
            'rank_math_description',
            '_aioseo_description',
        ) );
        foreach ( $meta_keys as $key ) {
            $value = get_post_meta( $post->ID, $key, true );
            if ( is_string( $value ) && trim( $value ) !== '' ) {
                return self::clean_text( $value );
            }
        }

        if ( ! empty( $post->post_excerpt ) ) {
            return self::clean_text( $post->post_excerpt );
        }

        // Contenu : on retire scripts et styles, et on garde un espace entre
        // les blocs pour ne pas coller les mots (« maison.Vue sur… »).
        $html = preg_replace( '#<(script|style|noscript)\b[^>]*>.*?</\1>#is', ' ', (string) $post->post_content );
        $html = preg_replace( '#<!--.*?-->#s', ' ', $html );
        $html = preg_replace( '#</?(p|div|section|article|header|footer|figure|figcaption|h[1-6]|li|ul|ol|br|span|a|details|summary|blockquote|td|th|tr)\b[^>]*>#i', ' ', $html );
        $text = self::clean_text( wp_strip_all_tags( strip_shortcodes( $html ) ) );

        return wp_trim_words( $text, 40, '…' );
    }

    /**
     * Texte brut lisible : entités HTML décodées, espaces réduits (V0.2.21).
     */
    public static function clean_text( $text ) {
        $text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = preg_replace( '/[\s\x{00A0}]+/u', ' ', $text );
        return trim( $text );
    }

    private static function get_lang( $post ) {
        // Polylang / WPML compat
        if ( function_exists( 'pll_get_post_language' ) ) {
            return pll_get_post_language( $post->ID, 'locale' ) ?: get_locale();
        }
        if ( has_filter( 'wpml_post_language_details' ) ) {
            $details = apply_filters( 'wpml_post_language_details', null, $post->ID );
            if ( ! empty( $details['locale'] ) ) return $details['locale'];
        }
        return get_locale();
    }

    private static function get_author( $post ) {
        $author_id = $post->post_author;
        if ( ! $author_id ) return null;
        $u = get_userdata( $author_id );
        if ( ! $u ) return null;
        return array(
            'name' => $u->display_name,
            'url'  => get_author_posts_url( $author_id ),
        );
    }

    private static function get_taxonomies( $post ) {
        $taxes = get_object_taxonomies( $post->post_type, 'objects' );
        $out = array();
        foreach ( $taxes as $slug => $tax ) {
            if ( ! $tax->public ) continue;
            $terms = wp_get_post_terms( $post->ID, $slug, array( 'fields' => 'all' ) );
            if ( is_wp_error( $terms ) || empty( $terms ) ) continue;
            $out[ $slug ] = array_map( function( $t ) {
                return array(
                    'name' => $t->name,
                    'slug' => $t->slug,
                    'url'  => get_term_link( $t ),
                );
            }, $terms );
        }
        return $out;
    }

    private static function get_featured_image( $post ) {
        $thumb_id = get_post_thumbnail_id( $post );
        if ( ! $thumb_id ) return null;
        $src = wp_get_attachment_image_src( $thumb_id, 'large' );
        if ( ! $src ) return null;
        return array(
            'url'    => $src[0],
            'width'  => $src[1],
            'height' => $src[2],
            'alt'    => get_post_meta( $thumb_id, '_wp_attachment_image_alt', true ),
        );
    }

    /**
     * V1.1 : whitelist stricte des champs WooCommerce.
     * Aucun accès aux métadonnées privées (_billing_*, _shipping_*, customer notes…).
     */
    private static function get_product_data( $product_id ) {
        if ( ! function_exists( 'wc_get_product' ) ) return null;
        $product = wc_get_product( $product_id );
        if ( ! $product ) return null;

        // Visibilité produit : exclure hidden / private
        if ( method_exists( $product, 'get_catalog_visibility' )
             && in_array( $product->get_catalog_visibility(), array( 'hidden' ), true ) ) {
            return null;
        }
        if ( method_exists( $product, 'get_status' )
             && $product->get_status() !== 'publish' ) {
            return null;
        }

        return array(
            'sku'           => (string) $product->get_sku(),
            'price'         => (string) $product->get_price(),
            'regular_price' => (string) $product->get_regular_price(),
            'sale_price'    => (string) $product->get_sale_price(),
            'currency'      => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
            'in_stock'      => (bool) $product->is_in_stock(),
            // Quantité stock : volontairement omise (info commerciale potentiellement sensible)
            'short_desc'    => Graphin_AR_Content_Cleaner::to_text( $product->get_short_description() ),
            'rating'        => (float) $product->get_average_rating(),
            'review_count'  => (int) $product->get_review_count(),
        );
    }

    /**
     * V1.1 : détecte si un post est marqué noindex par les plugins SEO usuels.
     */
    private static function is_noindex( $post ) {
        // Yoast SEO
        $yoast = get_post_meta( $post->ID, '_yoast_wpseo_meta-robots-noindex', true );
        if ( $yoast === '1' ) return true;
        // Rank Math
        $rm = get_post_meta( $post->ID, 'rank_math_robots', true );
        if ( is_array( $rm ) && in_array( 'noindex', $rm, true ) ) return true;
        // AIOSEO (All in One SEO)
        $aio = get_post_meta( $post->ID, '_aioseo_robots_noindex', true );
        if ( $aio === '1' || $aio === 1 || $aio === true ) return true;
        return false;
    }

    /**
     * Détecte une FAQ dans le contenu : bloc FAQ de Yoast, accordéons Enfold
     * (V0.2.26), ou titre H3/H4 en « ? » suivi d'un paragraphe.
     */
    private static function extract_faq( $post ) {
        $faq = array();
        $content = $post->post_content;

        // Bloc FAQ de Yoast
        if ( has_block( 'yoast/faq-block', $content ) ) {
            $blocks = parse_blocks( $content );
            foreach ( $blocks as $block ) {
                if ( $block['blockName'] === 'yoast/faq-block' && ! empty( $block['attrs']['questions'] ) ) {
                    foreach ( $block['attrs']['questions'] as $q ) {
                        $faq[] = array(
                            'question' => $q['jsonQuestion'] ?? '',
                            'answer'   => $q['jsonAnswer'] ?? '',
                        );
                    }
                }
            }
        }

        // Accordéons Enfold (V0.2.26)
        if ( empty( $faq ) ) {
            $faq = self::enfold_toggles_faq( $content );
        }

        // Pattern simple : H3 question + paragraphe réponse
        if ( empty( $faq ) ) {
            if ( preg_match_all( '#<h[34][^>]*>([^<]+\?)</h[34]>\s*<p[^>]*>(.*?)</p>#is', $content, $m ) ) {
                foreach ( $m[1] as $i => $question ) {
                    $faq[] = array(
                        'question' => trim( wp_strip_all_tags( $question ) ),
                        'answer'   => trim( wp_strip_all_tags( $m[2][ $i ] ) ),
                    );
                }
            }
        }

        return $faq;
    }

    /**
     * Questions-réponses des accordéons Enfold (V0.2.26) : chaque [av_toggle]
     * dont le titre finit par « ? ». Les autres (« Programme », « Tarifs »)
     * ne sont pas des questions et restent hors de la FAQ.
     */
    private static function enfold_toggles_faq( $content ) {
        $faq = array();
        preg_match_all( '/' . get_shortcode_regex( array( 'av_toggle' ) ) . '/', $content, $toggles, PREG_SET_ORDER );
        foreach ( $toggles as $toggle ) {
            $atts     = shortcode_parse_atts( $toggle[3] );
            $question = self::clean_text( $atts['title'] ?? '' );
            if ( '?' !== substr( $question, -1 ) ) continue;
            $answer = Graphin_AR_Content_Cleaner::to_text( strip_shortcodes( $toggle[5] ) );
            if ( '' !== $answer ) {
                $faq[] = array(
                    'question' => $question,
                    'answer'   => $answer,
                );
            }
        }
        return $faq;
    }

    /**
     * Estimation grossière du nombre de tokens (approximativement 1 token ≈ 4 caractères en EN, 3 en FR).
     */
    private static function estimate_tokens( $content ) {
        $text = wp_strip_all_tags( $content );
        return (int) ceil( mb_strlen( $text ) / 3.5 );
    }
}
