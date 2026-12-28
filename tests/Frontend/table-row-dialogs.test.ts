import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  applyRowDialogPayload,
  extractRowDialogPayload,
  type RowDialogAttribute,
  type RowDialogControlLike,
  type RowDialogSubmitVariant,
  type RowDialogTargetAdapter,
} from '../../assets/ui/table-row-dialogs.ts';
import { createDirtyTracker, serializeTrackedEntries } from '../../assets/ui/unsaved-changes.ts';

interface FakeControl extends RowDialogControlLike {
  changeEvents: number;
}

function createFakeDialogAdapter(controls: ReadonlyArray<FakeControl>): {
  adapter: RowDialogTargetAdapter;
  state: {
    action: string | null;
    csrf: string | null;
    texts: Record<string, string>;
    sections: Record<string, boolean>;
    detailsOpen: boolean | null;
    submitForm: string | null;
    submitLabel: string | null;
    submitVariant: RowDialogSubmitVariant | null;
    populatedEvents: number;
    eventOrder: string[];
  };
} {
  const state = {
    action: null as string | null,
    csrf: null as string | null,
    texts: {} as Record<string, string>,
    sections: {} as Record<string, boolean>,
    detailsOpen: null as boolean | null,
    submitForm: null as string | null,
    submitLabel: null as string | null,
    submitVariant: null as RowDialogSubmitVariant | null,
    populatedEvents: 0,
    eventOrder: [] as string[],
  };

  const adapter: RowDialogTargetAdapter = {
    setFormAction(action: string): void {
      state.action = action;
    },
    setCsrfToken(token: string): void {
      state.csrf = token;
    },
    setTextSlots(key: string, text: string): void {
      state.texts[key] = text;
    },
    getControlsByName(name: string): ReadonlyArray<RowDialogControlLike> {
      return controls.filter((c) => c.name === name);
    },
    setSectionVisible(key: string, visible: boolean): void {
      state.sections[key] = visible;
    },
    setDetailsOpen(open: boolean): void {
      state.detailsOpen = open;
    },
    setSubmitForm(formId: string): void {
      state.submitForm = formId;
    },
    setSubmitLabel(label: string): void {
      state.submitLabel = label;
    },
    setSubmitVariant(variant: RowDialogSubmitVariant): void {
      state.submitVariant = variant;
    },
    dispatchPopulatedEvent(): void {
      state.populatedEvents += 1;
      state.eventOrder.push('row-dialog:populated');
    },
  };

  return { adapter, state };
}

function makeFakeControl(
  name: string,
  kind: FakeControl['kind'],
  initialValue = '',
  initialChecked = false,
  noChangeEvent = false,
  eventOrder?: string[]
): FakeControl {
  const ctrl: FakeControl = {
    name,
    kind,
    noChangeEvent,
    value: initialValue,
    checked: initialChecked,
    changeEvents: 0,
    dispatchChange(): void {
      ctrl.changeEvents += 1;
      eventOrder?.push(`change:${name}`);
    },
  };
  return ctrl;
}

describe('table-row-dialogs payload extraction and application', () => {
  it('returns null when data-row-dialog-target is missing or blank', () => {
    assert.equal(extractRowDialogPayload([]), null);
    assert.equal(extractRowDialogPayload([{ name: 'data-row-dialog-target', value: '   ' }]), null);
  });

  it('preserves snake_case field names, checks groups, sections, and metadata verbatim', () => {
    const attrs: RowDialogAttribute[] = [
      { name: 'data-row-dialog-target', value: 'edit-facility-code-dialog' },
      { name: 'data-row-action', value: '/facilities/f1/schedule-codes/c1/update' },
      { name: 'data-row-csrf', value: 'csrf-token-123' },
      { name: 'data-row-text-code', value: '<script>alert(1)</script>' },
      { name: 'data-row-field-full_name', value: 'Fortbildung & Team' },
      { name: 'data-row-field-is_sensitive', value: '1' },
      { name: 'data-row-field-use_custom_text_color', value: '0' },
      { name: 'data-row-checks-weekdays', value: '1,2,3,5' },
      { name: 'data-row-section-retention', value: '0' },
      { name: 'data-row-details-open', value: '1' },
      { name: 'data-row-submit-form', value: 'shorten-secondment-form-42' },
      { name: 'data-row-submit-label', value: 'Speichern' },
      { name: 'data-row-submit-variant', value: 'danger' },
    ];

    const payload = extractRowDialogPayload(attrs);
    assert.notEqual(payload, null);
    if (payload === null) {
      return;
    }

    assert.equal(payload.targetId, 'edit-facility-code-dialog');
    assert.equal(payload.action, '/facilities/f1/schedule-codes/c1/update');
    assert.equal(payload.csrf, 'csrf-token-123');
    assert.equal(payload.texts.code, '<script>alert(1)</script>');
    assert.equal(payload.fields.full_name, 'Fortbildung & Team');
    assert.equal(payload.fields.is_sensitive, '1');
    assert.equal(payload.fields.use_custom_text_color, '0');
    assert.deepEqual(payload.checks.weekdays, ['1', '2', '3', '5']);
    assert.equal(payload.sections.retention, false);
    assert.equal(payload.detailsOpen, true);
    assert.equal(payload.submitForm, 'shorten-secondment-form-42');
    assert.equal(payload.submitLabel, 'Speichern');
    assert.equal(payload.submitVariant, 'danger');
  });

  it('populates action, csrf, text slots safely, fields, checkboxes, selects and dispatches change + populated without touching color events', () => {
    const eventOrder: string[] = [];
    const codeCtrl = makeFakeControl('code', 'other', '', false, false, eventOrder);
    const fullNameCtrl = makeFakeControl('full_name', 'other', '', false, false, eventOrder);
    const effectCtrl = makeFakeControl('effect', 'select', 'hint_only', false, false, eventOrder);
    const shiftTypeCtrl = makeFakeControl('shift_type_id', 'select', '', false, true, eventOrder);
    const textColorCtrl = makeFakeControl('text_color_hex', 'color', '#000000', false, false, eventOrder);
    const useTextColorCtrl = makeFakeControl('use_custom_text_color', 'checkbox', '1', true, false, eventOrder);
    const sensitiveCtrl = makeFakeControl('is_sensitive', 'checkbox', '1', false, false, eventOrder);
    const wd1 = makeFakeControl('weekdays[]', 'checkbox', '1', false, false, eventOrder);
    const wd2 = makeFakeControl('weekdays[]', 'checkbox', '2', true, false, eventOrder);
    const wd3 = makeFakeControl('weekdays[]', 'checkbox', '3', false, false, eventOrder);

    const { adapter, state } = createFakeDialogAdapter([
      codeCtrl,
      fullNameCtrl,
      effectCtrl,
      shiftTypeCtrl,
      textColorCtrl,
      useTextColorCtrl,
      sensitiveCtrl,
      wd1,
      wd2,
      wd3,
    ]);
    state.eventOrder = eventOrder;

    const payload = extractRowDialogPayload([
      { name: 'data-row-dialog-target', value: 'edit-facility-code-dialog' },
      { name: 'data-row-action', value: '/facilities/f1/schedule-codes/c1/update' },
      { name: 'data-row-csrf', value: 'tok-abc' },
      { name: 'data-row-text-code', value: '<img src=x onerror=alert(1)>' },
      { name: 'data-row-field-code', value: 'FOBI' },
      { name: 'data-row-field-full_name', value: 'Fortbildung' },
      { name: 'data-row-field-effect', value: 'paid_absence' },
      { name: 'data-row-field-shift_type_id', value: 'st-1' },
      { name: 'data-row-field-text_color_hex', value: '#1d4ed8' },
      { name: 'data-row-field-use_custom_text_color', value: '0' },
      { name: 'data-row-field-is_sensitive', value: '1' },
      { name: 'data-row-checks-weekdays', value: '1,3' },
      { name: 'data-row-section-retention', value: '0' },
      { name: 'data-row-details-open', value: '1' },
    ]);

    assert.notEqual(payload, null);
    if (payload === null) {
      return;
    }

    applyRowDialogPayload(adapter, payload);

    assert.equal(state.action, '/facilities/f1/schedule-codes/c1/update');
    assert.equal(state.csrf, 'tok-abc');
    // Text slot stores raw textContent string (never parsed as HTML)
    assert.equal(state.texts.code, '<img src=x onerror=alert(1)>');
    assert.equal(codeCtrl.value, 'FOBI');
    assert.equal(fullNameCtrl.value, 'Fortbildung');
    assert.equal(effectCtrl.value, 'paid_absence');
    assert.equal(shiftTypeCtrl.value, 'st-1');
    assert.equal(textColorCtrl.value, '#1d4ed8');
    // Custom color checkbox stays unchecked (color input never forces it on)
    assert.equal(useTextColorCtrl.checked, false);
    assert.equal(sensitiveCtrl.checked, true);
    assert.equal(wd1.checked, true);
    assert.equal(wd2.checked, false);
    assert.equal(wd3.checked, true);
    assert.equal(state.sections.retention, false);
    assert.equal(state.detailsOpen, true);

    // Select with change allowed + checkboxes dispatch change; color input and noChangeEvent select do not
    assert.equal(effectCtrl.changeEvents, 1);
    assert.equal(shiftTypeCtrl.changeEvents, 0);
    assert.equal(textColorCtrl.changeEvents, 0);
    assert.equal(useTextColorCtrl.changeEvents, 1);
    assert.equal(sensitiveCtrl.changeEvents, 1);
    assert.equal(state.populatedEvents, 1);
    assert.equal(eventOrder[eventOrder.length - 1], 'row-dialog:populated');
  });

  it('does not dirty page-level unsaved-changes trackers when populating an external dialog', () => {
    const pageBaseline = serializeTrackedEntries([
      ['code', ''],
      ['full_name', ''],
    ]);
    const pageTracker = createDirtyTracker({ 'create-form': pageBaseline });

    const codeCtrl = makeFakeControl('code', 'other', '');
    const { adapter } = createFakeDialogAdapter([codeCtrl]);
    const payload = extractRowDialogPayload([
      { name: 'data-row-dialog-target', value: 'edit-facility-code-dialog' },
      { name: 'data-row-field-code', value: 'TEAM' },
    ]);

    assert.notEqual(payload, null);
    if (payload === null) {
      return;
    }

    applyRowDialogPayload(adapter, payload);

    assert.equal(codeCtrl.value, 'TEAM');
    assert.equal(pageTracker.isDirty(), false);
  });
});
