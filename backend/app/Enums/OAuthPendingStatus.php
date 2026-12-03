<?php

declare(strict_types=1);

namespace App\Enums;

enum OAuthPendingStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Denied = 'denied';
    case Completed = 'completed';
}
