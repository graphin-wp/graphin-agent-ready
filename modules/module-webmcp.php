<?php
/**
 * Module WebMCP — V0.1.5
 *
 * Injecte un script JavaScript qui s'enregistre via l'API W3C
 * navigator.modelContext.registerTool() — voir spec :
 *
 *   https://webmachinelearning.github.io/webmcp/
 *
 * IMPORTANT : la spec a évolué le 5 mars 2026. Les méthodes
 * provideContext() et clearContext() ont été retirées. Seule
 * registerTool() reste officielle. Notre implémentation utilise
 * uniquement registerTool() pour rester future-proof.
 *
 * Le script :
 *  - détecte 'modelContext' in navigator (Chrome 146+ aujourd'hui)
 *  - enregistre 4 outils en lecture seule (search, get, list, contact)
 *  - fait des fetch() vers les endpoints REST déjà exposés par mon plugin
 *  - dégrade gracieusement si l'API n'existe pas (aucune erreur console)
 *
 * Sécurité : aucun token n'est embarqué dans le JS public. Les fetch
 * sont anonymes et passent par le rate-limit IP du module REST.
 */
class Graphin_AR_Module_WebMCP {

    public static function init() {
        add_action( 'wp_head', array( __CLASS__, 'inject_script' ), 50 );
    }

    public static function inject_script() {
        if ( is_admin() || is_feed() || is_robots() ) return;

        // Le script tient en quelques Ko ; minified par 10Web automatiquement
        $rest_call_url = esc_url_raw( rest_url( GRAPHIN_AR_REST_NS . '/mcp/call' ) );
        $rest_agent_url = esc_url_raw( rest_url( GRAPHIN_AR_REST_NS . '/agent' ) );
        $site_name      = wp_strip_all_tags( get_bloginfo( 'name' ) );

        // Récupération des coordonnées si configurées dans l'admin
        $opts = graphin_ar_get_options();
        $contact = array(
            'name'    => ! empty( $opts['org_name'] ) ? $opts['org_name'] : $site_name,
            'phone'   => isset( $opts['org_phone'] ) ? $opts['org_phone'] : '',
            'address' => isset( $opts['org_address'] ) ? $opts['org_address'] : '',
            'url'     => home_url( '/' ),
        );
        $contact_json = wp_json_encode( $contact, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

        ?>
<!-- Graph'in Agent-Ready : WebMCP (W3C draft) -->
<script data-no-defer="1" data-no-optimize="1">
(function(){
    if (!('modelContext' in navigator)) return;
    if (typeof navigator.modelContext.registerTool !== 'function') return;

    var REST_CALL  = <?php echo wp_json_encode( $rest_call_url ); ?>;
    var REST_AGENT = <?php echo wp_json_encode( $rest_agent_url ); ?>;
    var CONTACT    = <?php echo $contact_json; ?>;

    function callMCPTool(toolName, args) {
        return fetch(REST_CALL, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ tool: toolName, arguments: args || {} })
        }).then(function(r){ return r.json(); });
    }

    // Tool 1 : search_content
    try {
        navigator.modelContext.registerTool({
            name: 'search_content',
            description: 'Search articles, pages and content of this website by keyword. Returns a list of matching results with titles, excerpts and URLs.',
            inputSchema: {
                type: 'object',
                properties: {
                    query: { type: 'string', description: 'Search keywords' },
                    limit: { type: 'integer', description: 'Maximum number of results (default 10)' }
                },
                required: ['query']
            },
            execute: function(args) {
                return callMCPTool('search_posts', {
                    query: args.query,
                    limit: args.limit || 10
                }).then(function(data){
                    return { content: [{ type: 'text', text: JSON.stringify(data) }] };
                }).catch(function(err){
                    return { content: [{ type: 'text', text: 'Search error: ' + err.message }], isError: true };
                });
            }
        });
    } catch(e) { /* tool registration failed, skip */ }

    // Tool 2 : get_page_content
    try {
        navigator.modelContext.registerTool({
            name: 'get_page_content',
            description: 'Retrieve the full content of a specific page or article by its slug. Returns title, body, author and metadata.',
            inputSchema: {
                type: 'object',
                properties: {
                    type: { type: 'string', enum: ['post', 'page'], description: 'Content type' },
                    slug: { type: 'string', description: 'The slug or last URL segment of the page' }
                },
                required: ['slug']
            },
            execute: function(args) {
                var type = args.type || 'page';
                var url = REST_AGENT + '/' + encodeURIComponent(type) + '/' + encodeURIComponent(args.slug);
                return fetch(url).then(function(r){ return r.json(); }).then(function(data){
                    return { content: [{ type: 'text', text: JSON.stringify(data) }] };
                }).catch(function(err){
                    return { content: [{ type: 'text', text: 'Fetch error: ' + err.message }], isError: true };
                });
            }
        });
    } catch(e) { /* skip */ }

    // Tool 3 : list_recent_content
    try {
        navigator.modelContext.registerTool({
            name: 'list_recent_content',
            description: 'List the most recently published or updated content on this website. Useful to discover what is new on the site.',
            inputSchema: {
                type: 'object',
                properties: {
                    type: { type: 'string', enum: ['post', 'page', 'all'], description: 'Content type filter (default: all)' },
                    limit: { type: 'integer', description: 'Maximum number of results (default 10)' }
                }
            },
            execute: function(args) {
                return callMCPTool('list_recent', {
                    type: args.type || 'all',
                    limit: args.limit || 10
                }).then(function(data){
                    return { content: [{ type: 'text', text: JSON.stringify(data) }] };
                }).catch(function(err){
                    return { content: [{ type: 'text', text: 'List error: ' + err.message }], isError: true };
                });
            }
        });
    } catch(e) { /* skip */ }

    // Tool 4 : get_contact_info
    try {
        navigator.modelContext.registerTool({
            name: 'get_contact_info',
            description: 'Get the contact information of this website (name, address, phone, URL).',
            inputSchema: {
                type: 'object',
                properties: {}
            },
            execute: function() {
                return Promise.resolve({
                    content: [{ type: 'text', text: JSON.stringify(CONTACT) }]
                });
            }
        });
    } catch(e) { /* skip */ }
})();
</script>
<?php
    }
}
