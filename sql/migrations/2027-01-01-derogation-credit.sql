-- Dérogation de crédit : l'administration ouvre le crédit à une personne, même à fiche incomplète, pour une seule ouverture de caisse.
-- Elle vaut tant que cette caisse est ouverte et tombe à sa fermeture. Rejouable.
alter table caisse.credit_autorisation
  add column if not exists derogation_caisse_id uuid references caisse.caisse (id) on delete set null;
