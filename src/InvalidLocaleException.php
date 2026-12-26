<?php

declare(strict_types=1);

namespace I18next;

/** A language tag that Intl would reject (a RangeError in JavaScript). */
class InvalidLocaleException extends \InvalidArgumentException
{
}
