<?php

namespace App\Service;

/**
 * Un comptage d'espèces : combien de chaque billet ou pièce. Le total est toujours recalculé ici, jamais pris
 * tel que l'envoie le client. Les clés sont les valeurs en centimes (« 2000 » = un billet de 20 €).
 */
final class Comptage
{
    /** Au-delà, c'est une faute de frappe plutôt qu'un comptage. */
    public const MAX_PAR_COUPURE = 10000;

    /**
     * @param mixed     $detail   {"2000": 3, "50": 12} ; les coupures à zéro sont écartées
     * @param list<int> $valeurs  les coupures connues, en centimes
     * @return array{detail: array<string, int>, total: int}
     * @throws \InvalidArgumentException si une coupure est inconnue ou un nombre invalide
     */
    public static function normaliser(mixed $detail, array $valeurs): array
    {
        if (!is_array($detail)) {
            throw new \InvalidArgumentException('Le comptage doit indiquer combien de chaque billet ou pièce.');
        }
        $net = [];
        $total = 0;
        foreach ($detail as $valeur => $nombre) {
            if (!in_array((int) $valeur, $valeurs, true) || (string) (int) $valeur !== (string) $valeur) {
                throw new \InvalidArgumentException(sprintf('Coupure inconnue : %s.', $valeur));
            }
            if (is_string($nombre) && ctype_digit($nombre)) {
                $nombre = (int) $nombre;
            }
            if (!is_int($nombre) || $nombre < 0 || $nombre > self::MAX_PAR_COUPURE) {
                throw new \InvalidArgumentException(sprintf('Nombre invalide pour la coupure %s.', $valeur));
            }
            if ($nombre > 0) {
                $net[(string) (int) $valeur] = $nombre;
                $total += (int) $valeur * $nombre;
            }
        }
        krsort($net, SORT_NUMERIC);

        return ['detail' => $net, 'total' => $total];
    }
}
