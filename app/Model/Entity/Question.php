<?php

declare(strict_types=1);

namespace App\Model\Entity;

use App\Helpers\IQuestion;
use App\Helpers\QuestionFactory;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\Common\Collections\ArrayCollection;
use DateTimeImmutable;

/**
 * An instance of one question in a particular test for a particular user.
 */
#[ORM\Entity]
class Question
{
    use CreatableEntity;
    use LocalizableEntity;

    /**
     * @var \Ramsey\Uuid\UuidInterface
     */
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: \Ramsey\Uuid\Doctrine\UuidGenerator::class)]
    protected $id;

    /**
     * @var EnrolledUser|null
     */
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\ManyToOne(targetEntity: EnrolledUser::class, inversedBy: 'questions')]
    protected $enrolledUser;

    /**
     * Reference to template questions group that was actual at the time of creation.
     * @var TemplateQuestionsGroup|null
     */
    #[ORM\ManyToOne(targetEntity: TemplateQuestionsGroup::class)]
    protected $templateQuestionsGroup;

    /**
     * Reference to template question which was actual at the time of creation.
     * @var TemplateQuestion|null
     */
    #[ORM\ManyToOne(targetEntity: TemplateQuestion::class)]
    protected $templateQuestion;

    /**
     * @var Collection<Answer>
     */
    #[ORM\OneToMany(targetEntity: Answer::class, mappedBy: 'question', cascade: ['persist', 'remove'])]
    protected $answers;

    /**
     * This is a reference to the last (by createdAt) answer to this question.
     * This is an optimization to speed up displaying of the results.
     *
     * @var Answer|null
     */
    #[ORM\OneToOne(targetEntity: Answer::class, fetch: 'EAGER', cascade: ['persist', 'detach'])]
    protected $lastAnswer = null;

    /**
     * An index by which the questions are ordered when shown to the user.
     * This should form a continuous sequence (1..N) within one test.
     * @var int
     */
    #[ORM\Column(type: 'integer')]
    protected $ordering;

    /**
     * If points per item are not null, this is the base/offset to/from the points per item are added/subtracted.
     * Otherwise, this is the total points awarded for the question.
     * If positive, the points are awarded for the correct answer.
     * If negative, the points are awarded for the mistakes (negative grading).
     * Note: this is copied value from template group entity.
     * @var int
     */
    #[ORM\Column(type: 'integer')]
    protected $points;

    /**
     * Points awarded for each question sub-item. The $points value is taken as the base/offset.
     * In the case of negative value, points per item are subtracted from the base/offset for each mistake.
     * In the case of positive value, points per item are added to the base/offset for each correct item.
     * If zero, the question is graded only as entirely correct or entirely wrong.
     * Note: this is copied value from template group entity.
     * @var int
     */
    #[ORM\Column(type: 'integer')]
    protected $pointsPerItem;

    /**
     * Type identifier (corresponds to the question processor class).
     * @var string
     */
    #[ORM\Column(type: 'string')]
    protected $type;

    /**
     * Localized caption (topic) of the question for making listings more memorable
     * (copied from question template).
     * @var string
     */
    #[ORM\Column(type: 'string')]
    protected $caption;

    /**
     * JSON-encoded data of the question (data are type-specific).
     * @var string
     */
    #[ORM\Column(type: 'text', length: 65535)]
    protected $data = '';

    /**
     * Number of independently-graded items in the question (extracted from question data via IQuestion).
     * @var int
     */
    #[ORM\Column(type: 'integer')]
    protected $itemsCount = 1;

    /**
     * @param EnrolledUser $enrolledUser
     * @param TemplateQuestionsGroup $templateGroup
     * @param TemplateQuestion $templateQuestion
     * @param int $ordering
     * @param IQuestion $questionData (that will be serialized in JSON, typically an IQuestion object)
     */
    public function __construct(
        EnrolledUser $enrolledUser,
        TemplateQuestionsGroup $templateGroup,
        TemplateQuestion $templateQuestion,
        int $ordering,
        IQuestion $questionData,
    ) {
        $this->createdAt = new DateTimeImmutable();
        $this->answers = new ArrayCollection();
        $this->enrolledUser = $enrolledUser;
        $this->templateQuestionsGroup = $templateGroup;
        $this->templateQuestion = $templateQuestion;
        $this->ordering = $ordering;
        $this->points = $templateGroup->getPoints();
        $this->pointsPerItem = $templateGroup->getPointsPerItem();
        $this->type = $questionData->getType();
        $this->caption = $templateQuestion->getCaptionRaw();
        $this->data = json_encode($questionData);
        $this->itemsCount = $questionData->getItemsCount();
    }

    /*
     * Accessors
     */

    public function getId(): string
    {
        return (string)$this->id;
    }

    public function getEnrolledUser(): EnrolledUser
    {
        return $this->enrolledUser;
    }

    public function getTemplateQuestionsGroup(): TemplateQuestionsGroup
    {
        return $this->templateQuestionsGroup;
    }

    public function getTemplateQuestion(): TemplateQuestion
    {
        return $this->templateQuestion;
    }

    public function getAnswers(): Collection
    {
        return $this->answers;
    }

    public function getLastAnswer(): ?Answer
    {
        return $this->lastAnswer;
    }

    public function setLastAnswer(?Answer $answer): void
    {
        $this->lastAnswer = $answer;
    }

    public function getOrdering(): int
    {
        return $this->ordering;
    }

    public function getPoints(): int
    {
        return $this->points;
    }

    public function getPointsPerItem(): int
    {
        return $this->pointsPerItem;
    }

    /**
     * Determines, whether the question uses negative (subtractive) grading
     * (i.e. awarding negative points for mistakes).
     * @return bool true if the question uses negative grading, false otherwise (regular grading)
     */
    public function hasNegativeGrading(): bool
    {
        return $this->pointsPerItem < 0 || ($this->points < 0 && $this->pointsPerItem === 0);
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getCaption(string $locale, bool $strict = false): string
    {
        return $this->getLocalizedProperty('caption', $locale, $strict);
    }

    public function getData()
    {
        if (!$this->data) {
            return null;
        }

        return json_decode($this->data, true);
    }

    public function getItemsCount(): int
    {
        return $this->itemsCount;
    }

    /**
     * Create an IQuestion object from the question data using the given factory.
     * The $type property is used to determine which IQuestion implementation to create.
     * @param QuestionFactory $factory
     * @return IQuestion
     */
    public function getQuestion(QuestionFactory $factory): IQuestion
    {
        $question = $factory->create($this->getType());
        $question->load($this->getData());
        return $question;
    }

    /**
     * Compute number of points to be awarded for the answer with given number of mistakes and items count
     * using internal grading parameters (points and pointsPerItem).
     * @param int $mistakes number of mistakes in the answer (as returned by evaluateAnswer())
     * @return int number of points to be awarded for the answer (could be negative)
     */
    public function awardPointsForAnswer(int $mistakes): int
    {
        if ($this->pointsPerItem) {
            $points = $this->points;
            if ($this->pointsPerItem > 0) {
                // positive grading: add points for each correct item
                $points += $this->pointsPerItem * ($this->itemsCount - $mistakes);
            } else {
                // negative grading: subtract points for each mistake
                $points += $this->pointsPerItem * $mistakes;
            }
        } else {
            // binary grading: all or nothing
            $points = ($mistakes === 0 && $this->points >= 0) ? $this->points // positive grading
                : (($mistakes > 0 && $this->points < 0) ? $this->points : 0); // negative grading
        }

        return $points;
    }
}
