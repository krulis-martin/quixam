<?php

declare(strict_types=1);

namespace App\Model\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

trait CreatableEntity
{
    /**
     * @var DateTimeImmutable
     */
    #[ORM\Column(type: 'datetime_immutable')]
    protected $createdAt;

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function createdNow(): void
    {
        $this->createdAt = new DateTimeImmutable();
    }

    /**
     * Special setter used for rare cases. Use createdNow() for common usage.
     */
    public function overrideCreatedAt(DateTimeImmutable $createdAt): void
    {
        $this->createdAt = $createdAt;
    }
}
