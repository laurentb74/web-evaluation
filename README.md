# site WEB d'éval

Application web d'évaluation en ligne mobile-first conteneurisée (**Nginx + PHP 8.3-FPM Alpine + SQLite**), conçue pour le passage d'évaluations sur smartphone via QR code avec correction automatique côté serveur et détection anti-triche des changements d'onglet / pertes de focus (style PIX).

---

## Architecture du projet

```text
.
├── .env.example                 # Variables de configuration (port, mot de passe formateur, tolérance anti-triche)
├── .gitignore
├── Dockerfile                   # PHP 8.3-FPM Alpine + pdo_sqlite, intl (Normalizer), zip (ZipArchive), opcache
├── docker-compose.yml           # Services nginx + php + réseau interne + volume persistant ./data
├── kit-exemple-questionnaire/   # Exemples prêts à importer (CSV, JSON, image associée)
├── nginx/
│   └── default.conf             # Configuration Nginx (root public/, sécurité, reverse proxy headers)
├── data/                        # Volume persistant SQLite (eval.sqlite), archives d'imports et images
├── src/                         # Logique PHP hors webroot (jamais exposée en HTTP)
│   ├── auth.php                 # Authentification /trainer + CSRF + limitation brute-force
│   ├── bootstrap.php            # Configuration, helpers URL reverse proxy, protection XSS e()
│   ├── db.php                   # Connexion PDO SQLite (WAL + busy_timeout) et schéma
│   ├── grading.php              # Événements focus et moteur de correction sécurisée côté serveur
│   ├── normalize.php            # normalizeTextAnswer() (accents/espaces) + parseurs CSV / JSON
│   └── zip_package.php          # Export CSV/ZIP All-in-One, extraction ZIP et création de session
└── public/                      # Webroot Nginx
    ├── index.php                # Accueil élève (code session) et lien espace formateur
    ├── exam.php                 # Parcours élève mobile-first (Nom+Prénom, 1 question/écran, chronos)
    ├── image.php                # Service sécurisé des images de session
    ├── api/
    │   ├── log_event.php        # Enregistrement des pertes et retours de focus
    │   └── submit_exam.php      # Réception et correction serveur de la copie
    ├── trainer/
    │   ├── login.php            # Connexion formateur
    │   ├── logout.php           # Déconnexion formateur
    │   ├── import.php           # Création session, import CSV/JSON/ZIP, QR code local, suivi & purge RGPD
    │   ├── editor.php           # Éditeur de QCM visuel (export CSV / ZIP All-in-One / création directe)
    │   └── export.php           # Export bilan CSV UTF-8 avec BOM (;) pour Microsoft Excel
    └── assets/
        ├── editor.js            # Logique interactive de l'éditeur de QCM (/trainer/editor.php)
        ├── exam.js              # Capteurs anti-triche, chronos question/global, brouillon local
        ├── qrcode.min.js        # Générateur QR code local autonome sans CDN externe
        └── style.css            # Design responsive mobile-first + feuille d'impression QR code
```

---

## Démarrage rapide (Ubuntu VM avec Docker / Portainer)

### 1. Préparer la configuration
```bash
cp .env.example .env
nano .env   # Définissez un mot de passe fort pour TRAINER_PASSWORD
```

### 2. Construire et démarrer la stack
```bash
docker compose up -d --build
```

Vérifier les journaux et l'état :
```bash
docker compose ps
docker compose logs -f
```

### 3. Déploiement avec Portainer
1. Ouvrez **Portainer > Stacks > Add stack**.
2. Choisissez **Repository** (Git) ou uploadez le dossier sur la VM puis utilisez **Docker Compose** (ou `docker compose up -d --build` en SSH).
3. Configurez la variable d'environnement `TRAINER_PASSWORD` dans la pile Portainer.

### 4. Exemple de reverse proxy HTTPS (Nginx sur l'hôte Ubuntu)
L'application écoute par défaut sur `127.0.0.1:8080`. Configurez votre reverse proxy HTTPS (Nginx, Nginx Proxy Manager, Caddy ou Traefik) en transmettant les en-têtes `X-Forwarded-Proto` et `X-Forwarded-Host` afin que le QR code génère automatiquement des URL en `https://` :

```nginx
server {
    listen 443 ssl http2;
    server_name eval.votre-domaine.fr;

    # Certificats TLS (Let's Encrypt / Certbot)...

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-Host $host;
    }
}
```

---

## Format des fichiers d'import

### CSV (`;` UTF-8)
En-tête attendu :
```csv
type;question;options;correct;points;image;time_limit
```
- `single` : options séparées par `|`, numéro attendu à partir de `1` (ex. `2`).
- `multiple` : options séparées par `|`, numéros attendus séparés par `|` à partir de `1` (ex. `1|3`).
- `text` : colonne `options` vide, écritures acceptées séparées par `|` (ex. `Le monde|Journal Le monde`). Les accents, majuscules et espaces superflus sont automatiquement ignorés via `normalizeTextAnswer()`.
- `points` *(optionnel)* : nombre positif (accepte `.` ou `,`, ex. `1,5`). Valeur par défaut : `1`.
- `image` *(optionnel)* : nom du fichier image associé (ex. `exemple.jpg`), à sélectionner dans le champ *Images associées* lors de l'import.
- `time_limit` *(optionnel)* : durée maximale de la question en secondes (ex. `45`). Vide ou `0` = sans limite.

### JSON
Vous pouvez également définir une durée globale (en secondes) à la racine et/ou `image` et `time_limit` sur chaque question :
```json
{
  "time_limit": 900,
  "questions": [
    {
      "type": "single",
      "question": "Quel élément est entouré sur le schéma ?",
      "image": "exemple.jpg",
      "time_limit": 60,
      "options": ["Option A", "Option B"],
      "correct": 1,
      "points": 2
    }
  ]
}
```

### ZIP All-in-One & Éditeur de QCM
- Un **éditeur de QCM** est disponible dans `/trainer/editor.php` (accessible depuis l'espace formateur) pour construire un questionnaire question par question (avec images et temps par question), recharger un fichier existant, télécharger le CSV ou un pack **ZIP All-in-One** (`questions.csv` + images), ou créer directement la session.
- L'import dans `/trainer/import.php` accepte directement un fichier `.zip` All-in-One contenant un fichier `.csv` ou `.json` et ses images associées.

---

## Sécurité et protection de l'espace `/trainer`

1. **Mot de passe fort :** modifiez impérativement `TRAINER_PASSWORD` dans `.env` (ne jamais laisser la valeur d'exemple).
2. **Durcissement réseau recommandé :** si vos évaluations se déroulent sur site, vous pouvez en plus restreindre `/trainer` par liste d'IP autorisées ou authentification supplémentaire (ex. Authelia / Basic Auth) au niveau du reverse proxy HTTPS.
3. **Isolation des données :** seul le dossier `public/` est monté dans le conteneur Nginx. Le dossier `src/` et la base SQLite (`data/eval.sqlite`) restent inaccessibles directement via HTTP.
4. **Confidentialité de la correction :** ni les réponses attendues, ni le barème par question, ni la note finale ne sont transmis au navigateur de l'élève.

---

## Conformité RGPD (minimisation et durée de conservation)

- **Minimisation des données :** seules les données strictement nécessaires à l'évaluation sont collectées (`Nom`, `Prénom`, réponses fournies, horodatage et traces de sortie d'onglet). Aucune adresse e-mail, téléphone ni traceur publicitaire/CDN tiers n'est utilisé.
- **Information des élèves :** un message d'information figure sur l'écran d'identification avant le début de l'épreuve.
- **Durée de conservation et purge :** une fois le bilan CSV téléchargé et archivé dans l'outil de notation de l'établissement, utilisez le bouton **« Purger »** dans `/trainer/import.php` pour supprimer définitivement la session, les copies, les réponses et les journaux anti-triche associés de la base SQLite.
- **Sauvegarde et droit de rectification :** un élève peut voir sa copie réinitialisée ou supprimée individuellement depuis l'écran de suivi de session dans `/trainer/import.php`.
