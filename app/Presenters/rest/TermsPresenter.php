<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Model\Entity\EnrolledUser;
use App\Model\Entity\Question;
use App\Model\Entity\TemplateTest;
use App\Model\Entity\TestTerm;
use App\Model\Entity\User;
use App\Model\Repository\Answers;
use App\Model\Repository\EnrollmentRegistrations;
use App\Model\Repository\Questions;
use App\Model\Repository\TestTerms;
use App\Model\Repository\TemplateTests;
use App\Model\Repository\Users;
use App\Helpers\Questions\QuestionText;
use App\Helpers\QuestionFactory;
use App\Helpers\TestOrchestrator;
use App\Exceptions\BadRequestException;
use App\Exceptions\ForbiddenRequestException;
use App\Exceptions\NotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use DateTimeImmutable;
use Throwable;

/**
 * A presenter that provides REST API for managing test terms.
 * The presenter is accessible only for teachers and admins.
 */
final class RestTermsPresenter extends RestPresenter
{
    /** @var EnrollmentRegistrations @inject */
    public $enrollmentRegistrations;

    /** @var TestTerms @inject */
    public $terms;

    /** @var TemplateTests @inject */
    public $templateTests;

    /** @var Users @inject */
    public $users;

    /** @var Questions @inject */
    public $questions;

    /** @var Answers @inject */
    public $answers;

    /** @var QuestionFactory @inject */
    public $questionFactory;

    /** @var TestOrchestrator @inject */
    public $testOrchestrator;

    protected function startup()
    {
        parent::startup();
        if ($this->user->getRole() === User::ROLE_STUDENT) {
            $this->error("The endpoint is not accessible for students.", 403);
        }
    }

    /**
     * Return all terms the user manages or supervises.
     */
    public function actionDefault(?string $testId = null): void
    {
        if ($this->user->isAdmin()) {
            $criteria = ['archivedAt' => null];
            if ($testId) {
                $testTemplate = $this->templateTests->findOneBy(['externalId' => $testId]);
                if (!$testTemplate) {
                    throw new NotFoundException("Test template with ID $testId not found.");
                }
                $criteria['template'] = $testTemplate;
            }
            $terms = $this->terms->findBy($criteria);
        } else {
            $terms = $this->terms->getTermsUserSupervisesOrManages($this->user, $testId);
        }
        $this->sendSuccessResponse($terms);
    }

    public function checkAddTerm(string $testId): void
    {
        /** @var TemplateTest|null $test */
        $test = $this->templateTests->findOneBy(['externalId' => $testId]);
        if (!$test) {
            throw new NotFoundException("Test template with ID $testId not found.");
        }

        if (!$test->isOwner($this->user)) {
            throw new ForbiddenRequestException("You are not an owner of the test template $testId.");
        }
    }

    /**
     * Add a new term based on given test template. If the term exists (identified by external ID),
     * update it instead. The term must not have started or been archived.
     * @param string $testId external ID of the test template
     * POST parameters:
     * - externalId (?string): external ID of the term (optional)
     * - scheduledAt (?int): timestamp when the term is scheduled to start (optional)
     * - location (?string): location of the term (optional)
     * - note (?array): localized note for the term [ locale => text ] (optional)
     * - supervisors (?array): array of users that will be associated as supervisors;
     *                         each value is an associative array with exactly one of the keys
     *                         "id", "externalId", or "email", that identifies the user
     */
    public function actionAddTerm(string $testId): void
    {
        // prepare data from the body
        $externalId = array_key_exists('externalId', $this->body) ? $this->body['externalId'] : null;
        if ($externalId !== null) {
            $externalId = is_string($externalId) ? trim($externalId) : '';
            if (!$externalId || mb_strlen($externalId) > 255) {
                throw new BadRequestException("External ID must be a non-empty string of at most 255 characters.");
            }
        }

        $scheduledAt = !empty($this->body['scheduledAt'])
            ? (new DateTimeImmutable())->setTimestamp($this->body['scheduledAt']) : null;
        $location = !empty($this->body['location']) ? trim($this->body['location']) : '';
        $note = $this->body['note'] ?? null;

        // get the supervisors first, so we are sure they exist
        $supervisors = [];
        foreach ($this->body['supervisors'] ?? [] as $u) {
            if (!is_array($u) || count($u) !== 1 || !in_array(array_keys($u)[0], ['id', 'email', 'externalId'])) {
                throw new BadRequestException(
                    "User is identified by an array with exactly one of the keys 'id', 'email', or 'externalId'"
                );
            }
            $supervisors[] = $this->users->findByMultiOrThrow(
                $u['id'] ?? null,
                $u['email'] ?? null,
                $u['externalId'] ?? null
            );
        }

        // create or update the term
        $term = $externalId ? $this->terms->findOneBy(['externalId' => $externalId]) : null;
        if ($term) {
            // update existing
            if ($term->getStartedAt() !== null || $term->getArchivedAt() !== null) {
                throw new BadRequestException("Only terms that have not started or been archived can be updated.");
            }
            if ($term->getTemplate()->getExternalId() !== $testId) {
                throw new BadRequestException("External ID $externalId is already used by another term.");
            }

            $term->setScheduledAt($scheduledAt);
            $term->setLocation($location);
            if (!is_array($note)) {
                $note = ['en' => (string)$note];
            }
            $term->overwriteNote($note);
            $term->removeAllSupervisors(); // so they can be re-filled later
        } else {
            // create new
            $testTemplate = $this->templateTests->findOneBy(['externalId' => $testId]);
            try {
                $term = new TestTerm($testTemplate, $scheduledAt, $location, $externalId, $note);
            } catch (Throwable $e) {
                throw new BadRequestException("Invalid input data: " . $e->getMessage());
            }
        }

        // fill in the supervisors
        foreach ($supervisors as $s) {
            $term->addSupervisor($s);
        }

        try {
            $this->terms->persist($term);
        } catch (UniqueConstraintViolationException $e) {
            // the external ID was taken by a concurrent request between the lookup above and this flush
            throw new BadRequestException(
                "External ID $externalId is already used by another term (possibly created by a concurrent request)."
            );
        }
        $this->sendSuccessResponse($term);
    }

    public function checkRemoveTerm(string $id): void
    {
        $term = $this->terms->findOrThrow($id);
        if ($term->getArchivedAt() !== null) {
            throw new BadRequestException("Cannot remove an archived term.");
        }
        if ($term->getEnrolledUsers()->count() > 0) {
            throw new BadRequestException("Cannot remove a term with enrolled users.");
        }
        if (!$term->getTemplate()->isOwner($this->user)) {
            throw new ForbiddenRequestException("You are not an owner of the test template of term $id.");
        }
    }

    /**
     * Remove a term. The term must not have any registered or enrolled users.
     * @param string $id internal ID of the term to be removed
     */
    public function actionRemoveTerm(string $id): void
    {
        $term = $this->terms->findOrThrow($id);
        $this->terms->remove($term);
        $this->sendSuccessResponse("OK");
    }

    public function checkRegisterUsers(string $id): void
    {
        $term = $this->terms->findOrThrow($id);
        if (!$term->getTemplate()->isOwner($this->user)) {
            throw new ForbiddenRequestException("You are not an owner of the test template of term $id.");
        }
    }

    /**
     * Register users for a term. The term must not have started yet.
     * @param string $id internal ID of the term for which the users should be registered
     * POST parameters:
     * - users: array of user to be registered;
     *          each value is an associative array with exactly one of the keys
     *          "id", "externalId", or "email", that identifies the user
     */
    public function actionRegisterUsers(string $id): void
    {
        $term = $this->terms->findOrThrow($id);
        if ($term->getArchivedAt() !== null) {
            throw new BadRequestException("Cannot register users for an archived term.");
        }
        if ($term->getFinishedAt() !== null) {
            throw new BadRequestException("Cannot register users for a term that has already finished.");
        }

        // prepare registration entities from the data in the body
        $registrations = [];
        foreach ($this->body['users'] ?? [] as $u) {
            if (!$u || !is_array($u)) {
                throw new BadRequestException(
                    "User is identified by an array with at least one of the keys 'id', 'email', or 'externalId'"
                );
            }

            foreach (array_keys($u) as $key) {
                if (!in_array($key, ['id', 'email', 'externalId'])) {
                    throw new BadRequestException(
                        "User is identified by an array with at least one of the keys 'id', 'email', or 'externalId'"
                    );
                }
            }

            $user = $this->users->findByMulti(
                $u['id'] ?? null,
                $u['email'] ?? null,
                $u['externalId'] ?? null
            );
            if (!$user && empty($u['externalId']) && empty($u['email'])) {
                throw new NotFoundException(
                    "User not found and no external identification was provided.\n" . json_encode($u)
                );
            }

            // try to find the user among the enrolled users of the term, so we don't create a duplicate registration
            if (
                $user && $term->getEnrolledUsers()->filter(
                    function (EnrolledUser $enrolled) use ($user) {
                        return $enrolled->getUser() === $user;
                    }
                )->count() > 0
            ) {
                continue; // skipping, the user is already enrolled
            }

            // create or update the registration
            $externalId = $u['externalId'] ?? null;
            $email = $u['email'] ?? null;
            $reg = $this->enrollmentRegistrations->findOrCreateRegistration($term, $user, $externalId, $email);
            if ($externalId) {
                $reg->setExternalId($u['externalId']);
            }
            if ($email) {
                $reg->setEmail($u['email']);
            }
            $registrations[] = $reg;
        }

        // persist the registrations
        foreach ($registrations as $r) {
            $this->enrollmentRegistrations->persist($r, false);
        }
        $this->enrollmentRegistrations->flush();
        $this->sendSuccessResponse("OK");
    }

    public function checkAnswers(string $id): void
    {
        $term = $this->terms->findOrThrow($id);
        if (!$term->getTemplate()->isOwner($this->user)) {
            throw new ForbiddenRequestException("You are not an owner of the test template of term $id.");
        }
    }

    /**
     * @GET
     * Fetch all text answers (and corresponding questions) for a finished term.
     * @param string $id internal ID of the term
     * This might be extended in the future to support filtering and more question types!
     */
    public function actionAnswers(string $id): void
    {
        $term = $this->terms->findOrThrow($id);
        if ($term->getFinishedAt() === null) {
            throw new BadRequestException("The term has not finished yet.");
        }

        $result = [];
        /** @var EnrolledUser $enrolled  */
        foreach ($term->getEnrolledUsers() as $enrolled) {
            /** @var Question $question  */
            foreach ($enrolled->getQuestions() as $question) {
                if ($question->getType() === QuestionText::TYPE && $question->getLastAnswer() !== null) {
                    $questionData = $question->getQuestion($this->questionFactory);
                    $result[] = [
                        'id' => $question->getId(),
                        'userId' => $enrolled->getUser()->getExternalId(),
                        'questionTemplateId' => $question->getTemplateQuestion()->getExternalId(),
                        'questionCs' => $questionData->getText('cs'),
                        'questionEn' => $questionData->getText('en'),
                        'answer' => $question->getLastAnswer()->getAnswer(),
                        'referenceAnswerCs' => $questionData->getCorrectAnswer('cs'),
                        'referenceAnswerEn' => $questionData->getCorrectAnswer('en'),
                    ];
                }
            }
        }
        $this->sendSuccessResponse($result);
    }

    public function checkGradeAnswer(string $id): void
    {
        $question = $this->questions->findOrThrow($id);
        if (!$question->getTemplateQuestionsGroup()->getTest()->isOwner($this->user)) {
            throw new ForbiddenRequestException("You are not an owner of the test template of question $id.");
        }
    }

    /**
     * @param string $id internal ID of the question to be graded
     * @POST parameters:
     * - publicComment (string|null): public comment for the answer
     * - privateComment (string|null): private comment for the answer
     * - points (int|null): points assigned to the last answer
     * - correctness (float|null): correctness assigned to the last answer
     * Items that are not provided (null) will not be changed.
     */
    public function actionGradeAnswer(string $id)
    {
        $question = $this->questions->findOrThrow($id);
        if ($question->getLastAnswer() === null) {
            throw new BadRequestException("The question has no answer to grade.");
        }

        $lastAnswer = $question->getLastAnswer();
        $changed = false;

        if (array_key_exists('publicComment', $this->body) && $this->body['publicComment'] !== null) {
            $publicComment = (string)$this->body['publicComment'];
            /** @phpstan-ignore booleanOr.leftAlwaysFalse */
            $changed = $changed || $lastAnswer->getPublicComment() !== $publicComment;
            $lastAnswer->setPublicComment($publicComment);
        }

        if (array_key_exists('privateComment', $this->body) && $this->body['privateComment'] !== null) {
            $privateComment = (string)$this->body['privateComment'];
            $changed = $changed || $lastAnswer->getPrivateComment() !== $privateComment;
            $lastAnswer->setPrivateComment($privateComment);
        }

        if (array_key_exists('points', $this->body) && $this->body['points'] !== null) {
            $points = (int)$this->body['points'];
            if ($lastAnswer->getPoints() !== $points) {
                $changed = true;
                $lastAnswer->setPoints($points);
                $this->testOrchestrator->updateScore($lastAnswer->getQuestion()->getEnrolledUser());
            }
        }

        if (array_key_exists('correctness', $this->body) && $this->body['correctness'] !== null) {
            $correctness = (float)$this->body['correctness'];
            $changed = $changed || $lastAnswer->getCorrectness() !== $correctness;
            $lastAnswer->setCorrectness($correctness);
        }

        if ($changed) {
            $this->answers->persist($lastAnswer);
        }

        $this->sendSuccessResponse([
            'changed' => $changed
        ]);
    }
}
