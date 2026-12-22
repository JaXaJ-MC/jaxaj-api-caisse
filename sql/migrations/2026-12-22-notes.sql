-- Notes à crédit : autorisations et lignes. Voir la fin de 01_schema.sql. Rejouable.

-- ------------------------------------------------------------------ notes (consommation à crédit)
-- Une note par personne et par chapitre : les consommations prises à crédit pendant qu'une caisse est ouverte, moins
-- les règlements encaissés dans une caisse. Le solde est la somme des lignes non annulées ; il n'est jamais stocké.
-- Rien ne bloque à 50 € : l'écran alerte quand une consommation fait dépasser le seuil de rappel (45 € par défaut).

-- Qui peut consommer à crédit dans un chapitre. Par défaut : les membres du chapitre de suiveur à full patch, à fiche
-- complète (règle lue dans l'annuaire). Cette table sert aux autres (validés par l'administration), aux refus, et au
-- seuil de rappel personnalisé (20 € pour untel).
create table if not exists caisse.credit_autorisation (
  id           uuid primary key default gen_random_uuid(),
  chapitre_id  uuid not null references annuaire.organisation (id),
  personne_id  uuid not null references annuaire.entite (id),
  decision     text not null default 'defaut' check (decision in ('defaut', 'demande', 'autorise', 'refuse')),
  seuil_rappel int check (seuil_rappel > 0),  -- centimes ; vide = seuil par défaut
  commentaire  text,
  decide_par   text,
  decide_le    timestamptz,
  cree_le      timestamptz not null default now(),
  unique (chapitre_id, personne_id)
);

create table if not exists caisse.note_ligne (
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
create index if not exists note_ligne_personne on caisse.note_ligne (chapitre_id, personne_id, fait_le);
create index if not exists note_ligne_caisse on caisse.note_ligne (caisse_id);
