import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  buildFictionalEmailSuggestion,
  type FictionalEmailSuggestionOptions,
  generateSecurePassword,
  normalizeLoginLocalPart,
  resolveFictionalLoginDomain,
  wirePasswordFieldHelpers,
} from '../../assets/identity/email-mode-helper.ts';

describe('email-mode-helper pure logic', () => {
  describe('normalizeLoginLocalPart', () => {
    it('transliterates German umlauts, lowercases, normalizes spaces/dots, and strips invalid characters', () => {
      assert.equal(normalizeLoginLocalPart('  Jürgen Müller-Straße  '), 'juergen.mueller-strasse');
      assert.equal(normalizeLoginLocalPart('Özgür  Ärger!!'), 'oezguer.aerger');
      assert.equal(normalizeLoginLocalPart('...anna...schmidt...'), 'anna.schmidt');
      assert.equal(normalizeLoginLocalPart('__MA-0042__'), 'ma-0042');
      assert.equal(normalizeLoginLocalPart('!!! @@@'), '');
      assert.equal(normalizeLoginLocalPart(''), '');
    });
  });

  describe('resolveFictionalLoginDomain', () => {
    it('builds carrier shortCode.suffix domain or falls back to custom/standalone einrichtung.local', () => {
      assert.equal(resolveFictionalLoginDomain('KITA-NORD'), 'kita-nord.de');
      assert.equal(resolveFictionalLoginDomain('  Kita-Nord ', ' ORG '), 'kita-nord.org');
      assert.equal(resolveFictionalLoginDomain('hort', '   '), 'hort.de');
      assert.equal(resolveFictionalLoginDomain('', 'de', 'Schule.Local'), 'schule.local');
      assert.equal(resolveFictionalLoginDomain('   ', '', '   '), 'einrichtung.local');
      assert.equal(resolveFictionalLoginDomain(), 'einrichtung.local');
    });
  });

  describe('buildFictionalEmailSuggestion', () => {
    it('prefers staff number over display name and supports carrier vs standalone domain', () => {
      const carrierOptions: FictionalEmailSuggestionOptions = {
        personnelNumber: ' P-1042 ',
        displayName: 'Max Mustermann',
        carrierShortCode: 'TRG',
        carrierDomainSuffix: 'org',
      };
      assert.equal(buildFictionalEmailSuggestion(carrierOptions), 'p-1042@trg.org');

      assert.equal(
        buildFictionalEmailSuggestion({
          personnelNumber: '   ',
          displayName: 'Bärbel Weiß',
        }),
        'baerbel.weiss@einrichtung.local'
      );

      assert.equal(
        buildFictionalEmailSuggestion({
          personnelNumber: '!!!',
          displayName: '***',
          carrierShortCode: 'kita',
        }),
        'mitarbeiter@kita.de'
      );
    });
  });

  describe('generateSecurePassword', () => {
    it('enforces default length 16 and clamps bounds to 12..32', () => {
      assert.equal(generateSecurePassword().length, 16);
      assert.equal(generateSecurePassword(4).length, 12);
      assert.equal(generateSecurePassword(12).length, 12);
      assert.equal(generateSecurePassword(24).length, 24);
      assert.equal(generateSecurePassword(64).length, 32);
    });

    it('guarantees all 4 character classes, excludes ambiguous characters, and varies across runs', () => {
      const generated = new Set<string>();
      const ambiguousPattern = /[IOl01\s]/;
      const symbolPattern = /[!@#$%&*\-_=+?]/;

      for (let i = 0; i < 50; i += 1) {
        const pwd = generateSecurePassword(16);
        assert.equal(pwd.length, 16);
        assert.match(pwd, /[A-Z]/, 'must contain uppercase letter');
        assert.match(pwd, /[a-z]/, 'must contain lowercase letter');
        assert.match(pwd, /[0-9]/, 'must contain digit');
        assert.match(pwd, symbolPattern, 'must contain allowed symbol');
        assert.doesNotMatch(pwd, ambiguousPattern, 'must exclude ambiguous characters and whitespace');
        generated.add(pwd);
      }

      assert.equal(generated.size, 50, 'should generate unique passwords across 50 runs');
    });
  });

  describe('wirePasswordFieldHelpers', () => {
    it('toggles password visibility, updates aria-pressed/label, and stays idempotent when wired twice', () => {
      class FakeInput {
        type = 'password';
        value = 'Secret123!';
      }

      class FakeButton {
        dataset: Record<string, string | undefined>;
        textContent = 'Anzeigen';
        readonly attributes = new Map<string, string>([['aria-pressed', 'false']]);
        private readonly clickHandlers: Array<() => void> = [];

        constructor(targetId: string) {
          this.dataset = { passwordTarget: targetId };
        }

        addEventListener(eventName: string, handler: () => void): void {
          if (eventName === 'click') {
            this.clickHandlers.push(handler);
          }
        }

        setAttribute(name: string, value: string): void {
          this.attributes.set(name, value);
        }

        click(): void {
          for (const handler of this.clickHandlers) {
            handler();
          }
        }
      }

      const loginInput = new FakeInput();
      const toggleBtn = new FakeButton('login-password');

      const fakeContainer = {
        querySelectorAll(selector: string): ReadonlyArray<FakeButton> {
          return selector === '[data-password-toggle]' ? [toggleBtn] : [];
        },
      } as unknown as ParentNode;

      const globalRecord = globalThis as unknown as {
        HTMLInputElement?: unknown;
        document?: unknown;
      };
      const prevHtmlInput = globalRecord.HTMLInputElement;
      const prevDocument = globalRecord.document;

      globalRecord.HTMLInputElement = FakeInput;
      globalRecord.document = {
        getElementById(id: string): FakeInput | null {
          return id === 'login-password' ? loginInput : null;
        },
      };

      try {
        wirePasswordFieldHelpers(fakeContainer);
        // Second call must NOT double-bind the click handler
        wirePasswordFieldHelpers(fakeContainer);

        toggleBtn.click();
        assert.equal(loginInput.type, 'text');
        assert.equal(toggleBtn.textContent, 'Verbergen');
        assert.equal(toggleBtn.attributes.get('aria-pressed'), 'true');

        toggleBtn.click();
        assert.equal(loginInput.type, 'password');
        assert.equal(toggleBtn.textContent, 'Anzeigen');
        assert.equal(toggleBtn.attributes.get('aria-pressed'), 'false');
      } finally {
        globalRecord.HTMLInputElement = prevHtmlInput;
        globalRecord.document = prevDocument;
      }
    });
  });
});
