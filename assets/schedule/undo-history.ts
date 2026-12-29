export interface UndoHistoryStorage {
  readonly length?: number;
  key?(index: number): string | null;
  getItem(key: string): string | null;
  setItem(key: string, value: string): void;
  removeItem(key: string): void;
}

interface PersistedHistoryPayload<T> {
  revision?: string;
  past: T[];
  present: T | null;
  future: T[];
}

export interface UndoHistoryOptions {
  maxSteps?: number;
  storageKey?: string;
  storage?: UndoHistoryStorage | null;
  expectedRevision?: string;
}

export function buildUndoStorageKey(
  userKey: string,
  facilityId: string,
  year: number | string,
  week: number | string,
  areaId: string | null | undefined = 'all'
): string {
  const safeUser = userKey.trim() || 'anon';
  const safeFac = facilityId.trim() || 'fac';
  const safeArea = (areaId ?? '').trim() || 'all';
  return `schedule_undo_v2:${safeUser}:${safeFac}:${String(year)}:${String(week)}:area:${safeArea}`;
}

/**
 * Bounded ring-buffer Undo/Redo history stack (default capacity: 100 undo steps).
 * - Deduplicates identical consecutive snapshots.
 * - Truncates redo branch when a new edit is pushed.
 * - Optional sessionStorage persistence that can be purged cleanly on publish.
 */
export class UndoHistory<T> {
  private readonly maxSteps: number;
  private readonly storageKey: string | null;
  private readonly storage: UndoHistoryStorage | null;
  private revision: string | undefined;
  private past: T[] = [];
  private present: T | null = null;
  private presentSerialized: string | null = null;
  private future: T[] = [];

  public constructor(initialSnapshot: T | null = null, options: UndoHistoryOptions = {}) {
    this.maxSteps = Math.max(1, options.maxSteps ?? 100);
    this.storageKey = options.storageKey ?? null;
    this.storage = options.storage ?? null;
    this.revision = options.expectedRevision;

    if (!this.restoreFromStorage() && initialSnapshot !== null) {
      this.present = this.clone(initialSnapshot);
      this.presentSerialized = JSON.stringify(initialSnapshot);
    }
  }

  public setRevision(nextRevision: string | undefined): void {
    this.revision = nextRevision;
    if (this.past.length > 0 || this.future.length > 0) {
      this.persistToStorage();
    }
  }

  public push(snapshot: T): boolean {
    const serialized = JSON.stringify(snapshot);
    if (this.present !== null && serialized === this.presentSerialized) {
      return false;
    }

    if (this.present !== null) {
      this.past.push(this.present);
      if (this.past.length > this.maxSteps) {
        this.past.splice(0, this.past.length - this.maxSteps);
      }
    }

    this.present = this.clone(snapshot);
    this.presentSerialized = serialized;
    this.future = [];
    this.persistToStorage();
    return true;
  }

  public undo(): T | null {
    if (this.past.length === 0 || this.present === null) {
      return null;
    }

    const previous = this.past.pop();
    if (previous === undefined) {
      return null;
    }

    this.future.push(this.present);
    if (this.future.length > this.maxSteps) {
      this.future.splice(0, this.future.length - this.maxSteps);
    }

    this.present = previous;
    this.presentSerialized = JSON.stringify(previous);
    this.persistToStorage();
    return this.clone(previous);
  }

  public redo(): T | null {
    if (this.future.length === 0 || this.present === null) {
      return null;
    }

    const next = this.future.pop();
    if (next === undefined) {
      return null;
    }

    this.past.push(this.present);
    if (this.past.length > this.maxSteps) {
      this.past.splice(0, this.past.length - this.maxSteps);
    }

    this.present = next;
    this.presentSerialized = JSON.stringify(next);
    this.persistToStorage();
    return this.clone(next);
  }

  public canUndo(): boolean {
    return this.past.length > 0;
  }

  public canRedo(): boolean {
    return this.future.length > 0;
  }

  public counts(): { undo: number; redo: number } {
    return {
      undo: this.past.length,
      redo: this.future.length,
    };
  }

  public clear(newBaseSnapshot: T | null = null): void {
    this.past = [];
    this.future = [];
    if (newBaseSnapshot !== null) {
      this.present = this.clone(newBaseSnapshot);
      this.presentSerialized = JSON.stringify(newBaseSnapshot);
    } else {
      this.present = null;
      this.presentSerialized = null;
    }
    this.removeFromStorage();
  }

  private clone(value: T): T {
    return JSON.parse(JSON.stringify(value)) as T;
  }

  private persistToStorage(): void {
    if (!this.storageKey || !this.storage) {
      return;
    }
    try {
      const payload: PersistedHistoryPayload<T> = {
        ...(this.revision !== undefined ? { revision: this.revision } : {}),
        past: this.past,
        present: this.present,
        future: this.future,
      };
      this.storage.setItem(this.storageKey, JSON.stringify(payload));
    } catch {
      // Ignore quota / private-browsing storage restrictions gracefully
    }
  }

  private restoreFromStorage(): boolean {
    if (!this.storageKey || !this.storage) {
      return false;
    }
    try {
      const raw = this.storage.getItem(this.storageKey);
      if (!raw) {
        return false;
      }
      const parsed = JSON.parse(raw) as Partial<PersistedHistoryPayload<T>>;
      if (!Array.isArray(parsed.past) || !Array.isArray(parsed.future) || parsed.present === undefined) {
        this.removeFromStorage();
        return false;
      }
      if (this.revision !== undefined && parsed.revision !== this.revision) {
        this.removeFromStorage();
        return false;
      }
      this.past = parsed.past.slice(-this.maxSteps);
      this.future = parsed.future.slice(-this.maxSteps);
      this.present = parsed.present;
      this.presentSerialized = this.present !== null ? JSON.stringify(this.present) : null;
      return true;
    } catch {
      this.removeFromStorage();
      return false;
    }
  }

  private removeFromStorage(): void {
    if (!this.storageKey || !this.storage) {
      return;
    }
    try {
      this.storage.removeItem(this.storageKey);
    } catch {
      // Ignore storage cleanup errors
    }
  }
}

export function clearPersistedUndoHistory(storageKey: string, storage: UndoHistoryStorage | null): void {
  if (!storage || storageKey === '') {
    return;
  }
  try {
    storage.removeItem(storageKey);
  } catch {
    // Ignore private-browsing errors
  }
}

export function clearPersistedUndoHistoriesForWeek(
  facilityId: string,
  year: number | string,
  week: number | string,
  storage: UndoHistoryStorage | null
): void {
  if (!storage) {
    return;
  }
  const safeFac = facilityId.trim();
  const safeYear = String(year).trim();
  const safeWeek = String(week).trim();
  if (safeFac === '' || safeYear === '' || safeWeek === '') {
    return;
  }

  const legacyKey = `schedule_undo:${safeFac}:${safeYear}:${safeWeek}`;
  const v2Needle = `:${safeFac}:${safeYear}:${safeWeek}:area:`;
  clearPersistedUndoHistory(legacyKey, storage);

  try {
    if (typeof storage.length === 'number' && typeof storage.key === 'function') {
      const keysToRemove: string[] = [];
      for (let i = 0; i < storage.length; i += 1) {
        const key = storage.key(i);
        if (key !== null && (key === legacyKey || (key.startsWith('schedule_undo_v2:') && key.includes(v2Needle)))) {
          keysToRemove.push(key);
        }
      }
      for (const key of keysToRemove) {
        clearPersistedUndoHistory(key, storage);
      }
    }
  } catch {
    // Ignore private-browsing storage enumeration errors
  }
}
