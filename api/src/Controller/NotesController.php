<?php

namespace App\Controller;

use App\Security\Utilisateur;
use App\Service\Notes;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Notes à crédit : consommer pendant qu'une caisse est ouverte, régler en espèces dans une caisse ouverte.
 *   GET    /api/notes?chapitre=&q=                  les personnes (règle par défaut, validées, avec une note) ou la recherche, avec leur solde
 *   GET    /api/notes/personnes/{id}?chapitre=      une personne : solde, statut, lignes (les annulées y figurent, marquées `annulee`, hors du solde)
 *   POST   /api/notes/consommation                  { caisse, personne, montant } en centimes (+2,50 € = 250, +5 € = 500)
 *   POST   /api/notes/reglement                     { caisse, personne, montant } ou { caisse, personne, tout: true }
 *   DELETE /api/notes/lignes/{id}                   annule une ligne (son auteur tant que la caisse est ouverte, ou l'administration)
 *   POST   /api/notes/demande                       { chapitre, personne } : demande à l'administration de valider le crédit
 *   GET    /api/notes/autorisations?chapitre=       (administration) les personnes validées, refusées ou en attente
 *   PUT    /api/notes/autorisations                 (administration) { chapitre, personne, decision: defaut|autorise|refuse, seuilRappel?, commentaire?, derogation? }
 *                                                   derogation: true = crédit ouvert pour la caisse normale ouverte du chapitre, même sur fiche incomplète (tombe à sa fermeture) ;
 *                                                   sans caisse ouverte, elle attend la prochaine ouverture ; false = la retire ; absent = inchangée
 * Rien ne bloque au plafond de 50 € : la réponse dit « alerte » dès que la note dépasse le seuil de rappel (45 € par défaut).
 */
#[IsGranted(Utilisateur::TENIR)]
final class NotesController extends AbstractController
{
    public function __construct(private Connection $base, private Notes $notes) {}

    #[Route('/api/notes', methods: ['GET'])]
    public function liste(Request $requete): JsonResponse
    {
        $chapitre = $this->chapitre((string) $requete->query->get('chapitre'), 'tenir');
        $q = (string) $requete->query->get('q', '');

        return $this->json(['seuilDefaut' => Notes::SEUIL_DEFAUT, 'plafond' => Notes::PLAFOND, 'personnes' => $this->notes->personnes($chapitre, $q)]);
    }

    #[Route('/api/notes/personnes/{id}', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function lire(string $id, Request $requete): JsonResponse
    {
        $chapitre = $this->chapitre((string) $requete->query->get('chapitre'), 'tenir');
        $p = $this->notes->personne($chapitre, $id) ?? throw $this->createNotFoundException();
        $moi = $this->moi();
        $admin = $moi->peut('admin', $chapitre);
        $lignes = $this->base->fetchAllAssociative(
            "select l.id, l.type, l.montant, l.par_email as par, l.fait_le as le, l.caisse_id as \"caisseId\", (c.fermee_le is null) as \"caisseOuverte\",
                    (l.annulee_le is not null) as annulee, l.annulee_le as \"annuleeLe\", l.annulee_par as \"annuleePar\"
             from caisse.note_ligne l join caisse.caisse c on c.id = l.caisse_id
             where l.chapitre_id = :c and l.personne_id = :p order by l.fait_le desc, l.id desc limit 60", ['c' => $chapitre, 'p' => $id]);
        foreach ($lignes as &$l) {
            $l['montant'] = (int) $l['montant'];
            $l['annulee'] = (bool) $l['annulee'];
            $l['annulable'] = !$l['annulee'] && ($admin || ($l['par'] === $moi->getUserIdentifier() && $l['caisseOuverte']));
            unset($l['caisseOuverte']);
        }
        unset($l);
        $p['lignes'] = $lignes;
        $p['plafond'] = Notes::PLAFOND;

        return $this->json($p);
    }

    #[Route('/api/notes/consommation', methods: ['POST'])]
    public function consommer(Request $requete): JsonResponse
    {
        [$caisse, $personne, $montant] = $this->saisie($requete, false);
        $p = $this->notes->personne($caisse['chapitre_id'], $personne);
        if ($p === null) {
            return $this->json(['detail' => 'Personne inconnue.'], 422);
        }
        if ($p['statut'] !== 'autorise') {
            return $this->json(['detail' => Notes::refus($p['statut']), 'statut' => $p['statut']], 403);
        }
        $solde = $this->ajouter($caisse, $personne, 'consommation', $montant);

        return $this->json(['solde' => $solde, 'seuil' => $p['seuil'], 'alerte' => $solde > $p['seuil'], 'depassePlafond' => $solde > Notes::PLAFOND], 201);
    }

    #[Route('/api/notes/reglement', methods: ['POST'])]
    public function regler(Request $requete): JsonResponse
    {
        [$caisse, $personne, $montant] = $this->saisie($requete, true);
        $erreur = null;
        $regle = 0;
        $solde = $this->ajouter($caisse, $personne, 'reglement', $montant, function (int $solde) use ($montant, &$erreur, &$regle): ?int {
            $m = $montant === 0 ? $solde : $montant;  // « tout » : le solde entier
            if ($m <= 0 || $m > $solde) {
                $erreur = $solde <= 0 ? "Cette personne n'a rien à régler." : 'Le règlement dépasse la note ('.number_format($solde / 100, 2, ',', ' ').' €).';

                return null;
            }
            $regle = $m;

            return $m;
        });
        if ($solde === null) {
            return $this->json(['detail' => $erreur], 422);
        }

        return $this->json(['solde' => $solde, 'regle' => $regle], 201);
    }

    #[Route('/api/notes/lignes/{id}', methods: ['DELETE'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function annuler(string $id): JsonResponse
    {
        $l = $this->base->fetchAssociative('select l.*, (c.fermee_le is null) as ouverte from caisse.note_ligne l join caisse.caisse c on c.id = l.caisse_id where l.id = :i', ['i' => $id]);
        if (!$l || $l['annulee_le'] !== null) {
            throw $this->createNotFoundException();
        }
        $moi = $this->moi();
        if (!$moi->peut('tenir', $l['chapitre_id'])) {
            throw $this->createAccessDeniedException();
        }
        if (!$moi->peut('admin', $l['chapitre_id']) && !($l['par_email'] === $moi->getUserIdentifier() && $l['ouverte'])) {
            return $this->json(['detail' => "Seule l'administration peut annuler une ligne d'une caisse fermée ou saisie par quelqu'un d'autre."], 403);
        }
        $this->base->executeStatement('update caisse.note_ligne set annulee_le = now(), annulee_par = :e where id = :i', ['e' => $moi->getUserIdentifier(), 'i' => $id]);

        return $this->json(['solde' => $this->notes->solde($l['chapitre_id'], $l['personne_id'])]);
    }

    #[Route('/api/notes/demande', methods: ['POST'])]
    public function demander(Request $requete): JsonResponse
    {
        $d = $this->corps($requete);
        $chapitre = $this->chapitre((string) ($d['chapitre'] ?? ''), 'tenir');
        $personne = (string) ($d['personne'] ?? '');
        $p = Uuid::isValid($personne) ? $this->notes->personne($chapitre, $personne) : null;
        if ($p === null) {
            return $this->json(['detail' => 'Personne inconnue.'], 422);
        }
        if ($p['statut'] === 'a_valider') {
            $this->base->executeStatement("insert into caisse.credit_autorisation (chapitre_id, personne_id, decision) values (:c, :p, 'demande') on conflict (chapitre_id, personne_id) do nothing", ['c' => $chapitre, 'p' => $personne]);
        }

        return $this->json($this->notes->personne($chapitre, $personne));
    }

    #[Route('/api/notes/autorisations', methods: ['GET'])]
    public function autorisations(Request $requete): JsonResponse
    {
        $chapitre = $this->chapitre((string) $requete->query->get('chapitre'), 'admin');
        $lignes = $this->base->fetchAllAssociative(
            "select a.personne_id as id, a.decision, a.seuil_rappel as \"seuilRappel\", a.commentaire, a.decide_par as \"decidePar\", a.decide_le as \"decideLe\"
             from caisse.credit_autorisation a where a.chapitre_id = :c and (a.decision <> 'defaut' or a.derogation_en_attente or exists (select 1 from caisse.caisse k where k.id = a.derogation_caisse_id and k.fermee_le is null))
             order by (a.decision = 'demande') desc, a.cree_le", ['c' => $chapitre]);
        foreach ($lignes as &$l) {
            $p = $this->notes->personne($chapitre, $l['id']);
            $l = ['decision' => $l['decision'], 'seuilRappel' => $l['seuilRappel'] === null ? null : (int) $l['seuilRappel'], 'commentaire' => $l['commentaire'],
                'decidePar' => $l['decidePar'], 'decideLe' => $l['decideLe']] + ($p ?? ['id' => $l['id']]);
        }
        unset($l);

        return $this->json($lignes);
    }

    #[Route('/api/notes/autorisations', methods: ['PUT'])]
    public function decider(Request $requete): JsonResponse
    {
        $d = $this->corps($requete);
        $chapitre = $this->chapitre((string) ($d['chapitre'] ?? ''), 'admin');
        $personne = (string) ($d['personne'] ?? '');
        $decision = (string) ($d['decision'] ?? '');
        if (!Uuid::isValid($personne) || $this->notes->personne($chapitre, $personne) === null || !in_array($decision, ['defaut', 'autorise', 'refuse'], true)) {
            return $this->json(['detail' => 'Personne ou décision invalide.'], 422);
        }
        $seuil = $d['seuilRappel'] ?? null;
        if ($seuil !== null && (!is_int($seuil) || $seuil < 100 || $seuil > Notes::PLAFOND)) {
            return $this->json(['detail' => 'Le seuil de rappel est un montant entre 1 € et 50 €.'], 422);
        }
        $actuelle = $this->base->fetchAssociative('select derogation_caisse_id, derogation_en_attente from caisse.credit_autorisation where chapitre_id = :c and personne_id = :p', ['c' => $chapitre, 'p' => $personne]);
        $derogation = $actuelle['derogation_caisse_id'] ?? null;
        $attente = (bool) ($actuelle['derogation_en_attente'] ?? false);
        if (array_key_exists('derogation', $d)) {
            [$derogation, $attente] = [null, false];
            if ($d['derogation'] === true) {
                $derogation = $this->base->fetchOne('select id from caisse.caisse where chapitre_id = :c and fermee_le is null and not speciale', ['c' => $chapitre]) ?: null;
                $attente = $derogation === null;  // pas de caisse ouverte : elle attend la prochaine
            }
        }
        $commentaire = is_string($d['commentaire'] ?? null) && trim($d['commentaire']) !== '' ? mb_substr(trim($d['commentaire']), 0, 300) : null;
        $this->base->executeStatement(
            'insert into caisse.credit_autorisation (chapitre_id, personne_id, decision, seuil_rappel, commentaire, decide_par, decide_le, derogation_caisse_id, derogation_en_attente) values (:c, :p, :d, :s, :k, :e, now(), :g, :a)
             on conflict (chapitre_id, personne_id) do update set decision = :d, seuil_rappel = :s, commentaire = :k, decide_par = :e, decide_le = now(), derogation_caisse_id = :g, derogation_en_attente = :a',
            ['c' => $chapitre, 'p' => $personne, 'd' => $decision, 's' => $seuil, 'k' => $commentaire, 'g' => $derogation, 'a' => $attente, 'e' => $this->moi()->getUserIdentifier()],
            ['a' => \Doctrine\DBAL\ParameterType::BOOLEAN]);

        return $this->json($this->notes->personne($chapitre, $personne));
    }

    private function moi(): Utilisateur
    {
        $u = $this->getUser();
        \assert($u instanceof Utilisateur);

        return $u;
    }

    private function corps(Request $requete): array
    {
        $d = json_decode($requete->getContent(), true);

        return is_array($d) ? $d : [];
    }

    /** Un chapitre valide dont l'utilisateur a le rôle : 422 si l'UUID est faux, 403 sinon. */
    private function chapitre(string $id, string $role): string
    {
        if (!Uuid::isValid($id)) {
            throw new \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException('Chapitre inconnu.');
        }
        if (!$this->moi()->peut($role, $id)) {
            throw $this->createAccessDeniedException();
        }

        return strtolower($id);
    }

    /**
     * La saisie d'une consommation ou d'un règlement : la caisse (ouverte, d'un chapitre de l'utilisateur), la personne, le montant.
     * Pour un règlement « tout », le montant vaut 0 (calculé ensuite).
     *
     * @return array{0: array<string, mixed>, 1: string, 2: int}
     */
    private function saisie(Request $requete, bool $reglement): array
    {
        $d = $this->corps($requete);
        $id = (string) ($d['caisse'] ?? '');
        $caisse = Uuid::isValid($id) ? $this->base->fetchAssociative('select id, chapitre_id, fermee_le from caisse.caisse where id = :i', ['i' => $id]) : false;
        if (!$caisse) {
            throw new \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException('Caisse inconnue.');
        }
        if (!$this->moi()->peut('tenir', $caisse['chapitre_id'])) {
            throw $this->createAccessDeniedException();
        }
        if ($caisse['fermee_le'] !== null) {
            throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException("Cette caisse est fermée : les notes se tiennent pendant qu'une caisse est ouverte.");
        }
        $personne = (string) ($d['personne'] ?? '');
        if (!Uuid::isValid($personne)) {
            throw new \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException('Personne inconnue.');
        }
        if ($reglement && ($d['tout'] ?? false) === true) {
            return [$caisse, $personne, 0];
        }
        $montant = $d['montant'] ?? null;
        if (!is_int($montant) || $montant <= 0 || $montant > Notes::MAX_LIGNE) {
            throw new \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException('Montant invalide (en centimes, 100 € au plus par ligne).');
        }

        return [$caisse, $personne, $montant];
    }

    /**
     * Ajoute la ligne et renvoie le nouveau solde, ou null si le contrôle (fait sous verrou, sur le solde d'avant) la refuse.
     *
     * @param (callable(int): ?int)|null $controle reçoit le solde d'avant et renvoie le montant à inscrire, ou null pour refuser
     */
    private function ajouter(array $caisse, string $personne, string $type, int $montant, ?callable $controle = null): ?int
    {
        $moi = $this->moi();
        $this->base->beginTransaction();
        $this->base->executeStatement('select pg_advisory_xact_lock(hashtext(:k))', ['k' => $caisse['chapitre_id'].$personne]);
        if ($controle !== null && ($montant = $controle($this->notes->solde($caisse['chapitre_id'], $personne))) === null) {
            $this->base->rollBack();

            return null;
        }
        $this->base->executeStatement(
            'insert into caisse.note_ligne (chapitre_id, personne_id, caisse_id, type, montant, par_email, par_personne) values (:c, :p, :k, :t, :m, :e, :q)',
            ['c' => $caisse['chapitre_id'], 'p' => $personne, 'k' => $caisse['id'], 't' => $type, 'm' => $montant, 'e' => $moi->getUserIdentifier(),
                'q' => $moi->getPersonne() !== null && Uuid::isValid($moi->getPersonne()) ? $moi->getPersonne() : null]);
        $solde = $this->notes->solde($caisse['chapitre_id'], $personne);
        $this->base->commit();

        return $solde;
    }
}
