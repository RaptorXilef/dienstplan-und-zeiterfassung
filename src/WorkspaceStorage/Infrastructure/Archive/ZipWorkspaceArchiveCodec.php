<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Archive;

use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Workspace\InvalidWorkspaceArchiveException;
use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\WorkspaceArchiveCodecInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Contracts\Workspace\WorkspaceYearData;
use App\SharedKernel\Domain\FacilityId;

final readonly class ZipWorkspaceArchiveCodec implements WorkspaceArchiveCodecInterface
{
    public const string SUPPORTED_SCHEMA_VERSION = WorkspaceSnapshot::CURRENT_SCHEMA_VERSION;
    public const string APP_VERSION = '0.1.0';
    public const int MAX_ARCHIVE_BYTES = 5 * 1024 * 1024;
    public const int MAX_UNCOMPRESSED_BYTES = 10 * 1024 * 1024;

    private const string MANIFEST_ENTRY = 'manifest.json';
    private const string WORKSPACE_ENTRY = 'workspace.json';

    public function __construct(
        private WorkspaceSnapshotSerializer $serializer,
    ) {
    }

    public function encode(WorkspaceSnapshot $snapshot): string
    {
        if ($snapshot->schemaVersion !== self::SUPPORTED_SCHEMA_VERSION) {
            throw new InvalidWorkspaceArchiveException(sprintf('Schema-Version "%s" wird fuer den Export nicht unterstuetzt.', $snapshot->schemaVersion));
        }

        $workspaceJson = json_encode(
            $this->serializer->toArray($snapshot),
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRETTY_PRINT,
        );

        $manifest = [
            'schema_version' => self::SUPPORTED_SCHEMA_VERSION,
            'app_version' => self::APP_VERSION,
            'facility_id' => $snapshot->facilityId->toString(),
            'planning_year' => $snapshot->planningYear,
            'exported_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
            'checksum_sha256' => hash('sha256', $workspaceJson),
        ];

        if ($snapshot->additionalYears !== []) {
            $manifest['included_years'] = $snapshot->includedYears();
        }

        $manifestJson = json_encode(
            $manifest,
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRETTY_PRINT,
        );

        $tmpFile = tempnam(sys_get_temp_dir(), 'dpz_zip_');
        if ($tmpFile === false) {
            throw new InvalidWorkspaceArchiveException('Temporaere Datei fuer ZIP-Export konnte nicht erstellt werden.');
        }

        try {
            $zip = new \ZipArchive();
            $openResult = $zip->open($tmpFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            if ($openResult !== true) {
                throw new InvalidWorkspaceArchiveException('ZIP-Archiv konnte nicht erstellt werden.');
            }

            if (!$zip->addFromString(self::MANIFEST_ENTRY, $manifestJson) || !$zip->addFromString(self::WORKSPACE_ENTRY, $workspaceJson)) {
                $zip->close();
                throw new InvalidWorkspaceArchiveException('Archiv-Eintraege konnten nicht geschrieben werden.');
            }

            if (!$zip->close()) {
                throw new InvalidWorkspaceArchiveException('ZIP-Archiv konnte nicht abgeschlossen werden.');
            }

            $binary = file_get_contents($tmpFile);
            if ($binary === false || $binary === '') {
                throw new InvalidWorkspaceArchiveException('Erstelltes ZIP-Archiv konnte nicht gelesen werden.');
            }

            return $binary;
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    public function decode(
        string $zipBinary,
        ?FacilityId $expectedFacilityId = null,
        ?FacilityId $rebindFacilityId = null,
    ): WorkspaceSnapshot {
        if ($zipBinary === '') {
            throw new InvalidWorkspaceArchiveException('Die hochgeladene Arbeitsdatei ist leer.');
        }

        if (strlen($zipBinary) > self::MAX_ARCHIVE_BYTES) {
            throw new InvalidWorkspaceArchiveException('Die Arbeitsdatei ueberschreitet die maximal erlaubte Dateigroesse.');
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'dpz_zip_');
        if ($tmpFile === false) {
            throw new InvalidWorkspaceArchiveException('Temporaere Datei fuer ZIP-Import konnte nicht erstellt werden.');
        }

        try {
            if (file_put_contents($tmpFile, $zipBinary) === false) {
                throw new InvalidWorkspaceArchiveException('Temporaere ZIP-Datei konnte nicht geschrieben werden.');
            }

            $zip = new \ZipArchive();
            $openResult = $zip->open($tmpFile, \ZipArchive::RDONLY);
            if ($openResult !== true) {
                throw new InvalidWorkspaceArchiveException('Die Datei ist kein gueltiges ZIP-Archiv.');
            }

            try {
                $this->validateArchiveEntries($zip);

                $manifestBytes = $this->readEntryCapped($zip, self::MANIFEST_ENTRY, self::MAX_UNCOMPRESSED_BYTES);
                $workspaceBytes = $this->readEntryCapped($zip, self::WORKSPACE_ENTRY, self::MAX_UNCOMPRESSED_BYTES);

                if (strlen($manifestBytes) + strlen($workspaceBytes) > self::MAX_UNCOMPRESSED_BYTES) {
                    throw new InvalidWorkspaceArchiveException('Entpackter Archivinhalt ueberschreitet das Sicherheitslimit.');
                }
            } finally {
                $zip->close();
            }
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }

        $manifest = $this->decodeJsonObject($manifestBytes, self::MANIFEST_ENTRY);
        $this->validateManifest($manifest, $workspaceBytes);

        $workspaceData = $this->decodeJsonObject($workspaceBytes, self::WORKSPACE_ENTRY);
        $snapshot = $this->serializer->fromArray($workspaceData);

        if ($snapshot->schemaVersion !== self::SUPPORTED_SCHEMA_VERSION) {
            throw new InvalidWorkspaceArchiveException(sprintf('Schema-Version "%s" wird nicht unterstuetzt.', $snapshot->schemaVersion));
        }

        $manifestFacilityId = FacilityId::fromString((string) $manifest['facility_id']);
        if (!$snapshot->facilityId->equals($manifestFacilityId)) {
            throw new InvalidWorkspaceArchiveException('Einrichtungs-ID in manifest.json und workspace.json stimmen nicht ueberein.');
        }

        if ($snapshot->planningYear !== $manifest['planning_year']) {
            throw new InvalidWorkspaceArchiveException('Planungsjahr in manifest.json und workspace.json stimmen nicht ueberein.');
        }

        if ($expectedFacilityId !== null && !$snapshot->facilityId->equals($expectedFacilityId)) {
            throw new InvalidWorkspaceArchiveException('Die Arbeitsdatei gehoert zu einer anderen Einrichtung.');
        }

        if ($rebindFacilityId !== null && !$snapshot->facilityId->equals($rebindFacilityId)) {
            return $this->rebindSnapshotFacility($snapshot, $rebindFacilityId);
        }

        return $snapshot;
    }

    private function validateArchiveEntries(\ZipArchive $zip): void
    {
        if ($zip->numFiles < 2) {
            throw new InvalidWorkspaceArchiveException('Das ZIP-Archiv ist unvollstaendig (manifest.json und workspace.json erforderlich).');
        }

        $allowed = [
            self::MANIFEST_ENTRY => false,
            self::WORKSPACE_ENTRY => false,
        ];
        $declaredTotalBytes = 0;

        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $stat = $zip->statIndex($index);
            if ($stat === false) {
                throw new InvalidWorkspaceArchiveException('ZIP-Archiv enthaelt einen nicht lesbaren Eintrag.');
            }

            $name = $stat['name'];
            if (
                str_contains($name, '..')
                || str_contains($name, '/')
                || str_contains($name, '\\')
                || str_contains($name, "\0")
            ) {
                throw new InvalidWorkspaceArchiveException(sprintf('Unsicherer Archivpfad "%s" abgelehnt.', $name));
            }

            if (!array_key_exists($name, $allowed)) {
                throw new InvalidWorkspaceArchiveException(sprintf('Unerwarteter Archiveintrag "%s" gefunden.', $name));
            }

            if ($allowed[$name]) {
                throw new InvalidWorkspaceArchiveException(sprintf('Doppelter Archiveintrag "%s" gefunden.', $name));
            }

            $declaredSize = $stat['size'];
            if ($declaredSize < 0) {
                throw new InvalidWorkspaceArchiveException('Ungueltige Dateigroesse im ZIP-Archiv.');
            }

            $declaredTotalBytes += $declaredSize;
            if ($declaredTotalBytes > self::MAX_UNCOMPRESSED_BYTES) {
                throw new InvalidWorkspaceArchiveException('Entpackter Archivinhalt ueberschreitet das Sicherheitslimit von 10 MB.');
            }

            $allowed[$name] = true;
        }

        if (!$allowed[self::MANIFEST_ENTRY] || !$allowed[self::WORKSPACE_ENTRY]) {
            throw new InvalidWorkspaceArchiveException('Im ZIP-Archiv fehlt manifest.json oder workspace.json.');
        }
    }

    private function readEntryCapped(\ZipArchive $zip, string $entryName, int $maxBytes): string
    {
        $stream = $zip->getStream($entryName);
        if ($stream === false) {
            throw new InvalidWorkspaceArchiveException(sprintf('Archiveintrag "%s" konnte nicht geoeffnet werden.', $entryName));
        }

        try {
            $contents = stream_get_contents($stream, $maxBytes + 1);
            if ($contents === false) {
                throw new InvalidWorkspaceArchiveException(sprintf('Archiveintrag "%s" konnte nicht gelesen werden.', $entryName));
            }

            if (strlen($contents) > $maxBytes) {
                throw new InvalidWorkspaceArchiveException(sprintf('Archiveintrag "%s" ueberschreitet das Groessenlimit.', $entryName));
            }

            return $contents;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(string $jsonBytes, string $entryName): array
    {
        try {
            $decoded = json_decode($jsonBytes, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidWorkspaceArchiveException(sprintf('Datei "%s" enthaelt kein gueltiges JSON.', $entryName), 0, $exception);
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidWorkspaceArchiveException(sprintf('Datei "%s" muss ein JSON-Objekt enthalten.', $entryName));
        }

        $result = [];
        foreach ($decoded as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function validateManifest(array $manifest, string $workspaceBytes): void
    {
        if (!isset($manifest['schema_version']) || !is_string($manifest['schema_version'])) {
            throw new InvalidWorkspaceArchiveException('manifest.json enthaelt keine gueltige schema_version.');
        }

        if ($manifest['schema_version'] !== self::SUPPORTED_SCHEMA_VERSION) {
            throw new InvalidWorkspaceArchiveException(sprintf('Schema-Version "%s" wird nicht unterstuetzt (erwartet: "%s").', $manifest['schema_version'], self::SUPPORTED_SCHEMA_VERSION));
        }

        if (!isset($manifest['facility_id']) || !is_string($manifest['facility_id'])) {
            throw new InvalidWorkspaceArchiveException('manifest.json enthaelt keine gueltige facility_id.');
        }

        try {
            FacilityId::fromString($manifest['facility_id']);
        } catch (\InvalidArgumentException $exception) {
            throw new InvalidWorkspaceArchiveException('manifest.json enthaelt eine ungueltige facility_id.', 0, $exception);
        }

        if (!isset($manifest['planning_year']) || !is_int($manifest['planning_year'])) {
            throw new InvalidWorkspaceArchiveException('manifest.json enthaelt kein gueltiges planning_year.');
        }

        if (!isset($manifest['exported_at']) || !is_string($manifest['exported_at']) || trim($manifest['exported_at']) === '') {
            throw new InvalidWorkspaceArchiveException('manifest.json enthaelt keinen gueltigen Zeitstempel exported_at.');
        }

        if (!isset($manifest['checksum_sha256']) || !is_string($manifest['checksum_sha256']) || preg_match('/^[0-9a-f]{64}$/i', $manifest['checksum_sha256']) !== 1) {
            throw new InvalidWorkspaceArchiveException('manifest.json enthaelt keine gueltige SHA-256-Pruefsumme.');
        }

        $actualChecksum = hash('sha256', $workspaceBytes);
        if (!hash_equals(strtolower($manifest['checksum_sha256']), $actualChecksum)) {
            throw new InvalidWorkspaceArchiveException('Pruefsumme der workspace.json stimmt nicht mit manifest.json ueberein.');
        }
    }

    private function rebindSnapshotFacility(WorkspaceSnapshot $snapshot, FacilityId $targetFacilityId): WorkspaceSnapshot
    {
        $reboundAreas = array_map(
            static fn (FacilityAreaSummary $area): FacilityAreaSummary => new FacilityAreaSummary(
                id: $area->id,
                facilityId: $targetFacilityId,
                name: $area->name,
                sortOrder: $area->sortOrder,
            ),
            $snapshot->areas,
        );

        $targetFacilityIdString = $targetFacilityId->toString();
        $reboundCredits = array_map(
            static fn (OvertimeCreditRecord $credit): OvertimeCreditRecord => $credit->withFacilityId($targetFacilityIdString),
            $snapshot->overtimeCredits,
        );

        $reboundAdditionalYears = [];
        foreach ($snapshot->additionalYears as $year => $bucket) {
            $reboundAdditionalYears[$year] = new WorkspaceYearData(
                planningYear: $bucket->planningYear,
                staffMembers: $bucket->staffMembers,
                weeks: $bucket->weeks,
                automationConfig: $bucket->automationConfig,
                overtimeCredits: array_map(
                    static fn (OvertimeCreditRecord $credit): OvertimeCreditRecord => $credit->withFacilityId($targetFacilityIdString),
                    $bucket->overtimeCredits,
                ),
            );
        }

        return new WorkspaceSnapshot(
            facilityId: $targetFacilityId,
            planningYear: $snapshot->planningYear,
            facilityName: $snapshot->facilityName,
            facilityType: $snapshot->facilityType,
            breakCalculationSetting: $snapshot->breakCalculationSetting,
            areas: $reboundAreas,
            staffMembers: $snapshot->staffMembers,
            weeks: $snapshot->weeks,
            schemaVersion: $snapshot->schemaVersion,
            automationConfig: $snapshot->automationConfig,
            customQualifications: $snapshot->customQualifications,
            customKitaRoles: $snapshot->customKitaRoles,
            additionalYears: $reboundAdditionalYears,
            overtimeCredits: $reboundCredits,
        );
    }
}
