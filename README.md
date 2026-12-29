# API Scheduler

API de gestion des plannings construite avec Symfony 8 et PHP 8.4. Docker Compose lance l'API, Nginx, Redis et Mercure. La base SQL Server reste un service externe et doit être configurée séparément.

## Prérequis

- Docker Desktop avec Docker Compose V2, ou Docker Engine et le plugin Compose
- Git
- Un accès réseau depuis Docker à une base SQL Server configurée pour l'application

## Installation

### 1. Récupérer le projet

```powershell
git clone https://github.com/Gandarasolution/GandaraAPI.git
Set-Location GandaraAPI
```

### 2. Créer le fichier de configuration local

`.env.exemple` est un **fichier modèle uniquement** : il contient des valeurs d'exemple et ne doit pas être utilisé comme fichier de configuration réel. Copiez-le en `.env`, puis modifiez `.env`. Ne publiez pas ce dernier et n'y inscrivez jamais de valeurs réelles dans le dépôt.

```powershell
Copy-Item .env.exemple .env
```

Compose lit `.env` pour ses substitutions et transmet ses valeurs aux conteneurs. Les éléments suivants sont à renseigner ou à vérifier :

| Variable | Configuration à fournir |
|---|---|
| `DATABASE_URL` | URL de connexion SQL Server principale. |
| `DATABASE_URL_{NOM}` | URL d'une base sélectionnée selon le domaine d'origine. `{NOM}` est un suffixe libre (par exemple `CLIENT_A` ou `PALLISSOT`) ; il doit correspondre au nom utilisé dans `config/services.yaml`. Les suffixes `PALLISSOT` et `GANDARA_DEV` présents dans le projet sont des exemples, pas des noms imposés. |
| `APP_SECRET` | Secret unique et imprévisible pour cette installation. |
| `JWT_PASSPHRASE` | Phrase secrète utilisée pour protéger la clé privée JWT. Conservez la même valeur lors des redéploiements. |
| `MERCURE_JWT_SECRET` | Secret long et aléatoire, identique pour la publication par l'API et le hub Mercure. |
| `CORS_ALLOW_ORIGIN` | Origine(s) du ou des frontends autorisés par l'API. La valeur est une expression régulière. |
| `MERCURE_CORS_ALLOWED_ORIGINS` | Origine(s) du ou des frontends autorisés à se connecter au hub Mercure. |
| `MERCURE_URL` | URL interne du hub, normalement `http://mercure/.well-known/mercure`. |
| `MERCURE_PUBLIC_URL` | URL utilisée par le navigateur, normalement `http(s)://<hôte-public>/.well-known/mercure`. Le hub passe par Nginx. |
| `NGINX_PORT` | Port publié sur la machine hôte (le modèle utilise `8000`). |
| `COOKIE_SECURE` | Réglage du cookie de renouvellement : `0` pour un test local en HTTP, `1` lorsque l'application est servie en HTTPS. Ajoutez cette variable à `.env` si nécessaire. |

Une URL SQL Server suit généralement cette forme (remplacez chaque valeur par celle de votre installation) :

```dotenv
DATABASE_URL="sqlsrv://UTILISATEUR:MOT_DE_PASSE@HOTE_SQL:1433/NOM_BASE?serverVersion=13&TrustServerCertificate=yes&charset=UTF-8"
DATABASE_URL_CLIENT_A="sqlsrv://UTILISATEUR:MOT_DE_PASSE@HOTE_SQL:1433/NOM_BASE?serverVersion=13&TrustServerCertificate=yes&charset=UTF-8"
DATABASE_URL_CLIENT_B="sqlsrv://UTILISATEUR:MOT_DE_PASSE@HOTE_SQL:1433/NOM_BASE?serverVersion=13&TrustServerCertificate=yes&charset=UTF-8"
```

Encodez les caractères spéciaux du nom d'utilisateur ou du mot de passe dans l'URL. Depuis un conteneur, `localhost` désigne le conteneur lui-même : utilisez le nom DNS ou l'adresse réseau joignable du serveur SQL. Si SQL Server tourne sur la machine hôte, vérifiez l'adresse permettant aux conteneurs de la joindre.

Les autres variables du modèle fournissent des valeurs de développement ou des valeurs par défaut. Vérifiez notamment `JWT_SECRET_KEY` et `JWT_PUBLIC_KEY` : elles doivent pointer vers les clés du dossier `config/jwt/`. `REDIS_URL` doit rester `redis://redis:6379` tant que le service Compose s'appelle `redis`. `DEFAULT_URI` et les réglages de CORS doivent refléter les adresses utilisées par votre installation.

### 3. Vérifier la correspondance des domaines

`config/services.yaml` associe le domaine reçu dans l'en-tête `Origin` (ou `Referer`) à une base via une variable d'environnement `DATABASE_URL_{NOM}`. Les suffixes sont libres : pour ajouter ou renommer une base, définissez la variable correspondante dans `.env`, puis référencez exactement ce nom dans la correspondance du domaine dans `config/services.yaml` (par exemple `%env(resolve:DATABASE_URL_CLIENT_A)%`). Les noms `PALLISSOT` et `GANDARA_DEV` déjà présents sont uniquement les choix actuels du projet. N'inscrivez pas les identifiants SQL directement dans `config/services.yaml`.

Les fichiers Compose n'ont normalement pas besoin d'être modifiés pour une installation standard :

- `compose.yaml` décrit les services et l'image de production.
- `compose.override.yaml` active automatiquement la configuration de développement, monte les sources locales et sélectionne l'image dev.
- `Dockerfile` contient les étapes de construction et les dépendances système ; ne le modifiez que si les dépendances ou l'image doivent changer.

### 4. Construire et démarrer les conteneurs

Depuis la racine du dépôt, en développement :

```powershell
docker compose up -d --build
```

Compose charge alors `compose.yaml` et `compose.override.yaml`. Pour démarrer sans la configuration de développement, par exemple sur un serveur, utilisez explicitement le fichier de production — il n'est pas nécessaire de supprimer le fichier override du dépôt :

```powershell
docker compose -f compose.yaml up -d --build
```

Le port d'accès HTTP est celui défini par `NGINX_PORT` dans `.env` (par défaut `8000` dans le modèle). Mercure est servi derrière Nginx ; il n'est pas directement publié sur un port distinct par la configuration Compose actuelle.

Vérifiez que les services ont démarré et consultez les journaux de l'API en cas de problème :

```powershell
docker compose ps
docker compose logs -f api
```

Pour le mode production, ajoutez `-f compose.yaml` à ces commandes comme à celles des étapes suivantes.

### 5. Générer et conserver les clés JWT

Si les clés n'existent pas, générez-les dans le conteneur :

```powershell
docker compose exec api php bin/console lexik:jwt:generate-keypair
```

Les fichiers créés sont `config/jwt/private.pem` et `config/jwt/public.pem`. Protégez la clé privée et ne la versionnez pas. En développement, le dossier du projet est monté dans le conteneur. En production, les fichiers `.pem` sont exclus de l'image : fournissez-les au conteneur depuis un stockage sécurisé et persistant, configuré dans `compose.yaml`, avant le déploiement. Ne comptez pas sur des clés créées uniquement dans le système de fichiers éphémère d'un conteneur pour survivre à son remplacement.

### 6. Vérifier l'accès à SQL Server

La base de données n'est ni créée ni démarrée par Docker Compose. Vérifiez qu'elle est joignable depuis l'API et qu'elle contient le schéma, les procédures stockées et les données attendus par l'application :

```powershell
docker compose exec api php bin/console dbal:run-sql "SELECT 1"
```

En développement, Composer installe automatiquement les dépendances dans le conteneur si nécessaire. Pour relancer explicitement l'installation :

```powershell
docker compose exec api composer install
```

## Fichiers de configuration à connaître

- `.env.exemple` : modèle de configuration, à copier vers `.env` ; ce n'est pas le fichier réellement utilisé par Compose.
- `.env` : valeurs locales transmises aux conteneurs. Il doit rester privé et ne pas être ajouté au dépôt.
- `config/services.yaml` : correspondance entre les domaines et les URLs SQL Server.
- `compose.yaml` et `compose.override.yaml` : configuration Docker de production et de développement.
- `config/jwt/private.pem` et `config/jwt/public.pem` : clés JWT générées et conservées de manière sécurisée.
- `docker/nginx/default.conf` : configuration Nginx, notamment le passage du trafic HTTP et Mercure. À modifier uniquement si le proxy ou le routage réseau doit changer.

## Arrêter et relancer

Arrêter les conteneurs en conservant les volumes :

```powershell
docker compose stop
```

Arrêter et supprimer les conteneurs sans supprimer les volumes :

```powershell
docker compose down
```

Pour reconstruire après une modification de configuration ou du code :

```powershell
docker compose up -d --build
```
