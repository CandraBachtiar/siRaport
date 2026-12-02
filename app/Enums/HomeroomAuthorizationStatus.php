<?php

namespace App\Enums;

enum HomeroomAuthorizationStatus: string
{
    case Active = 'active';
    case Historical = 'historical';
    case SuccessorReadOnly = 'successor_read_only';
    case Legacy = 'legacy';
    case None = 'none';
    case Unknown = 'unknown';
    case Conflict = 'conflict';
    case Incomplete = 'incomplete';
    case StudentNotPlaced = 'student_not_placed';
    case PartialCoverage = 'partial_coverage';
}
