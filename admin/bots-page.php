<?php
/**
 * Page admin « Robots vus » (V0.2.23) : Réglages > Robots vus.
 *
 * Lit le même rapport que l'endpoint REST /graphin/v1/bots-seen.
 */
class Graphin_AR_Admin_Bots {

    const SLUG = 'graphin-ar-bots';

    private static $labels = array(
        'verified' => 'vérifié',
        'impostor' => 'imposteur',
        'unknown'  => 'inconnu',
    );

    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
        add_action( 'admin_post_graphin_ar_refresh_ranges', array( __CLASS__, 'refresh' ) );
    }

    public static function menu() {
        add_options_page( 'Robots vus', 'Robots vus', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
    }

    /** Bouton « Relire les plages d'IP » : relecture immédiate. */
    public static function refresh() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Accès refusé.' );
        check_admin_referer( 'graphin_ar_refresh_ranges' );
        Graphin_AR_Bot_Log::refresh_ranges();
        wp_safe_redirect( admin_url( 'options-general.php?page=' . self::SLUG . '&refreshed=1' ) );
        exit;
    }

    /** Date ISO en heure du site, ou tiret. */
    private static function when( $iso ) {
        return $iso ? esc_html( wp_date( 'd/m/Y H:i', strtotime( $iso ) ) ) : '–';
    }

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) return;
        $r = Graphin_AR_Bot_Log::report();
        ?>
        <div class="wrap">
            <h1>Robots vus</h1>
            <p>Visites des robots IA et des moteurs, sur <?php echo (int) $r['window_days']; ?> jours. L’adresse IP est
               comparée aux plages publiées par chaque opérateur : <strong>vérifié</strong> (IP officielle),
               <strong>imposteur</strong> (le User-Agent ment), <strong>inconnu</strong> (pas de liste publiée,
               liste pas encore lue, ou IP masquée par un proxy).</p>
            <p><em><?php echo esc_html( $r['note'] ); ?></em></p>

            <?php if ( isset( $_GET['refreshed'] ) ) : ?>
                <div class="notice notice-success is-dismissible"><p>Plages d’IP relues.</p></div>
            <?php endif; ?>

            <table class="widefat striped">
                <thead><tr>
                    <th>Robot</th><th>Opérateur</th><th>Dernière visite vérifiée</th><th>Dernière visite</th>
                    <th>Vérifiées (30 j)</th><th>Imposteurs (30 j)</th><th>Inconnues (30 j)</th>
                </tr></thead>
                <tbody>
                <?php foreach ( $r['bots'] as $b ) : $t = $b['visits_30d']; ?>
                    <tr>
                        <td><strong><?php echo esc_html( $b['bot'] ); ?></strong>
                            <?php if ( ! $b['ip_check'] ) : ?><br><small>pas de liste d’IP publiée</small><?php endif; ?></td>
                        <td><?php echo esc_html( $b['operator'] ); ?></td>
                        <td><?php echo self::when( $b['last_verified'] ); ?></td>
                        <td><?php echo self::when( $b['last_seen'] ); ?></td>
                        <td><?php echo (int) $t['verified']; ?></td>
                        <td><?php echo $t['impostor'] ? '<strong style="color:#b32d2e">' . (int) $t['impostor'] . '</strong>' : '0'; ?></td>
                        <td><?php echo (int) $t['unknown']; ?></td>
                    </tr>
                    <?php if ( $b['recent'] ) : ?>
                    <tr><td colspan="7" style="padding-top:0">
                        <details><summary><?php echo count( $b['recent'] ); ?> dernières URL</summary>
                            <table class="widefat" style="margin-top:6px">
                                <thead><tr><th>Date</th><th>URL</th><th>IP</th><th>Statut</th><th>Code HTTP</th></tr></thead>
                                <tbody>
                                <?php foreach ( $b['recent'] as $v ) : ?>
                                    <tr>
                                        <td><?php echo self::when( $v['t'] ); ?></td>
                                        <td><code><?php echo esc_html( $v['url'] ); ?></code></td>
                                        <td><code><?php echo esc_html( $v['ip'] ); ?></code></td>
                                        <td><?php echo esc_html( self::$labels[ $v['status'] ] ?? $v['status'] ); ?></td>
                                        <td><?php echo (int) $v['code']; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </details>
                    </td></tr>
                    <?php endif; ?>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h2>Plages d’IP officielles</h2>
            <p>Relues chaque jour à la source. Une relecture ratée garde la dernière copie valable.
               <?php if ( ! $r['trust_proxy'] ) : ?>Si le site est derrière un CDN (Cloudflare…), activez « trust proxy »
               dans les réglages du plugin, sinon les visites passées par le CDN restent en « inconnu ».<?php endif; ?></p>
            <table class="widefat striped">
                <thead><tr><th>Source</th><th>Préfixes</th><th>Lue le</th><th>Erreur</th></tr></thead>
                <tbody>
                <?php foreach ( $r['sources'] as $s ) : ?>
                    <tr>
                        <td><code><?php echo esc_html( $s['url'] ); ?></code></td>
                        <td><?php echo (int) $s['prefixes']; ?></td>
                        <td><?php echo self::when( $s['fetched'] ); ?></td>
                        <td><?php echo $s['error'] ? esc_html( $s['error'] ) : '–'; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px">
                <input type="hidden" name="action" value="graphin_ar_refresh_ranges">
                <?php wp_nonce_field( 'graphin_ar_refresh_ranges' ); ?>
                <?php submit_button( 'Relire les plages d’IP maintenant', 'secondary', 'submit', false ); ?>
            </form>

            <h2>Lecture par la console</h2>
            <p><code>GET <?php echo esc_html( rest_url( GRAPHIN_AR_REST_NS . '/bots-seen' ) ); ?></code> avec l’en-tête
               <code>Authorization: Bearer &lt;token MCP&gt;</code>. Sans token réglé sur le site, la route répond 401.</p>
        </div>
        <?php
    }
}
Graphin_AR_Admin_Bots::init();
