<?php

declare(strict_types=1);

trait LogErrorToFile
{
    protected function ModErrorLog(string $ModName, string $text, mixed $array): void
    {
        $path = '/home/pi/pi-share/';
        $file = $ModName . '.log';

        $logtime = date('d.m.Y') . ' - ' . date('H:i') . ' Uhr';
        if ($array === null || $array === false || $array === '') {
            $array = '-';
        }

        if (!is_dir($path)) {
            @mkdir($path, 0775, true);
        }

        $fileHandle = @fopen($path . $file, 'a');
        if ($fileHandle === false) {
            return;
        }

        $formattedData = is_array($array) || is_object($array)
            ? print_r($array, true)
            : (string) $array;

        fwrite($fileHandle, $logtime . ': ' . $text . ': ' . $formattedData . "\r\n");
        fclose($fileHandle);
    }
}

trait DebugHelper
{
    protected function SendDebug(string $Message, string $Data, int $Format): bool
    {
        return parent::SendDebug($Message, $Data, $Format);
    }

    protected function SendDebugData(string $Message, mixed $Data, int $Format = 0): void
    {
        if (is_object($Data)) {
            foreach (get_object_vars($Data) as $key => $value) {
                $this->SendDebugData($Message . ':' . $key, $value, 1);
            }
            return;
        }

        if (is_array($Data)) {
            foreach ($Data as $key => $value) {
                $this->SendDebugData($Message . ':' . $key, $value, 0);
            }
            return;
        }

        if (is_bool($Data)) {
            $this->SendDebug($Message, $Data ? 'TRUE' : 'FALSE', 0);
            return;
        }

        $this->SendDebug($Message, (string) $Data, $Format);
    }
}

trait NMapHelper
{
    protected function checkPortState(string $ip, string $port, bool $type = true): bool|string
    {
        $cmd = 'sudo nmap -p T:' . escapeshellarg($port) . ' ' . escapeshellarg($ip);
        $output = (string) @shell_exec($cmd);

        if (stripos($output, 'open') !== false) {
            return $type ? true : 'open';
        }
        if (stripos($output, 'closed') !== false) {
            return $type ? false : 'closed';
        }
        return false;
    }

    protected function checkHost(string $ip, bool $type = true): bool|string
    {
        $cmd = 'sudo nmap -sn ' . escapeshellarg($ip);
        $output = (string) @shell_exec($cmd);

        if (stripos($output, 'up') !== false) {
            return $type ? true : 'on';
        }
        if (stripos($output, 'down') !== false) {
            return $type ? false : 'off';
        }
        return false;
    }
}

trait ProfileHelper
{
    protected function RegisterProfile(
        int $vartype,
        string $name,
        string $icon = '',
        string $prefix = '',
        string $suffix = '',
        int|float $minvalue = 0,
        int|float $maxvalue = 0,
        int|float $stepsize = 0,
        int $digits = 0,
        ?array $associations = null
    ): string {
        if (!IPS_VariableProfileExists($name)) {
            switch ($vartype) {
                case VARIABLETYPE_BOOLEAN:
                    $this->RegisterProfileBoolean($name, $icon, $prefix, $suffix, $associations);
                    break;
                case VARIABLETYPE_INTEGER:
                    $this->RegisterProfileInteger($name, $icon, $prefix, $suffix, (int) $minvalue, (int) $maxvalue, (int) $stepsize, $digits, $associations);
                    break;
                case VARIABLETYPE_FLOAT:
                    $this->RegisterProfileFloat($name, $icon, $prefix, $suffix, (float) $minvalue, (float) $maxvalue, (float) $stepsize, $digits, $associations);
                    break;
                case VARIABLETYPE_STRING:
                    $this->RegisterProfileString($name, $icon, $prefix, $suffix);
                    break;
                default:
                    throw new Exception('Unsupported variable type: ' . $vartype);
            }
        }
        return $name;
    }

    protected function RegisterProfileType(string $name, int $vartype): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, $vartype);
        } else {
            $profile = IPS_GetVariableProfile($name);
            if ($profile['ProfileType'] !== $vartype) {
                throw new Exception('Variable profile type does not match for profile ' . $name);
            }
        }
    }

    protected function RegisterProfileBoolean(string $name, string $icon, string $prefix, string $suffix, ?array $asso): void
    {
        $this->RegisterProfileType($name, VARIABLETYPE_BOOLEAN);
        IPS_SetVariableProfileIcon($name, $icon);
        IPS_SetVariableProfileText($name, $prefix, $suffix);
        if ($asso !== null && count($asso) > 0) {
            foreach ($asso as $ass) {
                IPS_SetVariableProfileAssociation($name, $ass[0], $ass[1], $ass[2] ?? '', $ass[3] ?? -1);
            }
        }
    }

    protected function RegisterProfileInteger(
        string $name,
        string $icon,
        string $prefix,
        string $suffix,
        int $minvalue,
        int $maxvalue,
        int $stepsize,
        int $digits,
        ?array $asso
    ): void {
        $this->RegisterProfileType($name, VARIABLETYPE_INTEGER);
        IPS_SetVariableProfileIcon($name, $icon);
        IPS_SetVariableProfileText($name, $prefix, $suffix);
        IPS_SetVariableProfileDigits($name, $digits);
        IPS_SetVariableProfileValues($name, $minvalue, $maxvalue, $stepsize);
        if ($asso !== null && count($asso) > 0) {
            foreach ($asso as $ass) {
                IPS_SetVariableProfileAssociation($name, $ass[0], $ass[1], $ass[2] ?? '', $ass[3] ?? -1);
            }
        }
    }

    protected function RegisterProfileFloat(
        string $name,
        string $icon,
        string $prefix,
        string $suffix,
        float $minvalue,
        float $maxvalue,
        float $stepsize,
        int $digits,
        ?array $asso
    ): void {
        $this->RegisterProfileType($name, VARIABLETYPE_FLOAT);
        IPS_SetVariableProfileIcon($name, $icon);
        IPS_SetVariableProfileText($name, $prefix, $suffix);
        IPS_SetVariableProfileDigits($name, $digits);
        if ($asso !== null && count($asso) > 0) {
            $minvalue = 0.0;
            $maxvalue = 0.0;
        }
        IPS_SetVariableProfileValues($name, $minvalue, $maxvalue, $stepsize);
        if ($asso !== null && count($asso) > 0) {
            foreach ($asso as $ass) {
                IPS_SetVariableProfileAssociation($name, $ass[0], $ass[1], $ass[2] ?? '', $ass[3] ?? -1);
            }
        }
    }

    protected function RegisterProfileString(string $name, string $icon = '', string $prefix = '', string $suffix = ''): void
    {
        $this->RegisterProfileType($name, VARIABLETYPE_STRING);
        IPS_SetVariableProfileText($name, $prefix, $suffix);
        IPS_SetVariableProfileIcon($name, $icon);
    }

    protected function UnregisterProfile(string $Name): void
    {
        if (IPS_VariableProfileExists($Name)) {
            IPS_DeleteVariableProfile($Name);
        }
    }
}

trait TimerHelper
{
    protected function RegisterCyclicTimer(
        string $ident,
        int $hour,
        int $minute,
        int $second,
        string $script,
        bool $active
    ): void {
        $id = @$this->GetIDForIdent($ident);
        if ($id > 0 && IPS_GetEvent($id)['EventType'] !== 1) {
            IPS_DeleteEvent($id);
            $id = 0;
        }
        if ($id <= 0) {
            $id = IPS_CreateEvent(1);
            IPS_SetParent($id, $this->InstanceID);
            IPS_SetIdent($id, $ident);
        }
        IPS_SetName($id, $ident);
        IPS_SetEventScript($id, $script);
        if (!IPS_EventExists($id)) {
            throw new Exception("Ident with name $ident is used for wrong object type");
        }
        IPS_SetEventCyclicTimeFrom($id, $hour, $minute, $second);
        IPS_SetEventActive($id, $active);
    }
}

trait BuffHelper
{
    protected function readBufferValue(string $name, mixed $default = null): mixed
    {
        $raw = $this->GetBuffer($name);
        if ($raw === '') {
            return $default;
        }
        $unserialized = @unserialize($raw);
        return ($unserialized === false && $raw !== serialize(false)) ? $default : $unserialized;
    }

    protected function writeBufferValue(string $name, mixed $value): void
    {
        $this->SetBuffer($name, serialize($value));
    }
}

trait VersionHelper
{
    protected function GetIPSVersion(): int
    {
        $ipsversion = (float) IPS_GetKernelVersion();
        if ($ipsversion < 4.1) {
            return 0;
        }
        if ($ipsversion < 4.2) {
            return 1;
        }
        if ($ipsversion < 4.3) {
            return 2;
        }
        if ($ipsversion < 4.4) {
            return 3;
        }
        if ($ipsversion < 5.0) {
            return 4;
        }
        if ($ipsversion < 6.0) {
            return 5;
        }
        return 6;
    }
}

trait ModuleHelper
{
    protected function ModuleUp(bool $ModuleSwitchedOn): bool
    {
        return (IPS_GetKernelRunlevel() === KR_READY) && $ModuleSwitchedOn;
    }

    protected function RegisterCategory(string $ident, string $catName): int
    {
        $catID = @$this->GetIDForIdent($ident);
        if ($catID === false || $catID <= 0) {
            $catID = @IPS_GetCategoryIDByName($catName, $this->InstanceID);
        }
        if ($catID === false || $catID <= 0) {
            $catID = IPS_CreateCategory();
            IPS_SetName($catID, $catName);
            IPS_SetIdent($catID, $ident);
            IPS_SetParent($catID, $this->InstanceID);
        }
        return $catID;
    }

    protected function CreateCategoryByIdent(int $Parentid, string $ident, string $name): int
    {
        $cid = @IPS_GetObjectIDByIdent($ident, $Parentid);
        if ($cid === false || $cid <= 0) {
            $cid = IPS_CreateCategory();
            IPS_SetParent($cid, $Parentid);
            IPS_SetName($cid, $name);
            IPS_SetIdent($cid, $ident);
        }
        return $cid;
    }

    protected function CreateLink(string $Name, int $ParentID, int $LinkedVariableID): int
    {
        if ($LinkedVariableID <= 0 || !IPS_VariableExists($LinkedVariableID)) {
            return 0;
        }
        $LinkID = @IPS_GetLinkIDByName($Name, $ParentID);
        if ($LinkID === false || $LinkID <= 0) {
            $LinkID = IPS_CreateLink();
            IPS_SetName($LinkID, $Name);
            IPS_SetParent($LinkID, $ParentID);
            IPS_SetLinkTargetID($LinkID, $LinkedVariableID);
        }
        return $LinkID;
    }
}

trait EventHelper
{
    protected function RegisterVarEvent(
        string $Name,
        string $Ident,
        int $Typ,
        int $ParentID,
        int $Position,
        int $trigger,
        int $var,
        string $cmd
    ): int {
        $eid = @IPS_GetEventIDByName($Name, $ParentID);
        if ($eid === false || $eid <= 0) {
            $EventID = IPS_CreateEvent($Typ);
            IPS_SetParent($EventID, $ParentID);
            if ($Ident !== '') {
                @IPS_SetIdent($EventID, $Ident);
            }
            IPS_SetName($EventID, $Name);
            IPS_SetPosition($EventID, $Position);
            IPS_SetEventTrigger($EventID, $trigger, $var);
            IPS_SetEventScript($EventID, $cmd);
            IPS_SetEventActive($EventID, true);
            return $EventID;
        }
        return $eid;
    }
}

trait ScheduleHelper
{
    private function RegisterScheduleAction(int $EventID, int $ActionID, string $Name, int $Color, string $Script): void
    {
        IPS_SetEventScheduleAction($EventID, $ActionID, $Name, $Color, $Script);
    }
}