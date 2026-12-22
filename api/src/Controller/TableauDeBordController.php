<?php

namespace App\Controller;

use App\Security\Utilisateur;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Tableau de bord des caisses (administration) : récapitulatif par chapitre et global.
 *   GET /api/tableau-de-bord   ?du=AAAA-MM-JJ ?au=AAAA-MM-JJ  (jour de la soirée, heure de Paris ; l'année en cours par défaut)
 * Les chapitres sont ceux où l'utilisateur est administrateur de la caisse (tous sans périmètre).
 * Les « recettes » d'une soirée sont le fonds de fermeture moins le fonds d'ouverture ; seules les caisses fermées comptent.
 */
#[IsGranted(Utilisateur::ADMIN)]
final class TableauDeBordController extends AbstractController
{
    public function __construct(private Connection $base) {}

    #[Route('/api/tableau-de-bord', methods: ['GET'])]
    public function tableau(Request $requete): JsonResponse
    {
        $u = $this->getUser();
        \assert($u instanceof Utilisateur);
        $ids = $u->chapitres('admin');
        $du = $this->jour($requete->query->get('du')) ?? date('Y').'-01-01';
        $au = $this->jour($requete->query->get('au')) ?? date('Y').'-12-31';
        $p = ['tous' => $ids === null, 'ids' => '{'.implode(',', $ids ?? []).'}', 'du' => $du, 'au' => $au];
        $t = ['tous' => ParameterType::BOOLEAN];
        $soirees = "from annuaire.organisation o
          left join caisse.caisse c on c.chapitre_id = o.id
            and (c.ouverte_le at time zone 'Europe/Paris')::date between :du and :au
          left join caisse.comptage ou on ou.caisse_id = c.id and ou.moment = 'ouverture'
          left join caisse.comptage fe on fe.caisse_id = c.id and fe.moment = 'fermeture'
          where o.genre = 'association_jaxaj' and (:tous or o.id = any(:ids::uuid[]))";

        $chapitres = $this->base->fetchAllAssociative(
            "select o.id, o.nom, o.couleurs, o.couleur_texte as \"couleurTexte\",
                    count(c.id) filter (where c.fermee_le is not null) as soirees,
                    count(c.id) filter (where c.fermee_le is null) as ouvertes,
                    coalesce(sum(fe.total - ou.total) filter (where c.fermee_le is not null), 0) as recettes,
                    coalesce(max(fe.total - ou.total) filter (where c.fermee_le is not null), 0) as meilleure,
                    max(c.ouverte_le) as \"derniereOuverture\"
             $soirees group by o.id order by o.parent_id nulls first, o.nom", $p, $t);
        $mois = $this->base->fetchAllAssociative(
            "select to_char(c.ouverte_le at time zone 'Europe/Paris', 'YYYY-MM') as mois, o.id as chapitre,
                    count(c.id) as soirees, coalesce(sum(fe.total - ou.total), 0) as recettes
             $soirees and c.fermee_le is not null group by 1, o.id order by 1", $p, $t);

        $global = ['soirees' => 0, 'ouvertes' => 0, 'recettes' => 0, 'meilleure' => 0];
        foreach ($chapitres as &$c) {
            $c['couleurs'] = ($x = trim((string) $c['couleurs'], '{}')) === '' ? [] : explode(',', $x);
            foreach (['soirees', 'ouvertes', 'recettes', 'meilleure'] as $k) {
                $c[$k] = (int) $c[$k];
            }
            $c['moyenne'] = $c['soirees'] > 0 ? intdiv($c['recettes'], $c['soirees']) : null;
            $global['soirees'] += $c['soirees'];
            $global['ouvertes'] += $c['ouvertes'];
            $global['recettes'] += $c['recettes'];
            $global['meilleure'] = max($global['meilleure'], $c['meilleure']);
        }
        unset($c);
        $global['moyenne'] = $global['soirees'] > 0 ? intdiv($global['recettes'], $global['soirees']) : null;
        foreach ($mois as &$m) {
            $m['soirees'] = (int) $m['soirees'];
            $m['recettes'] = (int) $m['recettes'];
        }
        unset($m);

        return $this->json(['du' => $du, 'au' => $au, 'global' => $global, 'chapitres' => $chapitres, 'parMois' => $mois]);
    }

    private function jour(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : null;
    }
}
