# Instructions du dépôt jaxaj-api-caisse

Complètent les instructions globales (français avec accents, un paragraphe sur une seule ligne). Le README décrit l'application pour un humain ; ce fichier dit ce qu'il faut savoir pour reprendre le travail.

## Rôle dans l'ensemble

Application « caisse » de l'outil de gestion JaXaJ MC. API Symfony seule ; l'écran est dans `../jaxaj-web-gestion` (`src/pages/Caisse.tsx`, `src/pages/caisse/*`, `src/pages/TableauDeBordCaisse.tsx`, `src/composants/DialogueComptage.tsx`, `src/api/caisse.ts`). Vue d'ensemble de tout l'outil : `../jaxaj-infra/README.md`.

## Décisions prises avec l'utilisateur (ne pas remettre en cause sans lui)

- Comptage **par coupures** (billets et pièces), pas par total seul ; défaut affiché de 50 € à 10 c, le reste à la demande, proposé d'emblée d'après le dernier comptage du chapitre.
- **Deux droits seulement** : `caisse:tenir[:chapitre]` et `caisse:admin[:chapitre]`. Pas de droit distinct pour les notes ni pour les caisses supplémentaires.
- Toute personne habilitée du chapitre peut **fermer** une caisse ouverte par une autre ; on garde les deux noms.
- Une caisse n'est pas rattachée à un événement de l'application des événements (écarté pour l'instant ; ajout possible plus tard sans rien perdre).
- Une seule caisse **normale** ouverte par chapitre (index unique partiel) ; les caisses `speciale` (bar, entrée, merch) sont réservées à l'administration.
- **Notes** : une note par personne **et par chapitre** (écarté : une note globale) ; tous ceux qui tiennent la caisse peuvent consommer, régler, annuler leurs lignes (écarté : un droit « notes » séparé) ; règle par défaut suiveur → full patch à fiche complète, les autres validés par l'administration, refus prioritaire, fiche incomplète = pas de crédit même validé, **sauf dérogation de l'administration pour une seule ouverture de caisse** (`credit_autorisation.derogation_caisse_id` = la caisse normale ouverte ; active tant qu'elle est ouverte, tombe à sa fermeture, ne lève pas un refus ; sans caisse ouverte, `derogation_en_attente` la rattache à la prochaine ouverture (`CaissesController::ouvrir`) ; décidé le 01/01/2027) ; **rien ne bloque** au plafond de 50 € (alerte seulement, à chaque ajout au-dessus du seuil de rappel, 45 € par défaut, personnalisable) ; boutons +2,50 € et +5 € ; règlement en totalité ou en partie, en espèces, dans une caisse ouverte.
- **Liste des notes triée par ordre alphabétique** du nom affiché, jamais par montant (le tri par solde déplaçait les lignes à chaque saisie ; animation ou tri différé écartés).
- **Annulation d'une ligne** : son auteur seul, tant que la caisse est ouverte ; l'administration à tout moment. Un collègue ne peut pas annuler la ligne d'un autre (l'ouvrir à tous les caissiers a été proposé et **refusé** le 01/01/2027). Les lignes annulées restent visibles, barrées, avec qui et quand.
- Le solde d'une note n'est **jamais stocké** : somme des lignes non annulées.
- À la fermeture : ventes de la soirée = espèces − règlements de notes + consommé à crédit.
- Parcours en quatre écrans (accueil, ouverture, soirée, clôture) ; l'état vient du serveur ; un seul chapitre → pas de hub ; rouge au-dessus du seuil, jaune à partir de 80 %. Nom affiché : le nom de route (surnom) s'il y en a un, sinon « prénom nom ».
- Pas encore : ventes au comptant, dépenses, autres moyens de paiement des notes.

## Architecture

- Schéma SQL `caisse` : `coupure` (référence), `caisse` (une ligne par ouverture, `fermee_le` vide tant qu'elle est ouverte), `comptage` (un à l'ouverture, un à la fermeture, `detail` jsonb `{"2000": 3}`, `total` recalculé par le serveur), `credit_autorisation` (décision `defaut|demande|autorise|refuse`, `seuil_rappel`), `note_ligne` (`consommation|reglement`, `annulee_le`).
- Les chapitres sont `annuaire.organisation` où `genre = 'association_jaxaj'`. L'éligibilité au crédit se lit dans les vues `annuaire.membre_credit` et `annuaire.fiche_credit` de `jaxaj-api-membres` (le rôle PostgreSQL `caisse` n'a pas accès aux tables personnelles).
- `Security/Utilisateur` reconstruit l'utilisateur depuis le JWT (`chapitres($role)` : null = tous, liste sinon ; `admin` emporte `tenir`). `Service/Comptage` valide et totalise ; `Service/Notes` calcule soldes et statuts.
- `ActiviteController` : flux d'événements d'une personne pour sa fiche (`par` : ce qu'elle a fait, `sur` : ce qui la concerne), lu dans `comptage`, `note_ligne` et `credit_autorisation` ; les noms viennent de `annuaire.fiche_credit`. Dans un test, tous les `now()` sont identiques : ne pas tester l'ordre des événements d'un même instant.
- Ordre des clés de `detail` : jsonb les réordonne, ne pas s'y fier dans les tests (`assertEquals`).

## Pièges

- **Migrations rejouables** : la CI applique `sql/migrations/*.sql` sur une base déjà créée par `01_schema.sql` ; une migration sans `if not exists` fait échouer la vérification (et donc le déploiement).
- Les tests se connectent à `caisse_test` : `.env.test.local` pointe sur la base `caisse` et Doctrine ajoute le suffixe `_test`. `bin/preparer-tests` recrée la base avec le schéma de `../jaxaj-api-membres` (les vues de crédit doivent y être).
- Dans une même transaction de test, `now()` est identique : l'ordre « dernier comptage » se départage par `fait_le desc, id desc`.
- Verrou consultatif (`pg_advisory_xact_lock`) autour de l'ajout d'une ligne de note, pour que deux règlements simultanés ne dépassent pas la note.
- Déploiement : si la caisse lit une nouvelle vue de `jaxaj-api-membres`, déployer membres, puis relancer l'étape 50 du serveur (droits), puis la caisse, puis l'interface (API avant interface).
- **Les tests et le développement local tournent en superutilisateur** : ils ne détectent pas un droit PostgreSQL manquant au rôle `caisse`. Une vue de membres qui appelle une fonction SQL (ex. `adhesion.tarif_applicable`) la fait exécuter avec les droits de la caisse : toute table que la fonction lit doit être accordée à `caisse` dans l'étape 50 (incident du 27/12/2026 : « permission denied for schema adhesion » sur `/api/notes`). Après tout changement des vues lues, vérifier en production avec `sudo -u postgres psql jaxaj` puis `set role caisse;` et un `select` complet sur la vue (pas un simple `count(*)`, qui n'évalue pas les colonnes).
- Les droits sont dans le jeton : après un changement, se reconnecter.

## Tablette et purge

La caisse se tient sur une tablette (voir le README de `jaxaj-web-gestion`, section « Tablette de caisse »). Un test en production se retire avec un script SQL à essai à blanc (`\if :valider`), lancé par l'utilisateur : supprimer les lignes de notes (`note_ligne`) puis les caisses du chapitre (les comptages partent en cascade), sans toucher à `credit_autorisation` ; ne jamais le relancer après une vraie soirée du chapitre (il viserait aussi ces données : filtrer alors sur la soirée de test).

## Local

Base `jaxaj_dev` (Postgres.app, port 5432, rôle `test`, binaires `/Applications/Postgres.app/Contents/Versions/15/bin`). Appliquer `sql/01_schema.sql` + `02_reference.sql` (ou les migrations) puis `cd api && APP_ENV=dev php -S 127.0.0.1:8003 -t public` avec `.env.local` : `DATABASE_URL="postgresql://test@127.0.0.1:5432/jaxaj_dev?serverVersion=15&charset=utf8"`. Le proxy Vite de `jaxaj-web-gestion` relaie `/caisse/api` vers 8003. Compte de test : `essai@jaxaj.local` (droit `caisse:admin` posé dans `compte.attribution`). Personnes de test (préfixe « Test ») et caisse d'hier ajoutées à la main dans `jaxaj_dev`.

## Travail avec l'utilisateur

Demander avant de pousser ; commits terminés par `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`, identité git `MaXo2` ; aucun secret dans le dépôt ; ordre de poussée habituel : membres → étape serveur éventuelle → caisse → gestion → infra. Quand on ouvre une page localhost dans son navigateur, donner aussi le compte et le mot de passe locaux.

## État et suite

Livré et déployé : ouverture/fermeture, caisses supplémentaires, notes à crédit, parcours en quatre écrans, tableau de bord. L'utilisateur va tester avec de vraies données et fera un retour. Pistes : ventes au comptant, dépenses, rattachement des soirées aux événements, autres moyens de paiement, export.
