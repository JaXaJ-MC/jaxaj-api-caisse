<?php

namespace App\Tests;

use App\Service\Comptage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ComptageTest extends TestCase
{
    private const VALEURS = [2000, 500, 100, 50, 1];

    public function testLeTotalEstRecalcule(): void
    {
        $c = Comptage::normaliser(['2000' => 3, '50' => 12, '1' => '7', '100' => 0], self::VALEURS);
        $this->assertSame(6000 + 600 + 7, $c['total']);
        $this->assertSame(['2000' => 3, '50' => 12, '1' => 7], $c['detail'], 'les coupures à zéro sont écartées, les plus grandes en premier');
    }

    public function testUnComptageVideValZero(): void
    {
        $this->assertSame(0, Comptage::normaliser([], self::VALEURS)['total']);
    }

    #[DataProvider('invalides')]
    public function testRefuseLesValeursInvalides(mixed $detail): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Comptage::normaliser($detail, self::VALEURS);
    }

    public static function invalides(): iterable
    {
        yield 'pas un tableau' => ['trois'];
        yield 'coupure inconnue' => [['300' => 1]];
        yield 'coupure décimale' => [['20.5' => 1]];
        yield 'nombre négatif' => [['2000' => -1]];
        yield 'nombre décimal' => [['2000' => 1.5]];
        yield 'nombre absurde' => [['1' => 100000]];
        yield 'texte' => [['2000' => 'abc']];
    }
}
