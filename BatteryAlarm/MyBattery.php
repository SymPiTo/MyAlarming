<?php

declare(strict_types=1);

class MyBattery extends IPSModule
{
    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyBoolean('Active', true);
        $this->RegisterVariableString('Status', 'Status', '', 0);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->SetStatus(102); // Aktiv
        $this->SetValue('Status', $this->ReadPropertyBoolean('Active') ? 'Aktiv' : 'Inaktiv');
    }

    public function HelloWorld(): string
    {
        return 'Hallo aus MeinModul!';
    }
}
