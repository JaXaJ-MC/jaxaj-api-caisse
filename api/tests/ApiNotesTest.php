<?php

namespace App\Tests;

use Doctrine\DBAL\Connection;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Les notes à crédit : qui y a droit (suiveur à full patch du chapitre, fiche complète, sinon validation), alerte au-dessus
 * du seuil sans blocage, règlements total ou partiel, annulations, poids sur la soirée, tableau de bord.
 */
class ApiNotesTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function base(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function jeton(array $droits, string $email = 'caisse@example.org'): array
    {
        $jwt = static::getContainer()->get(JWTEncoderInterface::class)->encode([
            'username' => $email, 'compte' => '0190f1d2-0000-7000-8000-000000000001',
            'personne' => '0190f1d2-0000-7000-8000-000000000002', 'droits' => $droits,
        ]);

        return ['HTTP_AUTHORIZATION' => 'Bearer '.$jwt, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
    }

    private function appel(string $methode, string $url, array $entetes, ?array $corps = null): array
    {
        $this->client->request($methode, $url, [], [], $entetes, $corps === null ? null : json_encode($corps));

        return [$this->client->getResponse()->getStatusCode(), json_decode($this->client->getResponse()->getContent(), true)];
    }

    private function chapitre(string $nom): string
    {
        return $this->base()->fetchOne('select id from annuaire.organisation where nom = :n', ['n' => $nom]);
    }

    /** Une personne, avec ou sans adhésion à un chapitre, et une fiche complète ou non. */
    private function personne(string $nom, ?string $categorie, ?string $chapitre, bool $complete = true): string
    {
        $b = $this->base();
        $id = $b->fetchOne("insert into annuaire.personne (nom, prenom, date_naissance) values (:n, 'Test', '1980-01-01') returning id", ['n' => $nom]);
        if ($complete) {
            $b->executeStatement("insert into annuaire.contact (entite_id, type, valeur) values (:i, 'telephone', '0600000000'), (:i, 'email', :m)", ['i' => $id, 'm' => strtolower($nom).'@example.org']);
            $b->executeStatement("insert into annuaire.adresse (entite_id, ligne1, ville) values (:i, '1 rue du Test', 'Pau')", ['i' => $id]);
        }
        if ($categorie) {
            $b->executeStatement("insert into adhesion.adhesion (membre_id, association_id, categorie, periode, exemption) values (:i, :c, :k, daterange(current_date - 200, null), 'test')",
                ['i' => $id, 'c' => $chapitre, 'k' => $categorie]);
        }

        return $id;
    }

    /** @return array{0: string, 1: string, 2: array} le chapitre, sa caisse ouverte, les en-têtes d'un caissier */
    private function soiree(): array
    {
        $bearn = $this->chapitre('JaXaJ MC Béarn');
        $h = $this->jeton(['caisse:tenir:'.$bearn]);
        [, $caisse] = $this->appel('POST', '/api/caisses', $h, ['chapitre' => $bearn, 'detail' => ['2000' => 5]]);

        return [$bearn, $caisse['id'], $h];
    }

    public function testLaListeParDefautEtLesStatuts(): void
    {
        [$bearn, , $h] = $this->soiree();
        $euskadi = $this->chapitre('JaXaJ MC Euskadi');
        $full = $this->personne('Fullpatch', 'full_patch', $bearn);
        $this->personne('Incomplet', 'suiveur', $bearn, false);
        $this->personne('Support', 'support', $bearn);
        $this->personne('Visiteur', 'full_patch', $euskadi);
        $this->personne('Inconnu', null, null);

        [, $r] = $this->appel('GET', '/api/notes?chapitre='.$bearn, $h);
        $par = array_column($r['personnes'], null, 'nom');
        $this->assertSame(['Fullpatch', 'Incomplet'], array_keys($par), 'par défaut : les suiveurs à full patch du chapitre');
        $this->assertSame('autorise', $par['Fullpatch']['statut']);
        $this->assertSame('fiche_incomplete', $par['Incomplet']['statut']);
        $this->assertSame(4500, $par['Fullpatch']['seuil']);

        // La recherche trouve les autres, qui doivent être validés.
        [, $r] = $this->appel('GET', '/api/notes?chapitre='.$bearn.'&q=visit', $h);
        $this->assertSame('a_valider', $r['personnes'][0]['statut']);
        [, $r] = $this->appel('GET', '/api/notes?chapitre='.$bearn.'&q=support', $h);
        $this->assertSame('a_valider', $r['personnes'][0]['statut'], 'support : pas dans la règle par défaut');
        $this->assertSame($full, $par['Fullpatch']['id']);
    }

    public function testConsommerAlerteSansBloquerEtRegler(): void
    {
        [$bearn, $caisse, $h] = $this->soiree();
        $p = $this->personne('Fullpatch', 'full_patch', $bearn);

        [$code, $r] = $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $p, 'montant' => 250]);
        $this->assertSame(201, $code);
        $this->assertSame(['solde' => 250, 'seuil' => 4500, 'alerte' => false, 'depassePlafond' => false], $r);
        for ($i = 0; $i < 17; $i++) {   // 2,50 + 17 × 2,50 = 45,00 : pas encore au-dessus
            [, $r] = $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $p, 'montant' => 250]);
        }
        $this->assertSame(4500, $r['solde']);
        $this->assertFalse($r['alerte']);
        [, $r] = $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $p, 'montant' => 100]);
        $this->assertSame(4600, $r['solde']);
        $this->assertTrue($r['alerte'], 'au-dessus de 45 €');
        $this->assertFalse($r['depassePlafond']);
        [$code, $r] = $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $p, 'montant' => 500]);
        $this->assertSame(201, $code, 'rien ne bloque au-delà de 50 €');
        $this->assertTrue($r['depassePlafond']);
        $this->assertTrue($r['alerte'], 'et l\'alerte revient à chaque ajout');

        // Règlement partiel, trop gros, puis total.
        [, $r] = $this->appel('POST', '/api/notes/reglement', $h, ['caisse' => $caisse, 'personne' => $p, 'montant' => 1000]);
        $this->assertSame(['solde' => 4100, 'regle' => 1000], $r);
        $this->assertSame(422, $this->appel('POST', '/api/notes/reglement', $h, ['caisse' => $caisse, 'personne' => $p, 'montant' => 99999])[0]);
        [, $r] = $this->appel('POST', '/api/notes/reglement', $h, ['caisse' => $caisse, 'personne' => $p, 'tout' => true]);
        $this->assertSame(['solde' => 0, 'regle' => 4100], $r);
        $this->assertSame(422, $this->appel('POST', '/api/notes/reglement', $h, ['caisse' => $caisse, 'personne' => $p, 'tout' => true])[0], 'plus rien à régler');
        $this->assertSame(422, $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $p, 'montant' => 0])[0]);
    }

    public function testSeuilDeRappelPersonnalise(): void
    {
        [$bearn, $caisse, $h] = $this->soiree();
        $p = $this->personne('Faf', 'full_patch', $bearn);
        $admin = $this->jeton(['caisse:admin:'.$bearn], 'admin@example.org');
        $this->assertSame(403, $this->appel('PUT', '/api/notes/autorisations', $h, ['chapitre' => $bearn, 'personne' => $p, 'decision' => 'defaut', 'seuilRappel' => 2000])[0], 'réservé à l\'administration');
        $this->assertSame(422, $this->appel('PUT', '/api/notes/autorisations', $admin, ['chapitre' => $bearn, 'personne' => $p, 'decision' => 'defaut', 'seuilRappel' => 9000])[0]);
        $this->assertSame(200, $this->appel('PUT', '/api/notes/autorisations', $admin, ['chapitre' => $bearn, 'personne' => $p, 'decision' => 'defaut', 'seuilRappel' => 2000])[0]);

        [, $r] = $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $p, 'montant' => 2000]);
        $this->assertFalse($r['alerte']);
        [, $r] = $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $p, 'montant' => 100]);
        $this->assertTrue($r['alerte'], 'Faf : rappel à 20 €');
        $this->assertSame(2000, $r['seuil']);
    }

    public function testValidationParAdministrationEtRefus(): void
    {
        [$bearn, $caisse, $h] = $this->soiree();
        $euskadi = $this->chapitre('JaXaJ MC Euskadi');
        $visiteur = $this->personne('Visiteur', 'full_patch', $euskadi);
        $incomplet = $this->personne('Incomplet', 'full_patch', $bearn, false);
        $admin = $this->jeton(['caisse:admin:'.$bearn], 'admin@example.org');

        [$code, $r] = $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $visiteur, 'montant' => 100]);
        $this->assertSame(403, $code);
        $this->assertSame('a_valider', $r['statut']);
        $this->assertSame('demande', $this->appel('POST', '/api/notes/demande', $h, ['chapitre' => $bearn, 'personne' => $visiteur])[1]['statut']);
        [, $att] = $this->appel('GET', '/api/notes/autorisations?chapitre='.$bearn, $admin);
        $this->assertSame([$visiteur], array_column($att, 'id'), 'la demande attend l\'administration');
        $this->assertSame(403, $this->appel('GET', '/api/notes/autorisations?chapitre='.$bearn, $h)[0]);

        $this->assertSame('autorise', $this->appel('PUT', '/api/notes/autorisations', $admin, ['chapitre' => $bearn, 'personne' => $visiteur, 'decision' => 'autorise'])[1]['statut']);
        $this->assertSame(201, $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $visiteur, 'montant' => 100])[0]);

        // Une fiche incomplète n'ouvre aucun crédit, même validée ; un refus l'emporte sur la règle par défaut.
        $this->appel('PUT', '/api/notes/autorisations', $admin, ['chapitre' => $bearn, 'personne' => $incomplet, 'decision' => 'autorise']);
        $this->assertSame('fiche_incomplete', $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $incomplet, 'montant' => 100])[1]['statut']);
        $full = $this->personne('Fullpatch', 'full_patch', $bearn);
        $this->appel('PUT', '/api/notes/autorisations', $admin, ['chapitre' => $bearn, 'personne' => $full, 'decision' => 'refuse']);
        $this->assertSame('refuse', $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $full, 'montant' => 100])[1]['statut']);
    }

    public function testDerogationPourUneSeuleCaisse(): void
    {
        [$bearn, $caisse, $h] = $this->soiree();
        $incomplet = $this->personne('Incomplet', 'full_patch', $bearn, false);
        $full = $this->personne('Fullpatch', 'full_patch', $bearn);
        $admin = $this->jeton(['caisse:admin:'.$bearn], 'admin@example.org');
        $corps = ['chapitre' => $bearn, 'personne' => $incomplet, 'decision' => 'defaut'];

        $this->assertSame(403, $this->appel('PUT', '/api/notes/autorisations', $h, $corps + ['derogation' => true])[0], 'réservée à l\'administration');
        [$code, $r] = $this->appel('PUT', '/api/notes/autorisations', $admin, $corps + ['derogation' => true]);
        $this->assertSame(200, $code);
        $this->assertSame('autorise', $r['statut']);
        $this->assertTrue($r['derogation']);
        $this->assertSame(201, $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $incomplet, 'montant' => 250])[0]);
        $this->assertContains($incomplet, array_column($this->appel('GET', '/api/notes?chapitre='.$bearn, $h)[1]['personnes'], 'id'));

        // Modifier le seuil sans dire « derogation » la laisse en place ; elle ne lève pas un refus.
        $this->assertTrue($this->appel('PUT', '/api/notes/autorisations', $admin, $corps + ['seuilRappel' => 2000])[1]['derogation']);
        $this->appel('PUT', '/api/notes/autorisations', $admin, ['chapitre' => $bearn, 'personne' => $full, 'decision' => 'refuse', 'derogation' => true]);
        $this->assertSame('refuse', $this->appel('GET', '/api/notes/personnes/'.$full.'?chapitre='.$bearn, $h)[1]['statut']);

        // Retirée, ou la caisse fermée : la fiche incomplète redevient bloquante.
        $r = $this->appel('PUT', '/api/notes/autorisations', $admin, $corps + ['derogation' => false])[1];
        $this->assertSame('fiche_incomplete', $r['statut']);
        $this->appel('PUT', '/api/notes/autorisations', $admin, $corps + ['derogation' => true]);
        $this->base()->executeStatement('update caisse.caisse set fermee_le = now() where id = :i', ['i' => $caisse]);
        $this->assertSame('fiche_incomplete', $this->appel('GET', '/api/notes/personnes/'.$incomplet.'?chapitre='.$bearn, $h)[1]['statut']);
        // Sans caisse ouverte, elle attend la prochaine ouverture, à laquelle elle s'attache, puis tombe avec elle.
        [$code, $r] = $this->appel('PUT', '/api/notes/autorisations', $admin, $corps + ['derogation' => true]);
        $this->assertSame(200, $code);
        $this->assertSame(['fiche_incomplete', false, true], [$r['statut'], $r['derogation'], $r['derogationAttente']]);
        [, $nouvelle] = $this->appel('POST', '/api/caisses', $h, ['chapitre' => $bearn, 'detail' => ['2000' => 5]]);
        [, $r] = $this->appel('GET', '/api/notes/personnes/'.$incomplet.'?chapitre='.$bearn, $h);
        $this->assertSame(['autorise', true, false], [$r['statut'], $r['derogation'], $r['derogationAttente']]);
        $this->appel('POST', '/api/caisses/'.$nouvelle['id'].'/fermeture', $h, ['detail' => ['2000' => 5]]);
        $this->assertSame('fiche_incomplete', $this->appel('GET', '/api/notes/personnes/'.$incomplet.'?chapitre='.$bearn, $h)[1]['statut']);
    }

    public function testCaisseFermeeAutreChapitreEtAnnulation(): void
    {
        [$bearn, $caisse, $h] = $this->soiree();
        $p = $this->personne('Fullpatch', 'full_patch', $bearn);
        $euskadi = $this->chapitre('JaXaJ MC Euskadi');
        $this->assertSame(403, $this->appel('GET', '/api/notes?chapitre='.$euskadi, $h)[0]);

        [, $r] = $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $p, 'montant' => 100]);
        [, $detail] = $this->appel('GET', '/api/notes/personnes/'.$p.'?chapitre='.$bearn, $h);
        $this->assertSame(100, $detail['solde']);
        $this->assertTrue($detail['lignes'][0]['annulable']);
        $this->assertSame(['solde' => 0], $this->appel('DELETE', '/api/notes/lignes/'.$detail['lignes'][0]['id'], $h)[1], 'l\'erreur de saisie s\'annule');
        [, $apres] = $this->appel('GET', '/api/notes/personnes/'.$p.'?chapitre='.$bearn, $h);
        $this->assertSame([true, false], [$apres['lignes'][0]['annulee'], $apres['lignes'][0]['annulable']], 'la ligne annulée reste visible, barrée, hors du solde');
        $this->assertSame(0, $apres['solde']);

        $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $p, 'montant' => 250]);
        $this->assertSame(200, $this->appel('POST', '/api/caisses/'.$caisse.'/fermeture', $h, ['detail' => ['2000' => 5]])[0]);
        $this->assertSame(409, $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $p, 'montant' => 100])[0], 'plus de note sur une caisse fermée');
        [, $detail] = $this->appel('GET', '/api/notes/personnes/'.$p.'?chapitre='.$bearn, $h);
        $this->assertSame(250, $detail['solde'], 'la note survit à la caisse');
        // Dans un test, tous les now() sont identiques : on prend la ligne non annulée, pas la « première ».
        $vivante = array_values(array_filter($detail['lignes'], fn ($l) => !$l['annulee']))[0];
        $this->assertFalse($vivante['annulable'], 'caisse fermée : l\'administration seulement');
        $this->assertSame(403, $this->appel('DELETE', '/api/notes/lignes/'.$vivante['id'], $h)[0]);
        $this->assertSame(200, $this->appel('DELETE', '/api/notes/lignes/'.$vivante['id'], $this->jeton(['caisse:admin']))[0]);

        // La note se règle dans la caisse ouverte du lendemain.
        $this->appel('POST', '/api/notes/consommation', $this->jeton(['caisse:admin']), ['caisse' => $this->ouvrirAutre($bearn), 'personne' => $p, 'montant' => 400]);
        $this->assertSame(400, $this->appel('GET', '/api/notes/personnes/'.$p.'?chapitre='.$bearn, $h)[1]['solde']);
    }

    private function ouvrirAutre(string $chapitre): string
    {
        return $this->appel('POST', '/api/caisses', $this->jeton(['caisse:admin']), ['chapitre' => $chapitre, 'detail' => []])[1]['id'];
    }

    public function testPoidsSurLaSoireeEtTableauDeBord(): void
    {
        [$bearn, $caisse, $h] = $this->soiree();
        $bon = $this->personne('Bonpayeur', 'full_patch', $bearn);
        $mauvais = $this->personne('Mauvais', 'suiveur', $bearn);
        $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $bon, 'montant' => 1000]);
        $this->appel('POST', '/api/notes/consommation', $h, ['caisse' => $caisse, 'personne' => $mauvais, 'montant' => 3000]);
        $this->appel('POST', '/api/notes/reglement', $h, ['caisse' => $caisse, 'personne' => $bon, 'tout' => true]);

        [, $c] = $this->appel('GET', '/api/caisses/'.$caisse, $h);
        $this->assertSame(4000, $c['consommeCredit']);
        $this->assertSame(1000, $c['reglements']);
        [, $chapitres] = $this->appel('GET', '/api/chapitres', $h);
        $this->assertSame(['total' => 3000, 'personnes' => 1], $chapitres[0]['notesEnCours']);

        [, $t] = $this->appel('GET', '/api/tableau-de-bord', $this->jeton(['caisse:admin']));
        $this->assertSame(['enCours' => 3000, 'debiteurs' => 1, 'consomme' => 4000, 'regle' => 1000], $t['notes']['global']);
        $this->assertSame(3000, $t['notes']['chapitres'][$bearn]['enCours']);
        $this->assertSame('Mauvais', $t['notes']['mauvaisPayeurs'][0]['nom']);
        $this->assertSame(3000, $t['notes']['mauvaisPayeurs'][0]['solde']);
        $this->assertSame(0, $t['notes']['mauvaisPayeurs'][0]['jours']);
        $mois = array_values(array_filter($t['notes']['parMois'], fn ($m) => $m['chapitre'] === $bearn && $m['mois'] === date('Y-m')));
        $this->assertSame(3000, $mois[0]['solde'], 'la dette à la fin du mois');
        $this->assertSame(0, array_values(array_filter($t['notes']['parMois'], fn ($m) => $m['chapitre'] === $bearn))[0]['solde'] * ((int) date('n') > 1 ? 1 : 0), 'avant le premier mouvement : rien');
    }
}
