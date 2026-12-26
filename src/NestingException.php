<?php

declare(strict_types=1);

namespace I18next;

/** $t() nesting that goes around in a loop (i18next itself overflows the stack). */
class NestingException extends \RuntimeException
{
}
