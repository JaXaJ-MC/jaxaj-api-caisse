<?php

namespace App\Tests;

use Doctrine\DBAL\Connection;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * L'API des caisses avec les jetons de l'appli comptes : ouverture, fermeture, une seule caisse par chapitre,
 * caisses spéciales, périmètre des droits, tableau de bord. Chaque test est annulé à la fin.
 */
class ApiCaisseTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function jeton(array $droits, string $email = 'test@example.org'): array
    {
        $jwt = static::getContainer()->get(JWTEncoderInterface::class)->encode([
            'username' => $email, 'compte' => '0190f1d2-0000-7000-8000-000000000001',
            'personne' => '0190f1d2-0000-7000-8000-000000000002', 'droits' => $droits,
        ]);

        return ['HTTP_AUTHORIZATION' => 'Bearer '.$jwt, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
    }

    private function chapitre(string $nom): string
    {
        return static::getContainer()->get(Connection::class)->fetchOne('select id from annuaire.organisation where nom = :n', ['n' => $nom]);
    }

    private function appel(string $methode, string $url, array $entetes, ?array $corps = null): array
    {
        $this->client->request($methode, $url, [], [], $entetes, $corps === null ? null : json_encode($corps));

        return [$this->client->getResponse()->getStatusCode(), json_decode($this->client->getResponse()->getContent(), true)];
    }

    public function testOuvrirPuisFermerUneCaisse(): void
    {
        $bearn = $this->chapitre('JaXaJ MC Béarn');
        $h = $this->jeton(['caisse:tenir:'.$bearn]);

        [$code, $caisse] = $this->appel('POST', '/api/caisses', $h, ['chapitre' => $bearn, 'libelle' => 'Ouverture mensuelle', 'detail' => ['2000' => 2, '100' => 5]]);
        $this->assertSame(201, $code);
        $this->assertSame('ouverte', $caisse['etat']);
        $this->assertSame(4500, $caisse['ouverture']['total'], 'le serveur calcule le total : 2 × 20 € + 5 × 1 €');
        $this->assertNull($caisse['fermeture']);

        // Quelqu'un d'autre du même chapitre ferme, le lendemain matin.
        $autre = $this->jeton(['caisse:tenir:'.$bearn], 'autre@example.org');
        [$code, $fermee] = $this->appel('POST', '/api/caisses/'.$caisse['id'].'/fermeture', $autre, ['detail' => ['2000' => 10, '500' => 3, '100' => 5], 'commentaire' => 'RAS']);
        $this->assertSame(200, $code);
        $this->assertSame('fermee', $fermee['etat']);
        $this->assertSame(22000, $fermee['fermeture']['total'], '10 × 20 € + 3 × 5 € + 5 × 1 €');
        $this->assertSame(17500, $fermee['recettes'], 'fermeture moins ouverture');
        $this->assertSame('test@example.org', $fermee['ouverture']['par']);
        $this->assertSame('autre@example.org', $fermee['fermeture']['par'], 'les deux noms sont gardés');

        [$code] = $this->appel('POST', '/api/caisses/'.$caisse['id'].'/fermeture', $autre, ['detail' => []]);
        $this->assertSame(409, $code, 'on ne ferme pas deux fois');
    }

    public function testUneSeuleCaisseOuverteParChapitre(): void
    {
        $bearn = $this->chapitre('JaXaJ MC Béarn');
        $h = $this->jeton(['caisse:tenir:'.$bearn]);
        $this->assertSame(201, $this->appel('POST', '/api/caisses', $h, ['chapitre' => $bearn, 'detail' => ['2000' => 1]])[0]);
        [$code, $r] = $this->appel('POST', '/api/caisses', $h, ['chapitre' => $bearn, 'detail' => ['2000' => 1]]);
        $this->assertSame(409, $code);
        $this->assertStringContainsString('déjà ouverte', $r['detail']);
    }

    public function testOnNeTientQueLaCaisseDeSonChapitre(): void
    {
        $bearn = $this->chapitre('JaXaJ MC Béarn');
        $euskadi = $this->chapitre('JaXaJ MC Euskadi');
        $h = $this->jeton(['caisse:tenir:'.$bearn]);
        $this->assertSame(403, $this->appel('POST', '/api/caisses', $h, ['chapitre' => $euskadi, 'detail' => []])[0]);

        // La caisse d'Euskadi, ouverte par son équipe, est invisible et intouchable depuis le Béarn.
        $eus = $this->jeton(['caisse:tenir:'.$euskadi]);
        [, $c] = $this->appel('POST', '/api/caisses', $eus, ['chapitre' => $euskadi, 'detail' => ['2000' => 1]]);
        $this->assertSame(403, $this->appel('GET', '/api/caisses/'.$c['id'], $h)[0]);
        $this->assertSame(403, $this->appel('POST', '/api/caisses/'.$c['id'].'/fermeture', $h, ['detail' => []])[0]);
        [, $liste] = $this->appel('GET', '/api/caisses', $h);
        $this->assertSame([], $liste);
        [, $chapitres] = $this->appel('GET', '/api/chapitres', $h);
        $this->assertSame(['JaXaJ MC Béarn'], array_column($chapitres, 'nom'));
    }

    public function testSansPerimetreToutLesChapitres(): void
    {
        $h = $this->jeton(['caisse:tenir']);
        [, $chapitres] = $this->appel('GET', '/api/chapitres', $h);
        $this->assertCount(4, $chapitres);
        $this->assertSame(201, $this->appel('POST', '/api/caisses', $h, ['chapitre' => $this->chapitre('JaXaJ Productions'), 'detail' => []])[0]);
    }

    public function testLesCaissesSpecialesSontReserveesAAdministration(): void
    {
        $bearn = $this->chapitre('JaXaJ MC Béarn');
        $tenir = $this->jeton(['caisse:tenir:'.$bearn]);
        $this->appel('POST', '/api/caisses', $tenir, ['chapitre' => $bearn, 'detail' => []]);
        $this->assertSame(403, $this->appel('POST', '/api/caisses', $tenir, ['chapitre' => $bearn, 'speciale' => true, 'nom' => 'Bar', 'detail' => []])[0]);

        $admin = $this->jeton(['caisse:admin:'.$bearn], 'admin@example.org');
        $this->assertSame(422, $this->appel('POST', '/api/caisses', $admin, ['chapitre' => $bearn, 'speciale' => true, 'detail' => []])[0], 'une caisse spéciale a un nom');
        $this->assertSame(201, $this->appel('POST', '/api/caisses', $admin, ['chapitre' => $bearn, 'speciale' => true, 'nom' => 'Entrée', 'detail' => []])[0]);
        [$code, $bar] = $this->appel('POST', '/api/caisses', $admin, ['chapitre' => $bearn, 'speciale' => true, 'nom' => 'Bar', 'detail' => ['500' => 4]]);
        $this->assertSame(201, $code, 'malgré la caisse normale déjà ouverte');
        $this->assertSame('Bar', $bar['nom']);

        [, $chapitres] = $this->appel('GET', '/api/chapitres', $admin);
        $this->assertSame(['500' => 4], $chapitres[0]['dernierDetail'], 'le dernier comptage du chapitre');
        $this->assertNull($chapitres[0]['derniereFermeture'], 'aucune caisse fermée pour l\'instant');
        $this->assertCount(3, $chapitres[0]['ouvertes']);
        $this->assertTrue($chapitres[0]['peutOuvrirSpeciale']);
        [, $chapitres] = $this->appel('GET', '/api/chapitres', $tenir);
        $this->assertFalse($chapitres[0]['peutOuvrirSpeciale']);
    }

    public function testComptagesInvalidesEtDroits(): void
    {
        $bearn = $this->chapitre('JaXaJ MC Béarn');
        $h = $this->jeton(['caisse:tenir:'.$bearn]);
        $this->assertSame(422, $this->appel('POST', '/api/caisses', $h, ['chapitre' => $bearn, 'detail' => ['300' => 1]])[0]);
        $this->assertSame(422, $this->appel('POST', '/api/caisses', $h, ['chapitre' => $bearn])[0]);
        $this->assertSame(422, $this->appel('POST', '/api/caisses', $h, ['chapitre' => 'pas-un-uuid', 'detail' => []])[0]);
        $this->assertSame(403, $this->appel('GET', '/api/caisses', $this->jeton(['membres:admin']))[0], 'sans droit de caisse');
        $this->assertSame(401, $this->appel('GET', '/api/caisses', ['HTTP_ACCEPT' => 'application/json'])[0]);
        [, $coupures] = $this->appel('GET', '/api/coupures', $h);
        $this->assertSame(14, count($coupures));
    }

    public function testCorrectionEtTableauDeBord(): void
    {
        $bearn = $this->chapitre('JaXaJ MC Béarn');
        $euskadi = $this->chapitre('JaXaJ MC Euskadi');
        $admin = $this->jeton(['caisse:admin']);
        foreach ([[$bearn, 10000, 25000], [$bearn, 10000, 15000], [$euskadi, 5000, 9000]] as [$chap, $ouv, $fer]) {
            [, $c] = $this->appel('POST', '/api/caisses', $admin, ['chapitre' => $chap, 'detail' => ['100' => $ouv / 100]]);
            $this->assertSame(200, $this->appel('POST', '/api/caisses/'.$c['id'].'/fermeture', $admin, ['detail' => ['100' => $fer / 100]])[0]);
        }
        $this->appel('POST', '/api/caisses', $admin, ['chapitre' => $euskadi, 'detail' => []]);  // une caisse encore ouverte

        [$code, $t] = $this->appel('GET', '/api/tableau-de-bord', $admin);
        $this->assertSame(200, $code);
        $this->assertSame(3, $t['global']['soirees']);
        $this->assertSame(1, $t['global']['ouvertes']);
        $this->assertSame(15000 + 5000 + 4000, $t['global']['recettes']);
        $this->assertSame(8000, $t['global']['moyenne']);
        $par = array_column($t['chapitres'], null, 'nom');
        $this->assertSame(2, $par['JaXaJ MC Béarn']['soirees']);
        $this->assertSame(10000, $par['JaXaJ MC Béarn']['moyenne']);
        $this->assertSame(1, $par['JaXaJ MC Euskadi']['ouvertes']);
        $this->assertSame(0, $par['JaXaJ Productions']['soirees']);
        $this->assertNull($par['JaXaJ Productions']['moyenne']);
        $this->assertSame(date('Y-m'), $t['parMois'][0]['mois']);

        // Un administrateur du seul Béarn ne voit que le Béarn ; tenir ne suffit pas pour le tableau de bord.
        [, $t] = $this->appel('GET', '/api/tableau-de-bord', $this->jeton(['caisse:admin:'.$bearn]));
        $this->assertSame(['JaXaJ MC Béarn'], array_column($t['chapitres'], 'nom'));
        $this->assertSame(403, $this->appel('GET', '/api/tableau-de-bord', $this->jeton(['caisse:tenir']))[0]);
        [, $vide] = $this->appel('GET', '/api/tableau-de-bord?du=2020-01-01&au=2020-12-31', $admin);
        $this->assertSame(0, $vide['global']['soirees']);

        // Correction d'un comptage par l'administration seulement.
        [, $liste] = $this->appel('GET', '/api/caisses?chapitre='.$bearn.'&etat=fermee', $admin);
        $id = $liste[0]['id'];
        $this->assertSame(403, $this->appel('PUT', "/api/caisses/$id/comptages/fermeture", $this->jeton(['caisse:tenir']), ['detail' => []])[0]);
        [$code, $corrigee] = $this->appel('PUT', "/api/caisses/$id/comptages/fermeture", $admin, ['detail' => ['100' => 300]]);
        $this->assertSame(200, $code);
        $this->assertSame(30000, $corrigee['fermeture']['total']);
    }

    public function testLaDerniereFermetureEstProposeeALOuvertureSuivante(): void
    {
        $bearn = $this->chapitre('JaXaJ MC Béarn');
        $h = $this->jeton(['caisse:tenir:'.$bearn]);
        [, $c] = $this->appel('POST', '/api/caisses', $h, ['chapitre' => $bearn, 'detail' => ['2000' => 2]]);
        $this->appel('POST', '/api/caisses/'.$c['id'].'/fermeture', $h, ['detail' => ['2000' => 3, '100' => 5]]);
        [, $chapitres] = $this->appel('GET', '/api/chapitres', $h);
        $f = $chapitres[0]['derniereFermeture'];
        $this->assertSame(6500, $f['total']);
        $this->assertEquals(['2000' => 3, '100' => 5], $f['detail']);
        $this->assertSame($c['id'], $f['caisseId']);
    }
}
