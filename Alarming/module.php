<?php

declare(strict_types=1);

class Alarming extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();

        // Eigene HTML-Kachel aktivieren (1 = HTML)
        $this->SetVisualizationType(1);

        // Eigenschaften registrieren
        $this->RegisterPropertyString('Sensors', '[]');
        $this->RegisterPropertyBoolean('ModActive', false);

        // Benachrichtigungskanäle (Kachelansicht, Handy / WebFront, Telegram)
        $this->RegisterPropertyBoolean('Tablet', true);
        $this->RegisterPropertyInteger('VisID', 0);
        $this->RegisterPropertyInteger('TabletID', 0);

        // New property: indicates whether mobile notifications are active
        $this->RegisterPropertyBoolean('Mobile', false);
        $this->RegisterPropertyInteger('MobileID', 0);

        $this->RegisterPropertyBoolean('Telegram', false);
        $this->RegisterPropertyInteger('TelegramModulID', 0);
        $this->RegisterPropertyInteger('SenderID', 0);

        // Attribute für ausgelöste Sensoren (varID => true)
        $this->RegisterAttributeString('TriggerList', '{}');

        // Statusvariable für aktuelle Alarmmeldungen
        $this->RegisterVariableString('Alarm', 'Alarm', '', 10);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $oldSensorIDs = $this->getRegisteredSensorIDs();
        $sensorConfig = $this->parseSensorsConfig($this->ReadPropertyString('Sensors'));
        $newSensorIDs = array_keys($sensorConfig);

        foreach (array_diff($newSensorIDs, $oldSensorIDs) as $varID) {
            $this->RegisterMessage($varID, VM_UPDATE);
            $this->SendDebug('Added', (string) $varID, 0);
        }

        foreach (array_diff($oldSensorIDs, $newSensorIDs) as $varID) {
            $this->UnregisterMessage($varID, VM_UPDATE);
            $this->SendDebug('Deleted', (string) $varID, 0);
        }

        // Entfernte Sensoren aus TriggerList bereinigen
        $triggerArray = $this->readTriggerList();
        foreach (array_keys($triggerArray) as $trackedID) {
            if (!in_array((int) $trackedID, $newSensorIDs, true)) {
                unset($triggerArray[$trackedID]);
            }
        }
        $this->writeTriggerList($triggerArray);

        $this->refreshAlarmSummary($sensorConfig, $triggerArray);
        $this->updateVisualization();

        $this->SendDebug('aktMessages', (string) json_encode($this->GetMessageList()), 0);
        $this->SetStatus(102);
    }

    public function Destroy(): void
    {
        parent::Destroy();
    }

    public function GetVisualizationTile(): string
    {
        $templatePath = __DIR__ . '/module.html';
        $html = is_file($templatePath) ? (string) file_get_contents($templatePath) : '<div>module.html fehlt</div>';

        $modActive = $this->ReadPropertyBoolean('ModActive');
        $alarmText = (string) $this->GetValue('Alarm');

        return strtr($html, [
            '{{INSTANCE_ID}}' => (string) $this->InstanceID,
            '{{MOD_ACTIVE}}'  => $modActive ? '1' : '0',
            '{{ALARM_TEXT}}'  => htmlspecialchars($alarmText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        ]);
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message !== VM_UPDATE || !IPS_VariableExists($SenderID)) {
            return;
        }

        $this->SendDebug('VM_UPDATE', 'angesprochen: ' . $SenderID, 0);

        if (!$this->ReadPropertyBoolean('ModActive')) {
            $this->SendDebug('ALARM', 'Modul ist deaktiviert (ModActive = false).', 0);
            return;
        }

        $sensorConfig = $this->parseSensorsConfig($this->ReadPropertyString('Sensors'));
        if (!isset($sensorConfig[$SenderID])) {
            return;
        }

        $triggerArray = $this->readTriggerList();
        $isTriggered = (bool) GetValue($SenderID);

        if ($isTriggered) {
            $alreadyActive = !empty($triggerArray[$SenderID]);
            $triggerArray[$SenderID] = true;

            if (!$alreadyActive) {
                $messageText = $this->buildSensorAlarmMessage($SenderID, $sensorConfig[$SenderID]);
                $this->SendDebug('ALARM', 'Ausgelöst: ' . $messageText, 0);
                $this->dispatchNotifications($SenderID, $messageText, $sensorConfig[$SenderID]);
            }
        } else {
            unset($triggerArray[$SenderID]);
        }

        $this->writeTriggerList($triggerArray);
        $this->refreshAlarmSummary($sensorConfig, $triggerArray);
        $this->updateVisualization();
    }

    private function updateVisualization(): void
    {
        $payload = [
            'modActive' => $this->ReadPropertyBoolean('ModActive'),
            'alarmText' => (string) $this->GetValue('Alarm'),
        ];

        $encoded = json_encode($payload);
        if (is_string($encoded)) {
            $this->UpdateVisualizationValue($encoded);
        }
    }

    /**
     * Baut die Alarmmeldung für einen einzelnen Sensor auf.
     *
     * @param array{ID: int, AlarmText: string} $config
     */
    private function buildSensorAlarmMessage(int $varID, array $config): string
    {
        $customText = trim($config['AlarmText']);
        $sensorLabel = $this->getSensorDisplayName($varID);

        if ($customText !== '') {
            return $customText . ' (' . $sensorLabel . ')';
        }

        return 'Alarm ausgelöst: ' . $sensorLabel;
    }

    /**
     * Aktualisiert die Statusvariable 'Alarm' mit allen aktuell aktiven Sensoren.
     *
     * @param array<int, array{ID: int, AlarmText: string}> $sensorConfig
     * @param array<int|string, mixed> $triggerArray
     */
    private function refreshAlarmSummary(array $sensorConfig, array $triggerArray): void
    {
        $activeMessages = [];
        foreach ($triggerArray as $varID => $active) {
            if (!$active) {
                continue;
            }
            $id = (int) $varID;
            if (!IPS_VariableExists($id)) {
                continue;
            }
            $cfg = $sensorConfig[$id] ?? ['ID' => $id, 'AlarmText' => ''];
            $activeMessages[] = $this->buildSensorAlarmMessage($id, $cfg);
        }

        $this->SetValue('Alarm', implode(' | ', $activeMessages));
    }

    /**
     * Sendet die Alarmmeldung an alle aktivierten Kanäle.
     *
     * @param array{ID: int, AlarmText: string} $config
     */
    private function dispatchNotifications(int $sourceVarID, string $messageText, array $config): void
    {
        $rawTitle = trim($config['AlarmText']) !== '' ? trim($config['AlarmText']) : 'Alarm';
        $title = mb_substr($rawTitle, 0, 32);
        $text = mb_substr($messageText, 0, 256);
        $targetID = IPS_ObjectExists($sourceVarID) ? $sourceVarID : $this->InstanceID;

        // 1. Kachel-Visualisierung
        if ($this->ReadPropertyBoolean('Tablet')) {
            $visID = $this->ReadPropertyInteger('VisID');
            if ($visID <= 0) {
                $visID = $this->ReadPropertyInteger('TabletID');
            }

            if ($visID > 0 && IPS_InstanceExists($visID)) {
                $this->SendDebug('NOTIFY_KACHEL', 'VisID ' . $visID . ' | Titel: ' . $title . ' | Text: ' . $text, 0);
                VISU_PostNotification($visID, $title, $text, 'Alert', $targetID);
            } else {
                $this->SendDebug('NOTIFY_KACHEL', 'Keine gültige Kachel-Visualisierungs-Instanz gewählt.', 0);
            }
        }

        // 2. Handy (Symcon App / WebFront Push)
        if ($this->ReadPropertyBoolean('Mobile')) {
            $mobileID = $this->ReadPropertyInteger('MobileID');
            if ($mobileID > 0 && IPS_InstanceExists($mobileID)) {
                $this->SendDebug('NOTIFY_MOBILE', 'MobileID ' . $mobileID . ': ' . $text, 0);
                if (function_exists('WFC_PushNotification')) {
                    WFC_PushNotification($mobileID, $title, $text, 'alarm', $targetID);
                }
            } else {
                $this->SendDebug('NOTIFY_MOBILE', 'Keine gültige MobileID konfiguriert.', 0);
            }
        }

        // 3. Telegram
        if ($this->ReadPropertyBoolean('Telegram')) {
            $telegramID = $this->ReadPropertyInteger('TelegramModulID');
            $senderID = $this->ReadPropertyInteger('SenderID');
            if ($telegramID > 0 && IPS_InstanceExists($telegramID)) {
                $this->SendDebug('NOTIFY_TELEGRAM', 'TelegramID ' . $telegramID . ': ' . $messageText, 0);
                Telegram_SendText($telegramID, $messageText, $senderID);
            } else {
                $this->SendDebug('NOTIFY_TELEGRAM', 'Keine gültige TelegramModulID konfiguriert.', 0);
            }
        }
    }

    private function getSensorDisplayName(int $varID): string
    {
        $objectInfo = IPS_GetObject($varID);
        $info = trim((string) ($objectInfo['ObjectInfo'] ?? ''));
        if ($info !== '') {
            return $info;
        }

        $location = IPS_GetLocation($varID);
        return $location !== '' ? $location : IPS_GetName($varID);
    }

    /**
     * @return array<int, array{ID: int, AlarmText: string}>
     */
    private function parseSensorsConfig(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }

        $result = [];
        foreach ($decoded as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['ID'] ?? 0);
            if ($id <= 0 || !IPS_VariableExists($id)) {
                continue;
            }
            $alarmText = (string) ($row['AlarmText'] ?? '');
            $result[$id] = [
                'ID' => $id,
                'AlarmText' => $alarmText,
            ];
        }

        return $result;
    }

    /**
     * @return int[]
     */
    private function getRegisteredSensorIDs(): array
    {
        $ids = [];
        foreach ($this->GetMessageList() as $senderID => $messages) {
            if (is_int($senderID) && $senderID > 0 && in_array(VM_UPDATE, $messages, true)) {
                $ids[] = $senderID;
            }
        }
        return $ids;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function readTriggerList(): array
    {
        $decoded = json_decode($this->ReadAttributeString('TriggerList'), true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<int|string, mixed> $triggerArray
     */
    private function writeTriggerList(array $triggerArray): void
    {
        $encoded = json_encode($triggerArray);
        $this->WriteAttributeString('TriggerList', is_string($encoded) ? $encoded : '{}');
    }
}
