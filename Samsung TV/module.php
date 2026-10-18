<?php

require_once __DIR__ . '/IPSModuleHelper.php';

/**
 * Samsung Display über die MDC-Schnittstelle (Standard-Port 1515).
 *
 * Frame-Aufbau, live gegen eine Samsung QM65C verifiziert:
 *   Anfrage   AA <cmd> <id> <len> <daten…> <prüfsumme>
 *   Antwort   AA FF <id> <len> <ack> <cmd> <daten…> <prüfsumme>
 *   ack       0x41 = ACK, 0x4E = NAK
 *   prüfsumme Summe aller Bytes ab Index 1 ohne die Prüfsumme selbst, modulo 256
 */
class SamsungTV extends IPSModuleHelper
{
    private const CMD_STATUS    = 0x00;   // Power, Lautstärke, Stumm, Quelle
    private const CMD_POWER     = 0x11;
    private const CMD_VOLUME    = 0x12;
    private const CMD_SOURCE    = 0x14;
    private const CMD_NETWORK   = 0x1B;   // Unterkommando 0x81 = MAC
    private const CMD_BACKLIGHT = 0x25;   // Helligkeit der Hintergrundbeleuchtung, 0–100

    private const SUB_MAC = 0x81;
    private const ACK     = 0x41;

    // Ab so vielen Fehlversuchen in Folge wird nur noch selten und ohne
    // Meldung im Log neu verbunden (siehe RegisterFailure).
    private const QUIET_AFTER_FAILURES = 3;
    private const MAX_RETRY_DELAY_S    = 60;

    private const GUID_SEND    = '{79827379-F36E-4ADA-8A95-5F8D1DC92FA9}';
    private const GUID_RECEIVE = '{018EF6B5-AB94-40C6-AA53-46943E824ACF}';
    private const GUID_FORWARD = '{DD953407-11D6-4FE6-A863-C509D5C5F8C2}';
    private const GUID_SOCKET  = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}';

    public function Create()
    {
        parent::Create();

        $this->RequireParent(self::GUID_SOCKET);

        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Port', 1515);
        // MDC-Display-ID (Menü „ID-Einstellungen“). 0 ist Werkseinstellung; die beiden
        // Seiten einer doppelseitigen OM-D-Stele melden sich z. B. als 1 und 2 und
        // ignorieren Anfragen an ID 0 vollständig.
        $this->RegisterPropertyInteger('DisplayID', 0);

        // Zwei Sekunden für beide Abfragen waren für ein Signage-Display sehr
        // dicht getaktet; die Voreinstellungen sind jetzt ruhiger.
        $this->RegisterPropertyInteger('CheckOnlineInterval', 10000);
        $this->RegisterPropertyInteger('QueryStatusInterval', 5000);
        // Solange ein selbst gesetzter Wert noch nicht bestätigt ist, wird in
        // diesem kürzeren Takt abgefragt, damit die Bestätigung schnell da ist.
        $this->RegisterPropertyInteger('QueryStatusFastInterval', 1000);
        $this->RegisterPropertyInteger('PingTimeoutMs', 1000);
        $this->RegisterPropertyInteger('PingFailThreshold', 4);
        $this->RegisterPropertyInteger('PendingTimeoutMs', 5000);

        $this->CreateVariableProfileInteger('SamsungTVSource', 0x04, 0x69, 1, [
            ['value' => 0x04, 'name' => 'S-Video'],
            ['value' => 0x08, 'name' => 'Component'],
            ['value' => 0x0C, 'name' => 'AV1'],
            ['value' => 0x0D, 'name' => 'AV2'],
            ['value' => 0x0E, 'name' => 'SCART1'],
            ['value' => 0x14, 'name' => 'PC'],
            ['value' => 0x18, 'name' => 'DVI'],
            ['value' => 0x1E, 'name' => 'BNC'],
            ['value' => 0x1F, 'name' => 'DVI Video'],
            ['value' => 0x20, 'name' => 'MagicInfo'],
            ['value' => 0x21, 'name' => 'HDMI 1'],
            ['value' => 0x22, 'name' => 'HDMI 1 (PC)'],
            ['value' => 0x23, 'name' => 'HDMI 2'],
            ['value' => 0x24, 'name' => 'HDMI 2 (PC)'],
            ['value' => 0x25, 'name' => 'DisplayPort 1'],
            ['value' => 0x26, 'name' => 'DisplayPort 2'],
            ['value' => 0x27, 'name' => 'DisplayPort 3'],
            ['value' => 0x28, 'name' => 'SDI 4'],
            ['value' => 0x31, 'name' => 'HDMI 3'],
            ['value' => 0x32, 'name' => 'HDMI 3 (PC)'],
            ['value' => 0x33, 'name' => 'HDMI 4'],
            ['value' => 0x34, 'name' => 'HDMI 4 (PC)'],
            ['value' => 0x35, 'name' => 'SDI 1'],
            ['value' => 0x36, 'name' => 'SDI 2'],
            ['value' => 0x37, 'name' => 'SDI 3'],
            ['value' => 0x40, 'name' => 'TV'],
            ['value' => 0x50, 'name' => 'Plug-in-Modul'],
            ['value' => 0x55, 'name' => 'HDBaseT'],
            ['value' => 0x56, 'name' => 'OCM'],
            ['value' => 0x60, 'name' => 'MagicInfo S'],
            ['value' => 0x61, 'name' => 'Screen Mirroring'],
            ['value' => 0x62, 'name' => 'USB'],
            ['value' => 0x63, 'name' => 'URL Launcher'],
            ['value' => 0x64, 'name' => 'IWB'],
            ['value' => 0x65, 'name' => 'Webbrowser'],
            ['value' => 0x66, 'name' => 'Remote Workspace'],
            ['value' => 0x67, 'name' => 'Kiosk'],
            ['value' => 0x68, 'name' => 'Multi View'],
            ['value' => 0x69, 'name' => 'SmartView+']
        ]);

        // Die Farben waren vertauscht (Online rot, Offline grün). Jetzt neutral
        // nach FACE-Konvention: kein Grün/Rot, sondern Blau und Grau.
        $this->CreateVariableProfileBoolean('SamsungTVOnlineStatus', [
            ['value' => true,  'name' => 'Online',  'color' => 0x3A7BD5],
            ['value' => false, 'name' => 'Offline', 'color' => 0x9E9E9E]
        ], '', '', 'Power');

        $this->RegisterVariableBoolean('OnlineStatus', 'Status', 'SamsungTVOnlineStatus', 0);
        $this->RegisterVariableBoolean('PowerStatus', 'Power', '~Switch', 1);
        $this->RegisterVariableInteger('Source', 'Quelle', 'SamsungTVSource', 2);
        $this->RegisterVariableInteger('Volume', 'Lautstärke', '~Intensity.100', 3);
        $this->RegisterVariableInteger('Brightness', 'Helligkeit', '~Intensity.100', 4);

        $this->EnableAction('PowerStatus');
        $this->EnableAction('Source');
        $this->EnableAction('Volume');
        $this->EnableAction('Brightness');

        $this->RegisterTimer('CheckOnlineStatus', 0, 'STV_RefreshOnlineStatus(' . $this->InstanceID . ');');
        $this->RegisterTimer('QueryDeviceStatus', 0, 'STV_QueryDeviceStatus(' . $this->InstanceID . ');');

        $this->RegisterAttributeString('mac', '');

        $this->SetBuffer('pingTimeouts', '0');
        $this->SetBuffer('pending', json_encode([]));
        $this->SetBuffer('rx', '');
        $this->SetBuffer('lastResponse', '0');
        $this->SetBuffer('lastRx', '0');
        $this->SetBuffer('failures', '0');
        $this->SetBuffer('retryAt', '0');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $host = trim($this->ReadPropertyString('Host'));
        $port = $this->ReadPropertyInteger('Port');
        if ($port < 1 || $port > 65535) {
            $port = 1515;
        }

        $instance = IPS_GetInstance($this->InstanceID);
        $parentId = isset($instance['ConnectionID']) ? (int) $instance['ConnectionID'] : 0;

        if ($parentId > 0 && IPS_InstanceExists($parentId) && $host !== '') {
            IPS_SetProperty($parentId, 'Host', $host);
            IPS_SetProperty($parentId, 'Port', $port);
            IPS_ApplyChanges($parentId);
        }

        $this->SetBuffer('rx', '');
        $this->SetBuffer('lastResponse', (string) microtime(true));
        // Anlaufzeit: in den ersten Sekunden nicht schon per Probe anklopfen.
        $this->SetBuffer('lastRx', (string) microtime(true));
        $this->SetBuffer('failures', '0');
        $this->SetBuffer('retryAt', '0');

        // Offene Sollwerte aus einer früheren Sitzung sind nach einem Neustart
        // wertlos – sie würden nur die Anzeige blockieren.
        $this->SavePendingValues([]);

        $this->SetTimerInterval('CheckOnlineStatus', $this->ReadPropertyInteger('CheckOnlineInterval'));
        $this->UpdatePollSpeed();
    }

    /**
     * MAC des Displays, sofern schon einmal ausgelesen. Der Configurator
     * erkennt darüber ein bereits angelegtes Gerät, auch wenn sich die
     * IP-Adresse per DHCP geändert hat.
     */
    public function GetMACAddress(): string
    {
        return $this->ReadAttributeString('mac');
    }

    public function RefreshOnlineStatus()
    {
        $connectionId = (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($connectionId === 0) {
            return;
        }

        $connectionOpen = (bool) IPS_GetProperty($connectionId, 'Open');
        $host           = (string) IPS_GetProperty($connectionId, 'Host');

        $pingTimeoutMs = max(1, $this->ReadPropertyInteger('PingTimeoutMs'));
        $failThreshold = max(1, $this->ReadPropertyInteger('PingFailThreshold'));
        $pingTimeouts  = (int) $this->GetBuffer('pingTimeouts');
        $port          = (int) IPS_GetProperty($connectionId, 'Port');

        // Läuft die Sitzung und kam vor kurzem eine Antwort, ist das Display
        // nachweislich erreichbar. Dann NICHT zusätzlich anklopfen: die Geräte
        // nehmen auf 1515 nur eine Verbindung an, ein zweiter Versuch würde
        // abgewiesen und das Display fälschlich als offline melden.
        //
        // Maßgeblich ist nur eine echt empfangene Antwort (lastRx), nicht die
        // Karenz aus EnsureResponsiveConnection: die hielt ein totes Display
        // sonst dauerhaft „online“, und der Socket wurde endlos neu aufgebaut.
        $interval = max(1000, $this->ReadPropertyInteger('QueryStatusInterval'));
        $lastRx   = (float) $this->GetBuffer('lastRx');
        $frischeAntwort = $connectionOpen
            && $lastRx > 0
            && (microtime(true) - $lastRx) * 1000 < max(3 * $interval, 15000);

        if ($frischeAntwort) {
            $pingTimeouts = 0;
        } elseif ($host !== '') {
            $pingTimeouts = $this->ProbeHost($host, $port, $pingTimeoutMs) ? 0 : $pingTimeouts + 1;
        } else {
            $pingTimeouts = $failThreshold;
        }

        $offline = ($pingTimeouts >= $failThreshold);

        if ($offline && $connectionOpen) {
            IPS_SetProperty($connectionId, 'Open', false);
            @IPS_ApplyChanges($connectionId);
        }

        // Wieder erreichbar: sofort verbinden, nicht erst die Wartezeit aus
        // früheren Fehlversuchen absitzen.
        if (!$offline && !$this->GetValue('OnlineStatus')) {
            $this->SetBuffer('retryAt', '0');
        }

        $this->SetValue('OnlineStatus', !$offline);
        $this->SetBuffer('pingTimeouts', (string) $pingTimeouts);
    }

    /**
     * Erreichbarkeitsprüfung per TCP-Verbindungsversuch auf den MDC-Port.
     *
     * Bewusst kein Sys_Ping: das braucht CAP_NET_RAW und liefert auf der
     * Catan C1 grundsätzlich false – selbst für 127.0.0.1. Dort hat die
     * Online-Erkennung deshalb jedes Display nach kurzer Zeit als offline
     * gemeldet und damit jede Steuerung blockiert. Der Verbindungsversuch
     * kommt ohne Sonderrechte aus und sagt zusätzlich aus, ob der Dienst
     * überhaupt annimmt.
     */
    private function ProbeHost(string $host, int $port, int $timeoutMs): bool
    {
        if ($host === '' || $port < 1 || $port > 65535) {
            return false;
        }

        $errno  = 0;
        $errstr = '';
        $fp = @fsockopen($host, $port, $errno, $errstr, max(0.2, $timeoutMs / 1000));
        if ($fp === false) {
            return false;
        }
        fclose($fp);

        return true;
    }

    public function QueryDeviceStatus()
    {
        if (!$this->GetValue('OnlineStatus')) {
            return;
        }

        $this->EnsureResponsiveConnection();

        // Es ist immer nur ein Kommando gleichzeitig unterwegs. Werden zwei
        // Anfragen ohne Wartezeit hintereinander geschrieben, landen sie im
        // selben TCP-Segment und das Display beantwortet nur eine davon – die
        // andere geht still verloren. Die Abfragen wechseln sich deshalb ab.
        //
        // Steht ein selbst gesetzter Wert noch offen, wird gezielt das Kommando
        // abgefragt, das ihn bestätigt. Im Wechseltakt könnte die Bestätigung
        // sonst einen Durchgang länger dauern als nötig.
        $confirm = $this->PendingConfirmCommand();
        if ($confirm !== 0) {
            $this->SendCommand($confirm);
            return;
        }

        // Im Standby gibt es ohnehin nur den Status: alles Weitere quittiert
        // das Display dann mit NAK.
        if (!$this->GetValue('PowerStatus')) {
            $this->SendCommand(self::CMD_STATUS);
            $this->SetBuffer('pollStep', '0');
            return;
        }

        if ((int) $this->GetBuffer('pollStep') !== 1) {
            $this->SendCommand(self::CMD_STATUS);
            $this->SetBuffer('pollStep', '1');
            return;
        }

        $this->SetBuffer('pollStep', '0');

        // Die MAC wird nur einmal gebraucht und hat deshalb Vorrang, bis sie da ist.
        if ($this->ReadAttributeString('mac') === '') {
            $this->SendCommand(self::CMD_NETWORK, [self::SUB_MAC]);
            return;
        }

        $this->SendCommand(self::CMD_BACKLIGHT);
    }

    /**
     * Die Displays bedienen eine einmal aufgebaute Sitzung nicht unbegrenzt:
     * die TCP-Verbindung bleibt bestehen und gilt als offen, es kommen aber
     * keine Antworten mehr. Eine frische Verbindung antwortet dann sofort
     * wieder. Bleiben mehrere Durchgänge stumm, wird sie deshalb erneuert.
     */
    private function EnsureResponsiveConnection(): void
    {
        $lastResponse = (float) $this->GetBuffer('lastResponse');
        if ($lastResponse <= 0) {
            return;
        }

        $interval = max(1000, $this->ReadPropertyInteger('QueryStatusInterval'));
        $silentMs = (microtime(true) - $lastResponse) * 1000;
        if ($silentMs < $interval * 3) {
            return;
        }

        $connectionId = (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($connectionId === 0 || !IPS_GetProperty($connectionId, 'Open')) {
            return;
        }

        $this->RegisterFailure('Seit ' . round($silentMs / 1000) . ' s keine Antwort');

        IPS_SetProperty($connectionId, 'Open', false);
        @IPS_ApplyChanges($connectionId);

        $this->SetBuffer('rx', '');
        // Karenz, damit nicht schon der nächste Durchgang wieder abbricht.
        $this->SetBuffer('lastResponse', (string) microtime(true));
    }

    /**
     * Zählt einen gescheiterten Verbindungsversuch bzw. eine stumme Sitzung und
     * legt fest, wann frühestens neu verbunden wird.
     *
     * Der erste Neuaufbau erfolgt sofort – eine hängende Sitzung ist danach
     * meist wieder da. Antwortet das Display weiterhin nicht (falsche
     * Display-ID, MDC am Gerät aus, Gerät weg), wachsen die Abstände bis
     * MAX_RETRY_DELAY_S. Vorher wurde alle paar Sekunden neu aufgebaut; jedes
     * Mal mit IPS_ApplyChanges am Socket, PHP-Warnung und Logeintrag.
     */
    private function RegisterFailure(string $reason): void
    {
        $failures = (int) $this->GetBuffer('failures') + 1;
        $delay    = ($failures <= 1) ? 0 : min(self::MAX_RETRY_DELAY_S, 5 * (2 ** ($failures - 2)));

        $this->SetBuffer('failures', (string) $failures);
        $this->SetBuffer('retryAt', (string) (microtime(true) + $delay));

        $text = $reason . ' – neuer Versuch ' . ($delay > 0 ? 'in ' . $delay . ' s' : 'sofort') . '.';
        $this->SendDebug('Verbindung', $text . ' (Fehlversuch ' . $failures . ')', 0);

        if ($failures === 1) {
            $this->LogMessage($text, KL_MESSAGE);
        } elseif ($failures === self::QUIET_AFTER_FAILURES) {
            $this->LogMessage(
                $reason . ' – Display antwortet weiterhin nicht. Weitere Versuche in wachsenden'
                . ' Abständen bis ' . self::MAX_RETRY_DELAY_S . ' s, ohne weitere Meldung.',
                KL_WARNING
            );
        }
    }

    /**
     * Eine echte Antwort ist eingegangen: Fehlerzähler zurücksetzen.
     */
    private function RegisterResponse(): void
    {
        $now = (string) microtime(true);
        $this->SetBuffer('lastResponse', $now);
        $this->SetBuffer('lastRx', $now);

        if ((int) $this->GetBuffer('failures') >= self::QUIET_AFTER_FAILURES) {
            $this->LogMessage('Display antwortet wieder.', KL_MESSAGE);
        }
        $this->SetBuffer('failures', '0');
        $this->SetBuffer('retryAt', '0');
    }

    public function SetInput(int $input): bool
    {
        return $this->SendCommand(self::CMD_SOURCE, [$input]);
    }

    public function SetVolume(int $volume): bool
    {
        if ($volume < 0 || $volume > 100) {
            return false;
        }

        return $this->SendCommand(self::CMD_VOLUME, [$volume]);
    }

    /**
     * Helligkeit der Hintergrundbeleuchtung, 0–100.
     *
     * Bewusst Kommando 0x25 und nicht 0x19: Das Bildschirm-Menü „Brightness"
     * (0x19) lässt sich auf den geprüften Geräten nur lesen, Schreibversuche
     * quittiert das Display mit NAK. 0x25 ist les- und schreibbar.
     */
    public function SetBrightness(int $brightness): bool
    {
        if ($brightness < 0 || $brightness > 100) {
            return false;
        }

        return $this->SendCommand(self::CMD_BACKLIGHT, [$brightness]);
    }

    public function SetPower(bool $power): bool
    {
        return $this->SendCommand(self::CMD_POWER, [$power ? 0x01 : 0x00]);
    }

    public function PowerOn()
    {
        $this->SetPower(true);
    }

    public function PowerOff()
    {
        $this->SetPower(false);
    }

    public function SendCommand(int $command, array $data = []): bool
    {
        $connectionId = (int) IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($connectionId === 0) {
            return false;
        }

        $connectionOpen = (bool) IPS_GetProperty($connectionId, 'Open');
        $state          = (int) IPS_GetInstance($connectionId)['InstanceStatus'];

        if (($state >= 200 || !$this->GetValue('OnlineStatus')) && $connectionOpen) {
            IPS_SetProperty($connectionId, 'Open', false);
            @IPS_ApplyChanges($connectionId);
            if ($state >= 200) {
                $this->RegisterFailure('Verbindung zu ' . IPS_GetProperty($connectionId, 'Host') . ' abgebrochen');
            }
            $connectionOpen = false;
            $state          = (int) IPS_GetInstance($connectionId)['InstanceStatus'];
        }

        if (!$this->GetValue('OnlineStatus')) {
            return false;
        }

        if ($state === 104 && !$connectionOpen) {
            // Nach Fehlversuchen erst wieder, wenn die Wartezeit um ist.
            if (microtime(true) < (float) $this->GetBuffer('retryAt')) {
                return false;
            }

            IPS_SetProperty($connectionId, 'Open', true);
            // Ohne @ landet jedes „Connection refused“/„No route to host“ als
            // PHP-Warnung im Log; der Fehlschlag wird unten ohnehin erkannt.
            @IPS_ApplyChanges($connectionId);

            // Der Verbindungsaufbau läuft asynchron. Ohne dieses kurze Warten
            // ginge das erste Kommando nach dem Öffnen still verloren – genau
            // das passierte nach jedem Neuaufbau der Sitzung.
            for ($i = 0; $i < 20; $i++) {
                if ((int) IPS_GetInstance($connectionId)['InstanceStatus'] === 102) {
                    break;
                }
                IPS_Sleep(50);
            }

            if ((int) IPS_GetInstance($connectionId)['InstanceStatus'] !== 102) {
                // Gleich wieder schließen, statt den Socket im Fehlerzustand
                // stehen zu lassen und im nächsten Durchgang erst aufzuräumen.
                IPS_SetProperty($connectionId, 'Open', false);
                @IPS_ApplyChanges($connectionId);
                $this->RegisterFailure('Verbindung zu ' . IPS_GetProperty($connectionId, 'Host') . ' fehlgeschlagen');
                return false;
            }

            // Die Karenz für EnsureResponsiveConnection beginnt mit dem Öffnen,
            // sonst bräche der nächste Durchgang die frische Sitzung sofort ab.
            $this->SetBuffer('lastResponse', (string) microtime(true));
        } elseif ($state !== 102) {
            return false;
        }

        $this->SendDataToParent(json_encode([
            'DataID' => self::GUID_SEND,
            'Buffer' => $this->BinaryToTransport($this->BuildFrame($command, $data))
        ]));

        return true;
    }

    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);

        if (($data['DataID'] ?? '') === self::GUID_RECEIVE) {
            $this->HandleSocketInput($this->TransportToBinary($data['Buffer']));
        }
    }

    public function ForwardData($JSONString)
    {
        $data = json_decode($JSONString, true);

        if (($data['DataID'] ?? '') === self::GUID_FORWARD) {
            $this->SendCommand(ord($this->TransportToBinary($data['Buffer'])));
        }
    }

    public function RequestAction($Ident, $Value): bool
    {
        if (!$this->GetValue('OnlineStatus')) {
            $this->LogMessage('„' . $Ident . '" nicht gesetzt: Gerät offline.', KL_MESSAGE);
            return false;
        }

        // Bedienung wartet nicht auf die Wartezeit nach Fehlversuchen.
        $this->SetBuffer('retryAt', '0');

        switch ($Ident) {
            case 'PowerStatus':
                $Value = (bool) $Value;
                $sent  = $this->SetPower($Value);
                break;
            case 'Source':
                $Value = (int) $Value;
                $sent  = $this->SetInput($Value);
                break;
            case 'Volume':
                $Value = (int) $Value;
                $sent  = $this->SetVolume($Value);
                break;
            case 'Brightness':
                $Value = (int) $Value;
                $sent  = $this->SetBrightness($Value);
                break;
            default:
                return false;
        }

        if (!$sent) {
            // Bewusst ohne SetValue: sonst stünde in der Visu und in gekoppelten
            // Automationen ein Zustand, den das Gerät nie erhalten hat.
            $this->LogMessage('„' . $Ident . '" nicht gesetzt: Kommando nicht abgeschickt.', KL_MESSAGE);
            return false;
        }

        // Sollwert sofort anzeigen. Ohne das springt die Bedienoberfläche auf den
        // alten Wert zurück und erst der nächste Poll zieht sie wieder nach –
        // genau dieses Flattern soll nicht passieren.
        $this->SetPendingValue($Ident, $Value, $this->GetValue($Ident));
        $this->SetValue($Ident, $Value);

        return true;
    }

    private function BuildFrame(int $command, array $data): string
    {
        $id       = max(0, min(254, $this->ReadPropertyInteger('DisplayID')));
        $checksum = $command + $id + count($data);
        $frame    = sprintf('AA%02X%02X%02X', $command, $id, count($data));

        foreach ($data as $byte) {
            $checksum += $byte;
            $frame    .= sprintf('%02X', $byte);
        }

        return pack('H*', $frame . sprintf('%02X', $checksum % 256));
    }

    /**
     * Nimmt eingehende Bytes auf und arbeitet alle vollständigen Frames ab.
     *
     * Der Socket liefert nicht garantiert genau ein Frame je Aufruf: Antworten
     * auf mehrere Kommandos können zusammen ankommen oder ein Frame kann geteilt
     * werden. Deshalb wird zwischengepuffert statt direkt geparst.
     */
    private function HandleSocketInput(string $incoming): void
    {
        if ($incoming !== '') {
            $this->RegisterResponse();
        }

        $buffer = $this->GetBuffer('rx') . $incoming;

        while (true) {
            // Auf den Rahmenbeginn aufsetzen und Müll davor verwerfen.
            $start = strpos($buffer, "\xAA");
            if ($start === false) {
                $buffer = '';
                break;
            }
            if ($start > 0) {
                $buffer = substr($buffer, $start);
            }

            if (strlen($buffer) < 5) {
                break;
            }

            $length = ord($buffer[3]);
            $total  = 5 + $length;
            if (strlen($buffer) < $total) {
                break;
            }

            $frame  = substr($buffer, 0, $total);
            $buffer = substr($buffer, $total);

            $this->HandleFrame($frame, $length);
        }

        // Notbremse gegen einen mitwachsenden Puffer bei Dauermüll.
        if (strlen($buffer) > 4096) {
            $buffer = '';
        }

        $this->SetBuffer('rx', $buffer);
    }

    private function HandleFrame(string $frame, int $length): void
    {
        if (ord($frame[1]) !== 0xFF) {
            return;
        }

        // Gesamtlänge ist 5 + $length, die Prüfsumme steht an Index 4 + $length
        // und deckt alle Bytes ab Index 1 bis einschließlich 3 + $length ab.
        $checksum = 0;
        for ($i = 1; $i <= $length + 3; $i++) {
            $checksum += ord($frame[$i]);
        }
        if (($checksum % 256) !== ord($frame[$length + 4])) {
            $this->SendDebug('MDC', 'Prüfsumme falsch: ' . strtoupper(bin2hex($frame)), 0);
            return;
        }

        $command = ord($frame[5]);
        $payload = substr($frame, 6, $length - 2);

        if (ord($frame[4]) !== self::ACK) {
            $this->SendDebug('MDC', sprintf('Kommando 0x%02X abgelehnt (NAK)', $command), 0);
            $this->ClearPendingForCommand($command);
            return;
        }

        switch ($command) {
            case self::CMD_STATUS:
                if (strlen($payload) < 4) {
                    break;
                }
                $this->ApplyDeviceValue('PowerStatus', ord($payload[0]) === 0x01);
                $this->ApplyDeviceValue('Volume', ord($payload[1]));
                $this->ApplyDeviceValue('Source', ord($payload[3]));
                break;

            case self::CMD_BACKLIGHT:
                if (strlen($payload) >= 1) {
                    $this->ApplyDeviceValue('Brightness', ord($payload[0]));
                }
                break;

            case self::CMD_NETWORK:
                $mac = $this->ParseMac($payload);
                if ($mac !== '') {
                    $this->WriteAttributeString('mac', $mac);
                }
                break;
        }
    }

    /**
     * Das Display liefert die MAC als ASCII-Hex hinter dem Unterkommando 0x81,
     * also etwa "1caf4a997c28" – nicht als sechs Rohbytes.
     */
    private function ParseMac(string $payload): string
    {
        if (strlen($payload) < 13 || ord($payload[0]) !== self::SUB_MAC) {
            return '';
        }

        $hex = strtolower(substr($payload, 1, 12));
        if (!ctype_xdigit($hex)) {
            return '';
        }

        return implode(':', str_split($hex, 2));
    }

    private function GetPendingValues(): array
    {
        $pending = json_decode((string) $this->GetBuffer('pending'), true);

        return is_array($pending) ? $pending : [];
    }

    private function SavePendingValues(array $pending): void
    {
        $this->SetBuffer('pending', json_encode($pending));
        $this->UpdatePollSpeed();
    }

    private function SetPendingValue(string $ident, $value, $previous = null): void
    {
        $pending         = $this->GetPendingValues();
        $pending[$ident] = [
            'value'    => $value,
            'previous' => $previous,
            'since'    => microtime(true)
        ];
        $this->SavePendingValues($pending);
    }

    /**
     * Kommando, das einen offenen Sollwert bestätigen kann – 0, wenn keiner
     * aussteht. Stehen beide Arten offen, wechseln sie sich ab.
     */
    private function PendingConfirmCommand(): int
    {
        $pending = $this->GetPendingValues();
        if ($pending === []) {
            return 0;
        }

        $viaStatus    = array_intersect(['PowerStatus', 'Source', 'Volume'], array_keys($pending)) !== [];
        $viaBacklight = array_key_exists('Brightness', $pending);

        if ($viaStatus && $viaBacklight) {
            $step = (int) $this->GetBuffer('confirmStep');
            $this->SetBuffer('confirmStep', $step === 1 ? '0' : '1');

            return ($step === 1) ? self::CMD_BACKLIGHT : self::CMD_STATUS;
        }

        return $viaStatus ? self::CMD_STATUS : self::CMD_BACKLIGHT;
    }

    /**
     * Solange ein Sollwert aussteht, wird schneller abgefragt; danach wieder im
     * normalen Takt. Das hält das Nachziehen kurz, ohne das Display dauerhaft
     * mit Anfragen zu belegen.
     */
    private function UpdatePollSpeed(): void
    {
        $normal = max(500, $this->ReadPropertyInteger('QueryStatusInterval'));
        $fast   = max(500, $this->ReadPropertyInteger('QueryStatusFastInterval'));

        $target = ($this->GetPendingValues() === []) ? $normal : min($fast, $normal);

        if ((int) $this->GetBuffer('pollInterval') === $target) {
            return;
        }

        $this->SetTimerInterval('QueryDeviceStatus', $target);
        $this->SetBuffer('pollInterval', (string) $target);
    }

    /**
     * Das Gerät hat das Kommando abgelehnt (NAK). Der Sollwert wird verworfen
     * und die Variable auf den Stand von vorher zurückgesetzt – der abgelehnte
     * Wert darf nicht stehen bleiben.
     */
    private function ClearPendingForCommand(int $command): void
    {
        $map = [
            self::CMD_POWER     => 'PowerStatus',
            self::CMD_VOLUME    => 'Volume',
            self::CMD_SOURCE    => 'Source',
            self::CMD_BACKLIGHT => 'Brightness'
        ];

        if (!isset($map[$command])) {
            return;
        }

        $ident   = $map[$command];
        $pending = $this->GetPendingValues();

        if (!array_key_exists($ident, $pending)) {
            return;
        }

        $previous = $pending[$ident]['previous'] ?? null;

        unset($pending[$ident]);
        $this->SavePendingValues($pending);

        if ($previous !== null) {
            $this->SetValue($ident, $previous);
            $this->LogMessage('„' . $ident . '" vom Gerät abgelehnt – alter Wert wiederhergestellt.', KL_MESSAGE);
        }
    }

    /**
     * Übernimmt einen vom Gerät gemeldeten Wert.
     *
     * Steht für den Ident noch ein selbst gesetzter Sollwert aus, bleibt die
     * Variable auf diesem Sollwert stehen, bis das Gerät ihn bestätigt. Sonst
     * würde die Anzeige zwischen altem und neuem Wert hin und her springen.
     *
     * Drei Wege führen aus dem Wartezustand heraus:
     *  - das Gerät meldet den Sollwert  → übernehmen, Sollwert erledigt
     *  - das Gerät meldet einen dritten Wert (jemand hat an der Fernbedienung
     *    oder am Gerät gedreht) → sofort dessen Wert übernehmen
     *  - die Wartezeit läuft ab → der tatsächliche Wert gewinnt
     */
    private function ApplyDeviceValue(string $ident, $value): void
    {
        $pending = $this->GetPendingValues();

        if (!array_key_exists($ident, $pending)) {
            $this->SetValue($ident, $value);
            return;
        }

        $entry = $pending[$ident];

        if ($value === $entry['value']) {
            $this->SetValue($ident, $value);
            unset($pending[$ident]);
            $this->SavePendingValues($pending);
            return;
        }

        $elapsedMs = (microtime(true) - ($entry['since'] ?? 0)) * 1000;

        // Weder der Sollwert noch der Stand von vorher: dann wurde direkt am
        // Gerät bedient und dessen Wert hat Vorrang. Die erste Sekunde bleibt
        // ausgenommen, weil das Display beim Umschalten kurz Zwischenwerte
        // melden kann.
        if ($elapsedMs >= 1500 && ($entry['previous'] ?? null) !== null
            && $value !== $entry['previous']) {
            $this->SetValue($ident, $value);
            unset($pending[$ident]);
            $this->SavePendingValues($pending);
            return;
        }

        if ($elapsedMs >= $this->ReadPropertyInteger('PendingTimeoutMs')) {
            $this->SetValue($ident, $value);
            unset($pending[$ident]);
            $this->SavePendingValues($pending);
            $this->LogMessage(
                '„' . $ident . '" nicht übernommen: Gerät hat den Wert nicht bestätigt.',
                KL_MESSAGE
            );
        }
    }

    /**
     * Binärdaten für den Transport im JSON-Puffer der Symcon-Datenflüsse.
     * utf8_encode()/utf8_decode() sind seit PHP 8.2 abgekündigt, liefern aber
     * exakt dasselbe wie diese beiden Umwandlungen.
     */
    private function BinaryToTransport(string $binary): string
    {
        return mb_convert_encoding($binary, 'UTF-8', 'ISO-8859-1');
    }

    private function TransportToBinary(string $transport): string
    {
        return mb_convert_encoding($transport, 'ISO-8859-1', 'UTF-8');
    }
}
