export type BreakMode = 'minute_exact' | 'full_deduction';

const MAX_MINUTE_OF_DAY = 1439; // 23:59

const ADULT_FIRST_THRESHOLD = 360;
const ADULT_FIRST_RAMP_END = 390;
const ADULT_SECOND_THRESHOLD = 540;
const ADULT_SECOND_RAMP_END = 555;
const ADULT_FIRST_BREAK = 30;
const ADULT_MAX_BREAK = 45;

const YOUTH_FIRST_THRESHOLD = 270;
const YOUTH_FIRST_RAMP_END = 300;
const YOUTH_SECOND_THRESHOLD = 360;
const YOUTH_SECOND_RAMP_END = 390;
const YOUTH_FIRST_BREAK = 30;
const YOUTH_MAX_BREAK = 60;

function pad2(value: number): string {
  return value < 10 ? `0${value}` : String(value);
}

function parseHhMm(value: string): number | null {
  const match = /^(\d{2}):(\d{2})$/.exec(value.trim());
  if (!match) {
    return null;
  }
  const hours = Number.parseInt(match[1] ?? '', 10);
  const minutes = Number.parseInt(match[2] ?? '', 10);
  if (hours < 0 || hours > 23 || minutes < 0 || minutes > 59) {
    return null;
  }
  return hours * 60 + minutes;
}

function formatHhMm(totalMinutes: number): string {
  const hours = Math.floor(totalMinutes / 60);
  const minutes = totalMinutes % 60;
  return `${pad2(hours)}:${pad2(minutes)}`;
}

/**
 * Exact TypeScript mirror of PHP BreakCalculator::lookupTableBreak() (ArbZG & JArbSchG).
 */
export function lookupStatutoryBreakMinutes(grossMinutes: number, isMinor: boolean, mode: BreakMode): number {
  const minutes = Math.round(grossMinutes);
  if (minutes <= 0) {
    return 0;
  }

  if (isMinor) {
    if (mode === 'full_deduction') {
      if (minutes <= YOUTH_FIRST_THRESHOLD) {
        return 0;
      }
      if (minutes <= YOUTH_SECOND_THRESHOLD) {
        return YOUTH_FIRST_BREAK;
      }
      return YOUTH_MAX_BREAK;
    }

    if (minutes <= YOUTH_FIRST_THRESHOLD) {
      return 0;
    }
    if (minutes < YOUTH_FIRST_RAMP_END) {
      return minutes - YOUTH_FIRST_THRESHOLD;
    }
    if (minutes <= YOUTH_SECOND_THRESHOLD) {
      return YOUTH_FIRST_BREAK;
    }
    if (minutes < YOUTH_SECOND_RAMP_END) {
      return YOUTH_FIRST_BREAK + (minutes - YOUTH_SECOND_THRESHOLD);
    }
    return YOUTH_MAX_BREAK;
  }

  if (mode === 'full_deduction') {
    if (minutes <= ADULT_FIRST_THRESHOLD) {
      return 0;
    }
    if (minutes <= ADULT_SECOND_THRESHOLD) {
      return ADULT_FIRST_BREAK;
    }
    return ADULT_MAX_BREAK;
  }

  if (minutes <= ADULT_FIRST_THRESHOLD) {
    return 0;
  }
  if (minutes < ADULT_FIRST_RAMP_END) {
    return minutes - ADULT_FIRST_THRESHOLD;
  }
  if (minutes <= ADULT_SECOND_THRESHOLD) {
    return ADULT_FIRST_BREAK;
  }
  if (minutes < ADULT_SECOND_RAMP_END) {
    return ADULT_FIRST_BREAK + (minutes - ADULT_SECOND_THRESHOLD);
  }
  return ADULT_MAX_BREAK;
}

/**
 * Resolves minimal gross shift minutes and statutory break minutes so that
 * grossMinutes - breakMinutes >= targetNetMinutes.
 */
export function resolveGrossMinutesForTargetNet(
  targetNetMinutes: number,
  isMinor: boolean,
  mode: BreakMode
): { grossMinutes: number; breakMinutes: number } {
  const target = Math.round(targetNetMinutes);
  if (target <= 0) {
    return { grossMinutes: 0, breakMinutes: 0 };
  }

  const maxBreak = isMinor ? YOUTH_MAX_BREAK : ADULT_MAX_BREAK;
  for (let gross = target; gross <= target + maxBreak; gross += 1) {
    const breakMinutes = lookupStatutoryBreakMinutes(gross, isMinor, mode);
    if (gross - breakMinutes >= target) {
      return { grossMinutes: gross, breakMinutes };
    }
  }

  const fallbackGross = target + maxBreak;
  return {
    grossMinutes: fallbackGross,
    breakMinutes: lookupStatutoryBreakMinutes(fallbackGross, isMinor, mode),
  };
}

export interface CompleteShiftPairParams {
  editedField: 'start' | 'end';
  value: string;
  targetNetMinutes: number;
  isMinor: boolean;
  breakMode: BreakMode;
  hasAdditionalBlocks: boolean;
}

export interface CompleteShiftPairResult {
  start: string;
  end: string;
  outOfBounds: boolean;
}

/**
 * Completes the paired start or end time of block 1 using the employee's weekday
 * target net minutes plus statutory break. Returns null when auto-duration does not apply.
 */
export function completeShiftPair(params: CompleteShiftPairParams): CompleteShiftPairResult | null {
  if (params.hasAdditionalBlocks || params.targetNetMinutes <= 0) {
    return null;
  }

  const anchorMinutes = parseHhMm(params.value);
  if (anchorMinutes === null) {
    return null;
  }

  const { grossMinutes } = resolveGrossMinutesForTargetNet(params.targetNetMinutes, params.isMinor, params.breakMode);
  if (grossMinutes <= 0) {
    return null;
  }

  if (params.editedField === 'start') {
    const endMinutes = anchorMinutes + grossMinutes;
    if (endMinutes > MAX_MINUTE_OF_DAY) {
      return {
        start: formatHhMm(anchorMinutes),
        end: '',
        outOfBounds: true,
      };
    }
    return {
      start: formatHhMm(anchorMinutes),
      end: formatHhMm(endMinutes),
      outOfBounds: false,
    };
  }

  const startMinutes = anchorMinutes - grossMinutes;
  if (startMinutes < 0) {
    return {
      start: '',
      end: formatHhMm(anchorMinutes),
      outOfBounds: true,
    };
  }

  return {
    start: formatHhMm(startMinutes),
    end: formatHhMm(anchorMinutes),
    outOfBounds: false,
  };
}
