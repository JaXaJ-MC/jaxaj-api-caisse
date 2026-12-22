<?php

namespace App\Security;

use Lexik\Bundle\JWTAuthenticationBundle\Security\User\JWTUserInterface;

/**
 * Utilisateur reconstruit à partir du JWT émis par l'appli comptes.
 * Droits : « application:role » ou « application:role:perimetre » (UUID d'un chapitre). Cette application lit ceux
 * qui commencent par « caisse: » :
 *   caisse:tenir[:chapitre]  ouvrir et fermer la caisse (normale) de son chapitre ;
 *   caisse:admin[:chapitre]  en plus : caisses spéciales, corrections, tableaux de bord (de ce chapitre, ou de tous).
 * Sans périmètre, le droit vaut pour tous les chapitres.
 */
final class Utilisateur implements JWTUserInterface
{
    public const TENIR = 'ROLE_CAISSE_TENIR';
    public const ADMIN = 'ROLE_CAISSE_ADMIN';

    private function __construct(
        private string $email,
        private ?string $compte,
        private ?string $personne,
        private array $droits,
    ) {}

    public static function createFromPayload($username, array $payload): self
    {
        return new self($username, $payload['compte'] ?? null, $payload['personne'] ?? null,
            array_values(array_filter($payload['droits'] ?? [], 'is_string')));
    }

    public function getUserIdentifier(): string { return $this->email; }
    public function getCompte(): ?string { return $this->compte; }
    public function getPersonne(): ?string { return $this->personne; }
    public function getDroits(): array { return $this->droits; }

    /**
     * Les chapitres où l'utilisateur a ce rôle : null = tous, [] = aucun, sinon la liste des UUID.
     * L'administration (admin) emporte le droit de tenir la caisse.
     *
     * @return list<string>|null
     */
    public function chapitres(string $role): ?array
    {
        $roles = $role === 'tenir' ? ['tenir', 'admin'] : [$role];
        $liste = [];
        foreach ($this->droits as $d) {
            $p = explode(':', $d);
            if (($p[0] ?? '') !== 'caisse' || !in_array($p[1] ?? '', $roles, true)) {
                continue;
            }
            if (!isset($p[2]) || $p[2] === '') {
                return null;
            }
            $liste[] = strtolower($p[2]);
        }

        return array_values(array_unique($liste));
    }

    public function peut(string $role, string $chapitre): bool
    {
        $c = $this->chapitres($role);

        return $c === null || in_array(strtolower($chapitre), $c, true);
    }

    public function getRoles(): array
    {
        $roles = ['ROLE_USER'];
        if ($this->chapitres('tenir') !== []) {
            $roles[] = self::TENIR;
        }
        if ($this->chapitres('admin') !== []) {
            $roles[] = self::ADMIN;
        }

        return $roles;
    }

    public function eraseCredentials(): void {}
}
