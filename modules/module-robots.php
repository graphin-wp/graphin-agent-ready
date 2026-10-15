<?php
/**
 * Module robots.txt
 *
 * Ajoute des directives Allow explicites pour les bots IA légitimes.
 * Si robots.txt physique existe (préférence WP), on le complète via le filtre.
 */
class Graphin_AR_Module_Robots {

    public static function init() {
        add_filter( 'robots_txt', array( __CLASS__, 'extend' ), 10, 2 );
    }

    public static function extend( $output, $public ) {
        if ( ! $public ) return $output;

        $bots = array(
            'GPTBot',           // OpenAI
            'ChatGPT-User',     // OpenAI (browsing)
            'OAI-SearchBot',    // OpenAI search
            'ClaudeBot',        // Anthropic crawler
            'Claude-Web',       // Anthropic web fetch
            'Claude-User',      // Anthropic user fetch
            'PerplexityBot',    // Perplexity
            'Perplexity-User',  // Perplexity user
            'Google-Extended',  // Google AI training
            'GoogleOther',      // Google misc
            'Applebot',         // Apple
            'Applebot-Extended',// Apple AI
            'CCBot',            // Common Crawl
            'cohere-ai',        // Cohere
            'Bytespider',       // ByteDance
            'Diffbot',          // Diffbot
            'Amazonbot',        // Amazon
            'meta-externalagent', // Meta
        );

        $extra  = "\n# Graph'in Agent-Ready : crawlers IA légitimes\n";
        foreach ( $bots as $bot ) {
            $extra .= "User-agent: {$bot}\n";
            $extra .= "Allow: /\n\n";
        }

        // Pointeurs supplémentaires
        $extra .= "# Documents pour agents IA\n";
        $extra .= 'Sitemap: ' . home_url( '/llms.txt' ) . "\n";
        $extra .= 'Sitemap: ' . home_url( '/llms-full.txt' ) . "\n";

        return $output . $extra;
    }
}
