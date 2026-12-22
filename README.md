# Caisse JaXaJ MC

La caisse des soirées : **ouvrir** la caisse en début de soirée (comptage des espèces), la **fermer** en fin de soirée (nouveau comptage), puis des tableaux de bord par chapitre et globaux. Pensée pour le téléphone (ou la tablette) : l'écran est dans `jaxaj-gestion`, sous `/caisse`.

Symfony 7.4 LTS, PHP 8.4, PostgreSQL (schéma `caisse`, à côté de l'annuaire de `jaxaj-membres`). Les jetons sont ceux de l'appli comptes (`jaxaj-comptes`) ; l'application n'a ni comptes ni mots de passe à elle.

- `sql/01_schema.sql`, `sql/02_reference.sql` : le schéma `caisse` et les coupures (billets et pièces) ; `sql/migrations/` : évolutions d'une base existante.
- `api/` : l'API.

## Règles

- Une soirée commence en fin de journée et peut finir le lendemain matin : une caisse est identifiée par son ouverture (jour de Paris), pas par une date de fin.
- **Une seule caisse normale ouverte par chapitre** (index unique en base). Les chapitres sont les organisations `association_jaxaj` de l'annuaire.
- Une caisse « **supplémentaire** » (bar, entrée, merch d'un événement) s'ajoute à la caisse normale ; seule l'administration peut l'ouvrir. Elle porte un nom.
- On ne tient que la caisse de son chapitre. N'importe quelle personne habilitée du chapitre peut fermer une caisse (pas forcément celle qui l'a ouverte) ; les deux noms sont gardés.
- Comptage : combien de chaque billet ou pièce (`{"2000": 3, "50": 12}`, clés en centimes). Le serveur recalcule le total, jamais le client. Montants en centimes entiers.
- Recettes d'une soirée = fonds de fermeture − fonds d'ouverture, sur les caisses fermées (dépenses non déduites pour l'instant).

## Parcours (écran dans `jaxaj-gestion`)

Quatre écrans, chacun à son adresse ; l'état de la caisse vient du serveur, pas du chemin suivi (on reprend là où on en est après un rechargement).

1. `/caisse/{chapitre}` : dernière fermeture (ce qu'on doit retrouver en caisse), notes en cours, bouton d'ouverture ou « Reprendre la soirée » ; après une fermeture, le résultat de la soirée.
2. `/caisse/{chapitre}/ouverture` : comptage, qui part des coupures de la dernière fermeture et affiche l'écart en direct.
3. `/caisse/{chapitre}/soiree` : les notes, rouge au-dessus du seuil de rappel, jaune à partir de 80 % du seuil ; sur chaque ligne +1 €, +2,50 € et Payer ; bouton « Clôturer ».
4. `/caisse/{chapitre}/cloture` : comptage de fin (parti du fonds d'ouverture), avec le poids des notes ; puis retour à l'écran 1.

Une personne qui ne tient qu'une caisse arrive directement à l'écran 1 de son chapitre ; l'administration voit d'abord la liste des chapitres (caisses supplémentaires, tableau de bord).

## Notes à crédit

Pendant qu'une caisse est ouverte, certaines personnes consomment à crédit. Une note par personne **et par chapitre** (l'argent dû revient à la caisse du chapitre) : le solde est la somme des consommations moins les règlements non annulés, jamais stocké.

- **Qui y a droit** : par défaut, les membres du chapitre de **suiveur à full patch** (adhésion en cours) **à fiche complète**. Les autres doivent être validés par l'administration (`credit_autorisation`) ; un refus l'emporte sur la règle par défaut ; une fiche incomplète n'ouvre aucun crédit, même validée. La règle est lue dans l'annuaire par deux vues de `jaxaj-membres` (`annuaire.fiche_credit`, `annuaire.membre_credit`) : la complétude est celle de l'écran des membres (un test de `jaxaj-membres` vérifie que le fragment SQL est identique).
- **Rien ne bloque** : l'API répond `alerte` quand une consommation porte la note au-dessus du seuil de rappel (45 € par défaut, personnalisable par l'administration, par exemple 20 €), et `depassePlafond` au-dessus de 50 €. L'écran affiche une alerte à chaque ajout dans ce cas.
- **Saisie** : boutons +1 € et +2,50 € ; règlement en espèces, en totalité ou en partie, dans une caisse ouverte (il entre dans son comptage). Une ligne se corrige par annulation (son auteur tant que la caisse est ouverte, sinon l'administration).
- **À la fermeture** : consommé à crédit pendant la soirée, règlements encaissés, total encore dû au chapitre. Ventes de la soirée = espèces − règlements + consommé à crédit.
- **Tableau de bord** : dû aujourd'hui, consommé et réglé sur la période, évolution de la dette fin de mois, plus grosses notes avec leur ancienneté.

## Droits (dans le jeton)

| Droit | Permet |
|---|---|
| `caisse:tenir[:chapitre]` | ouvrir et fermer la caisse normale de son chapitre, voir les caisses du chapitre |
| `caisse:admin[:chapitre]` | en plus : caisses supplémentaires, corriger un comptage, tableau de bord du chapitre |

Sans chapitre (UUID de l'organisation), le droit vaut pour tous les chapitres.

## Ressources

| Chemin | Opérations | Remarques |
|---|---|---|
| `/api/coupures` | lecture | les billets et pièces à compter |
| `/api/chapitres` | lecture | les chapitres où l'on tient la caisse, avec leurs caisses ouvertes |
| `/api/caisses` | liste, création | `?chapitre=`, `?etat=ouverte\|fermee`, `?limite=` ; création = ouverture `{chapitre, detail, libelle?, commentaire?, speciale?, nom?}` (409 si une caisse normale est déjà ouverte) |
| `/api/caisses/{id}` | lecture | avec ouverture, fermeture et recettes |
| `/api/caisses/{id}/fermeture` | création | `{detail, commentaire?}` |
| `/api/caisses/{id}/comptages/{ouverture\|fermeture}` | modification | correction (administration) |
| `/api/tableau-de-bord` | lecture | `?du=&au=` (année en cours par défaut) : global, par chapitre, par mois, notes (administration) |
| `/api/notes` | lecture | `?chapitre=&q=` : les personnes (règle par défaut, validées, avec une note) ou la recherche, avec solde et statut |
| `/api/notes/personnes/{id}` | lecture | `?chapitre=` : solde, statut, lignes |
| `/api/notes/consommation`, `/api/notes/reglement` | création | `{caisse, personne, montant}` en centimes ; règlement `{…, tout: true}` |
| `/api/notes/lignes/{id}` | suppression | annule une ligne |
| `/api/notes/demande`, `/api/notes/autorisations` | création, lecture, modification | demande de validation ; décisions et seuils (administration) |

## Développement

```
PGHOST=127.0.0.1 PGPORT=5432 PGUSER=postgres bin/preparer-tests   # base caisse_test : annuaire de ../../jaxaj-membres, puis ce schéma
php bin/phpunit
```

Une poussée sur `main` lance les tests sur GitHub, puis `jaxaj-deployer caisse` sur la Dédibox (voir `infra-dedibox`). L'API est servie sous `https://jaxaj.maxo2.eu/caisse/api/`. Le rôle PostgreSQL `caisse` ne lit de l'annuaire que le nom et les couleurs des organisations.
