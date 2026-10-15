<?php
/**
 * Graphin_AR_Content_Cleaner — V1.1 durcie
 *
 * Durcissements :
 *   - XXE explicitement désactivé (LIBXML_NONET, libxml_disable_entity_loader)
 *   - Filtrage wp_kses_post() en amont (anti XSS stocké)
 *   - Échappement XPath strict via xpath_string() (anti injection XPath)
 *   - Strip de tous les attributs on* (event handlers JS)
 *   - Strip des href/src en javascript: vbscript: data:text/html
 *   - Liste de balises élargie (meta, link, base, frame, applet)
 */
class Graphin_AR_Content_Cleaner {

    private static $strip_tags = array(
        'script', 'style', 'noscript', 'iframe', 'embed', 'object',
        'svg', 'canvas', 'audio', 'video', 'source', 'picture',
        'form', 'input', 'button', 'select', 'textarea',
        'meta', 'link', 'base', 'frame', 'frameset', 'applet',
    );

    private static $noise_keywords = array(
        'advert', 'ads-', 'banner', 'sponsor', 'promo',
        'social-share', 'share-buttons', 'sharedaddy',
        'related-posts', 'related-articles',
        'newsletter-signup', 'popup', 'modal',
        'breadcrumb', 'pagination', 'comments-area',
        'site-header', 'site-footer', 'site-navigation',
        'sidebar', 'widget-area',
    );

    /**
     * Nettoie une chaine HTML, safe pour exposition publique.
     */
    public static function clean( $html ) {
        if ( empty( $html ) ) {
            return '';
        }

        // Pré-filtrage WP : enlève déjà 90% des vecteurs XSS stockés
        $html = wp_kses_post( $html );

        if ( ! class_exists( 'DOMDocument' ) ) {
            return self::clean_fallback( $html );
        }

        libxml_use_internal_errors( true );

        // PHP < 8 : on coupe explicitement le chargement d'entités externes
        $previous = null;
        if ( PHP_VERSION_ID < 80000 && function_exists( 'libxml_disable_entity_loader' ) ) {
            $previous = libxml_disable_entity_loader( true );
        }

        $doc = new DOMDocument( '1.0', 'UTF-8' );
        $wrapped = '<?xml encoding="UTF-8"><div>' . $html . '</div>';
        // LIBXML_NONET interdit toute requête réseau (DTD externes), parade XXE complémentaire
        $flags = LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET;
        $doc->loadHTML( $wrapped, $flags );
        libxml_clear_errors();

        if ( $previous !== null && function_exists( 'libxml_disable_entity_loader' ) ) {
            libxml_disable_entity_loader( $previous );
        }

        $xpath = new DOMXPath( $doc );

        // 1. Strip balises non-sémantiques
        foreach ( self::$strip_tags as $tag ) {
            $nodes = $doc->getElementsByTagName( $tag );
            $to_remove = array();
            foreach ( $nodes as $n ) {
                $to_remove[] = $n;
            }
            foreach ( $to_remove as $n ) {
                if ( $n->parentNode ) {
                    $n->parentNode->removeChild( $n );
                }
            }
        }

        // 2. Strip blocs class/id contenant un mot-clé bruit (échappé safe)
        foreach ( self::$noise_keywords as $kw ) {
            $kw_safe = self::xpath_string( $kw );
            $query = sprintf(
                "//*[contains(translate(@class,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),%s) or contains(translate(@id,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),%s)]",
                $kw_safe, $kw_safe
            );
            $nodes = $xpath->query( $query );
            if ( $nodes ) {
                $to_remove = array();
                foreach ( $nodes as $n ) {
                    $to_remove[] = $n;
                }
                foreach ( $to_remove as $n ) {
                    if ( $n->parentNode ) {
                        $n->parentNode->removeChild( $n );
                    }
                }
            }
        }

        // 3. Strip attributs visuels + tous les on* (event handlers) + protocoles dangereux
        $all = $xpath->query( '//*' );
        $strip_attrs_exact = array(
            'style', 'class', 'id',
            'data-elementor-type', 'data-elementor-id',
            'data-id', 'data-widget_type', 'data-settings',
            'role', 'aria-label', 'aria-hidden',
        );
        foreach ( $all as $el ) {
            foreach ( $strip_attrs_exact as $a ) {
                if ( $el->hasAttribute( $a ) ) {
                    $el->removeAttribute( $a );
                }
            }
            $to_remove = array();
            foreach ( $el->attributes as $attr ) {
                $name_lower = strtolower( $attr->name );
                // Tous les attributs on*
                if ( strpos( $name_lower, 'on' ) === 0 ) {
                    $to_remove[] = $attr->name;
                    continue;
                }
                // href/src en protocole dangereux
                if ( in_array( $name_lower, array( 'href', 'src' ), true ) ) {
                    $val = strtolower( trim( $attr->value ) );
                    if ( strpos( $val, 'javascript:' ) === 0
                      || strpos( $val, 'vbscript:' ) === 0
                      || strpos( $val, 'data:text/html' ) === 0 ) {
                        $to_remove[] = $attr->name;
                    }
                }
            }
            foreach ( $to_remove as $name ) {
                $el->removeAttribute( $name );
            }
        }

        $clean = '';
        $body = $doc->getElementsByTagName( 'div' )->item( 0 );
        if ( $body ) {
            foreach ( $body->childNodes as $child ) {
                $clean .= $doc->saveHTML( $child );
            }
        }

        $clean = preg_replace( '/\s+/', ' ', $clean );
        $clean = preg_replace( '/>\s+</', '><', $clean );
        // V1.1 : nettoyer les résidus de DTD/CDATA et attributs orphelins
        $clean = preg_replace( '/^[\]>\s]+/', '', $clean );
        $clean = preg_replace( '/<!--.*?-->/s', '', $clean );

        return trim( $clean );
    }

    public static function to_text( $html ) {
        $cleaned = self::clean( $html );
        $cleaned = preg_replace(
            '#</(p|div|li|h[1-6]|blockquote|article|section|td|tr)>#i',
            ' </$1>',
            $cleaned
        );
        $text = wp_strip_all_tags( $cleaned, true );
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        return trim( preg_replace( '/\s+/', ' ', $text ) );
    }

    public static function to_markdown( $html ) {
        $clean = self::clean( $html );
        if ( empty( $clean ) ) {
            return '';
        }

        $patterns = array(
            '#<h1[^>]*>(.*?)</h1>#is' => "\n\n# $1\n\n",
            '#<h2[^>]*>(.*?)</h2>#is' => "\n\n## $1\n\n",
            '#<h3[^>]*>(.*?)</h3>#is' => "\n\n### $1\n\n",
            '#<h4[^>]*>(.*?)</h4>#is' => "\n\n#### $1\n\n",
            '#<h5[^>]*>(.*?)</h5>#is' => "\n\n##### $1\n\n",
            '#<h6[^>]*>(.*?)</h6>#is' => "\n\n###### $1\n\n",
            '#<(strong|b)[^>]*>(.*?)</\1>#is' => '**$2**',
            '#<(em|i)[^>]*>(.*?)</\1>#is' => '*$2*',
            '#<a[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)</a>#is' => '[$2]($1)',
            '#<li[^>]*>(.*?)</li>#is' => "- $1\n",
            '#<ul[^>]*>(.*?)</ul>#is' => "\n$1\n",
            '#<ol[^>]*>(.*?)</ol>#is' => "\n$1\n",
            '#<blockquote[^>]*>(.*?)</blockquote>#is' => "\n> $1\n",
            '#<code[^>]*>(.*?)</code>#is' => '`$1`',
            '#<p[^>]*>(.*?)</p>#is' => "\n\n$1\n\n",
            '#<br\s*/?>#i' => "\n",
        );

        foreach ( $patterns as $regex => $replace ) {
            $clean = preg_replace( $regex, $replace, $clean );
        }

        $md = wp_strip_all_tags( $clean );
        $md = html_entity_decode( $md, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $md = preg_replace( "/\n{3,}/", "\n\n", $md );

        return trim( $md );
    }

    /**
     * Fallback regex si DOMDocument absent.
     */
    private static function clean_fallback( $html ) {
        $html = preg_replace( '#<(script|style|noscript|iframe|svg|canvas|audio|video|form|object|embed|applet|meta|link|base|frame|frameset)[^>]*>.*?</\1>#is', '', $html );
        $html = preg_replace( '#<(input|embed|source|br|meta|link|base)[^>]*/?>#i', '', $html );
        foreach ( self::$noise_keywords as $kw ) {
            $html = preg_replace(
                '#<(\w+)[^>]*(class|id)="[^"]*' . preg_quote( $kw, '#' ) . '[^"]*"[^>]*>.*?</\1>#is',
                '',
                $html
            );
        }
        $html = preg_replace( '/\s+on\w+\s*=\s*"[^"]*"/i', '', $html );
        $html = preg_replace( "/\s+on\w+\s*=\s*'[^']*'/i", '', $html );
        $html = preg_replace( '/\s+(href|src)\s*=\s*["\']\s*(javascript|vbscript|data:text\/html):[^"\']*["\']/i', '', $html );
        $html = preg_replace( '/\s+(style|class|id|data-[\w-]+|role|aria-[\w-]+)="[^"]*"/i', '', $html );
        $html = preg_replace( "/\s+(style|class|id|data-[\w-]+|role|aria-[\w-]+)='[^']*'/i", '', $html );
        $html = preg_replace( '/\s+/', ' ', $html );
        return trim( $html );
    }

    /**
     * Échappement strict pour littéral XPath (XPath 1.0 ne supporte pas l'escape direct).
     */
    private static function xpath_string( $value ) {
        if ( strpos( $value, "'" ) === false ) {
            return "'" . $value . "'";
        }
        if ( strpos( $value, '"' ) === false ) {
            return '"' . $value . '"';
        }
        $parts = explode( "'", $value );
        $out = array();
        foreach ( $parts as $i => $p ) {
            if ( $p !== '' ) {
                $out[] = "'" . $p . "'";
            }
            if ( $i < count( $parts ) - 1 ) {
                $out[] = '"\'"';
            }
        }
        return 'concat(' . implode( ',', $out ) . ')';
    }
}
