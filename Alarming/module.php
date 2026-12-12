<?php
// Kommentar
declare(strict_types=1);

require_once __DIR__ . '/../libs/NetworkTraits1.php';
require_once __DIR__ . '/../libs/MyHelper.php';

class Alarming extends IPSModuleStrict
{
    use DebugHelper;
    use ModuleHelper;
    use EventHelper;
    use VersionHelper;
    use ProfileHelper;

    public function Create(): void
    {
        parent::Create();

        // Listen & Konfigurationseigenschaften
        $this->RegisterPropertyString('Battery', '[]');
        $this->RegisterPropertyString('SecAlarms', '[]');
        $this->RegisterPropertyString('WaterSensors', '[]');
        $this->RegisterPropertyString('WinOpen', '[]');
        $this->RegisterPropertyString('Password', '');
        $this->RegisterPropertyString('FTPPassword', '');

        $this->RegisterPropertyInteger('EchoID', 0);
        $this->RegisterPropertyInteger('TelegramID', 0);
        $this->RegisterPropertyInteger('SenderID', 671095116);

        $this->RegisterPropertyBoolean('FKBCamShot', false);
        $this->RegisterPropertyBoolean('AlexaTTS', false);
        $this->RegisterPropertyBoolean('Telegram', false);
        $this->RegisterPropertyBoolean('A_Webfront', true);

        // Profile anlegen
        $this->RegisterProfile(
            VARIABLETYPE_BOOLEAN,
            'Alarm.Activate',
            '',
            '',
            '',
            0,
            0,
            0,
            0,
            [
                [false, 'aus', '', 0xFFFF00],
                [true, 'ein', '', 0xFFA500],
            ]
        );

        $this->RegisterProfile(
            VARIABLETYPE_BOOLEAN,
            'Alarm.Active',
            '',
            '',
            '',
            0,
            0,
            0,
            0,
            [
                [false, 'deaktiviert', '', 0xFFFF00],
                [true, 'aktiviert', '', 0xFFA500],
            ]
        );

        // Variablen anlegen
        $varID = $this->RegisterVariableInteger('A_AlarmCode', 'AlarmCode', '', 10);
        IPS_SetInfo($varID, 'WSS');

        $this->RegisterVariableBoolean('A_SecActivate', 'Alarmanlage aktivieren', 'Alarm.Active', 20);

        $varID = $this->RegisterVariableBoolean('A_SecActive', 'Alarmanlage', '~Alert', 30);
        IPS_SetInfo($varID, 'WSS');

        $this->RegisterVariableBoolean('Alexa_SecActivate', 'Alexa Alarmanlage aktivieren', 'Alarm.Activate', 40);
        $this->RegisterVariableInteger('A_No', 'Bildnummer', '', 50);

        $varID = $this->RegisterVariableString('A_BatAlarm', 'Battery Alarm', '', 60);
        IPS_SetInfo($varID, 'WSS');

        $varID = $this->RegisterVariableString('A_WaterAlarm', 'Water Alarm', '', 70);
        IPS_SetInfo($varID, 'WSS');

        $varID = $this->RegisterVariableString('A_WOAlarm', 'Window Open Alarm', '', 80);
        IPS_SetInfo($varID, 'WSS');

        $varID = $this->RegisterVariableString('A_SecCode', 'Security Code', '', 90);
        IPS_SetInfo($varID, 'WSS');

        $varID = $this->RegisterVariableString('A_SecWarning', 'Security Meldung', '', 100);
        IPS_SetInfo($varID, 'WSS');

        // Aktionen aktivieren
        $this->EnableAction('A_SecActivate');
        $this->EnableAction('A_SecCode');
        $this->EnableAction('Alexa_SecActivate');

        // Timer für verzögerte Scharfschaltung (0 = deaktiviert)
        $this->RegisterTimer('ArmDelayTimer', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'CompleteArming\', 0);');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        // Alte Nachrichten-Registrierungen entfernen
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }

        // Kategorien und Links für WebFront anlegen
        if ($this->ReadPropertyBoolean('A_Webfront')) {
            $webFrontCatID = $this->RegisterCategory('WebFrontIdent', 'Alarm_Webfront');
            $secID = $this->CreateCategoryByIdent($webFrontCatID, 'SecurityIdent', 'Security');
            $this->CreateCategoryByIdent($webFrontCatID, 'KeyboardIdent', 'Keyboard');
            $meldID = $this->CreateCategoryByIdent($webFrontCatID, 'MeldungIdent', 'Meldungen');

            $this->CreateLink('Status', $secID, $this->GetIDForIdent('A_SecActive'));
            $this->CreateLink('Alarm Meldung', $secID, $this->GetIDForIdent('A_SecWarning'));
            $this->CreateLink('Alarmanlage aktivieren', $secID, $this->GetIDForIdent('A_SecActivate'));
            $this->CreateLink('Battery', $meldID, $this->GetIDForIdent('A_BatAlarm'));
            $this->CreateLink('Window Open', $meldID, $this->GetIDForIdent('A_WOAlarm'));
        }

        // Sensorvariablen aus JSON-Eigenschaften abonnieren
        $lists = [
            $this->ReadPropertyString('WaterSensors'),
            $this->ReadPropertyString('Battery'),
            $this->ReadPropertyString('WinOpen'),
            $this->ReadPropertyString('SecAlarms'),
        ];

        foreach ($lists as $jsonList) {
            $items = json_decode($jsonList, true);
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $varID = (int) ($item['ID'] ?? 0);
                if ($varID > 0 && IPS_VariableExists($varID)) {
                    $this->RegisterMessage($varID, VM_UPDATE);
                }
            }
        }

        // Optionale Module prüfen
        if ($this->ReadPropertyBoolean('AlexaTTS')) {
            $echoID = $this->ReadPropertyInteger('EchoID');
            if ($echoID <= 0 || !IPS_InstanceExists($echoID)) {
                $this->SetStatus(200);
                return;
            }
        }

        if ($this->ReadPropertyBoolean('Telegram')) {
            $telegramID = $this->ReadPropertyInteger('TelegramID');
            if ($telegramID <= 0 || !IPS_InstanceExists($telegramID)) {
                $this->SetStatus(201);
                return;
            }
        }

        $this->SetStatus(102);
    }

    public function Destroy(): void
    {
        if (IPS_GetKernelRunlevel() === KR_READY && !IPS_InstanceExists($this->InstanceID)) {
            $this->UnregisterProfile('Alarm.Activate');
            $this->UnregisterProfile('Alarm.Active');
        }
        parent::Destroy();
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message !== VM_UPDATE || !IPS_VariableExists($SenderID)) {
            return;
        }

        $this->SendDebug('MessageSink', 'Variable geändert: ' . $SenderID, 0);
        $this->evaluateSensorChange($SenderID);
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        switch ($Ident) {
            case 'A_SecActivate':
                if ((bool) $Value) {
                    $this->startArmingSequence();
                } else {
                    $this->SetValue('A_SecWarning', 'Sicherheits Code eingeben.');
                    $this->SetValue('A_SecActivate', true);
                }
                break;

            case 'CompleteArming':
                $this->SetTimerInterval('ArmDelayTimer', 0);
                $this->SetValue('A_SecActive', true);
                $this->SetValue('A_SecActivate', true);
                $this->SetValue('A_SecWarning', 'Alarmanlage ist aktiv.');
                if ($this->ReadPropertyBoolean('AlexaTTS')) {
                    $this->speak('Alarmanlage ist aktiviert.');
                }
                break;

            case 'Alexa_SecActivate':
                if ((bool) $Value) {
                    $this->startArmingSequence();
                }
                break;

            case 'A_SecCode':
                $codeValue = (string) $Value;
                $this->SetValue('A_SecCode', $codeValue);
                $this->checkCode($codeValue);
                break;

            default:
                throw new Exception('Invalid Ident: ' . $Ident);
        }
    }

    public function ResetAlarm(): void
    {
        $this->SetValue('A_AlarmCode', 0);
        $this->SetValue('A_WaterAlarm', '');
        $this->SetValue('A_BatAlarm', '');
        $this->SetValue('A_WOAlarm', '');
        $this->SetValue('A_SecWarning', '');
    }

    public function receiveCode(string $key): void
    {
        $current = (string) $this->GetValue('A_SecCode');
        $this->SetValue('A_SecCode', $current . $key);
    }

    public function resetCode(): void
    {
        $this->SetValue('A_SecCode', '');
    }

    public function checkCode(string $password = ''): bool
    {
        if ($password === '') {
            $password = (string) $this->GetValue('A_SecCode');
        }

        $expectedPassword = $this->ReadPropertyString('Password');
        $this->resetCode();

        if ($expectedPassword !== '' && hash_equals($expectedPassword, $password)) {
            $this->SetTimerInterval('ArmDelayTimer', 0);
            $this->SetValue('A_SecWarning', 'Code wurde akzeptiert.');
            $this->SetValue('A_SecActivate', false);
            $this->SetValue('A_SecActive', false);
            $this->SetValue('A_AlarmCode', 0);

            if ($this->ReadPropertyBoolean('AlexaTTS')) {
                $this->speak('Code wurde akzeptiert.');
            }
            return true;
        }

        $this->SetValue('A_SecWarning', 'Falscher Code.');
        if ($this->ReadPropertyBoolean('AlexaTTS')) {
            $this->speak('Falscher Code.');
        }
        return false;
    }

    private function startArmingSequence(): void
    {
        if ($this->ReadPropertyBoolean('AlexaTTS')) {
            $this->speak('Alarmanlage wird in 30 Sekunden aktiv.');
        }
        $this->SetValue('A_SecWarning', 'Scharfschaltung in 30 Sekunden...');
        $this->SetTimerInterval('ArmDelayTimer', 30000);
    }

    private function evaluateSensorChange(int $varID): void
    {
        $isActive = (bool) GetValue($varID);
        $location = IPS_GetLocation($varID);

        if ($this->isVarInPropertyList($varID, 'WaterSensors')) {
            if ($isActive) {
                $this->SetValue('A_WaterAlarm', 'WaterSensor: ' . $location . ' Alarm');
                $this->SetValue('A_AlarmCode', 3);
                $msg = 'Achtung Wassersensor ' . $location . ' hat angesprochen!';
                $this->sendTelegram($msg);
                if ($this->ReadPropertyBoolean('AlexaTTS')) {
                    $this->speak($msg);
                }
            } else {
                $this->SetValue('A_WaterAlarm', '');
            }
            return;
        }

        if ($this->isVarInPropertyList($varID, 'Battery')) {
            if ($isActive) {
                $this->SetValue('A_BatAlarm', 'Battery Low: ' . $location);
                $this->SetValue('A_AlarmCode', 1);
                if ($this->ReadPropertyBoolean('AlexaTTS')) {
                    $this->speak('Batterie ist leer.');
                }
            } else {
                $this->SetValue('A_BatAlarm', '');
            }
            return;
        }

        if ($this->isVarInPropertyList($varID, 'WinOpen')) {
            if ($isActive) {
                $this->SetValue('A_WOAlarm', 'Fenster ist auf: ' . $location);
                $this->SetValue('A_AlarmCode', 1);
                if ($this->ReadPropertyBoolean('AlexaTTS')) {
                    $this->speak('Fenster ist auf.');
                }
            } else {
                $this->SetValue('A_WOAlarm', '');
            }
            return;
        }

        if ($this->isVarInPropertyList($varID, 'SecAlarms')) {
            if ((bool) $this->GetValue('A_SecActive') && $isActive) {
                $this->SetValue('A_AlarmCode', 2);
                $this->SetValue('A_SecWarning', 'Alarm ausgelöst: ' . $location);

                if ($this->ReadPropertyBoolean('FKBCamShot')) {
                    $no = (int) $this->GetValue('A_No');
                    $nextNo = ($no > 100) ? 0 : ($no + 1);
                    $this->SetValue('A_No', $nextNo);

                    $url = 'http://192.168.178.6:2323/?cmd=getCamshot&password=sumatra';
                    $image = @file_get_contents($url);
                    if ($image !== false) {
                        @file_put_contents('/home/pi/pi-share/Einbrecher' . $nextNo . '.jpg', $image);
                    }
                }

                $msg = 'Achtung ein unbefugter Zugang zur Wohnung wurde erkannt!';
                $this->sendTelegram($msg);
                if ($this->ReadPropertyBoolean('AlexaTTS')) {
                    $this->speak('Alarm wurde ausgelöst.');
                }
            }
        }
    }

    private function isVarInPropertyList(int $varID, string $propertyName): bool
    {
        $items = json_decode($this->ReadPropertyString($propertyName), true);
        if (!is_array($items)) {
            return false;
        }
        foreach ($items as $item) {
            if (is_array($item) && (int) ($item['ID'] ?? 0) === $varID) {
                return true;
            }
        }
        return false;
    }

    private function sendTelegram(string $message): void
    {
        if (!$this->ReadPropertyBoolean('Telegram')) {
            return;
        }
        $telegramID = $this->ReadPropertyInteger('TelegramID');
        $senderID = $this->ReadPropertyInteger('SenderID');
        if ($telegramID > 0 && IPS_InstanceExists($telegramID)) {
            $this->SendDebug('ALARM', 'Telegram wird verschickt.', 0);
            Telegram_SendText($telegramID, $message, $senderID);
        }
    }

    private function speak(string $text): void
    {
        $echoID = $this->ReadPropertyInteger('EchoID');
        if ($echoID > 0 && IPS_InstanceExists($echoID)) {
            $this->SendDebug('ALARM', 'Sprachausgabe über Echo: ' . $text, 0);
            EchoRemote_TextToSpeech($echoID, $text);
        }
    }
}
