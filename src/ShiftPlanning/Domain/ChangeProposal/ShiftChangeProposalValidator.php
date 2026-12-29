<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain\ChangeProposal;

use App\SharedKernel\Domain\TimeRange;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;

final readonly class ShiftChangeProposalValidator
{
    public function __construct(
        private AbsenceCodeCatalog $absenceCatalog = new AbsenceCodeCatalog(),
    ) {
    }

    /**
     * @throws \InvalidArgumentException when any domain rule is violated
     */
    public function validate(ShiftChangeProposalValidationInput $input): void
    {
        $dayOfWeek = (int) $input->workDate->format('N');
        if ($dayOfWeek > 5) {
            throw new \InvalidArgumentException('Das gewaehlte Datum muss ein Werktag (Montag bis Freitag) sein.');
        }

        if ($input->initiatorBlock1 === null) {
            throw new \InvalidArgumentException('Fuer den neuen Dienst muss mindestens Dienstblock 1 (von - bis) angegeben werden.');
        }

        $this->assertValidBlocks($input->initiatorBlock1, $input->initiatorBlock2, 'Eigener Dienst');

        if ($input->type === ShiftChangeProposalType::ShiftSwap) {
            if ($input->partnerWorkDate !== null && (int) $input->partnerWorkDate->format('N') > 5) {
                throw new \InvalidArgumentException('Das gewaehlte Tausch-Datum des Partners muss ein Werktag (Montag bis Freitag) sein.');
            }

            if ($input->partnerStaffId === null) {
                throw new \InvalidArgumentException('Fuer einen Diensttausch muss ein Tauschpartner ausgewaehlt werden.');
            }

            if ($input->initiatorStaffId->equals($input->partnerStaffId)) {
                throw new \InvalidArgumentException('Ein Diensttausch erfordert zwei unterschiedliche Mitarbeitende.');
            }

            if ($input->partnerBlock1 === null) {
                throw new \InvalidArgumentException('Fuer den Tauschpartner muessen die neuen Dienstzeiten (von - bis) explizit angegeben werden.');
            }

            $this->assertValidBlocks($input->partnerBlock1, $input->partnerBlock2, 'Dienst Tauschpartner');

            return;
        }

        if ($input->partnerBlock1 !== null || $input->partnerBlock2 !== null) {
            throw new \InvalidArgumentException('Bei Zeitanpassung, Krankheitsvertretung oder Schichtverlaengerung werden nur die eigenen neuen Dienstzeiten angegeben.');
        }

        if ($input->type === ShiftChangeProposalType::ShiftAdjustment) {
            if ($input->partnerStaffId !== null) {
                throw new \InvalidArgumentException('Eine eigene Zeitanpassung benoetigt keinen Tauschpartner.');
            }

            return;
        }

        if ($input->type === ShiftChangeProposalType::SickCoverage) {
            if ($input->partnerStaffId === null) {
                throw new \InvalidArgumentException('Fuer eine Krankheitsvertretung muss die vertretene Person ausgewaehlt werden.');
            }

            if ($input->initiatorStaffId->equals($input->partnerStaffId)) {
                throw new \InvalidArgumentException('Eine Person kann sich bei einer Krankheitsvertretung nicht selbst vertreten.');
            }

            if (!$input->submittedByPlannerOrManager && !$this->absenceCatalog->isAbsenceNoteForColleagueMasking($input->partnerExistingDayNote)) {
                throw new \InvalidArgumentException('Fuer die ausgewaehlte Person liegt an diesem Tag kein Abwesenheitseintrag im Dienstplan vor.');
            }

            return;
        }

        // ShiftExtension
        if ($input->partnerStaffId !== null && $input->initiatorStaffId->equals($input->partnerStaffId)) {
            throw new \InvalidArgumentException('Die optionale Bezugsperson einer Schichtverlaengerung muss eine andere Person sein.');
        }
    }

    private function assertValidBlocks(TimeRange $block1, ?TimeRange $block2, string $label): void
    {
        if (!$block1->isValid()) {
            throw new \InvalidArgumentException(sprintf('%s (Block 1): Endzeit muss nach der Startzeit liegen.', $label));
        }

        if ($block2 === null) {
            return;
        }

        if (!$block2->isValid()) {
            throw new \InvalidArgumentException(sprintf('%s (Block 2): Endzeit muss nach der Startzeit liegen.', $label));
        }

        if ($block2->start->isBefore($block1->end)) {
            throw new \InvalidArgumentException(sprintf('%s: Block 2 darf nicht vor dem Ende von Block 1 beginnen.', $label));
        }
    }
}
