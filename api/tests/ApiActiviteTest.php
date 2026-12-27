<?php

namespace App\Tests;

use Doctrine\DBAL\Connection;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** L'activité d'une personne dans la caisse, pour sa fiche : ce qu'elle a fait, ce qui la concerne, du plus récent au plus ancien. */
class ApiActiviteTest extends WebTestCase
{
    private const CAISSIER = '0190f1d2-0000-7000-8000-000000000002';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function base(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function jeton(array $droits): array
    {
        $jwt = static::getContainer()->get(JWTEncoderInterface::class)->encode([
            'username' => 'caisse@example.org', 'compte' => '0190f1d2-0000-7000-8000-000000000001', 'personne' => self::CAISSIER, 'droits' => $droits,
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

    public function testActivitePar_Sur_EtDroits(): void
    {
        $bearn = $this->chapitre('JaXaJ MC Béarn');
        $euskadi = $this->chapitre('JaXaJ MC Euskadi');
        $admin = $this->jeton(['caisse:admin']);
        [$c0, $caisse] = $this->appel('POST', '/api/caisses', $admin, ['chapitre' => $bearn, 'detail' => ['2000' => 5]]);
        $this->assertSame(201, $c0, json_encode($caisse));
        $p = $this->base()->fetchOne("insert into annuaire.personne (nom, prenom, surnom, date_naissance) values ('Activite', 'Test', 'Zouzou', '1980-01-01') returning id");
        $this->base()->executeStatement("insert into adhesion.adhesion (membre_id, association_id, categorie, periode, exemption) values (:i, :c, 'full_patch', daterange(current_date - 200, null), 'test')", ['i' => $p, 'c' => $bearn]);
        $this->base()->executeStatement("insert into annuaire.contact (entite_id, type, valeur) values (:i, 'telephone', '0600000000'), (:i, 'email', 'a@example.org')", ['i' => $p]);
        $this->base()->executeStatement("insert into annuaire.adresse (entite_id, ligne1, ville) values (:i, '1 rue', 'Pau')", ['i' => $p]);
        foreach ([250, 500, 250] as $m) {
            $this->appel('POST', '/api/notes/consommation', $admin, ['caisse' => $caisse['id'], 'personne' => $p, 'montant' => $m]);
        }
        $this->appel('POST', '/api/notes/reglement', $admin, ['caisse' => $caisse['id'], 'personne' => $p, 'montant' => 300]);

        // Ce qui la concerne : quatre lignes, la plus récente d'abord, faites par le caissier (inconnu de l'annuaire : sans nom).
        [$code, $r] = $this->appel('GET', '/api/personnes/'.$p.'/activite', $admin);
        $this->assertSame(200, $code);
        $this->assertFalse($r['reste']);
        $this->assertCount(4, $r['evenements']);
        $this->assertSame('sur', $r['evenements'][0]['sens']);
        $this->assertSame('caisse', $r['evenements'][0]['app']);
        $this->assertCount(1, array_filter($r['evenements'], fn ($e) => str_starts_with($e['libelle'], 'Règlement de 3,00 € en espèces')));
        $this->assertCount(3, array_filter($r['evenements'], fn ($e) => str_starts_with($e['libelle'], 'Note : +')));
        $this->assertNull($r['evenements'][0]['autre']);

        // Ce que le caissier a fait : l'ouverture, puis les quatre lignes, avec le nom de la personne concernée.
        [, $r] = $this->appel('GET', '/api/personnes/'.self::CAISSIER.'/activite', $admin);
        $this->assertCount(5, $r['evenements']);
        $this->assertSame(['par'], array_values(array_unique(array_column($r['evenements'], 'sens'))));
        $this->assertCount(4, array_filter($r['evenements'], fn ($e) => ($e['autre']['nom'] ?? null) === 'Zouzou'));
        $this->assertCount(1, array_filter($r['evenements'], fn ($e) => str_starts_with($e['libelle'], 'Ouverture de la caisse (JaXaJ MC Béarn), fonds 100,00 €')));
        $dates = array_column($r['evenements'], 'le');
        $triees = $dates;
        rsort($triees);
        $this->assertSame($triees, $dates, 'du plus récent au plus ancien');

        // Limite : 2 événements + « il en reste ».
        [, $r] = $this->appel('GET', '/api/personnes/'.self::CAISSIER.'/activite?limite=2', $admin);
        $this->assertCount(2, $r['evenements']);
        $this->assertTrue($r['reste']);

        // Une ligne annulée le dit.
        $ligne = $this->base()->fetchOne("select id from caisse.note_ligne where personne_id = :p and type = 'consommation' order by fait_le limit 1", ['p' => $p]);
        $this->appel('DELETE', '/api/notes/lignes/'.$ligne, $admin);
        [, $r] = $this->appel('GET', '/api/personnes/'.$p.'/activite', $admin);
        $this->assertCount(1, array_filter($r['evenements'], fn ($e) => str_contains($e['libelle'], 'ligne annulée')));

        // Droits : il faut être administrateur, et on ne voit que les chapitres dont on l'est.
        [$code] = $this->appel('GET', '/api/personnes/'.$p.'/activite', $this->jeton(['caisse:tenir:'.$bearn]));
        $this->assertSame(403, $code);
        [, $r] = $this->appel('GET', '/api/personnes/'.$p.'/activite', $this->jeton(['caisse:admin:'.$euskadi]));
        $this->assertSame([], $r['evenements'], "l'administrateur d'Euskadi ne voit rien du Béarn");
        [, $r] = $this->appel('GET', '/api/personnes/'.$p.'/activite', $this->jeton(['caisse:admin:'.$bearn]));
        $this->assertNotEmpty($r['evenements']);
        [$code] = $this->appel('GET', '/api/personnes/'.$p.'/activite', []);
        $this->assertSame(401, $code);
    }
}
