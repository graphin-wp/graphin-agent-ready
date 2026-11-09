<?php
/**
 * Module robots
 *
 * - Robots virtuel (filtre robots_txt, quand il n'y a pas de fichier physique) :
 *   Content-Signal et Allow explicites pour les bots IA de graphin_ar_ai_bots().
 * - Balise meta robots (filtre wp_robots, V0.2.22) : max-snippet:-1,
 *   max-image-preview:large, max-video-preview:-1. Le but est d'être cité en entier.
 */
class Graphin_AR_Module_Robots {

    public static function init() {
        add_filter( 'robots_txt', array( __CLASS__, 'extend' ), 10, 2 );
        // Priorité haute : passe après WordPress et les plugins SEO, sans rien écraser.
        add_filter( 'wp_robots', array( __CLASS__, 'max_previews' ), 999 );
    }

    public static function extend( $output, $public ) {
        if ( ! $public ) return $output;

        $extra  = "\n# Graph'in Agent-Ready : crawlers IA légitimes\n";
        $extra .= 'Content-Signal: ' . GRAPHIN_AR_CONTENT_SIGNAL . "\n\n";
        foreach ( graphin_ar_ai_bots() as $bot ) {
            $extra .= "User-agent: {$bot}\n";
            $extra .= "Allow: /\n\n";
        }

        return $output . $extra;
    }

    /**
     * Ajoute les directives d'aperçu maximal sans toucher à un réglage existant.
     *
     * Rien n'est ajouté sur une page en noindex ou none (page de connexion,
     * site masqué aux moteurs, page exclue par un plugin SEO). Une valeur déjà
     * posée (par exemple max-snippet:50 d'un plugin SEO) est gardée telle quelle,
     * et max-snippet n'est pas ajouté si nosnippet est présent.
     */
    public static function max_previews( $robots ) {
        if ( ! is_array( $robots ) || ! empty( $robots['noindex'] ) || ! empty( $robots['none'] ) ) {
            return $robots;
        }

        $wanted = array(
            'max-snippet'       => '-1',
            'max-image-preview' => 'large',
            'max-video-preview' => '-1',
        );
        if ( ! empty( $robots['nosnippet'] ) ) unset( $wanted['max-snippet'] );

        foreach ( $wanted as $key => $value ) {
            if ( ! isset( $robots[ $key ] ) ) $robots[ $key ] = $value;
        }
        return $robots;
    }
}
