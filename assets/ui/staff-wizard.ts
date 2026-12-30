import { buildFictionalEmailSuggestion, wirePasswordFieldHelpers } from '../identity/email-mode-helper.ts';

type WizardMode = 'guided' | 'expert';

interface WizardSummaryRow {
  label: string;
  value: string;
}

const TOTAL_STEPS = 4;

const SERVER_ERROR_STEP_RULES: ReadonlyArray<{ step: number; editTab: string; keywords: readonly string[] }> = [
  {
    step: 1,
    editTab: 'stammdaten',
    keywords: [
      'mitarbeitername',
      'kuerzel',
      'personalnummer',
      'bereich',
      'sekundaerbereich',
      'eintrittsdatum',
      'austrittsdatum',
    ],
  },
  {
    step: 2,
    editTab: 'vertrag',
    keywords: [
      'wochenarbeitstage',
      'wochenstunden',
      'vertragsphase',
      'verteilungsmodus',
      'tagesstunden',
      'flexibles',
      'nicht-einrichtungstag',
      'externen arbeitstag',
      'gleitzeit',
    ],
  },
  {
    step: 3,
    editTab: 'qualifikationen',
    keywords: ['qualifikation', 'fachrichtung', 'geburtsdatum', 'kita-zusatzfunktion'],
  },
  {
    step: 4,
    editTab: 'urlaub',
    keywords: [
      'jahresurlaub',
      'resturlaub',
      'ueberstunden-uebertrag',
      'azv',
      'regenerationstage',
      'zusatzurlaub',
      'vertragsende',
      'probezeit',
      'ruhende phase',
      'benutzerkonto',
      'login-adresse',
      'e-mail',
      'email',
      'passwort',
      'anzeigename',
      'rolle',
      'konto',
      'onboarding',
    ],
  },
];

function detectErrorTarget(errorMessage: string): { step: number; editTab: string } | null {
  const normalized = errorMessage.trim().toLowerCase();
  if (normalized === '') {
    return null;
  }

  for (const rule of SERVER_ERROR_STEP_RULES) {
    for (const keyword of rule.keywords) {
      if (normalized.includes(keyword)) {
        return { step: rule.step, editTab: rule.editTab };
      }
    }
  }

  return null;
}

function openEnclosingDetails(element: HTMLElement): void {
  let parent = element.parentElement;
  while (parent) {
    if (parent instanceof HTMLDetailsElement) {
      parent.open = true;
    }
    parent = parent.parentElement;
  }
}

function getSelectedRadioValue(container: HTMLElement, questionName: string): string {
  const checked = container.querySelector<HTMLInputElement>(
    `input[type="radio"][data-wizard-q="${questionName}"]:checked`
  );
  return checked?.value ?? '';
}

function setRadioValue(container: HTMLElement, questionName: string, value: string): void {
  const radios = container.querySelectorAll<HTMLInputElement>(`input[type="radio"][data-wizard-q="${questionName}"]`);
  for (const radio of radios) {
    radio.checked = radio.value === value;
  }
}

function formatGermanDate(isoDate: string): string {
  const trimmed = isoDate.trim();
  const parts = trimmed.split('-');
  if (parts.length !== 3) {
    return trimmed;
  }
  const [year, month, day] = parts;
  if (!year || !month || !day) {
    return trimmed;
  }
  return `${day}.${month}.${year}`;
}

function buildSummaryRows(root: HTMLElement): WizardSummaryRow[] {
  const nameInput = root.querySelector<HTMLInputElement>('#staff-display-name');
  const shortNameInput = root.querySelector<HTMLInputElement>('#staff-short-name');
  const areaSelect = root.querySelector<HTMLSelectElement>('#staff-area');
  const entryInput = root.querySelector<HTMLInputElement>('#staff-entry-date');
  const daysInput = root.querySelector<HTMLInputElement>('#staff-weekly-work-days');
  const hoursInput = root.querySelector<HTMLInputElement>('#staff-weekly-hours');
  const flextimeSelect = root.querySelector<HTMLSelectElement>('#staff-flextime-mode');
  const remoteCheckbox = root.querySelector<HTMLInputElement>('#staff-remote-work-allowed');
  const nfCheckbox = root.querySelector<HTMLInputElement>('#staff-nf-enabled');
  const nfLabelInput = root.querySelector<HTMLInputElement>('#nf-label');
  const nfDaysInput = root.querySelector<HTMLInputElement>('#nf-days');
  const specialistCheckbox = root.querySelector<HTMLInputElement>('#staff-counts-specialist');
  const keyHolderCheckbox = root.querySelector<HTMLInputElement>('input[name="is_key_holder"]');
  const annualLeaveInput = root.querySelector<HTMLInputElement>('#staff-annual-leave');
  const carryoverLeaveInput = root.querySelector<HTMLInputElement>('#staff-carryover-leave');
  const overtimeCarryoverInput = root.querySelector<HTMLInputElement>('#staff-overtime-carryover');
  const azvInput = root.querySelector<HTMLInputElement>('#staff-azv-days');
  const rtInput = root.querySelector<HTMLInputElement>('#staff-regeneration-days');

  const displayName = nameInput?.value.trim() || '(noch nicht angegeben)';
  const shortName = shortNameInput?.value.trim() ?? '';
  const nameSummary = shortName !== '' ? `${displayName} (Kuerzel: ${shortName})` : displayName;

  const areaText = areaSelect?.selectedOptions[0]?.textContent?.trim() || 'Ohne Zuordnung';
  const entryDateRaw = entryInput?.value.trim() ?? '';
  const entrySummary = entryDateRaw !== '' ? formatGermanDate(entryDateRaw) : 'Sofort / ohne Begrenzung';

  const daysVal = daysInput?.value.trim() || '5';
  const hoursVal = hoursInput?.value.trim() || '39.0';
  const checkedDistRadio = root.querySelector<HTMLInputElement>(
    'input[type="radio"][name="default_distribution_mode"]:checked'
  );
  const distModeVal = checkedDistRadio?.value ?? 'even';
  const poolInput = root.querySelector<HTMLInputElement>('[data-default-pool-input]');
  let distSummary = 'gleichmaessig';
  if (distModeVal === 'custom_fixed') {
    distSummary = 'feste Wochentage';
  } else if (distModeVal === 'custom_flexible_pool') {
    const poolText = poolInput?.value.trim() ?? '';
    distSummary = poolText !== '' ? `Tagesstunden-Pakete: ${poolText}` : 'Tagesstunden-Pakete';
  }
  const phaseCount = root.querySelectorAll('[data-phase-list] [data-phase-row]').length;
  const contractSummary =
    phaseCount > 0
      ? `${hoursVal} Std. / ${daysVal} Tage (${distSummary}; ${phaseCount} Anpassung${phaseCount === 1 ? '' : 'en'} der Wochenarbeitszeit)`
      : `${hoursVal} Std. / ${daysVal} Tage (${distSummary})`;

  const flextimeLabel = flextimeSelect?.selectedOptions[0]?.textContent?.trim() || 'Feste Schichten';
  const remoteLabel = remoteCheckbox?.checked ? 'Homeoffice erlaubt' : 'Kein Homeoffice';

  let nonFacilitySummary = 'Keine';
  if (nfCheckbox?.checked) {
    const nfLabel = nfLabelInput?.value.trim() || 'Frei';
    const nfDays = nfDaysInput?.value.trim() || '1';
    nonFacilitySummary = `${nfLabel} (${nfDays} Tag(e)/Woche)`;
  }

  const qualSelects = root.querySelectorAll<HTMLSelectElement>('[data-qualification-list] [data-qualification-select]');
  const qualLabels: string[] = [];
  for (const select of qualSelects) {
    const text = select.selectedOptions[0]?.textContent?.trim();
    if (text) {
      qualLabels.push(text);
    }
  }
  const qualSummary = qualLabels.length > 0 ? qualLabels.join(', ') : 'Keine hinterlegt';
  const specialistText = specialistCheckbox?.checked ? 'Ja (zaehlt als Fachkraft)' : 'Nein';
  const keyText = keyHolderCheckbox?.checked ? ', Schluesselberechtigung' : '';

  const kitaRoleCount = root.querySelectorAll('[data-kita-role-list] [data-kita-role-row]').length;
  const kitaRolesSummary =
    kitaRoleCount > 0 ? `${kitaRoleCount} Funktion${kitaRoleCount === 1 ? '' : 'en'} zugeordnet` : 'Keine';

  const annualLeave = annualLeaveInput?.value.trim() || '30.0';
  const extraParts: string[] = [];
  const carryoverVal = Number.parseFloat((carryoverLeaveInput?.value ?? '0').replace(',', '.'));
  if (Number.isFinite(carryoverVal) && carryoverVal !== 0) {
    extraParts.push(`Resturlaub: ${carryoverLeaveInput?.value.trim()} T`);
  }
  const overtimeVal = Number.parseInt(overtimeCarryoverInput?.value ?? '0', 10);
  if (Number.isFinite(overtimeVal) && overtimeVal !== 0) {
    extraParts.push(`Uebertrag: ${overtimeVal} Min.`);
  }
  if (azvInput) {
    const azvVal = Number.parseFloat(azvInput.value.replace(',', '.'));
    if (Number.isFinite(azvVal) && azvVal !== 0) {
      extraParts.push(`AZV: ${azvInput.value.trim()} T`);
    }
  }
  if (rtInput) {
    const rtVal = Number.parseFloat(rtInput.value.replace(',', '.'));
    if (Number.isFinite(rtVal) && rtVal !== 0) {
      extraParts.push(`RT: ${rtInput.value.trim()} T`);
    }
  }
  const leaveSummary =
    extraParts.length > 0
      ? `${annualLeave} Tage Jahresurlaub (${extraParts.join(', ')})`
      : `${annualLeave} Tage Jahresurlaub`;

  const rows: WizardSummaryRow[] = [
    { label: 'Name & Kuerzel', value: nameSummary },
    { label: 'Hauptbereich & Eintritt', value: `${areaText} | ab ${entrySummary}` },
    { label: 'Vertrag', value: contractSummary },
    { label: 'Arbeitszeitmodell', value: `${flextimeLabel} | ${remoteLabel}` },
    { label: 'Nicht-Einrichtungstage', value: nonFacilitySummary },
    { label: 'Qualifikation & Fachkraft', value: `${qualSummary} | Fachkraft: ${specialistText}${keyText}` },
    { label: 'Kita-Zusatzfunktionen', value: kitaRolesSummary },
    { label: 'Urlaub & Startsalden', value: leaveSummary },
  ];

  const accountPanel = root.querySelector<HTMLElement>('[data-wizard-account-panel]');
  if (accountPanel) {
    const createAccountChoice = getSelectedRadioValue(root, 'create-account');
    if (createAccountChoice === '1') {
      const roleSelect = accountPanel.querySelector<HTMLSelectElement>('[data-wizard-account-role]');
      const accNameInput = accountPanel.querySelector<HTMLInputElement>('[data-wizard-account-display-name]');
      const accEmailInput = accountPanel.querySelector<HTMLInputElement>('[data-wizard-account-email]');
      const emailModeChecked = accountPanel.querySelector<HTMLInputElement>('input[name="account_email_mode"]:checked');

      const roleLabel = roleSelect?.selectedOptions[0]?.textContent?.trim() || 'Mitarbeiter';
      const accName = accNameInput?.value.trim() || displayName;
      const accEmail = accEmailInput?.value.trim() || '(noch nicht angegeben)';
      const emailModeLabel = emailModeChecked?.value === 'fictional' ? 'Fiktiv, kein E-Mail-Versand' : 'Echte E-Mail';

      rows.push({
        label: 'Login-Konto',
        value: `Ja: ${roleLabel} | ${accName} | ${accEmail} (${emailModeLabel})`,
      });
    } else {
      rows.push({
        label: 'Login-Konto',
        value: 'Nein (nur Mitarbeiterprofil)',
      });
    }
  }

  return rows;
}

function renderSummary(root: HTMLElement, summaryContainer: HTMLElement): void {
  const rows = buildSummaryRows(root);
  const fragment = document.createDocumentFragment();

  for (const row of rows) {
    const item = document.createElement('div');
    item.className = 'wizard-summary-item';

    const dt = document.createElement('dt');
    dt.textContent = row.label;

    const dd = document.createElement('dd');
    dd.textContent = row.value;

    item.append(dt, dd);
    fragment.append(item);
  }

  summaryContainer.replaceChildren(fragment);
}

function setContainerDisabled(container: HTMLElement, disabled: boolean): void {
  const controls = container.querySelectorAll<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>(
    'input, select, textarea'
  );
  for (const control of controls) {
    if (disabled) {
      if (control.disabled) {
        control.dataset.wizardWasDisabled = '1';
      } else {
        control.disabled = true;
      }
    } else if (control.dataset.wizardWasDisabled === '1') {
      delete control.dataset.wizardWasDisabled;
    } else {
      control.disabled = false;
    }
  }
}

function validateStep(panel: HTMLElement): { valid: boolean; firstInvalid: HTMLElement | null; message: string } {
  const controls = panel.querySelectorAll<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>(
    'input, select, textarea'
  );

  for (const control of controls) {
    if (control.disabled || control.type === 'hidden' || control.closest('[hidden]') !== null) {
      continue;
    }
    if (!control.checkValidity()) {
      const label = control.id ? panel.querySelector<HTMLLabelElement>(`label[for="${control.id}"]`) : null;
      const labelText = label?.textContent?.trim() || control.name || 'Pflichtfeld';
      const detail = control.validationMessage || 'Bitte pruefen Sie diese Eingabe.';
      return {
        valid: false,
        firstInvalid: control,
        message: `Bitte pruefen Sie "${labelText}": ${detail}`,
      };
    }
  }

  return { valid: true, firstInvalid: null, message: '' };
}

function initCreateWizard(root: HTMLElement): void {
  const form = root.querySelector<HTMLFormElement>('form');
  const stepper = root.querySelector<HTMLElement>('[data-wizard-stepper]');
  const stepButtons = Array.from(root.querySelectorAll<HTMLButtonElement>('[data-wizard-step-btn]'));
  const stepPanels = Array.from(root.querySelectorAll<HTMLElement>('[data-wizard-step]'));
  const modeButtons = Array.from(root.querySelectorAll<HTMLButtonElement>('[data-wizard-mode]'));
  const prevButton = root.querySelector<HTMLButtonElement>('[data-wizard-prev]');
  const nextButton = root.querySelector<HTMLButtonElement>('[data-wizard-next]');
  const submitButton = root.querySelector<HTMLButtonElement>('[data-wizard-submit]');
  const counterEl = root.querySelector<HTMLElement>('[data-wizard-counter]');
  const stepErrorEl = root.querySelector<HTMLElement>('[data-wizard-step-error]');
  const summaryEl = root.querySelector<HTMLElement>('[data-wizard-summary]');
  const questionBlocks = Array.from(root.querySelectorAll<HTMLElement>('[data-wizard-only-guided]'));
  const expertOnlyBlocks = Array.from(root.querySelectorAll<HTMLElement>('[data-wizard-only-expert]'));

  if (!form || stepPanels.length === 0) {
    return;
  }

  let mode: WizardMode = 'guided';
  let currentStep = 1;
  let errorStep: number | null = null;
  const visitedSteps = new Set<number>([1]);

  // Dependent panels & real form controls
  const phasesPanel = root.querySelector<HTMLElement>('[data-wizard-phases-panel]');
  const nfCheckbox = root.querySelector<HTMLInputElement>('#staff-nf-enabled');
  const nfFieldsPanel = root.querySelector<HTMLElement>('[data-non-facility-fields]');
  const flextimeSelect = root.querySelector<HTMLSelectElement>('#staff-flextime-mode');
  const remoteCheckbox = root.querySelector<HTMLInputElement>('#staff-remote-work-allowed');
  const kitaRolesPanel = root.querySelector<HTMLElement>('[data-wizard-kita-roles-panel]');
  const balancesPanel = root.querySelector<HTMLElement>('[data-wizard-balances-panel]');
  const accountPanel = root.querySelector<HTMLElement>('[data-wizard-account-panel]');
  const staffDisplayNameInput = root.querySelector<HTMLInputElement>('#staff-display-name');
  const staffPersonnelNumberInput = root.querySelector<HTMLInputElement>('#staff-personnel-number');
  const accountDisplayNameInput = accountPanel?.querySelector<HTMLInputElement>('[data-wizard-account-display-name]');
  const accountEmailInput = accountPanel?.querySelector<HTMLInputElement>('[data-wizard-account-email]');
  const accountPasswordInput = accountPanel?.querySelector<HTMLInputElement>('[data-wizard-account-password]');
  const accountEmailHint = accountPanel?.querySelector<HTMLElement>('[data-wizard-account-email-hint]');
  const fictionalBox = accountPanel?.querySelector<HTMLElement>('[data-wizard-fictional-box]');
  const fictionalPreview = accountPanel?.querySelector<HTMLElement>('[data-wizard-fictional-preview]');
  const fictionalApplyButton = accountPanel?.querySelector<HTMLButtonElement>('[data-wizard-fictional-apply]');
  const accountEmailModeRadios = accountPanel
    ? Array.from(accountPanel.querySelectorAll<HTMLInputElement>('[data-wizard-account-email-mode]'))
    : [];

  if (accountPanel) {
    wirePasswordFieldHelpers(accountPanel);
  }

  let accountDisplayNameManuallyEdited =
    Boolean(accountDisplayNameInput && accountDisplayNameInput.value.trim() !== '') &&
    accountDisplayNameInput?.value.trim() !== (staffDisplayNameInput?.value.trim() ?? '');

  const syncAccountDisplayNamePrefill = (): void => {
    if (!accountDisplayNameInput || !staffDisplayNameInput || accountDisplayNameManuallyEdited) {
      return;
    }
    accountDisplayNameInput.value = staffDisplayNameInput.value.trim();
  };

  accountDisplayNameInput?.addEventListener('input', () => {
    accountDisplayNameManuallyEdited = accountDisplayNameInput.value.trim() !== '';
  });

  const buildAccountFictionalSuggestion = (): string => {
    return buildFictionalEmailSuggestion({
      personnelNumber: staffPersonnelNumberInput?.value ?? '',
      displayName: staffDisplayNameInput?.value || accountDisplayNameInput?.value || '',
      carrierShortCode: accountPanel?.dataset.carrierShortCode ?? '',
      carrierDomainSuffix: accountPanel?.dataset.carrierDomainSuffix ?? 'de',
      fallbackDomain: accountPanel?.dataset.fallbackDomain ?? 'einrichtung.local',
    });
  };

  const syncAccountOnboardingPanel = (): void => {
    if (!accountPanel) {
      return;
    }

    const wantsAccount = getSelectedRadioValue(root, 'create-account') === '1';
    accountPanel.hidden = !wantsAccount;

    const controls = accountPanel.querySelectorAll<
      HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement | HTMLButtonElement
    >('input, select, textarea, button');
    for (const control of controls) {
      control.disabled = !wantsAccount;
    }

    if (accountDisplayNameInput) {
      accountDisplayNameInput.required = wantsAccount;
    }
    if (accountEmailInput) {
      accountEmailInput.required = wantsAccount;
    }
    if (accountPasswordInput) {
      accountPasswordInput.required = wantsAccount;
    }

    if (!wantsAccount) {
      return;
    }

    syncAccountDisplayNamePrefill();

    const isFictional = accountEmailModeRadios.some((radio) => radio.checked && radio.value === 'fictional');
    if (fictionalBox) {
      fictionalBox.hidden = !isFictional;
    }
    if (fictionalPreview) {
      fictionalPreview.textContent = buildAccountFictionalSuggestion();
    }
    if (accountEmailHint) {
      accountEmailHint.textContent = isFictional
        ? 'Reiner Anmeldename ohne Postfach. Fuer dieses Konto werden niemals E-Mails versendet; In-App-Benachrichtigungen bleiben aktiv.'
        : 'Eindeutiger Anmeldename beim Login (bei echter Adresse auch Ziel fuer E-Mail-Benachrichtigungen und Passwort-Reset).';
    }
  };

  fictionalApplyButton?.addEventListener('click', () => {
    if (!accountEmailInput) {
      return;
    }
    accountEmailInput.value = buildAccountFictionalSuggestion();
    accountEmailInput.dispatchEvent(new Event('input', { bubbles: true }));
    accountEmailInput.focus();
  });

  for (const radio of accountEmailModeRadios) {
    radio.addEventListener('change', () => {
      syncAccountOnboardingPanel();
      if (summaryEl && (mode === 'expert' || currentStep === TOTAL_STEPS)) {
        renderSummary(root, summaryEl);
      }
    });
  }

  staffDisplayNameInput?.addEventListener('input', () => {
    syncAccountDisplayNamePrefill();
    if (fictionalPreview) {
      fictionalPreview.textContent = buildAccountFictionalSuggestion();
    }
  });

  staffPersonnelNumberInput?.addEventListener('input', () => {
    if (fictionalPreview) {
      fictionalPreview.textContent = buildAccountFictionalSuggestion();
    }
  });

  const hideStepError = (): void => {
    if (stepErrorEl) {
      stepErrorEl.hidden = true;
      stepErrorEl.textContent = '';
    }
  };

  const showStepError = (message: string): void => {
    if (stepErrorEl) {
      stepErrorEl.textContent = message;
      stepErrorEl.hidden = false;
    }
  };

  const syncQuestionPanels = (): void => {
    syncAccountOnboardingPanel();

    if (mode === 'expert') {
      if (phasesPanel) {
        phasesPanel.hidden = false;
        setContainerDisabled(phasesPanel, false);
      }
      if (kitaRolesPanel) {
        kitaRolesPanel.hidden = false;
        setContainerDisabled(kitaRolesPanel, false);
      }
      if (balancesPanel) {
        balancesPanel.hidden = false;
      }
      if (nfFieldsPanel && nfCheckbox) {
        nfFieldsPanel.hidden = !nfCheckbox.checked;
      }
      return;
    }

    const phasesChoice = getSelectedRadioValue(root, 'contract-phases');
    if (phasesPanel) {
      const hidePhases = phasesChoice !== 'yes';
      phasesPanel.hidden = hidePhases;
      setContainerDisabled(phasesPanel, hidePhases);
    }

    const nfChoice = getSelectedRadioValue(root, 'non-facility');
    if (nfCheckbox && nfChoice !== '') {
      const shouldEnable = nfChoice === 'yes';
      if (nfCheckbox.checked !== shouldEnable) {
        nfCheckbox.checked = shouldEnable;
        nfCheckbox.dispatchEvent(new Event('change', { bubbles: true }));
      }
    }

    const flexChoice = getSelectedRadioValue(root, 'flextime');
    if (flextimeSelect && flexChoice !== '' && flextimeSelect.value !== flexChoice) {
      flextimeSelect.value = flexChoice;
      flextimeSelect.dispatchEvent(new Event('change', { bubbles: true }));
    }

    const remoteChoice = getSelectedRadioValue(root, 'remote-work');
    if (remoteCheckbox && remoteChoice !== '') {
      remoteCheckbox.checked = remoteChoice === 'yes';
    }

    const kitaChoice = getSelectedRadioValue(root, 'kita-roles');
    if (kitaRolesPanel) {
      const hideKitaRoles = kitaChoice !== 'yes';
      kitaRolesPanel.hidden = hideKitaRoles;
      setContainerDisabled(kitaRolesPanel, hideKitaRoles);
    }

    const balancesChoice = getSelectedRadioValue(root, 'start-balances');
    if (balancesPanel) {
      const hideBalances = balancesChoice !== 'yes';
      balancesPanel.hidden = hideBalances;
      if (hideBalances) {
        for (const requiredInput of balancesPanel.querySelectorAll<HTMLInputElement>('input[required]')) {
          if (requiredInput.value.trim() === '' || !requiredInput.checkValidity()) {
            requiredInput.value = '0';
          }
        }
      }
    }
  };

  const updateView = (): void => {
    const isGuided = mode === 'guided';

    for (const btn of modeButtons) {
      const isSelected = btn.dataset.wizardMode === mode;
      btn.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
    }

    if (stepper) {
      stepper.hidden = !isGuided;
    }

    for (const block of questionBlocks) {
      block.hidden = !isGuided;
    }

    for (const block of expertOnlyBlocks) {
      block.hidden = isGuided;
    }

    for (const panel of stepPanels) {
      const stepNum = Number.parseInt(panel.dataset.wizardStep ?? '1', 10);
      panel.hidden = isGuided && stepNum !== currentStep;
    }

    for (const btn of stepButtons) {
      const stepNum = Number.parseInt(btn.dataset.wizardStepBtn ?? '1', 10);
      if (stepNum === currentStep) {
        btn.setAttribute('aria-current', 'step');
      } else {
        btn.removeAttribute('aria-current');
      }
      btn.classList.toggle('is-done', stepNum < currentStep && visitedSteps.has(stepNum) && errorStep !== stepNum);
      btn.classList.toggle('is-error', errorStep === stepNum);
    }

    if (prevButton) {
      prevButton.hidden = !isGuided || currentStep <= 1;
    }
    if (nextButton) {
      nextButton.hidden = !isGuided || currentStep >= TOTAL_STEPS;
    }
    if (submitButton) {
      submitButton.hidden = isGuided && currentStep < TOTAL_STEPS;
    }
    if (counterEl) {
      counterEl.hidden = !isGuided;
      counterEl.textContent = `Schritt ${currentStep} von ${TOTAL_STEPS}`;
    }

    syncQuestionPanels();

    if (summaryEl && (!isGuided || currentStep === TOTAL_STEPS)) {
      renderSummary(root, summaryEl);
    }
  };

  const goToStep = (targetStep: number, validateCurrent: boolean): void => {
    const clamped = Math.max(1, Math.min(TOTAL_STEPS, targetStep));
    if (validateCurrent && clamped > currentStep && mode === 'guided') {
      const activePanel = stepPanels.find((p) => Number.parseInt(p.dataset.wizardStep ?? '0', 10) === currentStep);
      if (activePanel) {
        const result = validateStep(activePanel);
        if (!result.valid) {
          errorStep = currentStep;
          showStepError(result.message);
          updateView();
          if (result.firstInvalid) {
            openEnclosingDetails(result.firstInvalid);
            result.firstInvalid.focus();
          }
          return;
        }
      }
    }

    hideStepError();
    if (errorStep === currentStep) {
      errorStep = null;
    }
    currentStep = clamped;
    visitedSteps.add(currentStep);
    updateView();
  };

  // Mode toggle handlers
  for (const btn of modeButtons) {
    btn.addEventListener('click', () => {
      const nextMode = btn.dataset.wizardMode === 'expert' ? 'expert' : 'guided';
      if (nextMode === mode) {
        return;
      }
      mode = nextMode;
      hideStepError();
      if (mode === 'guided') {
        // Sync radio choices from real controls when returning from expert view
        if (nfCheckbox) {
          setRadioValue(root, 'non-facility', nfCheckbox.checked ? 'yes' : 'no');
        }
        if (flextimeSelect) {
          setRadioValue(root, 'flextime', flextimeSelect.value);
        }
        if (remoteCheckbox) {
          setRadioValue(root, 'remote-work', remoteCheckbox.checked ? 'yes' : 'no');
        }
        const phaseCount = root.querySelectorAll('[data-phase-list] [data-phase-row]').length;
        if (phaseCount > 0) {
          setRadioValue(root, 'contract-phases', 'yes');
        }
        const roleCount = root.querySelectorAll('[data-kita-role-list] [data-kita-role-row]').length;
        if (roleCount > 0) {
          setRadioValue(root, 'kita-roles', 'yes');
        }
      }
      updateView();
    });
  }

  // Stepper button handlers
  for (const btn of stepButtons) {
    btn.addEventListener('click', () => {
      const targetStep = Number.parseInt(btn.dataset.wizardStepBtn ?? '1', 10);
      goToStep(targetStep, targetStep > currentStep);
    });
  }

  prevButton?.addEventListener('click', () => {
    goToStep(currentStep - 1, false);
  });

  nextButton?.addEventListener('click', () => {
    goToStep(currentStep + 1, true);
  });

  // Listen to wizard radio questions
  root.addEventListener('change', (event: Event) => {
    const target = event.target;
    if (target instanceof HTMLInputElement && target.dataset.wizardQ) {
      syncQuestionPanels();
    }
    if (summaryEl && (mode === 'expert' || currentStep === TOTAL_STEPS)) {
      renderSummary(root, summaryEl);
    }
  });

  root.addEventListener('input', () => {
    if (summaryEl && (mode === 'expert' || currentStep === TOTAL_STEPS)) {
      renderSummary(root, summaryEl);
    }
  });

  // Bidirectional sync when real controls are toggled directly
  nfCheckbox?.addEventListener('change', () => {
    setRadioValue(root, 'non-facility', nfCheckbox.checked ? 'yes' : 'no');
  });

  flextimeSelect?.addEventListener('change', () => {
    setRadioValue(root, 'flextime', flextimeSelect.value);
  });

  remoteCheckbox?.addEventListener('change', () => {
    setRadioValue(root, 'remote-work', remoteCheckbox.checked ? 'yes' : 'no');
  });

  // Catch HTML5 invalid events on submit and jump to the offending step
  form.addEventListener(
    'invalid',
    (event: Event) => {
      const target = event.target;
      if (!(target instanceof HTMLElement)) {
        return;
      }
      openEnclosingDetails(target);
      const hiddenSubpanel = target.closest<HTMLElement>('.wizard-subpanel[hidden]');
      if (hiddenSubpanel) {
        hiddenSubpanel.hidden = false;
      }
      const ownerPanel = stepPanels.find((panel) => panel.contains(target));
      if (ownerPanel && mode === 'guided') {
        const ownerStep = Number.parseInt(ownerPanel.dataset.wizardStep ?? '1', 10);
        errorStep = ownerStep;
        currentStep = ownerStep;
        visitedSteps.add(ownerStep);
        updateView();
      }
    },
    true
  );

  // Auto-jump to server-side error step after failed POST re-render
  const serverErrorEl = root.querySelector<HTMLElement>('[data-staff-server-error]');
  if (serverErrorEl) {
    const detected = detectErrorTarget(serverErrorEl.textContent ?? '');
    if (detected) {
      errorStep = detected.step;
      currentStep = detected.step;
      visitedSteps.add(detected.step);
    }
  }

  updateView();
}

function initEditTabsErrorJump(root: HTMLElement): void {
  const serverErrorEl = root.querySelector<HTMLElement>('[data-staff-server-error]');
  if (!serverErrorEl) {
    return;
  }

  const detected = detectErrorTarget(serverErrorEl.textContent ?? '');
  if (!detected) {
    return;
  }

  const tabButton = root.querySelector<HTMLButtonElement>(`button[role="tab"][data-tab-key="${detected.editTab}"]`);
  if (tabButton) {
    tabButton.click();
  }
}

export function initStaffWizard(): void {
  const wizardRoot = document.querySelector<HTMLElement>('[data-staff-wizard]');
  if (wizardRoot) {
    initCreateWizard(wizardRoot);
  }

  const tabsRoot = document.querySelector<HTMLElement>('[data-staff-tabs]');
  if (tabsRoot) {
    initEditTabsErrorJump(tabsRoot);
  }
}
