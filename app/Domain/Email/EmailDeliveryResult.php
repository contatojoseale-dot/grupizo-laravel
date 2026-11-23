<?php

declare(strict_types=1);

namespace App\Domain\Email;

enum EmailDeliveryResult
{
    case Accepted;
    case TemporaryRejection;
    case PermanentRejection;
    case Unknown;
}
