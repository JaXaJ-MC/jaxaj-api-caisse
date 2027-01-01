# Caisse JaXaJ MC

La caisse des soirées du club : **ouvrir** la caisse en début de soirée (comptage des espèces), tenir les **notes à crédit** pendant la soirée, **fermer** la caisse en fin de soirée (nouveau comptage), puis suivre le tout dans des **tableaux de bord** par chapitre et globaux. Pensée pour le téléphone (ou la tablette) : l'écran est dans `jaxaj-web-gestion`, sous `/caisse`.

Cette application est l'une de celles de l'outil de gestion JaXaJ MC (comptes, membres, événements, caisse, interface, calendrier). Elle n'a ni comptes ni mots de passe à elle : elle accepte les jetons de `jaxaj-api-comptes` et lit l'annuaire de `jaxaj-api-membres` (les chapitres, les personnes, leur niveau d'adhésion). Symfony 7.4 LTS, PHP 8.4, PostgreSQL (schéma `caisse`, à côté de l'annuaire).

## Principes

- Une soirée commence en fin de journée et peut finir le lendemain matin : une caisse est identifiée par son ouverture (jour de Paris), pas par une date de fin.
- **Une seule caisse normale ouverte par chapitre** : c'est la règle de base, tenue par la base de données elle-même (index unique), pas seulement par l'écran. Les chapitres sont les organisations `association_jaxaj` de l'annuaire (la mère, le Béarn, l'Euskadi, Productions).
- Une caisse « **supplémentaire** » (bar, entrée, merch d'un événement) s'ajoute à la caisse normale. Seule l'administration peut l'ouvrir ; elle porte un nom.
- On ne tient que la caisse de son chapitre. N'importe quelle personne habilitée du chapitre peut fermer une caisse, pas forcément celle qui l'a ouverte ; les deux noms sont gardés.
- Le comptage dit combien de chaque billet ou pièce (de 200 € à 1 centime) ; le serveur recalcule le total, jamais le client. Tous les montants sont des **centimes entiers**.
- La recette en espèces d'une soirée est le fonds de fermeture moins le fonds d'ouverture, sur les caisses fermées.

## Limites

- La caisse ne connaît que les **comptages** et les **notes**. Les ventes au comptant ne sont pas saisies au bar, et les dépenses ne sont pas déduites : la recette est brute. Suivre les ventes et les dépenses est une étape ultérieure.
- Les règlements de notes se font en **espèces seulement**, dans une caisse ouverte.
- Une note appartient à un chapitre : un invité d'un autre chapitre a une note à part, et le plafond vaut par chapitre.
- Une fois une caisse fermée, seule l'administration peut corriger un comptage ou annuler une ligne de note.

## Utilisation

Quatre écrans, chacun à son adresse. L'état de la caisse vient du serveur, pas du chemin suivi : après un rechargement du téléphone ou de la tablette, on reprend là où l'on en est.

1. `/caisse/{chapitre}` — accueil : dernière fermeture (ce qu'on doit retrouver en caisse), notes en cours (total et nombre de personnes), bouton « Ouvrir la caisse » ou « Reprendre la soirée ». Après une fermeture, il affiche le résultat de la soirée. L'administration y trouve le tableau de bord et les caisses supplémentaires.
2. `/caisse/{chapitre}/ouverture` — comptage du fonds de caisse. Il part des billets et pièces de la dernière fermeture et affiche l'écart en direct. De 50 € à 10 centimes par défaut ; les 200 €, 100 € et pièces de 5, 2 et 1 centime s'ajoutent à la demande, et sont proposés d'emblée s'il y en avait au dernier comptage.
3. `/caisse/{chapitre}/soiree` — l'écran de la soirée : les notes du chapitre, avec sur chaque ligne **+2,50 €**, **+5 €** et **Payer** (en totalité ou en partie). Rouge au-dessus du seuil de rappel de la personne, jaune à partir de 80 % de ce seuil. Un bouton « Clôturer », avec confirmation, mène au comptage de fin.
4. `/caisse/{chapitre}/cloture` — comptage de fin, parti du fonds d'ouverture (on ajuste avec + et −), avec le poids des notes ; une confirmation est demandée si la soirée n'a rien rapporté. Puis retour à l'écran 1.

```mermaid
flowchart TD
    A["Accueil du chapitre<br>/caisse/chapitre"] -->|aucune caisse ouverte| B["Ouverture<br>comptage du fonds de caisse"]
    B -->|caisse ouverte| C["Soirée<br>notes : +2,50 €, +5 €, Payer"]
    A -->|caisse déjà ouverte : Reprendre| C
    C -->|Clôturer, après confirmation| D["Clôture<br>comptage de fin"]
    D -->|caisse fermée| A
    A -.->|administration| E["Tableau de bord"]
    A -.->|administration| F["Caisses supplémentaires"]
```

Une personne qui ne tient qu'un chapitre arrive directement à l'écran 1. Qui en tient plusieurs voit d'abord la liste de ses chapitres (avec les dernières soirées).

### Notes à crédit

Pendant qu'une caisse est ouverte, certaines personnes consomment à crédit. Une note par personne **et par chapitre** ; le solde est la somme des consommations moins les règlements non annulés, jamais stocké.

- **Qui y a droit** : par défaut, les membres du chapitre de **suiveur à full patch** (adhésion en cours) **à fiche complète**. Les autres doivent être validés par l'administration ; un refus l'emporte sur la règle par défaut ; une fiche incomplète n'ouvre aucun crédit, même validée, **sauf dérogation** : l'administration peut ouvrir le crédit à une personne « pour cette soirée seulement », même sur une fiche incomplète. Le bouton « Autoriser le crédit » d'une fiche incomplète devient « Autoriser le crédit temporairement » (l'autorisation permanente n'aurait aucun effet). La dérogation s'attache à la caisse ouverte à ce moment-là ; accordée alors qu'aucune caisse n'est ouverte, elle attend et s'attache à la prochaine ouverture du chapitre. Elle prévaut sur la règle et sur la fiche incomplète, ne lève pas un refus, et tombe toute seule à la fermeture de la caisse (`PUT /api/notes/autorisations` avec `derogation: true`, `false` pour la retirer). Le caissier peut demander la validation d'une personne ; l'administration autorise, refuse ou remet la règle par défaut, et peut régler le **seuil de rappel** d'une personne (20 € pour untel).
- **Rien ne bloque** : l'écran alerte à chaque ajout qui porte la note au-dessus du seuil de rappel (45 € par défaut) et plus fort au-dessus du plafond de 50 €, pour éviter le papier et le crayon sur le côté.
- La liste des personnes est toujours **par ordre alphabétique** du nom affiché (surnom, sinon « prénom nom ») : un tri par montant faisait sauter les lignes à chaque saisie (décidé le 01/01/2027). Les notes élevées se repèrent à leur couleur.
- Une ligne saisie par erreur s'annule : son auteur seul, tant que la caisse est ouverte (un collègue ne peut pas annuler les lignes d'un autre), sinon l'administration. L'écran demande une confirmation ; la ligne annulée reste dans l'historique, barrée, avec qui l'a annulée et quand, et ne compte plus dans le solde.
- **À la fermeture** : consommé à crédit pendant la soirée (pas dans la caisse), règlements encaissés (dans la caisse), total encore dû au chapitre. Ventes de la soirée = espèces − règlements + consommé à crédit.

### Sur la fiche d'une personne

La fiche (dans `jaxaj-web-gestion`) affiche aux administrateurs de la caisse, pour chaque chapitre administré, le crédit de la personne, sa note en cours et ses réglages (autoriser, refuser, règle par défaut, seuil de rappel), et reprend son activité dans la caisse dans sa traçabilité.

### Tableau de bord (administration)

`/caisse/tableau-de-bord`, par année : recettes, moyenne et meilleure soirée, caisses encore ouvertes, au total et par chapitre, et par mois. Côté notes : dû aujourd'hui, consommé et réglé sur la période, évolution de la dette fin de mois, plus grosses notes avec leur ancienneté.

## Droits (dans le jeton de `jaxaj-api-comptes`)

| Droit | Permet |
|---|---|
| `caisse:tenir[:chapitre]` | ouvrir et fermer la caisse normale de son chapitre, tenir les notes (consommer, régler, annuler ses lignes) |
| `caisse:admin[:chapitre]` | en plus : caisses supplémentaires, corriger un comptage, annuler une ligne, décider des crédits et des seuils, tableau de bord |

Sans chapitre (UUID de l'organisation), le droit vaut pour tous les chapitres. Les droits sont dans le jeton : après un changement, la personne doit se reconnecter. Ils se donnent depuis la fiche d'un compte, dans « Modifier les droits ».

## Paramétrage

- **Billets et pièces** : table `caisse.coupure` (`sql/02_reference.sql`), valeurs en centimes.
- **Seuil de rappel (45 €) et plafond (50 €)** : constantes de `api/src/Service/Notes.php`. Le seuil se personnalise par personne depuis l'écran des notes.
- **Règle par défaut du crédit** : suiveur, observateur ou full patch, définie dans la vue `annuaire.membre_credit` de `jaxaj-api-membres`. La complétude d'une fiche est celle de l'écran des membres (vue `annuaire.fiche_credit`, qui répète le fragment SQL de `Completude.php` ; un test de `jaxaj-api-membres` vérifie qu'il reste identique).
- **Base** : `DATABASE_URL` (rôle `caisse`, qui ne lit de l'annuaire que le nom et les couleurs des chapitres et les deux vues ci-dessus), `JWT_PUBLIC_KEY` (clé publique de `jaxaj-api-comptes`). Les secrets de production sont posés par `jaxaj-infra`, jamais dans ce dépôt.

## API

Toutes les routes sont sous `/api` et demandent un jeton. En production : `https://jaxaj.maxo2.eu/caisse/api/…`. La documentation interactive est à `/api/docs`.

| Chemin | Opérations | Remarques |
|---|---|---|
| `/api/coupures` | lecture | les billets et pièces à compter |
| `/api/chapitres` | lecture | les chapitres où l'on tient la caisse : caisses ouvertes, dernière fermeture, dernier comptage, notes en cours |
| `/api/caisses` | liste, création | `?chapitre=`, `?etat=ouverte\|fermee`, `?limite=` ; création = ouverture `{chapitre, detail, libelle?, commentaire?, speciale?, nom?}` (409 si une caisse normale est déjà ouverte) |
| `/api/caisses/{id}` | lecture | avec ouverture, fermeture, recettes, consommé à crédit, règlements |
| `/api/caisses/{id}/fermeture` | création | `{detail, commentaire?}` |
| `/api/caisses/{id}/comptages/{ouverture\|fermeture}` | modification | correction (administration) |
| `/api/notes` | lecture | `?chapitre=&q=` : les personnes (règle par défaut, validées, avec une note) ou la recherche, avec solde et statut |
| `/api/notes/personnes/{id}` | lecture | `?chapitre=` : solde, statut, lignes |
| `/api/notes/consommation`, `/api/notes/reglement` | création | `{caisse, personne, montant}` en centimes ; règlement `{…, tout: true}` |
| `/api/notes/lignes/{id}` | suppression | annule une ligne |
| `/api/notes/demande`, `/api/notes/autorisations` | création, lecture, modification | demande de validation ; décisions et seuils (administration) |
| `/api/personnes/{id}/activite` | lecture | `?limite=20` (sans limite : tout) : ce que la personne a fait dans la caisse (ouvertures, fermetures, notes ajoutées, règlements) et ce qui la concerne (notes, décisions de crédit), du plus récent au plus ancien ; administration, limité aux chapitres qu'on administre. Sert à la traçabilité de la fiche |
| `/api/tableau-de-bord` | lecture | `?du=&au=` (année en cours par défaut), administration |

## Développement

- `sql/01_schema.sql`, `sql/02_reference.sql` : le schéma `caisse` et les coupures ; `sql/migrations/` : évolutions d'une base existante. **Une migration doit être rejouable** (`if not exists`…) : la CI les rejoue sur une base déjà créée par le schéma.
- `api/` : l'API (contrôleurs `CaissesController`, `NotesController`, `TableauDeBordController` ; services `Comptage`, `Notes`).
- Tests : `PGHOST=127.0.0.1 PGPORT=5432 PGUSER=postgres bin/preparer-tests` (crée `caisse_test` avec l'annuaire de `../../jaxaj-api-membres`, puis ce schéma), puis `php bin/phpunit`.
- Local : voir `.claude/CLAUDE.md` (base `jaxaj_dev`, port 8003).
- Déploiement : une poussée sur `main` lance les tests sur GitHub, puis `jaxaj-deployer caisse` sur la Dédibox (voir `jaxaj-infra`). Si la caisse lit une nouvelle vue de `jaxaj-api-membres`, il faut déployer `jaxaj-api-membres` d'abord, puis rejouer l'étape 50 du serveur (les droits), puis déployer la caisse.
