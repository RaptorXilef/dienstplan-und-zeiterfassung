<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\FacilityId;

interface WorkspaceArchiveCodecInterface
{
    public function encode(WorkspaceSnapshot $snapshot): string;

    /**
     * @throws InvalidWorkspaceArchiveException
     */
    public function decode(
        string $zipBinary,
        ?FacilityId $expectedFacilityId = null,
        ?FacilityId $rebindFacilityId = null,
    ): WorkspaceSnapshot;
}
