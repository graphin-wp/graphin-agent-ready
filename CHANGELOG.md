# Historique des versions de Graph'in Agent-Ready

Chaque nouvelle version s'ajoute en haut de ce fichier. Pour publier :
changer le numéro dans l'en-tête du fichier principal (Version: et la constante),
ajouter une entrée ici, puis Commit et Push dans GitHub Desktop.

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
- Le bloc Link du `.htaccess` est réinséré automatiquement s'il manque (contrôle à l'ouverture de l'admin). Vise l'absence d'en-têtes Link agent constatée sur l'accueil de conseil-orientation-scolaire.fr.
- `auth.md` liste les deux nouveaux manifestes.

## 0.2.15 (2026-06-29)

Version de référence importée dans GitHub depuis le dossier A WEB.
