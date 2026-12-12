<?php

declare(strict_types=1);

class MyBattery extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();

        // Eigene HTML-/Kachelansicht (module.html) für die Instanz aktivieren
        $this->SetVisualizationType(1);

        // Standard-Eigenschaften
        $this->RegisterPropertyBoolean('Active', true);
        $this->RegisterPropertyBoolean('AutoDetectChange', true);
        $this->RegisterPropertyBoolean('EnableVisuNotification', true);
        $this->RegisterPropertyInteger('VisuInstanceID', 0);
        $this->RegisterPropertyInteger('UpdateInterval', 300);
        $this->RegisterPropertyInteger('LowThresholdPercent', 20);
        $this->RegisterPropertyFloat('LowThresholdVolt', 2.5);
        $this->RegisterPropertyString('Batteries', '[]');

        // Dauerhafter Speicher für Wechselzeitpunkte, Historie & letzte Messwerte
        $this->RegisterAttributeString('BatteryStats', '{}');

        // Timer für zyklische Aktualisierung registrieren
        $this->RegisterTimer('UpdateTimer', 0, 'BAT_EvaluateAll($_IPS[\'TARGET\']);');

        // Übersichtsvariablen der Instanz
        $this->RegisterVariableInteger('WeakCount', 'Anzahl schwacher Batterien', '', 1);
        $this->RegisterVariableString('WeakList', 'Schwache Batterien (Übersicht)', '', 2);
        $this->RegisterVariableString('StatsTable', 'Batterie-Lebensdauer (Statistik)', '~HTMLBox', 3);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                if ($message === VM_UPDATE) {
                    $this->UnregisterMessage((int) $senderID, VM_UPDATE);
                }
            }
        }

        // Falls aus früherer Version vorhanden, alte Variablen entfernen
        foreach (['LowestLevel', 'TileOverview'] as $legacyIdent) {
            if ($this->HasIdent($legacyIdent)) {
                $this->UnregisterVariable($legacyIdent);
            }
        }

        $active = $this->ReadPropertyBoolean('Active');
        $interval = max(0, $this->ReadPropertyInteger('UpdateInterval'));

        if (!$active) {
            $this->SetTimerInterval('UpdateTimer', 0);
            $this->SetStatus(201);
            return;
        }

        $this->SetStatus(102);
        $this->SetTimerInterval('UpdateTimer', $interval * 1000);

        $batteries = $this->GetBatteriesConfig();
        $stats = $this->GetStats();
        $statsChanged = false;
        $activeKeys = [];

        foreach ($batteries as $index => $entry) {
            $name = trim((string) ($entry['Name'] ?? ''));
            $levelVarID = (int) ($entry['LevelVarID'] ?? 0);
            $stateVarID = (int) ($entry['StateVarID'] ?? 0);

            if ($levelVarID <= 0 && $stateVarID <= 0) {
                continue;
            }

            if ($name === '') {
                $refID = $levelVarID > 0 ? $levelVarID : $stateVarID;
                $name = IPS_ObjectExists($refID) ? IPS_GetName($refID) : 'Batterie #' . ($index + 1);
            }

            $key = $this->BuildEntryKey($levelVarID, $stateVarID);
            $activeKeys[$key] = true;

            if (!isset($stats[$key])) {
                $stats[$key] = [
                    'lastChange'   => time(),
                    'history'      => [],
                    'lastValue'    => null,
                    'lastWeak'     => false,
                    'notifiedWeak' => false
                ];
                $statsChanged = true;
            }

            $identWeak = 'BatWeak_' . $key;
            $varName = $name . ' (Schwach)';
            $this->RegisterVariableBoolean($identWeak, $varName, '~Alert', 100 + $index);
            $this->UpdateVarName($identWeak, $varName);

            if ($levelVarID > 0 && IPS_ObjectExists($levelVarID)) {
                $this->RegisterMessage($levelVarID, VM_UPDATE);
            }
            if ($stateVarID > 0 && IPS_ObjectExists($stateVarID)) {
                $this->RegisterMessage($stateVarID, VM_UPDATE);
            }
        }

        if ($statsChanged) {
            $this->SaveStats($stats);
        }

        // Verwaiste sowie nicht mehr benötigte Detail-/Wechsel-Variablen entfernen
        $prefixes = ['BatWeak_', 'BatReset_', 'BatDate_', 'BatDays_', 'BatAvg_'];
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $childID) {
            $obj = IPS_GetObject($childID);
            if ($obj['ObjectType'] !== 2 /* Variable */) {
                continue;
            }
            foreach ($prefixes as $prefix) {
                if (strpos($obj['ObjectIdent'], $prefix) === 0) {
                    $existingKey = substr($obj['ObjectIdent'], strlen($prefix));
                    if ($prefix !== 'BatWeak_' || !isset($activeKeys[$existingKey])) {
                        $this->UnregisterVariable($obj['ObjectIdent']);
                    }
                    break;
                }
            }
        }

        $this->EvaluateAll();
    }

    public function UpdateStatus(): void
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            $this->SetStatus(201);
            return;
        }

        $this->SetStatus(102);
        $this->EvaluateAll();
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === VM_UPDATE && $this->ReadPropertyBoolean('Active')) {
            $this->EvaluateAll();
        }
    }

    public function GetVisualizationTile(): string
    {
        $modulePath = __DIR__ . '/module.html';
        if (!is_readable($modulePath)) {
            return '';
        }

        $module = file_get_contents($modulePath);
        if ($module === false) {
            return '';
        }

        $payload = json_encode($this->BuildVisualizationPayload());
        $safeJsString = json_encode(
            $payload !== false ? $payload : '{"thresholdPercent":20,"weakCount":0,"weakList":"Keine schwachen Batterien","statsHtml":"","batteries":[]}',
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
        );

        $initialHandling = '<script>
    document.addEventListener("DOMContentLoaded", function () {
        if (typeof handleMessage === "function") {
            handleMessage(' . $safeJsString . ');
        } else if (typeof renderBatteries === "function") {
            renderBatteries(' . $safeJsString . ');
        }
    });
    </script>';

        return $module . $initialHandling;
    }

    public function EvaluateAll(): void
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }

        $autoDetect = $this->ReadPropertyBoolean('AutoDetectChange');
        $enableVisuNotif = $this->ReadPropertyBoolean('EnableVisuNotification');
        $visuInstanceID = $this->ReadPropertyInteger('VisuInstanceID');
        $thresholdPercent = $this->ReadPropertyInteger('LowThresholdPercent');
        $thresholdVolt = $this->ReadPropertyFloat('LowThresholdVolt');
        $batteries = $this->GetBatteriesConfig();
        $stats = $this->GetStats();
        $statsChanged = false;
        $now = time();

        $weakCount = 0;
        $weakNames = [];

        foreach ($batteries as $index => $entry) {
            $name = trim((string) ($entry['Name'] ?? ''));
            $batteryType = trim((string) ($entry['BatteryType'] ?? ''));
            $levelVarID = (int) ($entry['LevelVarID'] ?? 0);
            $levelUnit = (string) ($entry['LevelUnit'] ?? 'percent');
            $stateVarID = (int) ($entry['StateVarID'] ?? 0);
            $invertBool = (bool) ($entry['InvertBool'] ?? false);

            if ($levelVarID <= 0 && $stateVarID <= 0) {
                continue;
            }

            if ($name === '') {
                $refID = $levelVarID > 0 ? $levelVarID : $stateVarID;
                $name = IPS_ObjectExists($refID) ? IPS_GetName($refID) : 'Batterie #' . ($index + 1);
            }

            $key = $this->BuildEntryKey($levelVarID, $stateVarID);
            if (!isset($stats[$key])) {
                $stats[$key] = [
                    'lastChange'   => $now,
                    'history'      => [],
                    'lastValue'    => null,
                    'lastWeak'     => false,
                    'notifiedWeak' => false
                ];
                $statsChanged = true;
            }

            $entryStats = &$stats[$key];
            $lastChange = (int) ($entryStats['lastChange'] ?? $now);
            $prevValue = isset($entryStats['lastValue']) && $entryStats['lastValue'] !== null
                ? (float) $entryStats['lastValue']
                : null;
            $prevWeak = (bool) ($entryStats['lastWeak'] ?? false);
            $notifiedWeak = (bool) ($entryStats['notifiedWeak'] ?? false);

            $isWeak = false;
            $details = [];
            $currentNormalizedValue = null;

            // 1. Batterieladewert (Integer: wahlweise 0-100 % oder Volt) prüfen
            if ($levelVarID > 0 && IPS_ObjectExists($levelVarID)) {
                $rawValue = (float) GetValue($levelVarID);

                if ($levelUnit === 'volt') {
                    $volt = $rawValue > 100.0 ? $rawValue / 1000.0 : $rawValue;
                    $currentNormalizedValue = round($volt, 2);

                    if ($volt <= $thresholdVolt) {
                        $isWeak = true;
                        $details[] = $currentNormalizedValue . ' V';
                    }
                } else {
                    $percent = max(0.0, min(100.0, $rawValue));
                    $currentNormalizedValue = round($percent, 1);
                    $percentDisplay = (int) round($percent);

                    if ($percent <= $thresholdPercent) {
                        $isWeak = true;
                        $details[] = $percentDisplay . '%';
                    }
                }
            }

            // 2. Batteriezustand (Boolean gut/schwach) prüfen
            if ($stateVarID > 0 && IPS_ObjectExists($stateVarID)) {
                $rawBool = (bool) GetValue($stateVarID);
                $isWeakBool = $invertBool ? !$rawBool : $rawBool;

                if ($isWeakBool) {
                    $isWeak = true;
                    $details[] = 'schwach';
                }
            }

            // 3. Automatische Wechselerkennung prüfen (mind. 1 Tag seit letztem Wechsel)
            $daysSinceLastChange = (int) floor(($now - $lastChange) / 86400);
            if ($autoDetect && $daysSinceLastChange >= 1) {
                $detectedChange = false;

                if ($levelUnit === 'volt' && $currentNormalizedValue !== null && $prevValue !== null) {
                    if ($prevValue <= $thresholdVolt && ($currentNormalizedValue - $prevValue) >= 0.40) {
                        $detectedChange = true;
                    }
                } elseif ($levelUnit !== 'volt' && $currentNormalizedValue !== null && $prevValue !== null) {
                    if (($prevValue <= $thresholdPercent || $prevWeak) && $currentNormalizedValue >= 90.0 && ($currentNormalizedValue - $prevValue) >= 30.0) {
                        $detectedChange = true;
                    }
                }

                if (!$detectedChange && $prevWeak && !$isWeak) {
                    $detectedChange = true;
                }

                if ($detectedChange) {
                    $this->RecordBatteryChange($entryStats, $now);
                    $lastChange = (int) $entryStats['lastChange'];
                    $entryStats['notifiedWeak'] = false;
                    $notifiedWeak = false;
                    $statsChanged = true;
                }
            }

            // 4. Bildschirm-Benachrichtigung bei neuer schwacher Batterie auslösen
            if ($isWeak && !$notifiedWeak) {
                $typePart = $batteryType !== '' ? ' (' . $batteryType . ')' : '';
                $messageText = 'Batterie ' . $name . $typePart . ' muss ausgetauscht werden.';
                if ($enableVisuNotif && $visuInstanceID > 0 && IPS_ObjectExists($visuInstanceID)) {
                    $this->SendVisuNotification($visuInstanceID, 'Batteriewarnung', $messageText);
                    $entryStats['notifiedWeak'] = true;
                    $statsChanged = true;
                } else {
                    $this->SendDebug('VisuNotificationSkipped', 'Benachrichtigung deaktiviert oder VisuInstanceID ungültig: ' . $visuInstanceID, 0);
                }
            } elseif (!$isWeak && $notifiedWeak) {
                $entryStats['notifiedWeak'] = false;
                $statsChanged = true;
            }

            // Aktuellen Messwert & Schwach-Status für nächste Auswertung merken
            if ($currentNormalizedValue !== null && $prevValue !== $currentNormalizedValue) {
                $entryStats['lastValue'] = $currentNormalizedValue;
                $statsChanged = true;
            }
            if ($prevWeak !== $isWeak) {
                $entryStats['lastWeak'] = $isWeak;
                $statsChanged = true;
            }

            // Schwach-Variable über $this->SetValue aktualisieren
            $identWeak = 'BatWeak_' . $key;
            if ($this->HasIdent($identWeak)) {
                $this->SetValue($identWeak, $isWeak);
            }

            if ($isWeak) {
                $weakCount++;
                $typeSuffix = $batteryType !== '' ? ' [' . $batteryType . ']' : '';
                $weakNames[] = count($details) > 0
                    ? $name . $typeSuffix . ' (' . implode(', ', $details) . ')'
                    : $name . $typeSuffix;
            }
            unset($entryStats);
        }

        if ($statsChanged) {
            $this->SaveStats($stats);
        }

        $html = $this->BuildStatsHtml($stats, $now);

        $this->SetValue('WeakCount', $weakCount);
        $this->SetValue(
            'WeakList',
            count($weakNames) > 0 ? implode(', ', $weakNames) : 'Keine schwachen Batterien'
        );
        $this->SetValue('StatsTable', $html);

        // Daten an module.html senden
        $this->UpdateVisualizationValue((string) json_encode($this->BuildVisualizationPayload($html)));
    }

    private function BuildVisualizationPayload(?string $statsHtml = null): array
    {
        $weakCount = (int) $this->GetValue('WeakCount');
        $weakList = (string) $this->GetValue('WeakList');
        $statsVarID = $this->HasIdent('StatsTable') ? $this->GetIDForIdent('StatsTable') : 0;

        if ($statsHtml === null) {
            $statsHtml = $this->BuildStatsHtml($this->GetStats(), time());
        }

        return [
            'thresholdPercent' => $this->ReadPropertyInteger('LowThresholdPercent'),
            'weakCount'        => $weakCount,
            'weakList'         => $weakList,
            'statsVarID'       => $statsVarID,
            'statsHtml'        => $statsHtml,
            'batteries'        => $this->BuildTileBatteriesPayload()
        ];
    }

    private function BuildTileBatteriesPayload(): array
    {
        $thresholdPercent = $this->ReadPropertyInteger('LowThresholdPercent');
        $thresholdVolt = $this->ReadPropertyFloat('LowThresholdVolt');
        $batteries = $this->GetBatteriesConfig();
        $tileBatteries = [];

        foreach ($batteries as $index => $entry) {
            $name = trim((string) ($entry['Name'] ?? ''));
            $batteryType = trim((string) ($entry['BatteryType'] ?? ''));
            $levelVarID = (int) ($entry['LevelVarID'] ?? 0);
            $levelUnit = (string) ($entry['LevelUnit'] ?? 'percent');
            $stateVarID = (int) ($entry['StateVarID'] ?? 0);
            $invertBool = (bool) ($entry['InvertBool'] ?? false);

            if ($levelVarID <= 0 && $stateVarID <= 0) {
                continue;
            }

            if ($name === '') {
                $refID = $levelVarID > 0 ? $levelVarID : $stateVarID;
                $name = IPS_ObjectExists($refID) ? IPS_GetName($refID) : 'Batterie #' . ($index + 1);
            }

            $isWeak = false;
            $percentDisplay = null;
            $fallbackValueText = null;

            if ($levelVarID > 0 && IPS_ObjectExists($levelVarID)) {
                $rawValue = (float) GetValue($levelVarID);

                if ($levelUnit === 'volt') {
                    $volt = $rawValue > 100.0 ? $rawValue / 1000.0 : $rawValue;
                    $fallbackValueText = number_format(round($volt, 2), 2, ',', '.') . ' V';
                    if ($volt <= $thresholdVolt) {
                        $isWeak = true;
                    }
                } else {
                    $percent = max(0.0, min(100.0, $rawValue));
                    $percentDisplay = (int) round($percent);
                    if ($percent <= $thresholdPercent) {
                        $isWeak = true;
                    }
                }
            }

            if ($stateVarID > 0 && IPS_ObjectExists($stateVarID)) {
                $rawBool = (bool) GetValue($stateVarID);
                $isWeakBool = $invertBool ? !$rawBool : $rawBool;
                if ($isWeakBool) {
                    $isWeak = true;
                }
                if ($fallbackValueText === null) {
                    $fallbackValueText = $isWeakBool ? 'Schwach' : 'OK';
                }
            }

            $tileBatteries[] = [
                'name'         => $name,
                'type'         => $batteryType,
                'percent'      => $percentDisplay,
                'fallbackText' => $fallbackValueText ?? '—',
                'isWeak'       => $isWeak
            ];
        }

        return $tileBatteries;
    }

    private function BuildStatsHtml(array $stats, int $now): string
    {
        $thresholdPercent = $this->ReadPropertyInteger('LowThresholdPercent');
        $thresholdVolt = $this->ReadPropertyFloat('LowThresholdVolt');
        $batteries = $this->GetBatteriesConfig();
        $tableRows = '';
        $typeSummary = [];

        foreach ($batteries as $index => $entry) {
            $name = trim((string) ($entry['Name'] ?? ''));
            $batteryType = trim((string) ($entry['BatteryType'] ?? ''));
            $levelVarID = (int) ($entry['LevelVarID'] ?? 0);
            $levelUnit = (string) ($entry['LevelUnit'] ?? 'percent');
            $stateVarID = (int) ($entry['StateVarID'] ?? 0);
            $invertBool = (bool) ($entry['InvertBool'] ?? false);

            if ($levelVarID <= 0 && $stateVarID <= 0) {
                continue;
            }

            if ($name === '') {
                $refID = $levelVarID > 0 ? $levelVarID : $stateVarID;
                $name = IPS_ObjectExists($refID) ? IPS_GetName($refID) : 'Batterie #' . ($index + 1);
            }

            $key = $this->BuildEntryKey($levelVarID, $stateVarID);
            $entryStats = $stats[$key] ?? [];
            $lastChange = (int) ($entryStats['lastChange'] ?? $now);

            $isWeak = false;
            if ($levelVarID > 0 && IPS_ObjectExists($levelVarID)) {
                $rawValue = (float) GetValue($levelVarID);
                if ($levelUnit === 'volt') {
                    $volt = $rawValue > 100.0 ? $rawValue / 1000.0 : $rawValue;
                    if ($volt <= $thresholdVolt) {
                        $isWeak = true;
                    }
                } else {
                    $percent = max(0.0, min(100.0, $rawValue));
                    if ($percent <= $thresholdPercent) {
                        $isWeak = true;
                    }
                }
            }
            if ($stateVarID > 0 && IPS_ObjectExists($stateVarID)) {
                $rawBool = (bool) GetValue($stateVarID);
                if ($invertBool ? !$rawBool : $rawBool) {
                    $isWeak = true;
                }
            }

            $history = is_array($entryStats['history'] ?? null) ? $entryStats['history'] : [];
            $currentDays = max(0, (int) floor(($now - $lastChange) / 86400));
            $avgDays = count($history) > 0 ? (int) round(array_sum($history) / count($history)) : $currentDays;
            $lastDaysText = count($history) > 0 ? end($history) . ' Tage' : '—';

            $displayType = $batteryType !== '' ? $batteryType : 'Ohne Typ';
            $normType = strtoupper(preg_replace('/\s+/', '', $displayType) ?? $displayType);
            if (!isset($typeSummary[$normType])) {
                $typeSummary[$normType] = [
                    'label'       => $displayType,
                    'deviceCount' => 0,
                    'currentDays' => [],
                    'historyDays' => []
                ];
            }
            $typeSummary[$normType]['deviceCount']++;
            $typeSummary[$normType]['currentDays'][] = $currentDays;
            foreach ($history as $hDays) {
                $typeSummary[$normType]['historyDays'][] = (int) $hDays;
            }

            $statusBadge = $isWeak
                ? '<span style="color:#ff5252;font-weight:bold;">Schwach</span>'
                : '<span style="color:#4caf50;">OK</span>';

            $tableRows .= sprintf(
                '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%d Tage</td><td>%s</td><td>%d Tage (%dx)</td></tr>',
                htmlspecialchars($name, ENT_QUOTES, 'UTF-8'),
                htmlspecialchars($displayType, ENT_QUOTES, 'UTF-8'),
                $statusBadge,
                date('d.m.Y', $lastChange),
                $currentDays,
                $lastDaysText,
                $avgDays,
                count($history)
            );
        }

        $typeRows = '';
        foreach ($typeSummary as $tData) {
            $avgCurrent = count($tData['currentDays']) > 0
                ? (int) round(array_sum($tData['currentDays']) / count($tData['currentDays'])) . ' Tage'
                : '—';

            if (count($tData['historyDays']) > 0) {
                $avgHist = (int) round(array_sum($tData['historyDays']) / count($tData['historyDays']))
                    . ' Tage (' . count($tData['historyDays']) . 'x)';
            } else {
                $avgHist = 'Noch keine Wechsel';
            }

            $typeRows .= sprintf(
                '<tr><td>%s</td><td>%d</td><td>%s</td><td>%s</td></tr>',
                htmlspecialchars($tData['label'], ENT_QUOTES, 'UTF-8'),
                $tData['deviceCount'],
                $avgHist,
                $avgCurrent
            );
        }

        return '<table style="width:100%;border-collapse:collapse;text-align:left;">'
             . '<thead><tr style="border-bottom:1px solid #666;">'
             . '<th>Gerät</th><th>Typ</th><th>Status</th><th>Eingebaut am</th><th>Aktuell</th><th>Letzte</th><th>Ø Lebensdauer</th>'
             . '</tr></thead><tbody>'
             . ($tableRows !== '' ? $tableRows : '<tr><td colspan="7">Keine Batterien konfiguriert</td></tr>')
             . '</tbody></table>'
             . '<h4 style="margin:14px 0 6px 0;">Auswertung nach Batterietyp</h4>'
             . '<table style="width:100%;border-collapse:collapse;text-align:left;">'
             . '<thead><tr style="border-bottom:1px solid #666;">'
             . '<th>Batterietyp</th><th>Geräte</th><th>Ø Lebensdauer (Wechsel)</th><th>Ø Aktuelle Laufzeit</th>'
             . '</tr></thead><tbody>'
             . ($typeRows !== '' ? $typeRows : '<tr><td colspan="4">Keine Typen erfasst</td></tr>')
             . '</tbody></table>';
    }

    public function SendVisuNotification(int $visuInstanceID, string $title, string $message): void
    {
        if ($visuInstanceID <= 0 || !IPS_ObjectExists($visuInstanceID)) {
            $this->SendDebug('VisuNotificationError', 'Ungültige VisuInstanceID: ' . $visuInstanceID, 0);
            return;
        }

        if (!function_exists('VISU_PostNotification')) {
            $this->SendDebug('VisuNotificationError', 'Funktion VISU_PostNotification existiert nicht', 0);
            return;
        }

        try {
            VISU_PostNotification($visuInstanceID, $title, $message, '', 0);
            $this->SendDebug('VisuNotificationSent', 'VisuID=' . $visuInstanceID . ' | ' . $title . ': ' . $message, 0);
        } catch (\Throwable $e) {
            $this->SendDebug('VisuNotificationError', $e->getMessage(), 0);
        }
    }

    private function RecordBatteryChange(array &$entryStats, int $now): void
    {
        $lastChange = (int) ($entryStats['lastChange'] ?? $now);
        $daysUsed = (int) floor(($now - $lastChange) / 86400);

        if (!isset($entryStats['history']) || !is_array($entryStats['history'])) {
            $entryStats['history'] = [];
        }

        if ($daysUsed >= 1) {
            $entryStats['history'][] = $daysUsed;
        }

        $entryStats['lastChange'] = $now;
    }

    private function HasIdent(string $ident): bool
    {
        if ($ident === '') {
            return false;
        }
        return @IPS_GetObjectIDByIdent($ident, $this->InstanceID) > 0;
    }

    private function UpdateVarName(string $ident, string $newName): void
    {
        if (!$this->HasIdent($ident)) {
            return;
        }
        $varID = $this->GetIDForIdent($ident);
        if ($varID > 0 && IPS_ObjectExists($varID) && IPS_GetName($varID) !== $newName) {
            IPS_SetName($varID, $newName);
        }
    }

    private function GetStats(): array
    {
        $raw = $this->ReadAttributeString('BatteryStats');
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function SaveStats(array $stats): void
    {
        $json = json_encode($stats, JSON_UNESCAPED_UNICODE);
        if ($json !== false) {
            $this->WriteAttributeString('BatteryStats', $json);
        }
    }

    private function GetBatteriesConfig(): array
    {
        $raw = $this->ReadPropertyString('Batteries');
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function BuildEntryKey(int $levelVarID, int $stateVarID): string
    {
        return $levelVarID . '_' . $stateVarID;
    }

    public function ResetWeakNotifications(): void
    {
        $stats = $this->GetStats();
        $changed = false;

        foreach ($stats as $key => &$entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (!empty($entry['notifiedWeak'])) {
                $entry['notifiedWeak'] = false;
                $changed = true;
            }
        }
        unset($entry);

        if ($changed) {
            $this->SaveStats($stats);
        }

        $this->EvaluateAll();
    }
}