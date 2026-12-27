<?php

namespace App\Controller;

use App\Security\Utilisateur;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Ce qu'une personne a fait dans la caisse, et ce qui lui est arrivé : pour sa fiche (administration, dans les chapitres où l'on est administrateur).
 *   GET /api/personnes/{id}/activite?limite=20   (sans `limite` : tout)
 *   → { evenements: [{ app: 'caisse', le, sens: 'par'|'sur', libelle, autre: { id, nom }|null }], reste: bool }
 * Du plus récent au plus ancien. `sens` = « par » : elle l'a fait (`autre` : la personne concernée) ; « sur » : cela la concerne
 * (`autre` : qui l'a fait). `reste` : il y a des événements plus anciens que ceux renvoyés.
 */
#[IsGranted(Utilisateur::ADMIN)]
final class ActiviteController extends AbstractController
{
    public function __construct(private Connection $base) {}

    #[Route('/api/personnes/{id}/activite', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function __invoke(string $id, Request $requete): JsonResponse
    {
        if (!Uuid::isValid($id)) {
            return $this->json(['detail' => 'Personne inconnue.'], 404);
        }
        $moi = $this->getUser();
        \assert($moi instanceof Utilisateur);
        $chapitres = $moi->chapitres('admin');  // null : tous
        $limite = $requete->query->has('limite') ? max(1, min(500, (int) $requete->query->get('limite'))) : null;

        $filtre = fn (string $colonne) => $chapitres === null ? 'true' : "$colonne = any(:chapitres::uuid[])";
        $sql = "
            with ev as (
              select 'comptage' as nature, 'par' as sens, k.fait_le as le, o.nom as chapitre, k.moment as sous, k.total as montant, null::uuid as autre, false as annulee
              from caisse.comptage k join caisse.caisse c on c.id = k.caisse_id join annuaire.organisation o on o.id = c.chapitre_id
              where k.par_personne = :p and {$filtre('c.chapitre_id')}
              union all
              select 'ligne', 'par', l.fait_le, o.nom, l.type, l.montant, l.personne_id, l.annulee_le is not null
              from caisse.note_ligne l join annuaire.organisation o on o.id = l.chapitre_id
              where l.par_personne = :p and {$filtre('l.chapitre_id')}
              union all
              select 'ligne', 'sur', l.fait_le, o.nom, l.type, l.montant, l.par_personne, l.annulee_le is not null
              from caisse.note_ligne l join annuaire.organisation o on o.id = l.chapitre_id
              where l.personne_id = :p and {$filtre('l.chapitre_id')}
              union all
              select 'decision', 'sur', coalesce(a.decide_le, a.cree_le), o.nom, a.decision, a.seuil_rappel, null, false
              from caisse.credit_autorisation a join annuaire.organisation o on o.id = a.chapitre_id
              where a.personne_id = :p and (a.decision <> 'defaut' or a.decide_le is not null) and {$filtre('a.chapitre_id')}
            )
            select ev.*, case when f.personne_id is null then null else coalesce(f.surnom, concat_ws(' ', f.prenom, f.nom)) end as autre_nom
            from ev left join annuaire.fiche_credit f on f.personne_id = ev.autre
            order by ev.le desc".($limite === null ? '' : ' limit :n');

        $params = ['p' => $id];
        if ($chapitres !== null) {
            $params['chapitres'] = '{'.implode(',', $chapitres).'}';
        }
        if ($limite !== null) {
            $params['n'] = $limite + 1;
        }
        $lignes = $this->base->fetchAllAssociative($sql, $params);
        $reste = $limite !== null && count($lignes) > $limite;
        $lignes = array_slice($lignes, 0, $limite ?? null);

        return $this->json(['evenements' => array_map($this->evenement(...), $lignes), 'reste' => $reste]);
    }

    private function evenement(array $l): array
    {
        $euros = static fn (int|string|null $c) => number_format(((int) $c) / 100, 2, ',', ' ').' €';
        $ch = $l['chapitre'];
        $libelle = match ($l['nature']) {
            'comptage' => ($l['sous'] === 'ouverture' ? "Ouverture de la caisse ($ch), fonds " : "Fermeture de la caisse ($ch), comptage ").$euros($l['montant']),
            'decision' => match ($l['sous']) {
                'autorise' => "Crédit autorisé ($ch)",
                'refuse' => "Crédit refusé ($ch)",
                'demande' => "Validation du crédit demandée ($ch)",
                default => "Règle par défaut du crédit rétablie ($ch)",
            }.($l['montant'] !== null ? ', seuil de rappel '.$euros($l['montant']) : ''),
            default => ($l['sous'] === 'consommation' ? 'Note : +' : 'Règlement de ').$euros($l['montant']).($l['sous'] === 'consommation' ? '' : ' en espèces')." ($ch)".($l['annulee'] ? ' · ligne annulée' : ''),
        };

        return [
            'app' => 'caisse',
            'le' => $l['le'],
            'sens' => $l['sens'],
            'libelle' => $libelle,
            'autre' => $l['autre'] !== null && $l['autre_nom'] !== null ? ['id' => $l['autre'], 'nom' => $l['autre_nom']] : null,
        ];
    }
}
