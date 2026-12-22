<?php

declare(strict_types=1);

namespace App\Model\Entity;

use App\Helpers\Grading;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\Common\Collections\ArrayCollection;
use Gedmo\Mapping\Annotation as Gedmo;
use DateTimeImmutable;
use JsonSerializable;

/**
 * An instance of a test which is taken at given time and place.
 * The states of the test are determined by scheduledAt, startedAt, and finishedAt timestamps
 * (more precisely, whether they are still null or not).
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'active_external_id', columns: ['active_external_id'])]
#[Gedmo\SoftDeleteable(fieldName: 'deletedAt', timeAware: false)]
class TestTerm implements JsonSerializable
{
    use CreatableEntity;
    use DeletableEntity;
    use LocalizableEntity;

    /**
     * @var \Ramsey\Uuid\UuidInterface
     */
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: \Ramsey\Uuid\Doctrine\UuidGenerator::class)]
    protected $id;

    #[ORM\ManyToOne(targetEntity: TemplateTest::class)]
    protected $template;

    #[ORM\JoinTable(name: 'test_term_supervisor')]
    #[ORM\ManyToMany(targetEntity: User::class)]
    protected $supervisors;

    #[ORM\OneToMany(targetEntity: EnrolledUser::class, mappedBy: 'test')]
    protected $enrolledUsers;

    #[ORM\OneToMany(targetEntity: EnrollmentRegistration::class, mappedBy: 'test')]
    protected $registrations;

    /**
     * Time when the test is supposed to start.
     * @var DateTimeImmutable|null
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    protected $scheduledAt = null;

    /**
     * Time when the test was actually started.
     * @var DateTimeImmutable|null
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    protected $startedAt = null;

    /**
     * Time when the test was finished.
     * @var DateTimeImmutable|null
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    protected $finishedAt = null;

    /**
     * Time when the test was move to archive (students no longer see the results).
     * @var DateTimeImmutable|null
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    protected $archivedAt = null;

    /**
     * Address or room number that specifies location where the test is taken.
     */
    #[ORM\Column(type: 'string')]
    protected $location;

    /**
     * Optional external identification.
     */
    #[ORM\Column(type: 'string', nullable: true)]
    protected $externalId;

    /**
     * Copy of externalId computed by the database, NULL for deleted terms. It exists only to carry a unique index,
     * so that external IDs are unique among non-deleted terms (NULLs do not collide in unique indices).
     * Never written by Doctrine.
     */
    #[ORM\Column(
        type: 'string',
        nullable: true,
        insertable: false,
        updatable: false,
        columnDefinition: 'VARCHAR(255) GENERATED ALWAYS AS (IF(deleted_at IS NULL, external_id, NULL)) STORED'
    )]
    protected $activeExternalId;

    /**
     * Additional localized note from the supervisor to the students.
     */
    #[ORM\Column(type: 'string')]
    protected $note;

    /**
     * This is a copy of grading column from TemplateTest entity
     * (so that grading does not change with time if the template is updated).
     */
    #[ORM\Column(type: 'string')]
    protected $grading;

    /**
     * Internal cache for deserialized grading object (that wraps the grading algorithm).
     * @var Grading|null
     */
    private $gradingObj = null;

    /**
     * @param TemplateTest $template
     * @param DateTimeImmutable|null $scheduledAt
     * @param string $location
     * @param string $externalId
     * @param string|array $note
     */
    public function __construct(
        TemplateTest $template,
        ?DateTimeImmutable $scheduledAt = null,
        string $location = '',
        ?string $externalId = null,
        $note = ''
    ) {
        $this->createdAt = new DateTimeImmutable();
        $this->template = $template;
        $this->supervisors = new ArrayCollection();
        $this->enrolledUsers = new ArrayCollection();
        $this->registrations = new ArrayCollection();
        $this->scheduledAt = $scheduledAt;
        $this->location = $location;
        $this->externalId = $externalId;
        $this->grading = $template->getGradingRaw(); // copy grading, so it is fixed in time

        if (!is_array($note)) {
            $note = ['en' => (string)$note];
        }
        $this->overwriteNote($note);
    }

    /*
     * Accessors
     */

    public function getId(): string
    {
        return (string)$this->id;
    }

    public function getTemplate(): TemplateTest
    {
        return $this->template;
    }

    public function getCaption(string $locale, bool $strict = false): string
    {
        return $this->getTemplate()->getLocalizedProperty('caption', $locale, $strict);
    }

    public function getCourseId(): ?string
    {
        return $this->getTemplate()->getCourseId();
    }

    public function getSupervisors(): Collection
    {
        return $this->supervisors->filter(
            function (User $user) {
                return $user->getDeletedAt() === null;
            }
        );
    }

    public function getEnrolledUsers(): Collection
    {
        return $this->enrolledUsers->filter(
            function (EnrolledUser $enrolled) {
                return $enrolled->getUser()->getDeletedAt() === null;
            }
        );
    }

    public function getEnrolledUsersIncludingDeleted(): Collection
    {
        return $this->enrolledUsers;
    }

    public function getRegistrations(): Collection
    {
        return $this->registrations;
    }

    public function getScheduledAt(): ?DateTimeImmutable
    {
        return $this->scheduledAt;
    }

    public function setScheduledAt(?DateTimeImmutable $scheduledAt): void
    {
        $this->scheduledAt = $scheduledAt;
    }

    public function getStartedAt(): ?DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function setStartedAt(?DateTimeImmutable $startedAt): void
    {
        $this->startedAt = $startedAt;
    }

    public function startNow(): void
    {
        $this->setStartedAt(new DateTimeImmutable());
    }

    public function getFinishedAt(): ?DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function setFinishedAt(?DateTimeImmutable $finishedAt): void
    {
        $this->finishedAt = $finishedAt;
    }

    public function finishNow(): void
    {
        $this->setFinishedAt(new DateTimeImmutable());
    }

    public function getArchivedAt(): ?DateTimeImmutable
    {
        return $this->archivedAt;
    }

    public function setArchivedAt(?DateTimeImmutable $archivedAt): void
    {
        $this->archivedAt = $archivedAt;
    }

    public function getLocation(): string
    {
        return $this->location;
    }

    public function setLocation(string $location)
    {
        $this->location = $location;
    }

    public function getExternalId(): ?string
    {
        return $this->externalId;
    }

    public function setExternalId(?string $externalId): void
    {
        $this->externalId = $externalId;
    }

    public function getNote(string $locale, bool $strict = false): string
    {
        return $this->getLocalizedProperty('note', $locale, $strict);
    }

    public function setNote(string $locale, string $value): void
    {
        $this->setLocalizedProperty('note', $locale, $value);
    }

    public function overwriteNote(array $translations): void
    {
        $this->overwriteLocalizedProperty('note', $translations);
    }

    public function getGrading(): Grading
    {
        if ($this->gradingObj === null) {
            $grading = $this->grading ? json_decode($this->grading, true) : [];
            $this->gradingObj = new Grading($grading);
        }
        return $this->gradingObj;
    }

    /*
     * Other modifiers
     */

    public function addSupervisor(User $supervisor): void
    {
        $this->supervisors->add($supervisor);
    }

    public function removeSupervisor(User $supervisor): void
    {
        $this->supervisors->removeElement($supervisor);
    }

    public function removeAllSupervisors(): void
    {
        $this->supervisors->clear();
    }

    public function jsonSerialize(): array
    {
        return [
            'id' => $this->getId(),
            'externalId' => $this->getExternalId(),
            'templateId' => $this->getTemplate()->getId(),
            'templateExternalId' => $this->getTemplate()->getExternalId(),
            'supervisors' => $this->getSupervisors()->map(
                function (User $user) {
                    return [
                        'id' => $user->getId(),
                        'externalId' => $user->getExternalId(),
                        'firstName' => $user->getFirstName(),
                        'lastName' => $user->getLastName(),
                        'email' => $user->getEmail()
                    ];
                }
            )->toArray(),
            'scheduledAt' => $this->getScheduledAt()?->getTimestamp(),
            'startedAt' => $this->getStartedAt()?->getTimestamp(),
            'finishedAt' => $this->getFinishedAt()?->getTimestamp(),
            'archivedAt' => $this->getArchivedAt()?->getTimestamp(),
            'location' => $this->getLocation(),
            'note' => $this->getLocalizedStructure('note'),
            'enrolledCount' => $this->getEnrolledUsers()->count(),
            'registrationCount' => $this->getRegistrations()->count(),
            'grading' => $this->getGrading()->jsonSerialize(),
        ];
    }
}
