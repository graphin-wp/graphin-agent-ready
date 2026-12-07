<?php
/**
 * Plugin Name: Graph'in Agent-Ready
 * Plugin URI:  https://graph-in.fr/
 * Description: Optimise un site WordPress pour les agents IA (Claude, ChatGPT, Perplexity, Cursor…). Génère DOM nettoyé, Markdown, llms.txt, Schema.org et endpoints MCP/WebMCP.
 * Version:     0.2.26
 * Author:      Graph'in
 * License:     GPLv2 or later
 * Text Domain: graphin-agent-ready
 * Update URI: https://github.com/graphin-wp/graphin-agent-ready
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'GRAPHIN_AR_VERSION', '0.2.26' );
define( 'GRAPHIN_AR_PATH', plugin_dir_path( __FILE__ ) );
define( 'GRAPHIN_AR_URL', plugin_dir_url( __FILE__ ) );
define( 'GRAPHIN_AR_REST_NS', 'graphin/v1' );

require_once GRAPHIN_AR_PATH . 'includes/class-graphin-gh-updater.php';

Graphin_GH_Updater_V1::boot( array(
    'repo'         => 'graphin-wp/graphin-agent-ready',
    'slug'         => 'graphin-agent-ready',
    'basename'     => 'graphin-agent-ready/graphin-agent-ready.php',
    'version'      => GRAPHIN_AR_VERSION,
    'name'         => "Graph'in Agent-Ready",
    'description'  => "Optimise un site WordPress pour les agents IA : DOM nettoyé, Markdown, llms.txt, Schema.org, MCP.",
    'requires_php' => '7.4',
    'requires_wp'  => '5.7',
) );

/*
 * Fiche d'identité du site commune aux extensions Graph'in (V0.2.26) : nom,
 * logo, adresse et téléphone viennent de Réglages > Identité du site. Les
 * anciens champs d'Agent-Ready y sont repris une fois (graphin_ar_legacy_identity).
 */
require_once GRAPHIN_AR_PATH . 'includes/graphin-identity/load.php';
graphin_identity_use( 'agent-ready' );
add_filter( 'graphin_identity_legacy_agent-ready', 'graphin_ar_legacy_identity' );

/**
 * Anciens champs Schema.org d'Agent-Ready (0.2.24 et avant), repris une seule
 * fois par la fiche en saisie manuelle, sans écraser une saisie existante.
 * L'adresse est découpée en rue, code postal, ville et pays ; elle n'est reprise
 * que si la fiche n'a encore aucune partie d'adresse saisie, pour ne pas
 * mélanger deux adresses.
 */
function graphin_ar_legacy_identity( $values ) {
    $o = get_option( 'graphin_ar_options', array() );
    if ( ! is_array( $o ) ) return $values;

    foreach ( array( 'org_name' => 'org_name', 'org_logo' => 'logo', 'org_phone' => 'phone' ) as $opt => $field ) {
        if ( ! empty( $o[ $opt ] ) ) $values[ $field ] = $o[ $opt ];
    }
    $manual = Graphin_Identity::manual();
    if ( ! empty( $o['org_address'] ) && empty( $manual['street'] ) && empty( $manual['postal_code'] ) && empty( $manual['city'] ) ) {
        $values = array_merge( $values, Graphin_Identity::split_address( $o['org_address'] ) );
    }
    return $values;
}

// Signaux de contenu (V0.2.22) : le but est d'être cité, l'entraînement est autorisé.
define( 'GRAPHIN_AR_CONTENT_SIGNAL', 'search=yes, ai-input=yes, ai-train=yes' );

/**
 * Registre unique des robots (V0.2.23) : nom => [ opérateur, source d'IP, robots.txt, User-Agent ].
 *
 * - source d'IP : clé de Graphin_AR_Bot_Log::sources(), ou null si l'opérateur
 *   ne publie pas de plages.
 * - robots.txt : true si le robot reçoit son groupe Allow dans le bloc du plugin.
 * - User-Agent : false pour les jetons robots.txt seuls (Google-Extended,
 *   Applebot-Extended), qu'aucune requête ne porte : le journal les ignore.
 */
function graphin_ar_bot_registry() {
    return array(
        'GPTBot'             => array( 'OpenAI', 'openai-gptbot', true, true ),       // entraînement
        'ChatGPT-User'       => array( 'OpenAI', 'openai-user', true, true ),         // requête utilisateur
        'OAI-SearchBot'      => array( 'OpenAI', 'openai-search', true, true ),       // recherche
        'ClaudeBot'          => array( 'Anthropic', 'anthropic', true, true ),        // entraînement
        'Claude-User'        => array( 'Anthropic', 'anthropic', true, true ),        // requête utilisateur
        'Claude-SearchBot'   => array( 'Anthropic', 'anthropic', true, true ),        // recherche
        'PerplexityBot'      => array( 'Perplexity', 'perplexity-bot', true, true ),  // recherche
        'Perplexity-User'    => array( 'Perplexity', 'perplexity-user', true, true ), // requête utilisateur
        'Google-Extended'    => array( 'Google', null, true, false ),                 // IA générative (jeton)
        'GoogleOther'        => array( 'Google', 'google', true, true ),              // usages divers
        'Applebot'           => array( 'Apple', null, true, true ),
        'Applebot-Extended'  => array( 'Apple', null, true, false ),                  // IA (jeton)
        'CCBot'              => array( 'Common Crawl', null, true, true ),
        'cohere-ai'          => array( 'Cohere', null, true, true ),
        'Bytespider'         => array( 'ByteDance', null, true, true ),
        'Diffbot'            => array( 'Diffbot', null, true, true ),
        'Amazonbot'          => array( 'Amazon', null, true, true ),
        'meta-externalagent' => array( 'Meta', null, true, true ),
        // Moteurs : suivis par le journal, pas de groupe dans le bloc robots.txt
        'Googlebot'          => array( 'Google', 'google', false, true ),
        'bingbot'            => array( 'Microsoft', 'bing', false, true ),
    );
}

/**
 * Crawlers IA autorisés explicitement dans robots.txt (bloc physique et
 * robots virtuel), tirés du registre.
 */
function graphin_ar_ai_bots() {
    return array_keys( array_filter( graphin_ar_bot_registry(), function( $b ) { return $b[2]; } ) );
}

/**
 * Bootstrap minimal : on charge les classes coeur,
 * puis chaque module se charge tout seul si activé dans les options.
 */
function graphin_ar_bootstrap() {

    // Coeur
    require_once GRAPHIN_AR_PATH . 'includes/class-content-cleaner.php';
    require_once GRAPHIN_AR_PATH . 'includes/class-semantic-extractor.php';
    require_once GRAPHIN_AR_PATH . 'includes/class-cache-manager.php';
    require_once GRAPHIN_AR_PATH . 'includes/class-rest-controller.php';
    require_once GRAPHIN_AR_PATH . 'includes/class-static-mirror.php';
    require_once GRAPHIN_AR_PATH . 'includes/class-bot-log.php';

    // Modules
    require_once GRAPHIN_AR_PATH . 'modules/module-agent-dom.php';
    require_once GRAPHIN_AR_PATH . 'modules/module-markdown.php';
    require_once GRAPHIN_AR_PATH . 'modules/module-llms-txt.php';
    require_once GRAPHIN_AR_PATH . 'modules/module-schema.php';
    require_once GRAPHIN_AR_PATH . 'modules/module-mcp.php';
    require_once GRAPHIN_AR_PATH . 'modules/module-robots.php';
    require_once GRAPHIN_AR_PATH . 'modules/module-wellknown.php';
    require_once GRAPHIN_AR_PATH . 'modules/module-webmcp.php';
    require_once GRAPHIN_AR_PATH . 'modules/module-auth-discovery.php';
    require_once GRAPHIN_AR_PATH . 'modules/module-agent-discovery.php';

    // Admin
    if ( is_admin() ) {
        require_once GRAPHIN_AR_PATH . 'admin/settings-page.php';
        require_once GRAPHIN_AR_PATH . 'admin/bots-page.php';
    }

    // Cache : invalidation à chaque save_post
    add_action( 'save_post', array( 'Graphin_AR_Cache_Manager', 'invalidate_post' ), 10, 1 );
    add_action( 'deleted_post', array( 'Graphin_AR_Cache_Manager', 'invalidate_post' ), 10, 1 );

    // Init des modules selon options
    $opts = graphin_ar_get_options();

    if ( ! empty( $opts['enable_agent_dom'] ) )  Graphin_AR_Module_Agent_DOM::init();
    if ( ! empty( $opts['enable_markdown'] ) )   Graphin_AR_Module_Markdown::init();
    if ( ! empty( $opts['enable_llms_txt'] ) )   Graphin_AR_Module_LLMS_Txt::init();
    if ( ! empty( $opts['enable_schema'] ) )     Graphin_AR_Module_Schema::init();
    if ( ! empty( $opts['enable_mcp'] ) )        Graphin_AR_Module_MCP::init();
    if ( ! empty( $opts['enable_robots'] ) )     Graphin_AR_Module_Robots::init();
    if ( ! empty( $opts['enable_wellknown'] ) )  Graphin_AR_Module_WellKnown::init();
    if ( ! empty( $opts['enable_webmcp'] ) )     Graphin_AR_Module_WebMCP::init();
    // Auth Discovery est toujours actif (pas de toggle — ces endpoints sont attendus par défaut)
    Graphin_AR_Module_Auth_Discovery::init();
    Graphin_AR_Module_Agent_Discovery::init();
    // Manifestes .well-known en fichiers statiques (après les modules : il lit leurs builders)
    Graphin_AR_Static_Mirror::init();
    // Journal des robots IA (V0.2.23) : toujours actif, coût nul pour un humain
    Graphin_AR_Bot_Log::init();
}
add_action( 'plugins_loaded', 'graphin_ar_bootstrap' );

/**
 * Options par défaut (activées) — récupération via une fonction helper unique.
 */
function graphin_ar_get_options() {
    $defaults = array(
        'enable_agent_dom' => 1,
        'enable_markdown'  => 1,
        'enable_llms_txt'  => 1,
        'enable_schema'    => 1,
        'enable_mcp'       => 1,
        'enable_robots'    => 1,
        'enable_wellknown' => 1,
        'enable_webmcp'    => 1,
        // Anti-conflit Yoast / Rank Math
        'schema_complement_mode' => 1,
        // LocalBusiness sur l'accueil (V0.2.26)
        'local_business'   => 0,
        // Limites
        'llms_max_items'   => 50,
        'daily_quota'      => 5000,
        // Token MCP (V1.1 : on stocke le hash, pas le clair)
        'mcp_token_hash'   => '',
        'mcp_token_hint'   => '', // 4 derniers caractères, pour rappel admin
        // V1.1 : sécurité
        'trust_proxy'      => 0,  // À activer si Cloudflare ou load balancer
        'enable_log'       => 0,  // Log opt-in
    );
    $stored = get_option( 'graphin_ar_options', array() );
    return wp_parse_args( $stored, $defaults );
}

/**
 * Case LocalBusiness (V0.2.26) : jusqu'en 0.2.24, le LocalBusiness partait dès
 * qu'une adresse était saisie dans Agent-Ready. La case prend cette valeur une
 * fois, à la mise à jour. Les anciens champs org_* restent en base pour un
 * retour à la 0.2.24.
 */
function graphin_ar_migrate_local_business() {
    $o = get_option( 'graphin_ar_options', array() );
    if ( is_array( $o ) && ! isset( $o['local_business'] ) ) {
        $o['local_business'] = empty( $o['org_address'] ) ? 0 : 1;
        update_option( 'graphin_ar_options', $o );
    }
}

/**
 * Activation : la version est effacée, la requête suivante fait tout le
 * travail de mise à jour ci-dessous (.htaccess, clés, robots.txt, flush).
 * L'activation tourne après init : un add_action( 'init' ) posé ici ne
 * serait jamais appelé (V0.2.23).
 */
register_activation_hook( __FILE__, function() {
    add_option( 'graphin_ar_options', array(), '', false );
    delete_option( 'graphin_ar_version' );
} );

register_deactivation_hook( __FILE__, function() {
    graphin_ar_remove_htaccess();
    graphin_ar_remove_robots_txt();
    // Supprimer le fichier physique auth.md créé par le module
    Graphin_AR_Module_Auth_Discovery::delete_auth_md_file();
    // Supprimer les manifestes statiques de /.well-known/
    Graphin_AR_Static_Mirror::remove();
    Graphin_AR_Bot_Log::unschedule();
    flush_rewrite_rules();
} );

/**
 * Mise à jour : la version n'est notée qu'après flush_rewrite_rules() (V0.2.23).
 * Une requête qui plante avant laisse la version ancienne : le travail est
 * refait, au plus une fois par minute grâce au verrou. La fin passe sur
 * wp_loaded : avant ce hook, WordPress reporte le flush à wp_loaded, et la
 * version aurait été notée avant le vrai flush.
 */
add_action( 'plugins_loaded', function() {
    if ( get_option( 'graphin_ar_version', '0' ) === GRAPHIN_AR_VERSION ) return;
    // Avant le verrou : aucune requête de la période de mise à jour ne voit les réglages sans la case.
    graphin_ar_migrate_local_business();
    if ( get_transient( 'graphin_ar_upgrading' ) ) return;
    set_transient( 'graphin_ar_upgrading', 1, MINUTE_IN_SECONDS );
    // Nouvelle version détectée → vider OPcache pour recompiler les modules
    if ( function_exists( 'opcache_reset' ) ) {
        @opcache_reset();
    }
    graphin_ar_insert_htaccess();
    graphin_ar_generate_signing_keys();
    add_action( 'wp_loaded', function() {
        // robots.txt après init : get_sitemap_url() a besoin de $wp_rewrite (V0.2.20)
        graphin_ar_insert_robots_txt();
        flush_rewrite_rules();
        update_option( 'graphin_ar_version', GRAPHIN_AR_VERSION );
        delete_transient( 'graphin_ar_upgrading' );
    } );
}, 1 );

/**
 * Réinsère le bloc Link du .htaccess s'il a disparu (V0.2.16).
 *
 * Sur un site client, l'accueil servi par le cache n'envoyait
 * aucun en-tête Link agent (le bloc était absent ou jamais écrit). Le contrôle
 * est fait en admin seulement, donc sans coût pour les visiteurs.
 */
add_action( 'admin_init', function() {
    graphin_ar_load_file_api();
    $htaccess = get_home_path() . '.htaccess';
    if ( ! file_exists( $htaccess ) ) return;
    $content = @file_get_contents( $htaccess );
    if ( false === $content || false === strpos( $content, '# BEGIN Graph\'in Agent-Ready' ) ) {
        graphin_ar_insert_htaccess();
    }
} );

/**
 * Charge insert_with_markers() (misc.php) et get_home_path() (file.php),
 * absents d'une visite et de plugins_loaded (V0.2.23). Sans file.php, la
 * mise à jour partait en erreur fatale avant le flush des règles.
 */
function graphin_ar_load_file_api() {
    if ( ! function_exists( 'insert_with_markers' ) ) {
        require_once ABSPATH . 'wp-admin/includes/misc.php';
    }
    if ( ! function_exists( 'get_home_path' ) ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }
}

/**
 * Insère le bloc Link headers dans le .htaccess via l'API WordPress.
 *
 * Utilise insert_with_markers() qui gère proprement les mises à jour
 * répétées sans jamais dupliquer le bloc. Complètement réversible.
 *
 * Les headers sont émis au niveau Apache (mod_headers), ce qui permet
 * de traverser les CDN/proxies (Cloudflare, 10Web) qui filtrent les
 * headers PHP — sans aucune intervention manuelle de l'utilisateur.
 */
function graphin_ar_insert_htaccess() {
    graphin_ar_load_file_api();

    $htaccess = get_home_path() . '.htaccess';
    if ( ! file_exists( $htaccess ) ) return;

    $mcp_path = '/wp-json/' . GRAPHIN_AR_REST_NS . '/mcp/manifest';

    // Apache uniquement (OVH cluster023)
    $ifmodule_open  = '<IfModule mod_headers.c>';
    $ifmodule_close = '</IfModule>';

    // V0.2.8 : pas de RewriteRule auth.md ici — auth.md est un fichier physique
    // généré par Graphin_AR_Module_Auth_Discovery::ensure_auth_md_file()
    // Seuls les Link headers sont injectés via mod_headers
    $lines = array(
        $ifmodule_open,
        '  Header always add Link "</.well-known/api-catalog>; rel=api-catalog"',
        '  Header always add Link "</.well-known/mcp/server-card.json>; rel=mcp-server"',
        '  Header always add Link "</.well-known/agent-skills/index.json>; rel=agent-skills"',
        '  Header always add Link "<' . $mcp_path . '>; rel=service-doc"',
        '  Header always add Link "</llms.txt>; rel=llms"',
        '  Header always add Link "</.well-known/openid-configuration>; rel=openid-configuration"',
        '  Header always add Link "</.well-known/oauth-protected-resource>; rel=oauth-protected-resource"',
        '  Header always add Link "</.well-known/oauth-authorization-server>; rel=authorization-server"',
        $ifmodule_close,
    );

    // insert_with_markers : API WordPress native, fiable, jamais de corruption.
    // Le placement après # BEGIN WordPress n'est pas un problème : les Link
    // headers mod_headers s'appliquent globalement quel que soit l'ordre.
    insert_with_markers( $htaccess, 'Graph\'in Agent-Ready', $lines );
}

/**
 * Supprime proprement le bloc Graph'in du .htaccess à la désactivation.
 */
function graphin_ar_remove_htaccess() {
    graphin_ar_load_file_api();
    $htaccess = get_home_path() . '.htaccess';
    if ( ! file_exists( $htaccess ) ) return;
    insert_with_markers( $htaccess, 'Graph\'in Agent-Ready', array() );
}

/**
 * Insère ou met à jour le bloc Graph'in dans robots.txt.
 *
 * Utilise insert_with_markers() comme pour le .htaccess. Le fichier robots.txt
 * est créé s'il n'existe pas. Le bloc est inséré après les règles WordPress/Yoast
 * existantes, sans rien supprimer.
 *
 * Contient :
 *  - Content-Signal (IETF / Directive UE 2019/790)
 *  - Allow explicite pour les crawlers IA de graphin_ar_ai_bots()
 *  - Sitemap natif WordPress quand il est actif
 *
 * V0.2.22 : plus de lignes Sitemap vers llms.txt et llms-full.txt (Sitemap
 * attend du XML). llms.txt reste annoncé par l'en-tête Link du .htaccess.
 * Avant l'écriture du bloc, le groupe User-agent: * est réparé
 * (graphin_ar_repair_star_group).
 */
function graphin_ar_insert_robots_txt() {
    graphin_ar_load_file_api();

    $robots = get_home_path() . 'robots.txt';

    // Si le fichier n'existe pas, on le crée avec le contenu de base WordPress
    if ( ! file_exists( $robots ) ) {
        file_put_contents( $robots, graphin_ar_default_robots() );
    }

    // Réparation du groupe User-agent: * hors bloc, avant toute écriture (V0.2.22).
    graphin_ar_repair_star_group( $robots );

    // Commentaire légal Content-Signal (format officiel Cloudflare/IETF)
    $legal_notice = array(
        '# As a condition of accessing this website, you agree to abide by the',
        '# following content signals:',
        '# (a) content-signal = yes : collection autorisee pour cet usage',
        '# (b) content-signal = no : collection non autorisee pour cet usage',
        '# search: indexation et resultats de recherche',
        '# ai-input: utilisation en temps reel par des modeles IA (RAG, grounding)',
        '# ai-train: entrainement ou fine-tuning de modeles IA',
        '# Les trois usages sont autorises : ce site veut etre indexe et cite par les IA.',
        '# Ces signaux n\'expriment aucune reservation de droits au titre de',
        '# l\'article 4 de la directive UE 2019/790.',
        '',
    );
    $legal_notice = array_merge( $legal_notice, graphin_ar_robots_block_lines() );

    // Sitemap natif WordPress (V0.2.19), absent si un plugin SEO le remplace.
    $sitemap = ( function_exists( 'get_sitemap_url' ) && isset( $GLOBALS['wp_rewrite'] ) ) ? get_sitemap_url( 'index' ) : false;
    if ( $sitemap ) {
        array_push( $legal_notice, '', '# Sitemap du site', 'Sitemap: ' . $sitemap );
    }

    insert_with_markers( $robots, 'Graph\'in Agent-Ready', $legal_notice );

    if ( $sitemap ) {
        graphin_ar_remove_dead_sitemaps( $robots );
    }
}

/**
 * Retire du robots.txt les lignes Sitemap du site qui finissent en 404 (V0.2.19).
 *
 * Cas visé : un ancien sitemap Yoast (page-sitemap.xml, post-sitemap.xml) resté
 * dans le fichier après un changement de plugin SEO. Seules les lignes situées
 * hors du bloc du plugin, sur le même domaine, et dont la réponse finale est 404
 * ou 410 sont retirées. Un doute (timeout, erreur réseau) laisse la ligne en place.
 * Une copie robots.txt.graphin-bak est faite avant toute modification.
 */
function graphin_ar_remove_dead_sitemaps( $robots ) {
    $content = @file_get_contents( $robots );
    if ( false === $content ) return;

    $host    = wp_parse_url( home_url(), PHP_URL_HOST );
    $inside  = false;
    $kept    = array();
    $removed = 0;

    foreach ( preg_split( '/\R/', $content ) as $line ) {
        if ( false !== strpos( $line, '# BEGIN Graph\'in Agent-Ready' ) ) $inside = true;
        $dead = false;

        if ( ! $inside && preg_match( '/^\s*Sitemap:\s*(\S+)\s*$/i', $line, $m )
             && wp_parse_url( $m[1], PHP_URL_HOST ) === $host ) {
            $response = wp_remote_head( $m[1], array( 'timeout' => 8, 'redirection' => 5 ) );
            $dead     = ! is_wp_error( $response )
                        && in_array( (int) wp_remote_retrieve_response_code( $response ), array( 404, 410 ), true );
        }

        if ( false !== strpos( $line, '# END Graph\'in Agent-Ready' ) ) $inside = false;

        if ( $dead ) {
            $removed++;
        } else {
            $kept[] = $line;
        }
    }

    if ( ! $removed ) return;

    // Évite les lignes vides en double laissées par les retraits.
    $new = preg_replace( '/\n{3,}/', "\n\n", implode( "\n", $kept ) );
    graphin_ar_write_robots_with_backup( $robots, $new );
}

/**
 * Lignes communes du bloc robots IA : Content-Signal puis un groupe Allow par
 * robot de graphin_ar_ai_bots(). Servent au fichier physique et au robots virtuel.
 */
function graphin_ar_robots_block_lines() {
    $lines = array( 'Content-Signal: ' . GRAPHIN_AR_CONTENT_SIGNAL, '', '# Crawlers IA legitimes' );
    foreach ( graphin_ar_ai_bots() as $bot ) {
        $lines[] = 'User-agent: ' . $bot;
        $lines[] = 'Allow: /';
        $lines[] = '';
    }
    array_pop( $lines ); // pas de ligne vide finale
    return $lines;
}

/**
 * Réécrit robots.txt hors bloc après une copie robots.txt.graphin-bak.
 * Règle unique : pas de copie, pas d'écriture.
 *
 * @return bool true si le fichier a été réécrit.
 */
function graphin_ar_write_robots_with_backup( $robots, $new ) {
    $backup = $robots . '.graphin-bak';
    if ( ! file_exists( $backup ) && ! @copy( $robots, $backup ) ) return false;
    return false !== @file_put_contents( $robots, $new );
}

/**
 * Retire du groupe User-agent: * les Disallow de /wp-content et /wp-includes (V0.2.22).
 *
 * Sur graph-in.fr, ces deux lignes (hors bloc du plugin) empêchaient Googlebot,
 * qui n'a pas de groupe propre, de lire images, CSS et JS. Seules ces lignes
 * sont retirées, avec ou sans slash final, et seulement dans un groupe qui
 * contient User-agent: *. Le bloc du plugin et toutes les autres lignes restent
 * tels quels. Fonction pure (sans WordPress) pour pouvoir la tester seule.
 *
 * @return array [ nouveau contenu, lignes retirées ]
 */
function graphin_ar_strip_star_wp_dirs( $content ) {
    $eol        = ( false !== strpos( $content, "\r\n" ) ) ? "\r\n" : "\n";
    $kept       = array();
    $removed    = array();
    $inside     = false; // dans le bloc du plugin
    $star       = false; // le groupe courant contient User-agent: *
    $in_ua      = false; // on lit encore les lignes User-agent du groupe
    $drop_blank = false; // ligne vide à retirer après un retrait

    foreach ( preg_split( '/\r\n|\n|\r/', $content ) as $line ) {
        if ( false !== strpos( $line, '# BEGIN Graph\'in Agent-Ready' ) ) $inside = true;
        if ( $inside ) {
            if ( false !== strpos( $line, '# END Graph\'in Agent-Ready' ) ) $inside = false;
            $kept[] = $line;
            continue;
        }

        $rule = trim( preg_replace( '/#.*/', '', $line ) );

        if ( '' === $rule ) {
            $skip       = $drop_blank && '' === trim( $line );
            $drop_blank = false;
            if ( ! $skip ) $kept[] = $line;
            continue;
        }
        $drop_blank = false;

        if ( preg_match( '/^user-agent\s*:\s*(.*)$/i', $rule, $m ) ) {
            if ( ! $in_ua ) {
                $star  = false;
                $in_ua = true;
            }
            if ( '*' === trim( $m[1] ) ) $star = true;
            $kept[] = $line;
            continue;
        }
        $in_ua = false;

        if ( $star && preg_match( '#^disallow\s*:\s*/wp-(content|includes)/?$#i', $rule ) ) {
            $removed[]  = trim( $line );
            $prev       = end( $kept );
            $drop_blank = ( false === $prev || '' === trim( $prev ) );
            continue;
        }

        $kept[] = $line;
    }

    return array( implode( $eol, $kept ), $removed );
}

/**
 * Applique graphin_ar_strip_star_wp_dirs() au robots.txt physique (V0.2.22).
 *
 * Copie robots.txt.graphin-bak avant la modification (si elle n'existe pas déjà) ;
 * sans copie, rien n'est modifié. Les lignes retirées sont journalisées dans
 * l'option graphin_ar_robots_repair et signalées une fois en admin (transient).
 */
function graphin_ar_repair_star_group( $robots ) {
    $content = @file_get_contents( $robots );
    if ( false === $content ) return;

    list( $new, $removed ) = graphin_ar_strip_star_wp_dirs( $content );
    if ( ! $removed ) return;

    if ( ! graphin_ar_write_robots_with_backup( $robots, $new ) ) return;

    $log = array( 'date' => current_time( 'mysql' ), 'removed' => $removed );
    update_option( 'graphin_ar_robots_repair', $log, false ); // journal
    set_transient( 'graphin_ar_robots_repair_notice', $log );  // notice unique
}

/**
 * Notice admin unique après une réparation du robots.txt (V0.2.22).
 */
add_action( 'admin_notices', function() {
    if ( ! current_user_can( 'manage_options' ) ) return;
    $log = get_transient( 'graphin_ar_robots_repair_notice' );
    if ( empty( $log['removed'] ) ) return;
    delete_transient( 'graphin_ar_robots_repair_notice' );

    echo '<div class="notice notice-info is-dismissible"><p><strong>Graph’in Agent-Ready</strong> : '
        . 'robots.txt réparé le ' . esc_html( $log['date'] ) . '. Lignes retirées du groupe '
        . '<code>User-agent: *</code>, qui bloquaient images, CSS et JS : <code>'
        . esc_html( implode( ' | ', $log['removed'] ) ) . '</code>. '
        . 'Copie de l’ancien fichier : <code>robots.txt.graphin-bak</code>.</p></div>';

} );

/**
 * Supprime proprement le bloc Graph'in du robots.txt à la désactivation.
 */
function graphin_ar_remove_robots_txt() {
    graphin_ar_load_file_api();
    $robots = get_home_path() . 'robots.txt';
    if ( ! file_exists( $robots ) ) return;
    insert_with_markers( $robots, 'Graph\'in Agent-Ready', array() );
}

/**
 * Génère une paire de clés RSA pour la signature RFC 9421 (Web Bot Auth).
 *
 * La clé privée est stockée en BDD (chiffrée via wp_hash). La clé publique
 * est publiée via le module .well-known/ à l'adresse :
 *   /.well-known/http-message-signatures-directory
 *
 * Cela permet à des bots de vérifier que les requêtes signées proviennent
 * bien de ce site, conformément à RFC 9421 (HTTP Message Signatures).
 *
 * Ne génère de nouvelles clés que si aucune n'existe déjà.
 * Compatible PHP 7.4+ via openssl_pkey_new() standard.
 */
function graphin_ar_generate_signing_keys() {
    // Ne régénère pas si des clés existent déjà
    if ( get_option( 'graphin_ar_jwks_public' ) ) return;

    // Vérifier que l'extension OpenSSL est disponible
    if ( ! function_exists( 'openssl_pkey_new' ) ) return;

    $config = array(
        'digest_alg'       => 'sha256',
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    );

    $key_resource = openssl_pkey_new( $config );
    if ( ! $key_resource ) return;

    // Extraire la clé privée (PEM)
    openssl_pkey_export( $key_resource, $private_key_pem );

    // Extraire la clé publique
    $key_details = openssl_pkey_get_details( $key_resource );
    if ( ! $key_details ) return;

    // Construire le JWKS (JSON Web Key Set) avec la clé publique
    // Format RSA public key → JWK
    $n = rtrim( strtr( base64_encode( $key_details['rsa']['n'] ), '+/', '-_' ), '=' );
    $e = rtrim( strtr( base64_encode( $key_details['rsa']['e'] ), '+/', '-_' ), '=' );

    $jwks = array(
        'keys' => array(
            array(
                'kty' => 'RSA',
                'use' => 'sig',
                'alg' => 'RS256',
                'kid' => 'graphin-ar-' . substr( md5( $n ), 0, 8 ),
                'n'   => $n,
                'e'   => $e,
            ),
        ),
    );

    // Stocker la clé publique (JWKS JSON) — publique, pas besoin de chiffrement
    update_option( 'graphin_ar_jwks_public', wp_json_encode( $jwks ), false );

    // Stocker la clé privée (PEM) chiffrée en AES-256-GCM.
    // La clé de chiffrement est dérivée des sels WordPress (wp-config.php),
    // qui ne sont PAS en base de données → si la BDD fuit seule, la clé privée
    // reste illisible sans l'accès au système de fichiers (wp-config.php).
    $encrypted = graphin_ar_encrypt_secret( $private_key_pem );
    if ( $encrypted !== false ) {
        update_option( 'graphin_ar_private_key', $encrypted, false );
    }
}

/**
 * Chiffre un secret en AES-256-GCM avec une clé dérivée des sels WordPress.
 *
 * Le matériel de clé provient de AUTH_KEY + SECURE_AUTH_KEY (définis dans
 * wp-config.php, hors base de données). Retourne une chaîne base64 contenant
 * IV + tag + ciphertext, ou false si OpenSSL n'est pas disponible.
 */
function graphin_ar_encrypt_secret( $plaintext ) {
    if ( ! function_exists( 'openssl_encrypt' ) ) return false;

    $key = hash( 'sha256', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ), true );
    $iv  = openssl_random_pseudo_bytes( 12 ); // 96 bits pour GCM
    $tag = '';

    $ciphertext = openssl_encrypt(
        $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag
    );
    if ( $ciphertext === false ) return false;

    // Format : base64( iv (12) + tag (16) + ciphertext )
    return base64_encode( $iv . $tag . $ciphertext );
}

/**
 * Déchiffre un secret chiffré par graphin_ar_encrypt_secret().
 * Retourne le plaintext, ou false en cas d'échec.
 */
function graphin_ar_decrypt_secret( $encoded ) {
    if ( ! function_exists( 'openssl_decrypt' ) ) return false;

    $raw = base64_decode( $encoded, true );
    if ( $raw === false || strlen( $raw ) < 28 ) return false;

    $key        = hash( 'sha256', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ), true );
    $iv         = substr( $raw, 0, 12 );
    $tag        = substr( $raw, 12, 16 );
    $ciphertext = substr( $raw, 28 );

    return openssl_decrypt(
        $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag
    );
}

