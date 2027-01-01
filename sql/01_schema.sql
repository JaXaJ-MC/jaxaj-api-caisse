-- Caisse des soirées : schéma `caisse`.
--
-- Une caisse est ouverte par un chapitre au début d'une soirée (comptage des espèces) et fermée en fin de
-- soirée (nouveau comptage), éventuellement le lendemain matin et par quelqu'un d'autre. Les chapitres sont
-- des organisations de l'annuaire (jaxaj-api-membres) ; cette application ne fait que les lire.
-- Montants en centimes (entiers), jamais en décimaux.

create schema caisse;

-- Les billets et pièces qu'on compte, du plus grand au plus petit.
create table caisse.coupure (
  valeur  int primary key check (valeur > 0),  -- en centimes
  libelle text not null,
  ordre   int not null
);

create table caisse.caisse (
  id          uuid primary key default gen_random_uuid(),
  chapitre_id uuid not null references annuaire.organisation (id),
  nom         text not null default 'Caisse',
  -- Une caisse « spéciale » s'ajoute à la caisse normale du chapitre (bar, entrée, merch d'un événement) ;
  -- seule l'administration peut en ouvrir.
  speciale    boolean not null default false,
  libelle     text,  -- la soirée : « Ouverture mensuelle », « Concert… »
  ouverte_le  timestamptz not null default now(),
  fermee_le   timestamptz,
  commentaire text,
  cree_le     timestamptz not null default now(),
  check (fermee_le is null or fermee_le >= ouverte_le)
);
-- Au plus une caisse normale ouverte par chapitre : c'est la règle de base, tenue par la base elle-même.
create unique index caisse_une_ouverte_par_chapitre on caisse.caisse (chapitre_id) where fermee_le is null and not speciale;
create index caisse_par_chapitre on caisse.caisse (chapitre_id, ouverte_le desc);

-- Les comptages : un à l'ouverture, un à la fermeture. Le détail dit combien de chaque coupure
-- ({"2000": 3, "50": 12} = 3 billets de 20 €, 12 pièces de 50 centimes) ; le total est recalculé par le serveur.
create table caisse.comptage (
  id          uuid primary key default gen_random_uuid(),
  caisse_id   uuid not null references caisse.caisse (id) on delete cascade,
  moment      text not null check (moment in ('ouverture', 'fermeture')),
  total       bigint not null check (total >= 0),
  detail      jsonb not null default '{}',
  par_email   text not null,
  par_personne uuid,
  commentaire text,
  fait_le     timestamptz not null default now(),
  unique (caisse_id, moment)
);

-- ------------------------------------------------------------------ notes (consommation à crédit)
-- Une note par personne et par chapitre : les consommations prises à crédit pendant qu'une caisse est ouverte, moins
-- les règlements encaissés dans une caisse. Le solde est la somme des lignes non annulées ; il n'est jamais stocké.
-- Rien ne bloque à 50 € : l'écran alerte quand une consommation fait dépasser le seuil de rappel (45 € par défaut).

-- Qui peut consommer à crédit dans un chapitre. Par défaut : les membres du chapitre de suiveur à full patch, à fiche
-- complète (règle lue dans l'annuaire). Cette table sert aux autres (validés par l'administration), aux refus, et au
-- seuil de rappel personnalisé (20 € pour untel).
create table caisse.credit_autorisation (
  id           uuid primary key default gen_random_uuid(),
  chapitre_id  uuid not null references annuaire.organisation (id),
  personne_id  uuid not null references annuaire.entite (id),
  decision     text not null default 'defaut' check (decision in ('defaut', 'demande', 'autorise', 'refuse')),
  seuil_rappel int check (seuil_rappel > 0),  -- centimes ; vide = seuil par défaut
  commentaire  text,
  decide_par   text,
  decide_le    timestamptz,
  derogation_caisse_id uuid references caisse.caisse (id) on delete set null,  -- crédit ouvert exceptionnellement, même sur fiche incomplète, tant que cette caisse est ouverte
  derogation_en_attente boolean not null default false,  -- accordée sans caisse ouverte : s'attache à la prochaine ouverture
  cree_le      timestamptz not null default now(),
  unique (chapitre_id, personne_id)
);

create table caisse.note_ligne (
  id          uuid primary key default gen_random_uuid(),
  chapitre_id uuid not null references annuaire.organisation (id),
  personne_id uuid not null references annuaire.entite (id),
  caisse_id   uuid not null references caisse.caisse (id),  -- la caisse ouverte à ce moment (les règlements y entrent en espèces)
  type        text not null check (type in ('consommation', 'reglement')),
  montant     int not null check (montant > 0),  -- centimes
  par_email   text not null,
  par_personne uuid,
  fait_le     timestamptz not null default now(),
  annulee_le  timestamptz,
  annulee_par text
);
create index note_ligne_personne on caisse.note_ligne (chapitre_id, personne_id, fait_le);
create index note_ligne_caisse on caisse.note_ligne (caisse_id);
