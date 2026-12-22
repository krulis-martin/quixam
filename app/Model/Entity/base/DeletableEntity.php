<?php

declare(strict_types=1);

namespace App\Model\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

trait DeletableEntity
{
    /**
     * @var DateTimeImmutable|null
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    protected $deletedAt = null;

    public function getDeletedAt(): ?DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function isDeleted(): bool
    {
        return $this->deletedAt !== null;
    }

    // this is for special operations only, the deletedAt value is normally set by SoftDelete plugin...
    public function setDeleted()
    {
        $this->deletedAt = new DateTimeImmutable();
    }
}
