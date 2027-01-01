<?php

namespace App\Controller;

use App\Security\Utilisateur;
use App\Service\Comptage;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Ouverture et fermeture des caisses (comptage des espèces en début et en fin de soirée).
 *   GET  /api/coupures                      les billets et pièces à compter
 *   GET  /api/chapitres                     les chapitres où l'on peut tenir la caisse, avec leur caisse ouverte
 *   GET  /api/caisses                       ?chapitre= ?etat=ouverte|fermee ?limite=  (les chapitres de l'utilisateur seulement)
 *   GET  /api/caisses/{id}
 *   POST /api/caisses                       ouvre : { chapitre, detail, libelle?, commentaire?, speciale?, nom? }
 *   POST /api/caisses/{id}/fermeture        ferme : { detail, commentaire? } (n'importe quelle personne habilitée du chapitre)
 *   PUT  /api/caisses/{id}/comptages/{moment}   corrige un comptage (administration) : { detail, commentaire? }
 * Règle de base : une seule caisse normale ouverte par chapitre ; l'administration peut en ouvrir d'autres,
 * « spéciales » (bar, entrée, merch…), pour un événement.
 */
#[IsGranted(Utilisateur::TENIR)]
final class CaissesController extends AbstractController
{
    private const SELECT = "select c.id, c.chapitre_id as \"chapitreId\", o.nom as chapitre, c.nom, c.speciale, c.libelle, c.commentaire,
        c.ouverte_le as \"ouverteLe\", c.fermee_le as \"fermeeLe\",
        to_char(c.ouverte_le at time zone 'Europe/Paris', 'YYYY-MM-DD') as soiree
      from caisse.caisse c join annuaire.organisation o on o.id = c.chapitre_id";

    public function __construct(private Connection $base) {}

    #[Route('/api/coupures', methods: ['GET'])]
    public function coupures(): JsonResponse
    {
        return $this->json($this->base->fetchAllAssociative('select valeur, libelle from caisse.coupure order by ordre'));
    }

    #[Route('/api/chapitres', methods: ['GET'])]
    public function chapitres(): JsonResponse
    {
        $ids = $this->moi()->chapitres('tenir');
        $chapitres = $this->base->fetchAllAssociative(
            "select o.id, o.nom, o.couleurs, o.couleur_texte as \"couleurTexte\" from annuaire.organisation o
              where o.genre = 'association_jaxaj' and (:tous or o.id = any(:ids::uuid[])) order by o.parent_id nulls first, o.nom",
            ['tous' => $ids === null, 'ids' => '{'.implode(',', $ids ?? []).'}'],
            ['tous' => \Doctrine\DBAL\ParameterType::BOOLEAN]);
        foreach ($chapitres as &$c) {
            $c['couleurs'] = $this->pgTableau($c['couleurs']);
            $c['ouvertes'] = array_map($this->mettreEnForme(...), $this->base->fetchAllAssociative(
                self::SELECT.' where c.chapitre_id = :c and c.fermee_le is null order by c.speciale, c.ouverte_le', ['c' => $c['id']]));
            $c['ouvertes'] = $this->avecComptages($c['ouvertes']);
            // Le dernier comptage du chapitre : l'écran s'en sert pour proposer les billets et pièces qu'on y avait.
            $dernier = $this->base->fetchOne('select co.detail from caisse.comptage co join caisse.caisse k on k.id = co.caisse_id
                where k.chapitre_id = :c order by co.fait_le desc, k.id desc limit 1', ['c' => $c['id']]);
            $c['dernierDetail'] = $dernier === false ? null : (json_decode($dernier, true) ?: new \stdClass());
            // La dernière fermeture de la caisse normale : ce qu'on doit retrouver à l'ouverture suivante.
            $f = $this->base->fetchAssociative("select co.total, co.detail, co.fait_le as le, c.id as \"caisseId\" from caisse.comptage co join caisse.caisse c on c.id = co.caisse_id
                where c.chapitre_id = :c and not c.speciale and co.moment = 'fermeture' order by co.fait_le desc, c.id desc limit 1", ['c' => $c['id']]);
            $c['derniereFermeture'] = $f ? ['total' => (int) $f['total'], 'detail' => json_decode($f['detail'], true) ?: new \stdClass(), 'le' => $f['le'], 'caisseId' => $f['caisseId']] : null;
            // Ce que les notes pèsent dans ce chapitre : le total dû et le nombre de personnes qui doivent quelque chose.
            $c['notesEnCours'] = array_map('intval', $this->base->fetchAssociative(
                "select coalesce(sum(solde), 0) as total, count(*) as personnes from (
                   select sum(case type when 'consommation' then montant else -montant end) as solde from caisse.note_ligne
                   where chapitre_id = :c and annulee_le is null group by personne_id having sum(case type when 'consommation' then montant else -montant end) > 0) d", ['c' => $c['id']]));
            $c['peutOuvrirSpeciale'] = $this->moi()->peut('admin', $c['id']);
        }
        unset($c);

        return $this->json($chapitres);
    }

    #[Route('/api/caisses', methods: ['GET'])]
    public function liste(Request $requete): JsonResponse
    {
        $ids = $this->moi()->chapitres('tenir');
        $sql = self::SELECT.' where (:tous or c.chapitre_id = any(:ids::uuid[]))';
        $params = ['tous' => $ids === null, 'ids' => '{'.implode(',', $ids ?? []).'}'];
        if (($chapitre = (string) $requete->query->get('chapitre', '')) !== '' && Uuid::isValid($chapitre)) {
            $sql .= ' and c.chapitre_id = :chapitre';
            $params['chapitre'] = $chapitre;
        }
        $etat = $requete->query->get('etat');
        if ($etat === 'ouverte') {
            $sql .= ' and c.fermee_le is null';
        } elseif ($etat === 'fermee') {
            $sql .= ' and c.fermee_le is not null';
        }
        $limite = max(1, min(200, (int) $requete->query->get('limite', 50)));
        $lignes = $this->base->fetchAllAssociative($sql.' order by c.ouverte_le desc limit '.$limite, $params,
            ['tous' => \Doctrine\DBAL\ParameterType::BOOLEAN]);

        return $this->json($this->avecComptages(array_map($this->mettreEnForme(...), $lignes)));
    }

    #[Route('/api/caisses/{id}', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function lire(string $id): JsonResponse
    {
        return $this->json($this->caisse($id, 'tenir'));
    }

    #[Route('/api/caisses', methods: ['POST'])]
    public function ouvrir(Request $requete): JsonResponse
    {
        $d = $this->corps($requete);
        $chapitre = (string) ($d['chapitre'] ?? '');
        if (!Uuid::isValid($chapitre) || !$this->base->fetchOne("select 1 from annuaire.organisation where id = :c and genre = 'association_jaxaj'", ['c' => $chapitre])) {
            return $this->json(['detail' => 'Chapitre inconnu.'], 422);
        }
        $moi = $this->moi();
        if (!$moi->peut('tenir', $chapitre)) {
            return $this->json(['detail' => 'Vous ne pouvez pas ouvrir la caisse de ce chapitre.'], 403);
        }
        $speciale = ($d['speciale'] ?? false) === true;
        if ($speciale && !$moi->peut('admin', $chapitre)) {
            return $this->json(['detail' => "Seule l'administration peut ouvrir une caisse supplémentaire pour un événement."], 403);
        }
        $nom = trim((string) ($d['nom'] ?? ''));
        if ($speciale && $nom === '') {
            return $this->json(['detail' => 'Une caisse supplémentaire a besoin d\'un nom (bar, entrée, merch…).'], 422);
        }
        try {
            $comptage = Comptage::normaliser($d['detail'] ?? null, $this->valeurs());
        } catch (\InvalidArgumentException $e) {
            return $this->json(['detail' => $e->getMessage()], 422);
        }
        $id = Uuid::v7()->toRfc4122();
        $this->base->beginTransaction();
        try {
            $this->base->insert('caisse.caisse', [
                'id' => $id, 'chapitre_id' => $chapitre, 'nom' => $speciale ? mb_substr($nom, 0, 60) : 'Caisse', 'speciale' => $speciale,
                'libelle' => $this->texte($d['libelle'] ?? null, 120),
            ], ['speciale' => \Doctrine\DBAL\ParameterType::BOOLEAN]);
            if (!$speciale) {  // les dérogations de crédit accordées d'avance valent pour cette ouverture
                $this->base->executeStatement('update caisse.credit_autorisation set derogation_caisse_id = :i, derogation_en_attente = false where chapitre_id = :c and derogation_en_attente', ['i' => $id, 'c' => $chapitre]);
            }
            $this->enregistrer($id, 'ouverture', $comptage, $this->texte($d['commentaire'] ?? null, 500));
            $this->base->commit();
        } catch (UniqueConstraintViolationException) {
            $this->base->rollBack();

            return $this->json(['detail' => 'Une caisse est déjà ouverte pour ce chapitre : il faut d\'abord la fermer.'], 409);
        }

        return $this->json($this->caisse($id, 'tenir'), 201);
    }

    #[Route('/api/caisses/{id}/fermeture', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function fermer(string $id, Request $requete): JsonResponse
    {
        $caisse = $this->caisse($id, 'tenir');
        if ($caisse['fermeeLe'] !== null) {
            return $this->json(['detail' => 'Cette caisse est déjà fermée.'], 409);
        }
        $d = $this->corps($requete);
        try {
            $comptage = Comptage::normaliser($d['detail'] ?? null, $this->valeurs());
        } catch (\InvalidArgumentException $e) {
            return $this->json(['detail' => $e->getMessage()], 422);
        }
        $this->base->beginTransaction();
        $this->enregistrer($id, 'fermeture', $comptage, $this->texte($d['commentaire'] ?? null, 500));
        $this->base->executeStatement('update caisse.caisse set fermee_le = now() where id = :i', ['i' => $id]);
        $this->base->commit();

        return $this->json($this->caisse($id, 'tenir'));
    }

    #[Route('/api/caisses/{id}/comptages/{moment}', methods: ['PUT'], requirements: ['id' => '[0-9a-fA-F-]{36}', 'moment' => 'ouverture|fermeture'])]
    #[IsGranted(Utilisateur::ADMIN)]
    public function corriger(string $id, string $moment, Request $requete): JsonResponse
    {
        $caisse = $this->caisse($id, 'admin');
        if ($caisse[$moment] === null) {
            return $this->json(['detail' => "Cette caisse n'a pas encore de comptage de $moment."], 409);
        }
        $d = $this->corps($requete);
        try {
            $comptage = Comptage::normaliser($d['detail'] ?? null, $this->valeurs());
        } catch (\InvalidArgumentException $e) {
            return $this->json(['detail' => $e->getMessage()], 422);
        }
        $this->base->executeStatement('update caisse.comptage set total = :t, detail = :d::jsonb, commentaire = :c where caisse_id = :i and moment = :m',
            ['t' => $comptage['total'], 'd' => json_encode($comptage['detail'], JSON_FORCE_OBJECT), 'c' => $this->texte($d['commentaire'] ?? null, 500), 'i' => $id, 'm' => $moment]);

        return $this->json($this->caisse($id, 'admin'));
    }

    private function moi(): Utilisateur
    {
        $u = $this->getUser();
        \assert($u instanceof Utilisateur);

        return $u;
    }

    /** @return list<int> */
    private function valeurs(): array
    {
        return array_map('intval', $this->base->fetchFirstColumn('select valeur from caisse.coupure'));
    }

    /** @param array{detail: array<string,int>, total: int} $c */
    private function enregistrer(string $caisse, string $moment, array $c, ?string $commentaire): void
    {
        $moi = $this->moi();
        $this->base->executeStatement(
            'insert into caisse.comptage (caisse_id, moment, total, detail, par_email, par_personne, commentaire) values (:c, :m, :t, :d::jsonb, :e, :p, :k)',
            ['c' => $caisse, 'm' => $moment, 't' => $c['total'], 'd' => json_encode($c['detail'], JSON_FORCE_OBJECT), 'e' => $moi->getUserIdentifier(),
                'p' => $moi->getPersonne() !== null && Uuid::isValid($moi->getPersonne()) ? $moi->getPersonne() : null, 'k' => $commentaire]);
    }

    /** Une caisse avec ses comptages, ou 404 ; 403 si le chapitre n'est pas à l'utilisateur. */
    private function caisse(string $id, string $role): array
    {
        $ligne = $this->base->fetchAssociative(self::SELECT.' where c.id = :i', ['i' => $id]);
        if (!$ligne) {
            throw $this->createNotFoundException();
        }
        if (!$this->moi()->peut($role, $ligne['chapitreId'])) {
            throw $this->createAccessDeniedException();
        }

        return $this->avecComptages([$this->mettreEnForme($ligne)])[0];
    }

    /** @param list<array> $caisses @return list<array> */
    private function avecComptages(array $caisses): array
    {
        if ($caisses === []) {
            return [];
        }
        $lignes = $this->base->fetchAllAssociative(
            'select caisse_id, moment, total, detail, par_email as par, fait_le as le, commentaire from caisse.comptage where caisse_id = any(:ids::uuid[])',
            ['ids' => '{'.implode(',', array_column($caisses, 'id')).'}']);
        $par = [];
        foreach ($lignes as $l) {
            $par[$l['caisse_id']][$l['moment']] = ['total' => (int) $l['total'], 'detail' => json_decode($l['detail'], true) ?: new \stdClass(),
                'par' => $l['par'], 'le' => $l['le'], 'commentaire' => $l['commentaire']];
        }
        $credit = [];
        foreach ($this->base->fetchAllAssociative(
            "select caisse_id, coalesce(sum(montant) filter (where type = 'consommation'), 0) as conso, coalesce(sum(montant) filter (where type = 'reglement'), 0) as regl
             from caisse.note_ligne where annulee_le is null and caisse_id = any(:ids::uuid[]) group by caisse_id",
            ['ids' => '{'.implode(',', array_column($caisses, 'id')).'}']) as $l) {
            $credit[$l['caisse_id']] = $l;
        }
        foreach ($caisses as &$c) {
            // Les notes de la soirée : consommé à crédit (pas dans la caisse) et règlements de notes (déjà dans la caisse, en espèces).
            $c['consommeCredit'] = (int) ($credit[$c['id']]['conso'] ?? 0);
            $c['reglements'] = (int) ($credit[$c['id']]['regl'] ?? 0);
            $c['ouverture'] = $par[$c['id']]['ouverture'] ?? null;
            $c['fermeture'] = $par[$c['id']]['fermeture'] ?? null;
            // Ce que la soirée a rapporté en espèces : fonds de fermeture moins fonds d'ouverture.
            $c['recettes'] = $c['ouverture'] && $c['fermeture'] ? $c['fermeture']['total'] - $c['ouverture']['total'] : null;
        }
        unset($c);

        return $caisses;
    }

    private function mettreEnForme(array $l): array
    {
        $l['speciale'] = (bool) $l['speciale'];
        $l['etat'] = $l['fermeeLe'] === null ? 'ouverte' : 'fermee';

        return $l;
    }

    private function corps(Request $requete): array
    {
        $d = json_decode($requete->getContent(), true);

        return is_array($d) ? $d : [];
    }

    private function texte(mixed $v, int $max): ?string
    {
        $v = is_string($v) ? trim($v) : '';

        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    /** @return list<string> */
    private function pgTableau(?string $t): array
    {
        $t = trim((string) $t, '{}');

        return $t === '' ? [] : explode(',', $t);
    }
}
