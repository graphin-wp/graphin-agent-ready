# Historique des versions de Graph'in Agent-Ready

Chaque nouvelle version s'ajoute en haut de ce fichier. Pour publier :
changer le numéro dans l'en-tête du fichier principal (Version: et la constante),
ajouter une entrée ici, puis Commit et Push dans GitHub Desktop.

## 0.2.26 (2026-11-24)

FAQ lue dans les accordéons Enfold. Cas de départ : la page Formations d'un site client, refaite en Enfold, a perdu son FAQPage. Il venait d'un titre de section Elementor (« Une formation sur-mesure ? »), pas d'une vraie FAQ, et il ne revient pas.
- Avant : Agent-Ready ne trouvait une FAQ que dans le bloc FAQ de Yoast ou dans un titre H3/H4 en « ? » suivi d'un paragraphe. Une page Enfold range ses textes dans des shortcodes : aucune FAQ n'était vue.
- Les accordéons Enfold (`[av_toggle]`) dont le titre finit par « ? » donnent maintenant les questions-réponses du FAQPage et de la variante Markdown. Un accordéon dont le titre n'est pas une question (« Programme », « Tarifs ») est ignoré.
- Garde-fou contre les doublons : pas de FAQPage quand le contenu de la page en contient déjà un en JSON-LD (écrit à la main dans un bloc de code, comme sur La P'tite Diablotine), ou quand un accordéon a le balisage FAQ d'Enfold (`faq_markup` non vide, avec l'option « markup » d'Enfold active). Jusqu'ici, seul l'en-tête était contrôlé. Le garde-fou vaut aussi pour les FAQ Yoast et les titres H3/H4. Le mot « FAQPage » dans le texte d'un article ne bloque rien.
- Délai : les données d'une page restent 12 h en cache. Le FAQPage apparaît au plus tard 12 h après la mise à jour, tout de suite si la page est enregistrée.

## 0.2.25 (2026-11-23)

Coordonnées lues dans la fiche d'identité commune aux extensions Graph'in (Réglages > Identité du site), comme SEO Bridge et Cookies. Cas de départ : un site client, où le LocalBusiness de l'accueil avait une adresse en texte.
- La bibliothèque `includes/graphin-identity/` (1.0.0, copie identique à celles de SEO Bridge 0.8 et de Cookies 1.1) est embarquée. Quand plusieurs extensions Graph'in sont actives, une seule copie est chargée.
- LocalBusiness de l'accueil : adresse en `PostalAddress` (rue, code postal, ville, pays) au lieu d'une ligne de texte, téléphone au format international, plus e-mail, raison sociale, SIRET, TVA et logo (`image`) quand la fiche les connaît, `@id` en `/#localbusiness`.
- Nouvelle case « LocalBusiness » dans les réglages. Elle garde le comportement d'avant : à la mise à jour, elle est cochée sur les sites où une adresse était saisie dans Agent-Ready, décochée ailleurs. Sans adresse dans la fiche, rien n'est publié.
- Organization (publiée seulement si aucune autre extension n'en produit) : nom et logo de la fiche, plus raison sociale, SIRET, TVA, adresse, téléphone, e-mail et profils `sameAs` quand ils sont connus.
- WebMCP : nom, téléphone et adresse viennent de la fiche.
- Réglages : les champs Nom, Logo, Adresse et Téléphone sont remplacés par le résumé de la fiche (le même tableau que dans SEO Bridge), avec l'origine de chaque valeur et le bouton pour la modifier. Leurs anciennes valeurs sont reprises une fois dans la fiche, sans écraser une saisie existante. L'adresse est découpée en rue, code postal, ville et pays, et n'est reprise que si la fiche n'a encore aucune partie d'adresse saisie. Les anciennes valeurs restent en base pour un retour à la 0.2.24.
- Site sans fiche (Agent-Ready seul) : la fiche est créée à la mise à jour et une fouille du site (mentions légales, contact) est programmée par le cron de WordPress, comme à l'installation de SEO Bridge ou de Cookies.

## 0.2.24 (2026-11-10)

- Sitemap WordPress aligné sur robots.txt : une URL interdite à Googlebot sort du sitemap natif (`wp-sitemap.xml`). Cas de départ : graph-in.fr, où `Disallow: /category/` contredisait le sitemap des catégories, signalé en orange par la console. robots.txt reste maître, le sitemap le suit.
- Couvre les contenus (articles, pages, types personnalisés), les taxonomies (catégories, étiquettes) et les auteurs. Une liste entièrement interdite disparaît aussi de l'index du sitemap.
- Lecture du robots.txt servi : le fichier physique s'il existe, sinon le robots virtuel de WordPress. Règles de la RFC 9309, comme la sonde de la console : groupe propre de Googlebot s'il existe, sinon `*`, règle la plus longue gagnante, Allow en cas d'égalité, jokers `*` et `$`.
- Coût : ne tourne que pendant la génération d'un sitemap, et rien n'est calculé si robots.txt n'a aucun Disallow pour Googlebot. Au-delà de 5 000 éléments dans une liste, pas de contrôle URL par URL.
- Les sitemaps de Yoast et de Rank Math ne sont pas touchés : ils ont leurs propres réglages d'exclusion.

## 0.2.23 (2026-11-10)

- Journal des robots IA et moteurs : Googlebot, GoogleOther, bingbot, OAI-SearchBot, ChatGPT-User, GPTBot, Claude-SearchBot, Claude-User, ClaudeBot, PerplexityBot, Perplexity-User, plus les autres robots de la liste du robots.txt. Détection par User-Agent, puis l'adresse IP est comparée aux plages officielles de chaque opérateur : `vérifié`, `imposteur` (le User-Agent ment) ou `inconnu` (pas de liste publiée, ou IP masquée par un CDN quand « trust proxy » est éteint).
- Plages d'IP relues chaque jour à la source (OpenAI searchbot, chatgpt-user et gptbot, `claude.com/crawling/bots.json`, `googlebot.json` de Google, Bing, Perplexity). Aucune requête réseau pendant une visite. Une relecture ratée garde la dernière copie valable.
- Coût sur le site : une expression régulière sur le User-Agent par requête, rien de plus pour un visiteur humain. Pour un robot, une écriture en fin de requête dans une option agrégée (30 jours de compteurs par jour, dernière visite vérifiée, 20 dernières URL avec IP, statut et code HTTP servi). Pas de table.
- Les imposteurs sont seulement notés, jamais bloqués.
- Nouvelle page Réglages > Robots vus, avec l'état des plages d'IP et un bouton pour les relire.
- Nouvel endpoint `GET /wp-json/graphin/v1/bots-seen` pour la console. Le token MCP est obligatoire : sans token réglé sur le site, la route répond 401.
- Limite : seules les requêtes qui atteignent PHP sont vues. Une page servie par un cache ou un fichier statique (robots.txt, `.well-known`) n'apparaît pas dans le journal.
- Correctif de mise à jour (trouvé sur Bouyer Peinture, `/llms.txt` en 404). Deux causes, reproduites sur un site Local :
  - `graphin_ar_insert_htaccess()` et les fonctions robots.txt appelaient `get_home_path()` sans charger `wp-admin/includes/file.php`. Au premier chargement d'une nouvelle version, la routine de mise à jour partait en erreur fatale. Une seule fonction, `graphin_ar_load_file_api()`, charge maintenant `misc.php` et `file.php` pour les quatre fonctions.
  - `graphin_ar_version` était notée avant le flush des règles. Elle l'est maintenant après, sur `wp_loaded` (avant ce hook, WordPress reporte le flush à `wp_loaded`). Une requête qui plante laisse l'ancienne version, et une requête suivante refait tout. Un verrou d'une minute évite que les requêtes simultanées refassent le travail.
- Activation : la version est effacée, la première requête qui suit fait le flush complet. L'ancien rappel sur `init` posé à l'activation n'était jamais appelé, car l'activation tourne après `init`.

## 0.2.22 (2026-11-09)

- robots.txt : les lignes `Sitemap:` vers `llms.txt` et `llms-full.txt` sont retirées. Une ligne Sitemap attend un fichier XML, ces deux déclarations étaient invalides. `llms.txt` reste annoncé par l'en-tête `Link` du `.htaccess`.
- Content-Signal passe à `search=yes, ai-input=yes, ai-train=yes` (robots.txt physique, robots virtuel et `auth.md`). Fin de la contradiction avec les robots d'entraînement (GPTBot, ClaudeBot, CCBot, Google-Extended) déjà en Allow. Le commentaire légal du bloc est réécrit en conséquence.
- Liste des robots IA : ajout de `Claude-SearchBot` (recherche Anthropic), retrait de `Claude-Web` (absent de la documentation Anthropic). Une seule liste, `graphin_ar_ai_bots()`, sert au robots.txt physique et au robots virtuel.
- Réparation du groupe `User-agent: *` hors du bloc du plugin : les lignes `Disallow: /wp-content/` et `Disallow: /wp-includes` (avec ou sans slash final) sont retirées. Elles empêchaient Googlebot de lire les images, le CSS et le JS (cas de graph-in.fr). Aucune autre ligne n'est touchée. Une copie `robots.txt.graphin-bak` est faite avant la modification, les lignes retirées sont gardées dans l'option `graphin_ar_robots_repair` et signalées une fois en admin.
- Balise meta robots : ajout de `max-snippet:-1` et `max-video-preview:-1` par le filtre `wp_robots` (`max-image-preview:large` vient déjà de WordPress). Rien n'est ajouté sur une page en `noindex`, et une valeur déjà posée par un plugin SEO est gardée.

## 0.2.21 (2026-11-09)

- llms.txt, llms-full.txt, variante Markdown et JSON-LD : le résumé de chaque page reprend en priorité la description SEO saisie (SEO Bridge, puis Yoast, Rank Math, AIOSEO), puis l'extrait WordPress, puis le début du contenu.
- Quand le résumé vient du contenu, les blocs sont séparés par un espace (les mots ne se collent plus, par exemple « maison.Vue »).
- Les entités HTML sont décodées dans les titres, le nom du site et le slogan (plus de « &#039; » ni de « &amp; »).
- Le lien « Plan du site » de llms.txt pointe vers le vrai sitemap de WordPress.
- Nouveau filtre `graphin_ar_description_meta_keys` pour ajouter d'autres champs de description.

## 0.2.20 (2026-10-26)

- Correction de la 0.2.19 : la réécriture du robots.txt après une mise à jour se faisait trop tôt (`plugins_loaded`), avant que WordPress puisse donner l'adresse du sitemap. Elle passe sur `init`.

## 0.2.19 (2026-10-26)

- Le bloc robots.txt du plugin déclare le sitemap natif de WordPress (`wp-sitemap.xml`) quand il est actif.
- Les lignes `Sitemap:` du site qui finissent en 404 (anciens sitemaps Yoast `page-sitemap.xml` et `post-sitemap.xml`, restés dans le fichier) sont retirées. Seules les lignes hors du bloc du plugin, sur le même domaine, sont concernées. Une copie `robots.txt.graphin-bak` est faite avant toute modification.

## 0.2.18 (2026-10-26)

- Correction de la 0.2.17 : le `.htaccess` de `/.well-known/` renvoyait une erreur 500 sur Apache (`ForceType` n'accepte qu'un argument, le type MIME avec son charset doit être entre guillemets). Testé cette fois avec un vrai Apache.

## 0.2.17 (2026-10-26)

- Les manifestes `.well-known` (api-catalog, server-card, agent-skills, oauth-*, openid-configuration, ai-catalog, poppy) sont écrits en fichiers statiques dans `/.well-known/` et servis par Apache. Avant, chaque requête démarrait WordPress : en rafale, les réponses montaient à 5-8 s et isitagentready.com (timeout 5 s) notait le site entre 40 et 63 selon le scan. Les routes PHP restent en secours si le dossier n'est pas accessible en écriture.
- Régénération automatique : changement de version, réglages enregistrés, nom ou URL du site modifiés, fichier manquant (contrôle en admin), tâche quotidienne.
- Un `.htaccess` balisé dans `/.well-known/` pose les types MIME des fichiers sans extension et les en-têtes CORS. Le plugin n'écrase jamais un fichier qu'il n'a pas créé.

## 0.2.16 (2026-10-22)

- Nouveau module Agent Discovery : `/.well-known/ai-catalog.json` (ARD) et `/.well-known/poppy.json` (Poppy, déclaration site web seul). Avant, ces chemins finissaient en 301 vers la 404 Enfold ou en 404.
- Le bloc Link du `.htaccess` est réinséré automatiquement s'il manque (contrôle à l'ouverture de l'admin). Vise l'absence d'en-têtes Link agent constatée sur l'accueil d'un site client.
- `auth.md` liste les deux nouveaux manifestes.

## 0.2.15 (2026-06-29)

Version de référence importée dans GitHub depuis le dossier A WEB.
