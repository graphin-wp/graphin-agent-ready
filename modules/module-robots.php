<?php
/**
 * Module robots
 *
 * - Robots virtuel (filtre robots_txt, quand il n'y a pas de fichier physique) :
 *   Content-Signal et Allow explicites pour les bots IA de graphin_ar_ai_bots().
 * - Balise meta robots (filtre wp_robots, V0.2.22) : max-snippet:-1 et
 *   max-video-preview:-1 (max-image-preview:large vient de WordPress). Le but est d'être cité en entier.
 */
class Graphin_AR_Module_Robots {

    public static function init() {
        add_filter( 'robots_txt', array( __CLASS__, 'extend' ), 10, 2 );
        // Priorité haute : passe après WordPress et les plugins SEO, sans rien écraser.
        add_filter( 'wp_robots', array( __CLASS__, 'max_previews' ), 999 );
    }

    public static function extend( $output, $public ) {
        if ( ! $public ) return $output;

        return $output . "\n# Graph'in Agent-Ready\n" . implode( "\n", graphin_ar_robots_block_lines() ) . "\n";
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

        // max-image-preview:large est déjà posé par WordPress (5.7+).
        $wanted = array( 'max-snippet' => '-1', 'max-video-preview' => '-1' );
        if ( ! empty( $robots['nosnippet'] ) ) unset( $wanted['max-snippet'] );

        return $robots + $wanted; // + garde les valeurs déjà posées
    }
}
