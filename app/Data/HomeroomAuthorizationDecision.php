<?php

namespace App\Data;

use App\Enums\HomeroomAuthorizationStatus;
use App\Models\RiwayatWaliKelas;

class HomeroomAuthorizationDecision
{
    public function __construct(
        public HomeroomAuthorizationStatus $status,
        public bool $canRead,
        public bool $canManage,
        public ?RiwayatWaliKelas $assignment = null,
        public ?PlacementHistoryLookup $placement = null,
        public bool $masterMismatch = false,
    ) {}
}
