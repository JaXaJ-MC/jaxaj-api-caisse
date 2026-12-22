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
| `/api/tableau-de-bord` | lecture | `?du=&au=` (année en cours par défaut) : global, par chapitre, par mois (administration) |

## Développement

```
PGHOST=127.0.0.1 PGPORT=5432 PGUSER=postgres bin/preparer-tests   # base caisse_test : annuaire de ../../jaxaj-membres, puis ce schéma
php bin/phpunit
```

Une poussée sur `main` lance les tests sur GitHub, puis `jaxaj-deployer caisse` sur la Dédibox (voir `infra-dedibox`). L'API est servie sous `https://jaxaj.maxo2.eu/caisse/api/`. Le rôle PostgreSQL `caisse` ne lit de l'annuaire que le nom et les couleurs des organisations.
