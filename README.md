# Graph'in Agent-Ready (v0.1.1)

Plugin WordPress qui prépare un site à l'arrivée des agents IA, en exposant ses contenus dans des formats optimisés (DOM nettoyé, Markdown, llms.txt, Schema.org, MCP) — durci contre les attaques XSS, XXE, scraping massif et exfiltration de données.

## Six modules, un cœur

```
WordPress (posts, pages, WooCommerce…)
            ↓
   Cœur sémantique (Semantic Extractor)
            ↓
┌──────────┬──────────┬──────────┬──────────┬──────────┐
│ DOM      │ Markdown │ llms.txt │ Schema   │ MCP /    │
│ nettoyé  │          │          │ .org     │ WebMCP   │
└──────────┴──────────┴──────────┴──────────┴──────────┘
            +
   robots.txt étendu pour bots IA, sitemap WordPress aligné sur robots.txt
```

## Fiche d'identité du site

Nom, organisation, logo, adresse, téléphone et e-mail publiés par le module Schema.org (Organization, LocalBusiness) et par WebMCP viennent d'une bibliothèque commune aux extensions Graph'in, embarquée dans `includes/graphin-identity/` (voir son README). Écran : Réglages → Identité du site.

## Installation

1. WP Admin → Extensions → Téléverser → choisir le ZIP → activer
2. **Réglages → Permaliens → Enregistrer** (étape critique pour `/llms.txt` et `.md`)
3. Réglages → Graph'in Agent-Ready → cocher les modules voulus

## Endpoints exposés

| URL | Description |
|---|---|
| `/llms.txt` | Index Markdown des pages clés |
| `/llms-full.txt` | Corpus complet |
| `/wp-json/graphin/v1/agent/{type}/{slug}` | DOM nettoyé d'une page (JSON) |
| `/wp-json/graphin/v1/mcp/manifest` | Manifeste MCP |
| `/wp-json/graphin/v1/mcp/call` | Dispatcher MCP (POST) |
| `/wp-json/graphin/v1/bots-seen` | Journal des robots IA vus, IP vérifiées (GET, token obligatoire) |
| `/{slug}.md` | Variante Markdown |
| `/robots.txt` | Allow explicites bots IA |

## Outils MCP V1

- `search_posts(query, type?, limit?)`
- `get_post(type, slug)`
- `list_recent(type?, limit?)`
- `get_by_category(taxonomy, term, limit?)`
- `list_taxonomies()`
- `site_info()`

## Sécurité (durcissement v0.1.1)

Le plugin expose volontairement des données structurées aux agents IA, ce qui élargit la surface d'attaque. Les durcissements suivants visent à rendre l'exploitation coûteuse :

### Anti-XSS (Cross-Site Scripting)

- **Pré-filtrage `wp_kses_post()`** sur tout contenu avant parsing : supprime déjà la majorité des payloads stockés.
- **Strip de tous les attributs `on*`** (`onclick`, `onerror`, `onload`, etc.) sur chaque élément du DOM.
- **Strip des `href`/`src` en `javascript:`, `vbscript:`, `data:text/html`** : empêche les liens piégés.
- **Header `X-Content-Type-Options: nosniff`** sur les réponses : empêche la MIME confusion.

### Anti-XXE (XML External Entities)

- **`libxml_disable_entity_loader(true)`** sur PHP < 8 : aucun chargement d'entités externes.
- **`LIBXML_NONET`** : aucune requête réseau pendant le parsing (DTD externes ignorées).
- **Tags `<meta>`, `<link>`, `<base>`, `<frame>`** retirés : pas de redirection vers ressources externes.

### Anti-injection XPath

- **Échappement strict** via `xpath_string()` : utilise `concat()` automatiquement si la valeur contient des quotes.
- Aucun mot-clé n'est concaténé directement dans une requête XPath sans échappement.

### Anti-scraping & abus

- **Token MCP optionnel, hashé en SHA-256** en BDD. Le clair n'est jamais stocké ni récupérable.
- **Token affiché 1 seule fois** à la génération (transient 5 min), puis seulement les 4 derniers chars.
- **Comparaison `hash_equals`** + délai constant aléatoire sur token invalide (anti-timing attack).
- **Rate-limit à deux niveaux** : 60 req/min/IP + quota journalier configurable (5000 par défaut).
- **IP cliente fiable** : `REMOTE_ADDR` par défaut, `X-Forwarded-For` / `CF-Connecting-IP` uniquement si `trust_proxy` activé.

### Anti-exfiltration

- **Filtrage `post_password`** : aucun contenu protégé n'est exposé.
- **Filtrage `noindex`** : les contenus marqués noindex (Yoast / Rank Math / AIOSEO) sont exclus.
- **Whitelist stricte WooCommerce** : SKU, prix, dispo, description courte, rating. Aucune métadonnée privée (`_billing_*`, `_shipping_*`, notes client).
- **Quantité de stock omise** par défaut (info commerciale potentiellement sensible).
- **Hook `graphin_ar_skip_post`** : permet d'exclure un post arbitraire via filtre custom.

### Détection

- **Log opt-in** des événements (rate-limit, quota, token invalide, tool inconnu).
- **Table custom `wp_graphin_ar_log`** avec rotation auto à 10 000 entrées.
- **Affichage dans l'admin** des 50 derniers événements pour analyse.

### Limites assumées

Aucun de ces durcissements n'est un blindage parfait :

- **Si un auteur WP est compromis** (rôle Editor) et qu'il insère un payload qui passe `wp_kses_post`, le contenu peut malgré tout être exposé. Le seul remède est de surveiller qui a les rôles d'écriture.
- **Si l'option `trust_proxy` est mal réglée** (activée sans reverse proxy), un attaquant peut spoofer X-Forwarded-For et bypasser le rate-limit.
- **Les agents IA légitimes ne s'authentifient pas** : si tu actives un token MCP, seuls tes intégrations propriétaires fonctionneront.
- **Le contenu reste public** par construction. Si tu veux protéger un contenu, ne le publie pas.

## Compatibilité

- WordPress 6.0+, PHP 7.4+ (testé jusqu'à PHP 8.3)
- DOMDocument (extension `php-dom`/`php-xml`) fortement recommandé — fallback regex disponible
- Polylang / WPML / WooCommerce / Yoast / Rank Math : compatibles, détection automatique

## Roadmap V2 (si V1 concluante)

- Vrai serveur MCP (stdio/SSE) compatible Anthropic
- Outils MCP "actions" : envoi formulaire contact, ajout panier
- Tableau de bord stats trafic agent par bot
- Alerte email admin si pic d'événements suspects
- Internationalisation (i18n)

## Licence

GPLv2 ou ultérieure.
