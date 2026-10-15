<?php
/**
 * Page d'admin du plugin — V1.1
 *
 * Améliorations sécurité :
 *   - Token MCP : hashé en SHA-256 à la sauvegarde, jamais affiché en clair
 *   - Affichage : seulement les 4 derniers caractères (rappel)
 *   - Bouton de génération auto (32 octets random_bytes hex)
 *   - Toggle trust_proxy (Cloudflare / LB)
 *   - Toggle activation log
 *   - Lien "voir les logs" si activé
 */
class Graphin_AR_Admin {

    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
        add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
        add_action( 'admin_init', array( __CLASS__, 'maybe_generate_token' ) );
    }

    public static function menu() {
        add_options_page(
            "Graph'in Agent-Ready",
            "Graph'in Agent-Ready",
            'manage_options',
            'graphin-agent-ready',
            array( __CLASS__, 'render_page' )
        );
    }

    public static function register_settings() {
        register_setting( 'graphin_ar_group', 'graphin_ar_options', array(
            'sanitize_callback' => array( __CLASS__, 'sanitize' ),
        ) );
    }

    /**
     * Génération automatique d'un token MCP.
     * Action déclenchée par un bouton dédié, protégé par nonce.
     */
    public static function maybe_generate_token() {
        if ( ! isset( $_POST['graphin_ar_generate_token'] ) ) return;
        if ( ! current_user_can( 'manage_options' ) ) return;
        check_admin_referer( 'graphin_ar_gen_token', 'graphin_ar_gen_token_nonce' );

        // 32 octets aléatoires → 64 caractères hex
        $token = bin2hex( random_bytes( 32 ) );

        $opts = graphin_ar_get_options();
        $opts['mcp_token_hash'] = hash( 'sha256', $token );
        $opts['mcp_token_hint'] = substr( $token, -4 );
        update_option( 'graphin_ar_options', $opts );

        // Stocker le token en clair dans un transient courte durée pour affichage
        // unique à l'admin (jamais resaisissable ensuite)
        set_transient( 'graphin_ar_token_just_generated', $token, 5 * MINUTE_IN_SECONDS );

        wp_safe_redirect( admin_url( 'options-general.php?page=graphin-agent-ready&token_generated=1' ) );
        exit;
    }

    public static function sanitize( $input ) {
        $existing = get_option( 'graphin_ar_options', array() );

        $clean = array();
        $clean['enable_agent_dom'] = ! empty( $input['enable_agent_dom'] ) ? 1 : 0;
        $clean['enable_markdown']  = ! empty( $input['enable_markdown'] ) ? 1 : 0;
        $clean['enable_llms_txt']  = ! empty( $input['enable_llms_txt'] ) ? 1 : 0;
        $clean['enable_schema']    = ! empty( $input['enable_schema'] ) ? 1 : 0;
        $clean['enable_mcp']       = ! empty( $input['enable_mcp'] ) ? 1 : 0;
        $clean['enable_robots']    = ! empty( $input['enable_robots'] ) ? 1 : 0;
        $clean['enable_wellknown'] = ! empty( $input['enable_wellknown'] ) ? 1 : 0;
        $clean['enable_webmcp']    = ! empty( $input['enable_webmcp'] ) ? 1 : 0;
        $clean['schema_complement_mode'] = ! empty( $input['schema_complement_mode'] ) ? 1 : 0;
        $clean['trust_proxy']      = ! empty( $input['trust_proxy'] ) ? 1 : 0;
        $clean['enable_log']       = ! empty( $input['enable_log'] ) ? 1 : 0;
        $clean['org_name']    = sanitize_text_field( $input['org_name'] ?? '' );
        $clean['org_logo']    = esc_url_raw( $input['org_logo'] ?? '' );
        $clean['org_address'] = sanitize_text_field( $input['org_address'] ?? '' );
        $clean['org_phone']   = sanitize_text_field( $input['org_phone'] ?? '' );
        $clean['llms_max_items'] = max( 5, min( 200, (int) ( $input['llms_max_items'] ?? 50 ) ) );
        $clean['daily_quota']    = max( 100, min( 100000, (int) ( $input['daily_quota'] ?? 5000 ) ) );

        // Token MCP : on conserve l'existant, modifiable uniquement via le bouton "Générer"
        // ou via le champ "saisir un token" dédié (qu'on hash immédiatement)
        $clean['mcp_token_hash'] = $existing['mcp_token_hash'] ?? '';
        $clean['mcp_token_hint'] = $existing['mcp_token_hint'] ?? '';

        if ( ! empty( $input['mcp_token_new'] ) ) {
            $raw = sanitize_text_field( $input['mcp_token_new'] );
            // Refus de tokens triviaux
            if ( strlen( $raw ) >= 16 ) {
                $clean['mcp_token_hash'] = hash( 'sha256', $raw );
                $clean['mcp_token_hint'] = substr( $raw, -4 );
            }
        } elseif ( ! empty( $input['mcp_token_clear'] ) ) {
            $clean['mcp_token_hash'] = '';
            $clean['mcp_token_hint'] = '';
        }

        flush_rewrite_rules();
        return $clean;
    }

    public static function render_page() {
        if ( ! current_user_can( 'manage_options' ) ) return;
        $opts = graphin_ar_get_options();

        // Affichage one-shot du token fraîchement généré
        $just_generated_token = get_transient( 'graphin_ar_token_just_generated' );
        if ( $just_generated_token ) {
            delete_transient( 'graphin_ar_token_just_generated' );
        }

        ?>
        <div class="wrap">
            <h1>Graph'in Agent-Ready</h1>
            <p>Optimise ce site pour les agents IA. Active les modules nécessaires, durcit la sécurité par défaut.</p>

            <?php if ( $just_generated_token ) : ?>
                <div class="notice notice-success">
                    <p><strong>Nouveau token MCP généré :</strong></p>
                    <p><code style="font-size:14px; padding:6px 10px; background:#fff; border:1px solid #ccc;"><?php echo esc_html( $just_generated_token ); ?></code></p>
                    <p><em>Ce token ne sera plus jamais affiché. Copie-le maintenant et stocke-le dans un gestionnaire de mots de passe.
                    Seul son hash est conservé en BDD.</em></p>
                </div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields( 'graphin_ar_group' ); ?>

                <h2 class="title">Modules</h2>
                <table class="form-table" role="presentation">
                    <?php
                    $modules = array(
                        'enable_agent_dom' => array( 'DOM nettoyé pour agents', 'Endpoint <code>/wp-json/graphin/v1/agent/{type}/{slug}</code> + négociation HTTP <code>Accept: application/agent+json</code>.' ),
                        'enable_markdown'  => array( 'Variante Markdown', 'URLs en <code>.md</code> + négociation <code>Accept: text/markdown</code>. Header <code>X-Markdown-Tokens</code>.' ),
                        'enable_llms_txt'  => array( 'Fichiers llms.txt', '<code>/llms.txt</code> et <code>/llms-full.txt</code> servis dynamiquement.' ),
                        'enable_schema'    => array( 'JSON-LD Schema.org', 'Organization, Article, FAQPage, Product, LocalBusiness selon contexte.' ),
                        'enable_mcp'       => array( 'Endpoint MCP / WebMCP', 'Manifeste à <code>/wp-json/graphin/v1/mcp/manifest</code>. Outils lecture + recherche.' ),
                        'enable_robots'    => array( 'robots.txt étendu', 'Allow explicites pour GPTBot, ClaudeBot, PerplexityBot, etc.' ),
                        'enable_wellknown' => array( '.well-known/ pour découverte agents', 'Génère <code>/.well-known/api-catalog</code>, <code>/.well-known/mcp.json</code>, <code>/.well-known/agents.json</code> + en-têtes HTTP <code>Link</code>. Critères Cloudflare : "Catalogue d\'API", "Carte serveur MCP", "Index des compétences agents", "En-têtes de liens".' ),
                        'enable_webmcp'    => array( 'WebMCP (W3C navigator.modelContext)', 'Injecte un script JS qui enregistre 4 outils en lecture seule (search, get, list, contact) auprès des agents qui pilotent le navigateur (Chrome 146+, Edge à venir). Critère Cloudflare : "WebMCP". Spec en draft, peut évoluer.' ),
                    );
                    foreach ( $modules as $key => $info ) :
                        list( $label, $desc ) = $info;
                        ?>
                        <tr>
                            <th scope="row"><?php echo esc_html( $label ); ?></th>
                            <td>
                                <label>
                                    <input type="checkbox" name="graphin_ar_options[<?php echo esc_attr( $key ); ?>]"
                                           value="1" <?php checked( ! empty( $opts[ $key ] ) ); ?> />
                                    Activé
                                </label>
                                <p class="description"><?php echo $desc; ?></p>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>

                <h2 class="title">Sécurité</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th>Faire confiance aux proxies</th>
                        <td>
                            <label>
                                <input type="checkbox" name="graphin_ar_options[trust_proxy]"
                                       value="1" <?php checked( ! empty( $opts['trust_proxy'] ) ); ?> />
                                Le site est derrière Cloudflare, un load balancer ou un reverse proxy
                            </label>
                            <p class="description">
                                Si activé, l'IP cliente est lue depuis <code>CF-Connecting-IP</code> ou <code>X-Forwarded-For</code>.
                                <strong>À n'activer que si le site est réellement derrière un proxy de confiance</strong> —
                                sinon un attaquant peut spoofer son IP pour bypasser le rate-limit.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th>Quota journalier / IP</th>
                        <td>
                            <input type="number" name="graphin_ar_options[daily_quota]"
                                   value="<?php echo esc_attr( $opts['daily_quota'] ); ?>" min="100" max="100000" />
                            <p class="description">Au-delà de cette limite quotidienne par IP, retour HTTP 429. Anti-scraping massif.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Activer les logs</th>
                        <td>
                            <label>
                                <input type="checkbox" name="graphin_ar_options[enable_log]"
                                       value="1" <?php checked( ! empty( $opts['enable_log'] ) ); ?> />
                                Logger les événements (rate-limit, quota dépassé, token invalide)
                            </label>
                            <p class="description">
                                Stockage en table custom <code>wp_graphin_ar_log</code>, rotation automatique à 10 000 entrées.
                                Utile pour détecter une attaque ou un bot abusif.
                            </p>
                        </td>
                    </tr>
                </table>

                <h2 class="title">MCP — Authentification</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th>Token actuel</th>
                        <td>
                            <?php if ( ! empty( $opts['mcp_token_hash'] ) ) : ?>
                                <code>•••••••••••••<?php echo esc_html( $opts['mcp_token_hint'] ); ?></code>
                                (hash SHA-256 stocké en BDD, valeur en clair non récupérable)
                            <?php else : ?>
                                <em>Aucun token configuré — endpoint MCP public (rate-limit + quota appliqués).</em>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="mcp_token_new">Définir un nouveau token (saisi)</label></th>
                        <td>
                            <input type="password" id="mcp_token_new" name="graphin_ar_options[mcp_token_new]"
                                   class="regular-text" autocomplete="new-password" placeholder="(laisser vide pour ne pas changer)" />
                            <p class="description">Minimum 16 caractères. Hashé immédiatement à l'enregistrement.</p>
                        </td>
                    </tr>
                    <?php if ( ! empty( $opts['mcp_token_hash'] ) ) : ?>
                    <tr>
                        <th>Supprimer le token</th>
                        <td>
                            <label>
                                <input type="checkbox" name="graphin_ar_options[mcp_token_clear]" value="1" />
                                Rendre l'endpoint MCP public (rate-limit + quota uniquement)
                            </label>
                        </td>
                    </tr>
                    <?php endif; ?>
                </table>

                <h2 class="title">Schema.org — Métadonnées</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th>Mode complément</th>
                        <td>
                            <label>
                                <input type="checkbox" name="graphin_ar_options[schema_complement_mode]"
                                       value="1" <?php checked( ! empty( $opts['schema_complement_mode'] ) ); ?> />
                                Coexister avec Yoast / Rank Math
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="org_name">Nom de l'organisation</label></th>
                        <td><input type="text" id="org_name" name="graphin_ar_options[org_name]"
                                   class="regular-text" value="<?php echo esc_attr( $opts['org_name'] ); ?>"
                                   placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" /></td>
                    </tr>
                    <tr>
                        <th><label for="org_logo">URL logo</label></th>
                        <td><input type="url" id="org_logo" name="graphin_ar_options[org_logo]"
                                   class="regular-text" value="<?php echo esc_attr( $opts['org_logo'] ); ?>" /></td>
                    </tr>
                    <tr>
                        <th><label for="org_address">Adresse</label></th>
                        <td><input type="text" id="org_address" name="graphin_ar_options[org_address]"
                                   class="regular-text" value="<?php echo esc_attr( $opts['org_address'] ); ?>" /></td>
                    </tr>
                    <tr>
                        <th><label for="org_phone">Téléphone</label></th>
                        <td><input type="text" id="org_phone" name="graphin_ar_options[org_phone]"
                                   class="regular-text" value="<?php echo esc_attr( $opts['org_phone'] ); ?>" /></td>
                    </tr>
                </table>

                <h2 class="title">llms.txt</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th><label for="llms_max_items">Articles max</label></th>
                        <td><input type="number" id="llms_max_items" name="graphin_ar_options[llms_max_items]"
                                   value="<?php echo esc_attr( $opts['llms_max_items'] ); ?>" min="5" max="200" /></td>
                    </tr>
                </table>

                <?php submit_button(); ?>
            </form>

            <hr />

            <h2>Génération automatique de token MCP</h2>
            <form method="post" action="">
                <?php wp_nonce_field( 'graphin_ar_gen_token', 'graphin_ar_gen_token_nonce' ); ?>
                <p>Générer un token aléatoire de 64 caractères (256 bits d'entropie). Le token sera affiché une seule fois.</p>
                <p><button type="submit" name="graphin_ar_generate_token" value="1" class="button button-secondary"
                           onclick="return confirm('Générer un nouveau token ? L\'ancien sera invalidé immédiatement.');">
                    Générer un nouveau token
                </button></p>
            </form>

            <hr />

            <h2>Tester</h2>
            <p>Endpoints disponibles :</p>
            <ul style="list-style: disc; margin-left: 20px;">
                <li><a href="<?php echo esc_url( home_url( '/llms.txt' ) ); ?>" target="_blank"><?php echo esc_html( home_url( '/llms.txt' ) ); ?></a></li>
                <li><a href="<?php echo esc_url( rest_url( GRAPHIN_AR_REST_NS . '/mcp/manifest' ) ); ?>" target="_blank"><?php echo esc_html( rest_url( GRAPHIN_AR_REST_NS . '/mcp/manifest' ) ); ?></a></li>
                <li><a href="<?php echo esc_url( home_url( '/robots.txt' ) ); ?>" target="_blank"><?php echo esc_html( home_url( '/robots.txt' ) ); ?></a></li>
                <li><a href="<?php echo esc_url( home_url( '/.well-known/api-catalog' ) ); ?>" target="_blank"><?php echo esc_html( home_url( '/.well-known/api-catalog' ) ); ?></a> <small>(RFC 9727)</small></li>
                <li><a href="<?php echo esc_url( home_url( '/.well-known/mcp/server-card.json' ) ); ?>" target="_blank"><?php echo esc_html( home_url( '/.well-known/mcp/server-card.json' ) ); ?></a> <small>(SEP-2127, V0.1.4)</small></li>
                <li><a href="<?php echo esc_url( home_url( '/.well-known/agent-skills/index.json' ) ); ?>" target="_blank"><?php echo esc_html( home_url( '/.well-known/agent-skills/index.json' ) ); ?></a> <small>(RFC v0.2.0, V0.1.4)</small></li>
                <li style="opacity: 0.6;"><a href="<?php echo esc_url( home_url( '/.well-known/mcp.json' ) ); ?>" target="_blank"><?php echo esc_html( home_url( '/.well-known/mcp.json' ) ); ?></a> <small>(alias rétrocompat V0.1.3)</small></li>
                <li style="opacity: 0.6;"><a href="<?php echo esc_url( home_url( '/.well-known/agents.json' ) ); ?>" target="_blank"><?php echo esc_html( home_url( '/.well-known/agents.json' ) ); ?></a> <small>(alias rétrocompat V0.1.3)</small></li>
            </ul>

            <?php if ( ! empty( $opts['enable_log'] ) ) : self::render_logs(); endif; ?>
        </div>
        <?php
    }

    /**
     * Affiche les 50 dernières entrées de log.
     */
    private static function render_logs() {
        global $wpdb;
        $table = $wpdb->prefix . 'graphin_ar_log';
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( $exists !== $table ) return;

        $rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id DESC LIMIT 50" );
        ?>
        <hr />
        <h2>Logs (50 dernières entrées)</h2>
        <?php if ( empty( $rows ) ) : ?>
            <p><em>Aucun événement enregistré.</em></p>
        <?php else : ?>
            <table class="widefat striped">
                <thead><tr>
                    <th>Date</th><th>IP</th><th>Événement</th><th>Route</th><th>User-Agent</th>
                </tr></thead>
                <tbody>
                <?php foreach ( $rows as $r ) : ?>
                    <tr>
                        <td><?php echo esc_html( $r->ts ); ?></td>
                        <td><code><?php echo esc_html( $r->ip ); ?></code></td>
                        <td><?php echo esc_html( $r->event ); ?></td>
                        <td><code><?php echo esc_html( $r->route ); ?></code></td>
                        <td style="font-size:11px;"><?php echo esc_html( $r->ua ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif;
    }
}
Graphin_AR_Admin::init();
