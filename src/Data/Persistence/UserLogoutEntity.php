<?php
declare(strict_types=1);

namespace SmolCms\Data\Persistence;

use SmolCms\Service\DB\Attribute\Entity;
use SmolCms\Service\DB\Attribute\Id;

/** The per-user generation used to invalidate older authenticated sessions. */
#[Entity('user')]
class UserLogoutEntity
{
    public function __construct(
        #[Id]
        private ?int $id,
        private int $logoutGeneration,
    )
    {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getLogoutGeneration(): int
    {
        return $this->logoutGeneration;
    }

    public function setLogoutGeneration(int $logoutGeneration): void
    {
        $this->logoutGeneration = $logoutGeneration;
    }
}
