<?php

declare(strict_types=1);

namespace App\Model\Entity;

use Doctrine\ORM\Mapping as ORM;
use DateTimeImmutable;

/**
 * A registration of an user for enrollment.
 * Registration is handled separately since it may be done by supervisors before the user actually registers.
 * ExternalIDs and emails can be used to identify users (beside the actual user IDs).
 */
#[ORM\Table]
#[ORM\UniqueConstraint(columns: ['test_id', 'user_id'])]
#[ORM\Entity]
class EnrollmentRegistration
{
    use CreatableEntity;

    /**
     * @var \Ramsey\Uuid\UuidInterface
     */
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: \Ramsey\Uuid\Doctrine\UuidGenerator::class)]
    protected $id;

    #[ORM\ManyToOne(targetEntity: TestTerm::class, inversedBy: 'registrations')]
    protected $test;

    #[ORM\ManyToOne(targetEntity: User::class, fetch: 'EAGER')]
    protected $user = null;

    #[ORM\Column(type: 'string', nullable: true)]
    protected $email = null;

    #[ORM\Column(type: 'string', nullable: true)]
    protected $externalId = null;

    /**
     * @param TestTerm $test
     * @param User|null $user
     */
    public function __construct(TestTerm $test, ?User $user = null)
    {
        $this->createdAt = new DateTimeImmutable();
        $this->test = $test;
        $this->user = $user;
    }

    /*
     * Accessors
     */

    public function getId(): string
    {
        return (string)$this->id;
    }

    public function getTest(): TestTerm
    {
        return $this->test;
    }

    public function getUser(): ?User
    {
        return $this->user && $this->user->getDeletedAt() === null ? $this->user : null;
    }

    public function setUser(User $user): void
    {
        $this->user = $user;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): void
    {
        $this->email = $email;
    }

    public function getExternalId(): ?string
    {
        return $this->externalId;
    }

    public function setExternalId(string $externalId): void
    {
        $this->externalId = $externalId;
    }
}
