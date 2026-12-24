<?php

declare(strict_types=1);

class Alarming extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();

        $this->SetVisualizationType(1);

        $this->RegisterPropertyString('Sensors', '[]');
        $this->RegisterPropertyBoolean('ModActive', false);

        $this->RegisterPropertyBoolean('Tablet', true);
        $this->RegisterPropertyInteger('VisID', 0);
        $this->RegisterPropertyInteger('TabletID', 0);

        $this->RegisterPropertyBoolean('Mobile', false);
        $this->RegisterPropertyInteger('MobileID', 0);

        $this->RegisterPropertyBoolean('Telegram', false);
        $this->RegisterPropertyInteger('TelegramModulID', 0);
        $this->RegisterPropertyInteger('SenderID', 0);

        $this->RegisterAttributeString('TriggerList', '{}');
        $this->RegisterAttributeString('LastInstanceName', '');
        $this->RegisterAttributeBoolean('LastNotifySent', false);

        $this->RegisterVariableString('Alarm', 'Alarm', '', 10);
        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
        $this->WriteAttributeString('LastInstanceName', IPS_GetName($this->InstanceID));

        $oldSensorIDs = $this->getRegisteredSensorIDs();
        $sensorConfig = $this->parseSensorsConfig($this->ReadPropertyString('Sensors'));
        $newSensorIDs = array_keys($sensorConfig);

        foreach (array_diff($newSensorIDs, $oldSensorIDs) as $varID) {
            $this->RegisterMessage($varID, VM_UPDATE);
        }

        foreach (array_diff($oldSensorIDs, $newSensorIDs) as $varID) {
            $this->UnregisterMessage($varID, VM_UPDATE);
        }

        $triggerArray = $this->readTriggerList();
        foreach (array_keys($triggerArray) as $trackedID) {
            if (!in_array((int) $trackedID, $newSensorIDs, true)) {
                unset($triggerArray[$trackedID]);
            }
        }
        $this->writeTriggerList($triggerArray);

        if (count($triggerArray) === 0) {
            $this->WriteAttributeBoolean('LastNotifySent', false);
        }

        $this->refreshAlarmSummary($sensorConfig, $triggerArray);
        $this->updateVisualization();

        $this->refreshAlarmSummary($sensorConfig, $triggerArray);
        $this->updateVisualization();

        $statusCode = $this->validateConfigurationStatus();
        $this->SetStatus($statusCode);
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
        $instanceName = IPS_GetName($this->InstanceID);
        $sensorConfig = $this->parseSensorsConfig($this->ReadPropertyString('Sensors'));
        $triggerArray = $this->readTriggerList();
        $tileAlarmText = $this->buildTileAlarmSummary($sensorConfig, $triggerArray);
        $alarmType = $tileAlarmText !== '' ? $this->detectAlarmTypeFromTriggers($sensorConfig, $triggerArray) : 'none';

        return strtr($html, [
            '{{INSTANCE_ID}}'   => (string) $this->InstanceID,
            '{{INSTANCE_NAME}}' => htmlspecialchars($instanceName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            '{{MOD_ACTIVE}}'    => $modActive ? '1' : '0',
            '{{ALARM_TYPE}}'    => $alarmType,
            '{{ALARM_TEXT}}'    => htmlspecialchars($tileAlarmText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            '{{NOTIFY_MOBILE}}'   => $this->ReadPropertyBoolean('Mobile') ? '1' : '0',
            '{{NOTIFY_TELEGRAM}}' => $this->ReadPropertyBoolean('Telegram') ? '1' : '0',
            '{{NOTIFY_SENT}}'     => $this->ReadAttributeBoolean('LastNotifySent') ? '1' : '0',
        ]);
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === IPS_KERNELMESSAGE) {
            $kernelMsg = (int) ($Data[0] ?? 0);
            $objectID = (int) ($Data[1] ?? 0);
            $currentName = IPS_GetName($this->InstanceID);
            $lastName = $this->ReadAttributeString('LastInstanceName');

            $isChangeMsg = defined('KR_CHANGE') ? ($kernelMsg === KR_CHANGE) : true;
            if ($objectID === $this->InstanceID && ($isChangeMsg || $currentName !== $lastName)) {
                if ($currentName !== $lastName) {
                    $this->WriteAttributeString('LastInstanceName', $currentName);
                    $this->updateVisualization();
                }
            }
            return;
        }

        if ($Message !== VM_UPDATE || !IPS_VariableExists($SenderID)) {
            return;
        }

        if (!$this->ReadPropertyBoolean('ModActive')) {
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
                $sent = $this->dispatchNotifications($SenderID, $messageText, $sensorConfig[$SenderID]);
                if ($sent) {
                    $this->WriteAttributeBoolean('LastNotifySent', true);
                }
            }
        } else {
            unset($triggerArray[$SenderID]);
            if (count($triggerArray) === 0) {
                $this->WriteAttributeBoolean('LastNotifySent', false);
            }
        }

        $this->writeTriggerList($triggerArray);
        $this->refreshAlarmSummary($sensorConfig, $triggerArray);
        $this->updateVisualization();
    }

    private function updateVisualization(): void
    {
        $sensorConfig = $this->parseSensorsConfig($this->ReadPropertyString('Sensors'));
        $triggerArray = $this->readTriggerList();
        $tileAlarmText = $this->buildTileAlarmSummary($sensorConfig, $triggerArray);

        $payload = [
            'modActive'     => $this->ReadPropertyBoolean('ModActive'),
            'alarmText'     => $tileAlarmText,
            'alarmType'     => $tileAlarmText !== '' ? $this->detectAlarmTypeFromTriggers($sensorConfig, $triggerArray) : 'none',
            'instanceName'  => IPS_GetName($this->InstanceID),
            'notifyMobile'  => $this->ReadPropertyBoolean('Mobile'),
            'notifyTelegram'=> $this->ReadPropertyBoolean('Telegram'),
            'notifySent'    => $this->ReadAttributeBoolean('LastNotifySent'),
        ];

        $encoded = json_encode($payload);
        if (is_string($encoded)) {
            $this->SendDebug('VISU_SEND', $encoded, 0);
            $this->UpdateVisualizationValue($encoded);
        }
    }

    private function buildTileAlarmSummary(array $sensorConfig, array $triggerArray): string
    {
        $texts = [];

        foreach ($triggerArray as $varID => $active) {
            if (!$active) {
                continue;
            }
            $id = (int) $varID;
            if (!IPS_VariableExists($id)) {
                continue;
            }
            $cfg = $sensorConfig[$id] ?? ['ID' => $id, 'AlarmText' => '', 'AlarmType' => 'auto'];
            $customText = trim($cfg['AlarmText']);
            $texts[] = $customText !== '' ? $customText : 'Alarm ausgelöst';
        }

        return implode(' | ', $texts);
    }

    private function detectAlarmTypeFromTriggers(array $sensorConfig, array $triggerArray): string
    {
        $detected = 'none';

        foreach ($triggerArray as $varID => $active) {
            if (!$active) {
                continue;
            }
            $id = (int) $varID;
            $cfg = $sensorConfig[$id] ?? ['ID' => $id, 'AlarmText' => '', 'AlarmType' => 'auto'];
            $type = $cfg['AlarmType'];

            if ($type === 'auto') {
                $label = IPS_VariableExists($id) ? $this->getSensorDisplayName($id) : '';
                $haystack = mb_strtolower($cfg['AlarmText'] . ' ' . $label);

                if (preg_match('/rauch|feuer|brand|hitze|qualm|melder|co2/u', $haystack) === 1) {
                    $type = 'fire';
                } elseif (preg_match('/wasser|leck|feucht|flut|rohrbruch|keller/u', $haystack) === 1) {
                    $type = 'water';
                } else {
                    $type = 'alert';
                }
            }

            if ($type === 'fire') {
                return 'fire';
            }
            if ($type === 'water') {
                $detected = 'water';
            } elseif ($detected === 'none') {
                $detected = 'alert';
            }
        }

        return $detected;
    }

    private function buildSensorAlarmMessage(int $varID, array $config): string
    {
        $customText = trim($config['AlarmText']);
        $sensorLabel = $this->getSensorDisplayName($varID);

        if ($customText !== '') {
            return $customText . ' (' . $sensorLabel . ')';
        }

        return 'Alarm ausgelöst: ' . $sensorLabel;
    }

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
            $cfg = $sensorConfig[$id] ?? ['ID' => $id, 'AlarmText' => '', 'AlarmType' => 'auto'];
            $activeMessages[] = $this->buildSensorAlarmMessage($id, $cfg);
        }

        $this->SetValue('Alarm', implode(' | ', $activeMessages));
    }

    private function dispatchNotifications(int $sourceVarID, string $messageText, array $config): bool
    {
        $rawTitle = trim($config['AlarmText']) !== '' ? trim($config['AlarmText']) : 'Alarm';
        $title = mb_substr($rawTitle, 0, 32);
        $text = mb_substr($messageText, 0, 256);
        $targetID = IPS_ObjectExists($sourceVarID) ? $sourceVarID : $this->InstanceID;
        $sentAny = false;

        if ($this->ReadPropertyBoolean('Tablet')) {
            $visID = $this->ReadPropertyInteger('VisID');
            if ($visID <= 0) {
                $visID = $this->ReadPropertyInteger('TabletID');
            }

            if ($visID > 0 && IPS_InstanceExists($visID)) {
                VISU_PostNotification($visID, $title, $text, 'Alert', 0);
                $sentAny = true;
            }
        }

        if ($this->ReadPropertyBoolean('Mobile')) {
            $mobileID = $this->ReadPropertyInteger('MobileID');
            if ($mobileID > 0 && IPS_InstanceExists($mobileID) && function_exists('WFC_PushNotification')) {
                WFC_PushNotification($mobileID, $title, $text, 'alarm', $targetID);
                $sentAny = true;
            }
        }

        if ($this->ReadPropertyBoolean('Telegram')) {
            $telegramID = $this->ReadPropertyInteger('TelegramModulID');
            $senderID = $this->ReadPropertyInteger('SenderID');

            if ($telegramID > 0 && IPS_InstanceExists($telegramID) && function_exists('Telegram_SendText')) {
                $telegramText = "🚨 *Alarm*\n" . $this->escapeTelegramMarkdown($messageText);
                try {
                    Telegram_SendText($telegramID, $telegramText, $senderID, 'Markdown');
                    $sentAny = true;
                } catch (\Throwable $e) {
                    $this->SendDebug('NOTIFY_TELEGRAM_ERR', $e->getMessage(), 0);
                }
            }
        }

        return $sentAny;
    }

    private function escapeTelegramMarkdown(string $text): string
    {
        return strtr($text, [
            '_' => '\_',
            '*' => '\*',
            '`' => '\`',
            '[' => '\[',
        ]);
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

    private function parseSensorsConfig(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }

        $allowedTypes = ['auto', 'fire', 'water', 'alert'];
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
            $rawType = strtolower(trim((string) ($row['AlarmType'] ?? 'auto')));
            $alarmType = in_array($rawType, $allowedTypes, true) ? $rawType : 'auto';

            $result[$id] = [
                'ID'        => $id,
                'AlarmText' => $alarmText,
                'AlarmType' => $alarmType,
            ];
        }

        return $result;
    }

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

    private function readTriggerList(): array
    {
        $decoded = json_decode($this->ReadAttributeString('TriggerList'), true);
        return is_array($decoded) ? $decoded : [];
    }

    private function writeTriggerList(array $triggerArray): void
    {
        $encoded = json_encode($triggerArray);
        $this->WriteAttributeString('TriggerList', is_string($encoded) ? $encoded : '{}');
    }

    private function validateConfigurationStatus(): int
    {
        if ($this->ReadPropertyBoolean('Tablet')) {
            $visID = $this->ReadPropertyInteger('VisID');
            $tabletID = $this->ReadPropertyInteger('TabletID');
            if ($visID <= 0 && $tabletID <= 0) {
                return 201;
            }
        }

        if ($this->ReadPropertyBoolean('Mobile')) {
            $mobileID = $this->ReadPropertyInteger('MobileID');
            if ($mobileID <= 0) {
                return 202;
            }
        }

        if ($this->ReadPropertyBoolean('Telegram')) {
            $telegramID = $this->ReadPropertyInteger('TelegramModulID');
            $senderID = $this->ReadPropertyInteger('SenderID');

            if ($telegramID <= 0) {
                return 203;
            }
            if ($senderID <= 0) {
                return 204;
            }
        }

        return 102;
    }
}