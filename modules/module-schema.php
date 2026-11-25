<?php
/**
 * Module Schema.org (V1.2)
 *
 * Évolution majeure : détection RUNTIME des JSON-LD déjà émis par d'autres plugins.
 *
 * Principe :
 *   1. On hook get_header (très tôt) pour démarrer un buffer de sortie
 *   2. On hook wp_head priorité 9999 (juste avant </head>) pour finaliser
 *   3. On parse le HTML capturé pour extraire les @type JSON-LD déjà présents
 *   4. On n'injecte QUE les types absents, agnostique du plugin SEO source
 *
 * Cette approche fonctionne avec : Yoast, Rank Math, AIOSEO, Schema Pro, SEOPress,
 * Slim SEO, schémas en dur dans le thème, ou n'importe quel plugin futur.
 *
 * Le mode "complément" devient le mode par défaut et ne nécessite plus de détection
 * de plugin par classe ou constante (qui était fragile).
 */
class Graphin_AR_Module_Schema {

    /**
     * Cache des @type JSON-LD trouvés dans la sortie courante.
     * Reset à chaque nouvelle requête (statique de classe = scope par requête PHP).
     */
    private static $existing_types = null;

    public static function init() {
        // V1.2 : on capture la sortie wp_head dès le début (priorité 1)
        // pour pouvoir lire ce que Yoast / Rank Math / AIOSEO émettent à priorité 10
        add_action( 'wp_head', array( __CLASS__, 'start_buffer' ), 1 );
        // Notre injection arrive après tout le monde (priorité 99)
        add_action( 'wp_head', array( __CLASS__, 'output' ), 99 );
    }

    /**
     * Démarre un buffer de sortie au tout début de wp_head.
     * Le buffer est "transparent" : on lit son contenu sans le purger,
     * et le HTML capturé continue de s'afficher normalement.
     */
    public static function start_buffer() {
        if ( is_admin() || is_feed() || is_robots() ) return;
        ob_start();
    }

    public static function output() {
        if ( is_admin() || is_feed() || is_robots() ) return;

        // V1.2 : récupérer le contenu du buffer démarré à start_buffer
        // ob_get_clean() : récupère + ferme le buffer + on réémet le contenu pour ne rien casser
        $head_so_far = '';
        if ( ob_get_level() > 0 ) {
            $head_so_far = ob_get_clean();
            // On réémet immédiatement ce que les autres plugins ont produit
            echo $head_so_far;
        }

        $opts = graphin_ar_get_options();
        $complement = ! empty( $opts['schema_complement_mode'] );

        // Détection runtime des @type JSON-LD déjà présents dans head_so_far
        $existing = self::extract_types_from_html( $head_so_far );

        $blocks = array();

        // 1. Organization : site-wide
        if ( ! $complement || ! self::type_exists( 'Organization', $existing ) ) {
            $org = self::organization();
            if ( $org ) $blocks[] = $org;
        }

        // 2. WebSite (homepage uniquement)
        if ( is_front_page() && ( ! $complement || ! self::type_exists( 'WebSite', $existing ) ) ) {
            $blocks[] = self::website();
        }

        // 3. Singular content
        if ( is_singular() ) {
            $post = get_queried_object();
            if ( $post instanceof WP_Post ) {
                $data = Graphin_AR_Semantic_Extractor::extract( $post );
                if ( $data ) {

                    if ( $post->post_type === 'product' && ! empty( $data['product'] ) ) {
                        if ( ! $complement || ! self::type_exists( 'Product', $existing ) ) {
                            $blocks[] = self::product( $data );
                        }
                    } elseif ( $post->post_type === 'page' ) {
                        if ( ! $complement || ! self::type_exists( 'WebPage', $existing ) ) {
                            $blocks[] = self::webpage( $data );
                        }
                    } else {
                        // Article et types similaires
                        if ( ! $complement || ! self::any_type_exists( array( 'Article', 'NewsArticle', 'BlogPosting' ), $existing ) ) {
                            $blocks[] = self::article( $data );
                        }
                    }

                    // FAQPage : ajout systématique si détecté ET non déjà présent
                    // (la plupart des plugins SEO ne le font que sur leurs propres blocs FAQ)
                    if ( ! empty( $data['faq'] ) && ! self::type_exists( 'FAQPage', $existing )
                         && ! self::content_has_faqpage( $post->post_content ) ) {
                        $blocks[] = self::faqpage( $data['faq'] );
                    }
                }
            }
        }

        // 4. LocalBusiness sur l'accueil si la case est cochée et la fiche a une adresse (V0.2.25)
        if ( ! empty( $opts['local_business'] ) && is_front_page()
             && ( ! $complement || ! self::any_type_exists( self::local_business_types(), $existing ) ) ) {
            $business = self::local_business();
            if ( $business ) $blocks[] = $business;
        }

        if ( empty( $blocks ) ) return;

        echo "\n<!-- Graph'in Agent-Ready : Schema.org (complément) -->\n";
        foreach ( $blocks as $b ) {
            echo '<script type="application/ld+json">' . "\n";
            echo wp_json_encode( $b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
            echo "\n</script>\n";
        }
    }

    /**
     * Extrait tous les @type JSON-LD trouvés dans une chaine HTML.
     *
     * @param string $html  Le HTML déjà émis par les plugins amont.
     * @return array        Liste des @type rencontrés (déduplication).
     */
    private static function extract_types_from_html( $html ) {
        if ( empty( $html ) ) return array();

        $types = array();

        // Extraire tous les blocs <script type="application/ld+json">…</script>
        if ( preg_match_all(
            '#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is',
            $html,
            $matches
        ) ) {
            foreach ( $matches[1] as $json_text ) {
                $decoded = json_decode( trim( $json_text ), true );
                if ( $decoded === null ) continue;
                self::collect_types( $decoded, $types );
            }
        }

        return array_unique( $types );
    }

    /**
     * Walker récursif : trouve tous les @type dans une structure JSON-LD,
     * y compris dans les @graph et les sous-objets imbriqués.
     */
    private static function collect_types( $data, &$types ) {
        if ( ! is_array( $data ) ) return;

        // @type peut être une string OU un tableau (cas multi-typing JSON-LD)
        if ( isset( $data['@type'] ) ) {
            if ( is_string( $data['@type'] ) ) {
                $types[] = $data['@type'];
            } elseif ( is_array( $data['@type'] ) ) {
                foreach ( $data['@type'] as $t ) {
                    if ( is_string( $t ) ) $types[] = $t;
                }
            }
        }

        // @graph : tableau d'entités, chacune avec son propre @type
        if ( isset( $data['@graph'] ) && is_array( $data['@graph'] ) ) {
            foreach ( $data['@graph'] as $entity ) {
                self::collect_types( $entity, $types );
            }
        }

        // Récursion sur les sous-objets (mainEntity, author, publisher, etc.)
        foreach ( $data as $key => $value ) {
            if ( $key === '@type' || $key === '@graph' ) continue;
            if ( is_array( $value ) ) {
                self::collect_types( $value, $types );
            }
        }
    }

    /**
     * Vérifie qu'un type est déjà présent (comparaison case-insensitive et tolérante
     * aux préfixes namespacés type "schema:Organization").
     */
    private static function type_exists( $needle, $haystack ) {
        $needle_lc = strtolower( $needle );
        foreach ( $haystack as $found ) {
            $found_lc = strtolower( $found );
            // Match direct ou avec préfixe (schema:Organization, http://schema.org/Organization)
            if ( $found_lc === $needle_lc
              || substr( $found_lc, -strlen( ':' . $needle_lc ) ) === ':' . $needle_lc
              || substr( $found_lc, -strlen( '/' . $needle_lc ) ) === '/' . $needle_lc ) {
                return true;
            }
        }
        return false;
    }

    /**
     * FAQPage déjà posé dans le contenu (V0.2.26). L'en-tête lu par output()
     * ne le montre pas : JSON-LD écrit à la main dans la page (bloc de code
     * Enfold, stocké tel quel) ou accordéon Enfold avec son balisage FAQ.
     */
    private static function content_has_faqpage( $content ) {
        if ( self::type_exists( 'FAQPage', self::extract_types_from_html( $content ) ) ) {
            return true;
        }
        // Enfold n'écrit son balisage FAQ que si son option « markup » est active.
        if ( function_exists( 'avia_get_option' ) && 'inactive' === avia_get_option( 'markup' ) ) {
            return false;
        }
        preg_match_all( '/' . get_shortcode_regex( array( 'av_toggle_container' ) ) . '/', $content, $containers, PREG_SET_ORDER );
        foreach ( $containers as $container ) {
            $atts = shortcode_parse_atts( $container[3] );
            if ( ! empty( $atts['faq_markup'] ) ) return true;
        }
        return false;
    }

    private static function any_type_exists( $needles, $haystack ) {
        foreach ( $needles as $n ) {
            if ( self::type_exists( $n, $haystack ) ) return true;
        }
        return false;
    }

    /**
     * LocalBusiness a une vingtaine de sous-types. Si l'un est présent, on s'abstient.
     */
    private static function local_business_types() {
        return array(
            'LocalBusiness', 'Restaurant', 'Store', 'ProfessionalService',
            'AutoDealer', 'BankOrCreditUnion', 'Dentist', 'Hotel', 'Hospital',
            'LegalService', 'Library', 'MovieTheater', 'Physician',
            'RealEstateAgent', 'TravelAgency', 'AnimalShelter', 'AutomotiveBusiness',
        );
    }

    /* -------------------- Schémas individuels -------------------- */

    /**
     * Organization tirée de la fiche d'identité (V0.2.25) : nom (la fiche
     * reprend le nom du site s'il n'y en a pas d'autre), logo, raison sociale,
     * SIRET, TVA, adresse, téléphone, e-mail, profils.
     */
    private static function organization() {
        $name = (string) graphin_identity_get( 'org_name' );
        if ( '' === $name ) return null;
        $out = array(
            '@context' => 'https://schema.org',
            '@type'    => 'Organization',
            'name'     => $name,
            'url'      => home_url( '/' ),
        );
        $logo = Graphin_Identity::logo_url();
        if ( '' !== $logo ) $out['logo'] = $logo;
        $out = array_merge( $out, Graphin_Identity::schema_properties() );
        if ( ! empty( $out['telephone'] ) ) {
            $out['contactPoint'] = array(
                '@type' => 'ContactPoint',
                'telephone' => $out['telephone'],
                'contactType' => 'customer service',
            );
        }
        $same_as = (array) graphin_identity_get( 'same_as', array() );
        if ( $same_as ) $out['sameAs'] = array_values( $same_as );
        return $out;
    }

    private static function website() {
        return array(
            '@context' => 'https://schema.org',
            '@type'    => 'WebSite',
            'name'     => get_bloginfo( 'name' ),
            'url'      => home_url( '/' ),
            'potentialAction' => array(
                '@type'  => 'SearchAction',
                'target' => array(
                    '@type'       => 'EntryPoint',
                    'urlTemplate' => home_url( '/?s={search_term_string}' ),
                ),
                'query-input' => 'required name=search_term_string',
            ),
        );
    }

    private static function webpage( $data ) {
        return array(
            '@context'      => 'https://schema.org',
            '@type'         => 'WebPage',
            'url'           => $data['url'],
            'name'          => $data['title'],
            'description'   => $data['excerpt'],
            'inLanguage'    => $data['lang'],
            'dateModified'  => $data['modified'],
        );
    }

    private static function article( $data ) {
        $out = array(
            '@context'         => 'https://schema.org',
            '@type'            => 'Article',
            'headline'         => $data['title'],
            'description'      => $data['excerpt'],
            'url'              => $data['url'],
            'datePublished'    => $data['published'],
            'dateModified'     => $data['modified'],
            'inLanguage'       => $data['lang'],
            'wordCount'        => $data['word_count'],
        );
        if ( ! empty( $data['author']['name'] ) ) {
            $out['author'] = array(
                '@type' => 'Person',
                'name'  => $data['author']['name'],
                'url'   => $data['author']['url'] ?? '',
            );
        }
        if ( ! empty( $data['featured']['url'] ) ) {
            $out['image'] = $data['featured']['url'];
        }
        return $out;
    }

    private static function faqpage( $faq ) {
        $main = array();
        foreach ( $faq as $q ) {
            $main[] = array(
                '@type' => 'Question',
                'name'  => $q['question'],
                'acceptedAnswer' => array(
                    '@type' => 'Answer',
                    'text'  => $q['answer'],
                ),
            );
        }
        return array(
            '@context'   => 'https://schema.org',
            '@type'      => 'FAQPage',
            'mainEntity' => $main,
        );
    }

    private static function product( $data ) {
        $p = $data['product'];
        $out = array(
            '@context'    => 'https://schema.org',
            '@type'       => 'Product',
            'name'        => $data['title'],
            'description' => $data['excerpt'],
            'url'         => $data['url'],
        );
        if ( ! empty( $p['sku'] ) )    $out['sku']   = $p['sku'];
        if ( ! empty( $data['featured']['url'] ) ) $out['image'] = $data['featured']['url'];

        if ( $p['price'] !== '' ) {
            $out['offers'] = array(
                '@type'         => 'Offer',
                'price'         => $p['price'],
                'priceCurrency' => $p['currency'],
                'availability'  => $p['in_stock']
                                    ? 'https://schema.org/InStock'
                                    : 'https://schema.org/OutOfStock',
                'url'           => $data['url'],
            );
        }
        if ( $p['review_count'] && $p['rating'] ) {
            $out['aggregateRating'] = array(
                '@type'       => 'AggregateRating',
                'ratingValue' => $p['rating'],
                'reviewCount' => $p['review_count'],
            );
        }
        return $out;
    }

    /**
     * LocalBusiness de l'accueil (V0.2.25), lu dans la fiche d'identité :
     * adresse en PostalAddress (rue, code postal, ville, pays), téléphone
     * international, e-mail, raison sociale et SIRET, logo en image. Sans
     * adresse dans la fiche, rien n'est publié (l'adresse est obligatoire
     * pour Google).
     */
    private static function local_business() {
        $props = Graphin_Identity::schema_properties();
        if ( empty( $props['address'] ) ) return null;
        $out = array_merge( array(
            '@context' => 'https://schema.org',
            '@type'    => 'LocalBusiness',
            '@id'      => home_url( '/' ) . '#localbusiness',
            'name'     => (string) graphin_identity_get( 'org_name' ),
            'url'      => home_url( '/' ),
        ), $props );
        $logo = Graphin_Identity::logo_url();
        if ( '' !== $logo ) $out['image'] = $logo;
        return $out;
    }
}
