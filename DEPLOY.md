# Déploiement — VANILA (FlightPHP)

Commandes de déploiement du projet. Cible par défaut : **local / Docker** (SQLite).

---

## 1. Prérequis

| Outil | Version minimale | Vérifier |
|---|---|---|
| PHP | 8.1+ (`ext-json`, `ext-pdo`, `pdo_sqlite`) | `php -v` |
| Composer | 2.x | `composer --version` |
| Docker + Compose | 20.10+ / v2 | `docker compose version` |

---

## 2. Préparation (une seule fois)

```bash
# Dépendances (sans les paquets de dev en production)
composer install --no-interaction --prefer-dist

# Fichiers de configuration si absents
cp -n app/config/config_sample.php app/config/config.php
cp -n .env.example .env

# Dossiers d'écriture
mkdir -p app/cache/twig app/log storage
chmod -R u+w app/cache app/log storage
```

Éditer ensuite `.env` : `APP_ENV`, `APP_DEBUG`, `FLIGHT_BASE_URL`, `DB_*`.
Les variables d'environnement **gagnent** sur `app/config/config.php` pour les clés mappées (voir `AGENTS.md`).

---

## 3. Base de données

```bash
# Applique les migrations en attente pour le driver actif
php runway migrate

# Si le PHP de la machine n'a pas pdo_sqlite (« could not find driver »),
# lancer la commande dans le conteneur, qui l'embarque :
docker compose exec flight php runway migrate

# Créer un utilisateur du personnel (identifiant, téléphone, rôle, mot de passe masqué)
php runway user:create
```

---

## 4. Contrôles avant mise en ligne

```bash
composer check      # PHPUnit puis PHPStan niveau 8
# ou séparément
composer test
composer analyse
```

Les tests ont besoin de **`mbstring`** (PHPUnit) **et de `pdo_sqlite`** (tests de
base de données). L'image `php:8-alpine` du `docker-compose.yml` n'a pas
`mbstring` : lancer la suite sur la machine, ou dans une image qui a les deux.
Sans `pdo_sqlite`, les tests de base de données sont ignorés, pas échoués.

---

## 5. Lancer l'application

### Option A — Docker (recommandé)

```bash
docker compose up -d          # → http://localhost:8080
docker compose logs -f flight # suivre les logs
docker compose down           # arrêter
```

### Option B — Serveur PHP intégré

```bash
composer start                # → http://localhost:8000
# équivalent : php -S localhost:8000 -t public
```

### Option C — Vagrant

```bash
vagrant up                    # → http://localhost:8000
```

---

## 6. Vérification

```bash
curl -I http://localhost:8080/            # page d'accueil
curl -s http://localhost:8080/api/posts   # API d'exemple
```

---

## 7. Mise à jour d'une instance déjà déployée

```bash
git pull
composer install --no-interaction --prefer-dist --no-dev --optimize-autoloader
php runway migrate
rm -rf app/cache/twig/*        # vider le cache Twig
docker compose restart flight  # ou redémarrer le service web
```

---

## 8. Checklist production

- [ ] `APP_ENV=production` et `APP_DEBUG=false` (Tracy désactivé — voir `SECURITY.md`)
- [ ] Docroot du serveur web pointé sur `public/`, jamais sur la racine du projet
- [ ] `.env`, `database.sqlite`, `app/log/` non accessibles en HTTP et hors de Git
- [ ] HTTPS actif et cookies de session en `Secure` + `HttpOnly`
- [ ] Sauvegarde planifiée de `database.sqlite` (ou dump MySQL)
- [ ] `composer install --no-dev` exécuté sur le serveur
