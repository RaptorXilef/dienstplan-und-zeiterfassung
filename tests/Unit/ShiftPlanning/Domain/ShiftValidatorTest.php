<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\SharedKernel\Domain\TimeOfDay;
use App\ShiftPlanning\Domain\DailyShiftDraft;
use App\ShiftPlanning\Domain\EmployeeWeekDraft;
use App\ShiftPlanning\Domain\ShiftBlockInput;
use App\ShiftPlanning\Domain\ShiftValidationErrorCode;
use App\ShiftPlanning\Domain\ShiftValidator;
use PHPUnit\Framework\TestCase;

final class ShiftValidatorTest extends TestCase
{
    private ShiftValidator $validator;

    /** @var list<string> */
    private array $knownEmployees;

    protected function setUp(): void
    {
        $this->validator = new ShiftValidator();
        $this->knownEmployees = ['Testperson A', 'Testperson B'];
    }

    public function testEmptyRowIsValid(): void
    {
        $draft = new EmployeeWeekDraft(
            employeeName: null,
            days: [
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
            ],
        );

        $result = $this->validator->validate($draft, $this->knownEmployees);

        self::assertTrue($result->isValid());
        self::assertSame([], $result->errors);
    }

    public function testValidSplitShiftAndAdjacentBlocksProduceNoErrors(): void
    {
        $draft = new EmployeeWeekDraft(
            employeeName: '  testperson a ',
            days: [
                new DailyShiftDraft(
                    firstBlock: ShiftBlockInput::fromStrings('08:00', '12:00'),
                    secondBlock: ShiftBlockInput::fromStrings('12:00', '16:00'),
                ),
                new DailyShiftDraft(
                    firstBlock: ShiftBlockInput::fromStrings('08:00', '11:30'),
                    secondBlock: ShiftBlockInput::fromStrings('11:45', '15:15'),
                ),
                new DailyShiftDraft(note: 'Urlaub'),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
            ],
        );

        $result = $this->validator->validate($draft, $this->knownEmployees);

        self::assertTrue($result->isValid());
    }

    public function testRule1UnknownEmployee(): void
    {
        $draft = new EmployeeWeekDraft(
            employeeName: 'Unbekannte Person X',
            days: [
                new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('08:00', '16:00')),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
            ],
        );

        $result = $this->validator->validate($draft, $this->knownEmployees);

        self::assertFalse($result->isValid());
        self::assertSame([ShiftValidationErrorCode::UnknownEmployee], $result->codes());
        self::assertNull($result->errors[0]->dayOfWeek);
        self::assertNull($result->errors[0]->blockNumber);
    }

    public function testRule2MissingEmployeeNameWhenTimeEntryExists(): void
    {
        $draft = new EmployeeWeekDraft(
            employeeName: '   ',
            days: [
                new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('08:00', '16:00')),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
            ],
        );

        $result = $this->validator->validate($draft, $this->knownEmployees);

        self::assertFalse($result->isValid());
        self::assertSame([ShiftValidationErrorCode::MissingEmployeeName], $result->codes());
    }

    public function testRule3IncompleteTimePairInFirstAndSecondBlock(): void
    {
        $draft = new EmployeeWeekDraft(
            employeeName: 'Testperson A',
            days: [
                new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('08:00', null)),
                new DailyShiftDraft(secondBlock: ShiftBlockInput::fromStrings(null, '16:00')),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
            ],
        );

        $result = $this->validator->validate($draft, $this->knownEmployees);

        self::assertFalse($result->isValid());
        self::assertCount(2, $result->errors);
        self::assertSame(ShiftValidationErrorCode::IncompleteTimePair, $result->errors[0]->code);
        self::assertSame(1, $result->errors[0]->dayOfWeek);
        self::assertSame(1, $result->errors[0]->blockNumber);
        self::assertSame(ShiftValidationErrorCode::IncompleteTimePair, $result->errors[1]->code);
        self::assertSame(2, $result->errors[1]->dayOfWeek);
        self::assertSame(2, $result->errors[1]->blockNumber);
    }

    public function testRule4EndBeforeStart(): void
    {
        $draft = new EmployeeWeekDraft(
            employeeName: 'Testperson A',
            days: [
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('14:00', '12:00')),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
            ],
        );

        $result = $this->validator->validate($draft, $this->knownEmployees);

        self::assertFalse($result->isValid());
        self::assertSame([ShiftValidationErrorCode::EndBeforeStart], $result->codes());
        self::assertSame(3, $result->errors[0]->dayOfWeek);
        self::assertSame(1, $result->errors[0]->blockNumber);
    }

    public function testRule5StartEqualsEnd(): void
    {
        $draft = new EmployeeWeekDraft(
            employeeName: 'Testperson A',
            days: [
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('09:30', '09:30')),
                new DailyShiftDraft(),
            ],
        );

        $result = $this->validator->validate($draft, $this->knownEmployees);

        self::assertFalse($result->isValid());
        self::assertSame([ShiftValidationErrorCode::StartEqualsEnd], $result->codes());
        self::assertSame(4, $result->errors[0]->dayOfWeek);
        self::assertSame(1, $result->errors[0]->blockNumber);
    }

    public function testRule6SecondShiftOverlapsFirst(): void
    {
        $draft = new EmployeeWeekDraft(
            employeeName: 'Testperson B',
            days: [
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(
                    firstBlock: ShiftBlockInput::fromStrings('08:00', '12:30'),
                    secondBlock: ShiftBlockInput::fromStrings('12:15', '16:00'),
                ),
            ],
        );

        $result = $this->validator->validate($draft, $this->knownEmployees);

        self::assertFalse($result->isValid());
        self::assertSame([ShiftValidationErrorCode::SecondShiftOverlapsFirst], $result->codes());
        self::assertSame(5, $result->errors[0]->dayOfWeek);
        self::assertSame(2, $result->errors[0]->blockNumber);
    }

    public function testMultipleErrorsAcrossWeekAreAllCollected(): void
    {
        $draft = new EmployeeWeekDraft(
            employeeName: 'Unbekannt',
            days: [
                new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('08:00', null)),
                new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('15:00', '10:00')),
                new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('10:00', '10:00')),
                new DailyShiftDraft(
                    firstBlock: ShiftBlockInput::fromStrings('08:00', '12:00'),
                    secondBlock: ShiftBlockInput::fromStrings('11:00', '14:00'),
                ),
                new DailyShiftDraft(),
            ],
        );

        $result = $this->validator->validate($draft, $this->knownEmployees);

        self::assertFalse($result->isValid());
        self::assertTrue($result->hasCode(ShiftValidationErrorCode::UnknownEmployee));
        self::assertTrue($result->hasCode(ShiftValidationErrorCode::IncompleteTimePair));
        self::assertTrue($result->hasCode(ShiftValidationErrorCode::EndBeforeStart));
        self::assertTrue($result->hasCode(ShiftValidationErrorCode::StartEqualsEnd));
        self::assertTrue($result->hasCode(ShiftValidationErrorCode::SecondShiftOverlapsFirst));
        self::assertCount(5, $result->errors);
    }

    public function testThreeAndFourBlocksValidationAndNonOverlap(): void
    {
        $validDraft = new EmployeeWeekDraft(
            employeeName: 'Testperson A',
            days: [
                new DailyShiftDraft(
                    firstBlock: ShiftBlockInput::fromStrings('07:30', '13:30'),
                    secondBlock: ShiftBlockInput::fromStrings('14:00', '16:00'),
                    additionalBlocks: [
                        ShiftBlockInput::fromStrings('16:15', '17:30'),
                        ShiftBlockInput::fromStrings('18:00', '19:00'),
                    ],
                ),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
            ],
        );

        self::assertTrue($this->validator->validate($validDraft, $this->knownEmployees)->isValid());

        $overlappingDraft = new EmployeeWeekDraft(
            employeeName: 'Testperson A',
            days: [
                new DailyShiftDraft(
                    firstBlock: ShiftBlockInput::fromStrings('07:30', '13:30'),
                    secondBlock: ShiftBlockInput::fromStrings('14:00', '16:00'),
                    additionalBlocks: [
                        ShiftBlockInput::fromStrings('15:45', '17:30'),
                        ShiftBlockInput::fromStrings('17:00', '18:00'),
                    ],
                ),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
            ],
        );

        $overlapResult = $this->validator->validate($overlappingDraft, $this->knownEmployees);
        self::assertFalse($overlapResult->isValid());
        self::assertCount(2, $overlapResult->errors);
        self::assertSame(3, $overlapResult->errors[0]->blockNumber);
        self::assertSame(4, $overlapResult->errors[1]->blockNumber);
    }

    public function testThreeAndFourActualCorrectionBlocksValidationAndOverlapDetection(): void
    {
        $validActualDraft = new EmployeeWeekDraft(
            employeeName: 'Testperson A',
            days: [
                new DailyShiftDraft(
                    firstBlock: ShiftBlockInput::fromStrings('08:00', '14:00'),
                    actualFirstBlock: ShiftBlockInput::fromStrings('07:30', '13:30'),
                    actualSecondBlock: ShiftBlockInput::fromStrings('14:00', '16:00'),
                    actualAdditionalBlocks: [
                        ShiftBlockInput::fromStrings('16:15', '17:30'),
                        ShiftBlockInput::fromStrings('18:00', '19:00'),
                    ],
                ),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
            ],
        );

        self::assertTrue($this->validator->validate($validActualDraft, $this->knownEmployees)->isValid());

        $overlappingActualDraft = new EmployeeWeekDraft(
            employeeName: 'Testperson A',
            days: [
                new DailyShiftDraft(
                    firstBlock: ShiftBlockInput::fromStrings('08:00', '14:00'),
                    actualFirstBlock: ShiftBlockInput::fromStrings('07:30', '13:30'),
                    actualSecondBlock: ShiftBlockInput::fromStrings('14:00', '16:00'),
                    actualAdditionalBlocks: [
                        ShiftBlockInput::fromStrings('15:45', '17:30'),
                        ShiftBlockInput::fromStrings('17:00', '18:00'),
                    ],
                ),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
            ],
        );

        $overlapResult = $this->validator->validate($overlappingActualDraft, $this->knownEmployees);
        self::assertFalse($overlapResult->isValid());
        self::assertCount(2, $overlapResult->errors);
        self::assertSame(ShiftValidationErrorCode::SecondShiftOverlapsFirst, $overlapResult->errors[0]->code);
        self::assertSame(3, $overlapResult->errors[0]->blockNumber);
        self::assertStringContainsString('Ist-Korrektur', $overlapResult->errors[0]->message);
        self::assertSame(4, $overlapResult->errors[1]->blockNumber);
    }

    public function testFridayLateShiftAndSaturdayEarlyShiftFlagsRestPeriodViolation(): void
    {
        $draft = new EmployeeWeekDraft(
            employeeName: 'Testperson A',
            days: [
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('13:00', '21:00')),
                new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('07:00', '12:00')),
                new DailyShiftDraft(),
            ],
        );

        $result = $this->validator->validate($draft, $this->knownEmployees);

        self::assertFalse($result->isValid());
        self::assertSame([ShiftValidationErrorCode::RestPeriodViolation], $result->codes());
        self::assertSame(6, $result->errors[0]->dayOfWeek);
        self::assertStringContainsString('Fr -> Sa', $result->errors[0]->message);
    }

    public function testPreviousWeekSundayEveningAndMondayMorningFlagsRestPeriodViolation(): void
    {
        $draft = new EmployeeWeekDraft(
            employeeName: 'Testperson A',
            days: [
                new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('07:00', '15:00')),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
            ],
        );

        $result = $this->validator->validate(
            draft: $draft,
            knownEmployeeNames: $this->knownEmployees,
            isYouth: false,
            previousWeekLastDayEnd: new TimeOfDay(21, 0),
            previousWeekLastDayOfWeek: 7,
        );

        self::assertFalse($result->isValid());
        self::assertSame([ShiftValidationErrorCode::RestPeriodViolation], $result->codes());
        self::assertSame(1, $result->errors[0]->dayOfWeek);
        self::assertStringContainsString('Vorwoche So -> Mo', $result->errors[0]->message);
    }

    public function testSaturdayValidShiftAndOverlapValidation(): void
    {
        $validWeekendDraft = new EmployeeWeekDraft(
            employeeName: 'Testperson A',
            days: [
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('08:00', '16:30')),
                new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('09:00', '14:00')),
                new DailyShiftDraft(firstBlock: ShiftBlockInput::fromStrings('10:00', '14:00')),
            ],
        );

        self::assertTrue($this->validator->validate($validWeekendDraft, $this->knownEmployees)->isValid());

        $overlapSaturdayDraft = new EmployeeWeekDraft(
            employeeName: 'Testperson A',
            days: [
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(),
                new DailyShiftDraft(
                    firstBlock: ShiftBlockInput::fromStrings('09:00', '13:00'),
                    secondBlock: ShiftBlockInput::fromStrings('12:30', '15:00'),
                ),
                new DailyShiftDraft(),
            ],
        );

        $overlapResult = $this->validator->validate($overlapSaturdayDraft, $this->knownEmployees);
        self::assertFalse($overlapResult->isValid());
        self::assertSame([ShiftValidationErrorCode::SecondShiftOverlapsFirst], $overlapResult->codes());
        self::assertSame(6, $overlapResult->errors[0]->dayOfWeek);
    }
}
