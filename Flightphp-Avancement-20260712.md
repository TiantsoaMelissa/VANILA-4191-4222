# Suivi d'avancement du binôme

> Fichier à remplir au fil du projet et à rendre au format Markdown.
> Garder la structure telle quelle : remplacer uniquement les champs `…` et cocher les cases `[x]`.

## Identité du binôme

| Champ | Valeur |
|---|---|
| Membre 1 (nom, prénom) | alintsoa05 |
| ETU 1 (numéro étudiant du membre 1) | ETU 4222 |
| Membre 2 (nom, prénom) | TiantsoaMelissa |
| ETU 2 (numéro étudiant du membre 2) | ETU 4191 |
| Contexte choisi (gargote, papeterie, autre) | Pâtisserie artisanale à Antananarivo |
| Nom du projet | VANILA |
| Adresse du dépôt Git | … |

**Légende des statuts :** `À faire` · `En cours` · `Terminé` · `Bloqué`

---

## Vue d'ensemble

| # | Étape | Statut | Date prévue | Durée estimée |
|---|---|---|---|---|
| 1 | Organisation du binôme | Terminé pour les choix | 07/12/2026 | 1 h |
| 2 | Environnement installé | En cours | 07/12/2026 | 1 h |
| 3 | Premier « Hello » avec Flight | À faire | 08/12/2026 | 1 h |
| 4 | Cahier des charges lu et note de recherche commencée | En cours | 08/12/2026 | 1 h 30 |
| 5 | Modèle de données et base SQLite | En cours | 09/12/2026 | 2 h |
| 6 | Première entité de bout en bout (clients) | À faire | 10/12/2026 | 4 h |
| 7 | Authentification et rôles | À faire | 11/12/2026 | 3 h |
| 8 | Maquettes et retours visuels | En cours | 09/12/2026 | 2 h |
| 9 | Jalon de fin de séance | À faire | 12/12/2026 | 1 h |

---

## Étape 1 : Organisation du binôme

- [x] Contexte et nom du projet choisis
- [ ] Dépôt Git partagé créé, les deux membres y ont accès
- [ ] `.gitignore` en place (au minimum `vendor/`)
- [x] Règles de travail écrites (branches, messages de commit)

**Répartition du travail pour cette étape :** TiantsoaMelissa prépare l'environnement, le backend et la base SQLite. alintsoa05 prépare les maquettes et l'interface. Les deux membres participent aux tests et à la documentation.

**Difficultés rencontrées :** Le dépôt Git reste à créer. La répartition sera ajustée pendant le projet.

**Date prévue :** 07/12/2026 — **Durée estimée :** 1h30
---

## Étape 2 : Environnement

- [ ] PHP installé (version : à vérifier avec `php -v`)
- [ ] Composer installé (version : à vérifier avec `composer --version`)
- [ ] Extension `pdo_sqlite` présente (vérifiée avec `php -m`)
- [ ] Environnement identique ou comparable chez les deux membres

**Difficultés rencontrées et solutions trouvées :** Les versions de PHP et Composer ainsi que l'extension SQLite restent à vérifier sur les deux postes.

**Date prévue :** 07/12/2026 — **Durée estimée :** 1h

---

## Étape 3 : Premier « Hello » avec Flight

- [ ] FlightPHP installé
- [ ] Une première route répond dans le navigateur
- [x] Choix de départ : minimal / squelette (barrer la mention inutile) : squelette
- [ ] Le rôle de chaque dossier ou fichier principal est compris

**Explication, en 3 lignes, du chemin parcouru par une requête (navigateur, route, réponse) :**

Le navigateur envoie une requête à l'application.
FlightPHP cherche la route correspondant à l'adresse demandée.
La route exécute le traitement et renvoie une réponse au navigateur.

**Date prévue :** 08/12/2026 — **Durée estimée :** 1 h

---

## Étape 4 : Cahier des charges et note de recherche

- [x] Cahier des charges lu par les deux membres
- [x] Rôles et droits de chaque rôle définis (tableau ci-dessous)
- [ ] Réponses aux pistes de recherche terminées

**Droits par rôle :**

| Action | Visiteur | Utilisateur | Gestionnaire | Administrateur |
|---|---|---|---|---|
| Consulter l'accueil et les produits | Oui | Oui | Oui | Oui |
| S'inscrire et se connecter | Oui | Non | Non | Non |
| Consulter et ajouter un client | Non | Oui | Oui | Oui |
| Modifier un client | Non | Oui | Oui | Oui |
| Supprimer un client | Non | Non | Oui | Oui |
| Gérer les produits et catégories | Non | Non | Oui | Oui |
| Consulter et créer une commande | Non | Oui | Oui | Oui |
| Modifier ou annuler une commande | Non | Limité | Oui | Oui |
| Consulter le tableau de bord | Non | Non | Oui | Oui |
| Gérer les utilisateurs et les rôles | Non | Non | Non | Oui |

**Pistes de recherche traitées :**

| Piste | Réponse simple | Source consultée |
|---|---|---|
| Stockage sécurisé des mots de passe | Utiliser `password_hash()` pour enregistrer le mot de passe sous forme de hash. `password_verify()` permet de vérifier le mot de passe à la connexion. | https://www.php.net/manual/fr/faq.passwords.php |
| Session ou jeton | Pour notre application PHP, nous utiliserons les sessions PHP. Après la connexion, l'identifiant de session sera renouvelé. | https://www.php.net/manual/fr/book.session.php |
| Authentification et autorisation | L'authentification vérifie qui se connecte. L'autorisation vérifie ce que cette personne peut faire. Les droits seront contrôlés côté serveur. | https://cheatsheetseries.owasp.org/cheatsheets/Authorization_Cheat_Sheet.html |
| Route et page introuvable | Une route relie une adresse à une action. Si l'adresse n'existe pas, l'application doit afficher une page 404. | https://docs.flightphp.com/ |
| Pagination | La pagination affiche les résultats sur plusieurs pages. Avec SQLite, `LIMIT` et `OFFSET` permettent de limiter les résultats affichés. | https://www.sqlite.org/lang_select.html |
| Requêtes SQL sécurisées | PDO permet de préparer les requêtes SQL. Cela évite de mélanger directement les données saisies avec la commande SQL. | https://www.php.net/manual/fr/pdo.prepared-statements.php |

**Date prévue :** 08/12/2026 — **Durée estimée :** 1 h 30

---

## Étape 5 : Modèle de données et base SQLite

- [x] Attributs, types, clés et contraintes définis pour chaque entité
- [ ] Schéma du modèle dessiné (image ou fichier ajouté au dépôt)
- [ ] Fichier `schema.sql` écrit
- [ ] Fichier `seed.sql` avec des données de démonstration
- [ ] Base SQLite créée à partir des scripts
- [ ] Connexion PDO fonctionnelle

**Entités retenues et choix importants (clés, contraintes, suppression logique ou non) :**

Entités : `User`, `Customer`, `Category`, `Product`, `Order` et `OrderLine`. `AuditLog` reste facultative.

Un client peut avoir plusieurs commandes. Une commande contient plusieurs lignes et chaque ligne concerne un produit. Une catégorie peut contenir plusieurs produits.

Les e-mails seront uniques et les prix seront enregistrés en Ariary. Les clients et les produits ne seront pas supprimés définitivement afin de conserver l'historique des commandes.

**Difficultés rencontrées :** Le schéma SQL et la base SQLite restent à créer et à tester.

**Date prévue :** 09/12/2026 — **Durée estimée :** 2 h

---

## Étape 6 : Première entité de bout en bout (clients)

| Fonction | Fait | Date prévue | Réalisé par (ETU 1, ETU 2 ou les deux) |
|---|---|---|---|
| Liste | [ ] | 10/12/2026 | ETU 4222 |
| Pagination | [ ] | 10/12/2026 | ETU 4222 |
| Détail | [ ] | 10/12/2026 | ETU 4222 |
| Page 404 pour un identifiant inexistant | [ ] | 10/12/2026 | ETU 4222 |
| Formulaire de création avec validation côté serveur | [ ] | 10/12/2026 | ETU 4191 |
| Modification | [ ] | 10/12/2026 | ETU 4191 |
| Suppression avec confirmation | [ ] | 10/12/2026 | ETU 4191 |

**Choix techniques justifiés (organisation du code, gestion des erreurs, validation) :**

Séparer les routes, les contrôleurs et l'accès aux données. Utiliser PDO pour communiquer avec SQLite. Vérifier les champs côté serveur et afficher un message clair en cas d'erreur.

**Durée estimée :** 4 h

---

## Étape 7 : Authentification et rôles

| Fonction | Fait | Date prévue | Réalisé par (ETU 1, ETU 2 ou les deux) |
|---|---|---|---|
| Inscription | [ ] | 11/12/2026 | ETU 4191 |
| Connexion avec mot de passe haché | [ ] | 11/12/2026 | ETU 4222 |
| Déconnexion | [ ] | 11/12/2026 | ETU 4222 |
| Protection des pages selon le rôle | [ ] | 11/12/2026 | Les deux |
| Contrôle des droits sur chaque route | [ ] | 11/12/2026 | Les deux |

**Test de sécurité réalisé (exemple : changer l'identifiant dans l'adresse) et résultat :**

Test prévu : essayer d'ouvrir une page réservée au Gestionnaire avec un compte Utilisateur. L'application devra refuser l'accès.

**Durée estimée :** 3 h

---

## Étape 8 : Maquettes et retours visuels

- [ ] Croquis ou maquettes des écrans principaux ajoutés au dépôt
- [ ] Messages de succès et d'erreur présents
- [ ] État « liste vide » présent
- [ ] Indicateur de chargement ou retour après une action

**Décisions de design prises (couleurs, polices, composants) :** Style simple et chaleureux. Couleurs : crème `#F4E8D8`, caramel `#B87950` et chocolat `#4A2E24`. Prévoir un menu, des tableaux et des formulaires faciles à utiliser.

**Date prévue :** 09/12/2026 — **Durée estimée :** 2 h

---

## Étape 9 : Jalon de fin de séance

- [ ] Dépôt Git propre, avec un historique de commits lisible
- [ ] `README` expliquant comment installer et lancer le projet
- [ ] Base SQLite créée par script
- [ ] Liste des clients affichée depuis la base

**Adresse du dernier commit : À compléter après le premier push Git.**

**Date prévue :** 12/12/2026 — **Durée estimée :** 1 h

---

## Journal de séance

Une ligne par séance de travail.

| Date | Durée | Réalisé | Reste à faire | Blocages |
|---|---|---|---|---|
| 07/12/2026 | 1 h | Choix du contexte VANILA, des rôles et des technologies | Vérifier l'environnement et créer le dépôt Git | Versions PHP et Composer à vérifier |

---

## Répartition globale du travail

| Membre | Principales contributions |
|---|---|
| Membre 1 : alintsoa05 (ETU 4222) | Configuration FlightPHP, backend, SQLite/PDO, liste et détail des clients, pagination, connexion et déconnexion |
| Membre 2 : RALAIVAO Tiantsoa Melissa (ETU 4191) | Maquettes, interface, formulaires clients, inscription, gestion des produits et catégories |

---

## Bilan du binôme

**Points réussis :** Le contexte VANILA, les rôles, les principales entités et la répartition du travail sont définis.

**Difficultés principales du projet :** L'environnement et le dépôt Git restent à préparer. La base SQLite et les fonctionnalités doivent encore être développées.

**Notions apprises sur les fondamentaux du web (routes, données envoyées, accès à la base) :** Une route relie une adresse à un traitement. Le serveur vérifie les données reçues puis utilise PDO pour communiquer avec la base de données.

**Points à reprendre avec l'enseignant :** Vérifier les droits définis pour chaque rôle et le contenu attendu dans les maquettes.
