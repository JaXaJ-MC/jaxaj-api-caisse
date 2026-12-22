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

        return $this->json(['du' => $du, 'au' => $au, 'global' => $global, 'chapitres' => $chapitres, 'parMois' => $mois,
            'notes' => $this->notes(array_column($chapitres, 'id'), $du, $au)]);
    }

    /**
     * Les notes à crédit : ce qui est dû aujourd'hui (total, par chapitre), ce qui a été consommé et réglé sur la période,
     * l'évolution de la dette fin de mois après fin de mois, et les plus gros débiteurs avec l'ancienneté de leur dette.
     *
     * @param list<string> $chapitres
     */
    private function notes(array $chapitres, string $du, string $au): array
    {
        $evenements = $this->base->fetchAllAssociative(
            "select chapitre_id as c, personne_id as p, type, montant, to_char(fait_le at time zone 'Europe/Paris', 'YYYY-MM-DD') as jour
             from caisse.note_ligne where annulee_le is null and chapitre_id = any(:ids::uuid[]) order by fait_le, id", ['ids' => '{'.implode(',', $chapitres).'}']);
        $solde = [];      // [chapitre][personne] => solde
        $depuis = [];     // [chapitre][personne] => jour où la dette en cours a commencé
        $dette = array_fill_keys($chapitres, 0);
        $fin = [];        // [chapitre][mois] => dette à la fin du mois
        $periode = array_fill_keys($chapitres, ['consomme' => 0, 'regle' => 0]);
        foreach ($evenements as $e) {
            [$c, $p] = [$e['c'], $e['p']];
            $avant = $solde[$c][$p] ?? 0;
            $apres = $avant + ($e['type'] === 'consommation' ? 1 : -1) * (int) $e['montant'];
            $solde[$c][$p] = $apres;
            $dette[$c] += max(0, $apres) - max(0, $avant);
            if ($avant <= 0 && $apres > 0) {
                $depuis[$c][$p] = $e['jour'];
            }
            $fin[$c][substr($e['jour'], 0, 7)] = $dette[$c];
            if ($e['jour'] >= $du && $e['jour'] <= $au) {
                $periode[$c][$e['type'] === 'consommation' ? 'consomme' : 'regle'] += (int) $e['montant'];
            }
        }
        // L'évolution : un point par mois et par chapitre, la dette d'un mois sans mouvement étant celle du mois d'avant.
        $parMois = [];
        $mois = [];
        for ($t = strtotime(substr($du, 0, 7).'-01'); $t <= strtotime(substr($au, 0, 7).'-01'); $t = strtotime('+1 month', $t)) {
            $mois[] = date('Y-m', $t);
        }
        foreach ($chapitres as $c) {
            $connu = $fin[$c] ?? [];
            ksort($connu);
            $courant = 0;
            foreach ($connu as $m => $v) {
                if ($m < ($mois[0] ?? '')) {
                    $courant = $v;
                }
            }
            foreach ($mois as $m) {
                $courant = $connu[$m] ?? $courant;
                $parMois[] = ['mois' => $m, 'chapitre' => $c, 'solde' => $courant];
            }
        }
        $debiteurs = [];
        foreach ($solde as $c => $personnes) {
            foreach ($personnes as $p => $s) {
                if ($s > 0) {
                    $debiteurs[] = ['chapitre' => $c, 'personne' => $p, 'solde' => $s, 'depuis' => $depuis[$c][$p] ?? null];
                }
            }
        }
        usort($debiteurs, fn ($a, $b) => $b['solde'] <=> $a['solde']);
        $nombre = array_fill_keys($chapitres, 0);
        foreach ($debiteurs as $d) {
            $nombre[$d['chapitre']]++;
        }
        $top = array_slice($debiteurs, 0, 10);
        if ($top) {
            $noms = [];
            foreach ($this->base->fetchAllAssociative('select personne_id, nom, prenom, surnom from annuaire.fiche_credit where personne_id = any(:ids::uuid[])',
                ['ids' => '{'.implode(',', array_column($top, 'personne')).'}']) as $n) {
                $noms[$n['personne_id']] = $n;
            }
            $noms_chapitres = array_column($this->base->fetchAllAssociative('select id, nom from annuaire.organisation where id = any(:ids::uuid[])', ['ids' => '{'.implode(',', $chapitres).'}']), 'nom', 'id');
            $aujourdhui = new \DateTimeImmutable('today');
            foreach ($top as &$d) {
                $n = $noms[$d['personne']] ?? ['nom' => '?', 'prenom' => null, 'surnom' => null];
                $d += ['nom' => $n['nom'], 'prenom' => $n['prenom'], 'surnom' => $n['surnom'], 'chapitreNom' => $noms_chapitres[$d['chapitre']] ?? ''];
                $d['jours'] = $d['depuis'] ? (int) $aujourdhui->diff(new \DateTimeImmutable($d['depuis']))->days : null;
            }
            unset($d);
        }
        $parChapitre = [];
        foreach ($chapitres as $c) {
            $parChapitre[$c] = ['enCours' => $dette[$c], 'debiteurs' => $nombre[$c]] + $periode[$c];
        }

        return [
            'global' => ['enCours' => array_sum($dette), 'debiteurs' => array_sum($nombre), 'consomme' => array_sum(array_column($periode, 'consomme')), 'regle' => array_sum(array_column($periode, 'regle'))],
            'chapitres' => $parChapitre, 'parMois' => $parMois, 'mauvaisPayeurs' => $top,
        ];
    }

    private function jour(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : null;
    }
}
