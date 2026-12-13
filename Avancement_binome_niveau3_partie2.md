# Suivi d'avancement du binôme : niveau 3, partie 2 (confort et robustesse)

> Fichier à remplir au fil du projet et à rendre au format Markdown.
> Garder la structure telle quelle : remplacer uniquement les champs `…` et cocher les cases `[x]`.
> L'usage de l'IA est autorisé. Chaque usage se déclare dans la section « Usage de l'IA » et chaque code généré doit être compris, testé et expliqué par les deux membres.

## Identité du binôme

| Champ | Valeur |
|---|---|
| Membre 1 (nom, prénom) | alintsoa05 |
| ETU 1 (numéro étudiant du membre 1) | ETU 4222 |
| Membre 2 (nom, prénom) | TiantsoaMelissa |
| ETU 2 (numéro étudiant du membre 2) | ETU 4191 |
| Contexte choisi (gargote, papeterie, autre) | Pâtisserie artisanale à Antananarivo |
| Nom du projet | VANILA |
| Adresse du dépôt Git | https://github.com/TiantsoaMelissa/VANILA-4191-4222 |

**Légende des statuts :** `À faire` · `En cours` · `Terminé` · `Bloqué`

> Ce fichier ne décrit que les tâches réalisées par **ETU 4222 (alintsoa05)** lors de la séance du 13/12/2026. Les cases non cochées correspondent à des fonctions réellement non faites, pas à des oublis de remplissage.

---

## Prérequis : niveau 3, partie 1 validée

- [x] Mot de passe oublié fonctionnel (jeton expirant et à usage unique)
- [x] Vérification de l'adresse e-mail fonctionnelle
- [x] Journal des actions sensibles consultable par l'administrateur
- [x] Historique des changements de statut visible dans le détail d'une commande
- [ ] Les tests de sécurité de la partie 1 sont réussis

**Points de la partie 1 encore fragiles à corriger avant de continuer :**

Trois défauts trouvés au début de la séance, tous corrigés depuis :

1. **Aucune page n'était protégée.** `/dashboard`, `/clients`, `/users` et même le journal s'ouvraient sans être connecté, parce que `VanilaController::render()` attribuait par défaut le rôle `gestionnaire` à un visiteur anonyme. La traçabilité de la partie 1 était donc inutile : n'importe qui pouvait agir sans session.
2. **Le formulaire « Ajouter une catégorie » était une copie de celui des clients** (nom, téléphone, e-mail, mot de passe) et les écritures de catégories ne vérifiaient pas le jeton CSRF, contrairement aux clients et aux produits.
3. **Aucun envoi de mail réel** : les liens de vérification et de réinitialisation s'affichent à l'écran. C'est assumé pour le projet, mais ce n'est pas le comportement d'une vraie mise en ligne.

---

## Vue d'ensemble

| # | Étape | Statut | Date de fin |
|---|---|---|---|
| 1 | Corbeille et restauration | En cours | 13/12/2026 |
| 2 | Alertes du tableau de bord | En cours | 13/12/2026 |
| 3 | Préférences de l'utilisateur | En cours | 13/12/2026 |
| 4 | Gestion de la perte de connexion | En cours | 13/12/2026 |
| 5 | Contrôle qualité final | En cours | 13/12/2026 |
| 6 | Jalon final du niveau 3 et démonstration | À faire | … |

---

## Étape 1 : Corbeille et restauration

| Fonction | Fait | Date | Réalisé par (ETU 1, ETU 2 ou les deux) |
|---|---|---|---|
| Écran de la corbeille (éléments dont `deleted_at` est rempli) | [x] | 13/12/2026 | ETU 4222 |
| Restauration d'un élément | [x] | 13/12/2026 | ETU 4222 |
| Suppression définitive depuis la corbeille, réservée à l'administrateur | [ ] | … | … |
| Restauration et suppression définitive écrites dans le journal | [x] | 13/12/2026 | ETU 4222 |
| Règle appliquée aux données liées lors d'une restauration | [x] | 13/12/2026 | ETU 4222 |

**Comment je l'ai fait :**

- Migration `20261213170000_add_soft_delete_customers_categories.sql` : la colonne `deleted_at` n'existait que sur `products`, je l'ai ajoutée sur `customers` et `categories`, avec un index sur chacune des trois tables.
- La suppression d'un client et celle d'une catégorie faisaient un `DELETE`. Elles font maintenant un `UPDATE … SET deleted_at = …`. Toutes les listes et les fiches ont reçu un `WHERE deleted_at IS NULL`, sinon un élément supprimé continuait d'apparaître.
- Nouveau contrôleur `App\Controller\TrashController` et vue `app/views/trash/index.twig` : trois tableaux (produits, clients, catégories), la date de suppression, et pour chaque ligne un bouton « Restaurer » en `POST` avec jeton CSRF.
- Journal : j'ai ajouté l'action `RESTORE` dans `App\Utils\AuditLogger` (constante, libellé, liste des actions connues) ; les suppressions sont passées de `HARD_DELETE` à `SOFT_DELETE`.
- La suppression définitive n'est pas faite : rien ne sort de la corbeille pour l'instant, donc elle n'est pas journalisée non plus.

**Règle retenue pour les données liées (exemple : restaurer un client restaure-t-il ses commandes ?) et justification :**

J'ai retenu une règle par type de lien, avec à chaque fois la même question : « après la restauration, est-ce que l'élément est réellement visible et cohérent ? »

1. **Catégorie → ses produits : cascade dans les deux sens.** Supprimer une catégorie envoie ses produits à la corbeille avec **le même horodatage**. Restaurer la catégorie ne ramène que les produits qui portent cet horodatage exact. Un produit supprimé séparément avant reste dans la corbeille : il n'a rien à voir avec cette suppression. C'est l'horodatage qui sert de marque de la cascade, je n'ai pas eu besoin d'une colonne en plus.
2. **Produit → sa catégorie : restauration remontante.** Restaurer un produit dont la catégorie est encore à la corbeille restaure aussi la catégorie, parce que la liste des produits joint les catégories actives : sans ça le produit serait « restauré » mais invisible partout.
3. **Client → ses commandes : rien à restaurer.** Les commandes ne sont jamais supprimées avec le client, elles restent en base pour l'historique et le chiffre d'affaires. Restaurer le client rend simplement sa fiche visible à nouveau. Le journal enregistre le nombre de commandes rattachées, pour que la trace dise ce que la restauration a remis en circulation.

Conséquence pratique : un client qui a des commandes peut maintenant être supprimé, ce qui était refusé avant (erreur 409), puisque l'opération est réversible.

**Question à trancher et réponse du binôme : faut-il vider la corbeille automatiquement après un certain délai ? Pourquoi ?**

Non, pas dans ce projet, pour trois raisons.

D'abord, un vidage automatique supprime pour de bon sans que personne ne décide : sur une pâtisserie qui gère des commandes, effacer un client ou un produit par minuterie fait perdre une information que l'on ne peut plus retrouver. Ensuite, le volume ne le justifie pas : quelques dizaines de lignes par an ne pèsent rien dans SQLite, le seul argument pour un vidage serait la place, et il ne tient pas. Enfin, il faudrait un planificateur (`cron`) qui tourne en dehors de l'application, donc une pièce de plus à installer et à surveiller pour chaque mise en ligne.

Ce que je ferais plutôt : garder la corbeille sans limite et ajouter une **suppression définitive manuelle réservée à l'administrateur**, journalisée. La décision reste humaine et tracée. C'est la fonction non faite de l'étape 1.

---

## Étape 2 : Alertes du tableau de bord

| Fonction | Fait | Date | Réalisé par (ETU 1, ETU 2 ou les deux) |
|---|---|---|---|
| Alerte de stock bas, avec un seuil défini | [x] | 13/12/2026 | ETU 4222 |
| Alerte de commandes en retard | [x] | 13/12/2026 | ETU 4222 |
| Alertes affichées avec un texte et une icône, pas la couleur seule | [ ] | … | … |
| Lien de chaque alerte vers la liste filtrée correspondante | [ ] | … | … |
| Calcul des alertes réalisé côté base de données | [x] | 13/12/2026 | ETU 4222 |

**Comment je l'ai fait :**

- Nouvelle classe `App\Utils\DashboardAlerts` : toutes les requêtes du tableau de bord y sont rassemblées, le contrôleur ne fait plus que les assembler. Elle est injectée par Dice (enregistrée dans `app/config/services.php`), ce qui m'a permis de la tester seule, sans passer par une page.
- Le tableau de bord affichait des chiffres inventés en dur (128 clients, 46 commandes, 3 840 000 Ar) et une liste d'activité fictive. Tout vient maintenant de la base : clients actifs, commandes hors annulées, commandes en attente, chiffre d'affaires des commandes terminées, courbe des sept derniers jours et dernières commandes enregistrées. Le bandeau « Mode démonstration » a disparu de cette page.
- Les seuils sont dans `app/config/config.php` sous la clé `alerts` (et dans `config_sample.php`), pas dans le code : `low_stock_threshold`, `out_of_stock_threshold`, `late_order_grace_hours`, `max_rows`. Une valeur absente ou non numérique retombe sur la valeur par défaut de la classe.
- Chaque alerte affiche deux nombres : la liste tronquée à `max_rows` lignes, et le compteur complet dans la pastille, pour ne pas laisser croire qu'il n'y a que cinq produits concernés.
- Ce qui manque : les pastilles sont colorées avec un texte (« en rupture », « 3 restant(s) », « 26 h de retard »), donc l'information n'est pas portée par la couleur seule, mais il n'y a **pas encore d'icône** ; et les liens mènent à la fiche du produit ou de la commande, **pas à une liste filtrée**. Les deux cases restent décochées.

**Définitions retenues :**

- Seuil de stock bas (valeur fixe ou propre à chaque produit) : **valeur fixe, configurable**, 5 unités ou moins par défaut (`alerts.low_stock_threshold`). Un deuxième seuil, 0 par défaut (`alerts.out_of_stock_threshold`), distingue la rupture du stock bas dans l'affichage. J'ai écarté un seuil par produit : il faudrait une colonne en plus et un champ dans le formulaire, alors que tous les produits de la pâtisserie se fabriquent à la journée. Seuls les produits visibles et en vente comptent (`deleted_at IS NULL AND available = 1`) : alerter sur un produit retiré de la vente n'a pas de sens.
- Critère d'une commande en retard : **date de réception dépassée depuis plus que le délai de tolérance, et statut non terminal**. La tolérance est de 2 h par défaut (`alerts.late_order_grace_hours`), pour ne pas afficher en retard une commande à peine en retard. `TERMINEE` et `ANNULEE` sont exclues : une commande terminée n'est jamais en retard, une commande annulée non plus. Une commande sans date de réception n'entre pas dans l'alerte.

**Requête SQL de l'alerte de stock bas (à coller) :**

```sql
SELECT p.id, p.name, p.quantity, c.name AS category
FROM products p
LEFT JOIN categories c ON c.id = p.category_id AND c.deleted_at IS NULL
WHERE p.deleted_at IS NULL
  AND p.available = 1
  AND p.quantity <= ?          -- alerts.low_stock_threshold (5 par défaut)
ORDER BY p.quantity ASC, p.name ASC
LIMIT 5                        -- alerts.max_rows
```

Le compteur complet, affiché dans la pastille, utilise la même condition sans la limite :

```sql
SELECT COUNT(*) AS total
FROM products
WHERE deleted_at IS NULL AND available = 1 AND quantity <= ?
```

Et l'alerte des commandes en retard :

```sql
SELECT o.id, o.status, o.reception_date, c.username AS client
FROM orders o
LEFT JOIN customers c ON c.id = o.customer_id
WHERE o.status NOT IN ('TERMINEE', 'ANNULEE')
  AND o.reception_date IS NOT NULL
  AND o.reception_date < ?     -- maintenant moins la tolérance en heures
ORDER BY o.reception_date ASC
LIMIT 5
```

---

## Étape 3 : Préférences de l'utilisateur

| Fonction | Fait | Date | Réalisé par (ETU 1, ETU 2 ou les deux) |
|---|---|---|---|
| Table des préférences (par exemple `UserPreference`) ajoutée au schéma | [x] | 13/12/2026 | ETU 4222 |
| Choix de la langue (au moins deux langues pour les libellés principaux) | [ ] | … | … |
| Activation et désactivation des notifications | [ ] | … | … |
| Préférences enregistrées côté serveur | [x] | 13/12/2026 | ETU 4222 |
| Préférences retrouvées après déconnexion puis connexion depuis un autre navigateur | [x] | 13/12/2026 | ETU 4222 |

**Comment je l'ai fait :**

- Migration `20261213180000_create_user_preferences.sql` : table `user_preferences` (`user_id`, `preference_key`, `preference_value`, `updated_at`) avec un **index unique sur (`user_id`, `preference_key`)**. Une ligne par utilisateur et par préférence, donc aucun doublon possible même si le formulaire est envoyé deux fois.
- Classe `App\Utils\UserPreferences` : la liste des préférences et de leurs valeurs acceptées est une constante du code. Une clé inconnue ou une valeur hors liste est ignorée en silence, donc le formulaire ne peut pas écrire n'importe quoi en base ; et une valeur devenue invalide retombe sur la valeur par défaut à la lecture.
- Formulaire sur `/admin/profile` (route `POST /admin/profile/preferences`, jeton CSRF vérifié). La page affichait un nom et un e-mail inventés avec des boutons « disponible après intégration backend » : elle affiche maintenant l'identifiant et le rôle réels de la session.
- Trois préférences, choisies parce qu'elles **changent vraiment l'affichage** : produits par page (8/12/24, utilisé par la pagination de `/admin/products`), tri par défaut des produits (utilisé quand aucun tri n'est demandé dans l'URL), affichage des alertes du tableau de bord (oui/non).
- Enregistrement côté serveur : dans la base, pas dans la session ni dans le navigateur. C'est ce qui fait qu'elles suivent l'utilisateur. Vérifié de deux façons : un test automatisé (`tests/Unit/UserPreferencesTest.php`, 8 cas) et à la main en relançant la page après reconnexion, puis en lisant directement la table.
- Non fait : **le choix de la langue** (il faudrait sortir tous les textes des gabarits, c'est le gros morceau de l'étape) et **les notifications**. Le réglage « alertes du tableau de bord » est un réglage d'affichage, je ne le compte pas comme une gestion de notifications.

**Organisation retenue pour les textes traduits (fichiers de langue, tableau, autre) et justification :**

Pas encore en place. Ce que je retiens pour la suite, après avoir regardé le projet : **un fichier de langue par langue** (`app/lang/fr.php`, `app/lang/mg.php`) renvoyant un tableau `clé => texte`, une classe `Translator` injectée comme les autres services, et une fonction Twig `t('…')` appelée dans les gabarits. La langue choisie viendrait de `user_preferences`, donc du même mécanisme que les trois préférences déjà faites.

Pourquoi des fichiers plutôt qu'une table : les textes de l'interface ne changent pas à l'exécution, les mettre en base ajouterait une requête par page sans rien apporter, et un fichier se relit dans une revue de code. Le travail n'est pas dans la mécanique, qui est simple, mais dans le passage de **tous** les gabarits en clés — c'est pour ça que l'étape n'est pas faite.

---

## Étape 4 : Gestion de la perte de connexion

| Fonction | Fait | Date | Réalisé par (ETU 1, ETU 2 ou les deux) |
|---|---|---|---|
| Message clair lorsqu'une requête échoue faute de réseau | [ ] | … | … |
| Saisie du formulaire conservée après l'échec | [ ] | … | … |
| Bouton pour réessayer | [ ] | … | … |
| Détection de l'état en ligne ou hors ligne | [ ] | … | … |
| Aucun doublon créé lorsque l'utilisateur réessaie | [x] | 13/12/2026 | ETU 4222 |

**Comment je l'ai fait :**

Je n'ai traité que le **côté serveur** de cette étape : empêcher qu'un nouvel essai laisse des doublons derrière lui. Le côté navigateur (message hors ligne, saisie conservée, bouton réessayer, détection en ligne/hors ligne) n'est pas commencé : il demande du JavaScript que le projet n'a pas encore.

- **Renvoi du lien de vérification.** Nouvelle route `POST /user/renvoyer-verification` et formulaire sur la page de connexion client. La méthode `issueVerificationToken()` de `CustomerAuthController` **supprime d'abord la demande en attente** du client, puis insère la nouvelle. Résultat : une seule ligne non vérifiée par client quel que soit le nombre d'essais, et l'ancien lien cesse de fonctionner dès qu'un nouveau est émis. L'inscription utilise la même méthode, donc la règle est au même endroit pour les deux chemins.
- **Même réponse pour tout le monde.** Le message affiché est identique que l'adresse existe, soit déjà vérifiée, ou n'existe pas du tout : le formulaire ne dit pas qui est inscrit. Un compte déjà vérifié ne reçoit aucun nouveau lien.
- **Mot de passe oublié.** La demande de réinitialisation supprimait déjà les demandes en attente avant d'en créer une ; j'ai gardé ce comportement et documenté l'invariant dans le code, pour que les deux chemins se lisent pareil.
- **Préférences.** Le même raisonnement s'applique : index unique `(user_id, preference_key)` et écriture en `UPDATE` puis `INSERT` seulement si la ligne manque, donc renvoyer le formulaire trois fois laisse une seule ligne.

**Méthode du test (par exemple coupure du réseau dans les outils du navigateur) et résultat :**

Je n'ai pas coupé le réseau dans le navigateur, puisque la partie navigateur n'est pas faite. J'ai testé le point que j'ai traité, le doublon, de deux manières.

1. **À la main, avec `curl` sur l'application qui tourne :** inscription d'un compte de test, puis trois renvois du lien de vérification de suite. Après chaque renvoi j'ai compté les lignes de `customer_email_verifications` pour ce client : **1 ligne à chaque fois**, avec une empreinte de jeton différente — la demande est remplacée, pas ajoutée. Puis j'ai suivi le dernier lien reçu : la vérification passe, la connexion fonctionne. Même essai avec une adresse inconnue : aucune écriture en base. Les comptes de test ont été supprimés après la vérification.
2. **Par des tests automatisés** (`tests/Unit/CustomerAuthControllerTest.php`, 6 cas) : quatre renvois à la suite laissent une seule ligne, l'ancienne empreinte a disparu, un compte déjà vérifié ne reçoit rien, une adresse inconnue n'écrit rien, un envoi sans jeton CSRF est refusé en 403, une adresse invalide est rejetée avant toute écriture.

**Explication en 3 lignes : pourquoi un nouvel essai peut créer un doublon et comment l'éviter :**

Quand le réseau coupe, la requête est souvent **déjà arrivée au serveur** : c'est seulement la réponse qui s'est perdue. L'utilisateur, qui ne voit rien venir, renvoie le formulaire, et le serveur exécute une deuxième fois une action qu'il a déjà faite — d'où deux lignes, deux jetons valides, deux commandes.
Pour l'éviter, il ne faut pas compter sur le navigateur mais rendre l'opération **répétable sans effet supplémentaire** côté serveur : une contrainte d'unicité en base, et une écriture qui remplace au lieu d'ajouter (supprimer la demande en attente avant d'insérer, ou `UPDATE` puis `INSERT` si rien n'a été mis à jour).
Ainsi, le dixième essai laisse exactement le même état que le premier, et l'utilisateur peut réessayer sans rien casser.

---

## Étape 5 : Contrôle qualité final

- [x] Aucun secret (mot de passe, clé, identifiant de messagerie) dans le dépôt Git
- [x] Droits vérifiés sur chaque route, y compris les nouvelles (corbeille, journal, préférences)
- [x] Base SQLite recréée de zéro à partir des scripts, sans erreur
- [ ] Parcours principaux relus par le binôme sur téléphone et sur ordinateur
- [ ] Liste des fonctions non terminées, avec leur état, rédigée dans le `README`
- [x] (Optionnel) Tests automatisés sur les parcours critiques

**Comment je l'ai vérifié :**

- **Secrets :** `.env`, `app/config/config.php` et `database.sqlite` sont dans `.gitignore` ; `git ls-files` ne montre que `.env.example`, qui ne contient que des noms de variables. Aucun mot de passe en clair dans le code ; les mots de passe sont des empreintes `password_hash()`, et `AuditLogger` refuse d'écrire dans le journal une quinzaine de clés sensibles (mot de passe, jeton, CSRF…).
- **Droits sur chaque route :** c'est la plus grosse correction de la séance. Les pages de gestion sont passées derrière `App\Middleware\AuthMiddleware` (session de personnel exigée), le journal garde en plus `AdminMiddleware` (rôle administrateur), et l'espace client est fermé par `CustomerMiddleware`. J'ai aussi supprimé le repli permissif qui donnait le rôle `gestionnaire` à un visiteur anonyme. Vérifié route par route avec `curl` (anonyme, personnel, client) et par des tests automatisés sur les trois gardes.
- **Base recréée de zéro :** `php runway migrate` sur un fichier SQLite vide applique les **10 migrations** sans erreur. Chaque migration a sa paire MySQL quand la syntaxe diffère.
- **Tests automatisés :** **138 tests, 486 assertions, tous verts**, et **PHPStan niveau 8 sans erreur**. J'ai ajouté des tests sur la corbeille et ses cascades, les alertes et leurs seuils, les préférences, le renvoi sans doublon, les trois gardes d'accès, les redirections des anciennes adresses et le catalogue client.
- **Non fait :** la relecture à deux sur téléphone et ordinateur (à faire avec TiantsoaMelissa), et la liste des fonctions non terminées dans le `README` — le `README` décrit les deux espaces et l'installation, mais pas encore cette liste.

**Faiblesses connues du projet, expliquées honnêtement :**

1. **Aucun e-mail n'est envoyé.** Les liens de vérification et de réinitialisation s'affichent à l'écran. C'est pratique pour une démonstration, mais ça veut dire que la vérification d'adresse ne prouve rien : celui qui s'inscrit voit le lien, même avec l'adresse de quelqu'un d'autre.
2. **Pas de limite au nombre d'essais.** Ni sur la connexion, ni sur le renvoi de lien. Les échecs sont journalisés, mais rien ne ralentit un essai de mots de passe en série.
3. **Pas de suppression définitive.** La corbeille se remplit sans jamais pouvoir être vidée ; c'est volontaire pour l'instant, mais incomplet.
4. **Pas de traduction, pas de gestion hors ligne.** Les deux étapes les plus visibles de cette partie 2 restent à faire côté interface.
5. **Les pages `/admin/users` sont encore de la démonstration** : la liste et le formulaire d'ajout d'utilisateur ne sont pas branchés à la base ; un compte de personnel se crée en ligne de commande (`php runway user:create`). Seul le changement de rôle est réel.
6. **Les alertes ne renvoient pas vers des listes filtrées** et n'ont pas d'icône, comme indiqué à l'étape 2.
7. **Le tri alphabétique de SQLite ignore les accents** (« Éclair » passe après « Forêt noire ») : sans extension ICU, l'ordre suit les octets UTF-8. Visible dans le catalogue.
8. **L'environnement de test est particulier :** le PHP de ma machine n'a pas `pdo_sqlite` et l'image `php:8-alpine` du `docker-compose.yml` n'a pas `mbstring`. Sans `pdo_sqlite`, 20 tests sont ignorés au lieu d'échouer — il faut une image qui a les deux pour voir la suite complète.

---

## Étape 6 : Jalon final du niveau 3 et démonstration

- [x] Dépôt Git propre, avec un historique de commits lisible
- [ ] `README` à jour (installation, lancement, comptes de démonstration)
- [ ] `schema.sql` et `seed.sql` à jour
- [ ] Note de recherche complète, sources incluses

**Précisions :**

- Historique : un commit par thème, message en une phrase qui dit ce que le commit change (corbeille, alertes, préférences, renvoi sans doublon, séparation des espaces).
- `README` : la section « Frontend VANILA » décrit les deux espaces, les adresses et les gardes d'accès, et l'installation est à jour. Il manque les **comptes de démonstration** et la liste des fonctions non terminées, donc la case reste décochée.
- Le projet n'a **pas** de `schema.sql` ni de `seed.sql` : le schéma vit dans `migrations/` (10 fichiers appliqués par `php runway migrate`, avec leur équivalent MySQL). À voir avec l'enseignant si un `schema.sql` est attendu en plus.
- Note de recherche : partie commune du binôme, pas touchée pendant cette séance.

**Scénario de démonstration du niveau 3 réalisé sans erreur :**

- [ ] Demander la réinitialisation d'un mot de passe et suivre le lien reçu
- [x] Vérifier une adresse e-mail à l'inscription
- [ ] Changer le statut d'une commande et consulter son historique
- [x] Supprimer un élément, le retrouver dans la corbeille, puis le restaurer
- [x] Montrer une alerte de stock bas et suivre son lien vers la liste filtrée
- [ ] Changer la langue et vérifier qu'elle est conservée après reconnexion
- [x] Consulter le journal en tant qu'administrateur et y retrouver les actions précédentes
- [ ] Simuler une perte de connexion pendant un envoi de formulaire

Ce que j'ai réellement déroulé pendant la séance : inscription d'un compte client, renvoi puis clic du lien de vérification, connexion au catalogue ; suppression d'une catégorie avec ses produits, puis restauration en vérifiant qu'un produit supprimé avant n'est pas revenu ; affichage de l'alerte de stock bas sur le tableau de bord (mais son lien mène à la fiche du produit, pas à une liste filtrée) ; ouverture du journal en administrateur. Les quatre autres points ne sont pas démontrables en l'état : la langue et la perte de connexion ne sont pas faites, et la réinitialisation de mot de passe comme l'historique de statut n'ont été vérifiés que par les tests automatisés, pas déroulés à l'écran.

**Adresse du dernier commit :** https://github.com/TiantsoaMelissa/VANILA-4191-4222/commit/d342feb — « Separe l'espace du personnel sous slash admin et l'espace client sous slash user » (13/12/2026). Les commits de la séance ne sont pas encore poussés sur le dépôt distant.

---

## Usage de l'IA

Une ligne par usage significatif (génération de code, correction d'erreur, explication, idée de conception).

| Étape | Outil utilisé | Demande faite (résumée) | Vérification effectuée | Modifications apportées au résultat |
|---|---|---|---|---|
| Prérequis | Claude Code (Claude Opus 5) | Comprendre pourquoi le tableau de bord s'ouvre sans connexion et pourquoi « Ajouter une catégorie » montre un formulaire client | Lu le code indiqué (`VanilaController::render()`, `categories/form.twig`) et reproduit les deux bugs avec `curl` avant de corriger | Diagnostic juste ; j'ai décidé moi-même de fermer les routes par un middleware plutôt que de corriger seulement le rôle par défaut |
| 1 | Claude Code (Claude Opus 5) | Écrire la corbeille, les migrations `deleted_at` et la règle de restauration des données liées | Testé le cycle complet sur l'application (suppression d'une catégorie, cascade, restauration sélective) + 6 tests automatisés | J'ai imposé la règle de l'horodatage partagé pour distinguer les produits partis en cascade de ceux supprimés séparément |
| 2 | Claude Code (Claude Opus 5) | Écrire les requêtes de stock bas et de commandes en retard, et sortir les seuils du code | Comparé les résultats affichés avec le contenu de la base, puis 8 tests sur les seuils et les cas limites | Ajouté la distinction rupture / stock bas, le compteur complet à côté de la liste tronquée, et le repli sur la valeur par défaut quand la configuration est invalide |
| 3 | Claude Code (Claude Opus 5) | Table des préférences et formulaire sur le profil | Trois envois successifs du formulaire en vérifiant qu'une seule ligne existe en base, plus 8 tests | Choisi des préférences réellement branchées (pagination, tri, alertes) plutôt que des réglages décoratifs ; valeurs hors liste ignorées |
| 4 | Claude Code (Claude Opus 5) | Renvoyer le lien de vérification sans créer de doublon | Quatre renvois de suite avec comptage des lignes et comparaison des empreintes de jetons, plus 6 tests | Imposé la même réponse pour une adresse connue et inconnue, pour ne pas révéler qui est inscrit |
| 5 | Claude Code (Claude Opus 5) | Séparer l'espace du personnel (`/admin`) de l'espace client (`/user`) | Testé chaque route en anonyme, en personnel et en client ; 17 tests sur les gardes et les redirections | Demandé des redirections depuis les anciennes adresses pour ne pas casser les liens déjà partagés, et une vraie coquille visuelle pour le client au lieu du menu d'administration |

**Un exemple où la réponse de l'IA était fausse ou inadaptée, et la façon de le repérer :**

Deux exemples concrets de la séance.

1. **Des fonctions qui n'existent pas dans l'environnement.** Pour fabriquer les initiales affichées en haut de page, le code généré utilisait `mb_strtoupper()` et `mb_substr()`. Ces fonctions viennent de l'extension `mbstring`, absente de l'image `php:8-alpine` du projet : la page aurait planté en erreur fatale chez n'importe qui utilisant `docker compose up`. Repéré en listant les extensions du conteneur (`php -m`) au lieu de supposer. Remplacé par `preg_match('/^./u', …)` suivi de `strtoupper()`, qui isole le premier caractère UTF-8 complet sans dépendre d'une extension.
2. **Une attente de test écrite au hasard.** Un test du catalogue attendait les produits dans l'ordre `['Éclair', 'Forêt noire']`. Le test a échoué : SQLite trie sur les octets UTF-8, donc « Éclair » passe **après** « Forêt noire ». C'était le test qui avait tort, pas le code. Repéré parce que la suite est lancée à chaque étape — sans elle, j'aurais « corrigé » une requête qui marchait très bien.

La leçon commune : l'IA écrit du code plausible pour un environnement moyen, pas pour **celui du projet**. Ce qui rattrape ces erreurs, c'est de lancer le code et les tests, pas de relire en se disant que ça a l'air correct.

**Une notion comprise grâce à l'IA et expliquée ici avec les mots du binôme :**

**Pourquoi réessayer peut créer un doublon, et ce que veut dire « rendre une opération répétable ».**

Je croyais qu'un échec réseau voulait dire « rien ne s'est passé ». C'est faux : la requête peut très bien être arrivée au serveur, avoir été exécutée, et seule la réponse s'être perdue en route. Du point de vue de l'utilisateur, l'écran ne bouge pas, donc il recommence — et le serveur fait une deuxième fois ce qu'il avait déjà fait.

La conséquence, c'est qu'on ne peut pas régler le problème dans le navigateur : désactiver un bouton ou afficher un message ne protège que l'utilisateur distrait, pas la requête déjà partie. Il faut que l'opération, répétée dix fois, laisse **le même état** qu'au premier coup. Deux outils suffisent : une **contrainte d'unicité** en base, qui empêche physiquement la deuxième ligne, et une écriture qui **remplace au lieu d'ajouter** — supprimer la demande en attente avant d'insérer la nouvelle, ou tenter un `UPDATE` et n'insérer que s'il n'a rien touché.

C'est exactement ce que j'ai appliqué deux fois : une seule demande de vérification en attente par client, et une seule ligne par préférence grâce à l'index unique `(user_id, preference_key)`.

---

## Journal de séance

Une ligne par séance de travail.

| Date | Durée | Réalisé | Reste à faire | Blocages |
|---|---|---|---|---|
| 13/12/2026 | ≈ 2 h 30 | Correction des trois défauts de la partie 1 (pages non protégées, formulaire de catégorie, CSRF des catégories) ; corbeille avec restauration et règles de cascade ; alertes de stock bas et de commandes en retard avec seuils configurables ; préférences enregistrées en base ; renvoi du lien de vérification sans doublon ; séparation de `/admin` et `/user` ; 138 tests et PHPStan niveau 8 au vert | Suppression définitive réservée à l'administrateur ; icônes et liens filtrés sur les alertes ; choix de la langue ; gestion de la perte de connexion côté navigateur ; comptes de démonstration et liste des fonctions non terminées dans le `README` ; relecture à deux sur téléphone | `pdo_sqlite` absent du PHP de la machine et `mbstring` absent de l'image Docker du projet : il a fallu construire une image de test contenant les deux pour lancer la suite complète |

---

## Répartition du travail pour la partie 2

| Membre | Principales contributions |
|---|---|
| Membre 1 (ETU 1) — alintsoa05 | Contrôle d'accès et séparation des deux espaces (`/admin`, `/user`) ; corbeille et règles de restauration des données liées ; alertes du tableau de bord et seuils de configuration ; préférences utilisateur en base ; renvoi du lien de vérification sans doublon ; tests automatisés (138) et analyse statique niveau 8 ; mise à jour du `README` |
| Membre 2 (ETU 2) — TiantsoaMelissa | … |

---

## Bilan final du projet

**Points réussis :** L'application est fermée correctement : plus une seule page de gestion accessible sans session, deux espaces étanches, et un journal qui enregistre réellement qui a fait quoi. La corbeille fonctionne avec des règles de données liées réfléchies, pas seulement un drapeau `deleted_at` posé sur une table. Le tableau de bord ne ment plus : tous ses chiffres viennent de la base. Et la suite de tests, passée de 88 à 138 cas avec PHPStan au niveau 8, permet de modifier le code sans croiser les doigts — c'est elle qui a rattrapé la moitié de mes erreurs.

**Difficultés principales du projet :** Deux de nature différente. D'abord l'environnement : extensions PHP manquantes sur la machine comme dans le conteneur, ce qui donne des tests silencieusement ignorés et du code qui plante seulement chez les autres. Ensuite la cohérence : renommer les adresses en deux espaces a touché une quarantaine de fichiers (gabarits, redirections, tests), et le moindre lien oublié faisait sortir l'utilisateur de son espace. C'est là que les tests et une vérification route par route ont servi le plus.

**Notions apprises sur les fondamentaux du web (routes, données envoyées, accès à la base) :** Qu'une route n'est pas seulement une adresse mais aussi une **autorisation** : tant que personne ne vérifie la session, un préfixe `/admin` ne protège rien, et c'est le middleware qui fait la porte. Que les données envoyées ne sont jamais fiables : jeton CSRF sur chaque écriture, requêtes toujours paramétrées, et une liste blanche de valeurs acceptées pour les préférences plutôt que d'écrire ce qui arrive. Et qu'une base doit porter elle-même ses règles — un index unique empêche un doublon que le code oubliera un jour de vérifier.

**Évolution de la façon de travailler avec l'IA entre le niveau 1 et le niveau 3 :** Au niveau 1, je demandais du code et je le collais s'il tournait. Au niveau 3, je demande un diagnostic ou une proposition, puis je vérifie dans le code du projet, je lance les tests, et je tranche les décisions moi-même : la règle de cascade de la corbeille, le choix de préférences réellement branchées, la même réponse pour une adresse connue ou inconnue. L'IA va vite et écrit du code plausible, mais elle ne connaît pas l'environnement du projet — les deux erreurs du jour viennent exactement de là. C'est en lançant le code, pas en le relisant, qu'on les voit.

**Points à reprendre avec l'enseignant :** Un `schema.sql` et un `seed.sql` sont-ils attendus alors que le schéma vit dans `migrations/` ? Comment démontrer la vérification d'adresse et la réinitialisation de mot de passe sans envoi de mail réel — un serveur de test local est-il accepté ? La séparation `/admin` et `/user` est-elle la bonne lecture de l'énoncé, ou un seul espace avec des rôles suffisait-il ? Et pour l'étape 4, jusqu'où faut-il aller côté navigateur sans framework JavaScript dans le projet ?
