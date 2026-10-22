# Historique des versions de Graph'in Agent-Ready

Chaque nouvelle version s'ajoute en haut de ce fichier. Pour publier :
changer le numéro dans l'en-tête du fichier principal (Version: et la constante),
ajouter une entrée ici, puis Commit et Push dans GitHub Desktop.

## 0.2.16 (2026-10-22)

- Nouveau module Agent Discovery : `/.well-known/ai-catalog.json` (ARD) et `/.well-known/poppy.json` (Poppy, déclaration site web seul). Avant, ces chemins finissaient en 301 vers la 404 Enfold ou en 404.
- Le bloc Link du `.htaccess` est réinséré automatiquement s'il manque (contrôle à l'ouverture de l'admin). Vise l'absence d'en-têtes Link agent constatée sur l'accueil de conseil-orientation-scolaire.fr.
- `auth.md` liste les deux nouveaux manifestes.

## 0.2.15 (2026-06-29)

Version de référence importée dans GitHub depuis le dossier A WEB.
