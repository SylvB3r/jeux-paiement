# 🎮 Les Jeux du Paiement & Donjons & Transactions (v72)

Suite interactive de **6 mini-jeux solo** (HTML/CSS/JS vanilla, zéro dépendance) et d'un **RPG tactique multijoueur asynchrone** (*Donjons & Transactions — La Jungle de la Prod*) pour découvrir de manière ludique les coulisses d'une transaction monétique, la gestion du risque et la résilience de production.

## 📂 Structure du dépôt

- `index.html` : Portail d'accueil des 6 mini-jeux rapides et aperçu temps réel du cluster multijoueur
- `ordre-paiement.html` : Remettre les étapes d'un paiement (e-commerce, TPE, APM) dans l'ordre
- `labyrinthe-paiement.html` : Guider une transaction à travers 6 grilles et 45 quiz métier
- `casse-briques-paiement.html` : Débloquer les 5 phases `INIT → RISK → AUTH → FIN → ASYNC`
- `arnaque-ou-pas.html` : Détecter les indices de phishing / quishing sur 16 scénarios
- `chasseur-fraudes.html` : Arbitrer entre frictionless, 3-D Secure et blocage sous pression
- `defends-le-serveur.html` : Défense de cluster contre vagues de DDoS, carding et bots
- `paywak/` : **Donjons & Transactions (v72 « Transaction Quest »)** — plateau `20 × 20`, moteur PHP sans base de données externe (`flock()` atomique)

## 🚀 Déploiement rapide (PHP 5.6 / 7.x / 8.x)

1. Clonez ce dépôt dans le dossier web public de votre hébergeur PHP (ex. Alwaysdata, Apache/Nginx, ou en local avec `php -S localhost:8080`).
2. Aucune base SQL ni Composer requis : au premier appel, `paywak/api.php` crée automatiquement le coffre `_paywak_saves/` (ignoré par `.gitignore`) pour stocker `world.json`, `audit.json` et `stats.json` sans jamais être écrasé lors des `git pull`.
3. **Sécurité Superviseur :** ouvrez `paywak/index.html`, cliquez sur `🛡️ Admin` (code initial d'installation : `PROD72`), puis cliquez immédiatement sur **`🔑 Code Admin`** pour définir votre propre code secret à 6 caractères (enregistré hors Git dans `_paywak_saves/admin_auth.json`).

## 🔗 Mode Hybride (Front sur GitHub Pages + Backend `api.php` distant)

Par défaut, l'interface se connecte automatiquement au moteur `api.php` hébergé sur votre serveur Free (en testant d'abord les URL HTTPS `pages-perso.free.fr` compatibles avec GitHub Pages en HTTPS, puis `http://`, puis `./api.php`).
Vous pouvez aussi modifier l'URL de l'API à tout moment via **`🧪 Vérifier api.php` → `🔗 Configurer URL API`** ou avec `?api=https://.../api.php`.
