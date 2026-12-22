<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Model\Repository\Questions;
use App\Model\Repository\IpAddresses;
use App\Model\Entity\EnrollmentRegistration;
use App\Model\Entity\User;
use Nette\Bridges\ApplicationLatte\LatteFactory;
use DateTimeImmutable;
use Collator;

/**
 * Displays users enrolled for particular test.
 */
final class EnrolledPresenter extends TestHandlingPresenter
{
    /** @var Questions @inject */
    public $questions;

    /** @var IpAddresses @inject */
    public $ipAddresses;

    /** @var LatteFactory @inject */
    public $latteFactory;

    /**
     * Signal handler for AJAX call that locks or unlocks given enrolled user.
     * @param string $enrolledId of the enrolled user
     * @param bool $state new locked state
     */
    public function handleLock(string $id, string $enrolledId, bool $state): void
    {
        $enrolledUser = $this->enrolledUsers->get($enrolledId);
        if (!$enrolledUser) {
            $this->finalizePostError("Enrolled user record no longer exists.");
        }
        if ($id !== $enrolledUser->getTest()->getId()) {
            $this->finalizePostError("Test ID does not match.");
        }

        $enrolledUser->setLocked($state);
        $this->enrolledUsers->persist($enrolledUser);
        $this->enrolledUsers->flush();

        $this->finalizePost($this->link('default', ['id' => $id]));
    }

    /**
     * Signal handler for AJAX call that removes enrolled user and the entire instance of the test.
     * @param string $enrolledId of the enrolled user
     */
    public function handleDeleteEnrolled(string $id, string $enrolledId): void
    {
        $enrolledUser = $this->enrolledUsers->get($enrolledId);
        if (!$enrolledUser) {
            $this->finalizePostError("Enrolled user record no longer exists.");
        }
        if ($id !== $enrolledUser->getTest()->getId()) {
            $this->finalizePostError("Test ID does not match.");
        }

        $registration = $this->enrollmentRegistrations->findOneBy([
            'test' => $id,
            'user' => $enrolledUser->getUser()->getId()
        ]);
        if ($registration === null) {
            $registration = new EnrollmentRegistration($enrolledUser->getTest(), $enrolledUser->getUser());
            $this->enrollmentRegistrations->persist($registration);
        }

        foreach ($enrolledUser->getQuestions() as $question) {
            $question->setLastAnswer(null);
            $this->questions->persist($question);
        }
        $this->enrolledUsers->remove($enrolledUser);
        $this->enrolledUsers->flush();

        $this->finalizePost($this->link('default', ['id' => $id]));
    }

    /**
     * Signal handler for AJAX call that removes enrollment registration of a particular user.
     * @param string $registrationId of the registration
     */
    public function handleDeleteRegistration(string $id, string $registrationId): void
    {
        $registration = $this->enrollmentRegistrations->get($registrationId);
        if (!$registration) {
            $this->finalizePostError("Registration no longer exists.");
        }
        if ($id !== $registration->getTest()->getId()) {
            $this->finalizePostError("Test ID does not match.");
        }

        $this->enrollmentRegistrations->remove($registration);
        $this->enrollmentRegistrations->flush();

        $this->finalizePost($this->link('default', ['id' => $id]));
    }

    /**
     * Automatically invoked permissions check for the Default action.
     * @return bool true if the user has access to display default view
     */
    public function checkDefault(string $id): bool
    {
        if ($this->user->getRole() === User::ROLE_TEACHER) {
            // teacher must be a supervisor
            $test = $this->testTerms->get($id);
            return $test && $test->getSupervisors()->contains($this->user);
        }

        return false;
    }

    public function renderDefault(string $id)
    {
        $this->template->locale = $this->selectedLocale;

        $test = $this->testTerms->get($id);
        if (!$test) {
            $this->error("Test $id does not exist.", 404);
        }
        $this->template->test = $test;

        $enrolledUsers = $test->getEnrolledUsers()->toArray();
        $collator = new Collator('cs_CZ'); // temporary solution, this should be configurable
        usort($enrolledUsers, function ($a, $b) use ($collator) {
            $a = $a->getUser();
            $b = $b->getUser();
            $res = $collator->compare($a->getLastName(), $b->getLastName());
            return $res !== 0 ? $res : $collator->compare($a->getFirstName(), $b->getFirstName());
        });
        $this->template->enrolledUsers = $enrolledUsers;

        $this->template->allEnrolledLocked = count($enrolledUsers) > 0;
        foreach ($enrolledUsers as $enrolled) {
            if (!$enrolled->isLocked()) {
                $this->template->allEnrolledLocked = false;
                break;
            }
        }

        $this->template->questions = $this->questions->getQuestionsOfTestSorted($test);

        $this->template->onlineDateThreshold = new DateTimeImmutable("15 minutes ago");

        $this->template->ipAddresses = $this->ipAddresses->getIpAddressesUsedInTerm($test);
    }
}
