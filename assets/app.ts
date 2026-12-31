import './styles/tokens.css';
import './styles/shell.css';
import './styles/app.css';
import './styles/schedule.css';
import './styles/rule-studio.css';
import './styles/absence-requests.css';
import './styles/calendar.css';
import './styles/support.css';
import './styles/print.css';
import { initAbsenceRequestsUi } from './absence-requests/requests-ui.ts';
import { initAutomationDayTemplates } from './automation/day-templates-tab.ts';
import { initFairnessLimitsEditor } from './automation/fairness-limits.ts';
import { initRuleStudio } from './automation/rule-studio.ts';
import { initStaffingRuleForms } from './automation/staffing-rule-form.ts';
import { initAvatarCropper } from './avatar-cropper.ts';
import { initCutoffControls } from './facility/cutoff-controls.ts';
import { initLeadApprovalControls } from './facility/lead-approval-controls.ts';
import { initScheduleCodeForms } from './facility/schedule-code-form.ts';
import { initTerminologyControls } from './facility/terminology-controls.ts';
import { initAccountForm, initLifecycleRetentionGroup } from './identity/account-form.ts';
import { initAccountPromoteForm } from './identity/account-promote.ts';
import { initAccountsListFilter } from './identity/accounts-list-filter.ts';
import { initAuthIdleAutoRefresh } from './identity/auth-idle-refresh.ts';
import { wirePasswordFieldHelpers } from './identity/email-mode-helper.ts';
import { initKioskLoginUi } from './identity/kiosk-login.ts';
import { initPermissionGroupForm } from './identity/permission-group-form.ts';
import { initMailCronRevealDialog, initMailSettingsForm } from './notifications/mail-settings.ts';
import { initNotificationsUi } from './notifications/notifications-ui.ts';
import { initBulkTimesheetFilter } from './reporting/bulk-timesheet-filter.ts';
import { initCalendarUi } from './reporting/calendar-ui.ts';
import { initFunctionOverviewFilter } from './reporting/functions-filter.ts';
import { initReportingControls } from './reporting/print-controls.ts';
import { initSignaturePads } from './reporting/signature-pad.ts';
import { initTimesheetRemarksGuard } from './reporting/timesheet-remarks.ts';
import { initMyEventsForm } from './schedule/my-events-form.ts';
import { initReleaseCalendar } from './schedule/release-calendar.ts';
import { initScheduleActions } from './schedule/schedule-actions.ts';
import { initScheduleMatrix } from './schedule/schedule-matrix.ts';
import { initShiftChangeForms } from './schedule/shift-change-form.ts';
import { initTimeCorrectionPreview } from './schedule/time-correction-preview.ts';
import { initPasskeyControls } from './security/passkeys.ts';
import { initStepUpControls } from './security/step-up.ts';
import { initIdleTimeout } from './session/idle-timeout.ts';
import { initStaffForm } from './staff/staff-form.ts';
import { initStaffListFilter } from './staff/staff-list-filter.ts';
import { initStaffMobilityForm } from './staff/staff-mobility.ts';
import { initTimeTrackingUi } from './time-tracking/clock-ui.ts';
import { initOvertimeCreditsUi } from './time-tracking/overtime-credits.ts';
import { initTeamPresenceCharts } from './time-tracking/team-presence-charts.ts';
import { initAppShell } from './ui/app-shell.ts';
import { initInfoPopovers } from './ui/info-popover.ts';
import { initSecondsPreviews } from './ui/seconds-preview.ts';
import { initSectionTabs } from './ui/section-tabs.ts';
import { initStaffWizard } from './ui/staff-wizard.ts';
import { initTableRowDialogs, validateExternalDialogForms } from './ui/table-row-dialogs.ts';
import { initThemeSwitcher } from './ui/theme-switcher.ts';
import { initUnsavedChangesGuard } from './ui/unsaved-changes.ts';
import { initFacilityExportForm } from './workspace/facility-export.ts';

function initDialogs(): void {
  const openTriggers = document.querySelectorAll<HTMLElement>('[data-dialog-open]');
  for (const trigger of openTriggers) {
    const targetId = trigger.dataset.dialogOpen;
    if (!targetId) {
      continue;
    }

    trigger.addEventListener('click', () => {
      const dialog = document.getElementById(targetId);
      if (dialog instanceof HTMLDialogElement && !dialog.open) {
        if (!validateExternalDialogForms(dialog)) {
          return;
        }
        dialog.showModal();
      }
    });
  }

  const closeTriggers = document.querySelectorAll<HTMLElement>('[data-dialog-close]');
  for (const trigger of closeTriggers) {
    trigger.addEventListener('click', () => {
      const dialog = trigger.closest('dialog');
      if (dialog instanceof HTMLDialogElement && dialog.open) {
        dialog.close();
      }
    });
  }

  const dialogs = document.querySelectorAll<HTMLDialogElement>('dialog.app-dialog');
  for (const dialog of dialogs) {
    if (dialog.id === 'idle-timeout-warning-dialog') {
      continue;
    }

    dialog.addEventListener('click', (event: MouseEvent) => {
      if (event.target === dialog) {
        dialog.close();
      }
    });
  }

  const detailsTriggers = document.querySelectorAll<HTMLElement>('[data-details-open]');
  for (const trigger of detailsTriggers) {
    const targetId = trigger.dataset.detailsOpen;
    if (!targetId) {
      continue;
    }

    trigger.addEventListener('click', () => {
      const target = document.getElementById(targetId);
      if (target instanceof HTMLDetailsElement) {
        target.open = true;
        target.scrollIntoView({ behavior: 'smooth', block: 'start' });
        const firstField = target.querySelector<HTMLElement>('input:not([type="hidden"]), select, textarea');
        firstField?.focus();
      }
    });
  }
}

function initDeployConfirmDialog(): void {
  const form = document.querySelector<HTMLFormElement>('[data-deploy-migrate-form]');
  const trigger = form?.querySelector<HTMLButtonElement>('[data-deploy-migrate-trigger]') ?? null;
  const dialogElement = document.querySelector<HTMLElement>('[data-deploy-migrate-dialog]');
  const dialog = dialogElement instanceof HTMLDialogElement ? dialogElement : null;
  const confirmBtn = dialog?.querySelector<HTMLButtonElement>('[data-deploy-migrate-confirm]') ?? null;

  if (!form || !trigger || !dialog || !confirmBtn) {
    return;
  }

  let confirmed = false;

  trigger.addEventListener('click', (event: MouseEvent) => {
    if (confirmed) {
      confirmed = false;
      return;
    }
    if (!form.reportValidity()) {
      return;
    }
    event.preventDefault();
    if (!dialog.open) {
      dialog.showModal();
    }
  });

  confirmBtn.addEventListener('click', () => {
    confirmed = true;
    if (dialog.open) {
      dialog.close();
    }
    if (typeof form.requestSubmit === 'function') {
      form.requestSubmit(trigger);
      return;
    }
    const hiddenAction = document.createElement('input');
    hiddenAction.type = 'hidden';
    hiddenAction.name = 'action';
    hiddenAction.value = trigger.value;
    form.appendChild(hiddenAction);
    form.submit();
  });
}

function initInvalidDetailsAutoOpen(): void {
  document.addEventListener(
    'invalid',
    (event: Event) => {
      const target = event.target;
      if (!(target instanceof HTMLElement)) {
        return;
      }
      let ancestor = target.parentElement;
      while (ancestor) {
        if (ancestor instanceof HTMLDetailsElement && !ancestor.open) {
          ancestor.open = true;
        }
        ancestor = ancestor.parentElement;
      }
    },
    true
  );
}

function initWorkspace(): void {
  const root = document.documentElement;
  root.dataset.appReady = 'true';
  initInvalidDetailsAutoOpen();
  initDialogs();
  initTableRowDialogs();
  initDeployConfirmDialog();
  wirePasswordFieldHelpers(document);
  initAppShell();
  initThemeSwitcher();
  initInfoPopovers();
  initSecondsPreviews();
  initSectionTabs();
  initRuleStudio();
  initStaffingRuleForms();
  initFairnessLimitsEditor();
  initAutomationDayTemplates();
  initUnsavedChangesGuard();
  initCutoffControls();
  initLeadApprovalControls();
  initTerminologyControls();
  initScheduleCodeForms();
  initReportingControls();
  initBulkTimesheetFilter();
  initFunctionOverviewFilter();
  initTimesheetRemarksGuard();
  initSignaturePads();
  initCalendarUi();
  initPasskeyControls();
  initStepUpControls();
  initTimeTrackingUi();
  initTeamPresenceCharts();
  initOvertimeCreditsUi();
  initAbsenceRequestsUi();
  initNotificationsUi();
  initShiftChangeForms();
  initTimeCorrectionPreview();
  initKioskLoginUi();
  initAvatarCropper();
  initAuthIdleAutoRefresh();
  initIdleTimeout();

  for (const accountForm of document.querySelectorAll<HTMLFormElement>('[data-account-form]')) {
    initAccountForm(accountForm);
  }

  for (const promoteForm of document.querySelectorAll<HTMLFormElement>('[data-account-promote-form]')) {
    initAccountPromoteForm(promoteForm);
  }

  for (const retentionGroup of document.querySelectorAll<HTMLElement>('[data-lifecycle-retention-group]')) {
    initLifecycleRetentionGroup(retentionGroup);
  }

  for (const permissionGroupForm of document.querySelectorAll<HTMLFormElement>('[data-permission-group-form]')) {
    initPermissionGroupForm(permissionGroupForm);
  }

  const scheduleRoot = document.querySelector<HTMLElement>('[data-schedule-matrix]');
  if (scheduleRoot) {
    initScheduleMatrix(scheduleRoot);
    initScheduleActions(scheduleRoot);
  }

  const releaseCalendarRoot = document.querySelector<HTMLElement>('[data-release-calendar]');
  if (releaseCalendarRoot) {
    initReleaseCalendar(releaseCalendarRoot);
  }

  const staffFormRoot = document.querySelector<HTMLElement>('[data-staff-form]');
  if (staffFormRoot) {
    initStaffForm(staffFormRoot);
    initStaffWizard();
  }

  initStaffListFilter();
  initAccountsListFilter();

  for (const mobilityForm of document.querySelectorAll<HTMLFormElement>('[data-mobility-form]')) {
    initStaffMobilityForm(mobilityForm);
  }

  const myEventsForm = document.querySelector<HTMLFormElement>('[data-my-events-form]');
  if (myEventsForm) {
    initMyEventsForm(myEventsForm);
  }

  for (const mailSettingsForm of document.querySelectorAll<HTMLFormElement>('[data-mail-settings-form]')) {
    initMailSettingsForm(mailSettingsForm);
  }

  for (const cronRevealDialog of document.querySelectorAll<HTMLDialogElement>('[data-mail-cron-reveal-dialog]')) {
    initMailCronRevealDialog(cronRevealDialog);
  }

  for (const exportForm of document.querySelectorAll<HTMLFormElement>('[data-facility-export-form]')) {
    initFacilityExportForm(exportForm);
  }
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initWorkspace, { once: true });
} else {
  initWorkspace();
}
