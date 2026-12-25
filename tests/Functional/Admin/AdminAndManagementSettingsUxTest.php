<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class AdminAndManagementSettingsUxTest extends DatabaseWebTestCase
{
    public function testAllHarmonizedAdminAndManagementSettingsPagesRenderCleanlyWithoutDuplicateIds(): void
    {
        $superAdmin = $this->createUser(
            email: 'superadmin-17c2@example.test',
            displayName: 'Superadmin UX Test',
            plainPassword: 'SuperPassword12345!',
            role: UserRole::SuperAdmin,
        );

        $carrierA = $this->createCarrier('Traeger Nord UX');
        $this->createCarrier('Traeger Sued UX');

        $facility = $this->createFacility(
            name: 'Kita Musterblick UX',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: $carrierA->getId(),
        );

        $leitungUser = $this->createUser(
            email: 'leitung-17c2@example.test',
            displayName: 'Leitung UX Test',
            plainPassword: 'LeitungPassword12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        $this->createUser(
            email: 'planer-17c2@example.test',
            displayName: 'Planer UX Test',
            plainPassword: 'PlanerPassword12345!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
        );

        $this->loginUserWithMfa($superAdmin);

        // Seed 2 carrier schedule codes so loop-rendered edit dialogs are exercised for duplicate IDs.
        $carrierCodesUrl = sprintf('/carriers/%s/schedule-codes', $carrierA->getIdString());
        foreach ([['FOB1', 'Fortbildung Eins'], ['FOB2', 'Fortbildung Zwei']] as [$code, $fullName]) {
            $crawler = $this->client->request('GET', $carrierCodesUrl);
            self::assertResponseIsSuccessful();
            $form = $crawler->selectButton('Traeger-Code anlegen')->form([
                'code' => $code,
                'full_name' => $fullName,
                'effect' => 'hint_only',
            ]);
            $this->client->submit($form);
            self::assertResponseRedirects($carrierCodesUrl);
        }

        // Seed 2 facility schedule codes so loop-rendered edit dialogs are exercised for duplicate IDs.
        $facilityCodesUrl = sprintf('/facilities/%s/settings/schedule-codes', $facility->getIdString());
        foreach ([['TEAM1', 'Team Runde Eins'], ['TEAM2', 'Team Runde Zwei']] as [$code, $fullName]) {
            $crawler = $this->client->request('GET', $facilityCodesUrl);
            self::assertResponseIsSuccessful();
            $form = $crawler->selectButton('Einrichtungs-Code anlegen')->form([
                'code' => $code,
                'full_name' => $fullName,
                'effect' => 'hint_only',
            ]);
            $this->client->submit($form);
            self::assertResponseRedirects($facilityCodesUrl);
        }

        // Seed 2 permission groups so loop-rendered edit cards and permission tips are exercised.
        foreach ([
            ['pg_ux_one', 'Planer Gruppe Eins'],
            ['pg_ux_two', 'Planer Gruppe Zwei'],
        ] as [$code, $name]) {
            $crawler = $this->client->request('GET', '/admin/permission-groups');
            self::assertResponseIsSuccessful();
            $form = $crawler->selectButton('Berechtigungsgruppe anlegen')->form([
                'target_role' => UserRole::Planer->value,
                'name' => $name,
                'code' => $code,
                'description' => 'Testbeschreibung fuer '.$name,
            ]);
            $this->client->submit($form);
            self::assertResponseRedirects('/admin/permission-groups');
        }

        /** @var array<string, bool> $pagesWithExpectedAdvancedDisclosure */
        $pagesWithExpectedAdvancedDisclosure = [
            '/admin/security-settings' => true,
            '/admin/mail-settings' => true,
            sprintf('/carriers/%s/mail-settings', $carrierA->getIdString()) => true,
            sprintf('/facilities/%s/mail-settings', $facility->getIdString()) => true,
            '/admin/legal' => true,
            '/admin/system' => true,
            '/carriers' => true,
            '/admin/facility-types' => true,
            '/admin/terminology' => true,
            '/facilities/new' => true,
            sprintf('/carriers/%s/export-password', $carrierA->getIdString()) => false,
            sprintf('/carriers/%s/terminology', $carrierA->getIdString()) => false,
            sprintf('/carriers/%s/branding', $carrierA->getIdString()) => false,
            sprintf('/facilities/%s/settings', $facility->getIdString()) => false,
            $carrierCodesUrl => true,
            $facilityCodesUrl => true,
            '/accounts' => true,
            sprintf('/accounts/%s/edit', $leitungUser->getIdString()) => true,
            '/admin/permission-groups' => true,
        ];

        $forbiddenVendorTokens = [
            'cron-job.org',
            'Aegis',
            '2FAS',
            'Bitwarden',
            'KeePassXC',
            'Proton Pass',
        ];

        foreach ($pagesWithExpectedAdvancedDisclosure as $path => $expectAdvancedDetails) {
            $crawler = $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(200, sprintf('Expected 200 OK for %s', $path));

            $content = (string) $this->client->getResponse()->getContent();

            // 1. Harmonized plain-German "Auswirkung:" explanations
            self::assertGreaterThan(
                0,
                $crawler->filter('.setting-effect')->count(),
                sprintf('Expected .setting-effect block on %s', $path),
            );
            self::assertStringContainsString(
                'Auswirkung:',
                $content,
                sprintf('Expected "Auswirkung:" explanation on %s', $path),
            );

            // 2. Accessible (i) info-tip triggers and panels
            $triggers = $crawler->filter('[data-info-tip-trigger]');
            self::assertGreaterThan(
                0,
                $triggers->count(),
                sprintf('Expected at least one (i) info-tip trigger on %s', $path),
            );

            // 3. Collapsible advanced disclosure where appropriate
            if ($expectAdvancedDetails) {
                self::assertGreaterThan(
                    0,
                    $crawler->filter('details.settings-advanced')->count(),
                    sprintf('Expected <details class="settings-advanced"> on %s', $path),
                );
            }

            // 4. Zero duplicate id="..." attributes across the entire rendered HTML document
            $this->assertNoDuplicateHtmlIds($crawler, $path);

            // 5. Every info-tip trigger's aria-controls resolves to exactly one info-tip panel
            foreach ($triggers as $triggerNode) {
                if (!$triggerNode instanceof \DOMElement) {
                    continue;
                }
                $controlsId = trim($triggerNode->getAttribute('aria-controls'));
                self::assertNotSame('', $controlsId, sprintf('Missing aria-controls on info-tip trigger on %s', $path));
                self::assertCount(
                    1,
                    $crawler->filter(sprintf('[id="%s"][data-info-tip-panel]', $controlsId)),
                    sprintf('Expected exactly one info-tip panel #%s on %s', $controlsId, $path),
                );
            }

            // 6. Strict CSP hygiene: no inline style attributes, no inline <style>/<script> tags
            self::assertCount(0, $crawler->filter('[style]'), sprintf('Found inline style attribute on %s', $path));
            self::assertCount(0, $crawler->filter('style'), sprintf('Found inline <style> tag on %s', $path));
            foreach ($crawler->filter('script') as $scriptNode) {
                if (!$scriptNode instanceof \DOMElement) {
                    continue;
                }
                self::assertNotSame(
                    '',
                    trim($scriptNode->getAttribute('src')),
                    sprintf('Found inline <script> without src on %s', $path),
                );
            }

            // 7. Provider-neutral wording check
            foreach ($forbiddenVendorTokens as $forbiddenToken) {
                self::assertStringNotContainsString(
                    $forbiddenToken,
                    $content,
                    sprintf('Found non-neutral vendor token "%s" on %s', $forbiddenToken, $path),
                );
            }
        }
    }

    private function assertNoDuplicateHtmlIds(Crawler $crawler, string $path): void
    {
        /** @var array<string, int> $counts */
        $counts = [];
        foreach ($crawler->filter('[id]') as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $id = $node->getAttribute('id');
            if ($id === '') {
                continue;
            }
            $counts[$id] = ($counts[$id] ?? 0) + 1;
        }

        $duplicates = array_filter($counts, static fn (int $count): bool => $count > 1);
        self::assertSame(
            [],
            $duplicates,
            sprintf('Duplicate HTML id attributes found on %s: %s', $path, implode(', ', array_keys($duplicates))),
        );
    }
}
