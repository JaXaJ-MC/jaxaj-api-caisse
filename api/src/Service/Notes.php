<?php

namespace App\Service;

use Doctrine\DBAL\Connection;

/**
 * Notes à crédit : qui peut consommer à crédit dans un chapitre, et où en est sa note.
 *
 * Règle par défaut (lue dans l'annuaire, vues annuaire.membre_credit et annuaire.fiche_credit) : un membre du chapitre
 * de suiveur à full patch, à fiche complète. Les autres doivent être validés par l'administration (credit_autorisation) ;
 * une personne refusée ne l'est jamais, une fiche incomplète n'ouvre aucun crédit, même validée. Seule exception : la dérogation
 * de l'administration, qui vaut pour une seule ouverture de caisse (tant que cette caisse est ouverte) et prévaut alors sur la règle et sur la fiche
 * incomplète ; elle ne lève pas un refus. Accordée sans caisse ouverte, elle attend la prochaine ouverture.
 */
final class Notes
{
    /** Alerte quand une consommation porte la note au-dessus : 45 €, ou le seuil de rappel de la personne. */
    public const SEUIL_DEFAUT = 4500;
    /** Plafond de la note : 50 €. Il n'empêche rien, l'écran alerte seulement (et l'alerte vaut dès le seuil de rappel). */
    public const PLAFOND = 5000;
    public const MAX_LIGNE = 10000;

    public function __construct(private Connection $base) {}

    /** Le solde, en centimes, du seul calcul : consommations moins règlements non annulés. */
    private const SOLDE = "coalesce(sum(case type when 'consommation' then montant else -montant end), 0)";

    public function solde(string $chapitre, string $personne): int
    {
        return (int) $this->base->fetchOne('select '.self::SOLDE.' from caisse.note_ligne where chapitre_id = :c and personne_id = :p and annulee_le is null',
            ['c' => $chapitre, 'p' => $personne]);
    }

    /**
     * Les personnes d'un chapitre : sans recherche, celles de la règle par défaut, les validées et celles qui ont une note ;
     * avec une recherche (nom, prénom, surnom), n'importe quelle fiche de personne. Toujours par ordre alphabétique du nom affiché (surnom, sinon
     * « prénom nom ») : un tri par montant faisait sauter les lignes à chaque saisie.
     *
     * @return list<array<string, mixed>>
     */
    public function personnes(string $chapitre, ?string $q, ?string $personne = null): array
    {
        $params = ['c' => $chapitre];
        $filtre = "(exists (select 1 from annuaire.membre_credit m where m.personne_id = f.personne_id and m.chapitre_id = :c)
                    or exists (select 1 from caisse.credit_autorisation a where a.personne_id = f.personne_id and a.chapitre_id = :c and a.decision <> 'defaut')
                    or exists (select 1 from caisse.credit_autorisation a join caisse.caisse k on k.id = a.derogation_caisse_id and k.fermee_le is null where a.personne_id = f.personne_id and a.chapitre_id = :c)
                    or exists (select 1 from caisse.credit_autorisation a where a.personne_id = f.personne_id and a.chapitre_id = :c and a.derogation_en_attente)
                    or exists (select 1 from caisse.note_ligne l where l.personne_id = f.personne_id and l.chapitre_id = :c and l.annulee_le is null))";
        if ($personne !== null) {
            $filtre = 'f.personne_id = :pers';
            $params['pers'] = $personne;
        } elseif ($q !== null && trim($q) !== '') {
            $filtre = '';
            foreach (array_slice(preg_split('/\s+/', trim($q)), 0, 4) as $i => $mot) {
                $filtre .= ($filtre ? ' and ' : '')."annuaire.normaliser(f.nom || ' ' || coalesce(f.prenom, '') || ' ' || coalesce(f.surnom, '')) like '%' || annuaire.normaliser(:m$i) || '%'";
                $params["m$i"] = $mot;
            }
        }
        $lignes = $this->base->fetchAllAssociative(
            "select f.personne_id as id, f.nom, f.prenom, f.surnom, f.complete, f.manquants,
                    (select m.categorie from annuaire.membre_credit m where m.personne_id = f.personne_id and m.chapitre_id = :c limit 1) as categorie,
                    a.decision, a.seuil_rappel as \"seuilRappel\",
                    exists (select 1 from caisse.caisse k where k.id = a.derogation_caisse_id and k.fermee_le is null) as derogation, coalesce(a.derogation_en_attente, false) as \"derogationAttente\",
                    (select ".self::SOLDE." from caisse.note_ligne l where l.personne_id = f.personne_id and l.chapitre_id = :c and l.annulee_le is null) as solde
             from annuaire.fiche_credit f
             left join caisse.credit_autorisation a on a.personne_id = f.personne_id and a.chapitre_id = :c
             where $filtre
             order by annuaire.normaliser(coalesce(nullif(trim(f.surnom), ''), concat_ws(' ', f.prenom, f.nom))), f.personne_id limit 300", $params);

        return array_map($this->enrichir(...), $lignes);
    }

    /** Une personne, ou null si la fiche n'existe pas. */
    public function personne(string $chapitre, string $personne): ?array
    {
        return $this->personnes($chapitre, null, $personne)[0] ?? null;
    }

    private function enrichir(array $l): array
    {
        $l['solde'] = (int) $l['solde'];
        $l['complete'] = (bool) $l['complete'];
        $l['derogation'] = (bool) $l['derogation'];
        $l['derogationAttente'] = (bool) $l['derogationAttente'];
        $l['manquants'] = json_decode($l['manquants'], true) ?: [];
        $l['seuilRappel'] = $l['seuilRappel'] === null ? null : (int) $l['seuilRappel'];
        $l['seuil'] = $l['seuilRappel'] ?? self::SEUIL_DEFAUT;
        $decision = $l['decision'] ?? 'defaut';
        $regle = $decision === 'autorise' || ($l['categorie'] !== null && $decision !== 'refuse');
        $l['statut'] = $decision === 'refuse' ? 'refuse'
            : ($l['derogation'] ? 'autorise' : (!$regle ? ($decision === 'demande' ? 'demande' : 'a_valider') : (!$l['complete'] ? 'fiche_incomplete' : 'autorise')));
        $l['parDefaut'] = $l['categorie'] !== null && $decision !== 'autorise';
        $l['decision'] = $decision;

        return $l;
    }

    /** Pourquoi une personne ne peut pas consommer à crédit, en une phrase (pour l'écran). */
    public static function refus(string $statut): string
    {
        return match ($statut) {
            'refuse' => "L'administration a refusé le crédit à cette personne.",
            'fiche_incomplete' => "Sa fiche n'est pas complète : le crédit est impossible tant qu'elle ne l'est pas.",
            'demande' => "Une validation a déjà été demandée à l'administration.",
            default => "Le crédit n'est pas ouvert à cette personne : il doit être validé par l'administration.",
        };
    }
}
