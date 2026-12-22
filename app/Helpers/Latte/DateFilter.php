<?php

declare(strict_types=1);

namespace App\Helpers;

use Nette;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

class LatteDateFilter
{
    use Nette\SmartObject;

    /**
     * Format the date in the default (local) timezone (dates are loaded from the database in UTC).
     */
    public function __invoke(?DateTimeInterface $date, $format = 'j. n. Y (H:i)', $empty = '-'): string
    {
        if (!$date) {
            return $empty;
        }

        // setTimezone() on an immutable object returns a new instance, the result must be used
        $date = DateTimeImmutable::createFromInterface($date)
            ->setTimezone(new DateTimeZone(date_default_timezone_get()));
        return $date->format($format);
    }
}
